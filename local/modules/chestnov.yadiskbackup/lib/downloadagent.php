<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use RuntimeException;

final class DownloadAgent
{
    public static function requestCancel(string $id, DownloadFiles $files): array
    {
        $db = Application::getConnection();
        $lock = DownloadState::LOCK;
        if ($db->lock($lock, 0)) {
            try {
                $files->cancel($id);
                return ['stopping' => false];
            } finally {
                $db->unlock($lock);
            }
        }
        $state = DownloadState::read();
        if ($id === '' || ($state['id'] ?? '') !== $id || empty($state['worker']) || !empty($state['error'])) {
            throw new RuntimeException('Обновите список копий и повторите отмену.');
        }
        DownloadState::markStopping($id);
        return ['stopping' => true];
    }

    // Вызывается под блокировкой скачивания. Браузер только ставит задание в очередь.
    public static function enqueue(string $root, string $folder, array $settings, DownloadFiles $files): array
    {
        if (!CloudCatalog::validFolder($folder)) {
            throw new RuntimeException('Выберите папку копии.');
        }
        $state = DownloadState::read();
        $destination = UploadJob::destination($settings);
        if ($state && ($state['root'] !== $root || $state['folder'] !== $folder || ($state['destination'] ?? $destination) !== $destination)) {
            throw new RuntimeException('Сначала отмените предыдущее скачивание.');
        }
        if (!empty($state['worker']) && empty($state['error'])) {
            return $files->progress($state);
        }
        $state += ['id' => bin2hex(random_bytes(16)), 'folder' => $folder, 'root' => $root];
        $state['destination'] = $destination;
        $state['worker'] = bin2hex(random_bytes(12));
        unset($state['error'], $state['retryAt']);
        $db = Application::getConnection();
        $db->startTransaction();
        try {
            if (!\CAgent::AddAgent(self::callback($state['worker']), Settings::ID, 'N', 5, '', 'Y', ConvertTimeStamp(time(), 'FULL'))) {
                throw new RuntimeException('Не удалось запланировать скачивание.');
            }
            DownloadState::save($state);
            $db->commitTransaction();
        } catch (\Throwable $e) {
            $db->rollbackTransaction();
            throw $e;
        }
        return $files->progress($state);
    }

    private static function callback(string $worker): string
    {
        return "\\Chestnov\\YaDiskBackup\\Download::run('$worker');";
    }

    public static function run(string $worker, ?DiskReader $disk = null): string
    {
        if (!preg_match('/^[a-f0-9]{24}$/D', $worker)) {
            return '';
        }
        $db = Application::getConnection();
        $lock = DownloadState::LOCK;
        $again = self::callback($worker);
        $GLOBALS['pPERIOD'] = 5;
        if (!$db->lock($lock, 0)) {
            return $again;
        }
        try {
            $state = DownloadState::read();
            if (($state['worker'] ?? '') !== $worker || !empty($state['error'])) {
                return '';
            }
            $settings = Settings::read();
            if (DownloadState::stopping($state['id'])) {
                (new DownloadFiles(Backups::directory()))->cancel($state['id']);
                return '';
            }
            if ($state['destination'] !== UploadJob::destination($settings)) {
                throw new RuntimeException('Папка или токен изменились. Отмените скачивание и запустите новое.');
            }
            $service = new Download($disk ?? new Disk(Settings::token($settings)), $state['root'], Backups::directory());
            $deadline = microtime(true) + 5;
            if (!isset($state['parts'])) {
                $progress = $service->prepare($state['folder'], $state);
                if ($progress['done']) {
                    return '';
                }
            }
            do {
                if (DownloadState::stopping($state['id'])) {
                    $service->cancel($state['id']);
                    return '';
                }
                $progress = $service->step($state['id']);
            } while (!$progress['done'] && microtime(true) < $deadline);
            return $progress['done'] ? '' : $again;
        } catch (\Throwable $e) {
            $state = DownloadState::read();
            if (($state['worker'] ?? '') !== $worker) {
                return '';
            }
            if (DownloadState::stopping($state['id'])) {
                (new DownloadFiles(Backups::directory()))->cancel($state['id']);
                return '';
            }
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Не удалось скачать копию.';
            if ($e->getCode() < 0 || in_array($e->getCode(), [408, 425, 429, 500, 502, 503, 504], true)) {
                $GLOBALS['pPERIOD'] = 60;
                $state['retryAt'] = time() + 60;
                DownloadState::save($state);
                return $again;
            }
            $state['error'] = $message;
            DownloadState::save($state);
            Journal::record('Скачивание', $message, true);
            return '';
        } finally {
            $db->unlock($lock);
        }
    }
}
