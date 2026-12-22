<?php

namespace Spawn\Laravel\Database\Eloquent;

use Composer\Autoload\ClassLoader;

/**
 * Puts this package's copies of seven Eloquent classes in front of Laravel's own.
 *
 * Each copy exists for the same reason: Eloquent keeps a decision of the moment in a class
 * static, sets it, runs a callback and restores it. A class static is one value per worker
 * thread, so a callback that suspends hands that decision to every coroutine served in the
 * meantime. The copies keep the value in the coroutine's own context instead — see
 * {@see RelationWindow}, {@see GuardWindow}, {@see EventDispatcherWindow},
 * {@see IgnoredClassesWindow}, {@see BroadcastWindow} and {@see MissingAttributeWindow} for what
 * each one holds, and the group comments below for what breaks without it.
 *
 * The copies are ordinary files under `overrides/laravel-13/<release>/`, edited by hand and
 * reviewable in a diff; `bin/refresh-eloquent-overrides.php` re-applies every edit to the files
 * of the installed Laravel and writes a copy for each file it has none for. Each copy is frozen
 * against the checksum of the Laravel file it was taken from, and a file has one copy per
 * upstream variant of it: the copy installed is the one taken from the very file the
 * application has. A copy is never put over a file it was not taken from, because a release
 * that moves a file can add a method or change one the copy would silently take away. A file
 * with no copy for its checksum leaves its group on Laravel's own class. Freezing is per group:
 * a release touching `HasEvents` must not take the relation fix down with it.
 *
 * `tests/EloquentOverridesTest.php` fails on the same mismatch, which is where a copy for the
 * new variant is meant to be taken.
 */
final class EloquentOverrides
{
    /** The refusal an operator asked for, which nothing reports as a fault. */
    public const SWITCHED_OFF = 'switched off through SPAWN_ELOQUENT_OVERRIDES=0';

    /**
     * The groups of copies, installed independently of each other.
     *
     * A group is the set of files that carry one fix, and it is all-or-nothing within itself:
     * half of the relation fix is worse than none of it. Group name => class name => [the
     * Laravel file, relative to Eloquent's own directory; the sha256 of each variant of that
     * file a copy was taken from => the release directory under `overrides/laravel-13/` that
     * holds the copy]. A copy sits at the same path below its release directory as the class
     * has in Laravel's `src/`.
     *
     * `relation constraints` needs both its files and neither can carry the fix alone.
     * `Relation` holds the window in the coroutine that opened it instead of in the property,
     * and `Concerns\HasRelationships` builds the relation classes of this package, which read
     * that window. Left with Laravel's relation classes, a `Relation` that leaves the flag
     * alone would have eager loading add a `where` on a key that is not there yet; left with
     * Laravel's `Relation`, the window would never open.
     *
     * `the model windows` needs both its files for the broadcast window: `Model` opens it in
     * withoutBroadcasting() and `BroadcastsEvents` reads it. Left with Laravel's
     * `BroadcastsEvents`, a `Model` that leaves the static alone would stop silencing broadcasts
     * at all. Touching and the isset() strict-mode switch live in `Model` alone and go with it.
     * `the timestamps window` is a group of its own because `Model.php` changes in about every
     * second Laravel release and `HasTimestamps` almost never: a new release that refuses the
     * model windows must not take the timestamps fix down with it.
     */
    private const GROUPS = [
        'relation constraints' => [
            'Illuminate\\Database\\Eloquent\\Relations\\Relation' => [
                'Relations/Relation.php',
                [
                    // Laravel 13.26.1 to 13.37.x.
                    '30e8d8a056ed866be1ee586003094f9c233e2e1a8d42d732c366ba8f01982cc7' => '13.26.1',
                    // Laravel 13.38.0 to 13.42.x, which adds Relation::clone().
                    '0b785232312e99af673281299ad42d9024f1919d8e25266864188a51645d48e4' => '13.42.0',
                    // Laravel 13.43.0 to 13.45.x, which adds Relation::withCasts().
                    'b62f8298a90775f6f981260d53f8dbfdf5a8d51a1d4905e597cbdf5d8df5cd39' => '13.43.0',
                    // Laravel 13.46.0.
                    '7ad9949373143268467701ee5cdd5674d4ad7e3d567c25a340b387d9d45a4e63' => '13.46.0',
                    // Laravel 13.47.0 to 13.48.x.
                    '92b85b336e3e5e1c01a037fbb6e421d6b9e817dd7d9a1fe299bfa1ee6475e940' => '13.48.0',
                    // Laravel 13.49.0 and later.
                    '1159d7d4df2410e42a0ea1d7473c0917a3ff2ea1afa7fe08cb6e01b3cea8e015' => '13.49.0',
                ],
            ],
            'Illuminate\\Database\\Eloquent\\Concerns\\HasRelationships' => [
                'Concerns/HasRelationships.php',
                [
                    // Laravel 13.26.1 to 13.33.x.
                    'a7258ca67a51e13722a27ea62b9d3ed802a56c40d51920ffa23301acaf7b4059' => '13.26.1',
                    // Laravel 13.34.0 to 13.45.x: getMorphClass() honours Relation::requiresMorphMap().
                    '503994cc37f53f8182ce05113655c1a916f6379a1d940d2112f517d23076e32f' => '13.42.0',
                    // Laravel 13.46.0.
                    '2600c5244eec45c22c9f47c198421e756b1b2e222a5019a011b4929f7428081a' => '13.46.0',
                    // Laravel 13.47.0 to 13.48.x.
                    'cd6dddead5e25611f5c9b3c82a76313371a2668677665d307671135907321be0' => '13.48.0',
                    // Laravel 13.49.0 and later.
                    '322131311169f5bdbfb66679c3f768f68adc530cf21e0b7d4873bd3667acf2f6' => '13.49.0',
                ],
            ],
        ],
        'the mass-assignment window' => [
            'Illuminate\\Database\\Eloquent\\Concerns\\GuardsAttributes' => [
                'Concerns/GuardsAttributes.php',
                [
                    // Laravel 13.26.1 to 13.42.x.
                    '2e1b77306a0fbc050e1ae3c78d2b5b53d3033c347b4d0a9a2ada5160e1fb6d61' => '13.26.1',
                    // Laravel 13.43.0 to 13.45.x: isGuarded() also matches the studly form of a key.
                    'a2f7388bccf7f18032a06878e7cb3d1acce65e2e3d5f57e824e1a6099e0b55a5' => '13.43.0',
                    // Laravel 13.46.0.
                    'dfd8cc7fc2d3bdbc709a7fa105fc0adff0d6d21468e99428e725e0d760658617' => '13.46.0',
                    // Laravel 13.47.0 and later.
                    '067437ce0b3e802f22e0c62d308fde6372c569f4cdc25fd992d0a9d0b160cafe' => '13.48.0',
                ],
            ],
        ],
        'the model-event dispatcher' => [
            'Illuminate\\Database\\Eloquent\\Concerns\\HasEvents' => [
                'Concerns/HasEvents.php',
                [
                    // Laravel 13.26.1 to 13.45.x.
                    'e86185a511f4e5099315df5cc3959679502d7c9a71157cedf31a302fefc313cf' => '13.26.1',
                    // Laravel 13.46.0.
                    '96da0702b23ff063c97f3943df9e0372be9ebf3fd653ee0033ec59c5eb5e9c70' => '13.46.0',
                    // Laravel 13.47.0 to 13.48.x.
                    'd67f7b1481dc3ce7ec5c0becbb331b723c1992c14024ae8908d57b38e8e7a43f' => '13.48.0',
                    // Laravel 13.49.0 and later.
                    'e7c085262f39f1a64bee646fdb1af3aa47192226acc0f222707bbc546416d876' => '13.49.0',
                ],
            ],
        ],
        'the timestamps window' => [
            'Illuminate\\Database\\Eloquent\\Concerns\\HasTimestamps' => [
                'Concerns/HasTimestamps.php',
                [
                    // Laravel 13.26.0 to 13.46.x.
                    '25ec1bf4a0be4595f82064e534fd42fdaa62013ef6ce5a79d5a136304f44aa7a' => '13.40.0',
                    // Laravel 13.47.0 to 13.48.x.
                    'd73812bca77d6db50b2988ec85e8586b8ce192ced89219aaf25274564e81af65' => '13.48.0',
                    // Laravel 13.49.0 and later.
                    '2f9b4e7460fd51d03fdae2f0aeef9417ed5f6f57a95bde62053db92966320d7d' => '13.49.0',
                ],
            ],
        ],
        'the model windows' => [
            'Illuminate\\Database\\Eloquent\\Model' => [
                'Model.php',
                [
                    // Laravel 13.39.0 to 13.42.x.
                    'c84c3458477caabc8b86a441de97c35e74fe1542246a5017c252b93873424ea9' => '13.40.0',
                    // Laravel 13.43.0 to 13.45.x, which caches more of the model's reflection.
                    '6cc643f12225f160a2005735cb33a33ac248d6834cd396ae99cfd4d1e2b2d4b2' => '13.43.0',
                    // Laravel 13.46.0.
                    '5125fa5c4baa14d1fd6e0eb3091ec007bb3760bda9f03f9e603d0dd83a2dcf22' => '13.46.0',
                    // Laravel 13.47.0 to 13.48.x.
                    'ccaa15ae39c1cd3d0cdbdadfbca9b3cd160443ce504c7786476c8a56afca99e1' => '13.48.0',
                    // Laravel 13.49.0 and later.
                    '37fbba946eb8185517f63f688cd72a94201fa6297f911a5fb5b33e1c877722c6' => '13.49.0',
                ],
            ],
            'Illuminate\\Database\\Eloquent\\BroadcastsEvents' => [
                'BroadcastsEvents.php',
                [
                    // Laravel 13.26.0 to 13.45.x.
                    'a46f4a4c1a8d14d11a38a6bf292899b34e749ececda62485d9f670b67f3cf399' => '13.40.0',
                    // Laravel 13.46.0.
                    '3b5e458a4701554aaf5b3ce1739dd7369a4d4ab52a8c23468b6dadf6bda74230' => '13.46.0',
                    // Laravel 13.47.0 and later.
                    'e18ab5c5a1008036e7323898dcf7422d10cc2f492355b2174b7aaf1d4da5ab18' => '13.48.0',
                ],
            ],
        ],
    ];

    /**
     * Point the autoloader at every group of copies that is fit to install.
     *
     * A group whose Laravel file has moved is left out and named in the result; the others are
     * installed regardless, because the fixes are independent. An empty result means every
     * group is in front of Laravel's classes.
     *
     * @return array<string, string>  group name => why it was left out
     */
    public static function install(): array
    {
        $refused = [];
        $map = [];

        foreach (self::GROUPS as $group => $copies) {
            $chosen = self::choose($copies);

            if (is_string($chosen)) {
                $refused[$group] = $chosen;

                continue;
            }

            $map += $chosen;
        }

        if ($map !== []) {
            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                $loader->addClassMap($map);
            }
        }

        return $refused;
    }

    /**
     * Whether every group is in front of Laravel's classes.
     */
    public static function isInstalled(): bool
    {
        foreach (self::GROUPS as $copies) {
            if (! self::groupIsInstalled($copies)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What state each group is in, as one line: the group name and either `installed` or the
     * reason it is not.
     */
    public static function status(): string
    {
        if (self::isInstalled()) {
            return 'installed';
        }

        $parts = [];

        foreach (self::GROUPS as $group => $copies) {
            $parts[] = $group.': '.(self::groupIsInstalled($copies)
                ? 'installed'
                : (self::refusal($copies) ?? 'the copies were not registered'));
        }

        return implode('; ', $parts);
    }

    /**
     * The Laravel file behind each copy and the checksums a copy was taken from, so that a test
     * can fail the day a Laravel release moves a file to a variant no copy was taken from.
     *
     * @return array<string, array{0: string|null, 1: list<string>}>  class name => [file, sha256s]
     */
    public static function frozenAgainst(): array
    {
        $frozen = [];

        foreach (self::GROUPS as $copies) {
            foreach ($copies as $class => [$relative, $variants]) {
                $frozen[$class] = [self::laravelFile($relative), array_keys($variants)];
            }
        }

        return $frozen;
    }

    /**
     * Which copy fits a Laravel file with this checksum, as a path relative to the package
     * root, or null when no copy of that variant is in the package. The refresh script asks it so
     * that it writes a copy only for a variant that has none.
     */
    public static function copyFor(string $class, string $checksum): ?string
    {
        foreach (self::GROUPS as $copies) {
            if (isset($copies[$class])) {
                $variants = $copies[$class][1];
                $copy = isset($variants[$checksum]) ? self::copyRelative($class, $variants[$checksum]) : null;

                return $copy !== null && is_readable(self::root().DIRECTORY_SEPARATOR.$copy) ? $copy : null;
            }
        }

        return null;
    }

    /**
     * The copies of one group that fit the installed Laravel, or why the group cannot be
     * installed.
     *
     * @param  array<string, array{0: string, 1: array<string, string>}>  $copies
     * @return array<string, string>|string  class name => absolute path of its copy, or the refusal
     */
    private static function choose(array $copies): array|string
    {
        if (! function_exists('Async\\coroutine_context')) {
            return 'the true_async extension is not loaded';
        }

        if (getenv('SPAWN_ELOQUENT_OVERRIDES') === '0') {
            return self::SWITCHED_OFF;
        }

        $chosen = [];

        foreach ($copies as $class => [$relative, $variants]) {
            // Before the loaded check: a refused group leaves Laravel's class to be loaded, and
            // status(), asked later, has to name the refusal rather than its consequence.
            [$copy, $reason] = self::fittingCopy($class, $relative, $variants);

            if ($copy === null) {
                return $reason;
            }

            if (class_exists($class, false) || trait_exists($class, false)) {
                return "$class was already loaded before the copies could be registered";
            }

            $chosen[$class] = $copy;
        }

        return $chosen;
    }

    /**
     * Whether the autoloader answers with this package's copies for a whole group.
     *
     * @param  array<string, array{0: string, 1: array<string, string>}>  $copies
     */
    private static function groupIsInstalled(array $copies): bool
    {
        foreach ($copies as $class => [$relative, $variants]) {
            [$copy] = self::fittingCopy($class, $relative, $variants);

            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                if ($copy !== null && $loader->findFile($class) === $copy) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Why this group cannot be installed, or null when it can.
     *
     * @param  array<string, array{0: string, 1: array<string, string>}>  $copies
     */
    private static function refusal(array $copies): ?string
    {
        $chosen = self::choose($copies);

        return is_string($chosen) ? $chosen : null;
    }

    /**
     * The copy taken from the Laravel file the application has, or why there is none.
     *
     * @param  array<string, string>  $variants  sha256 => release directory
     * @return array{0: string, 1: null}|array{0: null, 1: string}  [absolute path, null] or [null, reason]
     */
    private static function fittingCopy(string $class, string $relative, array $variants): array
    {
        $laravel = self::laravelFile($relative);

        if ($laravel === null) {
            return [null, "no registered autoloader knows where Laravel keeps $class"];
        }

        $release = $variants[hash_file('sha256', $laravel)] ?? null;

        if ($release === null) {
            return [null, "Laravel's own $class has changed since the last copy was taken from it"];
        }

        $copy = self::root().DIRECTORY_SEPARATOR.self::copyRelative($class, $release);

        return is_readable($copy) ? [$copy, null] : [null, "the copy of $class is missing from the package"];
    }

    /**
     * Where Laravel keeps one of its own Eloquent files. Located from a class this package
     * never replaces, because once a copy is registered the autoloader answers with it.
     */
    private static function laravelFile(string $relative): ?string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $anchor = $loader->findFile('Illuminate\\Database\\Eloquent\\Builder');

            if (is_string($anchor) && is_file($anchor)) {
                $file = dirname($anchor).DIRECTORY_SEPARATOR.$relative;

                return is_file($file) ? $file : null;
            }
        }

        return null;
    }

    private static function copyRelative(string $class, string $release): string
    {
        return 'overrides/laravel-13/'.$release.'/'.str_replace('\\', '/', $class).'.php';
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
