<?php

namespace Spawn\Laravel\Database;

/**
 * What a request's own connection was made from. A lost link is made again from the same, whatever the request
 * has configured under the name since.
 *
 * @internal
 */
final readonly class OwnConnection
{
    /**
     * @param  array<string, mixed>  $settings  as the request gave them, before the pool's options
     * @param  callable|null  $resolver  the DB::extend() resolver that made it, null when Laravel's factory did
     */
    public function __construct(
        public string $name,
        public array $settings,
        public mixed $resolver,
        public ConnectionOwner $owner,
    ) {
    }
}
