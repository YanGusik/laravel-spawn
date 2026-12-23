<?php

/**
 * The autoloader of an application that installed none of the packages this one adapts: its classes are not found.
 * Telescope stays: the provider asks Composer for it, which would still say it is installed.
 */

$loader = require __DIR__.'/../../vendor/autoload.php';

foreach ([
    'Fruitcake\\LaravelDebugbar\\', 'DebugBar\\', 'Inertia\\', 'Laravel\\Mcp\\', 'Laravel\\Socialite\\',
    'Sentry\\', 'Sentry\\Laravel\\', 'Spatie\\Permission\\',
] as $namespace) {
    isset($loader->getPrefixesPsr4()[$namespace]) || isset($loader->getPrefixes()[$namespace])
        || throw new LogicException("No package has the namespace {$namespace}");

    $loader->setPsr4($namespace, []);
    $loader->set($namespace, []);
}
