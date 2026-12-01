<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

class Disk implements DiskReader, UploadStorage
{
    private const API = 'https://cloud-api.yandex.net/v1/disk';
    private const PUBLICATION_TIMEOUT = 1800;
    private ?array $uploadSession = null;
    private ?\Closure $rememberSession = null;
    public function __construct(private readonly string $token) {}

    public function trackUpload(?array $session, \Closure $remember): void
    {
        $this->uploadSession = $session;
        $this->rememberSession = $remember;
    }

    private function request(string $method, string $endpoint, array $query = [], ?array $body = null, bool $allowMissing = false): array
    {
        $operation = $method . ' /disk' . (str_starts_with($endpoint, '/operations/') ? '/operations' : $endpoint);
        $curl = curl_init(self::API . $endpoint . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''));
        $headers = ['Authorization: OAuth ' . $this->token, 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30]);
        $response = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($response === false) {
            $errno = curl_errno($curl);
            throw new RuntimeException("Не удалось связаться с API Яндекс Диска ($operation, cURL $errno).", -$errno);
        }
        if ($code === 404 && $allowMissing) {
            return [];
        }
        self::checkCode($code, $operation, $response);
        if ($response === '') {
            return [];
        }
        try {
            $result = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException("Диск вернул некорректный JSON ($operation, HTTP $code).", 0, $e);
        }
        if (!is_array($result)) {
            throw new RuntimeException("Неожиданный формат ответа Диска ($operation, HTTP $code).");
        }
        return $result;
    }

    private static function checkCode(int $code, string $operation, string $body = ''): void
    {
        if ($code >= 200 && $code < 300) {
            return;
        }
        $errorId = json_decode($body, true)['error'] ?? null;
        $message = match ($code) {
            401 => 'Токен недействителен.',
            403 => $operation === 'GET /disk'
                ? 'Диск отказал в доступе. Проверьте права токена на чтение информации о Диске и доступность аккаунта.'
                : 'Диск отказал в операции. Проверьте права токена и ограничения аккаунта.',
            507 => 'Недостаточно места на Диске.',
            413 => 'Файл превышает допустимый размер.',
            423 => $errorId === 'UPLOAD_TRAFFIC_LIMIT_EXCEEDED'
                ? 'Достигнут лимит загрузки файлов на Диск (UPLOAD_TRAFFIC_LIMIT_EXCEEDED).'
                : 'Запись на Диск заблокирована. Возможны технические работы или ограничение загрузки.',
            429 => 'Яндекс Диск временно ограничил число запросов.',
            default => 'Ошибка Яндекс Диска.',
        };
        throw new RuntimeException("$message $operation (HTTP $code).", $code);
    }

    public function info(string $path): array
    {
        return $this->request('GET', '/resources', ['path' => $path, 'fields' => 'type,size,sha256,custom_properties,resource_id'], allowMissing: true);
    }

    public function freeBytes(): int
    {
        return $this->quota()['free'];
    }

    public function quota(): array
    {
        $quota = $this->request('GET', '', ['fields' => 'total_space,used_space']);
        $total = $quota['total_space'] ?? null;
        $used = $quota['used_space'] ?? null;
        if (!is_int($total) || !is_int($used) || $total < 0 || $used < 0) {
            throw new RuntimeException('Диск не сообщил объём свободного места.');
        }
        return ['total' => $total, 'used' => $used, 'free' => max(0, $total - $used)];
    }

    public function mkdir(string $path): void
    {
        $this->request('PUT', '/resources', ['path' => $path]);
    }

    public function ensureRoot(string $path): void
    {
        $info = $this->info($path);
        if ($info === []) {
            try {
                $this->mkdir($path);
            } catch (RuntimeException $e) {
                // Между GET и PUT папку мог создать другой процесс.
                if ($e->getCode() !== 409) {
                    throw $e;
                }
            }
            $info = $this->info($path);
            if ($info === []) {
                throw new FolderNotReady("Диск ещё не подтвердил наличие основной папки $path. Требуется повторная проверка.");
            }
        }
        if (($info['type'] ?? '') === 'dir') {
            return;
        }
        if (($info['type'] ?? '') === 'file') {
            throw new RuntimeException("Путь $path занят файлом. Укажите другое имя папки на Яндекс Диске.");
        }
        throw new RuntimeException("Диск не подтвердил тип основной папки $path.");
    }

    public function tag(string $path, array $properties): void
    {
        $this->request('PATCH', '/resources', ['path' => $path], ['custom_properties' => $properties]);
    }

    public function children(string $path): iterable
    {
        $offset = 0;
        $limit = 100;
        $total = null;
        do {
            $page = $this->request('GET', '/resources', [
                'path' => $path, 'limit' => $limit, 'offset' => $offset, 'sort' => 'name',
                'fields' => 'type,_embedded.total,_embedded.items.name,_embedded.items.type,_embedded.items.resource_id,_embedded.items.custom_properties,_embedded.items.size,_embedded.items.sha256',
            ]);
            if (($page['type'] ?? null) !== 'dir') {
                throw new RuntimeException('Диск не подтвердил, что по этому пути находится папка.');
            }
            if (!array_key_exists('_embedded', $page) && ($offset === 0 || $total === null)) {
                return;
            }
            $items = $page['_embedded']['items'] ?? null;
            $total = $page['_embedded']['total'] ?? $total;
            if (!is_array($items) || !array_is_list($items) || ($total !== null && (!is_int($total) || $total < 0))
                || ($items === [] && $total !== null && $offset < $total)) {
                throw new RuntimeException('Диск вернул неполный список содержимого папки.');
            }
            foreach ($items as $item) {
                if (!is_string($item['name'] ?? null) || !in_array($item['type'] ?? null, ['file', 'dir'], true)) {
                    throw new RuntimeException('В списке содержимого папки отсутствует имя или тип ресурса.');
                }
                yield $item;
            }
            $offset += count($items);
        } while ($total === null ? count($items) === $limit : $offset < $total);
    }

    public function upload(string $path, $stream, int $size, ?\Closure $progress = null): void
    {
        $offset = 0;
        $address = null;
        if (isset($this->uploadSession['acceptedAt'])) {
            $samePath = $this->uploadSession['path'] === $path;
            $digest = $samePath ? self::streamHash($stream, $size) : null;
            $this->checkAccepted($samePath ? static fn(): string => $digest : null);
            if ($samePath && $digest === $this->uploadSession['sha256']) {
                return;
            }
            $this->saveSession([]);
        }
        if (($this->uploadSession['path'] ?? '') === $path && isset($this->uploadSession['link'])) {
            $address = Settings::decrypt($this->uploadSession['link']);
            self::validateUploadUrl($address);
            $offset = $this->acceptedBytes($address, $stream, $size);
            if ($offset === null || $offset === $size) {
                // Готовый файл уже проверен вызывающей стороной. Нельзя посылать пустой диапазон.
                $address = null;
                $offset = 0;
            }
        }
        try {
            $status = $this->putUpload($address ?? $this->beginUpload($path), $stream, $size, $offset, $progress);
        } catch (RuntimeException $e) {
            if ($address === null || !in_array($e->getCode(), [403, 404, 410, 412, 416], true)) {
                throw $e;
            }
            $status = $this->putUpload($this->beginUpload($path), $stream, $size, 0, $progress);
        }
        if ($status === 202) {
            // Сначала зафиксируем приём тома. При остановке PHP во время хеширования PUT не повторится.
            $session = $this->uploadSession;
            unset($session['link']);
            $session['acceptedAt'] = time();
            $session['size'] = $size;
            $this->saveSession($session);
            $session['sha256'] = self::streamHash($stream, $size);
            $this->saveSession($session);
            throw new UploadPending('Диск принял файл (HTTP 202). Ожидается публикация тома ' . basename($path) . '.', $session['sha256']);
        }
    }

    private static function streamHash($stream, int $size): string
    {
        $context = hash_init('sha256');
        if (!rewind($stream) || hash_update_stream($context, $stream) !== $size) {
            throw new RuntimeException('Не удалось вычислить SHA-256 принятого Диском тома.');
        }
        return hash_final($context);
    }

    private function saveSession(array $session): void
    {
        $this->uploadSession = $session;
        $this->rememberSession?->__invoke($session);
    }

    public function checkAccepted(?\Closure $localHash = null): void
    {
        $session = $this->uploadSession;
        if (!isset($session['acceptedAt'])) {
            return;
        }
        $path = $session['path'];
        $name = basename($path);
        if (!isset($session['sha256'])) {
            if ($localHash === null) {
                throw new RuntimeException('Для проверки принятого Диском тома нужна локальная контрольная сумма.');
            }
            $session['sha256'] = $localHash($name);
            $this->saveSession($session);
        }
        $matches = static fn(array $item): bool => ($item['type'] ?? '') === 'file'
            && ($item['size'] ?? null) === $session['size'] && ($item['sha256'] ?? '') === $session['sha256'];
        $expired = time() - $session['acceptedAt'] >= self::PUBLICATION_TIMEOUT;
        try {
            if ($matches($this->info($path))) {
                foreach ($this->children(dirname($path)) as $item) {
                    if (($item['name'] ?? '') === $name && $matches($item)) {
                        return;
                    }
                }
            }
            if (isset($session['operation_id'])) {
                try {
                    $operation = $this->request('GET', '/operations/' . rawurlencode($session['operation_id']), allowMissing: true);
                } catch (RuntimeException $e) {
                    // Доступность статуса операции зависит от API. Размер и SHA-256 проверяются независимо.
                    if (!in_array($e->getCode(), [400, 403, 405, 501], true)) {
                        throw $e;
                    }
                    $operation = [];
                }
                if (($operation['status'] ?? '') === 'failed') {
                    $this->saveSession([]);
                    throw new RuntimeException("Диск сообщил об ошибке публикации тома $name после HTTP 202.");
                }
            }
        } catch (RuntimeException $e) {
            if (!$expired || !isset($this->uploadSession['acceptedAt'])) {
                throw $e;
            }
        }
        if ($expired) {
            $this->saveSession([]);
            throw new RuntimeException("Диск не подтвердил размер и SHA-256 тома $name за 30 минут после HTTP 202. Повторите выгрузку.");
        }
        throw new UploadPending("Ожидается публикация тома $name после HTTP 202. Диск ещё не подтвердил размер и SHA-256.");
    }

    private function beginUpload(string $path): string
    {
        $link = $this->request('GET', '/resources/upload', ['path' => $path, 'overwrite' => 'true']);
        $address = (string)($link['href'] ?? '');
        self::validateUploadUrl($address);
        $session = ['path' => $path];
        if ($this->rememberSession !== null) {
            $session['link'] = Settings::encrypt($address);
        }
        if (is_string($link['operation_id'] ?? null) && preg_match('/^[a-zA-Z0-9_-]{1,256}$/D', $link['operation_id'])) {
            $session['operation_id'] = $link['operation_id'];
        }
        $this->saveSession($session);
        return $address;
    }

    private static function validateUploadUrl(string $address): void
    {
        $url = parse_url($address);
        if (($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass']) || ($url['port'] ?? 443) !== 443
            || !preg_match('/(?:^|\.)(?:yandex\.(?:net|ru|com)|yadisk\.net)$/iD', $url['host'] ?? '')) {
            throw new RuntimeException('Яндекс Диск вернул неожиданный адрес загрузки.');
        }
    }

    private function acceptedBytes(string $address, $stream, int $size): ?int
    {
        $md5 = hash_init('md5');
        $sha = hash_init('sha256');
        $read = 0;
        while (!feof($stream)) {
            $chunk = fread($stream, 1048576);
            if ($chunk === false || ($chunk === '' && !feof($stream))) {
                throw new RuntimeException('Не удалось прочитать том для докачки.');
            }
            hash_update($md5, $chunk);
            hash_update($sha, $chunk);
            $read += strlen($chunk);
        }
        if ($read !== $size) {
            throw new RuntimeException('Размер локального тома изменился.');
        }
        $curl = curl_init($address);
        curl_setopt_array($curl, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Etag: ' . hash_final($md5), 'Sha256: ' . hash_final($sha), 'Size: ' . $size]]);
        if (curl_exec($curl) === false) {
            throw new RuntimeException('Не удалось узнать принятый объём (cURL ' . curl_errno($curl) . ').', -curl_errno($curl));
        }
        $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (in_array($code, [400, 403, 404, 405, 410, 412, 416, 501], true)) {
            return null;
        }
        self::checkCode($code, 'HEAD для докачки тома');
        $length = curl_getinfo($curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        return $code === 200 && is_int($length) && $length >= 0 && $length <= $size ? $length : null;
    }

    private function putUpload(string $address, $stream, int $size, int $offset, ?\Closure $progress): int
    {
        if (fseek($stream, $offset) !== 0) {
            throw new RuntimeException('Не удалось перейти к нужному байту архива.');
        }
        $headers = ['Content-Type: application/octet-stream'];
        if ($offset > 0) {
            $headers[] = 'Content-Range: bytes ' . $offset . '-' . ($size - 1) . '/' . $size;
        }
        $curl = curl_init($address);
        if (!curl_setopt_array($curl, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size - $offset,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_LOW_SPEED_LIMIT => 128, CURLOPT_LOW_SPEED_TIME => 90,
            CURLOPT_HTTPHEADER => $headers])) {
            throw new RuntimeException('cURL не смог настроить отправку файла.');
        }
        if ($progress !== null) {
            $callback = static function ($handle, $downloadTotal, $downloaded, $uploadTotal, $uploaded) use ($progress, $size, $offset): int {
                $progress(min($size, $offset + (int)$uploaded));
                return 0;
            };
            if (!curl_setopt_array($curl, [CURLOPT_NOPROGRESS => false, UploadEnvironment::progressOption() => $callback])) {
                throw new RuntimeException('cURL не смог включить передачу сведений о прогрессе.');
            }
        }
        $response = curl_exec($curl);
        if ($response === false) {
            $errno = curl_errno($curl);
            throw new RuntimeException("Передача файла прервана (PUT файла, cURL $errno).", -$errno);
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        self::checkCode($status, 'PUT файла', $response);
        return $status;
    }

    public function downloadRange(string $path, int $offset, int $length, int $size, $destination): void
    {
        $link = $this->request('GET', '/resources/download', ['path' => $path]);
        $address = $link['href'] ?? '';
        $end = $offset + $length - 1;
        for ($hop = 0; $hop < 5; ++$hop) {
            $url = parse_url($address);
            if (($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass']) || ($url['port'] ?? 443) !== 443
                || !preg_match('/(?:^|\.)(?:yandex\.(?:net|ru|com)|yadisk\.net)$/iD', $url['host'] ?? '')) {
                throw new RuntimeException('Неожиданный адрес скачивания Яндекс Диска.');
            }
            $curl = curl_init($address);
            $range = '';
            $received = 0;
            curl_setopt_array($curl, [
                CURLOPT_RANGE => "$offset-$end", CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$range): int {
                    if (str_starts_with(strtolower($line), 'content-range:')) {
                        $range = trim(substr($line, 14));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $bytes) use ($destination, $length, &$received): int {
                    if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) >= 300) {
                        return strlen($bytes);
                    }
                    $received += strlen($bytes);
                    return $received <= $length ? (int)fwrite($destination, $bytes) : 0;
                },
            ]);
            $ok = curl_exec($curl);
            $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($ok === false) {
                $errno = curl_errno($curl);
                throw new RuntimeException('Скачивание прервано.', in_array($errno, [6, 7, 18, 28, 52, 55, 56], true) ? -$errno : 0);
            }
            if (in_array($code, [301, 302, 303, 307, 308], true)) {
                $address = (string)curl_getinfo($curl, CURLINFO_REDIRECT_URL);
                continue;
            }
            self::checkCode($code, 'GET диапазона файла');
            if ($received !== $length || !(($code === 206 && $range === "bytes $offset-$end/$size")
                || ($code === 200 && $offset === 0 && $length === $size))) {
                throw new RuntimeException('Диск не подтвердил запрошенный диапазон файла.');
            }
            return;
        }
        throw new RuntimeException('Слишком много перенаправлений при скачивании.');
    }

    public function remove(string $path): void
    {
        $operation = $this->request('DELETE', '/resources', ['path' => $path, 'permanently' => 'false'], allowMissing: true);
        if (isset($operation['href'])) {
            $endpoint = parse_url($operation['href'], PHP_URL_PATH);
            if (!is_string($endpoint) || !preg_match('~^/v1/disk(/operations/[a-zA-Z0-9_%=-]+)$~D', $endpoint, $match)) {
                throw new RuntimeException('Не удалось проверить операцию удаления на Диске.');
            }
            for ($i = 0; $i < 6; ++$i) {
                $result = $this->request('GET', $match[1]);
                if (($result['status'] ?? '') === 'success') {
                    return;
                }
                if (($result['status'] ?? '') !== 'in-progress') {
                    break;
                }
                usleep(300000);
            }
            throw new RuntimeException('Диск пока не подтвердил удаление. Обновите список копий.');
        }
    }

    public function probe(string $root): void
    {
        UploadEnvironment::check();
        $this->freeBytes();
        $this->ensureRoot($root);
        // Запрашиваем первую страницу, как при поиске комплектов резервных копий.
        foreach ($this->children($root) as $item) {
            break;
        }
        $path = $root . '/.chestnov-check-' . bin2hex(random_bytes(12));
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Не удалось создать поток для тестового файла.');
        }
        $progressSeen = false;
        $failure = null;
        try {
            if (fwrite($stream, 'OK') !== 2 || !rewind($stream)) {
                throw new RuntimeException('Не удалось подготовить тестовый файл.');
            }
            try {
                $this->upload($path, $stream, 2, static function (int $bytes) use (&$progressSeen): void {
                    $progressSeen = true;
                });
            } catch (UploadPending) {
                for ($attempt = 0; ; ++$attempt) {
                    try {
                        $this->checkAccepted();
                        break;
                    } catch (UploadPending) {
                        if ($attempt >= 2) {
                            throw new RuntimeException('Диск принял тестовый файл (HTTP 202), но ещё не опубликовал его. '
                                . 'Если после проверки в папке появится файл ' . basename($path) . ', его можно удалить.');
                        }
                        usleep(300000);
                    }
                }
            }
            if (!$progressSeen) {
                throw new RuntimeException('Тестовый файл записан, но cURL не вызвал обработчик прогресса.');
            }
            $this->tag($path, ['chestnov_probe' => 'Y']);
            $info = $this->info($path);
            if (($info['size'] ?? null) !== 2) {
                throw new RuntimeException('Диск не подтвердил запись тестового файла.');
            }
            if (($info['custom_properties']['chestnov_probe'] ?? '') !== 'Y') {
                throw new RuntimeException('Диск не подтвердил запись контрольной метки тестового файла (PATCH).');
            }
        } catch (\Throwable $e) {
            $failure = $e;
        } finally {
            fclose($stream);
            if (($this->uploadSession['path'] ?? '') === $path) {
                $this->saveSession([]);
            }
        }
        // После обрыва Диск мог уже принять тестовый файл. Ошибка очистки не должна скрывать причину обрыва.
        try {
            $this->remove($path);
        } catch (\Throwable $e) {
            if ($failure !== null) {
                throw $failure;
            }
            if (!$e instanceof RuntimeException) {
                throw $e;
            }
            throw new RuntimeException('Файл записан, но его удаление не подтверждено. ' . $e->getMessage(), $e->getCode(), $e);
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
