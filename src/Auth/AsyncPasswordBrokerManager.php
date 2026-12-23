<?php

namespace Spawn\Laravel\Auth;

use Illuminate\Auth\Passwords\PasswordBrokerManager;

/**
 * Laravel's password broker manager, one per request, that keeps a broker built at boot on the default connection of
 * then: with no connection configured, that is where Laravel's has its tokens for good.
 */
final class AsyncPasswordBrokerManager extends PasswordBrokerManager
{
    /** @var array<string, string> by broker, the default connection when boot built it */
    private array $defaultsAtBoot = [];

    /** Take over what the manager of boot has settled for every request. */
    public function adopt(self $boot): void
    {
        $this->defaultsAtBoot = $boot->defaultsAtBoot;
    }

    protected function resolve($name)
    {
        // Tokens kept in the cache need no database.
        if ($this->app->servedRequest() === null && $this->app->bound('db')) {
            $this->defaultsAtBoot[$name] ??= $this->app->make('db')->getDefaultConnection();
        }

        return parent::resolve($name);
    }

    protected function getConfig($name)
    {
        $config = parent::getConfig($name);

        if ($config !== null && isset($this->defaultsAtBoot[$name])) {
            $config['connection'] ??= $this->defaultsAtBoot[$name];
        }

        return $config;
    }
}
