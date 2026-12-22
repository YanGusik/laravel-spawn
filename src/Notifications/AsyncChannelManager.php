<?php

namespace Spawn\Laravel\Notifications;

use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Notifications\ChannelManager;
use Spawn\Laravel\Foundation\ManagerRegistrations;
use Spawn\Laravel\Foundation\RequestContext;

/**
 * A notification manager whose `Notification::locale()` holds for the request that called it.
 *
 * Upstream keeps the locale on the manager until the next send and on the worker's one sender
 * from then on, and the sender reads it for each notifiable. Sending suspends, so a send started
 * meanwhile, which asks for another locale or for none, decides the language of the rest.
 */
class AsyncChannelManager extends ChannelManager
{
    /**
     * Take over the default channel and the channels registered with `extend()` so far.
     */
    public function adopt(ChannelManager $replaced): static
    {
        ManagerRegistrations::seed($this, $replaced);
        $this->deliverVia($replaced->deliversVia());

        return $this;
    }

    public function locale($locale)
    {
        RequestContext::current()->set($this, $locale, replace: true);

        return $this;
    }

    protected function resolveNotificationSender()
    {
        $this->notificationSender ??= new AsyncNotificationSender(
            $this, $this->container->make(Bus::class), $this->container->make(Dispatcher::class)
        );

        // One send uses the locale up.
        $context = RequestContext::current();
        $locale  = $context->find($this);

        if ($locale !== null) {
            $context->set($this, null, replace: true);
        }

        return $this->notificationSender->locale($locale);
    }
}
