<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\TestCase;
use Spawn\Laravel\Server\TrueAsyncServer;
use Illuminate\Http\Request;

/**
 * `async.server.https`: every request counts as one that came over HTTPS, for a proxy that ends
 * TLS and forwards plain HTTP. The request is parsed by the extension, as the server parses it.
 */
class ForcedHttpsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!function_exists('TrueAsync\http_parse_request')) {
            $this->markTestSkipped('The true_async_server extension is not loaded.');
        }
    }

    public function test_a_plain_request_is_secure_when_https_is_on(): void
    {
        $request = $this->convert("GET /x HTTP/1.1\r\nHost: example.com\r\n\r\n", ['https' => true]);

        $this->assertTrue($request->isSecure());
        $this->assertSame('on', $request->server('HTTPS'));
        $this->assertSame(443, $request->getPort());
        $this->assertSame('https://example.com/x', $request->url());
    }

    public function test_a_port_in_the_host_is_kept(): void
    {
        $request = $this->convert("GET /x HTTP/1.1\r\nHost: example.com:8443\r\n\r\n", ['https' => true]);

        $this->assertSame('https://example.com:8443/x', $request->url());
    }

    /** The proxy's port is not the listener's: a request without Host is on 443. */
    public function test_a_request_without_a_host_is_on_443(): void
    {
        $request = $this->convert("GET /x HTTP/1.0\r\n\r\n", ['https' => true]);

        $this->assertSame(443, $request->getPort());
        $this->assertSame('https://localhost/x', $request->url());
    }

    public function test_without_the_option_a_plain_request_stays_plain(): void
    {
        $request = $this->convert("GET /x HTTP/1.1\r\nHost: example.com\r\n\r\n", []);

        $this->assertFalse($request->isSecure());
        $this->assertSame('http://example.com/x', $request->url());
    }

    /** A trusted proxy's X-Forwarded-Proto: http must not undo async.server.https. */
    public function test_forced_https_overrides_a_trusted_forwarded_proto(): void
    {
        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();

        Request::setTrustedProxies(
            ['127.0.0.1'],
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT,
        );

        try {
            $request = $this->convert(
                "GET /x HTTP/1.1\r\nHost: example.com\r\nX-Forwarded-Proto: http\r\n\r\n",
                ['https' => true],
            );

            $this->assertTrue($request->isSecure());
            $this->assertSame('https', $request->getScheme());
            $this->assertSame(443, $request->getPort());
            $this->assertSame('https://example.com/x', $request->url());
            $this->assertSame('https://example.com', $request->getSchemeAndHttpHost());
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    private function convert(string $raw, array $options): Request
    {
        $native  = \TrueAsync\http_parse_request($raw);
        $convert = new \ReflectionMethod(TrueAsyncServer::class, 'convertRequest');

        return $convert->invoke(new TrueAsyncServer('', '', $options), $native);
    }
}
