<?php
declare(strict_types=1);

namespace Bitrix\Main\Config {
    if (PHP_SAPI !== 'cli') { exit; }
    class Configuration {
        public static function getValue($key): array { return ['crypto_key' => 'local-test-key']; }
    }
}

namespace Chestnov\YaDiskBackup {
    // Перехватываем HTTP только в этом CLI-тесте. Проверяем реальные заголовки, поток и смещение клиента.
    final class MockRequest {
        public static array $script = [];
        public static array $hiddenConstants = [];
        public array $options = [];
        public int $code = 0;
        public int $length = -1;
        public int $errno = 0;
        public function __construct(public string $address) {}
    }
    function curl_init(string $url): MockRequest { return new MockRequest($url); }
    function curl_setopt_array(MockRequest $request, array $options): bool { $request->options = $options + $request->options; return true; }
    function defined(string $name): bool { return !in_array($name, MockRequest::$hiddenConstants, true) && \defined($name); }
    function curl_setopt(MockRequest $request, int $option, mixed $value): void { $request->options[$option] = $value; }
    function curl_errno(MockRequest $request): int { return $request->errno; }
    function curl_getinfo(MockRequest $request, int $option): int {
        return match ($option) {
            CURLINFO_RESPONSE_CODE => $request->code, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T => $request->length,
        };
    }
    function curl_exec(MockRequest $request): string|false {
        $next = array_shift(MockRequest::$script) ?? throw new \LogicException('unexpected HTTP request');
        return $next($request);
    }
}

namespace {
    use Chestnov\YaDiskBackup\{Disk, Settings, MockRequest, UploadEnvironment, UploadPending};
    require __DIR__ . '/bootstrap.php';

    function verify(bool $ok, string $message): void {
        if (!$ok) { throw new LogicException($message); }
    }
    $data = '0123456789';
    $size = strlen($data);
    $path = '/backup/test.tar';
    $url = 'https://uploader.yandex.net/upload-target/test';
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $data);
    $session = null;
    $remember = static function (array $saved) use (&$session): void { $session = $saved; };
    $issueLink = static function ($request) use ($url): string {
        verify(str_starts_with($request->address, 'https://cloud-api.yandex.net/'), 'link request');
        $request->code = 200;
        return json_encode(['href' => $url], JSON_THROW_ON_ERROR);
    };
    $firstPut = static function ($request) use (&$session, $url): false {
        verify(isset($session['link']) && Settings::decrypt($session['link']) === $url && $session['link'] !== $url, 'checkpoint before PUT');
        $request->errno = 28;
        return false;
    };
    $head = static function (int $code, int $offset) use ($data, $size, $url): Closure {
        return static function ($request) use ($code, $offset, $data, $size, $url): string {
            verify($request->address === $url && $request->options[CURLOPT_NOBODY], 'HEAD on the saved link');
            verify($request->options[CURLOPT_HTTPHEADER] === ['Etag: ' . md5($data), 'Sha256: ' . hash('sha256', $data), 'Size: ' . $size], 'HEAD identity');
            $request->code = $code;
            $request->length = $offset;
            return '';
        };
    };
    $put = static function (int $offset, int $code) use ($data, $size): Closure {
        return static function ($request) use ($data, $size, $offset, $code): string {
            $options = $request->options;
            verify($options[CURLOPT_INFILESIZE] === $size - $offset && stream_get_contents($options[CURLOPT_INFILE]) === substr($data, $offset), 'PUT remaining bytes');
            $headers = ['Content-Type: application/octet-stream'];
            if ($offset) { $headers[] = "Content-Range: bytes $offset-9/10"; }
            verify($options[CURLOPT_HTTPHEADER] === $headers, 'PUT headers');
            $options[UploadEnvironment::progressOption()]($request, 0, 0, $size - $offset, 1);
            $request->code = $code;
            return '';
        };
    };
    $disk = new Disk('test');
    MockRequest::$script = [static function ($request): string {
        verify(parse_url($request->address, PHP_URL_PATH) === '/v1/disk', 'quota request targets the disk');
        $request->code = 200;
        return '{"total_space":10737418240,"used_space":4294967296}';
    }];
    verify($disk->freeBytes() === 6442450944, 'free space uses 64-bit account quota');
    foreach ([[4294967296, 6442450944], [11811160064, 0]] as [$used, $free]) {
        MockRequest::$script = [static function ($request) use ($used): string {
            verify($request->options[CURLOPT_CUSTOMREQUEST] === 'GET', 'quota only reads account data');
            $request->code = 200;
            return json_encode(['total_space' => 10737418240, 'used_space' => $used], JSON_THROW_ON_ERROR);
        }];
        verify($disk->quota() === ['total' => 10737418240, 'used' => $used, 'free' => $free], 'account quota keeps all three values and clamps free space');
    }
    echo "OK account quota, including over-quota accounts\n";
    $probePath = null;
    $quota = static function ($request): string {
        $request->code = 200;
        return '{"total_space":1024,"used_space":0}';
    };
    $folder = static function ($request): string {
        $request->code = 200;
        return '{"type":"dir"}';
    };
    $listProbeRoot = static function ($request): string {
        parse_str(parse_url($request->address, PHP_URL_QUERY), $query);
        verify($query['path'] === '/backup' && isset($query['limit']), 'probe enumerates the configured folder');
        $request->code = 200;
        return '{"type":"dir","_embedded":{"total":0,"items":[]}}';
    };
    $probeLink = static function ($request) use (&$probePath, $issueLink): string {
        parse_str(parse_url($request->address, PHP_URL_QUERY), $query);
        $probePath = $query['path'];
        verify(str_starts_with($probePath, '/backup/.chestnov-check-'), 'probe uses a unique file');
        return $issueLink($request);
    };
    $probeInfo = static function ($request): string {
        $request->code = 200;
        return '{"size":2,"custom_properties":{"chestnov_probe":"Y"}}';
    };
    $tagProbe = static function ($request) use (&$probePath): string {
        parse_str(parse_url($request->address, PHP_URL_QUERY), $query);
        verify($request->options[CURLOPT_CUSTOMREQUEST] === 'PATCH' && $query['path'] === $probePath
            && json_decode($request->options[CURLOPT_POSTFIELDS], true) === ['custom_properties' => ['chestnov_probe' => 'Y']],
            'probe tags only its own unique file');
        $request->code = 200;
        return '{}';
    };
    $removeProbe = static function ($request) use (&$probePath): string {
        parse_str(parse_url($request->address, PHP_URL_QUERY), $query);
        verify($request->options[CURLOPT_CUSTOMREQUEST] === 'DELETE' && $query['path'] === $probePath, 'remove own probe only');
        $request->code = 204;
        return '';
    };
    $probePut = static function ($request): string {
        verify($request->options[CURLOPT_NOPROGRESS] === false, 'probe enables cURL progress');
        verify(stream_get_contents($request->options[CURLOPT_INFILE]) === 'OK', 'probe uploads two bytes');
        $request->options[UploadEnvironment::progressOption()]($request, 0, 0, 2, 2);
        $request->code = 201;
        return '';
    };
    foreach ([[], ['CURLOPT_XFERINFOFUNCTION']] as $hidden) {
        MockRequest::$hiddenConstants = $hidden;
        MockRequest::$script = [$quota, $folder, $listProbeRoot, $probeLink, $probePut, $tagProbe, $probeInfo, $removeProbe];
        $disk->probe('/backup');
        verify(!MockRequest::$script, 'probe verifies progress and cleans up for current and legacy options');
    }
    MockRequest::$hiddenConstants = ['CURLOPT_XFERINFOFUNCTION', 'CURLOPT_PROGRESSFUNCTION'];
    try { $disk->probe('/backup'); throw new LogicException('probe requires a progress option'); }
    catch (RuntimeException $error) { verify(str_contains($error->getMessage(), 'CURLOPT_PROGRESSFUNCTION'), 'missing options reported before HTTP'); }
    MockRequest::$hiddenConstants = [];
    $silentPut = static function ($request): string { $request->code = 201; return ''; };
    MockRequest::$script = [$quota, $folder, $listProbeRoot, $probeLink, $silentPut, $removeProbe];
    try { $disk->probe('/backup'); throw new LogicException('expected missing progress'); }
    catch (RuntimeException $error) {
        verify(!MockRequest::$script && str_contains($error->getMessage(), 'обработчик прогресса'), 'probe detects missing callback and cleans up');
    }
    $timeout = static function ($request): false { $request->errno = 28; return false; };
    MockRequest::$script = [$quota, $folder, $listProbeRoot, $probeLink, $timeout, $timeout];
    try { $disk->probe('/backup'); throw new LogicException('expected failed PUT'); }
    catch (RuntimeException $error) {
        verify(!MockRequest::$script && str_contains($error->getMessage(), 'Передача файла прервана'), 'cleanup preserves original PUT failure');
    }
    $probeAccepted = static function ($request) use ($probePut): string {
        $probePut($request);
        $request->code = 202;
        return '';
    };
    $publishedProbe = static function ($request) use (&$probePath): string {
        $request->code = 200;
        $item = ['name' => basename($probePath), 'type' => 'file', 'size' => 2, 'sha256' => hash('sha256', 'OK')];
        parse_str(parse_url($request->address, PHP_URL_QUERY), $query);
        return json_encode(isset($query['limit']) ? ['type' => 'dir', '_embedded' => ['total' => 1, 'items' => [$item]]] : $item, JSON_THROW_ON_ERROR);
    };
    $notPublished = static function ($request): string { $request->code = 404; return '{}'; };
    MockRequest::$script = [$quota, $folder, $listProbeRoot, $probeLink, $probeAccepted, $notPublished,
        $publishedProbe, $publishedProbe, $tagProbe, $probeInfo, $removeProbe];
    $disk->probe('/backup');
    verify(!MockRequest::$script, 'probe waits for accepted test file, verifies PATCH and cleans up');
    MockRequest::$script = [$quota, $folder, $listProbeRoot, $probeLink, $probeAccepted, $notPublished,
        $notPublished, $notPublished, $removeProbe];
    try { $disk->probe('/backup'); throw new LogicException('probe must report unfinished publication'); }
    catch (RuntimeException $error) {
        verify(!MockRequest::$script && str_contains($error->getMessage(), 'HTTP 202') && str_contains($error->getMessage(), basename($probePath)),
            'probe reports unconfirmed delayed publication and attempts cleanup');
    }
    $declinePatch = static function ($request): string { $request->code = 403; return '{}'; };
    MockRequest::$script = [$quota, $folder, $listProbeRoot, $probeLink, $probePut, $declinePatch, $removeProbe];
    try { $disk->probe('/backup'); throw new LogicException('probe must report rejected metadata write'); }
    catch (RuntimeException $error) {
        verify(!MockRequest::$script && $error->getCode() === 403 && str_contains($error->getMessage(), 'PATCH'),
            'probe detects rejected metadata writes and removes its file');
    }
    echo "OK probe and upload share cURL callbacks, legacy fallback and cleanup\n";
    foreach ([[403, 'GET /disk/resources/upload'], [413, 'PUT файла']] as [$status, $operation]) {
        $deny = static function ($request) use ($status): string {
            $request->code = $status;
            return '{"message":"private response detail"}';
        };
        MockRequest::$script = $status === 403 ? [$deny] : [$issueLink, $deny];
        try { $disk->upload($path, $stream, $size); throw new LogicException('request should fail'); }
        catch (RuntimeException $error) {
            $message = $error->getMessage();
            verify($error->getCode() === $status && str_contains($message, "HTTP $status") && str_contains($message, $operation),
                'reports failing operation and HTTP status');
            verify(!str_contains($message, $url) && !str_contains($message, $path) && !str_contains($message, 'private response detail'),
                'error contains no signed URL, file path or raw response');
        }
    }
    echo "OK upload errors distinguish authorization from file PUT and preserve HTTP status\n";
    $disk->trackUpload(null, $remember);
    MockRequest::$script = [$issueLink, $firstPut];
    try { $disk->upload($path, $stream, $size); throw new LogicException('expected timeout'); }
    catch (RuntimeException $error) { verify($error->getCode() === -28, 'timeout classification'); }
    foreach ([
        [[$head(200, 3), $put(3, 201)], [4]],
        [[$head(404, -1), $issueLink, $put(0, 201)], [1]],
        [[$head(200, 3), $put(3, 412), $issueLink, $put(0, 201)], [4, 1]],
        [[$head(200, 11), $issueLink, $put(0, 201)], [1]],
    ] as [$script, $expected]) {
        rewind($stream);
        $disk = new Disk('test');
        $disk->trackUpload($session, $remember);
        MockRequest::$script = $script;
        $progress = [];
        $disk->upload($path, $stream, $size, static function ($bytes) use (&$progress): void { $progress[] = $bytes; });
        verify(!MockRequest::$script && $progress === $expected, 'request sequence and aggregate progress');
    }
    $http = static function (int $status, array $json = []): Closure {
        return static function ($request) use ($status, $json): string {
            $request->code = $status;
            return json_encode($json, JSON_THROW_ON_ERROR);
        };
    };
    $seen = ['type' => 'file', 'name' => 'test.tar', 'size' => $size, 'sha256' => hash('sha256', $data)];
    $old = array_replace($seen, ['sha256' => str_repeat('0', 64)]);
    $listed = static fn(array $item) => ['type' => 'dir', '_embedded' => ['items' => [$item], 'total' => 1]];
    $disk = new Disk('test');
    $disk->trackUpload(null, $remember);
    MockRequest::$script = [$http(200, ['href' => $url, 'operation_id' => 'opaque123']), $put(0, 202)];
    try { $disk->upload($path, $stream, $size, static function () {}); throw new LogicException('202 should wait'); }
    catch (UploadPending) {
        verify(!MockRequest::$script && isset($session['acceptedAt']) && $session['size'] === $size
            && $session['sha256'] === $seen['sha256'] && !isset($session['link']), '202 stores a publication receipt without the signed link');
    }
    $accepted = $session;
    $disk = new Disk('test');
    $disk->trackUpload($accepted, $remember);
    $operation = static function (string $status): Closure {
        return static function ($request) use ($status): string {
            verify(parse_url($request->address, PHP_URL_PATH) === '/v1/disk/operations/opaque123', 'GET accepted operation status');
            $request->code = 200;
            return json_encode(['status' => $status], JSON_THROW_ON_ERROR);
        };
    };
    foreach ([[$http(404), $operation('in-progress')], [$http(200, $old), $http(404)],
        [$http(200, $seen), $http(200, $listed($old)), $operation('success')]] as $pending) {
        MockRequest::$script = $pending;
        try { $disk->checkAccepted(); throw new LogicException('missing publication should wait'); }
        catch (UploadPending) { verify(!MockRequest::$script, 'wait for remote metadata and listing even when previous contents have the same size'); }
    }
    MockRequest::$script = [$http(200, $seen), $http(200, $listed($seen))];
    $disk->upload($path, $stream, $size);
    verify(!MockRequest::$script, 'restarted upload verifies publication with no HEAD or repeated PUT');
    $disk->trackUpload(array_diff_key($accepted, ['sha256' => true]), $remember);
    MockRequest::$script = [$http(200, $seen), $http(200, $listed($seen))];
    $disk->checkAccepted(static function ($name) use ($seen): string {
        verify($name === $seen['name'], 'after mid-hash stop request only the local volume name');
        return $seen['sha256'];
    });
    verify(!MockRequest::$script && $session['sha256'] === $seen['sha256'], 'after mid-hash stop recover receipt without PUT');
    $disk->trackUpload(array_replace($accepted, ['acceptedAt' => time() - 1801]), $remember);
    MockRequest::$script = [$http(404), $http(404)];
    try { $disk->checkAccepted(); throw new LogicException('expected publication timeout'); }
    catch (RuntimeException $error) { verify(!($error instanceof UploadPending) && $session === [] && str_contains($error->getMessage(), '30 минут'), 'timeout permits a fresh retry'); }
    $disk->trackUpload($accepted, $remember);
    MockRequest::$script = [$http(404), $operation('failed')];
    try { $disk->checkAccepted(); throw new LogicException('expected operation failure'); }
    catch (RuntimeException $error) { verify(!($error instanceof UploadPending) && $session === [] && str_contains($error->getMessage(), 'ошибке публикации'), 'failed operation releases the receipt'); }
    $disk->trackUpload(null, $remember);
    MockRequest::$script = [$issueLink, $put(0, 201)];
    $disk->upload($path, $stream, $size, static function () {});
    verify(!MockRequest::$script, 'fresh attempt can upload after failure');
    echo "OK HTTP 202 waits across agent runs, verifies hashes and listing, and handles failures without duplicate PUT\n";
    foreach (['34', '345'] as $body) {
        MockRequest::$script = [$issueLink, static function ($request) use ($body): string {
            verify($request->options[CURLOPT_RANGE] === '3-5', 'range bounds');
            $request->code = 206;
            $request->options[CURLOPT_HEADERFUNCTION]($request, "Content-Range: bytes 3-5/10\r\n");
            $request->options[CURLOPT_WRITEFUNCTION]($request, $body);
            return '';
        }];
        $fragment = fopen('php://temp', 'w+b');
        try {
            $disk->downloadRange($path, 3, 3, 10, $fragment);
            rewind($fragment);
            verify($body === '345' && stream_get_contents($fragment) === $body, 'only a complete range succeeds');
        } catch (RuntimeException $error) {
            verify($body === '34' && str_contains($error->getMessage(), 'диапазон'), 'short range rejected');
        } finally {
            fclose($fragment);
        }
    }
    echo "OK complete and truncated download ranges\n";
    fclose($stream);
    echo "OK resumable PUT, server offset, expired link, rejected range and invalid offset\n";

    $page = static function (int $offset, array $metadata): Closure {
        return static function ($request) use ($offset, $metadata): string {
            parse_str(parse_url($request->address, PHP_URL_QUERY), $query);
            verify((int)$query['offset'] === $offset && in_array('type', explode(',', $query['fields']), true), 'page requests type and expected offset');
            $request->code = 200;
            return json_encode($metadata, JSON_THROW_ON_ERROR);
        };
    };
    foreach ([['type' => 'dir'], ['type' => 'dir', '_embedded' => ['total' => 0, 'items' => []]]] as $empty) {
        MockRequest::$script = [$page(0, $empty)];
        verify(iterator_to_array($disk->children('/empty'), false) === [], 'empty folder with or without embedded listing');
    }
    foreach ([[], ['type' => 'file'], ['type' => 'dir', '_embedded' => ['total' => 2]], ['type' => 'dir', '_embedded' => ['total' => 2, 'items' => []]]] as $bad) {
        MockRequest::$script = [$page(0, $bad)];
        try { iterator_to_array($disk->children('/bad')); throw new LogicException('invalid response accepted'); }
        catch (RuntimeException $error) { verify(str_contains($error->getMessage(), 'Диск'), 'invalid folder response rejected'); }
    }
    $hundred = [];
    for ($i = 0; $i < 100; ++$i) { $hundred[] = ['name' => (string)$i, 'type' => 'file']; }
    MockRequest::$script = [$page(0, ['type' => 'dir', '_embedded' => ['items' => $hundred]]),
        $page(100, ['type' => 'dir', '_embedded' => ['items' => [['type' => 'file', 'name' => 'last']]]])];
    $resources = iterator_to_array($disk->children('/large'), false);
    verify(count($resources) === 101 && end($resources)['name'] === 'last' && !MockRequest::$script, 'pagination without total preserves all children');
    MockRequest::$script = [$page(0, ['type' => 'dir', '_embedded' => ['total' => 101, 'items' => $hundred]]),
        $page(100, ['type' => 'dir', '_embedded' => ['items' => []]])];
    try { iterator_to_array($disk->children('/incomplete')); throw new LogicException('truncated listing accepted'); }
    catch (RuntimeException $error) { verify(str_contains($error->getMessage(), 'неполный'), 'later pages retain the announced total'); }
    MockRequest::$script = [static function ($request): string {
        $request->code = 423;
        return '{"error":"UPLOAD_TRAFFIC_LIMIT_EXCEEDED","description":"private-account-data"}';
    }];
    try { $disk->info('/limited'); throw new LogicException('423 expected'); }
    catch (RuntimeException $e) {
        verify($e->getCode() === 423 && str_contains($e->getMessage(), 'UPLOAD_TRAFFIC_LIMIT_EXCEEDED')
            && !str_contains($e->getMessage(), 'private-account-data'), 'traffic restriction is reported without raw response');
    }
    echo "OK empty and malformed folders, pagination and upload restriction\n";
    $folderReply = static function (string $method, int $code, array $metadata = []): Closure {
        return static function ($request) use ($method, $code, $metadata): string {
            parse_str(parse_url($request->address, PHP_URL_QUERY), $query);
            verify($request->options[CURLOPT_CUSTOMREQUEST] === $method && $query['path'] === '/backups'
                && parse_url($request->address, PHP_URL_PATH) === '/v1/disk/resources', 'only the configured root is checked or created');
            $request->code = $code;
            return json_encode($metadata, JSON_THROW_ON_ERROR);
        };
    };
    $absent = $folderReply('GET', 404);
    $directory = $folderReply('GET', 200, ['type' => 'dir']);
    $file = $folderReply('GET', 200, ['type' => 'file']);
    $created = $folderReply('PUT', 201);
    $conflict = $folderReply('PUT', 409);
    foreach ([[$directory], [$absent, $created, $directory], [$absent, $conflict, $directory]] as $replies) {
        MockRequest::$script = $replies;
        $disk->ensureRoot('/backups');
        verify(!MockRequest::$script, 'root confirmed before file transfer');
    }
    foreach ([[$file], [$absent, $conflict, $file]] as $replies) {
        MockRequest::$script = $replies;
        try { $disk->ensureRoot('/backups'); throw new LogicException('root file was accepted'); }
        catch (RuntimeException $error) { verify(str_contains($error->getMessage(), 'занят файлом') && !MockRequest::$script, 'root file is preserved'); }
    }
    MockRequest::$script = [$absent, $created, $absent];
    try { $disk->ensureRoot('/backups'); throw new LogicException('unconfirmed root accepted'); }
    catch (\Chestnov\YaDiskBackup\FolderNotReady $e) { verify(!MockRequest::$script, 'delayed root schedules a recheck before PUT of a file'); }
    echo "OK existing, missing, delayed and concurrently created root folder, file name conflict\n";
}
