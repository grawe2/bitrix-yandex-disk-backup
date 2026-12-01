<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\EventLog\Internal\EventLogTable;
use DirectoryIterator;
use RuntimeException;

final class Backups
{
    public static function directory(): string
    {
        return Application::getDocumentRoot() . '/bitrix/backup';
    }

    public static function watchManualBackup(): void
    {
        $request = Context::getCurrent()->getRequest();
        if ($request->getRequestedPage() !== '/bitrix/admin/dump.php' || $request->get('process') !== 'Y') {
            return;
        }
        // Штатный dump.php оставляет состояние текущего запроса после завершения шага.
        register_shutdown_function(static function (): void {
            $state = $GLOBALS['NS'] ?? null;
            if (is_array($state) && ($state['step'] ?? 0) > 6 && empty($state['cloud_send']) && $GLOBALS['USER']->IsAdmin()) {
                self::recordSuccess($state);
            }
        });
    }

    public static function recordSuccess(array $state): void
    {
        $base = preg_replace('/\.\d+$/D', '', basename((string)($state['arc_name'] ?? '')));
        $copy = self::scan(self::directory())[$base] ?? null;
        if ($copy !== null) {
            Option::set(Settings::ID, 'ready_' . md5($base), $copy['fingerprint']);
        }
    }

    public static function scan(string $dir, ?string &$problem = null): array
    {
        clearstatcache();
        $problem = null;
        if (!is_dir($dir)) {
            $problem = 'Каталог /bitrix/backup отсутствует или недоступен. Проверьте корень сайта и каталог резервных копий.';
            return [];
        }
        try {
            $files = new DirectoryIterator($dir);
        } catch (\UnexpectedValueException) {
            $problem = 'PHP не может открыть каталог /bitrix/backup. Проверьте права на чтение и вход в каталог для пользователя агента.';
            return [];
        }
        $groups = [];
        foreach ($files as $file) {
            $name = $file->getFilename();
            if ($file->isLink() || !$file->isFile() || !preg_match('~^([^/\\\\:\x00-\x1f]+?\.(?:tar|enc)(?:\.gz)?)(?:\.([1-9]\d*))?$~iD', $name, $m)) {
                continue;
            }
            $groups[$m[1]][(int)($m[2] ?? 0)] = ['name' => $name, 'size' => $file->getSize(), 'mtime' => $file->getMTime()];
        }
        if (!$groups) {
            $problem = 'В /bitrix/backup нет локальных файлов резервных копий .tar, .tar.gz, .enc или .enc.gz. Проверьте, где сохранён архив.';
            return [];
        }
        $copies = [];
        $issues = [];
        foreach ($groups as $base => $parts) {
            $displayName = self::displayName($base);
            ksort($parts, SORT_NUMERIC);
            if (array_keys($parts) !== range(0, count($parts) - 1)) {
                $issues['sequence'] ??= "В комплекте $displayName отсутствует основной файл или промежуточный том.";
                continue;
            }
            if (min(array_column($parts, 'size')) <= 0) {
                $issues['empty'] ??= "В комплекте $displayName есть пустой том.";
                continue;
            }
            if (str_ends_with($base, '.gz')) {
                $header = @file_get_contents($dir . '/' . $base, false, null, 0, 16);
                if ($header === false) {
                    $issues['header'] ??= "PHP не может прочитать заголовок $displayName. Проверьте права на чтение файла для пользователя агента.";
                    continue;
                }
                if (strlen($header) === 16 && substr($header, 12, 2) === 'LN') {
                    $expected = unpack('vlast', substr($header, 14, 2))['last'] + 1;
                    if ($expected !== count($parts)) {
                        $issues['count'] ??= "В заголовке $displayName указано томов: $expected, найдено: " . count($parts) . '.';
                        continue;
                    }
                }
            }
            $date = date('Y-m-d_H-i-s', $parts[0]['mtime']);
            if (preg_match('/(?:^|_)(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})(?:_|[.])/', $base, $m)) {
                $date = "$m[1]-$m[2]-$m[3]_$m[4]-$m[5]-$m[6]";
            }
            $copies[$base] = ['date' => $date, 'parts' => $parts, 'fingerprint' => hash('sha256', serialize($parts))];
        }
        if (!$copies) {
            $problem = implode(' ', $issues) . ' Дождитесь окончания резервного копирования и проверьте состав архива.';
        }
        uasort($copies, static fn(array $a, array $b): int => [$b['date'], $b['parts'][0]['name']] <=> [$a['date'], $a['parts'][0]['name']]);
        return $copies;
    }

    private static function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        return preg_match('//u', $name) === 1 ? $name : '[имя файла вне UTF-8]';
    }

    public static function summary(array $copy): string
    {
        $sizes = array_column($copy['parts'], 'size');
        $mib = static fn(int $bytes): string => number_format($bytes / 1048576, 1, ',', ' ') . ' МиБ';
        return sprintf('Архив %s. Томов — %d, общий размер — %s, самый большой том — %s.',
            self::displayName($copy['parts'][0]['name']), count($sizes), $mib(array_sum($sizes)), $mib(max($sizes)));
    }

    public static function checkReadable(array $copy, string $directory): void
    {
        $total = count($copy['parts']);
        foreach ($copy['parts'] as $index => $part) {
            $path = $directory . '/' . $part['name'];
            $name = self::displayName($part['name']);
            $number = $index + 1;
            clearstatcache(true, $path);
            $file = is_file($path) && !is_link($path) ? @fopen($path, 'rb') : false;
            if ($file === false) {
                throw new RuntimeException("Не удалось открыть том $number из $total ($name). Проверьте наличие файла и права пользователя агента на чтение.");
            }
            try {
                $stat = fstat($file);
                if ($stat === false || $stat['size'] !== $part['size'] || $stat['mtime'] !== $part['mtime']) {
                    throw new RuntimeException("Изменился том $number из $total ($name). Дождитесь окончания резервного копирования и повторите выгрузку.");
                }
            } finally {
                fclose($file);
            }
        }
    }

    public static function latest(): array
    {
        $dir = self::directory();
        $copies = self::scan($dir, $problem);
        if (!$copies) {
            throw new RuntimeException($problem);
        }
        foreach ($copies as $base => $copy) {
            $key = 'ready_' . md5($base);
            $mark = Option::get(Settings::ID, $key, '');
            if ($mark === $copy['fingerprint']) {
                return $copy;
            }
            if ($mark !== '' || !class_exists(EventLogTable::class)) {
                continue;
            }
            // Автоматические копии, созданные до установки модуля.
            $last = $copy['parts'][array_key_last($copy['parts'])]['name'];
            $entry = EventLogTable::getList([
                'select' => ['TIMESTAMP_X', 'DESCRIPTION'],
                'filter' => ['=MODULE_ID' => 'main', '=AUDIT_TYPE_ID' => 'BACKUP_SUCCESS', '@ITEM_ID' => array_unique([$dir . '/' . $base, $dir . '/' . $last])],
                'order' => ['ID' => 'DESC'], 'limit' => 1,
            ])->fetch();
            if ($entry && $entry['TIMESTAMP_X']->getTimestamp() >= max(array_column($copy['parts'], 'mtime'))) {
                // Старый журнал хранит округлённый размер архива в МиБ.
                if (preg_match('/Archive size:\s*([\d.]+)\s*M/i', (string)$entry['DESCRIPTION'], $size)
                    && abs(array_sum(array_column($copy['parts'], 'size')) / 1048576 - (float)$size[1]) <= 0.0051) {
                    Option::set(Settings::ID, $key, $copy['fingerprint']);
                    return $copy;
                }
            }
        }
        throw new RuntimeException('Нет подтверждённой готовой копии. Найдено комплектов с полным набором томов: ' . count($copies)
            . '. Для существующего ручного бэкапа запустите штатную проверку архива в Битриксе.');
    }
}
