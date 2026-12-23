<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Scoped Services
    |--------------------------------------------------------------------------
    |
    | Services listed here will be resolved per-coroutine instead of shared
    | as singletons. Use this for third-party packages that hold request state.
    |
    | Example:
    |   \SomePackage\Manager::class,
    |
    */

    'scoped_services' => [],

    /*
    |--------------------------------------------------------------------------
    | Boot Providers
    |--------------------------------------------------------------------------
    |
    | Service providers registered when a worker starts, after the deferred
    | ones. A provider Laravel defers until an event (`when()`) would otherwise
    | register inside the request that fires it, and what it configures would
    | reach that request only. The worker names such a provider in the error log.
    |
    */

    'boot_providers' => [],

    /*
    |--------------------------------------------------------------------------
    | Startup Diagnostics
    |--------------------------------------------------------------------------
    |
    | Report scoped services that bootstrap configured but no coroutine will
    | inherit — a service whose provider called extend() or a setter on the
    | resolved object, with no scopedSeeder() to carry that over. Such a service
    | resolves happily and then behaves as if it had never been configured, so
    | turn this on when a driver, macro or handler registered at boot appears to
    | vanish under the async server.
    |
    */

    'diagnostics' => false,

    /*
    |--------------------------------------------------------------------------
    | Atomic Throttling
    |--------------------------------------------------------------------------
    |
    | Laravel's `throttle` middleware reads the counter and raises it in two
    | calls, and every request whose read lands before the first write is
    | admitted. One worker serves as many coroutines as arrive, so a burst
    | against `throttle:5,1` is admitted in full rather than five at a time.
    | With this on, the middleware charges first and decides on what `hit()`
    | returns, which leaves no window; the rejected request pays for its
    | attempt, and nothing else about the response changes. The same goes for
    | `RateLimiter::attempt()`, which charges before it runs the callback.
    | Turn it off to run Laravel's own middleware and limiter.
    |
    */

    'atomic_throttle' => true,

    /*
    |--------------------------------------------------------------------------
    | Database Connection Pool
    |--------------------------------------------------------------------------
    |
    | When the async server is running, the coroutines of a worker share the
    | configured connections, and TrueAsync's built-in pool gives each one a
    | physical connection of its own, reused instead of opened per request.
    | A request that rewrites a connection's settings with config() and calls
    | DB::purge(), or makes one with DB::build() or DB::connectUsing(), has that
    | connection to itself, closed when it ends. At boot those two are for all.
    |
    */

    'db_pool' => [
        'enabled' => true,
        'min'     => 2,
        'max'     => 10,
        'healthcheck_interval' => 30, // seconds, 0 = disabled
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Connection Pool
    |--------------------------------------------------------------------------
    |
    | RedisManager hands the same connection to every coroutine, so without a
    | pool concurrent commands interleave on one socket and the protocol breaks.
    | With the pool each coroutine borrows its own physical connection.
    |
    | 'mux' reserves connections for multiplexing: stateless commands (GET/SET)
    | from many coroutines share one socket and are pipelined, while MULTI,
    | WATCH, SUBSCRIBE and blocking commands still take a private connection.
    | 0 disables multiplexing and uses checkout only.
    |
    | Requires the TrueAsync build of phpredis. Redis Cluster is not pooled.
    |
    | A connection with a serializer or compression also gets a second pool,
    | with no multiplexing and no warm sockets, for the rate limiter's raw
    | counters: it can open up to 'max' more sockets per connection and worker.
    | A TLS host ('tls://', 'scheme' => 'tls') or any 'context' runs with 'mux'
    | 0, because multiplexed sockets bypass TLS. A unix socket 'host' needs no
    | 'port'.
    |
    */

    'redis_pool' => [
        'enabled' => true,
        'min'     => 0,
        'max'     => 10,
        'mux'     => 0,
    ],

    /*
    |--------------------------------------------------------------------------
    | SMTP Connection Pool
    |--------------------------------------------------------------------------
    |
    | One mailer per worker means one SMTP socket, and a message is a sequence
    | of commands on it rather than a single round trip, so concurrent sends
    | interleave: a protocol error, or a body delivered under another request's
    | envelope. With the pool a send borrows a connection for one message.
    |
    | 'max' counts connections per SMTP mailer, not per worker: a failover or
    | roundrobin mailer pools each of its SMTP members separately. A mailer that
    | sets 'max_per_second' wants 'max' => 1, or that rate divided by 'max':
    | Symfony enforces the rate on each connection, so a pool of five sends five
    | times the cap.
    |
    | 'acquire_timeout' is how long a send waits for a free connection, in
    | seconds; 0 waits, leaving the deadline to the request or the queue job.
    | A wait that does expire is reported as Async\TimeoutException, which
    | failover deliberately does not catch — a busy pool is not a dead relay.
    |
    | A failed send reports after at most twice the mailer's 'timeout'
    | (default_socket_timeout, 60 seconds, when unset): the reply that never
    | comes, and the reply to the QUIT the transport sends after it. The
    | connection is dropped, not reused.
    |
    | An application that registers its own 'smtp' transport creator keeps it,
    | and keeps the single shared connection that comes with it.
    |
    */

    'mail_pool' => [
        'enabled'         => true,
        'max'             => 5,
        'acquire_timeout' => 0,
    ],

    /*
    |--------------------------------------------------------------------------
    | gRPC Handlers
    |--------------------------------------------------------------------------
    |
    | gRPC messages (protobuf) have no Symfony Request/Response equivalent, so
    | they bypass routing/middleware/the HTTP Kernel entirely. Map each fully
    | qualified method path to a [class, method] pair; the method receives the
    | raw (TrueAsync\HttpRequest $req, TrueAsync\HttpResponse $res) and reads/
    | writes messages with $req->readMessage() / $res->writeMessage().
    |
    | Example:
    |   '/profile.ProfileService/GetProfile' => [
    |       \App\Grpc\ProfileServiceHandler::class, 'getProfile',
    |   ],
    |
    */

    'grpc_handlers' => [],

    /*
    |--------------------------------------------------------------------------
    | Async Server
    |--------------------------------------------------------------------------
    |
    | Configuration for the TrueAsync HTTP server. The server can listen
    | on multiple interfaces and protocols simultaneously.
    |
    */

    'server' => [

        /*
        |--------------------------------------------------------------------------
        | Listeners
        |--------------------------------------------------------------------------
        |
        | Define the TCP interfaces the server should bind to. Each listener
        | can use a specific HTTP protocol version and optional TLS.
        |
        | Available protocols: auto, http1, http2, http3
        |
        */

        'listeners' => [
            [
                'host'     => env('ASYNC_HOST', '0.0.0.0'),
                'port'     => (int) env('ASYNC_PORT', 8080),
                'tls'      => (bool) env('ASYNC_TLS', false),
                'protocol' => env('ASYNC_PROTOCOL', 'auto'), // auto, http1, http2, http3
            ],
        ],

        /*
        |--------------------------------------------------------------------------
        | Workers
        |--------------------------------------------------------------------------
        |
        | Number of worker threads for the multi-threaded server command
        | (async:workers). 0 means auto-detect based on CPU core count.
        |
        */

        'workers' => (int) env('ASYNC_WORKERS', 0),

        /*
        |--------------------------------------------------------------------------
        | TLS Certificates
        |--------------------------------------------------------------------------
        |
        | Absolute paths to the TLS certificate and private key. Used when
        | at least one listener has 'tls' => true.
        |
        */

        'tls_cert' => env('ASYNC_TLS_CERT', '/certs/server.crt'),
        'tls_key'  => env('ASYNC_TLS_KEY', '/certs/server.key'),

        /*
        |--------------------------------------------------------------------------
        | HTTPS Behind a Proxy
        |--------------------------------------------------------------------------
        |
        | true marks every request as one that came over HTTPS: HTTPS is on, a
        | Host without a port is on 443, and isSecure(), url(), signed URLs and
        | secure cookies follow. For a proxy or load balancer that ends TLS and
        | forwards plain HTTP, when TrustProxies cannot trust it by address. As
        | OCTANE_HTTPS. It serves no TLS itself: that is a listener's 'tls'.
        | Leave it false when any request can reach the server over plain HTTP
        | some other way.
        |
        */

        'https' => (bool) env('ASYNC_HTTPS', false),

        /*
        |--------------------------------------------------------------------------
        | Socket & HTTP Settings
        |--------------------------------------------------------------------------
        */

        'backlog'       => (int) env('ASYNC_BACKLOG', 2048),
        'compression'   => (bool) env('ASYNC_COMPRESSION', true),
        'max_body_size' => (int) env('ASYNC_MAX_BODY_SIZE', 32 * 1024 * 1024),
        // Seconds a graceful stop waits for requests in flight; the server's own default when null.
        // A blank value counts as unset: 0 would cancel requests in flight at once.
        'shutdown_timeout' => is_numeric(env('ASYNC_SHUTDOWN_TIMEOUT')) ? (int) env('ASYNC_SHUTDOWN_TIMEOUT') : null,
        'read_timeout'  => (int) env('ASYNC_READ_TIMEOUT', 60),
        'write_timeout' => (int) env('ASYNC_WRITE_TIMEOUT', 60),

        /*
        |--------------------------------------------------------------------------
        | Admission Limits
        |--------------------------------------------------------------------------
        |
        | Left null, each takes the server's own default: no connection cap, an
        | in-flight cap of ten times max_connections (none without one), and
        | CoDel back-pressure on accept with a 5 ms target. A request over the
        | in-flight cap is answered 503 with Retry-After. For slow handlers
        | (database, I/O) the server suggests a back-pressure target of 50 to
        | 100 ms; 0 switches it off.
        |
        */

        'max_connections'        => env('ASYNC_MAX_CONNECTIONS'),
        'max_inflight_requests'  => env('ASYNC_MAX_INFLIGHT_REQUESTS'),
        'backpressure_target_ms' => env('ASYNC_BACKPRESSURE_TARGET_MS'),

        /*
        |--------------------------------------------------------------------------
        | Statistics
        |--------------------------------------------------------------------------
        |
        | Read the per-worker counters — requests, responses by status class, live
        | connections, streaming and HTTP/2 traffic — through
        | Spawn\Laravel\Server\ServerMetrics. The increments themselves always run;
        | with this off the server allocates no counter slab and
        | ServerMetrics::isAvailable() returns false.
        |
        | The server publishes nothing on its own: expose the counters from a route of
        | your own, in whichever format your monitoring reads. See docs/METRICS.md.
        |
        */

        'stats' => (bool) env('ASYNC_STATS', true),

        /*
        |--------------------------------------------------------------------------
        | Request Telemetry
        |--------------------------------------------------------------------------
        |
        | Parse incoming W3C Trace Context headers and stamp every request, which is
        | what ServerMetrics::latency() reports: the wait before the handler ran and
        | the handler's own time. With this off those timings read zero and a request
        | costs no clock reads.
        |
        */

        'telemetry' => (bool) env('ASYNC_TELEMETRY', false),

        /*
        |--------------------------------------------------------------------------
        | Static File Handlers
        |--------------------------------------------------------------------------
        |
        | Map URL prefixes to local directories for direct static file serving
        | bypassing the Laravel kernel. Nothing is served that is not listed
        | here: an empty list means every request reaches the kernel.
        |
        | The first entry is Laravel's own document root, the files a web server
        | would have served before PHP ever saw the request. Behind nginx they
        | never reach this process; served by this process they have to be named.
        | 'on_missing' => 'next' is what makes a mount at "/" usable — a path
        | with no file behind it goes on to the kernel — and 'hide' keeps
        | public/index.php off the wire, since the front controller's source is
        | not a response. 'dotfiles' => 'ignore' serves no dotfile and passes the
        | request on, so the application's /.well-known routes are reached. Delete
        | the entry to serve nothing from disk.
        |
        | Requires true_async_server 0.14.0 for the mount at "/"; on an older
        | build it is skipped with a line on stderr.
        |
        | Mounts are registered longest prefix first, whatever their order here, so
        | the mount at "/" answers only paths no more specific mount took.
        |
        | 'etag' is on unless set to false. 'open_file_cache' => [entries, ttl]
        | caches open files; it is off unless given.
        |
        | Further mount options, each left to the server's default when absent:
        |   'index'         => ['index.html'], or false for no index file
        |   'dotfiles'      => 'deny' (default, 404) | 'allow' | 'ignore'
        |                      ('ignore' passes the request on where 'on_missing'
        |                      is 'next', as on the '/' mount, else 404)
        |   'symlinks'      => 'reject' (default) | 'follow' | 'owner_match'
        |   'cache_control' => 'public, max-age=31536000, immutable'
        |   'headers'       => ['X-Content-Type-Options' => 'nosniff']
        |                      (sent over the server's own; Content-Length and the
        |                      other framing headers are refused)
        |   'mime_types'    => ['wasm' => 'application/wasm']
        | Serving /.well-known files from disk (ACME) needs 'allow', which also
        | serves every other dotfile under the root: hide the ones you keep there,
        | such as '.htaccess'.
        |
        | A symlink that leads out of the root is followed only into the targets
        | of filesystems.links whose link lies under the root, as
        | `php artisan storage:link` creates public/storage; 'symlink_targets'
        | => [dirs] names them instead. Needs true_async_server 1.1.0.
        |
        | Example of a second mount:
        |   [
        |       'prefix' => '/assets/',
        |       'root'   => public_path('assets'),
        |       'etag'   => true,
        |       'hide'   => ['*.php'],
        |       'precompressed' => ['br', 'gzip'],
        |   ]
        |
        */

        'static_handlers' => [
            [
                'prefix'     => '/',
                'root'       => public_path(),
                'etag'       => true,
                'on_missing' => 'next',
                'hide'       => ['*.php'],
                'dotfiles'   => 'ignore',
            ],
        ],

        /*
        |--------------------------------------------------------------------------
        | Hot Reload
        |--------------------------------------------------------------------------
        |
        | Configure hot reload for the TrueAsync server during development.
        | When enabled, the server watches the configured paths and automatically
        | reloads whenever a file changes.
        |
        | It is on in the local environment and off elsewhere unless
        | ASYNC_HOT_RELOAD says otherwise. A SIGHUP reloads the workers in every
        | environment.
        |
        | Paths are relative to the application base path.
        |
        */

        'hot_reload' => (bool) env('ASYNC_HOT_RELOAD', env('APP_ENV') === 'local'),

        'hot_reload_paths' => [
            'app',
            'bootstrap',
            'config',
            'resources',
            'routes',
        ],
    ],

];
