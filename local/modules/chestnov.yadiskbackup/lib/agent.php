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
        $next = ConvertTimeStamp(time() + ($soon ? 0 : $seconds), 'FULL');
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

    public static function run(?Disk $disk = null): string
    {
        $settings = Settings::read();
        $GLOBALS['pPERIOD'] = $settings['interval'] * 60;
        if (!self::isActive() || $settings['secret'] === '') {
            return self::CALLBACK;
        }
        $db = Application::getConnection();
        if (!$db->lock(Settings::ID, 0)) {
            $GLOBALS['pPERIOD'] = 15;
            return self::CALLBACK;
        }
        try {
            $job = UploadJob::read();
            if (!UploadJob::pending($job)) {
                $job = UploadJob::create('Агент', $settings);
                UploadJob::save($job);
            }
            try {
                $done = UploadJob::step($job, $settings, $disk ?? new Disk(Settings::token($settings)));
                if (!$done) {
                    $GLOBALS['pPERIOD'] = 15;
                }
            } catch (Throwable $e) {
                $job['state'] = 'error';
                $job['message'] = 'Ошибка. ' . ($e instanceof RuntimeException ? $e->getMessage() : 'Проверьте настройки модуля и журнал сервера.');
                UploadJob::save($job);
            }
            self::status($job['source'], $job['message'], $job['state'] === 'error');
        } finally {
            $db->unlock(Settings::ID);
        }
        return self::CALLBACK;
    }

    public static function execute(array $settings, string $source = 'Ручная выгрузка'): array
    {
        return [true, self::enqueue($settings, $source)];
    }

    public static function enqueue(array $settings, string $source = 'Ручная выгрузка'): string
    {
        if (!self::isActive()) {
            return 'Модуль выключен. Для выгрузки активируйте модуль и сохраните настройки.';
        }
        $db = Application::getConnection();
        if (!$db->lock(Settings::ID, 0)) {
            Journal::record($source, 'Выгрузка уже выполняется.');
            return 'Выгрузка уже выполняется.';
        }
        try {
            if (UploadJob::pending(UploadJob::read())) {
                return 'Выгрузка уже выполняется.';
            }
            if ($settings['secret'] === '') {
                return 'Ошибка. Введите и сохраните токен Яндекс Диска.';
            }
            $job = UploadJob::create($source, $settings);
            $db->startTransaction();
            try {
                self::schedule($settings['interval'] * 60, soon: true);
                UploadJob::save($job);
                $db->commitTransaction();
            } catch (Throwable $e) {
                $db->rollbackTransaction();
                throw $e;
            }
            self::status($source, $job['message']);
            return $job['message'];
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
