<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Spawn\Laravel\Server\RequestParser;

/**
 * A JSON body reaches `$request->request`, as Request::capture() puts it there under php-fpm.
 * The TrueAsync server's own conversion is checked end to end in RequestConversionE2ETest,
 * with a real kernel that turns `_method` overriding on.
 */
class JsonBodyTest extends TestCase
{
    public function test_a_json_body_fills_the_request_bag(): void
    {
        $request = $this->post('application/json', '{"token":"abc","n":7}');

        $this->assertSame('abc', $request->post('token'));
        $this->assertSame(['token' => 'abc', 'n' => 7], $request->request->all());
        $this->assertSame('abc', $request->input('token'));
        $this->assertSame($request->request, $request->json());
    }

    public function test_a_json_suffix_type_counts_as_json(): void
    {
        $request = $this->post('application/vnd.api+json', '{"token":"abc"}');

        $this->assertSame('abc', $request->post('token'));
    }

    /** TrimStrings cleans json(); post() returns the same bag, so it is trimmed too. */
    public function test_trimming_reaches_the_request_bag(): void
    {
        $request = $this->post('application/json', '{"name":"  Ann  "}');

        (new TrimStrings())->handle($request, fn () => null);

        $this->assertSame('Ann', $request->post('name'));
    }

    public function test_an_invalid_body_leaves_the_bag_empty_and_the_content_as_sent(): void
    {
        $request = $this->post('application/json', '{"token":');

        $this->assertSame([], $request->request->all());
        $this->assertSame('{"token":', $request->getContent());
    }

    public function test_a_form_body_is_left_to_the_form_parser(): void
    {
        $request = $this->post('application/x-www-form-urlencoded', 'token=abc');

        $this->assertSame(['token' => 'abc'], $request->request->all());
        $this->assertNotSame($request->request, $request->json());
    }

    private function post(string $type, string $body): Request
    {
        return RequestParser::parse(
            "POST /x HTTP/1.1\r\nHost: example.com\r\nContent-Type: {$type}\r\n"
            .'Content-Length: '.strlen($body)."\r\n\r\n".$body
        );
    }
}
