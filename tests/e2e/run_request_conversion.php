<?php

/**
 * Request-conversion end-to-end runner (TrueAsyncServer only).
 *
 * TrueAsyncServer builds the Laravel request from a TrueAsync\HttpRequest, which is final
 * with a private constructor: the conversion cannot be fed a request in a unit test, only a
 * genuine TrueAsync\HttpServer can. This boots one in a worker thread — the same shape as
 * run_request_scope.php — sends raw HTTP/1.1 requests to /echo-request and checks what the
 * Laravel request was built from: the client address, the query string as sent, the cookies
 * as PHP decodes them, the host and port, and HTTPS on a TLS listener.
 *
 * Exits 0 if all scenarios pass, 1 otherwise. Run directly, or via RequestConversionE2ETest.
 */

use Async\ThreadChannel;
use Spawn\Laravel\Server\TrueAsyncServer;

use function Async\spawn;
use function Async\spawn_thread;
use function Async\await;
use function Async\delay;

require __DIR__ . '/../../vendor/autoload.php';

$autoload  = __DIR__ . '/../../vendor/autoload.php';
$bootstrap = __DIR__ . '/../bench/bootstrap/app.php';
$host = '127.0.0.1';
$port = 8402;
$tlsPort = 8403;
$client = '127.0.0.2';

// A self-signed pair for the TLS listener; the client does not verify it.
$certDir = sys_get_temp_dir() . '/spawn-e2e-conversion-' . getmypid();
@mkdir($certDir, 0700, true);
$cert = "{$certDir}/cert.pem";
$key  = "{$certDir}/key.pem";
exec(sprintf(
    'openssl req -x509 -newkey rsa:2048 -sha256 -days 1 -nodes -subj "/CN=localhost" -keyout %s -out %s 2>/dev/null',
    escapeshellarg($key),
    escapeshellarg($cert)
), $_, $rc);
if ($rc !== 0) {
    fwrite(STDERR, "openssl could not make a certificate\n");
    exit(1);
}
// One file behind two static mounts: `etag` left at the handler's default, and switched off.
$staticDir = "{$certDir}/static";
@mkdir($staticDir, 0700, true);
file_put_contents("{$staticDir}/a.txt", 'static');
@mkdir("{$staticDir}/sub_no_etag", 0700, true);
file_put_contents("{$staticDir}/sub_no_etag/a.txt", 'static');
// The layout of `php artisan storage:link`: a document root whose `storage` links outside it,
// once declared in filesystems.links and once not.
foreach (['linked', 'unlinked', 'store'] as $dir) { @mkdir("{$staticDir}/{$dir}", 0700, true); }
file_put_contents("{$staticDir}/store/up.txt", 'uploaded');
// A mount with every setter-backed option set.
@mkdir("{$staticDir}/opts/.well-known", 0700, true);
file_put_contents("{$staticDir}/opts/.well-known/acme.txt", 'token');
file_put_contents("{$staticDir}/opts/data.spawn", 'data');
file_put_contents("{$staticDir}/opts/home.html", 'home');
// A document root under the options of the mount the package ships at "/".
@mkdir("{$staticDir}/shipped/.well-known", 0700, true);
file_put_contents("{$staticDir}/shipped/.env", 'APP_KEY=hunter2');
file_put_contents("{$staticDir}/shipped/.well-known/on-disk.txt", 'hunter2');
file_put_contents("{$staticDir}/shipped/plain.txt", 'plain');
@symlink("{$staticDir}/store", "{$staticDir}/linked/storage");
@symlink("{$staticDir}/store", "{$staticDir}/unlinked/storage");
register_shutdown_function(static function () use ($certDir, $cert, $key, $staticDir): void {
    @unlink("{$staticDir}/linked/storage"); @unlink("{$staticDir}/unlinked/storage");
    @unlink("{$staticDir}/store/up.txt");
    foreach (['.well-known/acme.txt', 'data.spawn', 'home.html'] as $f) { @unlink("{$staticDir}/opts/{$f}"); }
    @rmdir("{$staticDir}/opts/.well-known"); @rmdir("{$staticDir}/opts");
    foreach (['.env', '.well-known/on-disk.txt', 'plain.txt'] as $f) { @unlink("{$staticDir}/shipped/{$f}"); }
    @rmdir("{$staticDir}/shipped/.well-known"); @rmdir("{$staticDir}/shipped");
    foreach (['linked', 'unlinked', 'store'] as $dir) { @rmdir("{$staticDir}/{$dir}"); }
    @unlink("{$staticDir}/sub_no_etag/a.txt"); @rmdir("{$staticDir}/sub_no_etag");
    @unlink("{$staticDir}/a.txt"); @rmdir($staticDir);
    @unlink($cert); @unlink($key); @rmdir($certDir);
});

$exitCode = 1;

$main = spawn(static function () use ($autoload, $bootstrap, $host, $port, $tlsPort, $client, $cert, $key, $staticDir, &$exitCode) {
    $ready = new ThreadChannel(1);

    spawn_thread(static function () use ($ready, $autoload, $bootstrap, $host, $port, $tlsPort, $cert, $key, $staticDir) {
        try {
            require $autoload;

            $app = require $bootstrap;
            $app->make(\Illuminate\Contracts\Http\Kernel::class)->bootstrap();
            $app['config']->set('filesystems.links', ["{$staticDir}/linked/storage" => "{$staticDir}/store"]);

            $server = new TrueAsyncServer($autoload, $bootstrap, [
                'listeners' => [
                    ['host' => $host, 'port' => $port, 'tls' => false, 'protocol' => 'auto'],
                    ['host' => $host, 'port' => $tlsPort, 'tls' => true, 'protocol' => 'auto'],
                ],
                'workers'   => 1,
                'tls_cert'  => $cert,
                'tls_key'   => $key,
                'static_handlers' => [
                    ['prefix' => '/', 'root' => $staticDir, 'on_missing' => 'next'],
                    ['prefix' => '/sub_no_etag/', 'root' => "{$staticDir}/sub_no_etag", 'etag' => false],
                    ['prefix' => '/shipped/', 'root' => "{$staticDir}/shipped"]
                        + (require __DIR__ . '/../../config/async.php')['server']['static_handlers'][0],
                    ['prefix' => '/static-etag/', 'root' => $staticDir],
                    ['prefix' => '/static-no-etag/', 'root' => $staticDir, 'etag' => false],
                    ['prefix' => '/linked/', 'root' => "{$staticDir}/linked", 'on_missing' => 'next'],
                    ['prefix' => '/unlinked/', 'root' => "{$staticDir}/unlinked", 'on_missing' => 'next'],
                    [
                        'prefix' => '/opts/', 'root' => "{$staticDir}/opts",
                        'index' => ['home.html'], 'dotfiles' => 'allow',
                        'cache_control' => 'public, max-age=60', 'headers' => ['X-Mount' => 'opts'],
                        'mime_types' => ['.spawn' => 'application/x-spawn'],
                    ],
                ],
            ]);
            $ready->send('ok');
            $server->start();
        } catch (\Throwable $e) {
            $ready->send('ERR ' . $e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    });

    $signal = $ready->recv();
    if ($signal !== 'ok') {
        fwrite(STDERR, "server boot failed: {$signal}\n");
        return;
    }

    $pass = 0; $fail = 0;
    $check = static function (string $name, bool $ok, mixed $seen = null) use (&$pass, &$fail): void {
        echo ($ok ? 'PASS' : 'FAIL') . " — {$name}" . ($ok ? '' : ' (seen: ' . json_encode($seen) . ')') . "\n";
        $ok ? $pass++ : $fail++;
    };

    /**
     * Send one GET with the given target and extra header lines; answer the decoded JSON body
     * and the local port the client connected from. $tls sends it to the TLS listener.
     *
     * @return array{0: array|null, 1: int}
     */
    $get = static function (string $target, array $headers = [], ?string $hostHeader = null, bool $tls = false) use ($host, $port, $tlsPort, $client): array {
        // The client binds a loopback address other than the server's, so an address the
        // server made up (127.0.0.1) cannot pass for the real one.
        $context = stream_context_create([
            'socket' => ['bindto' => "{$client}:0"],
            'ssl'    => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $target_port = $tls ? $tlsPort : $port;
        $fp = false;
        for ($i = 0; $i < 40 && !$fp; $i++) {
            $fp = @stream_socket_client(($tls ? 'ssl' : 'tcp') . "://{$host}:{$target_port}", $en, $es, 1, STREAM_CLIENT_CONNECT, $context);
            if (!$fp) { delay(50); }
        }
        if (!$fp) { return [null, 0]; }
        $local = stream_socket_get_name($fp, false);
        $localPort = (int) substr($local, strrpos($local, ':') + 1);
        // An empty $hostHeader sends none, as an HTTP/1.0 health check does; 1.1 requires one.
        $lines = $hostHeader === ''
            ? array_merge(['Connection: close'], $headers)
            : array_merge(['Host: ' . ($hostHeader ?? "{$host}:{$target_port}"), 'Connection: close'], $headers);
        $version = $hostHeader === '' ? '1.0' : '1.1';
        fwrite($fp, "GET {$target} HTTP/{$version}\r\n" . implode("\r\n", $lines) . "\r\n\r\n");
        $raw = '';
        while (!feof($fp)) { $c = fread($fp, 8192); if ($c === false || $c === '') break; $raw .= $c; }
        fclose($fp);
        $pos = strpos($raw, "\r\n\r\n");
        return [$pos === false ? null : json_decode(substr($raw, $pos + 4), true), $localPort];
    };

    /**
     * One GET over cleartext HTTP/2 with prior knowledge, sent by hand so the check needs no
     * ext-curl: the preface, an empty SETTINGS, and a HEADERS frame of literal fields without
     * Huffman coding. Answers the decoded JSON of the DATA frames of stream 1.
     */
    $getHttp2 = static function (string $target, string $authority) use ($host, $port): ?array {
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $en, $es, 1);
        if (!$fp) { return null; }

        $frame = static fn (int $type, int $flags, int $stream, string $payload): string =>
            substr(pack('N', strlen($payload)), 1) . chr($type) . chr($flags) . pack('N', $stream) . $payload;
        $field = static fn (string $name, string $value): string =>
            "\x00" . chr(strlen($name)) . $name . chr(strlen($value)) . $value;

        $block = $field(':method', 'GET') . $field(':scheme', 'http')
            . $field(':path', $target) . $field(':authority', $authority);

        fwrite($fp, "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" . $frame(0x4, 0, 0, '') . $frame(0x1, 0x5, 1, $block));

        $buffer = '';
        $body = '';
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline && !feof($fp)) {
            $chunk = fread($fp, 8192);
            if ($chunk === false) { break; }
            $buffer .= $chunk;

            while (strlen($buffer) >= 9) {
                $length = unpack('N', "\x00" . substr($buffer, 0, 3))[1];
                if (strlen($buffer) < 9 + $length) { break; }

                $type = ord($buffer[3]);
                $flags = ord($buffer[4]);
                $stream = unpack('N', substr($buffer, 5, 4))[1] & 0x7fffffff;
                $payload = substr($buffer, 9, $length);
                $buffer = substr($buffer, 9 + $length);

                if ($type === 0x4 && ($flags & 0x1) === 0) {
                    fwrite($fp, $frame(0x4, 0x1, 0, ''));
                }

                if ($type === 0x0 && $stream === 1) {
                    $body .= $payload;

                    if (($flags & 0x1) !== 0) {
                        fclose($fp);

                        return json_decode($body, true);
                    }
                }
            }
        }

        fclose($fp);

        return null;
    };

    /** One POST with a JSON body; answers the decoded JSON response. */
    $postJson = static function (string $target, string $json) use ($host, $port): ?array {
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $en, $es, 1);
        if (!$fp) { return null; }
        fwrite($fp, "POST {$target} HTTP/1.1\r\nHost: {$host}:{$port}\r\nConnection: close\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n\r\n" . $json);
        $raw = '';
        while (!feof($fp)) { $c = fread($fp, 8192); if ($c === false || $c === '') break; $raw .= $c; }
        fclose($fp);
        $pos = strpos($raw, "\r\n\r\n");
        return $pos === false ? null : json_decode(substr($raw, $pos + 4), true);
    };

    [$seen, $localPort] = $get('/echo-request', ['X-Forwarded-For: 203.0.113.9']);

    $check('remote address: the route answered', is_array($seen), $seen);
    $check('remote address: REMOTE_ADDR is the client socket', ($seen['remote_addr'] ?? null) === $client, $seen);
    $check('remote address: REMOTE_PORT is the client port', (int) ($seen['remote_port'] ?? 0) === $localPort, $seen);
    $check('remote address: a forged X-Forwarded-For does not change ip()', ($seen['ip'] ?? null) === $client, $seen);

    // A signed URL hashes the query string as sent: re-encoding it from the parsed array
    // turns %20 into +, ids[] into ids[0], ?flag into flag= and a.b into a_b.
    $raw = 'ids[]=1&ids[]=2&name=a%20b~c&a.b=1&flag';
    [$seen] = $get('/echo-request?' . $raw);

    $check('query string: QUERY_STRING is the one the client sent', ($seen['query_string'] ?? null) === $raw, $seen);

    [$seen] = $get('/echo-request');

    $check('query string: a request without one has an empty QUERY_STRING', ($seen['query_string'] ?? null) === '', $seen);

    [$seen] = $get('/echo-request', ['Cookie: name=John%20Doe;sum=1+1']);

    $check(
        'cookies: values are decoded as PHP decodes them',
        ($seen['cookies'] ?? null) === ['name' => 'John Doe', 'sum' => '1+1'],
        $seen
    );

    [$seen] = $get('/echo-request', [], '[::1]:8000');

    $check(
        'host: an IPv6 Host header splits into its name and port',
        ($seen['server_name'] ?? null) === '[::1]' && ($seen['server_port'] ?? null) === 8000,
        $seen
    );

    [$seen] = $get('/echo-request');

    $check(
        'https: a plaintext listener leaves HTTPS unset',
        is_array($seen) && $seen['https'] === null && $seen['secure'] === false,
        $seen
    );

    // A server older than true-async/server#444 cannot tell TLS from plaintext; the two TLS
    // checks wait for an image that ships it rather than fail on one that does not.
    $serverKnowsTls = method_exists(\TrueAsync\HttpRequest::class, 'isSecure');

    if ($serverKnowsTls) {
        [$seen] = $get('/echo-request', [], null, true);

        $check(
            'https: a TLS listener sets HTTPS, and isSecure() and url() follow',
            ($seen['https'] ?? null) === 'on' && ($seen['secure'] ?? null) === true
                && ($seen['url'] ?? null) === "https://{$host}:{$tlsPort}/x",
            $seen
        );
    }

    // Profilers and middleware measure a request as microtime(true) - REQUEST_TIME_FLOAT.
    $before = microtime(true);
    [$seen] = $get('/echo-request');
    $after = microtime(true);
    $float = $seen['request_time_float'] ?? null;

    $check(
        'request time: REQUEST_TIME_FLOAT is the time the request was taken in, REQUEST_TIME its second',
        is_float($float) && $float >= $before && $float <= $after
            && ($seen['request_time'] ?? null) === (int) $float,
        $seen
    );

    // Without a Host header Symfony reads SERVER_PORT, which has to be the listener's.
    [$seen] = $get('/echo-request', [], '');

    $check(
        'port: a request without a Host header has the plaintext listener port as SERVER_PORT',
        ($seen['server_port'] ?? null) === $port && ($seen['url'] ?? null) === "http://localhost:{$port}/x",
        $seen
    );

    if ($serverKnowsTls) {
        [$seen] = $get('/echo-request', [], '', true);

        $check(
            'port: and the TLS listener port on TLS',
            ($seen['server_port'] ?? null) === $tlsPort && ($seen['url'] ?? null) === "https://localhost:{$tlsPort}/x",
            $seen
        );
    }

    // HTTP/2 carries the origin in :authority, with no Host header; the server maps it.
    $h2 = $getHttp2('/echo-request', "{$host}:{$port}");

    $check(
        'host: an HTTP/2 request takes its host and port from :authority',
        ($h2['http_host'] ?? null) === "{$host}:{$port}" && ($h2['server_port'] ?? null) === $port
            && ($h2['protocol'] ?? null) === 'HTTP/2.0',
        $h2
    );

    // Under php-fpm Request::capture() copies a JSON body into the request bag.
    $seen = $postJson('/echo-json', '{"token":"abc"}');

    $check(
        'json: a JSON body reaches post() as well as input()',
        ($seen['post'] ?? null) === 'abc' && ($seen['input'] ?? null) === 'abc' && ($seen['method'] ?? null) === 'POST',
        $seen
    );

    $seen = $postJson('/echo-json', '{"token":"abc","_method":"PUT"}');

    $check('json: a `_method` field in a JSON body overrides the method', ($seen['method'] ?? null) === 'PUT', $seen);

    /** The status line and headers of one GET, lower-cased names; null if no answer. */
    $headersOf = static function (string $target) use ($host, $port): ?array {
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $en, $es, 1);
        if (!$fp) { return null; }
        fwrite($fp, "GET {$target} HTTP/1.1\r\nHost: {$host}:{$port}\r\nConnection: close\r\n\r\n");
        $raw = '';
        while (!feof($fp)) { $c = fread($fp, 8192); if ($c === false || $c === '') break; $raw .= $c; }
        fclose($fp);
        $lines = explode("\r\n", explode("\r\n\r\n", $raw, 2)[0]);
        $headers = ['status' => array_shift($lines)];
        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($value);
        }
        return $headers;
    };

    // The static handler sends an ETag unless the mount's `etag` switches it off.
    $seen = $headersOf('/static-etag/a.txt');

    $check('static: a mount without `etag` sends an ETag', isset($seen['etag']) && str_contains($seen['status'], '200'), $seen);

    $seen = $headersOf('/static-no-etag/a.txt');

    $check('static: `etag` => false sends none', is_array($seen) && !isset($seen['etag']) && str_contains($seen['status'], '200'), $seen);

    $seen = $headersOf('/sub_no_etag/a.txt');

    $check(
        'static: a sub-mount beats the root mount configured before it',
        is_array($seen) && !isset($seen['etag']) && str_contains($seen['status'], '200'),
        $seen
    );

    // The mount options reach the handler.
    $seen = $headersOf('/opts/.well-known/acme.txt');
    $check('static: dotfiles => allow serves /.well-known', is_array($seen) && str_contains($seen['status'], '200'), $seen);
    $check(
        'static: cache_control and headers are sent',
        ($seen['cache-control'] ?? null) === 'public, max-age=60' && ($seen['x-mount'] ?? null) === 'opts',
        $seen
    );

    $seen = $headersOf('/opts/data.spawn');
    $check('static: mime_types sets the Content-Type', str_starts_with($seen['content-type'] ?? '', 'application/x-spawn'), $seen);

    $seen = $headersOf('/opts/');
    $check('static: index names the directory file', is_array($seen) && str_contains($seen['status'], '200') && ($seen['content-length'] ?? null) === '4', $seen);

    // The shipped mount: what is not served from disk is the application's to answer, a dotfile included.
    $seen = $headersOf('/shipped/.well-known/openid-configuration');
    $check(
        'static: a /.well-known route reaches the application past the shipped mount',
        is_array($seen) && str_contains($seen['status'], '200') && ($seen['x-from'] ?? null) === 'laravel',
        $seen
    );

    foreach (['/.env', '/%2eenv', '/.well-known/on-disk.txt', '/.well-known/../.env'] as $dotfile) {
        $fp = stream_socket_client("tcp://{$host}:{$port}", $en, $es, 1);
        fwrite($fp, "GET /shipped{$dotfile} HTTP/1.1\r\nHost: {$host}:{$port}\r\nConnection: close\r\n\r\n");
        $raw = stream_get_contents($fp);
        fclose($fp);

        $check(
            "static: the shipped mount does not serve {$dotfile}",
            preg_match('#^HTTP/1\.1 40[04] #', $raw) === 1 && !str_contains($raw, 'hunter2'),
            substr($raw, 0, 300)
        );
    }

    $seen = $headersOf('/shipped/plain.txt');
    $check('static: the shipped mount still serves a plain file', is_array($seen) && str_contains($seen['status'], '200') && isset($seen['etag']), $seen);

    // storage:link: a link the application declared in filesystems.links is followed out of
    // the root; one it did not declare is not. Needs StaticHandler::setSymlinkTargets().
    if (method_exists(\TrueAsync\StaticHandler::class, 'setSymlinkTargets')) {
        $seen = $headersOf('/linked/storage/up.txt');
        $check('static: a file behind a declared storage link is served', is_array($seen) && str_contains($seen['status'], '200'), $seen);

        $seen = $headersOf('/unlinked/storage/up.txt');
        $check('static: a link nobody declared is not followed', is_array($seen) && str_contains($seen['status'], '404'), $seen);
    } else {
        echo "SKIP — static: storage links, the server has no StaticHandler::setSymlinkTargets()\n";
    }

    // X-Forwarded-Proto is the proxy's word; without TrustProxies it changes nothing.
    [$seen] = $get('/echo-request', ['X-Forwarded-Proto: https']);

    $check('https: a forged X-Forwarded-Proto does not make a request secure', ($seen['secure'] ?? null) === false, $seen);

    if ($serverKnowsTls) {
        [$seen] = $get('/echo-request', [], 'example.test', true);

        $check(
            'https: a Host without a port defaults SERVER_PORT to 443 on TLS',
            ($seen['server_port'] ?? null) === 443 && ($seen['url'] ?? null) === 'https://example.test/x',
            $seen
        );
    } else {
        echo "SKIP — https: TLS checks, the server has no HttpRequest::isSecure() (true-async/server#444)\n";
    }

    echo "\nE2E: {$pass} passed, {$fail} failed\n";
    $exitCode = $fail === 0 ? 0 : 1;

    posix_kill(posix_getpid(), SIGTERM);
});

await($main);
exit($exitCode);
