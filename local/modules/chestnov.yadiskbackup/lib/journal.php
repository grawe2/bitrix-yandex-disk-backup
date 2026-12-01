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
        try {
            if (!Settings::read()['logging']) {
                return;
            }
            $logger = new EventLogger(Settings::ID, self::EVENT, static fn() => [
                'ITEM_ID' => $operation,
                'DESCRIPTION' => $message,
            ]);
            $logger->log($error ? 'error' : 'info', $message);
        } catch (\Throwable) {
            // Сбой необязательного журнала не должен прерывать передачу или менять её результат.
            if (function_exists('error_log')) {
                error_log(Settings::ID . ': не удалось записать событие в журнал Битрикса.');
            }
        }
    }

    public static function failure(string $stage, \Throwable $error): string
    {
        $type = get_debug_type($error);
        $origin = basename($error->getFile()) . ', строка ' . $error->getLine();
        $detail = '';
        $message = $error->getMessage();
        // Произвольные исключения могут содержать SQL, токен или адрес загрузки с подписью.
        if (dirname($error->getFile()) === __DIR__
            && in_array($type, [\RuntimeException::class, \InvalidArgumentException::class, \UnexpectedValueException::class, FolderNotReady::class], true)) {
            $detail = $message;
        } elseif ($error instanceof \JsonException) {
            $detail = 'Ошибка обработки JSON, код ' . (int)$error->getCode() . '.';
        } elseif ($error instanceof \Bitrix\Main\DB\SqlQueryException) {
            $detail = 'Не удалось выполнить запрос к базе данных Битрикса.';
            if (preg_match('/Mysql query error:\s*\((\d{1,5})\)/i', $message, $match)) {
                $detail .= ' Код MySQL ' . $match[1] . '.';
            }
        } elseif ($error instanceof \TypeError && preg_match(
            '~^([\w\\\\:]+)\(\): Argument #(\d+) \(\$\w+\) must be of type ([\w\\\\|?&]+), ([\w\\\\]+) given~', $message, $match
        )) {
            $detail = "$match[1](), аргумент $match[2]: ожидается $match[3], получен $match[4].";
        } elseif ($error instanceof \TypeError && preg_match(
            '~^([\w\\\\:]+)\(\): Return value must be of type ([\w\\\\|?&]+), ([\w\\\\]+) returned$~D', $message, $match
        )) {
            $detail = "$match[1](): ожидается результат $match[2], получен $match[3].";
        } elseif ($error instanceof \Error && preg_match(
            '~^(?:Call to undefined (?:function|method) [\w\\\\:]+\(\)|(?:Class|Interface|Trait) "[\w\\\\]+" not found|Undefined constant "[\w\\\\:]+")$~D', $message
        )) {
            $detail = $message . '.';
        } elseif ($error instanceof \ErrorException && str_contains($message, 'Permission denied')) {
            $detail = 'PHP отказал в доступе. Проверьте права пользователя, от которого выполняется операция.';
        }
        return "Этап «{$stage}». " . ($detail === '' ? '' : $detail . ' ') . "[$type, $origin]";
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
