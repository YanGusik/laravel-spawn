<?php

namespace Spawn\Laravel\Events;

use Illuminate\Events\Dispatcher;
use Spawn\Laravel\Foundation\RequestContext;

/**
 * Coroutine-safe Event Dispatcher.
 *
 * Before bootCompleted(): behaves like stock Dispatcher.
 * After bootCompleted(): defer() state is stored per request in RequestContext.
 *
 * The listener registry ($listeners, $wildcards, $wildcardsCache) remains shared —
 * listeners are the same for all requests, only defer state differs per request.
 */
class AsyncDispatcher extends Dispatcher
{
    private const CTX_KEY = 'events.defer';

    /** What a dispatcher keeps, all but the container: see adopt(). */
    private const STATE = [
        'listeners', 'wildcards', 'wildcardsCache',
        'queueResolver', 'transactionManagerResolver',
        'deferredEvents', 'deferringEvents', 'eventsToDefer',
    ];

    private bool $async = false;

    /**
     * Stand in for a dispatcher that is already in use: both keep one set of listeners and resolvers from now on.
     * The console kernel and whatever else took $replaced in its constructor dispatches to the listeners added
     * here, and a listener added there is heard here, each once.
     */
    public function adopt(Dispatcher $replaced): static
    {
        foreach (self::STATE as $property) {
            $this->{$property} = &$replaced->{$property};
        }

        return $this;
    }

    /** A clone's listeners are its own, as a clone of Laravel's dispatcher has them. */
    public function __clone()
    {
        foreach (self::STATE as $property) {
            $value = $this->{$property};
            unset($this->{$property});
            $this->{$property} = $value;
        }
    }

    public function bootCompleted(): void
    {
        $this->async = true;
    }

    public function defer(callable $callback, ?array $events = null)
    {
        if (! $this->async) {
            return parent::defer($callback, $events);
        }

        $ctx = RequestContext::current();
        $prev = $ctx->find(self::CTX_KEY);

        $ctx->set(self::CTX_KEY, [
            'deferring' => true,
            'deferred' => [],
            'events' => $events,
        ], replace: true);

        try {
            $result = $callback();

            $state = $ctx->find(self::CTX_KEY);
            $ctx->set(self::CTX_KEY, array_merge($state, ['deferring' => false]), replace: true);

            foreach ($state['deferred'] as $args) {
                $this->dispatch(...$args);
            }

            return $result;
        } finally {
            $ctx->set(self::CTX_KEY, $prev, replace: true);
        }
    }

    public function dispatch($event, $payload = [], $halt = false)
    {
        if ($this->async && $this->shouldDeferForContext($event)) {
            $ctx = RequestContext::current();
            $state = $ctx->find(self::CTX_KEY);
            $state['deferred'][] = func_get_args();
            $ctx->set(self::CTX_KEY, $state, replace: true);
            return null;
        }

        return parent::dispatch($event, $payload, $halt);
    }

    /** Laravel's own state may be shared with the dispatcher this one replaced, and a request must not defer another's. */
    protected function shouldDeferEvent(string $event)
    {
        return ! $this->async && parent::shouldDeferEvent($event);
    }

    private function shouldDeferForContext($event): bool
    {
        $state = RequestContext::current()->find(self::CTX_KEY);

        if (! $state || ! $state['deferring']) {
            return false;
        }

        if (is_null($state['events'])) {
            return true;
        }

        $eventName = is_object($event) ? get_class($event) : (string) $event;

        return in_array($eventName, $state['events']);
    }
}
