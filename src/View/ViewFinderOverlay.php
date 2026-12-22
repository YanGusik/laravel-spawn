<?php

namespace Spawn\Laravel\View;

/**
 * The view namespaces one coroutine, or one request, has pointed somewhere of its own.
 */
final class ViewFinderOverlay
{
    /** @var array<string, list<string>> the directories by namespace */
    public array $hints = [];

    /** @var array<string, array<string, string>> the files found in them, by namespace and view name */
    public array $found = [];

    /**
     * @param  list<string>  $hints
     */
    public function set(string $namespace, array $hints): void
    {
        $this->hints[$namespace] = $hints;
        $this->found[$namespace] = [];
    }
}
