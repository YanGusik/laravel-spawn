<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * The inner hop of a proxy that ends TLS speaks plain HTTP on port 80 and says so.
     */
    #[DataProvider('forwardedByATrustedProxy')]
    public function test_a_forwarded_plain_port_does_not_reach_an_https_url(string $headers, string $url): void
    {
        $proxies = Request::getTrustedProxies();
        $trusted = Request::getTrustedHeaderSet();

        // One of the two families at a time: Symfony refuses a request where they disagree.
        Request::setTrustedProxies(['127.0.0.1'], str_contains($headers, 'X-Forwarded')
            ? Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT
            : Request::HEADER_FORWARDED);

        try {
            $request = $this->convert("GET /x HTTP/1.1\r\nHost: example.com\r\n{$headers}\r\n\r\n", ['https' => true]);

            $this->assertTrue($request->isSecure());
            $this->assertSame($url, $request->url());
        } finally {
            Request::setTrustedProxies($proxies, $trusted);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forwardedByATrustedProxy(): array
    {
        $plain = 'https://example.com/x';

        return [
            'port 80'                       => ["X-Forwarded-Proto: http\r\nX-Forwarded-Port: 80", $plain],
            'port 80 of two hops'           => ['X-Forwarded-Port: 80, 80', $plain],
            'port 80 in the forwarded host' => ['X-Forwarded-Host: example.com:80', $plain],
            'port 443'                      => ['X-Forwarded-Port: 443', $plain],
            'an external port'              => ['X-Forwarded-Port: 8443', 'https://example.com:8443/x'],
            'an external port in the host'  => ['X-Forwarded-Host: example.com:8443', 'https://example.com:8443/x'],
            'a port that starts with 80'    => ['X-Forwarded-Host: example.com:8080', 'https://example.com:8080/x'],
            'Forwarded: proto'              => ['Forwarded: for=192.0.2.1;proto=http', $plain],
            'Forwarded: quoted proto'       => ['Forwarded: for="[2001:db8::1]:4711";Proto="http";host=example.com', $plain],
            'Forwarded: port 80'            => ['Forwarded: proto=http;host="example.com:80"', $plain],
            'Forwarded: an external port'   => ['Forwarded: proto=http;host="example.com:8443"', 'https://example.com:8443/x'],
            'Forwarded: two hops'           => ['Forwarded: for=192.0.2.1;proto=http, for=10.0.0.1;proto=http', $plain],
        ];
    }

    /** Without the option the headers are the proxy's word, as it sent them. */
    public function test_without_the_option_the_forwarded_headers_are_left_alone(): void
    {
        $request = $this->convert(
            "GET /x HTTP/1.1\r\nHost: example.com\r\nX-Forwarded-Port: 80\r\nForwarded: proto=http;host=\"example.com:80\"\r\n\r\n",
            [],
        );

        $this->assertSame('80', $request->headers->get('X-Forwarded-Port'));
        $this->assertSame('proto=http;host="example.com:80"', $request->headers->get('Forwarded'));
    }

    private function convert(string $raw, array $options): Request
    {
        $native  = \TrueAsync\http_parse_request($raw);
        $convert = new \ReflectionMethod(TrueAsyncServer::class, 'convertRequest');

        return $convert->invoke(new TrueAsyncServer('', '', $options), $native);
    }
}
