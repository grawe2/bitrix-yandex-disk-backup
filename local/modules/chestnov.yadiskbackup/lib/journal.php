<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Diag\EventLogger;
use Bitrix\Main\EventLog\Internal\EventLogTable;

final class Journal
{
    private const EVENT = 'CHESTNOV_BACKUP_OPERATION';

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
        return EventLogTable::getList([
            'select' => ['TIMESTAMP_X', 'SEVERITY', 'ITEM_ID', 'DESCRIPTION'],
            'filter' => ['=MODULE_ID' => Settings::ID, '=AUDIT_TYPE_ID' => self::EVENT],
            'order' => ['ID' => 'DESC'],
            'limit' => 100,
        ])->fetchAll();
    }
}
