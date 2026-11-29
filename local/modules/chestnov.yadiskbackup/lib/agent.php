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

    private static function find(): array|false
    {
        $filter = ['MODULE_ID' => Settings::ID, 'NAME' => self::CALLBACK];
        return \CAgent::GetList([], $filter)->Fetch();
    }

    public static function isActive(): bool
    {
        return Settings::read()['active'] === true && (self::find()['ACTIVE'] ?? 'N') === 'Y';
    }

    // Продолжение передачи меняет только расписание, сохраняя выбор администратора.
    public static function schedule(int $seconds, bool $soon = false, ?bool $active = null): void
    {
        $agent = self::find();
        $next = ConvertTimeStamp(time() + ($soon ? 10 : $seconds), 'FULL');
        if ($agent) {
            $fields = ['AGENT_INTERVAL' => $seconds, 'NEXT_EXEC' => $next];
            if ($active !== null) {
                $fields['ACTIVE'] = $active ? 'Y' : 'N';
            }
            $ok = \CAgent::Update((int)$agent['ID'], $fields);
        } else {
            $ok = \CAgent::AddAgent(self::CALLBACK, Settings::ID, 'N', $seconds, '', $active ? 'Y' : 'N', $next);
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
            [$done] = self::execute($settings, 'Агент');
            if (!$done) {
                $GLOBALS['pPERIOD'] = 15;
            }
        }
        return self::CALLBACK;
    }

    public static function execute(array $settings, string $source = 'Ручная выгрузка'): array
    {
        if (!self::isActive()) {
            return [true, 'Модуль выключен. Для выгрузки активируйте модуль и сохраните настройки.'];
        }
        $db = Application::getConnection();
        if (!$db->lock(Settings::ID, 0)) {
            Journal::record($source, 'Выгрузка уже выполняется.');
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
            self::status($source, 'Проверяется копия ' . $copy['parts'][0]['name']);
            $result = (new Transfer($disk, $owner))->step($root, Backups::directory(), $copy, $settings['unlimited'] ? null : $settings['keep']);
            self::status($source, $result[1]);
            return $result;
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Внутренняя ошибка. Проверьте журнал сервера и настройки модуля.';
            self::status($source, 'Ошибка. ' . $message, true);
            return [true, 'Ошибка. ' . $message];
        } finally {
            $db->unlock(Settings::ID);
        }
    }

    private static function status(string $source, string $message, bool $error = false): void
    {
        Option::set(Settings::ID, 'status', date('d.m.Y H:i:s') . ' — ' . $message);
        Journal::record($source, $message, $error);
    }
}
