<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use RuntimeException;
use Throwable;

final class Agent
{
    private const CALLBACK = '\\Chestnov\\YaDiskBackup\\Agent::run();';

    // CAgent — штатный интерфейс регистрации агента на хитах и cron.
    public static function schedule(int $seconds, bool $soon = false): void
    {
        $filter = ['MODULE_ID' => Settings::ID, 'NAME' => self::CALLBACK];
        $agent = \CAgent::GetList([], $filter)->Fetch();
        $next = ConvertTimeStamp(time() + ($soon ? 10 : $seconds), 'FULL');
        if ($agent) {
            $ok = \CAgent::Update((int)$agent['ID'], ['AGENT_INTERVAL' => $seconds, 'NEXT_EXEC' => $next]);
        } else {
            $ok = \CAgent::AddAgent(self::CALLBACK, Settings::ID, 'N', $seconds, '', 'Y', $next);
        }
        if (!$ok) {
            throw new RuntimeException('Не удалось сохранить расписание агента.');
        }
    }

    public static function run(): string
    {
        $settings = Settings::read();
        $GLOBALS['pPERIOD'] = $settings['interval'] * 60;
        if ($settings['secret'] !== '') {
            [$done] = self::execute($settings);
            if (!$done) {
                $GLOBALS['pPERIOD'] = 15;
            }
        }
        return self::CALLBACK;
    }

    public static function execute(array $settings): array
    {
        $db = Application::getConnection();
        if (!$db->lock(Settings::ID, 0)) {
            return [true, 'Выгрузка уже выполняется.'];
        }
        try {
            $root = '/' . Settings::folder($settings['folder']);
            $disk = new Disk(Settings::token($settings));
            $copy = Backups::latest();
            $owner = Option::get(Settings::ID, 'owner', '');
            if ($owner === '') {
                $owner = bin2hex(random_bytes(16));
                Option::set(Settings::ID, 'owner', $owner);
            }
            self::status('Проверяется копия ' . $copy['parts'][0]['name']);
            $result = (new Transfer($disk, $owner))->step($root, Backups::directory(), $copy, $settings['unlimited'] ? null : $settings['keep']);
            self::status($result[1]);
            return $result;
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Внутренняя ошибка. Проверьте журнал сервера и настройки модуля.';
            self::status('Ошибка. ' . $message);
            return [true, 'Ошибка. ' . $message];
        } finally {
            $db->unlock(Settings::ID);
        }
    }

    private static function status(string $message): void
    {
        Option::set(Settings::ID, 'status', date('d.m.Y H:i:s') . ' — ' . $message);
    }
}
