<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use RuntimeException;

final class Transfer
{
    public function __construct(private readonly Disk $disk, private readonly string $owner, private readonly ?\Closure $checkpoint = null) {}

    // Каждый вызов передаёт максимум один том. Подтверждённый прогресс хранится на Диске.
    public function step(string $root, string $directory, array $copy, ?int $limit, ?\Closure $progress = null): array
    {
        $this->disk->ensureRoot($root);
        $hashes = [];
        $localHash = function (array $part) use ($directory, &$hashes): string {
            $name = $part['name'];
            if (!isset($hashes[$name])) {
                $this->checkpoint?->__invoke();
                $hashes[$name] = hash_file('sha256', $directory . '/' . $name)
                    ?: throw new RuntimeException('Не удалось вычислить SHA-256 локального тома.');
            }
            return $hashes[$name];
        };
        $catalog = new CloudCopies($this->disk, $root);
        $sizes = array_column($copy['parts'], 'size');
        foreach ($catalog->copies() as $folder) {
            $this->checkpoint?->__invoke();
            try {
                $existing = $catalog->manifest($folder);
            } catch (\UnexpectedValueException) {
                continue;
            }
            if (array_column($existing, 'size') !== $sizes
                || array_column($existing, 'hash') !== array_map($localHash, $copy['parts'])) {
                continue;
            }
            $this->checkSource($directory, $copy);
            $this->checkpoint?->__invoke();
            $path = $root . '/' . $folder;
            if ($limit !== null && ($this->disk->info($path)['custom_properties']['chestnov_owner'] ?? '') === $this->owner) {
                $this->rotate($root, $limit, $path);
            }
            return [true, "Копия уже есть на Диске. Размеры и SHA-256 всех томов совпадают. Папка: $path", $folder];
        }
        $contentHash = static fn(): string => hash('sha256', implode('', array_map($localHash, $copy['parts'])));
        $path = $this->destination($root, $copy, $contentHash);
        $files = [];
        foreach ($this->disk->children($path) as $file) {
            $files[$file['name']] = $file;
        }
        $missing = [];
        foreach ($copy['parts'] as $index => $part) {
            $info = $files[$part['name']] ?? [];
            if (($info['type'] ?? '') !== 'file' || ($info['size'] ?? null) !== $part['size']
                || ($info['sha256'] ?? '') !== $localHash($part)) {
                $missing[$index] = $part['size'];
            }
        }
        $needed = array_sum($missing);
        if ($needed > 0 && ($free = $this->disk->freeBytes()) < $needed) {
            $short = number_format((int)ceil(($needed - $free) / 1048576), 0, ',', ' ');
            throw new RuntimeException("Недостаточно места на Яндекс Диске. Для оставшихся томов освободите ещё $short МиБ.", 507);
        }
        if (($this->disk->info($path)['custom_properties']['chestnov_complete'] ?? '') === 'Y') {
            $this->disk->tag($path, ['chestnov_complete' => 'N']);
        }
        $uploaded = false;
        $total = count($copy['parts']);
        $confirmed = 0;
        foreach ($copy['parts'] as $index => $part) {
            $this->checkpoint?->__invoke();
            $remote = $path . '/' . $part['name'];
            if (!isset($missing[$index])) {
                $confirmed += $part['size'];
                continue;
            }
            if ($uploaded) {
                return [false, "Передано томов: $index из $total. Папка: $path"];
            }
            $stream = fopen($directory . '/' . $part['name'], 'rb');
            if ($stream === false) {
                throw new RuntimeException('Не удалось открыть том резервной копии.');
            }
            try {
                $stat = fstat($stream);
                if ($stat['size'] !== $part['size'] || $stat['mtime'] !== $part['mtime']) {
                    throw new RuntimeException('Локальный архив изменился. Повторите проверку.');
                }
                $onBytes = $progress === null ? null : static fn(int $sent) => $progress($confirmed + $sent, $index + 1);
                $this->disk->upload($remote, $stream, $part['size'], $onBytes);
            } finally {
                fclose($stream);
            }
            $this->checkpoint?->__invoke();
            $this->verifyPart($part, $this->disk->info($remote), $localHash);
            $uploaded = true;
            $confirmed += $part['size'];
            if ($progress !== null) {
                $progress($confirmed, $index + 1);
            }
        }
        $this->checkSource($directory, $copy);
        $remaining = array_column($copy['parts'], null, 'name');
        foreach ($this->disk->children($path) as $item) {
            $name = $item['name'];
            if (!isset($remaining[$name])) {
                throw new RuntimeException("В папке копии на Диске обнаружен неожиданный файл: $name.");
            }
            $this->verifyPart($remaining[$name], $item, $localHash);
            unset($remaining[$name]);
        }
        if ($remaining) {
            throw new RuntimeException('На Диске отсутствует том ' . array_key_first($remaining) . '.');
        }
        $hash = $contentHash();
        $this->checkpoint?->__invoke();
        $this->disk->tag($path, ['chestnov_complete' => 'Y', 'chestnov_parts' => (string)$total, 'chestnov_content' => $hash]);
        if ($limit !== null) {
            $this->rotate($root, $limit, $path);
        }
        return [true, "Размеры и SHA-256 всех томов совпадают. Проверено томов: $total. Папка: $path", basename($path)];
    }

    private function verifyPart(array $part, array $stored, \Closure $localHash): void
    {
        $name = $part['name'];
        if (($stored['type'] ?? '') !== 'file' || !is_int($stored['size'] ?? null)) {
            throw new RuntimeException("Диск не подтвердил наличие файла и размер тома $name.");
        }
        if ($stored['size'] !== $part['size']) {
            throw new RuntimeException("Размер тома $name не совпал: на сайте {$part['size']} байт, на Диске {$stored['size']} байт.");
        }
        if (($stored['sha256'] ?? '') !== $localHash($part)) {
            throw new RuntimeException("Диск не подтвердил SHA-256 тома $name.");
        }
    }

    private function checkSource(string $directory, array $copy): void
    {
        $base = $copy['parts'][0]['name'];
        if ((Backups::scan($directory)[$base]['fingerprint'] ?? null) !== $copy['fingerprint']) {
            throw new RuntimeException('Состав копии изменился во время передачи.');
        }
    }

    private function destination(string $root, array $copy, \Closure $contentHash): string
    {
        $props = ['chestnov_owner' => $this->owner, 'chestnov_backup' => $copy['fingerprint']];
        $base = $root . '/' . $copy['date'];
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $path = match ($attempt) {
                0 => $base,
                1 => $base . '_' . substr($copy['fingerprint'], 0, 16),
                2 => $base . '_' . substr($contentHash(), 0, 16),
            };
            $info = $this->disk->info($path);
            if (!$info) {
                $this->disk->mkdir($path);
                $this->disk->tag($path, $props);
                return $path;
            }
            $saved = $info['custom_properties'] ?? [];
            if ($info['type'] === 'dir' && !array_diff_assoc($props, $saved)
                && (($saved['chestnov_complete'] ?? '') !== 'Y' || ($saved['chestnov_content'] ?? '') === $contentHash())) {
                return $path;
            }
        }
        throw new RuntimeException('Имена папок копии уже заняты на Диске.');
    }

    private function rotate(string $root, int $limit, string $current): void
    {
        $owned = [];
        foreach ($this->disk->children($root) as $item) {
            $props = $item['custom_properties'] ?? [];
            if ($item['type'] === 'dir' && ($props['chestnov_owner'] ?? '') === $this->owner && ($props['chestnov_complete'] ?? '') === 'Y'
                && preg_match('/^\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d(?:_[0-9a-f]{16})?$/D', $item['name'])) {
                $owned[$root . '/' . $item['name']] = $item['resource_id'] ?? null;
            }
        }
        if (!isset($owned[$current])) {
            return;
        }
        ksort($owned, SORT_STRING);
        $expired = array_slice($owned, 0, max(0, count($owned) - $limit), true);
        foreach ($expired as $path => $id) {
            if ($path === $current || !$id) {
                continue;
            }
            $info = $this->disk->info($path);
            if (($info['resource_id'] ?? null) !== $id || ($info['custom_properties']['chestnov_owner'] ?? '') !== $this->owner) {
                throw new RuntimeException('Папка изменилась до очистки. Повторите проверку.');
            }
            $db = Application::getConnection();
            $lock = Settings::ID . '.download';
            if (!$db->lock($lock, 0)) {
                continue;
            }
            try {
                $download = Download::pending();
                if ($download && $download['root'] . '/' . $download['folder'] === $path) {
                    continue;
                }
                $this->checkpoint?->__invoke();
                $this->disk->remove($path);
            } finally {
                $db->unlock($lock);
            }
        }
    }
}
