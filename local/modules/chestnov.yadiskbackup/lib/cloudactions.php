<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use RuntimeException;

final class CloudActions
{
    public static function execute(string $command, array $config, string $folder, string $job, string $resourceId): ?array
    {
        if ($command === 'quota') {
            return (new Disk(Settings::token($config)))->quota();
        }
        $files = new DownloadFiles(Backups::directory());
        if ($command === 'status') {
            return $files->status();
        }
        if ($command === 'cancel') {
            return DownloadAgent::requestCancel($job, $files);
        }
        if ($command === 'step') {
            throw new RuntimeException('Обновите страницу для перехода к фоновому скачиванию.');
        }
        $root = '/' . Settings::folder($config['folder']);
        $token = Settings::token($config);
        if ($command === 'list') {
            $ids = (new CloudCatalog(new Disk($token), $root))->folderIds();
            return ['copies' => array_keys($ids), 'ids' => $ids, 'state' => $files->status()];
        }
        $db = Application::getConnection();
        if (!$db->lock(DownloadState::LOCK, 0)) {
            throw new RuntimeException('Идёт другой шаг скачивания. Повторите позже.');
        }
        try {
            return match ($command) {
                'start' => DownloadAgent::enqueue($root, $folder, $config, $files),
                'trash' => self::trash(new CloudCopies(new Disk($token), $root), $config, $folder, $resourceId),
                default => throw new RuntimeException('Неизвестная операция.'),
            };
        } finally {
            $db->unlock(DownloadState::LOCK);
        }
    }

    private static function trash(CloudCopies $catalog, array $config, string $folder, string $resourceId): array
    {
        $db = Application::getConnection();
        if (!$db->lock(Settings::ID, 0)) {
            throw new RuntimeException('Агент выполняет шаг выгрузки. Повторите удаление после его завершения.');
        }
        try {
            $catalog->moveToTrash($folder, $resourceId);
            $verified = json_decode(Option::get(Settings::ID, 'verified_copy', '[]'), true);
            if (($verified['folder'] ?? '') === $folder && $verified['destination'] === UploadJob::destination($config)) {
                Option::set(Settings::ID, 'verified_copy', '[]');
            }
            Journal::record('Удаление копии', "Копия $folder перемещена в корзину Яндекс Диска.");
            return ['removed' => $folder];
        } finally {
            $db->unlock(Settings::ID);
        }
    }
}
