<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use RuntimeException;

final class BackupRetention implements RetentionPolicy
{
    public function __construct(private readonly MutableCatalog $disk, private readonly string $owner, private readonly ?\Closure $checkpoint = null) {}

    public function rotate(string $root, int $limit, string $current): void
    {
        $owned = [];
        foreach ($this->disk->children($root) as $item) {
            $props = $item['custom_properties'] ?? [];
            if ($item['type'] === 'dir' && ($props['chestnov_owner'] ?? '') === $this->owner && ($props['chestnov_complete'] ?? '') === 'Y'
                && CloudCatalog::validFolder($item['name'])) {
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
            $db = Application::getConnection();
            $lock = DownloadState::LOCK;
            if (!$db->lock($lock, 0)) {
                continue;
            }
            try {
                $download = DownloadState::pending();
                if ($download && $download['root'] . '/' . $download['folder'] === $path) {
                    continue;
                }
                $info = $this->disk->info($path);
                $properties = $info['custom_properties'] ?? [];
                if (($info['resource_id'] ?? null) !== $id || ($properties['chestnov_owner'] ?? '') !== $this->owner
                    || ($properties['chestnov_complete'] ?? '') !== 'Y') {
                    throw new RuntimeException('Папка изменилась до очистки. Повторите проверку.');
                }
                $this->checkpoint?->__invoke();
                $this->disk->remove($path);
            } finally {
                $db->unlock($lock);
            }
        }
    }
}
