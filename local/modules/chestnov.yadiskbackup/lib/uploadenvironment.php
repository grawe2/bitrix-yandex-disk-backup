<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

final class UploadEnvironment
{
    public static function check(): void
    {
        if (PHP_VERSION_ID < 80200 || PHP_INT_SIZE < 8) {
            throw new RuntimeException('Для выгрузки нужен 64-разрядный PHP 8.2 или новее.');
        }
        foreach (['curl_init', 'curl_setopt_array', 'curl_setopt', 'curl_exec', 'curl_getinfo', 'curl_errno',
            'openssl_encrypt', 'openssl_decrypt'] as $function) {
            if (!function_exists($function)) {
                throw new RuntimeException("В текущем PHP недоступна функция $function. Проверьте расширения и disable_functions.");
            }
        }
        self::progressOption();
    }

    public static function progressOption(): int
    {
        if (defined('CURLOPT_XFERINFOFUNCTION')) {
            return CURLOPT_XFERINFOFUNCTION;
        }
        if (defined('CURLOPT_PROGRESSFUNCTION')) {
            return CURLOPT_PROGRESSFUNCTION;
        }
        throw new RuntimeException('В расширении cURL недоступны обработчики прогресса CURLOPT_XFERINFOFUNCTION и CURLOPT_PROGRESSFUNCTION.');
    }

    public static function summary(): string
    {
        $curl = function_exists('curl_version') ? (curl_version()['version'] ?? 'неизвестна версия') : 'версия недоступна';
        $summary = sprintf('PHP %s (%s, %d бит), cURL %s', PHP_VERSION, PHP_SAPI, PHP_INT_SIZE * 8, $curl);
        if (function_exists('ini_get')) {
            $summary .= ', memory_limit=' . ini_get('memory_limit') . ', max_execution_time=' . ini_get('max_execution_time');
        }
        return $summary . '.';
    }
}
