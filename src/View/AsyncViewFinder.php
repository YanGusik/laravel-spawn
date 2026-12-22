<?php

namespace Spawn\Laravel\View;

use Illuminate\View\FileViewFinder;
use Spawn\Laravel\Foundation\RequestContext;

use function Async\coroutine_context;
use function Async\root_context;

/**
 * A view finder in which `replaceNamespace()` changes nobody else's namespace.
 *
 * The worker has one finder, and the framework points a namespace somewhere else as a step of a
 * render: a markdown mail sets `mail` to the HTML components for one part and to the text ones
 * for the other, an error page sets `errors`. Whoever renders at the same time finds its
 * components in the wrong directory, or not at all.
 *
 * A replaced namespace belongs to the coroutine that replaced it, because two coroutines of one
 * request send mail side by side, and to the request for those of its coroutines that replaced
 * none, because a middleware picks a theme for all of them. `addNamespace()` stays the worker's:
 * a package registers its views with it, and Blade's inline components do so once per worker, on
 * whichever request renders the first of them.
 */
class AsyncViewFinder extends FileViewFinder
{
    private const CTX_KEY = 'view.finder.namespaces';

    private bool $async = false;

    /**
     * @param  FileViewFinder  $stock  the finder the framework built, with its namespaces and locations
     */
    public function __construct(FileViewFinder $stock)
    {
        foreach (get_object_vars($stock) as $property => $value) {
            $this->$property = $value;
        }
    }

    public function bootCompleted(): void
    {
        $this->async = true;
    }

    public function find($view)
    {
        if (! $this->async || ! $this->hasHintInformation($view = trim($view))) {
            return parent::find($view);
        }

        $segments = explode(static::HINT_PATH_DELIMITER, $view);

        // parent::find() has the message for a name that is not `namespace::view`.
        if (count($segments) !== 2) {
            return parent::find($view);
        }

        [$namespace, $name] = $segments;

        foreach ($this->overlays() as $overlay) {
            if (isset($overlay->hints[$namespace])) {
                return $overlay->found[$namespace][$name] ??= $this->findInPaths($name, $overlay->hints[$namespace]);
            }
        }

        return parent::find($view);
    }

    public function replaceNamespace($namespace, $hints)
    {
        $request = RequestContext::current();

        // Outside a request the root context would hand the namespace to every request after it.
        if (! $this->async || $request === root_context()) {
            parent::replaceNamespace($namespace, $hints);

            return;
        }

        $hints = array_map($this->resolvePath(...), (array) $hints);

        foreach ([coroutine_context(), $request] as $context) {
            $overlay = $context->findLocal(self::CTX_KEY);

            if ($overlay === null) {
                $overlay = new ViewFinderOverlay();
                $context->set(self::CTX_KEY, $overlay);
            }

            $overlay->set($namespace, $hints);
        }
    }

    public function addNamespace($namespace, $hints)
    {
        parent::addNamespace($namespace, $hints);

        $hints = array_map($this->resolvePath(...), (array) $hints);

        foreach ($this->overlays() as $overlay) {
            if (isset($overlay->hints[$namespace])) {
                $overlay->set($namespace, array_merge($overlay->hints[$namespace], $hints));
            }
        }
    }

    public function prependNamespace($namespace, $hints)
    {
        parent::prependNamespace($namespace, $hints);

        $hints = array_map($this->resolvePath(...), (array) $hints);

        foreach ($this->overlays() as $overlay) {
            if (isset($overlay->hints[$namespace])) {
                $overlay->set($namespace, array_merge($hints, $overlay->hints[$namespace]));
            }
        }
    }

    public function flush()
    {
        parent::flush();

        foreach ($this->overlays() as $overlay) {
            $overlay->found = [];
        }
    }

    public function getHints()
    {
        $hints = parent::getHints();

        foreach (array_reverse($this->overlays()) as $overlay) {
            $hints = array_replace($hints, $overlay->hints);
        }

        return $hints;
    }

    /**
     * The overlays this coroutine reads, its own before the request's.
     *
     * @return list<ViewFinderOverlay>
     */
    private function overlays(): array
    {
        if (! $this->async) {
            return [];
        }

        return array_values(array_filter([
            coroutine_context()->findLocal(self::CTX_KEY),
            RequestContext::current()->find(self::CTX_KEY),
        ]));
    }
}
