<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

final class CloudCopies extends CloudCatalog
{
    public function __construct(private readonly MutableCatalog $disk, string $root)
    {
        parent::__construct($disk, $root);
    }

    public function moveToTrash(string $folder, string $expectedId): void
    {
        if ($expectedId === '' || !self::validFolder($folder)) {
            throw new \RuntimeException('Обновите список и выберите копию для удаления.');
        }
        $pending = DownloadState::pending();
        if ($pending && $pending['root'] === $this->root && $pending['folder'] === $folder) {
            throw new \RuntimeException('Для этой копии начато скачивание. Завершите или отмените его перед удалением.');
        }
        $path = $this->root . '/' . $folder;
        $info = $this->disk->info($path);
        if (!$this->complete($info) || ($info['resource_id'] ?? '') !== $expectedId) {
            throw new \RuntimeException('Копия изменилась или уже удалена. Обновите список.');
        }
        $this->disk->remove($path);
    }
}
