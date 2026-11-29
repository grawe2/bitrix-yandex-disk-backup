<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

final class Transfer
{
    public function __construct(private readonly Disk $disk, private readonly string $owner) {}

    // Каждый вызов передаёт максимум один том. Подтверждённый прогресс хранится на Диске.
    public function step(string $root, string $directory, array $copy, ?int $limit): array
    {
        $this->disk->ensureRoot($root);
        $path = $this->destination($root, $copy);
        $uploaded = false;
        $total = count($copy['parts']);
        foreach ($copy['parts'] as $index => $part) {
            $remote = $path . '/' . $part['name'];
            $info = $this->disk->info($remote);
            if (($info['type'] ?? '') === 'file' && ($info['size'] ?? null) === $part['size']) {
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
                $this->disk->upload($remote, $stream, $part['size']);
            } finally {
                fclose($stream);
            }
            if (($this->disk->info($remote)['size'] ?? null) !== $part['size']) {
                throw new RuntimeException('Размер загруженного тома не совпал с исходным.');
            }
            $uploaded = true;
        }
        $base = $copy['parts'][0]['name'];
        if ((Backups::scan($directory)[$base]['fingerprint'] ?? null) !== $copy['fingerprint']) {
            throw new RuntimeException('Состав копии изменился во время передачи.');
        }
        $this->disk->tag($path, ['chestnov_complete' => 'Y']);
        if ($limit !== null) {
            $this->rotate($root, $limit, $path);
        }
        return [true, "Копия проверена. Томов: $total. Папка: $path"];
    }

    private function destination(string $root, array $copy): string
    {
        $props = ['chestnov_owner' => $this->owner, 'chestnov_backup' => $copy['fingerprint']];
        $base = $root . '/' . $copy['date'];
        foreach ([$base, $base . '_' . substr($copy['fingerprint'], 0, 16)] as $path) {
            $info = $this->disk->info($path);
            if (!$info) {
                $this->disk->mkdir($path);
                $this->disk->tag($path, $props);
                return $path;
            }
            if ($info['type'] === 'dir' && !array_diff_assoc($props, $info['custom_properties'] ?? [])) {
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
            $this->disk->remove($path);
        }
    }
}
