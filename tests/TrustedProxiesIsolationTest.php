<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Spawn\Laravel\Foundation\AsyncApplication;

use function Async\delay;

class TrustingKernel extends HttpKernel
{
    protected $middleware = [TrustProxies::class];
}

/**
 * The middleware as an application of the older skeleton has it: a class of its own.
 */
class ApplicationTrustProxies extends TrustProxies
{
    protected $proxies = '*';

    public function handle(Request $request, \Closure $next)
    {
        return $request->headers->has('X-Skip') ? $next($request) : parent::handle($request, $next);
    }
}

class ApplicationTrustingKernel extends HttpKernel
{
    protected $middleware = [ApplicationTrustProxies::class];
}

/**
 * Which proxies a request trusts is decided from its own peer, whatever requests overlap it.
 *
 * Symfony keeps the trusted proxies in a static of the Request class, and TrustProxies writes the
 * calling address there for `*` and `REMOTE_ADDR`. Each request here waits after the middleware
 * ran, so the last one to arrive has written the static by the time the first reads it.
 */
class TrustedProxiesIsolationTest extends AsyncTestCase
{
    use BootsHttpApplication;

    private array $trustedProxies;

    private int $trustedHeaders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trustedProxies = Request::getTrustedProxies();
        $this->trustedHeaders = Request::getTrustedHeaderSet();
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        Request::setTrustedProxies($this->trustedProxies, $this->trustedHeaders);

        parent::tearDown();
    }

    public function test_every_balancer_node_is_trusted_for_its_own_request(): void
    {
        TrustProxies::at('*');

        $seen = $this->serveTogether([
            'first'  => $this->from('10.0.0.1', ['X-Forwarded-For' => '203.0.113.1', 'X-Forwarded-Proto' => 'https']),
            'second' => $this->from('10.0.0.2', ['X-Forwarded-For' => '203.0.113.2', 'X-Forwarded-Proto' => 'https']),
            'ipv6'   => $this->from('fd00::3', ['X-Forwarded-For' => '2001:db8::7', 'X-Forwarded-Proto' => 'https']),
        ]);

        $this->assertSame(['203.0.113.1', true], [$seen['first']['ip'], $seen['first']['secure']]);
        $this->assertSame(['203.0.113.2', true], [$seen['second']['ip'], $seen['second']['secure']]);
        $this->assertSame(['2001:db8::7', true], [$seen['ipv6']['ip'], $seen['ipv6']['secure']]);
    }

    /**
     * The balancer appends the address it was called from, so the last hop is the client and all before it is the
     * client's own claim. The other request comes from that client directly: its address must not count as a proxy here.
     */
    public function test_a_client_cannot_spoof_its_address_through_the_forwarded_chain(): void
    {
        TrustProxies::at('*');

        $seen = $this->serveTogether([
            'proxied' => $this->from('10.0.0.1', ['X-Forwarded-For' => '198.51.100.66, 203.0.113.1']),
            'direct'  => $this->from('203.0.113.1'),
        ]);

        $this->assertSame('203.0.113.1', $seen['proxied']['ip']);
        // Symfony's order: the address the proxy vouches for first, the client's claim after it.
        $this->assertSame(['203.0.113.1', '198.51.100.66'], $seen['proxied']['ips']);
    }

    public function test_remote_addr_beside_a_range_trusts_the_peer_and_the_range(): void
    {
        TrustProxies::at(['REMOTE_ADDR', '192.168.0.0/16']);

        $seen = $this->serveTogether([
            'first'  => $this->from('10.0.0.1', ['X-Forwarded-For' => '203.0.113.1, 192.168.1.1']),
            'second' => $this->from('10.0.0.2', ['X-Forwarded-For' => '203.0.113.2, 10.0.0.1']),
        ]);

        $this->assertSame('203.0.113.1', $seen['first']['ip']);
        // 10.0.0.1 is the peer of the other request, not of this one.
        $this->assertSame('10.0.0.1', $seen['second']['ip']);
    }

    public function test_an_explicit_list_trusts_the_listed_proxies_only(): void
    {
        TrustProxies::at(['10.0.0.1', '192.168.0.0/16']);

        $seen = $this->serveTogether([
            'listed'   => $this->from('10.0.0.1', ['X-Forwarded-For' => '203.0.113.1, 192.168.1.1', 'X-Forwarded-Proto' => 'https']),
            'ranged'   => $this->from('192.168.7.7', ['X-Forwarded-For' => '203.0.113.2']),
            'stranger' => $this->from('198.51.100.66', ['X-Forwarded-For' => '203.0.113.3', 'X-Forwarded-Proto' => 'https']),
        ]);

        $this->assertSame(['203.0.113.1', true], [$seen['listed']['ip'], $seen['listed']['secure']]);
        $this->assertSame('203.0.113.2', $seen['ranged']['ip']);
        $this->assertSame(['198.51.100.66', false], [$seen['stranger']['ip'], $seen['stranger']['secure']]);
    }

    public function test_only_the_configured_headers_are_trusted(): void
    {
        TrustProxies::at('*');
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);

        $headers = ['X-Forwarded-For' => '203.0.113.1', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'forged.test'];

        $seen = $this->serveTogether([
            'first'  => $this->from('10.0.0.1', $headers),
            'second' => $this->from('10.0.0.2', $headers),
        ]);

        $this->assertSame(['203.0.113.1', false, 'localhost'], [$seen['first']['ip'], $seen['first']['secure'], $seen['first']['host']]);
    }

    public function test_an_application_middleware_that_extends_laravels_is_covered(): void
    {
        $seen = $this->serveTogether([
            'first'  => $this->from('10.0.0.1', ['X-Forwarded-For' => '203.0.113.1']),
            'second' => $this->from('10.0.0.2', ['X-Forwarded-For' => '203.0.113.2']),
        ], ApplicationTrustingKernel::class);

        $this->assertSame(['203.0.113.1', '203.0.113.2'], [$seen['first']['ip'], $seen['second']['ip']]);
    }

    /**
     * A subclass may let a request through before Laravel's part runs; it decided nothing about that request.
     */
    public function test_a_middleware_that_skips_the_decision_trusts_nobody(): void
    {
        $seen = $this->serveTogether([
            'first'   => $this->from('10.0.0.1', ['X-Forwarded-For' => '203.0.113.1']),
            'second'  => $this->from('10.0.0.2', ['X-Forwarded-For' => '203.0.113.2']),
            'skipped' => $this->from('10.0.0.3', ['X-Forwarded-For' => '203.0.113.3', 'X-Skip' => '1']),
        ], ApplicationTrustingKernel::class);

        $this->assertSame(
            ['203.0.113.1', '203.0.113.2', '10.0.0.3'],
            [$seen['first']['ip'], $seen['second']['ip'], $seen['skipped']['ip']],
        );
    }

    /**
     * Laravel copies the request into a FormRequest of the application's class.
     */
    public function test_a_form_request_reads_the_same_trust(): void
    {
        TrustProxies::at('*');

        $seen = $this->serveTogether([
            'first'  => $this->from('10.0.0.1', ['X-Forwarded-For' => '203.0.113.1']),
            'second' => $this->from('10.0.0.2', ['X-Forwarded-For' => '203.0.113.2']),
        ]);

        $this->assertSame(['203.0.113.1', '203.0.113.2'], [$seen['first']['form_ip'], $seen['second']['form_ip']]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function from(string $peer, array $headers = []): Request
    {
        $request = Request::create('/who', 'GET', server: ['REMOTE_ADDR' => $peer]);
        $request->headers->add($headers);

        return $request;
    }

    /**
     * Serve the requests so that each one is past the middleware before any reads its client.
     *
     * @param  array<string, Request>  $requests
     * @return array<string, array<string, mixed>>
     */
    private function serveTogether(array $requests, string $kernel = TrustingKernel::class): array
    {
        $app = $this->httpApp($kernel);

        $app['router']->get('/who', static function (Request $request) {
            delay(50);

            return [
                'ip'      => $request->ip(),
                'ips'     => $request->ips(),
                'secure'  => $request->isSecure(),
                'host'    => $request->getHost(),
                'form_ip' => FormRequest::createFrom($request, new FormRequest())->ip(),
            ];
        });

        $app->enableAsyncMode();
        $app->make(KernelContract::class);

        return $this->runParallel(array_map(
            fn (Request $request) => fn (): array => json_decode($this->serve($app, $request), true),
            $requests,
        ));
    }
}
