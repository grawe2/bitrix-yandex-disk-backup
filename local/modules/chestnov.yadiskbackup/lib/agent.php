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
        Option::set(Settings::ID, 'agent_seen', (string)time());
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
            if (UploadJob::pending($job) && UploadJob::cancelRequested($job)) {
                UploadJob::cancel($job);
                self::status($job['source'], $job['message']);
                return self::CALLBACK;
            }
            if (in_array($job['state'] ?? '', ['retry', 'publishing'], true) && $job['nextTry'] > time()) {
                $GLOBALS['pPERIOD'] = max(1, $job['nextTry'] - time());
                return self::CALLBACK;
            }
            if (($job['state'] ?? '') === 'cancelled') {
                try {
                    $latest = Backups::latest();
                } catch (RuntimeException) {
                    return self::CALLBACK;
                }
                if (($job['fingerprint'] ?? '') === $latest['fingerprint']
                    || (empty($job['fingerprint']) && max(array_column($latest['parts'], 'mtime')) <= $job['cancelledAt'])) {
                    return self::CALLBACK;
                }
            }
            if (!UploadJob::pending($job)) {
                $job = UploadJob::create('Агент', $settings, $job);
                UploadJob::save($job);
            }
            $stage = 'Проверка среды PHP агента';
            $environment = '';
            $publicationNotice = ($job['state'] ?? '') === 'publishing' ? $job['message'] : null;
            try {
                $environment = ' ' . UploadEnvironment::summary();
                UploadEnvironment::check();
                $stage = 'Открытие подключения к Диску';
                $disk ??= new Disk(Settings::token($settings));
                $onStage = static function (string $current) use (&$stage): void {
                    $stage = $current;
                };
                $done = UploadJob::step($job, $settings, $disk, $onStage);
                if (!$done && UploadJob::cancelRequested($job)) {
                    UploadJob::cancel($job);
                } elseif (!$done) {
                    $GLOBALS['pPERIOD'] = 15;
                }
            } catch (Throwable $e) {
                if (UploadJob::cancelRequested($job)) {
                    UploadJob::cancel($job);
                } elseif ($e instanceof UploadPending) {
                    $job['state'] = 'publishing';
                    $job['message'] = $e->getMessage();
                    $job['speed'] = 0;
                    $job['nextTry'] = time() + 15;
                    $GLOBALS['pPERIOD'] = 15;
                    UploadJob::save($job);
                    if ($job['message'] === $publicationNotice) {
                        return self::CALLBACK;
                    }
                } else {
                    $code = $e->getCode();
                    $message = Journal::failure($stage, $e) . $environment;
                    if ($e instanceof FolderNotReady
                        || ($e instanceof RuntimeException && ($code < 0 || in_array($code, [408, 425, 429, 500, 502, 503, 504], true)))) {
                        $attempt = min(6, ($job['retries'] ?? 0) + 1);
                        $delay = min(900, 30 * (2 ** ($attempt - 1)));
                        $job['state'] = 'retry';
                        $job['retries'] = $attempt;
                        $job['nextTry'] = time() + $delay;
                        $GLOBALS['pPERIOD'] = $delay;
                        $job['message'] = "$message Агент продолжит выгрузку не раньше " . date('H:i:s', $job['nextTry']) . '.';
                    } else {
                        $job['state'] = 'error';
                        $job['message'] = 'Ошибка. ' . $message;
                    }
                    UploadJob::save($job);
                }
            }
            self::status($job['source'], $job['message'], in_array($job['state'], ['retry', 'error'], true));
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
            $previous = UploadJob::read();
            if (UploadJob::pending($previous)) {
                return 'Выгрузка уже выполняется.';
            }
            if ($settings['secret'] === '') {
                return 'Ошибка. Введите и сохраните токен Яндекс Диска.';
            }
            $job = UploadJob::create($source, $settings, $previous);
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

    public static function cancel(string $id): string
    {
        $db = Application::getConnection();
        $control = Settings::ID . '.control';
        if (!$db->lock($control, 1)) {
            throw new RuntimeException('Повторите отмену через секунду.');
        }
        try {
            $job = UploadJob::read();
            if (!UploadJob::pending($job) || $id !== UploadJob::id($job)) {
                return 'Состояние задания изменилось.';
            }
            Option::set(Settings::ID, 'upload_cancel', $id);
            // Сетевой PUT удерживает основную блокировку. Обработчик прогресса увидит запрос отмены.
            if (!$db->lock(Settings::ID, 0)) {
                return 'Останавливаем выгрузку…';
            }
            try {
                $job = UploadJob::read();
                if (!UploadJob::pending($job) || $id !== UploadJob::id($job)) {
                    return 'Состояние задания изменилось.';
                }
                UploadJob::cancel($job);
                self::status($job['source'], $job['message']);
                return $job['message'];
            } finally {
                $db->unlock(Settings::ID);
            }
        } finally {
            $db->unlock($control);
        }
    }

    private static function status(string $source, string $message, bool $error = false): void
    {
        Option::set(Settings::ID, 'status', date('d.m.Y H:i:s') . ' — ' . $message);
        Journal::record($source, $message, $error);
    }
}
