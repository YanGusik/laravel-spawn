<?php

namespace Spawn\Laravel\Server;

/**
 * The value of a `grpc-message` trailer.
 *
 * gRPC over HTTP/2 percent-encodes it: printable ASCII except `%` goes as it is, every other byte
 * as `%XX`. Sent raw, a message with a line break is refused by the server and the client gets none.
 *
 * @internal
 */
final class GrpcMessage
{
    public static function encode(string $message): string
    {
        return (string) preg_replace_callback(
            '/[^\x20-\x24\x26-\x7E]/',
            static fn (array $byte): string => sprintf('%%%02X', ord($byte[0])),
            $message,
        );
    }
}
