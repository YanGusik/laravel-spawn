<?php

namespace Spawn\Laravel\Server;

use Illuminate\Http\Request;

/**
 * Puts a JSON body into the request's form bag, as Laravel's Request::capture() does under
 * php-fpm through createFromBase().
 *
 * PHP fills `$_POST` only for form bodies, so a request built straight from the parsed body
 * has an empty `request` bag for JSON: `post()`, the deprecated `get()` and a `_method` field
 * in the body see nothing, while `input()` reads json() and works.
 */
final class JsonBody
{
    /**
     * For a request isJson() takes for JSON, replaces the `request` bag with the decoded body
     * and makes json() return that same bag, so middleware that cleans json() — TrimStrings,
     * ConvertEmptyStringsToNull — cleans what post() returns too. A body that is not valid JSON,
     * or is `null`, leaves the bag empty and nothing throws; a scalar becomes a one-item list, as
     * json() makes it. Any other request is left as it is.
     */
    public static function intoRequestBag(Request $request): void
    {
        if (!$request->isJson()) {
            return;
        }

        $request->request->replace($request->json()->all());
        $request->setJson($request->request);
    }
}
