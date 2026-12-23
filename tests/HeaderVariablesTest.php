<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Spawn\Laravel\Server\TrueAsyncServer;

/**
 * The headers of a request TrueAsyncServer took, parsed by the extension as the server parses them.
 */
class HeaderVariablesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!function_exists('TrueAsync\http_parse_request')) {
            $this->markTestSkipped('The true_async_server extension is not loaded.');
        }
    }

    /**
     * CGI names both HTTP_X_FORWARDED_FOR. A proxy sets the hyphenated one and may pass on the client's other spelling.
     */
    #[TestWith(["X-Forwarded-For: 203.0.113.50\r\nX_Forwarded_For: 10.9.9.9"])]
    #[TestWith(["X_Forwarded_For: 10.9.9.9\r\nX-Forwarded-For: 203.0.113.50"])]
    #[TestWith(["X-Forwarded-For: 203.0.113.50\r\nX-Forwarded_For: 10.9.9.9"])]
    public function test_an_underscore_header_never_replaces_the_hyphenated_one(string $headers): void
    {
        $this->assertSame('203.0.113.50', $this->header($headers, 'X-Forwarded-For'));
    }

    public function test_an_underscore_header_alone_is_kept(): void
    {
        $this->assertSame('k1', $this->header('api_key: k1', 'api_key'));
    }

    private function header(string $headers, string $name): ?string
    {
        $native  = \TrueAsync\http_parse_request("GET /x HTTP/1.1\r\nHost: example.com\r\n{$headers}\r\n\r\n");
        $convert = new \ReflectionMethod(TrueAsyncServer::class, 'convertRequest');

        return $convert->invoke(new TrueAsyncServer('', '', []), $native)->headers->get($name);
    }
}
