<?php

namespace Spawn\Laravel\Notifications;

use Illuminate\Notifications\NotificationSender;

use function Async\coroutine_context;

/**
 * A notification sender whose locale belongs to the coroutine that sends.
 *
 * There is one sender per worker, because building one subscribes a listener. The declared
 * property is removed from this object, so the framework's own methods read and write the
 * locale through `__get()` and `__set()`, in the coroutine's context: it is set when a send
 * starts and read until its last notifiable, and two coroutines of a request may send at once.
 */
class AsyncNotificationSender extends NotificationSender
{
    public function __construct($manager, $bus, $events, $locale = null)
    {
        unset($this->locale);

        parent::__construct($manager, $bus, $events, $locale);
    }

    public function __get(string $name): mixed
    {
        return $name === 'locale' ? coroutine_context()->findLocal($this) : null;
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'locale') {
            coroutine_context()->set($this, $value, replace: true);
        }
    }

    public function __isset(string $name): bool
    {
        return $this->__get($name) !== null;
    }
}
