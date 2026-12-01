<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup {
    // Учитываем только чтение локального файла классом Transfer, отдельно от отправки потока.
    function hash_file(string $algorithm, string $path): string|false
    {
        ++$GLOBALS['localHashReads'];
        return \hash_file($algorithm, $path);
    }
}

namespace {
    use Chestnov\YaDiskBackup\{Backups, Disk, Transfer, UploadPending};

    if (PHP_SAPI !== 'cli') { exit; }
    require __DIR__ . '/bootstrap.php';

    final class HashTestDisk extends Disk
    {
        public array $nodes = [];
        public array $puts = [];
        public bool $acceptAsynchronously = false;
        public array $pending = [];

        public function __construct() {}
        public function freeBytes(): int { return PHP_INT_MAX; }
        public function info(string $path): array { return $this->nodes[$path] ?? []; }
        public function mkdir(string $path): void
        {
            $this->nodes[$path] = ['name' => basename($path), 'type' => 'dir', 'resource_id' => $path];
        }
        public function tag(string $path, array $properties): void
        {
            $this->nodes[$path]['custom_properties'] = $properties + ($this->nodes[$path]['custom_properties'] ?? []);
        }
        public function children(string $path): iterable
        {
            foreach ($this->nodes as $filePath => $entry) {
                if (dirname($filePath) === $path) { yield $entry; }
            }
        }
        public function addFile(string $path, string $bytes): void
        {
            $this->nodes[$path] = ['name' => basename($path), 'type' => 'file', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
        public function upload(string $path, $stream, int $size, ?Closure $progress = null): void
        {
            $this->puts[] = $path;
            $bytes = stream_get_contents($stream);
            if ($this->acceptAsynchronously) {
                $this->pending = [$path, $bytes];
                throw new UploadPending('HTTP 202', hash('sha256', $bytes));
            }
            $this->addFile($path, $bytes);
        }
    }

    function requireResult(bool $condition, string $message): void
    {
        if (!$condition) { throw new LogicException($message); }
    }

    $dir = sys_get_temp_dir() . '/yadisk-hash-work-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    try {
        $name = 'site_20261201_020000_full.tar';
        $n = 27;
        $root = '/test';
        $owner = str_repeat('a', 32);
        for ($i = 0; $i < $n; ++$i) {
            file_put_contents("$dir/$name" . ($i ? ".$i" : ''), 'abc');
        }
        $copy = Backups::scan($dir)[$name];
        foreach ([false, true] as $async) {
            $disk = new HashTestDisk();
            $disk->acceptAsynchronously = $async;
            $GLOBALS['localHashReads'] = 0;
            $state = [];
            $done = false;
            for ($step = 0; !$done && $step <= $n; ++$step) {
                try {
                    [$done] = (new Transfer($disk, $owner))->step($root, $dir, $copy, null, verifiedHashes: $state);
                } catch (UploadPending $pending) {
                    requireResult($async && count($disk->pending) === 2, 'Неожиданное ожидание публикации.');
                    $disk->addFile(...$disk->pending);
                    $disk->pending = [];
                }
                $state = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            }
            $expected = $async ? $n : 2 * $n;
            requireResult($done && count($disk->puts) === $n && $GLOBALS['localHashReads'] === $expected,
                'Повторное хеширование томов при загрузке в пустую папку.');
            $status = $async ? '202' : '201';
            echo "OK $n volumes, HTTP $status: $expected file hash reads in Transfer\n";
        }
        // Полная копия с теми же именами, размерами и mtime, но другими байтами.
        $disk = new HashTestDisk();
        $disk->mkdir($root);
        $oldFolder = $root . '/' . $copy['date'];
        $disk->mkdir($oldFolder);
        $disk->tag($oldFolder, [
            'chestnov_complete' => 'Y', 'chestnov_owner' => $owner, 'chestnov_backup' => $copy['fingerprint'],
            'chestnov_content' => hash('sha256', str_repeat(hash('sha256', 'old'), $n))
        ]);
        foreach ($copy['parts'] as $part) { $disk->addFile($oldFolder . '/' . $part['name'], 'old'); }

        $GLOBALS['localHashReads'] = 0;
        $state = [];
        for ($i = 0; $i < $n; ++$i) {
            [$done] = (new Transfer($disk, $owner))->step($root, $dir, $copy, null, verifiedHashes: $state);
            requireResult($done === ($i === $n - 1), 'Ожидался один том за запуск.');
            $state = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        }
        requireResult(count($disk->puts) === $n && $GLOBALS['localHashReads'] <= 3 * $n, 'Повторное чтение всех предыдущих томов.');
        requireResult($disk->info("$oldFolder/$name")['sha256'] === hash('sha256', 'old'), 'Изменена старая копия.');
        echo "OK $n volumes with a matching-size older backup: {$GLOBALS['localHashReads']} local SHA-256 reads\n";

        // Завершённый локальный файл меняется между шагами с сохранением размера и времени.
        $disk = new HashTestDisk();
        $state = [];
        for ($i = 0; $i < $n - 1; ++$i) {
            (new Transfer($disk, $owner))->step($root, $dir, $copy, null, verifiedHashes: $state);
        }
        $mtime = $copy['parts'][0]['mtime'];
        file_put_contents("$dir/$name", 'new');
        touch("$dir/$name", $mtime);
        try {
            (new Transfer($disk, $owner))->step($root, $dir, $copy, null, verifiedHashes: $state);
            throw new LogicException('Изменение локальных байтов не обнаружено.');
        } catch (RuntimeException $error) {
            requireResult(str_contains($error->getMessage(), 'SHA-256'), 'Неверная причина отказа.');
        }
        requireResult(($disk->info($oldFolder)['custom_properties']['chestnov_complete'] ?? '') !== 'Y', 'Ошибка привела к публикации.');
        [$done] = (new Transfer($disk, $owner))->step($root, $dir, $copy, null, verifiedHashes: $state);
        requireResult($done && count($disk->puts) === $n + 1 && end($disk->puts) === "$oldFolder/$name", 'Повтор не исправил изменившийся том.');
        echo "OK final verification catches changed bytes and retry repairs one volume\n";

        // Даже сохранённое совпадение сумм с законченной копией не заменяет свежую проверку.
        file_put_contents("$dir/$name", 'xyz');
        touch("$dir/$name", $mtime);
        $prior = $disk->info($oldFolder);
        [$done] = (new Transfer($disk, $owner))->step($root, $dir, $copy, null, verifiedHashes: $state);
        requireResult(!$done && $disk->info($oldFolder) === $prior && dirname(end($disk->puts)) !== $oldFolder,
            'Устаревшая сумма могла подтвердить или перезаписать готовую копию.');
        echo "OK same-size, same-mtime update preserves the previous completed backup\n";
    } finally {
        foreach (new DirectoryIterator($dir) as $entry) {
            if ($entry->isFile()) { unlink($entry->getPathname()); }
        }
        rmdir($dir);
    }
}
