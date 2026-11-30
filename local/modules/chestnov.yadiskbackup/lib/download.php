<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

final class Download
{
    private const CHUNK = 4 * 1024 * 1024;
    private readonly DownloadFiles $files;

    public function __construct(private readonly DiskReader $disk, private readonly string $root, private readonly string $directory)
    {
        $this->files = new DownloadFiles($directory);
    }

    public static function pending(): ?array
    {
        return DownloadState::pending();
    }

    public static function run(string $worker, ?DiskReader $disk = null): string
    {
        return DownloadAgent::run($worker, $disk);
    }

    public function enqueue(string $folder, array $settings): array
    {
        return DownloadAgent::enqueue($this->root, $folder, $settings, $this->files);
    }

    public function requestCancel(string $id): array
    {
        return DownloadAgent::requestCancel($id, $this->files);
    }

    public function cancel(string $id): void
    {
        $this->files->cancel($id);
    }

    public function status(): ?array
    {
        return $this->files->status();
    }

    public function start(string $folder): array
    {
        $state = DownloadState::read();
        if ($state) {
            if ($state['folder'] !== $folder || $state['root'] !== $this->root) {
                throw new RuntimeException('Сначала завершите или отмените текущее скачивание.');
            }
            return $this->files->progress($state);
        }
        return $this->prepare($folder, []);
    }

    public function prepare(string $folder, array $queued): array
    {
        $parts = (new CloudCatalog($this->disk, $this->root))->manifest($folder);
        $signature = hash('sha256', serialize([$this->root, $folder, $parts]));
        $last = DownloadState::finished();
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
                    DownloadState::saveFinished($last);
                    DownloadState::save([]);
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
        DownloadState::save($state);
        return $this->files->progress($state);
    }

    public function step(string $id): array
    {
        $state = DownloadState::read();
        if (!$state && $id !== '') {
            $result = DownloadState::finished()['result'] ?? [];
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
            $stage = $this->files->staged($state, $index);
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
                return $this->files->progress($state);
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
            DownloadState::save($state);
            return $this->files->progress($state);
        }

        // Публикуем основной файл последним. link атомарно отказывает при коллизии имени.
        for ($i = count($state['parts']) - 1; $i >= 0; --$i) {
            $stage = $this->files->staged($state, $i);
            $target = $this->directory . '/' . $state['base'] . ($i ? '.' . $i : '');
            if (!is_file($stage) || is_link($stage)) {
                throw new RuntimeException('Временный том отсутствует. Отмените скачивание и начните заново.');
            }
            if (!@link($stage, $target) && !$this->files->sameFile($stage, $target)) {
                throw new RuntimeException('Не удалось разместить том без перезаписи. Проверьте права и поддержку жёстких ссылок.');
            }
        }
        $result = ['id' => $id, 'bytes' => $state['total'], 'total' => $state['total'], 'done' => true, 'base' => $state['base']];
        DownloadState::saveFinished(['signature' => $state['signature'], 'result' => $result]);
        DownloadState::save([]);
        foreach (array_keys($state['parts']) as $i) {
            unlink($this->files->staged($state, $i));
        }
        Journal::record('Скачивание', 'Копия готова к восстановлению. ' . $state['base']);
        return $result;
    }
}
