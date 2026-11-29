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

    public static function scan(string $dir): array
    {
        clearstatcache();
        if (!is_dir($dir)) {
            return [];
        }
        $groups = [];
        foreach (new DirectoryIterator($dir) as $file) {
            $name = $file->getFilename();
            if ($file->isLink() || !$file->isFile() || !preg_match('~^([^/\\\\:\x00-\x1f]+?\.(?:tar|enc)(?:\.gz)?)(?:\.([1-9]\d*))?$~iD', $name, $m)) {
                continue;
            }
            $groups[$m[1]][(int)($m[2] ?? 0)] = ['name' => $name, 'size' => $file->getSize(), 'mtime' => $file->getMTime()];
        }
        $copies = [];
        foreach ($groups as $base => $parts) {
            ksort($parts, SORT_NUMERIC);
            if (array_keys($parts) !== range(0, count($parts) - 1) || min(array_column($parts, 'size')) <= 0) {
                continue;
            }
            if (str_ends_with($base, '.gz')) {
                $header = file_get_contents($dir . '/' . $base, false, null, 0, 16);
                if ($header === false || (strlen($header) === 16 && substr($header, 12, 2) === 'LN'
                    && unpack('vlast', substr($header, 14, 2))['last'] !== count($parts) - 1)) {
                    continue;
                }
            }
            $date = date('Y-m-d_H-i-s', $parts[0]['mtime']);
            if (preg_match('/(?:^|_)(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})(?:_|[.])/', $base, $m)) {
                $date = "$m[1]-$m[2]-$m[3]_$m[4]-$m[5]-$m[6]";
            }
            $copies[$base] = ['date' => $date, 'parts' => $parts, 'fingerprint' => hash('sha256', serialize($parts))];
        }
        uasort($copies, static fn(array $a, array $b): int => [$b['date'], $b['parts'][0]['name']] <=> [$a['date'], $a['parts'][0]['name']]);
        return $copies;
    }

    public static function latest(): array
    {
        $dir = self::directory();
        foreach (self::scan($dir) as $base => $copy) {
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
        throw new RuntimeException('Нет подтверждённой готовой копии. Для существующего ручного бэкапа запустите штатную проверку архива в Битриксе.');
    }
}
