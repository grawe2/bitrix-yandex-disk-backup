<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

final class DownloadFiles
{
    public function __construct(private readonly string $directory) {}

    public function status(): ?array
    {
        $state = DownloadState::read();
        if ($state) {
            return $this->progress($state);
        }
        $last = DownloadState::finished();
        $result = $last['result'] ?? null;
        return $result && empty($last['hidden']) && is_file($this->directory . '/' . $result['base']) ? $result : null;
    }

    public function staged(array $state, int $index): string
    {
        return $this->directory . '/.chestnov-' . $state['id'] . '-' . $index . '.part';
    }

    public function progress(array $state): array
    {
        clearstatcache();
        $stage = $this->staged($state, $state['index'] ?? 0);
        $bytes = ($state['verified'] ?? 0) + (is_file($stage) ? filesize($stage) : 0);
        return ['id' => $state['id'], 'folder' => $state['folder'], 'bytes' => $bytes, 'total' => $state['total'] ?? 0, 'done' => false,
            'stopping' => DownloadState::stopping($state['id']),
            'paused' => empty($state['worker']) || !empty($state['error']), 'error' => $state['error'] ?? '',
            'retry' => ($state['retryAt'] ?? 0) > time() ? date('H:i:s', $state['retryAt']) : ''];
    }

    public function sameFile(string $stage, string $target): bool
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
        $state = DownloadState::read();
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
        $last = DownloadState::finished();
        if ($last) {
            $last['hidden'] = true;
            DownloadState::saveFinished($last);
        }
        DownloadState::save([]);
    }
}
