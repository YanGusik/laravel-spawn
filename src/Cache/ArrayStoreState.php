<?php

namespace Spawn\Laravel\Cache;

/**
 * What one AsyncArrayStore keeps for one request: its values and locks.
 *
 * @internal
 */
final class ArrayStoreState
{
    /** @var array<string, array{value: mixed, expiresAt: float}> */
    public array $storage = [];

    /** @var array<string, array{owner: ?string, expiresAt: ?\Illuminate\Support\Carbon}> */
    public array $locks = [];
}
