<?php

namespace Spawn\Laravel\Server;

/**
 * Makes a proxy's forwarded headers agree with `async.server.https`.
 *
 * TrustProxies lets a trusted proxy's headers override HTTPS=on. A proxy that ends TLS and
 * speaks plain HTTP to the next hop reports that hop, `http` and port 80, and isSecure(),
 * generated URLs and signed URLs would then disagree, or name `https://host:80`. The scheme
 * becomes https in every header that carries one, and port 80 the port of that scheme; any
 * other port is the external one and is kept.
 *
 * @internal
 */
final class ForcedHttps
{
    /**
     * @param  array<string, mixed>  $server  the server variables of a request
     * @return array<string, mixed>
     */
    public static function apply(array $server): array
    {
        if (isset($server['HTTP_X_FORWARDED_PROTO'])) {
            $server['HTTP_X_FORWARDED_PROTO'] = 'https';
        }

        // Every hop may have appended a value of its own.
        if (isset($server['HTTP_X_FORWARDED_PORT'])) {
            $server['HTTP_X_FORWARDED_PORT'] = preg_replace('/(?<!\d)80(?!\d)/', '443', $server['HTTP_X_FORWARDED_PORT']);
        }

        if (isset($server['HTTP_X_FORWARDED_HOST'])) {
            $server['HTTP_X_FORWARDED_HOST'] = preg_replace('/:80(?=\s*(?:,|$))/', '', $server['HTTP_X_FORWARDED_HOST']);
        }

        if (isset($server['HTTP_FORWARDED'])) {
            $server['HTTP_FORWARDED'] = self::forwarded($server['HTTP_FORWARDED']);
        }

        return $server;
    }

    /**
     * RFC 7239: `name=value` pairs, the value a token or a quoted string. A quoted one is taken
     * whole, so what looks like a pair inside it stays as it is.
     */
    private static function forwarded(string $header): string
    {
        return (string) preg_replace_callback(
            '/([\w!#$%&\'*+.^`|~-]+)=("(?:[^"\\\\]|\\\\.)*"|[^;,\s]*)/',
            static fn (array $pair): string => match (strtolower($pair[1])) {
                'proto' => $pair[1].'=https',
                'host'  => $pair[1].'='.preg_replace('/:80(?="?$)/', '', $pair[2]),
                default => $pair[0],
            },
            $header,
        );
    }
}
