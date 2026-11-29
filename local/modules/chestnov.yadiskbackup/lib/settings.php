<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Application;
use InvalidArgumentException;
use RuntimeException;

final class Settings
{
    public const ID = 'chestnov.yadiskbackup';

    public static function read(): array
    {
        $defaults = ['active' => false, 'logging' => false, 'folder' => Option::get('main', 'server_name', ''), 'interval' => 60, 'keep' => 3, 'unlimited' => false, 'secret' => ''];
        $defaults['freshHours'] = 48;
        $stored = Option::get(self::ID, 'settings', '');
        return $stored === '' ? $defaults : json_decode($stored, true, 512, JSON_THROW_ON_ERROR) + $defaults;
    }

    public static function folder(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value === '.' || $value === '..' || strlen($value) > 240 || preg_match('~[\\\\/:\x00-\x1f\x7f]~', $value)) {
            throw new InvalidArgumentException('Укажите имя одной папки без слешей и двоеточий.');
        }
        return $value;
    }

    private static function key(): string
    {
        $configured = Configuration::getValue('crypto')['crypto_key'] ?? '';
        if (is_string($configured) && $configured !== '') {
            return hash_hkdf('sha256', $configured, 32, self::ID);
        }
        $directory = Application::getDocumentRoot() . '/local/php_interface';
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Укажите crypto_key в настройках Битрикса или разрешите запись в local/php_interface.');
        }
        $path = $directory . '/.chestnov_yadisk_key.php';
        $file = fopen($path, 'c+b');
        if (!$file) {
            throw new RuntimeException('Не удалось открыть файл ключа шифрования.');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException('Не удалось заблокировать файл ключа.');
            }
            $contents = stream_get_contents($file);
            if ($contents === '') {
                chmod($path, 0600);
                $key = random_bytes(32);
                $contents = "<?php exit; /* " . bin2hex($key) . " */\n";
                if (fwrite($file, $contents) !== strlen($contents) || !fflush($file)) {
                    throw new RuntimeException('Не удалось записать ключ шифрования.');
                }
            }
            if (!preg_match('~^<\?php exit; /\* ([a-f0-9]{64}) \*/\s*$~D', $contents, $match)) {
                throw new RuntimeException('Повреждён файл ключа шифрования.');
            }
            return hex2bin($match[1]);
        } finally {
            fclose($file);
        }
    }

    public static function seal(string $token): string
    {
        if (preg_match('/[\x00-\x20\x7f]/', $token) || strlen($token) > 2048 || $token === '') {
            throw new InvalidArgumentException('Проверьте формат токена.');
        }
        return self::encrypt($token);
    }

    public static function encrypt(string $value): string
    {
        $iv = random_bytes(12);
        $data = openssl_encrypt($value, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($data === false) {
            throw new RuntimeException('Не удалось защитить токен.');
        }
        return base64_encode($iv . $tag . $data);
    }

    public static function token(array $settings): string
    {
        return self::decrypt($settings['secret']);
    }

    public static function decrypt(string $value): string
    {
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) <= 28) {
            throw new RuntimeException('Введите токен Яндекс Диска.');
        }
        $token = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($token === false) {
            throw new RuntimeException('Не удалось расшифровать токен. Введите его заново.');
        }
        return $token;
    }
}
