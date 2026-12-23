<?php

namespace Spawn\Laravel\Database;

/**
 * Lets a Connection belong to one request: see ConnectionOwner. One without an owner is the worker's and answers everybody.
 *
 * Used through CoroutineTransactions, whose PDO accessors every query goes through.
 */
trait AnswersItsOwner
{
    private ?ConnectionOwner $owner = null;

    /** @internal for {@see ConnectionOwner} */
    public function belongTo(ConnectionOwner $owner): void
    {
        $this->owner = $owner;
    }

    /** @throws ForeignConnectionException */
    private function refuseOthers(): void
    {
        $this->owner?->refuseOthers();
    }
}
