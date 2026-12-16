<?php

namespace Spawn\Laravel\Support;

use Illuminate\Support\Once;
use Illuminate\Support\Onceable;
use Spawn\Laravel\Foundation\RequestContext;
use WeakMap;
use WeakReference;

/**
 * Laravel's once() cache, kept in the request context instead of one worker-wide WeakMap.
 *
 * `Once::instance()` is a static singleton, and a closure called without an object keys
 * its cached value on that singleton: route closures, helpers and static methods. Every
 * request then reads the value the first request cached. This subclass is installed as
 * that singleton and keeps one WeakMap per request, so concurrent requests and later
 * requests never see each other's entries.
 */
final class AsyncOnce extends Once
{
    private const CTX_KEY = 'spawn.once.values';

    /**
     * Install this Once instance as the class's singleton. Idempotent; after Once::flush()
     * the next call creates a fresh one.
     */
    public static function install(): void
    {
        if (! static::$instance instanceof self) {
            static::$instance = new self(new WeakMap());
        }
    }

    public function value(Onceable $onceable)
    {
        if (! static::$enabled) {
            return call_user_func($onceable->callable);
        }

        $values = $this->valuesForCurrentContext();
        $object = $onceable->object ?: $this;
        $hash = $onceable->hash;

        if (! isset($values[$object])) {
            $values[$object] = [];
        }

        if (method_exists($onceable, 'objects')) {
            $objects = $onceable->objects();

            if (isset($values[$object][$hash])
                && $this->usesSameObjects($values[$object][$hash]['objects'], $objects)) {
                return $values[$object][$hash]['value'];
            }

            $value = call_user_func($onceable->callable);

            $values[$object][$hash] = [
                'value' => $value,
                'objects' => array_map(WeakReference::create(...), $objects),
            ];

            return $value;
        }

        if (array_key_exists($hash, $values[$object])) {
            return $values[$object][$hash];
        }

        return $values[$object][$hash] = call_user_func($onceable->callable);
    }

    private function valuesForCurrentContext(): WeakMap
    {
        $context = RequestContext::current();
        $values = $context->find(self::CTX_KEY);

        if (! $values instanceof WeakMap) {
            $values = new WeakMap();
            $context->set(self::CTX_KEY, $values, replace: true);
        }

        return $values;
    }

    /**
     * Whether the cached references still point to the given objects. Object hashes use
     * object IDs, which PHP reuses once an object is destroyed.
     *
     * @param  array<int, WeakReference<object>>  $references
     * @param  array<int, object>  $objects
     */
    private function usesSameObjects(array $references, array $objects): bool
    {
        foreach ($objects as $key => $object) {
            if ($references[$key]->get() !== $object) {
                return false;
            }
        }

        return true;
    }
}
