<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use Bitrix\Main\Diag\EventLogger;
use Bitrix\Main\EventLog\Internal\EventLogTable;

final class Journal
{
    private const EVENT = 'CHESTNOV_BACKUP_OPERATION';
    public const PAGE_SIZES = [10, 20, 50, 100, 200, 500];

    public static function record(string $operation, string $message, bool $error = false): void
    {
        if (!Settings::read()['logging']) {
            return;
        }
        try {
            $logger = new EventLogger(Settings::ID, self::EVENT, static fn() => [
                'ITEM_ID' => $operation,
                'DESCRIPTION' => $message,
            ]);
            $logger->log($error ? 'error' : 'info', $message);
        } catch (\Exception) {
            // Сбой необязательного журнала не должен прерывать передачу или менять её результат.
            error_log(Settings::ID . ': не удалось записать событие в журнал Битрикса.');
        }
    }

    public static function recent(): array
    {
        return self::page(1, 100)['entries'];
    }

    public static function clear(): void
    {
        Application::getConnection()->queryExecute(
            'DELETE FROM ' . EventLogTable::getTableName()
            . " WHERE MODULE_ID = '" . Settings::ID . "' AND AUDIT_TYPE_ID = '" . self::EVENT . "'"
        );
    }

    public static function page(mixed $number = 1, mixed $size = 10): array
    {
        $size = filter_var($size, FILTER_VALIDATE_INT);
        $size = in_array($size, self::PAGE_SIZES, true) ? $size : self::PAGE_SIZES[0];
        $filter = ['=MODULE_ID' => Settings::ID, '=AUDIT_TYPE_ID' => self::EVENT];
        $total = (int)EventLogTable::getCount($filter);
        $pages = max(1, (int)ceil($total / $size));
        $number = min($pages, max(1, (int)filter_var($number, FILTER_VALIDATE_INT)));
        $entries = EventLogTable::getList([
            'select' => ['TIMESTAMP_X', 'SEVERITY', 'ITEM_ID', 'DESCRIPTION'],
            'filter' => $filter,
            'order' => ['ID' => 'DESC'],
            'offset' => ($number - 1) * $size,
            'limit' => $size,
        ])->fetchAll();
        return compact('entries', 'total', 'number', 'pages', 'size');
    }
}
