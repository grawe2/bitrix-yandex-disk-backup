<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;

final class DownloadState
{
    public const LOCK = Settings::ID . '.download';

    public static function read(): array
    {
        // После получения блокировки читаем актуальное состояние, в том числе при удалении копии из другой вкладки.
        $row = Application::getConnection()->query(
            "SELECT VALUE FROM b_option WHERE MODULE_ID = 'chestnov.yadiskbackup' AND NAME = 'download'"
        )->fetch();
        return $row ? json_decode((string)reset($row), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public static function save(array $state): void
    {
        Option::set(Settings::ID, 'download', json_encode($state, JSON_THROW_ON_ERROR));
    }

    public static function pending(): ?array
    {
        $state = self::read();
        return $state ? ['folder' => $state['folder'], 'id' => $state['id'], 'root' => $state['root']] : null;
    }

    public static function stopping(string $id): bool
    {
        $row = Application::getConnection()->query(
            "SELECT VALUE FROM b_option WHERE MODULE_ID = 'chestnov.yadiskbackup' AND NAME = 'download_cancel'"
        )->fetch();
        return $row && reset($row) === $id;
    }

    public static function markStopping(string $id): void
    {
        Option::set(Settings::ID, 'download_cancel', $id);
    }

    public static function finished(): array
    {
        return json_decode(Option::get(Settings::ID, 'download_finished', '[]'), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function saveFinished(array $record): void
    {
        Option::set(Settings::ID, 'download_finished', json_encode($record, JSON_THROW_ON_ERROR));
    }
}
