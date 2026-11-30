<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit; }

spl_autoload_register(static function (string $class): void {
    $prefix = 'Chestnov\\YaDiskBackup\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/local/modules/chestnov.yadiskbackup/lib/' . strtolower(substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
