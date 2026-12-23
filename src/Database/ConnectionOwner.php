<?php

namespace Spawn\Laravel\Database;

use Async\Context;
use Illuminate\Database\Connection;
use Spawn\Laravel\Foundation\RequestContext;
use WeakReference;

/**
 * The request a connection was made for. Every use from anywhere else is refused: answering it would give one
 * request the database another one chose.
 *
 * @internal
 */
final readonly class ConnectionOwner
{
    /** The connection hangs off this context, which would never go if it were held from here. */
    private WeakReference $request;

    public function __construct(Context $request, private string $connectionName)
    {
        $this->request = WeakReference::create($request);
    }

    /** Make the connection ask before each use. */
    public function guard(Connection $connection): void
    {
        if (method_exists($connection, 'belongTo')) {
            $connection->belongTo($this);

            return;
        }

        // A class of the application's or a package's: Laravel's own hooks reach its queries and transactions.
        $connection->beforeExecuting($this->refuseOthers(...));
        $connection->beforeStartingTransaction($this->refuseOthers(...));
    }

    /**
     * @throws ForeignConnectionException outside the owning request, and in it once detached into a scope of its own
     */
    public function refuseOthers(): void
    {
        if ($this->request->get() !== RequestContext::current()) {
            throw new ForeignConnectionException($this->connectionName);
        }
    }
}
