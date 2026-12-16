<?php

namespace Spawn\Laravel\Cache;

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Spawn\Laravel\Foundation\RequestContext;

/**
 * Laravel's array cache store whose values and locks belong to the current request.
 *
 * CacheManager is a singleton, so its array store is one object for the whole worker.
 * The class is the same otherwise: its property hooks point storage and locks at a
 * per-request state object, and only the two methods that assign the whole property
 * are repeated here.
 */
final class AsyncArrayStore extends ArrayStore
{
    private static int $nextId = 0;

    private readonly string $stateKey;

    public function __construct($serializesValues = false, $serializableClasses = null)
    {
        parent::__construct($serializesValues, $serializableClasses);

        $this->stateKey = 'spawn.cache.array.'.(++self::$nextId);
    }

    protected $storage {
        &get {
            return $this->state()->storage;
        }
    }

    public $locks {
        &get {
            return $this->state()->locks;
        }
    }

    private function state(): ArrayStoreState
    {
        $context = RequestContext::current();
        $state = $context->find($this->stateKey);

        if (! $state instanceof ArrayStoreState) {
            $state = new ArrayStoreState();
            $context->set($this->stateKey, $state, replace: true);
        }

        return $state;
    }

    public function touch($key, $seconds)
    {
        $state = $this->state();
        $key = $this->getPrefix().$key;
        $item = Arr::get($state->storage, $key, null);

        if (is_null($item)) {
            return false;
        }

        $expiresAt = $item['expiresAt'] ?? 0;

        if ($expiresAt !== 0 && (Carbon::now()->getPreciseTimestamp(3) / 1000) >= $expiresAt) {
            unset($state->storage[$key]);

            return false;
        }

        $item['expiresAt'] = $this->calculateExpiration($seconds);
        $state->storage = array_merge($state->storage, [$key => $item]);

        return true;
    }

    public function flush()
    {
        $this->state()->storage = [];

        return true;
    }

    public function flushLocks(): bool
    {
        $this->state()->locks = [];

        return true;
    }
}
