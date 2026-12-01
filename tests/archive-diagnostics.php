<?php
declare(strict_types=1);

namespace Bitrix\Main {
    final class Application
    {
        public static string $root;
        public static function getDocumentRoot(): string { return self::$root; }
    }
}

namespace Bitrix\Main\Config {
    final class Option
    {
        private static array $values = [];
        public static function get(string $module, string $key, string $default): string { return self::$values[$key] ?? $default; }
        public static function set(string $module, string $key, string $value): void { self::$values[$key] = $value; }
    }
}

namespace {
    use Bitrix\Main\Application;
    use Chestnov\YaDiskBackup\Backups;

    if (PHP_SAPI !== 'cli') { exit; }
    require __DIR__ . '/bootstrap.php';

    function expectIssue(Closure $operation, string $reason): void
    {
        try {
            $operation();
        } catch (RuntimeException $error) {
            if (str_contains($error->getMessage(), $reason)) {
                return;
            }
            throw $error;
        }
        throw new LogicException("Ожидалась ошибка: $reason");
    }

    Application::$root = sys_get_temp_dir() . '/yadisk-diagnostics-' . bin2hex(random_bytes(6));
    $dir = Backups::directory();
    $latest = static fn(): array => Backups::latest();
    expectIssue($latest, 'каталог резервных копий');
    mkdir($dir, 0700, true);
    try {
        expectIssue($latest, 'нет локальных файлов');
        $head = $dir . '/sample.tar.gz';
        file_put_contents($head . '.1', 'B');
        expectIssue($latest, 'отсутствует основной файл');
        file_put_contents($head, '');
        expectIssue($latest, 'пустой том');
        file_put_contents($head, str_repeat('A', 12) . 'LN' . pack('v', 2));
        expectIssue($latest, 'указано томов: 3, найдено: 2');
        file_put_contents($head . '.2', 'C');
        expectIssue($latest, 'Нет подтверждённой готовой копии');
        Backups::recordSuccess(['arc_name' => $head]);
        $copy = $latest();
        Backups::checkReadable($copy, $dir);
        $sized = $copy;
        $sized['parts'][0]['size'] = 250 * 1048576;
        $sized['parts'][1]['size'] = 250 * 1048576;
        $sized['parts'][2]['size'] = 1048576;
        $summary = Backups::summary($sized);
        foreach (['sample.tar.gz', 'Томов — 3', '501,0 МиБ', '250,0 МиБ'] as $detail) {
            if (!str_contains($summary, $detail)) {
                throw new LogicException("Нет подробности в описании архива: $detail");
            }
        }
        file_put_contents($head . '.2', 'changed');
        expectIssue(static fn() => Backups::checkReadable($copy, $dir), 'Изменился том 3 из 3');
        unlink($head . '.2');
        expectIssue(static fn() => Backups::checkReadable($copy, $dir), 'Не удалось открыть том 3 из 3');
        echo "OK local archive diagnostics, readable and changed volumes, size summary\n";
    } finally {
        foreach (new DirectoryIterator($dir) as $entry) {
            if ($entry->isFile()) {
                unlink($entry->getPathname());
            }
        }
        rmdir($dir);
        rmdir(dirname($dir));
        rmdir(Application::$root);
    }
}
