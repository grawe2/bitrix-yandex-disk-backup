<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use RuntimeException;

final class UploadJob
{
    public static function read(): array
    {
        // Option кеширует все настройки модуля при первом чтении в запросе.
        // После получения блокировки нужно увидеть последнее зафиксированное задание.
        $row = Application::getConnection()->query(
            "SELECT VALUE FROM b_option WHERE MODULE_ID = 'chestnov.yadiskbackup' AND NAME = 'upload_job'"
        )->fetch();
        return $row ? json_decode((string)reset($row), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public static function pending(array $job): bool
    {
        return in_array($job['state'] ?? '', ['queued', 'running', 'retry'], true);
    }

    public static function id(array $job): string
    {
        // Ранее созданные задания версии 1.1.0 ещё не имеют собственного ID.
        return $job ? ($job['id'] ?? substr(hash('sha256', $job['destination'] . $job['source']), 0, 32)) : '';
    }

    public static function cancelRequested(array $job): bool
    {
        $row = Application::getConnection()->query(
            "SELECT VALUE FROM b_option WHERE MODULE_ID = 'chestnov.yadiskbackup' AND NAME = 'upload_cancel'"
        )->fetch();
        return $row && reset($row) === self::id($job);
    }

    public static function cancel(array &$job): void
    {
        $job['state'] = 'cancelled';
        $job['cancelledAt'] = time();
        $job['message'] = 'Выгрузка отменена.';
        self::save($job);
    }

    public static function create(string $source, array $settings): array
    {
        return ['id' => bin2hex(random_bytes(16)), 'source' => $source, 'state' => 'queued', 'message' => 'В очереди. Ожидание запуска агента.',
            'archive' => '', 'bytes' => 0, 'total' => 0, 'volume' => 0, 'volumes' => 0,
            'destination' => self::destination($settings)];
    }

    public static function destination(array $settings): string
    {
        return hash('sha256', $settings['folder'] . "\0" . $settings['secret']);
    }

    public static function save(array $job): void
    {
        Option::set(Settings::ID, 'upload_job', json_encode($job, JSON_THROW_ON_ERROR));
    }

    public static function view(array $job, bool $active): array
    {
        $busy = self::pending($job);
        $state = $job['state'] ?? 'idle';
        $total = $job['total'] ?? 0;
        $bytes = $job['bytes'] ?? 0;
        $stopping = $busy && self::cancelRequested($job);
        return [
            'id' => self::id($job), 'canCancel' => $busy && !$stopping,
            'active' => $active, 'busy' => $busy, 'state' => $state,
            'message' => $stopping ? 'Останавливаем выгрузку…' : ($busy && !$active ? 'Выгрузка приостановлена. Для продолжения включите модуль.' :
                ($job['message'] ?? Option::get(Settings::ID, 'status', 'Выгрузка ещё не запускалась.'))),
            'archive' => $job['archive'] ?? '', 'volume' => $job['volume'] ?? 0, 'volumes' => $job['volumes'] ?? 0,
            'bytes' => $bytes, 'total' => $total,
            'percent' => $state === 'done' ? 100 : ($total > 0 ? min(99, (int)floor(100 * $bytes / $total)) : 0),
        ];
    }

    // Вызывается агентом под единой блокировкой выгрузки.
    public static function step(array &$job, array $settings, Disk $disk): bool
    {
        if ($job['destination'] !== self::destination($settings)) {
            throw new RuntimeException('Папка или токен изменились. Запустите новую выгрузку.');
        }
        $directory = Backups::directory();
        if ($job['archive'] === '') {
            $copy = Backups::latest();
            $job['archive'] = $copy['parts'][0]['name'];
            $job['fingerprint'] = $copy['fingerprint'];
            if (($job['previous']['fingerprint'] ?? '') === $job['fingerprint']) {
                $job['session'] = $job['previous']['session'];
            }
            unset($job['previous']);
            $job['volumes'] = count($copy['parts']);
            $job['total'] = array_sum(array_column($copy['parts'], 'size'));
        } else {
            $copy = Backups::scan($directory)[$job['archive']] ?? null;
            if (($copy['fingerprint'] ?? '') !== $job['fingerprint']) {
                throw new RuntimeException('Выбранная локальная копия исчезла или изменилась.');
            }
        }
        $job['state'] = 'running';
        $job['message'] = 'Проверка томов на Диске.';
        self::save($job);
        $checkpoint = static function () use (&$job): void {
            if (self::cancelRequested($job)) {
                throw new RuntimeException('Выгрузка отменена.');
            }
        };
        $disk->trackUpload($job['session'] ?? null, static function (array $session) use (&$job): void {
            $job['session'] = $session;
            self::save($job);
        });
        $lastWrite = 0.0;
        $progress = static function (int $bytes, int $volume) use (&$job, &$lastWrite, $checkpoint): void {
            $changed = $volume !== $job['volume'] || $job['message'] !== 'Идёт передача.';
            $job['volume'] = $volume;
            $job['bytes'] = $bytes;
            $job['message'] = 'Идёт передача.';
            $now = microtime(true);
            if ($changed || $now - $lastWrite >= 2.0) {
                $checkpoint();
                self::save($job);
                $lastWrite = $now;
            }
        };
        $owner = Option::get(Settings::ID, 'owner', '');
        if ($owner === '') {
            $owner = bin2hex(random_bytes(16));
            Option::set(Settings::ID, 'owner', $owner);
        }
        [$done, $message] = (new Transfer($disk, $owner, $checkpoint))->step('/' . Settings::folder($settings['folder']),
            $directory, $copy, $settings['unlimited'] ? null : $settings['keep'], $progress);
        unset($job['session'], $job['retries'], $job['nextTry']);
        if ($done) {
            $job['bytes'] = $job['total'];
            $job['volume'] = $job['volumes'];
            $job['state'] = 'done';
        }
        $job['message'] = $message;
        self::save($job);
        return $done;
    }
}
