<?php

namespace Spawn\Laravel\Tests\Fixtures;

use Illuminate\Filesystem\Filesystem;

/** Gives way to other coroutines on every read, as a read from a real disk may under the runtime. */
final class SuspendingFilesystem extends Filesystem
{
    public function get($path, $lock = false)
    {
        \Async\suspend();

        return parent::get($path, $lock);
    }
}
