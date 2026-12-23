<?php

namespace Spawn\Laravel\Http;

use Spawn\Laravel\Foundation\RequestContext;

/**
 * One entry of Symfony's static list of trusted proxies that answers for the request asking.
 *
 * Symfony compares each entry as a string at the moment it needs it, so the entry becomes the
 * address or range the current request trusts at this position of its own list.
 *
 * @internal
 */
final class TrustedProxy implements \Stringable
{
    public const LIST_KEY = 'spawn.http.trusted_proxies';

    public function __construct(private readonly int $index)
    {
    }

    /**
     * An empty string, which matches no address, where the request's list is shorter or there is no request.
     */
    public function __toString(): string
    {
        return (string) (RequestContext::current()->find(self::LIST_KEY)[$this->index] ?? '');
    }
}
