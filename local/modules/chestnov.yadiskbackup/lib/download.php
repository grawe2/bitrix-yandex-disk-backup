<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use RuntimeException;

final class Download
{
    private const CHUNK = 4 * 1024 * 1024;
    public function __construct(private readonly Disk $disk, private readonly string $root, private readonly string $directory) {}

    private static function state(): array
    {
        // После получения блокировки читаем актуальное состояние, в том числе при удалении копии из другой вкладки.
        $row = Application::getConnection()->query(
            "SELECT VALUE FROM b_option WHERE MODULE_ID = 'chestnov.yadiskbackup' AND NAME = 'download'"
        )->fetch();
        return $row ? json_decode((string)reset($row), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    private static function save(array $state): void
    {
        Option::set(Settings::ID, 'download', json_encode($state, JSON_THROW_ON_ERROR));
    }

    public static function pending(): ?array
    {
        $state = self::state();
        return $state ? ['folder' => $state['folder'], 'id' => $state['id'], 'root' => $state['root']] : null;
    }

    public function requestCancel(string $id): array
    {
        $db = Application::getConnection();
        $lock = Settings::ID . '.download';
        if ($db->lock($lock, 0)) {
            try {
                $this->cancel($id);
                return ['stopping' => false];
            } finally {
                $db->unlock($lock);
            }
        }
        $state = self::state();
        if ($id === '' || ($state['id'] ?? '') !== $id || empty($state['worker']) || !empty($state['error'])) {
            throw new RuntimeException('Обновите список копий и повторите отмену.');
        }
        Option::set(Settings::ID, 'download_cancel', $id);
        return ['stopping' => true];
    }

    private static function stopping(string $id): bool
    {
        $row = Application::getConnection()->query(
            "SELECT VALUE FROM b_option WHERE MODULE_ID = 'chestnov.yadiskbackup' AND NAME = 'download_cancel'"
        )->fetch();
        return $row && reset($row) === $id;
    }

    public function start(string $folder): array
    {
        $state = self::state();
        if ($state) {
            if ($state['folder'] !== $folder || $state['root'] !== $this->root) {
                throw new RuntimeException('Сначала завершите или отмените текущее скачивание.');
            }
            return $this->progress($state);
        }
        return $this->prepare($folder, []);
    }

    // Вызывается под блокировкой скачивания. Браузер только ставит задание в очередь.
    public function enqueue(string $folder, array $settings): array
    {
        if (!CloudCopies::validFolder($folder)) {
            throw new RuntimeException('Выберите папку копии.');
        }
        $state = self::state();
        $destination = UploadJob::destination($settings);
        if ($state && ($state['root'] !== $this->root || $state['folder'] !== $folder || ($state['destination'] ?? $destination) !== $destination)) {
            throw new RuntimeException('Сначала отмените предыдущее скачивание.');
        }
        if (!empty($state['worker']) && empty($state['error'])) {
            return $this->progress($state);
        }
        $state += ['id' => bin2hex(random_bytes(16)), 'folder' => $folder, 'root' => $this->root];
        $state['destination'] = $destination;
        $state['worker'] = bin2hex(random_bytes(12));
        unset($state['error'], $state['retryAt']);
        $db = Application::getConnection();
        $db->startTransaction();
        try {
            if (!\CAgent::AddAgent(self::callback($state['worker']), Settings::ID, 'N', 5, '', 'Y', ConvertTimeStamp(time(), 'FULL'))) {
                throw new RuntimeException('Не удалось запланировать скачивание.');
            }
            self::save($state);
            $db->commitTransaction();
        } catch (\Throwable $e) {
            $db->rollbackTransaction();
            throw $e;
        }
        return $this->progress($state);
    }

    private static function callback(string $worker): string
    {
        return "\\Chestnov\\YaDiskBackup\\Download::run('$worker');";
    }

    public static function run(string $worker, ?Disk $disk = null): string
    {
        if (!preg_match('/^[a-f0-9]{24}$/D', $worker)) {
            return '';
        }
        $db = Application::getConnection();
        $lock = Settings::ID . '.download';
        $again = self::callback($worker);
        $GLOBALS['pPERIOD'] = 5;
        if (!$db->lock($lock, 0)) {
            return $again;
        }
        try {
            $state = self::state();
            if (($state['worker'] ?? '') !== $worker || !empty($state['error'])) {
                return '';
            }
            $settings = Settings::read();
            if (self::stopping($state['id'])) {
                (new self(new Disk(''), $state['root'], Backups::directory()))->cancel($state['id']);
                return '';
            }
            if ($state['destination'] !== UploadJob::destination($settings)) {
                throw new RuntimeException('Папка или токен изменились. Отмените скачивание и запустите новое.');
            }
            $service = new self($disk ?? new Disk(Settings::token($settings)), $state['root'], Backups::directory());
            $deadline = microtime(true) + 5;
            if (!isset($state['parts'])) {
                $progress = $service->prepare($state['folder'], $state);
                if ($progress['done']) {
                    return '';
                }
            }
            do {
                if (self::stopping($state['id'])) {
                    $service->cancel($state['id']);
                    return '';
                }
                $progress = $service->step($state['id']);
            } while (!$progress['done'] && microtime(true) < $deadline);
            return $progress['done'] ? '' : $again;
        } catch (\Throwable $e) {
            $state = self::state();
            if (($state['worker'] ?? '') !== $worker) {
                return '';
            }
            if (self::stopping($state['id'])) {
                (new self(new Disk(''), $state['root'], Backups::directory()))->cancel($state['id']);
                return '';
            }
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Не удалось скачать копию.';
            if ($e->getCode() < 0 || in_array($e->getCode(), [408, 425, 429, 500, 502, 503, 504], true)) {
                $GLOBALS['pPERIOD'] = 60;
                $state['retryAt'] = time() + 60;
                self::save($state);
                return $again;
            }
            $state['error'] = $message;
            self::save($state);
            Journal::record('Скачивание', $message, true);
            return '';
        } finally {
            $db->unlock($lock);
        }
    }

    public function status(): ?array
    {
        $state = self::state();
        if ($state) {
            return $this->progress($state);
        }
        $last = self::finished();
        $result = $last['result'] ?? null;
        return $result && empty($last['hidden']) && is_file($this->directory . '/' . $result['base']) ? $result : null;
    }

    private function prepare(string $folder, array $queued): array
    {
        $parts = (new CloudCopies($this->disk, $this->root))->manifest($folder);
        $signature = hash('sha256', serialize([$this->root, $folder, $parts]));
        $last = self::finished();
        if (($last['signature'] ?? '') === $signature) {
            $found = true;
            foreach ($parts as $i => $part) {
                $target = $this->directory . '/' . $last['result']['base'] . ($i ? '.' . $i : '');
                if (!is_file($target) || is_link($target) || filesize($target) !== $part['size'] || hash_file('sha256', $target) !== $part['hash']) {
                    $found = false;
                    break;
                }
            }
            if ($found) {
                if ($queued) {
                    $last['result']['id'] = $queued['id'];
                    unset($last['hidden']);
                    Option::set(Settings::ID, 'download_finished', json_encode($last, JSON_THROW_ON_ERROR));
                    self::save([]);
                }
                return $last['result'];
            }
        }
        if (!is_dir($this->directory) && !mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Не удалось создать каталог резервных копий сайта.');
        }
        $free = disk_free_space($this->directory);
        $total = array_sum(array_column($parts, 'size'));
        if ($free !== false && $free < $total) {
            throw new RuntimeException('На сервере недостаточно места для всех томов.');
        }
        preg_match('/\.(?:tar|enc)(?:\.gz)?$/iD', $parts[0]['name'], $extension);
        $id = $queued['id'] ?? bin2hex(random_bytes(16));
        $stamp = str_replace('-', '', substr($folder, 0, 19));
        $state = ['id' => $id, 'signature' => $signature, 'root' => $this->root, 'folder' => $folder, 'parts' => $parts,
            'base' => "chestnov_{$stamp}_{$id}" . strtolower($extension[0]), 'index' => 0, 'verified' => 0, 'total' => $total];
        $state += $queued;
        self::save($state);
        return $this->progress($state);
    }

    private function staged(array $state, int $index): string
    {
        return $this->directory . '/.chestnov-' . $state['id'] . '-' . $index . '.part';
    }

    private function progress(array $state): array
    {
        clearstatcache();
        $stage = $this->staged($state, $state['index'] ?? 0);
        $bytes = ($state['verified'] ?? 0) + (is_file($stage) ? filesize($stage) : 0);
        return ['id' => $state['id'], 'folder' => $state['folder'], 'bytes' => $bytes, 'total' => $state['total'] ?? 0, 'done' => false,
            'stopping' => self::stopping($state['id']),
            'paused' => empty($state['worker']) || !empty($state['error']), 'error' => $state['error'] ?? '',
            'retry' => ($state['retryAt'] ?? 0) > time() ? date('H:i:s', $state['retryAt']) : ''];
    }

    public function step(string $id): array
    {
        $state = self::state();
        if (!$state && $id !== '') {
            $result = self::finished()['result'] ?? [];
            if (($result['id'] ?? '') === $id) {
                return $result;
            }
        }
        if (!$state || $state['id'] !== $id || $state['root'] !== $this->root) {
            throw new RuntimeException('Папка или задание изменились. Обновите список копий.');
        }
        $index = $state['index'];
        if ($index < count($state['parts'])) {
            $part = $state['parts'][$index];
            $stage = $this->staged($state, $index);
            clearstatcache();
            if (is_link($stage)) {
                throw new RuntimeException('Недопустимый временный файл.');
            }
            $offset = is_file($stage) ? filesize($stage) : 0;
            if ($offset < $part['size']) {
                $length = min(self::CHUNK, $part['size'] - $offset);
                $chunk = fopen('php://temp/maxmemory:524288', 'w+b');
                try {
                    $this->disk->downloadRange($this->root . '/' . $state['folder'] . '/' . $part['name'], $offset, $length, $part['size'], $chunk);
                    if (ftell($chunk) !== $length || !rewind($chunk)) {
                        throw new RuntimeException('Получен неполный фрагмент тома.');
                    }
                    $file = fopen($stage, 'ab');
                    if (!$file) {
                        throw new RuntimeException('Не удалось открыть временный файл в каталоге резервных копий.');
                    }
                    try {
                        if (stream_copy_to_stream($chunk, $file) !== $length || !fflush($file)) {
                            throw new RuntimeException('Не удалось записать фрагмент. Проверьте свободное место.');
                        }
                    } finally {
                        fclose($file);
                    }
                } finally {
                    fclose($chunk);
                }
                return $this->progress($state);
            }
            if ($offset !== $part['size'] || hash_file('sha256', $stage) !== $part['hash']) {
                unlink($stage);
                throw new RuntimeException('Контрольная сумма тома не совпала. Продолжите, чтобы скачать том заново.');
            }
            if ($index === 0 && str_ends_with($state['base'], '.gz')) {
                $header = file_get_contents($stage, false, null, 0, 16);
                if (is_string($header) && strlen($header) === 16 && substr($header, 12, 2) === 'LN'
                    && unpack('vlast', substr($header, 14, 2))['last'] !== count($state['parts']) - 1) {
                    throw new RuntimeException('Количество томов на Диске отличается от заголовка архива Битрикса.');
                }
            }
            ++$state['index'];
            $state['verified'] += $part['size'];
            self::save($state);
            return $this->progress($state);
        }

        // Публикуем основной файл последним. link атомарно отказывает при коллизии имени.
        for ($i = count($state['parts']) - 1; $i >= 0; --$i) {
            $stage = $this->staged($state, $i);
            $target = $this->directory . '/' . $state['base'] . ($i ? '.' . $i : '');
            if (!is_file($stage) || is_link($stage)) {
                throw new RuntimeException('Временный том отсутствует. Отмените скачивание и начните заново.');
            }
            if (!@link($stage, $target) && !$this->sameFile($stage, $target)) {
                throw new RuntimeException('Не удалось разместить том без перезаписи. Проверьте права и поддержку жёстких ссылок.');
            }
        }
        $result = ['id' => $id, 'bytes' => $state['total'], 'total' => $state['total'], 'done' => true, 'base' => $state['base']];
        Option::set(Settings::ID, 'download_finished', json_encode(['signature' => $state['signature'], 'result' => $result], JSON_THROW_ON_ERROR));
        self::save([]);
        foreach (array_keys($state['parts']) as $i) {
            unlink($this->staged($state, $i));
        }
        Journal::record('Скачивание', 'Копия готова к восстановлению. ' . $state['base']);
        return $result;
    }

    private static function finished(): array
    {
        return json_decode(Option::get(Settings::ID, 'download_finished', '[]'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function sameFile(string $stage, string $target): bool
    {
        if (!is_file($target) || is_link($target)) {
            return false;
        }
        $a = stat($stage);
        $b = stat($target);
        return $a && $b && $a['ino'] !== 0 && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev'];
    }

    public function cancel(string $id): void
    {
        $state = self::state();
        if (!$state || !hash_equals($state['id'], $id)) {
            throw new RuntimeException('Задание изменилось. Обновите список.');
        }
        foreach (array_keys($state['parts'] ?? []) as $i) {
            $stage = $this->staged($state, $i);
            $target = $this->directory . '/' . $state['base'] . ($i ? '.' . $i : '');
            if (is_file($stage)) {
                if ($this->sameFile($stage, $target)) {
                    unlink($target);
                }
                unlink($stage);
            }
        }
        $last = self::finished();
        if ($last) {
            $last['hidden'] = true;
            Option::set(Settings::ID, 'download_finished', json_encode($last, JSON_THROW_ON_ERROR));
        }
        self::save([]);
    }
}
