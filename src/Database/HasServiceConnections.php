<?php

namespace Spawn\Laravel\Database;

/**
 * For a subclass of a Laravel service whose connection properties ask ServiceConnections.
 */
trait HasServiceConnections
{
    /** Null while the parent's constructor assigns the connections, which this holds already. */
    private ?ServiceConnections $connections = null;

    public function __clone()
    {
        $this->connections = $this->connections?->copy();
    }
}
