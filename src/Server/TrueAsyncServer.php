<?php

namespace Spawn\Laravel\Server;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Spawn\Laravel\Async\RawIo;
use Spawn\Laravel\Database\TransactionSweep;
use Spawn\Laravel\Contracts\ServerInterface;
use Spawn\Laravel\Foundation\RequestContext;
use Spawn\Laravel\Foundation\ScopedService;
use Spawn\Laravel\Foundation\WorkerBootstrap;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TrueAsync\HttpServer;
use TrueAsync\HttpServerRuntimeException;
use TrueAsync\HttpServerConfig;
use TrueAsync\HttpRequest;
use TrueAsync\HttpResponse;
use TrueAsync\StaticHandler;
use TrueAsync\StaticDotfiles;
use TrueAsync\StaticOnMissing;
use TrueAsync\StaticSymlinks;
use Illuminate\Http\Request;
use function Async\spawn;

class TrueAsyncServer implements ServerInterface
{
    /**
     * SERVER_PORT for a request that names no port, keyed by whether it came over TLS; null where
     * the bound listeners of that kind disagree, and the scheme's default port applies.
     *
     * @var array{plain: ?int, tls: ?int}
     */
    private array $listenerPorts = ['plain' => null, 'tls' => null];

    /**
     * The largest buffered body sent before terminate(). An HTTP/2 stream queues up to
     * 256 KiB, so there write() does not wait on the client. HTTP/1 has no queue of its own:
     * a body larger than the socket takes at once waits a few round trips on a new or distant
     * connection, and terminate() with it. The cap keeps that wait to what a page or an API
     * answer costs.
     */
    private const EARLY_SEND_MAX_BYTES = 131072;

    /** @var array{0: int, 1: list<string>}|null  the server's compression minimum size and types */
    private ?array $compressionDefaults = null;

    public function __construct(private $autoloadPath, private $bootstrapPath, private readonly array $options = [])
    {
    }

    public function prepareApp(): void
    {

    }

    public function start(): void
    {
        try {
            $config = $this->buildConfig();

            /* The bootloader is only consulted in pool mode (workers > 1).
             * With a single worker this process serves the requests itself,
             * so it needs the same initialization. */
            if ((int) ($this->options['workers'] ?? 0) <= 1) {
                self::initializeApp(app());
            }

            $server = new HttpServer($config);

            $this->registerStaticHandlers($server);
            $this->registerGrpcHandlers($server);
            $this->registerShutdownSignals($server);

            $telescopeEnabled = class_exists(\Laravel\Telescope\Telescope::class)
                && method_exists(\Laravel\Telescope\Telescope::class, 'startRecordingFor');

            $server->addHttpHandler(function (HttpRequest $taRequest, HttpResponse $taResponse) use (
                $telescopeEnabled,
                $server
            ): void {
                try {
                    $this->handleHttp($taRequest, $taResponse, $server, $telescopeEnabled);
                } catch (\TrueAsync\HttpException $e) {
                    if (ClientAbort::is($e)) {
                        return;
                    }

                    // The extension's own answer: a 4xx it raised itself, or one a handler asked for.
                    throw $e;
                } catch (\Throwable $e) {
                    fwrite(STDERR, "\n!!! FATAL SERVER ERROR !!!\n");
                    fwrite(STDERR, 'Message: '.$e->getMessage()."\n");
                    fwrite(STDERR, 'File: '.$e->getFile().':'.$e->getLine()."\n");
                    fwrite(STDERR, "Trace:\n".$e->getTraceAsString()."\n");


                    // A status line already on the wire has no replacement, and asking for one throws.
                    if (!$taResponse->isEnded() && !$taResponse->isHeadersSent())
                    {
                        /* The failed response may have queued headers before its body threw (a
                         * download's Content-Disposition, middleware headers); none of them
                         * describe the server's 500. */
                        $taResponse->resetHeaders();
                        $taResponse->setStatusCode(500);
                        $taResponse->setHeader('Content-Type', 'text/plain');
                        $taResponse->setBody(ServerError::body($e, app()));
                        $taResponse->end();
                    }
                }
            });

            $server->start();
        } catch (\Throwable $e) {
            fwrite(STDERR, "\n!!! FATAL SERVER ERROR !!!\n");
            fwrite(STDERR, 'Message: '.$e->getMessage()."\n");
            fwrite(STDERR, 'File: '.$e->getFile().':'.$e->getLine()."\n");
            fwrite(STDERR, "Trace:\n".$e->getTraceAsString()."\n");

            sleep(2);
            exit(1);
        }
    }

    /**
     * Serve one HTTP request: build the Laravel request, run the kernel, send the response and
     * terminate. Whatever it throws is the caller's to answer.
     */
    private function handleHttp(HttpRequest $taRequest, HttpResponse $taResponse, HttpServer $server, bool $telescopeEnabled): void
    {
        $taRequest->awaitBody();

        $request = $this->convertRequest($taRequest);

        RawIo::set($taRequest, $taResponse);
        RequestContext::current()->set(ScopedService::REQUEST, $request);

        /* HTTPS on the request already makes its URLs https; forcing the scheme too keeps them
         * https as OCTANE_HTTPS does, even if middleware changes the request scheme later. The
         * generator is the request's own, so this reaches no other request. */
        if (!empty($this->options['https'])) {
            app('url')->forceScheme('https');
        }

        if ($telescopeEnabled) {
            \Laravel\Telescope\Telescope::startRecordingFor($request);
        }

        $app    = app();

        /* The HTTP handler is the only place holding both the worker's server object
         * and the worker's container, so a controller reaching for ServerMetrics
         * depends on this line. It runs per request rather than once because a
         * `use (&$bound)` flag cannot be transferred into a worker thread. */
        $app->make(ServerMetrics::class)->useServer($server);

        \Spawn\Laravel\Sentry\SentryRequest::start();

        try {
            \Spawn\Laravel\Debugbar\ResetDebugbar::handle($app, $request);

            $kernel = $app->make(Kernel::class);

            $laravelResponse = $kernel->handle($request);

            try {
                $this->sendResponse(
                    $taResponse,
                    $laravelResponse,
                    $taRequest->getMethod() === 'HEAD',
                    $taRequest
                );
            } finally {
                /* An aborted response still owes the session its write and the
                 * terminable middleware its run, and a failure of either must not
                 * take the place of the one that got us here. */
                try {
                    $kernel->terminate($request, $laravelResponse);
                } catch (\Throwable $terminateFailure) {
                    fwrite(STDERR, '[async] terminate: '.$terminateFailure->getMessage()."\n");
                }
            }
        } finally {
            // Also when handle() itself throws: its rendering failed, or a RequestHandled listener threw.
            TransactionSweep::afterRequest($app);
            \Spawn\Laravel\Sentry\SentryRequest::end();
        }
    }

    private function buildConfig(): HttpServerConfig
    {
        $config = new HttpServerConfig();

        $listeners = $this->options['listeners'] ?? [];

        if ($listeners === []) {
            throw new \InvalidArgumentException(
                'At least one listener must be configured in options["listeners"].'
            );
        }

        $hasTlsListeners = false;
        foreach ($listeners as $listener) {
            if (!empty($listener['tls'])) {
                $hasTlsListeners = true;
            }
        }

        $certPath = $this->options['tls_cert'] ?? $_SERVER['TLS_CERT'] ?? '/certs/server.crt';
        $keyPath  = $this->options['tls_key'] ?? $_SERVER['TLS_KEY'] ?? '/certs/server.key';
        $hasCert  = is_readable($certPath) && is_readable($keyPath);

        if ($hasTlsListeners && !$hasCert) {
            fwrite(STDERR,
                "[true-async-server] TLS listeners configured but certificates not found (cert: {$certPath}, key: {$keyPath}). Skipping TLS listeners.\n");
        }

        if ($hasTlsListeners && $hasCert) {
            $config->setCertificate($certPath);
            $config->setPrivateKey($keyPath);
        }

        $this->listenerPorts = self::listenerPorts($listeners, $hasCert);

        foreach ($listeners as $listener) {
            $host     = $listener['host'] ?? '0.0.0.0';
            $port     = (int) ($listener['port'] ?? 8080);
            $tls      = !empty($listener['tls']);
            $protocol = $listener['protocol'] ?? 'auto';

            // Skip TLS listeners when certificates are missing
            if ($tls && !$hasCert) {
                continue;
            }

            match ($protocol) {
                'auto' => $config->addListener($host, $port, $tls),
                'http1' => $config->addHttp1Listener($host, $port, $tls),
                'http2' => $config->addHttp2Listener($host, $port, $tls),
                'http3' => $config->addHttp3Listener($host, $port),
                default => throw new \InvalidArgumentException("Unknown listener protocol: {$protocol}"),
            };
        }


        // A deploy reloads the workers with SIGHUP in every environment. Windows has none, and the call throws there.
        if (PHP_OS_FAMILY !== 'Windows') {
            $config->enableReloadOnSignal();
        }

        $hotReloadPaths = self::hotReloadPaths($this->options, (string) app()->environment());

        if ($hotReloadPaths !== []) {
            $config->enableHotReload(array_map(base_path(...), $hotReloadPaths));
        }

        $config->setBacklog((int) ($this->options['backlog'] ?? 2048));
        $config->setMaxBodySize((int) ($this->options['max_body_size'] ?? 32 * 1024 * 1024));
        $config->setReadTimeout((int) ($this->options['read_timeout'] ?? 60));
        $config->setWriteTimeout((int) ($this->options['write_timeout'] ?? 60));
        $config->setCompressionEnabled((bool) ($this->options['compression'] ?? true));
        /* With it off the extension allocates no counter slab and getStats() throws.
         * The per-request increments run either way. */
        $config->setStatsEnabled((bool) ($this->options['stats'] ?? true));
        /* The extension parses incoming traceparent / tracestate headers and stamps each
         * request with the timings ServerMetrics::latency() reports. */
        $config->setTelemetryEnabled((bool) ($this->options['telemetry'] ?? false));
        $config->setWorkers((int) ($this->options['workers'] ?? 1));

        // Each limit is passed only when configured, so an unset one keeps the server's default.
        if (($this->options['max_connections'] ?? null) !== null) {
            $config->setMaxConnections((int) $this->options['max_connections']);
        }

        if (($this->options['max_inflight_requests'] ?? null) !== null) {
            $config->setMaxInflightRequests((int) $this->options['max_inflight_requests']);
        }

        if (($this->options['shutdown_timeout'] ?? null) !== null) {
            $config->setShutdownTimeout((int) $this->options['shutdown_timeout']);
        }

        if (($this->options['backpressure_target_ms'] ?? null) !== null) {
            $config->setBackpressureTargetMs((int) $this->options['backpressure_target_ms']);
        }
        $config->setLogSeverity(\TrueAsync\LogSeverity::INFO)
            ->setLogStream(STDERR);

        $autoloadPath  = $this->autoloadPath;
        $bootstrapPath = $this->bootstrapPath;

        $config->setBootloader(static function () use ($autoloadPath, $bootstrapPath) {
            $_ENV['APP_RUNNING_IN_CONSOLE'] = false;
            require $autoloadPath;
            $app = require $bootstrapPath;
            $app->make(\Illuminate\Contracts\Http\Kernel::class)->bootstrap();


            if (!class_exists(\TrueAsync\HttpServer::class)) {
                throw new \RuntimeException(
                    'TrueAsyncServer extension is not available. '.
                    'Make sure you are running under the TrueAsync server.'
                );
            }

            TrueAsyncServer::initializeApp($app);
        });

        return $config;
    }

    /**
     * Everything a worker needs before its first request.
     *
     * Runs once per worker thread, or once in this process when the server is not in
     * pool mode. Kept as a method of the server because applications and other packages
     * call it to initialise a thread of their own.
     */
    public static function initializeApp(Application $app): void
    {
        WorkerBootstrap::run($app);
    }

    /* A mount at the root exposes whatever the directory holds, so it is served
     * only where the configuration names it. The extension gained the prefix "/"
     * in 0.13.0 and made hide('*.php') cover every depth in 0.14.0; on anything
     * older such a mount throws at the constructor or serves admin/tools.php as
     * text, and refusing it with a line on stderr beats both. */
    private const ROOT_MOUNT_MINIMUM_SERVER = '0.14.0';

    private function rootMountIsServable(string $prefix): bool
    {
        if ($prefix !== '/') {
            return true;
        }

        $server = phpversion('true_async_server');

        if ($server !== false
            && version_compare($server, self::ROOT_MOUNT_MINIMUM_SERVER, '>=')) {
            return true;
        }

        fwrite(STDERR, sprintf(
            "async: skipping the static mount at \"/\" — it needs true_async_server %s, this build is %s\n",
            self::ROOT_MOUNT_MINIMUM_SERVER,
            $server === false ? 'absent' : $server
        ));

        return false;
    }

    /**
     * The mount options that map one to one onto the handler's setters. An option left out
     * keeps the server's default; a value the server refuses fails the start, as a bad root
     * does, rather than serving with a setting other than the one written.
     *
     * @param  array<string, mixed>  $sh  one entry of `static_handlers`
     *
     * @throws \InvalidArgumentException when `dotfiles` or `symlinks` names no policy
     */
    private function applyStaticOptions(StaticHandler $handler, array $sh): void
    {
        if (isset($sh['index'])) {
            $sh['index'] === false
                ? $handler->disableIndex()
                : $handler->setIndexFiles(...(array) $sh['index']);
        }

        if (isset($sh['dotfiles'])) {
            $handler->setDotfilePolicy(self::staticPolicy(StaticDotfiles::class, 'dotfiles', $sh['dotfiles']));
        }

        if (isset($sh['symlinks'])) {
            $handler->setSymlinkPolicy(self::staticPolicy(StaticSymlinks::class, 'symlinks', $sh['symlinks']));
        }

        if (isset($sh['cache_control'])) {
            $handler->setCacheControl((string) $sh['cache_control']);
        }

        foreach (self::staticMap('headers', $sh['headers'] ?? []) as $name => $value) {
            /* The server sets these headers last, over its own: a length or framing header
             * written here would describe a body other than the one sent. */
            if (in_array(strtolower($name), self::FRAMING_HEADERS, true)) {
                throw new \InvalidArgumentException("async: static mount option 'headers' must not set {$name}: the server frames the file itself");
            }

            $handler->setHeader($name, (string) $value);
        }

        foreach (self::staticMap('mime_types', $sh['mime_types'] ?? []) as $extension => $type) {
            $handler->setMimeType(ltrim($extension, '.'), (string) $type);
        }
    }

    private const FRAMING_HEADERS = ['content-length', 'transfer-encoding', 'content-range', 'connection'];

    /**
     * A name => value option, refused when written as a list: `['X-A: b']` would set a header
     * named `0`.
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when a key is not a name
     */
    private static function staticMap(string $option, mixed $value): array
    {
        foreach ((array) $value as $key => $_) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException("async: static mount option '{$option}' must map names to values, not be a list");
            }
        }

        return (array) $value;
    }

    /**
     * The case of a policy enum a config value names, in any letter case: `allow`, `ALLOW`.
     *
     * @template T of \UnitEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     *
     * @throws \InvalidArgumentException when the value names no case
     */
    private static function staticPolicy(string $enum, string $option, mixed $value): \UnitEnum
    {
        if ($value instanceof $enum) {
            return $value;
        }

        $given = is_scalar($value) ? (string) $value : get_debug_type($value);
        $name = strtoupper($given);

        foreach ($enum::cases() as $case) {
            if ($case->name === $name) {
                return $case;
            }
        }

        $known = strtolower(implode(', ', array_map(static fn (\UnitEnum $c) => $c->name, $enum::cases())));

        throw new \InvalidArgumentException("async: static mount option '{$option}' must be one of {$known}, got '{$given}'");
    }

    /**
     * Let the mount follow the symlinks the application publishes under its root.
     *
     * The server refuses a symlink that resolves outside the root, so the file behind
     * `php artisan storage:link` — public/storage pointing at storage/app/public — would be a
     * 404. The targets are the mount's `symlink_targets` when it names them, or else the
     * links of `filesystems.links` that live under this root, as `storage:link` creates them:
     * only what the application declared is reachable, nothing a stray link points at.
     *
     * Skipped on a server without StaticHandler::setSymlinkTargets() (true_async_server
     * before 1.1.0); a target the server refuses is named on stderr and left out.
     *
     * @param  mixed  $configured  the mount's `symlink_targets`, a list of directories; null
     *   to read `filesystems.links`
     */
    private function allowSymlinkTargets(StaticHandler $handler, string $root, mixed $configured): void
    {
        if ($configured !== null && !is_array($configured)) {
            fwrite(STDERR, "async: the static mount at {$root} ignores 'symlink_targets': it is not a list of directories\n");

            return;
        }

        if (!method_exists($handler, 'setSymlinkTargets')) {
            if ($configured !== null) {
                fwrite(STDERR, "async: the static mount at {$root} ignores 'symlink_targets': it needs true_async_server 1.1.0\n");
            }

            return;
        }

        $targets = $configured ?? $this->linkedTargetsUnder($root);
        $accepted = [];

        foreach ($targets as $target) {
            try {
                (new StaticHandler('/', $root))->setSymlinkTargets($target);
                $accepted[] = $target;
            } catch (\Throwable $e) {
                fwrite(STDERR, "async: the static mount at {$root} does not follow links into {$target}: {$e->getMessage()}\n");
            }
        }

        if ($accepted !== []) {
            $handler->setSymlinkTargets(...$accepted);
        }
    }

    /**
     * The existing targets of `filesystems.links` whose link lies under $root.
     *
     * @return list<string>
     */
    private function linkedTargetsUnder(string $root): array
    {
        if (!function_exists('app') || !app()->bound('config')) {
            return [];
        }

        // Compared resolved, so a root and a link spelled through different symlinks still meet;
        // the link's directory is resolved, not the link, which would lead to its target.
        $resolvedRoot = realpath($root);
        $targets = [];

        if ($resolvedRoot === false) {
            return [];
        }

        foreach ((array) app('config')->get('filesystems.links', []) as $link => $target) {
            if (!is_string($link) || !is_string($target) || !is_dir($target)) {
                continue;
            }

            $linkDirectory = realpath(dirname($link));

            if ($linkDirectory !== false
                && ($linkDirectory === $resolvedRoot || str_starts_with($linkDirectory, $resolvedRoot.'/'))) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    private function registerStaticHandlers(HttpServer $server): void
    {
        foreach (self::staticHandlersLongestPrefixFirst($this->options['static_handlers'] ?? []) as $sh) {
            $prefix = $sh['prefix'] ?? '/static/';
            $root   = $sh['root'] ?? '/data/static';

            if (!is_dir($root) || !$this->rootMountIsServable($prefix)) {
                continue;
            }

            $handler = new StaticHandler($prefix, $root);

            if (!empty($sh['precompressed'])) {
                $handler->enablePrecompressed(...$sh['precompressed']);
            }

            // The handler sends ETags unless told otherwise, so `false` has to be passed on too;
            // null, as from an unset env(), leaves the default.
            if (isset($sh['etag'])) {
                $handler->setEtagEnabled((bool) $sh['etag']);
            }

            if (!empty($sh['hide'])) {
                $handler->hide(...$sh['hide']);
            }

            $this->applyStaticOptions($handler, $sh);
            $this->allowSymlinkTargets($handler, $root, $sh['symlink_targets'] ?? null);

            // [max entries, ttl seconds]; the cache is off unless given, and `false` keeps it off.
            if (is_array($sh['open_file_cache'] ?? null)) {
                $cache      = $sh['open_file_cache'];
                $maxEntries = (int) ($cache[0] ?? 1024);
                $ttl        = (int) ($cache[1] ?? 60);
                $handler->setOpenFileCache($maxEntries, $ttl);
            }

            $onMissing = ($sh['on_missing'] ?? 'not_found') === 'next'
                ? StaticOnMissing::NEXT
                : StaticOnMissing::NOT_FOUND;

            $handler->setOnMissing($onMissing);

            $server->addStaticHandler($handler);
        }
    }

    /**
     * The configured static mounts, longest URL prefix first. The server matches mounts in
     * registration order, so the document-root mount at "/" has to come after every
     * sub-mount or it answers their files with its own settings.
     *
     * @param  array<int, array<string, mixed>>  $handlers
     * @return array<int, array<string, mixed>>
     */
    private static function staticHandlersLongestPrefixFirst(array $handlers): array
    {
        usort($handlers, static function (array $a, array $b): int {
            $aPrefix = $a['prefix'] ?? '/static/';
            $bPrefix = $b['prefix'] ?? '/static/';

            return strlen($bPrefix) <=> strlen($aPrefix);
        });

        return $handlers;
    }

    /**
     * The paths, relative to the base path, whose changes reload the workers; empty for none.
     *
     * `hot_reload` decides; a config published before it existed has no such key and watches in
     * the local environment only, as the shipped default does.
     *
     * @internal
     *
     * @param  array<string, mixed>  $options  the `async.server` options
     * @return list<string>
     */
    public static function hotReloadPaths(array $options, string $environment): array
    {
        if (! (bool) ($options['hot_reload'] ?? $environment === 'local')) {
            return [];
        }

        return array_values($options['hot_reload_paths'] ?? []);
    }

    /**
     * The port each kind of listener answers on, for a request whose Host header names none.
     *
     * The server does not say which listener took a connection, so the port is known only when
     * every bound listener of that kind shares it. Only HTTP/1.0 sends no Host, so HTTP/2 and
     * HTTP/3 listeners are left out: `auto` on 443 beside `http3` on 443 stays one port. A TLS
     * listener without a certificate is not bound and does not count.
     *
     * @param  list<array<string, mixed>>  $listeners
     * @return array{plain: ?int, tls: ?int}
     */
    private static function listenerPorts(array $listeners, bool $hasCert): array
    {
        $ports = ['plain' => [], 'tls' => []];

        foreach ($listeners as $listener) {
            $tls = ! empty($listener['tls']);

            if (($tls && ! $hasCert) || in_array($listener['protocol'] ?? 'auto', ['http2', 'http3'], true)) {
                continue;
            }

            $ports[$tls ? 'tls' : 'plain'][(int) ($listener['port'] ?? 8080)] = true;
        }

        return array_map(static fn (array $seen): ?int => count($seen) === 1 ? array_key_first($seen) : null, $ports);
    }

    private function convertRequest(HttpRequest $request): Request
    {
        // Taken in here: the server does not report when it read the request.
        $now    = microtime(true);
        $uri    = $request->getUri();
        $path   = $request->getPath();
        $method = $request->getMethod();
        $query  = $request->getQuery();

        // The transport, not X-Forwarded-Proto: behind a proxy, TrustProxies decides, unless
        // `https` says every request came over HTTPS, as OCTANE_HTTPS does for a proxy that
        // ends TLS and cannot be trusted by address.
        // isSecure() came with true-async/server#444; an older server has no TLS flag.
        $forcedHttps = !empty($this->options['https']);
        $tls = method_exists($request, 'isSecure') && $request->isSecure();
        $secure = $forcedHttps || $tls;

        $hostHeader = $request->getHeader('host') ?? '';
        $serverName = 'localhost';
        $serverPort = $secure ? 443 : 80;
        // TODO: refactoring
        if ($hostHeader !== '') {
            // A Host without a port names the scheme's default (RFC 9110 §7.2), whatever port took it.
            [$serverName, $port] = HostHeader::split($hostHeader);
            $serverPort = $port ?? $serverPort;
        } else {
            // Forced HTTPS came through a proxy, whose port is not this listener's.
            $serverPort = $forcedHttps && !$tls
                ? $serverPort
                : ($this->listenerPorts[$tls ? 'tls' : 'plain'] ?? $serverPort);
        }

        // TODO: refactoring and debug
        if (str_contains($uri, '://')) {
            $parsed     = parse_url($uri);
            $serverName = $parsed['host'] ?? $serverName;
            $serverPort = $parsed['port'] ?? $serverPort;
        }

        $server = [
            'REQUEST_METHOD'  => $method,
            'REQUEST_URI'     => $uri,
            'PATH_INFO'       => $path,
            // As sent, not rebuilt from getQuery(): a signed URL hashes these exact bytes.
            'QUERY_STRING'    => explode('?', $uri, 2)[1] ?? '',
            'SERVER_PROTOCOL' => 'HTTP/'.$request->getHttpVersion(),
            'SERVER_NAME'     => $serverName,
            'SERVER_PORT'     => $serverPort,
            'DOCUMENT_URI'    => $path,
            'SCRIPT_NAME'     => '',
            'SCRIPT_FILENAME' => '',
            // The peer of the socket; a Unix-socket listener has none, and loopback stands in.
            'REMOTE_ADDR'     => $request->getRemoteAddress() ?? '127.0.0.1',
            'CONTENT_TYPE'    => $request->getContentType() ?? '',
            'CONTENT_LENGTH'  => $request->getContentLength() ?? '',
            'REQUEST_TIME_FLOAT' => $now,
            'REQUEST_TIME'       => (int) $now,
        ];

        if ($secure) {
            $server['HTTPS'] = 'on';
        }

        $remotePort = $request->getRemotePort();

        if ($remotePort !== null) {
            $server['REMOTE_PORT'] = $remotePort;
        }

        if ($request->hasHeader('host')) {
            $server['HTTP_HOST'] = $request->getHeader('host');
        }

        foreach ($request->getHeaders() as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        /* With `https` on, every request is HTTPS even if a trusted proxy forwarded
         * X-Forwarded-Proto: http. TrustProxies would otherwise let that header override
         * HTTPS=on and make isSecure(), generated URLs and signed URLs disagree. */
        if ($forcedHttps && array_key_exists('HTTP_X_FORWARDED_PROTO', $server)) {
            $server['HTTP_X_FORWARDED_PROTO'] = 'https';
        }

        $converted = new Request(
            $query,
            $request->getPost(),
            [],
            $this->parseCookies($request),
            UploadedFiles::convert($request->getFiles()),
            $server,
            $request->getBody()
        );

        JsonBody::intoRequestBag($converted);

        return $converted;
    }

    /**
     * SIGTERM/SIGINT have no default disposition for a PID-1 process without
     * its own handler (the common case: a bare `php artisan async:serve` as
     * the container entrypoint) — the kernel simply drops them, and
     * HttpServer::start() blocks forever. TrueAsync's own signal() lets us
     * catch them like any other coroutine event and stop the server
     * ourselves, exactly like DevServer's hand-rolled accept loop already does.
     */
    private function registerShutdownSignals(HttpServer $server): void
    {
        spawn(function () use ($server): void {
            \Async\await_any_or_fail([
                \Async\signal(\Async\Signal::SIGINT),
                \Async\signal(\Async\Signal::SIGTERM),
            ]);

            try {
                $server->stop();
            } catch (\Cancellation) {
                // The runtime is shutting down, and start()'s teardown finishes the stop. The usual
                // case: in pool mode stop() waits for the workers; once they are gone, start()
                // returns, the command exits, and the graceful shutdown cancels this coroutine
                // while it is still queued to leave stop().
            } catch (\Throwable $e) {
                fwrite(STDERR, "[trueasync-server] graceful stop failed: {$e->getMessage()}\n");
            }
        });
    }

    private function registerGrpcHandlers(HttpServer $server): void
    {
        $handlers = $this->options['grpc_handlers'] ?? [];

        if ($handlers === []) {
            return;
        }

        // gRPC messages (protobuf) have no Symfony Request/Response equivalent,
        // so unlike addHttpHandler this bypasses the Laravel Kernel entirely.
        // The handler still runs after the same bootloader (DB pool, isolation
        // adapters are already active), just without routing/middleware.
        $server->addGrpcHandler(function (HttpRequest $taRequest, HttpResponse $taResponse) use ($handlers): void {
            RawIo::set($taRequest, $taResponse);

            $path = $taRequest->getPath();

            if (!isset($handlers[$path])) {
                $taResponse->setTrailer('grpc-status', '12'); // UNIMPLEMENTED
                $taResponse->setTrailer('grpc-message', "no handler registered for {$path}");

                return;
            }

            try {
                [$class, $method] = $handlers[$path];
                app($class)->$method($taRequest, $taResponse);
            } catch (\Throwable $e) {
                fwrite(STDERR, "\n!!! GRPC HANDLER ERROR ({$path}) !!!\n{$e}\n");

                if (!$taResponse->isEnded()) {
                    $taResponse->setTrailer('grpc-status', '13'); // INTERNAL
                    $taResponse->setTrailer('grpc-message', $e->getMessage());
                }
            }
        });
    }

    /**
     * @param  bool  $isHead  wire method, not Symfony's: middleware may rewrite the latter
     * @param  HttpRequest  $taRequest  the request answered
     */
    private function sendResponse(HttpResponse $taResponse, SymfonyResponse $response, bool $isHead, HttpRequest $taRequest): void
    {
        // Already streamed and closed directly (Sse::end(), or any other code
        // that wrote to trueasync_response() itself) — nothing left to send.
        /* write() leaves the response open with its setters sealed, so ended alone is not the
         * whole test. sendFile() seals it while raising neither flag and there is nothing to
         * ask, which is why the first setter doubles as the probe. */
        if ($taResponse->isEnded() || $taResponse->isHeadersSent()) {
            return;
        }

        try {
            $taResponse->setStatusCode($response->getStatusCode());
        } catch (HttpServerRuntimeException) {
            return;
        }

        // StreamedResponse and BinaryFileResponse hold no body to return, and answer false.
        $content = $response->getContent();
        $declaredLength = null;

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            /* A buffered body is counted by the server: compression re-encodes it, and a
             * Laravel value outlives later edits to the content. A streamed one keeps the
             * length it declares, as a file download does, so the client sees its size and a
             * 206 its range; the server then frames it by length and leaves it uncompressed.
             * HEAD has no body to count, so there the value is all the client gets
             * (RFC 9110 §9.3.2). A value the server would refuse is dropped. */
            if (!$isHead && strcasecmp($name, 'Content-Length') === 0) {
                $value = (string) ($values[0] ?? '');

                // 18 digits stay inside an int64 the server reads the value into.
                if ($content !== false || count($values) !== 1 || !ctype_digit($value) || strlen($value) > 18) {
                    continue;
                }

                $declaredLength = (int) $value;
            }

            $first = true;
            foreach ($values as $value) {
                if ($first) {
                    $taResponse->setHeader($name, $value);
                    $first = false;
                } else {
                    $taResponse->addHeader($name, $value);
                }
            }
        }

        foreach ($response->headers->getCookies() as $cookie) {
            $taResponse->addHeader('Set-Cookie', (string) $cookie);
        }

        if ($content === false) {
            $this->streamContent($taResponse, $response, $declaredLength);

            return;
        }

        if ($this->sendsNow($response, $content, $isHead, $taRequest)) {
            $this->sendNow($taResponse, $response, $content, $taRequest);

            return;
        }

        $taResponse->setBody($content);

        try {
            $taResponse->end();
        } catch (\Throwable $e) {
            if (! ClientAbort::is($e)) {
                throw $e;
            }
        }
    }

    /**
     * Whether a buffered body goes out before the handler returns, ahead of terminate().
     *
     * A body set with setBody() leaves only once the handler returns, after terminate(), the
     * Sentry flush and every terminating callback, all of which the client waits through. One
     * written with write() leaves at once, as fastcgi_finish_request() lets it under php-fpm.
     *
     * HEAD and the statuses that carry no body keep the buffered path: write() refuses them.
     * So does an empty body, which end() alone cannot send early. A body above
     * EARLY_SEND_MAX_BYTES does too, and a body the server would compress for an HTTP/1.0
     * client, nginx's default to its upstreams: without chunked framing it needs a length,
     * and a declared length would cost it the compression it gets on the buffered path: write() waits for a slow client to take
     * it, and the request's coroutine, its pooled connections and its in-flight slot would
     * wait with it.
     */
    private function sendsNow(SymfonyResponse $response, string $content, bool $isHead, HttpRequest $taRequest): bool
    {
        if ($isHead || $content === '' || strlen($content) > self::EARLY_SEND_MAX_BYTES) {
            return false;
        }

        $status = $response->getStatusCode();

        if ($status < 200 || in_array($status, [204, 205, 304], true)) {
            return false;
        }

        return $taRequest->getHttpVersion() !== '1.0' || ! $this->wouldCompress($response, strlen($content), $taRequest);
    }

    /**
     * Write a buffered body and end the response, so the client has it while terminate() runs.
     *
     * A body the server would compress is written without a length: declared, a length
     * switches compression off. The server's choice is mirrored from its defaults, which this
     * package does not change: compression on, a body of at least the minimum size, a type
     * on the list, a client that accepts an encoding the server has, no Range. Any other
     * body declares its length and goes out unchunked; where the mirror says compress and
     * the server does not, the body goes out chunked and plain. An HTTP/1.0 client always
     * gets the length: without one its body could only end by closing the connection, and
     * sendsNow() keeps one whose body would be compressed on the buffered path.
     *
     * A client already gone is an ordinary end. Any other failure before the headers left is
     * rethrown, for the caller to answer 500.
     */
    private function sendNow(HttpResponse $taResponse, SymfonyResponse $response, string $content, HttpRequest $taRequest): void
    {
        if ($taRequest->getHttpVersion() === '1.0' || ! $this->wouldCompress($response, strlen($content), $taRequest)) {
            $taResponse->setHeader('Content-Length', (string) strlen($content));
        }

        try {
            $taResponse->write($content);
            $taResponse->end();
        } catch (\Throwable $e) {
            if (ClientAbort::is($e)) {
                if ($taResponse->isHeadersSent()
                    && method_exists($taResponse, 'abort')
                    && ! $taResponse->isEnded()) {
                    $taResponse->abort();
                }

                return;
            }

            if (! $taResponse->isHeadersSent()) {
                throw $e;
            }

            if (method_exists($taResponse, 'abort') && ! $taResponse->isEnded()) {
                $taResponse->abort();
            }
        }
    }

    private function wouldCompress(SymfonyResponse $response, int $length, HttpRequest $taRequest): bool
    {
        if (! ($this->options['compression'] ?? true) || $response->headers->has('Content-Encoding')
            || $taRequest->hasHeader('range')) {
            return false;
        }

        $this->compressionDefaults ??= (static function (): array {
            $config = new HttpServerConfig();

            return [$config->getCompressionMinSize(), $config->getCompressionMimeTypes()];
        })();

        [$minSize, $types] = $this->compressionDefaults;
        $mediaType = strtolower(trim(explode(';', (string) $response->headers->get('Content-Type', ''))[0]));

        return $length >= $minSize
            && in_array($mediaType, $types, true)
            && self::acceptsAnEncoding($taRequest->getHeader('accept-encoding') ?? '');
    }

    /** Whether Accept-Encoding offers a coding the server has, or `*`, with a q above 0. */
    private static function acceptsAnEncoding(string $header): bool
    {
        foreach (explode(',', $header) as $offer) {
            $parts = array_map('trim', explode(';', $offer));
            $coding = strtolower(array_shift($parts));

            if (! in_array($coding, ['gzip', 'x-gzip', 'br', 'zstd', '*'], true)) {
                continue;
            }

            $q = 1.0;
            foreach ($parts as $param) {
                if (preg_match('/^q\s*=\s*([0-9.]+)$/i', $param, $m) === 1) {
                    $q = (float) $m[1];
                }
            }

            if ($q > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forward a response that writes its own body to standard output.
     *
     * Chunked framing, or framing by length when the response declares one, with the peer's
     * backpressure reaching this coroutine. What the body is stays Symfony's: ranges, the
     * deferred deletion of a download, the generator of a stream.
     *
     * A body longer than $declaredLength is cut to it, as nginx in front of php-fpm cuts it, and
     * the cut is logged: the server would refuse the whole chunk that passes the length. A body
     * that writes less is aborted by the server when it ends; one that writes nothing goes out
     * as an empty body with the server's own length of 0.
     *
     * Rethrows, so the caller logs the failure and answers 500 while nothing is on the wire yet.
     * Past the first chunk the response is aborted first: the server would otherwise end it with
     * the zero-length chunk of a whole body. A peer that hangs up counts as an ordinary end.
     */
    private function streamContent(HttpResponse $taResponse, SymfonyResponse $response, ?int $declaredLength): void
    {
        /* Deflate holds its output back until it has enough of it, and text compresses well
         * enough that a whole slow stream can fit inside that holdback: measured, 350 KB of
         * CSV produced over 1.5 s arrived as one 10 KB burst at the end. A file is no gain to
         * compress and its ranges must not be; a declared length switches compression off by
         * itself, and this covers a file without one. */
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            $taResponse->setNoCompression();
        }

        $remaining = $declaredLength;
        $cut = false;

        try {
            $delivered = StreamedBody::forward(
                $response,
                static function (string $chunk) use ($taResponse, &$remaining, &$cut, $declaredLength): void {
                    if ($remaining !== null && strlen($chunk) > $remaining) {
                        if (! $cut) {
                            $cut = true;
                            fwrite(STDERR, sprintf(
                                "[async] the response body passed its Content-Length of %d bytes; the rest is not sent\n",
                                $declaredLength
                            ));
                        }

                        $chunk = substr($chunk, 0, $remaining);
                    }

                    if ($chunk === '') {
                        return;
                    }

                    if ($remaining !== null) {
                        $remaining -= strlen($chunk);
                    }

                    $taResponse->write($chunk);
                }
            );
        } catch (\Throwable $e) {
            if (ClientAbort::is($e)) {
                if ($taResponse->isHeadersSent() && method_exists($taResponse, 'abort')) {
                    $taResponse->abort();
                }

                return;
            }

            // abort() came with server 0.17.0; it leaves a response that never started streaming alone.
            if ($taResponse->isHeadersSent() && method_exists($taResponse, 'abort')) {
                $taResponse->abort();
            }

            throw $e;
        }

        if (! $delivered) {
            return;
        }

        try {
            $taResponse->end();
        } catch (\Throwable $e) {
            if (! ClientAbort::is($e)) {
                throw $e;
            }
        }
    }

    /**
     * The cookies as PHP would put them in $_COOKIE: the extension decodes them itself from
     * server 0.18.0 on, and an older build leaves the header to CookieHeader.
     *
     * @return array<string, string|array>
     */
    private function parseCookies(HttpRequest $request): array
    {
        if (method_exists($request, 'getCookies')) {
            return $request->getCookies();
        }

        return CookieHeader::parse($request->getHeader('cookie') ?? '');
    }
}