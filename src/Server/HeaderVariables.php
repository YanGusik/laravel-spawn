<?php

namespace Spawn\Laravel\Server;

/**
 * The `HTTP_*` server variables of a request's headers.
 *
 * CGI turns a hyphen into an underscore, so `X-Forwarded-For` and `X_Forwarded_For` meet in one
 * variable. A proxy sets the first and may pass the client's second one on; whichever arrived last
 * would then be the client's address. The hyphenated name wins in any order, and an underscore
 * name with no such rival is kept, as applications do send `api_key`.
 *
 * @internal
 */
final class HeaderVariables
{
    /**
     * @param  array<array-key, string>  $headers  by name
     * @return array<string, string>
     */
    public static function from(array $headers): array
    {
        $variables = [];
        $underscored = [];

        foreach ($headers as $name => $value) {
            $variable = 'HTTP_'.strtoupper(str_replace('-', '_', (string) $name));

            if (str_contains((string) $name, '_')) {
                $underscored[$variable] = $value;
            } else {
                $variables[$variable] = $value;
            }
        }

        return $variables + $underscored;
    }
}
