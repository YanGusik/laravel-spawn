<?php

namespace Spawn\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Spawn\Laravel\Foundation\RequestContext;
use Spawn\Laravel\Http\TrustedProxy;

/**
 * Laravel's TrustProxies, or the application's subclass of it, whose decision holds for the
 * whole request.
 *
 * Symfony reads the trusted proxies from a static on every `ip()`, `isSecure()` or `getHost()`,
 * and the middleware writes that static per request: for `*` and `REMOTE_ADDR` it is the calling
 * address. An overlapping request from another balancer node replaces it, and the first one then
 * distrusts its own proxy.
 *
 * The middleware decides as it always did. The list it wrote is kept in the request's context,
 * and once two requests have written different lists, the static holds {@see TrustedProxy}
 * entries that read the list of whichever request asks. Until then the list is one for all and
 * stays as written: a fixed list of proxies costs nothing here.
 */
final class PerRequestTrustedProxies extends TrustProxies
{
    /** @var list<string|null>|null  the list the previous request got */
    private static ?array $lastList = null;

    /** @var list<TrustedProxy>  as many as the longest list so far; it never shrinks under a request that needs them */
    private static array $entries = [];

    private static bool $listsDiffer = false;

    public function __construct(private readonly TrustProxies $middleware)
    {
    }

    public function handle(Request $request, Closure $next, mixed ...$parameters)
    {
        return $this->middleware->handle($request, static function (Request $request) use ($next) {
            // Nothing can suspend between the middleware's write and this read.
            self::keepForRequest(array_values(array_filter(
                Request::getTrustedProxies(),
                // Left by an earlier request when a subclass passed this one on without deciding.
                static fn (mixed $proxy): bool => ! $proxy instanceof TrustedProxy,
            )));

            return $next($request);
        }, ...$parameters);
    }

    /**
     * Laravel calls it on every middleware that has one; the subclass may.
     */
    public function terminate($request, $response): void
    {
        if (method_exists($this->middleware, 'terminate')) {
            $this->middleware->terminate($request, $response);
        }
    }

    /**
     * @param  list<string|null>  $proxies
     */
    private static function keepForRequest(array $proxies): void
    {
        RequestContext::current()->set(TrustedProxy::LIST_KEY, $proxies, replace: true);

        self::$listsDiffer = self::$listsDiffer || (self::$lastList !== null && self::$lastList !== $proxies);
        self::$lastList = $proxies;

        if (! self::$listsDiffer) {
            return;
        }

        for ($index = count(self::$entries); $index < count($proxies); $index++) {
            self::$entries[] = new TrustedProxy($index);
        }

        Request::setTrustedProxies(self::$entries, Request::getTrustedHeaderSet());
    }
}
