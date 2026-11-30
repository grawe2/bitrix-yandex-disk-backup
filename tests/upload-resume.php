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
        public array $options = [];
        public int $code = 0;
        public int $length = -1;
        public int $errno = 0;
        public function __construct(public string $address) {}
    }
    function curl_init(string $url): MockRequest { return new MockRequest($url); }
    function curl_setopt_array(MockRequest $request, array $options): void { $request->options = $options + $request->options; }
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
    use Chestnov\YaDiskBackup\{Disk, Settings, MockRequest};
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
            $options[CURLOPT_XFERINFOFUNCTION]($request, 0, 0, $size - $offset, 1);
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
}
