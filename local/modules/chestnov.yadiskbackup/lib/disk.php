<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

use RuntimeException;

class Disk
{
    private const API = 'https://cloud-api.yandex.net/v1/disk';
    public function __construct(private readonly string $token) {}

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
            throw new RuntimeException('Не удалось связаться с API Яндекс Диска (cURL ' . curl_errno($curl) . ').');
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
        $link = $this->request('GET', '/resources/upload', ['path' => $path, 'overwrite' => 'true']);
        $url = parse_url($link['href'] ?? '');
        if (($url['scheme'] ?? '') !== 'https' || !preg_match('/(?:^|\.)(?:yandex\.(?:net|ru|com)|yadisk\.net)$/iD', $url['host'] ?? '')) {
            throw new RuntimeException('Яндекс Диск вернул неожиданный адрес загрузки.');
        }
        $curl = curl_init($link['href']);
        // Одноразовая ссылка загрузчика не требует OAuth-заголовка.
        curl_setopt_array($curl, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_LOW_SPEED_LIMIT => 128, CURLOPT_LOW_SPEED_TIME => 90, CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream']]);
        if ($progress !== null) {
            curl_setopt($curl, CURLOPT_NOPROGRESS, false);
            curl_setopt($curl, CURLOPT_XFERINFOFUNCTION, static function ($handle, $downloadTotal, $downloaded, $uploadTotal, $uploaded) use ($progress, $size): int {
                $progress(min($size, (int)$uploaded));
                return 0;
            });
        }
        if (curl_exec($curl) === false) {
            throw new RuntimeException('Передача файла прервана (cURL ' . curl_errno($curl) . ').');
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
                throw new RuntimeException('Скачивание прервано. Попробуйте продолжить.');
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
            throw new RuntimeException('Удаление на Диске ещё не подтверждено. Проверка повторится при следующем запуске.');
        }
    }

    public function probe(string $root): void
    {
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
