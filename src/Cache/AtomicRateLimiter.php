<?php

namespace Spawn\Laravel\Cache;

use Closure;
use Illuminate\Cache\RateLimiter;

/**
 * A rate limiter whose `attempt()` charges before it runs the callback instead of after.
 *
 * Upstream asks `tooManyAttempts()`, runs the callback and only then calls `hit()`, so everyone
 * who arrives while the first callback runs is admitted. `hit()` returns the count after raising
 * it and is atomic in itself, so charging first leaves no window.
 *
 * What a sequential caller sees stays as upstream has it: an attempt refused by the first check
 * is not charged, and neither is one whose callback throws. An attempt refused after the charge,
 * which only a concurrent one can be, keeps it. `tooManyAttempts()` and `hit()` called by hand
 * are two calls still, and their window remains.
 */
class AtomicRateLimiter extends RateLimiter
{
    /**
     * @param  RateLimiter  $stock  the limiter the framework built, with the named limiters it has so far
     */
    public function __construct(RateLimiter $stock)
    {
        parent::__construct($stock->cache);

        $this->limiters = $stock->limiters;
    }

    public function attempt($key, $maxAttempts, Closure $callback, $decaySeconds = 60)
    {
        if ($this->tooManyAttempts($key, $maxAttempts)
            || $this->hit($key, $decaySeconds) > $maxAttempts) {
            return false;
        }

        try {
            return $callback() ?? true;
        } catch (\Throwable $e) {
            // A callback that cleared the key, or outlived its window, left nothing to give back.
            if ($this->attempts($key) > 0) {
                $this->decrement($key, $decaySeconds);
            }

            throw $e;
        }
    }
}
