<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

final class Transfer
{
    private readonly RetentionPolicy $retention;

    public function __construct(
        private readonly UploadStorage $disk,
        private readonly string $owner,
        private readonly ?\Closure $checkpoint = null,
        ?RetentionPolicy $retention = null,
        private array $createdFolder = [],
        private readonly ?\Closure $rememberFolder = null
    ) {
        $this->retention = $retention ?? new BackupRetention($disk, $owner, $checkpoint);
    }

    // Каждый вызов передаёт максимум один том. Подтверждённый прогресс хранится на Диске.
    public function step(
        string $root,
        string $directory,
        array $copy,
        ?int $limit,
        ?\Closure $progress = null,
        ?\Closure $onStage = null,
        array &$verifiedHashes = []
    ): array {
        $onStage?->__invoke('Проверка корневой папки на Яндекс Диске');
        $this->disk->ensureRoot($root);
        if (($verifiedHashes['source'] ?? '') !== $copy['fingerprint']) {
            $verifiedHashes = ['source' => $copy['fingerprint']];
        }
        $hashes = [];
        $localHash = function (array $part) use ($directory, &$hashes): string {
            $name = $part['name'];
            if (!isset($hashes[$name])) {
                $this->checkpoint?->__invoke();
                $hashes[$name] = hash_file('sha256', $directory . '/' . $name)
                    ?: throw new RuntimeException("Не удалось вычислить SHA-256 локального тома $name.");
            }
            return $hashes[$name];
        };
        $contentHash = static function (bool $fresh = false) use (&$verifiedHashes, $localHash, $copy): string {
            if ($fresh || !isset($verifiedHashes['content'])) {
                $verifiedHashes['content'] = hash('sha256', implode('', array_map($localHash, $copy['parts'])));
            }
            return $verifiedHashes['content'];
        };
        $catalog = new CloudCatalog($this->disk, $root);
        $sizes = array_column($copy['parts'], 'size');
        $onStage?->__invoke('Поиск и сверка готовых копий на Диске');
        foreach ($catalog->copies() as $folder) {
            $this->checkpoint?->__invoke();
            try {
                $existing = $catalog->manifest($folder);
            } catch (\UnexpectedValueException) {
                continue;
            }
            if (array_column($existing, 'size') !== $sizes) {
                continue;
            }
            $remoteContent = hash('sha256', implode('', array_column($existing, 'hash')));
            // Сохранённая сумма отсеивает явно другой комплект. Совпадение проверяем чтением файлов в этом запуске.
            if ($remoteContent !== $contentHash() || $remoteContent !== $contentHash(true)) {
                continue;
            }
            $this->checkSource($directory, $copy);
            $this->checkpoint?->__invoke();
            $path = $root . '/' . $folder;
            if ($limit !== null && ($this->disk->info($path)['custom_properties']['chestnov_owner'] ?? '') === $this->owner) {
                $onStage?->__invoke('Очистка старых копий на Диске');
                $this->retention->rotate($root, $limit, $path);
            }
            return [true, "Копия уже есть на Диске. Размеры и SHA-256 всех томов совпадают. Папка: $path", $folder];
        }
        $onStage?->__invoke('Подготовка папки для выбранного архива');
        $path = $this->destination($root, $copy, $contentHash);
        $onStage?->__invoke('Сверка уже переданных томов');
        $files = [];
        foreach ($this->disk->children($path) as $file) {
            $files[$file['name']] = $file;
        }
        // Сверяем метаданные всех томов с последней проверкой. Изменившаяся запись Диска аннулирует подсказку.
        $remoteHashes = [];
        foreach ($copy['parts'] as $index => $part) {
            $file = $files[$part['name']] ?? [];
            if (($file['type'] ?? '') === 'file' && ($file['size'] ?? null) === $part['size']
                && is_string($file['sha256'] ?? null)) {
                $remoteHashes[$index] = $file['sha256'];
            }
        }
        $known = ($verifiedHashes['inventory'] ?? '') === hash('sha256', serialize($remoteHashes));
        $different = $known ? array_fill_keys($verifiedHashes['different'] ?? [], true) : [];
        $missing = [];
        foreach ($copy['parts'] as $index => $part) {
            if (!$known && isset($remoteHashes[$index]) && $remoteHashes[$index] !== $localHash($part)) {
                $different[$index] = true;
            }
            if (!isset($remoteHashes[$index]) || isset($different[$index])) {
                $missing[$index] = $part['size'];
            }
        }
        $rememberInventory = static function (int $index, string $hash) use (&$verifiedHashes, $remoteHashes, $different): void {
            $remoteHashes[$index] = $hash;
            ksort($remoteHashes, SORT_NUMERIC);
            unset($different[$index]);
            // Опция задания хранит одну сумму каталога и только короткий список расхождений.
            if (count($different) > 256) {
                unset($verifiedHashes['inventory'], $verifiedHashes['different']);
                return;
            }
            $verifiedHashes['inventory'] = hash('sha256', serialize($remoteHashes));
            $verifiedHashes['different'] = array_keys($different);
        };
        $needed = array_sum($missing);
        $onStage?->__invoke('Проверка свободного места для оставшихся томов');
        if ($needed > 0 && ($free = $this->disk->freeBytes()) < $needed) {
            $short = number_format((int)ceil(($needed - $free) / 1048576), 0, ',', ' ');
            throw new RuntimeException("Недостаточно места на Яндекс Диске. Для оставшихся томов освободите ещё $short МиБ.", 507);
        }
        if (!$missing) {
            $onStage?->__invoke('Проверка папки перед подтверждением архива');
            $this->prepareFolderForWrite($path, $copy['fingerprint']);
        }
        $uploaded = false;
        $total = count($copy['parts']);
        $confirmed = 0;
        foreach ($copy['parts'] as $index => $part) {
            $this->checkpoint?->__invoke();
            $remote = $path . '/' . $part['name'];
            if (!isset($missing[$index])) {
                $confirmed += $part['size'];
                continue;
            }
            if ($uploaded) {
                return [false, "Передано томов: $index из $total. Папка: $path"];
            }
            $volume = ($index + 1) . " из $total";
            $onStage?->__invoke("Открытие локального тома $volume");
            $stream = fopen($directory . '/' . $part['name'], 'rb');
            if ($stream === false) {
                throw new RuntimeException('Не удалось открыть том резервной копии.');
            }
            try {
                $stat = fstat($stream);
                if ($stat === false) {
                    throw new RuntimeException('Не удалось определить размер и время изменения локального тома.');
                }
                if ($stat['size'] !== $part['size'] || $stat['mtime'] !== $part['mtime']) {
                    throw new RuntimeException('Локальный архив изменился. Повторите проверку.');
                }
                $onBytes = $progress === null ? null : static fn(int $sent) => $progress($confirmed + $sent, $index + 1);
                $onStage?->__invoke("Проверка папки перед отправкой тома $volume");
                $this->prepareFolderForWrite($path, $copy['fingerprint']);
                $onStage?->__invoke("Выгрузка тома $volume на Яндекс Диск");
                $this->disk->upload($remote, $stream, $part['size'], $onBytes);
            } catch (UploadPending $pending) {
                // Агент дождётся появления именно этих байтов. Иная метаинформация аннулирует подсказку.
                $rememberInventory($index, $pending->sha256 ?? $localHash($part));
                throw $pending;
            } finally {
                fclose($stream);
            }
            $this->checkpoint?->__invoke();
            $onStage?->__invoke("Проверка размера и SHA-256 тома $volume");
            $this->verifyPart($part, $this->disk->info($remote), $localHash);
            $rememberInventory($index, $localHash($part));
            $uploaded = true;
            $confirmed += $part['size'];
            if ($progress !== null) {
                $progress($confirmed, $index + 1);
            }
        }
        $onStage?->__invoke('Итоговая проверка состава архива и контрольных сумм');
        // Итоговая проверка независима от подсказок и сравнений перед загрузкой.
        // При несовпадении повторный запуск заново определит, какие тома нужно отправить.
        $verifiedHashes = ['source' => $copy['fingerprint']];
        $hashes = [];
        $this->checkSource($directory, $copy);
        $remaining = array_column($copy['parts'], null, 'name');
        foreach ($this->disk->children($path) as $item) {
            $name = $item['name'];
            if (!isset($remaining[$name])) {
                throw new RuntimeException("В папке копии на Диске обнаружен неожиданный файл: $name.");
            }
            $this->verifyPart($remaining[$name], $item, $localHash);
            unset($remaining[$name]);
        }
        if ($remaining) {
            throw new RuntimeException('На Диске отсутствует том ' . array_key_first($remaining) . '.');
        }
        $hash = $contentHash(true);
        $this->checkpoint?->__invoke();
        $onStage?->__invoke('Сохранение метки готовности копии на Диске');
        $this->disk->tag($path, ['chestnov_complete' => 'Y', 'chestnov_parts' => (string)$total, 'chestnov_content' => $hash]);
        if ($limit !== null) {
            $onStage?->__invoke('Очистка старых копий на Диске');
            $this->retention->rotate($root, $limit, $path);
        }
        return [true, "Размеры и SHA-256 всех томов совпадают. Проверено томов: $total. Папка: $path", basename($path)];
    }

    private function prepareFolderForWrite(string $path, string $fingerprint): void
    {
        $folder = $this->disk->info($path);
        if (!$folder) {
            // Нужно заново перечислить тома: вместе с папкой могли исчезнуть уже переданные файлы.
            throw new FolderNotReady('Папка архива исчезла с Диска. Агент повторно подготовит папку и проверит тома.');
        }
        $properties = $folder['custom_properties'] ?? [];
        $identity = $this->createdFolder;
        $expectedId = ($identity['path'] ?? '') === $path && ($identity['fingerprint'] ?? '') === $fingerprint
            && ($identity['owner'] ?? '') === $this->owner ? ($identity['resource_id'] ?? null) : null;
        if (($folder['type'] ?? '') !== 'dir' || ($properties['chestnov_owner'] ?? '') !== $this->owner
            || ($properties['chestnov_backup'] ?? '') !== $fingerprint
            || ($expectedId !== null && $expectedId !== ($folder['resource_id'] ?? null))) {
            throw new FolderNotReady('Папка архива или её метки изменились на Диске. Агент повторно проверит место выгрузки.');
        }
        if (($properties['chestnov_complete'] ?? '') === 'Y') {
            $this->disk->tag($path, ['chestnov_complete' => 'N']);
        }
    }

    private function verifyPart(array $part, array $stored, \Closure $localHash): void
    {
        $name = $part['name'];
        if (($stored['type'] ?? '') !== 'file' || !is_int($stored['size'] ?? null)) {
            throw new RuntimeException("Диск не подтвердил наличие файла и размер тома $name.");
        }
        if ($stored['size'] !== $part['size']) {
            throw new RuntimeException("Размер тома $name не совпал: на сайте {$part['size']} байт, на Диске {$stored['size']} байт.");
        }
        if (($stored['sha256'] ?? '') !== $localHash($part)) {
            throw new RuntimeException("Диск не подтвердил SHA-256 тома $name.");
        }
    }

    private function checkSource(string $directory, array $copy): void
    {
        $base = $copy['parts'][0]['name'];
        if ((Backups::scan($directory)[$base]['fingerprint'] ?? null) !== $copy['fingerprint']) {
            throw new RuntimeException('Состав копии изменился во время передачи.');
        }
    }

    private function destination(string $root, array $copy, \Closure $contentHash): string
    {
        $props = ['chestnov_owner' => $this->owner, 'chestnov_backup' => $copy['fingerprint']];
        $base = $root . '/' . $copy['date'];
        $receipt = $this->createdFolder;
        $pending = $receipt['path'] ?? '';
        if (($receipt['owner'] ?? '') !== $this->owner || ($receipt['fingerprint'] ?? '') !== $copy['fingerprint']
            || !is_string($receipt['resource_id'] ?? null) || $receipt['resource_id'] === ''
            || !is_string($pending) || !preg_match('~^' . preg_quote($base, '~') . '(?:_[0-9a-f]{16})?$~D', $pending)) {
            $pending = '';
        }
        $visited = [];
        foreach ($this->destinationCandidates($pending, $base, $props, $contentHash) as $path) {
            if (isset($visited[$path])) {
                continue;
            }
            $visited[$path] = true;
            $info = $this->disk->info($path);
            $created = !$info;
            if ($created) {
                try {
                    $this->disk->mkdir($path);
                } catch (RuntimeException $error) {
                    if ($error->getCode() === 409) {
                        continue;
                    }
                    throw $error;
                }
                $info = $this->disk->info($path);
                if (!$info) {
                    throw new FolderNotReady('Диск принял создание папки архива, но пока не подтвердил её наличие.');
                }
                if (($info['type'] ?? '') !== 'dir') {
                    throw new FolderNotReady('После создания папки архива Диск вернул по этому пути другой тип ресурса.');
                }
                if (empty($info['resource_id']) && ($this->createdFolder['path'] ?? '') === $path) {
                    $this->createdFolder = [];
                    $this->rememberFolder?->__invoke([]);
                }
                // При обрыве PATCH имя само по себе не подтверждает владение папкой.
                $this->rememberIdentity($path, $info, $copy['fingerprint']);
            } elseif ($path === $pending && ($info['resource_id'] ?? null) !== $receipt['resource_id']) {
                continue;
            }
            $saved = $info['custom_properties'] ?? [];
            if (($info['type'] ?? '') !== 'dir') {
                continue;
            }
            if (!array_diff_assoc($props, $saved)
                && (($saved['chestnov_complete'] ?? '') !== 'Y'
                    || (($saved['chestnov_content'] ?? '') === $contentHash() && $saved['chestnov_content'] === $contentHash(true)))) {
                $this->rememberIdentity($path, $info, $copy['fingerprint']);
                return $path;
            }
            if ((!$created && $path !== $pending) || array_diff_assoc($saved, $props)) {
                continue;
            }
            // Если после создания появились чужие файлы, не перезаписываем их томами архива.
            foreach ($this->disk->children($path) as $_) {
                continue 2;
            }
            $this->disk->tag($path, $props);
            return $path;
        }
        throw new RuntimeException('Имена папок копии уже заняты на Диске.');
    }

    private function destinationCandidates(string $pending, string $base, array $props, \Closure $contentHash): iterable
    {
        if ($pending !== '') {
            yield $pending;
        }
        yield $base;
        yield $base . '_' . substr($props['chestnov_backup'], 0, 16);
        yield $base . '_' . substr($contentHash(true), 0, 16);

        // Старые версии могли оставить все три имени занятыми. Стабильные дополнительные имена
        // позволяют найти помеченную папку при утрате локального идентификатора и ограничивают число созданий.
        $vacant = [];
        for ($index = 0; $index < 4; ++$index) {
            $suffix = hash_hmac('sha256', $props['chestnov_backup'] . ':' . $index, $this->owner);
            $path = $base . '_' . substr($suffix, 0, 16);
            $info = $this->disk->info($path);
            if (!$info) {
                $vacant[] = $path;
            } elseif (($info['type'] ?? '') === 'dir' && !array_diff_assoc($props, $info['custom_properties'] ?? [])) {
                yield $path;
            }
        }
        yield from $vacant;
    }

    private function rememberIdentity(string $path, array $info, string $fingerprint): void
    {
        $id = $info['resource_id'] ?? null;
        if (!is_string($id) || $id === '') {
            return;
        }
        $identity = ['path' => $path, 'resource_id' => $id, 'owner' => $this->owner, 'fingerprint' => $fingerprint];
        if ($this->createdFolder !== $identity) {
            $this->createdFolder = $identity;
            $this->rememberFolder?->__invoke($identity);
        }
    }
}
