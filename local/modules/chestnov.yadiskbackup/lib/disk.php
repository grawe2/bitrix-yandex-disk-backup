<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

class Disk implements DiskReader, UploadStorage
{
    private const API = 'https://cloud-api.yandex.net/v1/disk';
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
            throw new RuntimeException('Не удалось связаться с API Яндекс Диска (cURL ' . curl_errno($curl) . ').', -curl_errno($curl));
        }
        if ($code === 404 && $allowMissing) {
            return [];
        }
        self::checkCode($code);
        return $response === '' ? [] : json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function checkCode(int $code): void
    {
        if ($code >= 200 && $code < 300) {
            return;
        }
        throw new RuntimeException(match ($code) {
            401 => 'Токен недействителен.',
            403 => 'Недостаточно прав на Диске.',
            507 => 'Недостаточно места на Диске.',
            413 => 'Файл превышает допустимый размер.',
            429 => 'Яндекс Диск временно ограничил число запросов.',
            default => 'Ошибка Яндекс Диска, HTTP ' . $code . '.',
        }, $code);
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
        try {
            $quota = $this->request('GET', '', ['fields' => 'total_space,used_space']);
        } catch (RuntimeException $e) {
            if ($e->getCode() === 403) {
                throw new RuntimeException('Токен не позволяет узнать свободное место. Разрешите приложению читать информацию о Диске и сохраните новый токен.', 403, $e);
            }
            throw $e;
        }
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
        if (($this->info($path)['type'] ?? '') === 'dir') {
            return;
        }
        try {
            $this->mkdir($path);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 409 || ($this->info($path)['type'] ?? '') !== 'dir') {
                throw $e;
            }
        }
    }

    public function tag(string $path, array $properties): void
    {
        $this->request('PATCH', '/resources', ['path' => $path], ['custom_properties' => $properties]);
    }

    public function children(string $path): iterable
    {
        $offset = 0;
        do {
            $page = $this->request('GET', '/resources', [
                'path' => $path, 'limit' => 100, 'offset' => $offset, 'sort' => 'name',
                'fields' => '_embedded.total,_embedded.items.name,_embedded.items.type,_embedded.items.resource_id,_embedded.items.custom_properties,_embedded.items.size,_embedded.items.sha256',
            ]);
            $items = $page['_embedded']['items'] ?? throw new RuntimeException('Не удалось прочитать содержимое папки.');
            yield from $items;
            $offset += count($items);
        } while ($items && $offset < $page['_embedded']['total']);
    }

    public function upload(string $path, $stream, int $size, ?\Closure $progress = null): void
    {
        $offset = 0;
        $address = null;
        if (($this->uploadSession['path'] ?? '') === $path) {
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
            $this->putUpload($address ?? $this->beginUpload($path), $stream, $size, $offset, $progress);
        } catch (RuntimeException $e) {
            if ($address === null || !in_array($e->getCode(), [403, 404, 410, 412, 416], true)) {
                throw $e;
            }
            $this->putUpload($this->beginUpload($path), $stream, $size, 0, $progress);
        }
    }

    private function beginUpload(string $path): string
    {
        $link = $this->request('GET', '/resources/upload', ['path' => $path, 'overwrite' => 'true']);
        $address = (string)($link['href'] ?? '');
        self::validateUploadUrl($address);
        if ($this->rememberSession !== null) {
            $this->uploadSession = ['path' => $path, 'link' => Settings::encrypt($address)];
            ($this->rememberSession)($this->uploadSession);
        }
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
        self::checkCode($code);
        $length = curl_getinfo($curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        return $code === 200 && is_int($length) && $length >= 0 && $length <= $size ? $length : null;
    }

    private function putUpload(string $address, $stream, int $size, int $offset, ?\Closure $progress): void
    {
        if (fseek($stream, $offset) !== 0) {
            throw new RuntimeException('Не удалось перейти к нужному байту архива.');
        }
        $headers = ['Content-Type: application/octet-stream'];
        if ($offset > 0) {
            $headers[] = 'Content-Range: bytes ' . $offset . '-' . ($size - 1) . '/' . $size;
        }
        $curl = curl_init($address);
        curl_setopt_array($curl, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size - $offset, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_LOW_SPEED_LIMIT => 128, CURLOPT_LOW_SPEED_TIME => 90, CURLOPT_HTTPHEADER => $headers]);
        if ($progress !== null) {
            curl_setopt($curl, CURLOPT_NOPROGRESS, false);
            curl_setopt($curl, CURLOPT_XFERINFOFUNCTION, static function ($handle, $downloadTotal, $downloaded, $uploadTotal, $uploaded) use ($progress, $size, $offset): int {
                $progress(min($size, $offset + (int)$uploaded));
                return 0;
            });
        }
        if (curl_exec($curl) === false) {
            throw new RuntimeException('Передача файла прервана (cURL ' . curl_errno($curl) . ').', -curl_errno($curl));
        }
        self::checkCode(curl_getinfo($curl, CURLINFO_RESPONSE_CODE));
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
            self::checkCode($code);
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
        $this->freeBytes();
        $this->ensureRoot($root);
        $path = $root . '/.chestnov-check-' . bin2hex(random_bytes(12));
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'OK');
        rewind($stream);
        try {
            $this->upload($path, $stream, 2);
            try {
                if (($this->info($path)['size'] ?? null) !== 2) {
                    throw new RuntimeException('Диск не подтвердил запись тестового файла.');
                }
            } finally {
                try {
                    $this->remove($path);
                } catch (RuntimeException $e) {
                    throw new RuntimeException('Файл записан, но его удаление не подтверждено. ' . $e->getMessage());
                }
            }
        } finally {
            fclose($stream);
        }
    }
}
