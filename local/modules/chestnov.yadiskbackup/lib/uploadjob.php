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
        return in_array($job['state'] ?? '', ['queued', 'running', 'publishing', 'retry'], true);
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

    public static function create(string $source, array $settings, array $previous = []): array
    {
        $job = ['id' => bin2hex(random_bytes(16)), 'source' => $source, 'state' => 'queued', 'message' => 'В очереди. Ожидание запуска агента.',
            'archive' => '', 'bytes' => 0, 'total' => 0, 'volume' => 0, 'volumes' => 0,
            'destination' => self::destination($settings)];
        if (isset($previous['fingerprint']) && ($previous['destination'] ?? '') === $job['destination']
            && (!empty($previous['session']) || !empty($previous['createdFolder']))) {
            $job['previous'] = array_intersect_key($previous, array_flip(['fingerprint', 'session', 'createdFolder']));
        }
        return $job;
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
        $now = time();
        $advanced = $job['advancedAt'] ?? 0;
        $speed = $state === 'running' && $advanced && $now - $advanced < 15 ? ($job['speed'] ?? 0) : 0;
        $telemetry = [];
        if ($speed > 0) {
            $telemetry[] = number_format($speed / 1048576, 2, ',', ' ') . ' МиБ/с';
        }
        if ($advanced) {
            $telemetry[] = 'Последнее продвижение: ' . date('d.m.Y H:i:s', $advanced);
        }
        if ($state === 'retry' || $state === 'publishing') {
            $label = $state === 'publishing' ? 'Проверка публикации: ' : 'Следующая попытка: ';
            $telemetry[] = $label . date('d.m.Y H:i:s', $job['nextTry']);
        }
        return [
            'telemetry' => implode(' · ', $telemetry),
            'id' => self::id($job), 'canCancel' => $busy && !$stopping,
            'active' => $active, 'busy' => $busy, 'state' => $state,
            'message' => $stopping ? 'Останавливаем выгрузку…' : ($busy && !$active ? 'Выгрузка приостановлена. Для продолжения включите модуль.' :
                ($job['message'] ?? Option::get(Settings::ID, 'status', 'Выгрузка ещё не запускалась.'))),
            'archive' => $job['archive'] ?? '', 'volume' => $job['volume'] ?? 0, 'volumes' => $job['volumes'] ?? 0,
            'bytes' => $bytes, 'total' => $total,
            'percent' => $state === 'done' ? 100 : ($total > 0 ? min(99, (int)floor(100 * $bytes / $total)) : 0),
        ];
    }

    public static function health(array $settings): array
    {
        $record = json_decode(Option::get(Settings::ID, 'verified_copy', '[]'), true);
        $lastRun = (int)Option::get(Settings::ID, 'agent_seen', '0');
        $agent = $lastRun ? date('d.m.Y H:i:s', $lastRun) : 'Нет данных';
        if (($record['destination'] ?? '') !== self::destination($settings)) {
            return ['copy' => 'Ожидается проверка копии агентом.', 'stale' => false, 'agent' => $agent];
        }
        $stamp = \DateTimeImmutable::createFromFormat('!Y-m-d_H-i-s', substr($record['folder'], 0, 19));
        if (!$stamp || $stamp->format('Y-m-d_H-i-s') !== substr($record['folder'], 0, 19)) {
            return ['copy' => 'Не удалось определить дату копии.', 'stale' => true, 'agent' => $agent];
        }
        $age = max(0, time() - $stamp->getTimestamp());
        $stale = $age > $settings['freshHours'] * 3600;
        $copy = ($stale ? 'Копия устарела. ' : '') . $stamp->format('d.m.Y H:i:s') . ' · возраст ' . intdiv($age, 86400)
            . ' д. ' . intdiv($age % 86400, 3600) . ' ч. · проверена ' . date('d.m.Y H:i:s', $record['verified']);
        return compact('copy', 'stale', 'agent');
    }

    // Вызывается агентом под единой блокировкой выгрузки.
    public static function step(array &$job, array $settings, Disk $disk, ?\Closure $onStage = null): bool
    {
        $onStage?->__invoke('Проверка настроек задания');
        if ($job['destination'] !== self::destination($settings)) {
            throw new RuntimeException('Папка или токен изменились. Запустите новую выгрузку.');
        }
        $directory = Backups::directory();
        $onStage?->__invoke('Выбор подтверждённого локального архива');
        if ($job['archive'] === '') {
            $copy = Backups::latest();
            $job['archive'] = $copy['parts'][0]['name'];
            $job['fingerprint'] = $copy['fingerprint'];
            if (($job['previous']['fingerprint'] ?? '') === $job['fingerprint']) {
                $job += array_intersect_key($job['previous'], array_flip(['session', 'createdFolder']));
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
        if (empty($job['sourceChecked'])) {
            $onStage?->__invoke('Проверка чтения локальных томов');
            Backups::checkReadable($copy, $directory);
            $job['sourceChecked'] = true;
            Journal::record($job['source'], Backups::summary($copy) . ' ' . UploadEnvironment::summary());
        }
        $onStage?->__invoke('Подготовка задания выгрузки');
        $checkpoint = static function () use (&$job): void {
            if (self::cancelRequested($job)) {
                throw new RuntimeException('Выгрузка отменена.');
            }
        };
        $disk->trackUpload($job['session'] ?? null, static function (array $session) use (&$job): void {
            $job['session'] = $session;
            self::save($job);
        });
        $onStage?->__invoke('Проверка публикации принятого тома на Диске');
        $disk->checkAccepted(static function (string $name) use ($directory, $copy): string {
            if (!in_array($name, array_column($copy['parts'], 'name'), true)) {
                throw new RuntimeException('Принятый Диском том отсутствует в выбранной локальной копии.');
            }
            return hash_file('sha256', $directory . '/' . $name)
                ?: throw new RuntimeException('Не удалось вычислить SHA-256 принятого тома.');
        });
        $job['state'] = 'running';
        $job['message'] = 'Проверка томов на Диске.';
        self::save($job);
        $lastWrite = 0.0;
        $sampleBytes = null;
        $sampleTime = microtime(true);
        $job['speed'] = 0;
        $progress = static function (int $bytes, int $volume) use (&$job, &$lastWrite, &$sampleBytes, &$sampleTime, $checkpoint): void {
            $previous = $job['bytes'];
            $changed = $volume !== $job['volume'] || $job['message'] !== 'Идёт передача.';
            $job['volume'] = $volume;
            $job['bytes'] = $bytes;
            $job['message'] = 'Идёт передача.';
            $now = microtime(true);
            if ($bytes > $previous) {
                $job['advancedAt'] = (int)$now;
            }
            if ($sampleBytes === null || $bytes < $sampleBytes) {
                $sampleBytes = $bytes;
                $sampleTime = $now;
            } elseif ($now - $sampleTime >= 1) {
                $job['speed'] = (int)(($bytes - $sampleBytes) / ($now - $sampleTime));
                $sampleBytes = $bytes;
                $sampleTime = $now;
            }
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
        $rememberFolder = static function (array $folder) use (&$job): void {
            $job['createdFolder'] = $folder;
            self::save($job);
        };
        $transfer = new Transfer($disk, $owner, $checkpoint, createdFolder: $job['createdFolder'] ?? [], rememberFolder: $rememberFolder);
        $job['verifiedHashes'] ??= [];
        $result = $transfer->step('/' . Settings::folder($settings['folder']),
            $directory, $copy, $settings['unlimited'] ? null : $settings['keep'], $progress, $onStage, $job['verifiedHashes']);
        $onStage?->__invoke('Сохранение результата выгрузки');
        unset($job['session'], $job['retries'], $job['nextTry']);
        [$done, $message] = $result;
        if ($done) {
            unset($job['createdFolder'], $job['verifiedHashes']);
            Option::set(Settings::ID, 'verified_copy', json_encode(['destination' => $job['destination'], 'folder' => $result[2], 'verified' => time()], JSON_THROW_ON_ERROR));
            $job['bytes'] = $job['total'];
            $job['volume'] = $job['volumes'];
            $job['state'] = 'done';
        }
        $job['message'] = $message;
        self::save($job);
        return $done;
    }
}
