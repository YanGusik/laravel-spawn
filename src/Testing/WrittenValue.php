<?php

namespace Spawn\Laravel\Testing;

use Async\Context;
use Illuminate\Support\Arr;

/**
 * A value kept in the request's context under one key, of which the test's own writes reach every request it sends
 * and a request's writes end with it.
 *
 * Both write to the same key, one after the other, so the test's writes are told by comparison: whatever changed
 * between the end of one request and the start of the next was written by the test.
 */
final class WrittenValue
{
    /** What the test alone wrote, null while it wrote nothing. */
    private mixed $byTest;

    /** What the last request left. */
    private mixed $left;

    /**
     * @param  mixed  $initial  the value before anything is written, null when the key is then absent
     */
    public function __construct(private readonly string $key, mixed $initial = null)
    {
        $this->byTest = $this->left = $initial;
    }

    /**
     * Take what the test wrote to $stage since the last request ended, and write the test's value to $request.
     */
    public function carry(Context $stage, Context $request): void
    {
        $current = $stage->find($this->key) ?? $this->left;

        if ($current !== $this->left) {
            $this->byTest = is_array($current)
                ? self::applyChanges((array) $this->byTest, (array) $this->left, $current)
                : $current;
        }

        if ($this->byTest !== null) {
            $request->set($this->key, $this->byTest, replace: true);
        }
    }

    /**
     * Take in that the test has just written the value, or in an array the item under $path, in dot notation, though it
     * may be the very one the last request left there.
     */
    public function writtenByTest(?string $path = null): void
    {
        if ($path === null) {
            $this->left = new \stdClass();
        } elseif (is_array($this->left)) {
            Arr::forget($this->left, $path);
        }
    }

    /**
     * Remember what the finished request left, and show it to the test.
     */
    public function leave(Context $request, Context $stage): void
    {
        $this->left = $request->find($this->key);

        if ($this->left !== null) {
            $stage->set($this->key, $this->left, replace: true);
        }
    }

    /**
     * Repeat on $target the changes that turned $before into $after. A list is one value: it is replaced whole.
     */
    private static function applyChanges(array $target, array $before, array $after): array
    {
        foreach ($after as $key => $value) {
            $known = array_key_exists($key, $before);

            if ($known && $before[$key] === $value) {
                continue;
            }

            $nested = $known && self::isMap($before[$key]) && self::isMap($value) && self::isMap($target[$key] ?? null);

            $target[$key] = $nested
                ? self::applyChanges($target[$key], $before[$key], $value)
                : $value;
        }

        return array_diff_key($target, array_diff_key($before, $after));
    }

    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ! array_is_list($value);
    }
}
