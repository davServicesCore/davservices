<?php

/*
 * This file is part of davServices.
 *
 * (c) Felix Böck <https://dav.services>
 *
 * Licensed under the Apache License, Version 2.0.
 * For the full copyright and license information, see the LICENSE file.
 */

declare(strict_types=1);

/**
 * Whether the reusable contract suite actually reaches the people it is for.
 *
 * > R-PROD-12: davServices MUSS eine wiederverwendbare Testsuite mitliefern,
 * > gegen die jede Backend-Implementierung von davCore ihre
 * > Vertragskonformität nachweist. Sie ist die Nahtstelle zwischen den
 * > beiden Bausteinen.
 *
 * The suite is the seam between the two building blocks, so it is the one
 * part of this repository whose audience is outside it. That makes it the
 * one part no local gate can vouch for: the suite ran green on every push
 * for months while being absent from every download, because **"mitliefern"
 * is a claim about the package and every other gate asks about the
 * repository**.
 *
 * ## The two ways a suite goes missing
 *
 * - **`export-ignore`** keeps a tree out of `git archive`, and `git archive`
 *   is the tarball packagist.org serves. Under `/tests export-ignore` the
 *   suite is not in the download, so autoloading cannot help.
 * - **`autoload-dev`** is applied by Composer to the root package only. A
 *   suite mapped there loads in its own repository — where it is tested —
 *   and in no project that requires it.
 *
 * Each removes the suite on its own, and neither is visible from inside. So
 * this class asks the two questions a consumer would ask, and
 * `bin/check-contract-suite.php` asks them of this repository on every
 * commit.
 *
 * ## Why git is asked rather than imitated
 *
 * {@see self::missingFromTheArchive()} reads what `git check-attr` wrote.
 * Matching `.gitattributes` patterns is git's own job, and this repository's
 * file already turns on one of the subtler rules — the last matching
 * pattern for an attribute wins, which is what lets a binary override follow
 * a blanket `* text=auto`. A second implementation of that matching would
 * be a second thing to get wrong, and the day the two disagreed the gate
 * would be the one that was believed.
 *
 * It is a plain class in the global namespace like the rest of `bin/lib`,
 * because `bin/` is tooling and runs before anything is installed.
 *
 * @license Apache-2.0
 */
final class ContractSuite
{
    /**
     * The namespace prefix the shipped suite declares.
     *
     * Its own prefix rather than a corner of the test namespace, because a
     * consumer extends these classes and a name that says `Tests\Unit` would
     * describe this repository's arrangement in somebody else's test suite.
     */
    public const PREFIX = 'DavServices\\Contract\\';

    /** The directory the prefix maps to, relative to the package root. */
    public const TREE = 'contract';

    /**
     * What `git check-attr` writes between a path and the state it reports.
     *
     * Searched from the right, because the state is always last and the path
     * is not always simple: a file name may itself contain a colon, so a
     * search from the left can end up reading part of the path as the answer
     * and the answer as part of the path.
     */
    private const ANSWER = ': export-ignore: ';

    /**
     * The two states that leave a path inside the archive.
     *
     * `unspecified` is what git says about a path no pattern matched, and
     * `unset` what it says about one an explicit `-export-ignore` won back
     * from a wider exclusion. Everything else — `set`, or any value, because
     * git reads `export-ignore` as a flag — takes the path out.
     */
    private const SHIPS = ['unset', 'unspecified'];

    /**
     * Every path `git archive` consults on its way down to one file.
     *
     * The file itself and each directory above it, from the top down.
     *
     * **A directory pattern does not match the files inside it**, which
     * gitattributes(5) says of its own pattern syntax:
     *
     * > patterns that match a directory do not recursively match paths
     * > inside that directory (so using the trailing-slash 'path/' syntax is
     * > pointless in an attributes file; use 'path/**' instead)
     *
     * So `/tests` matches the directory `tests` and git answers
     * `unspecified` for `tests/unit/Backend/MemoryAuthBackend.php` — a file
     * that is in no archive whatsoever. The first version of this gate asked
     * only about the files and passed with the whole suite excluded.
     *
     * The exclusion still works, because `git archive` walks the tree and
     * drops any entry carrying the attribute, directory entries included:
     * "files and directories with the attribute `export-ignore` won't be
     * added to archive files". What goes with the directory is everything
     * under it. So a file ships only if nothing on the way down to it is
     * excluded, which is what this list is for.
     *
     * @param string $file a path relative to the repository root, with `/` separators
     *
     * @return list<string>
     */
    public static function pathsDownTo(string $file): array
    {
        $parts = explode('/', $file);
        $paths = [];
        $walked = '';

        foreach ($parts as $part) {
            $walked .= ($walked === '' ? '' : '/') . $part;
            $paths[] = $walked;
        }

        return $paths;
    }

    /**
     * Those of the files asked about that `git archive` would leave out.
     *
     * **A path git said nothing about takes its file with it.** An
     * unanswered question is not a pass: a path missing from the answer is
     * one this gate knows nothing about, and knowing nothing is the state
     * the requirement exists to prevent. Reporting it is cheap and a false
     * alarm is read once; the other way round the gate goes quiet exactly
     * when it has stopped working.
     *
     * @param string $checkAttrOutput what `git check-attr export-ignore -- <paths>` wrote
     * @param list<string> $files the files to judge, with `/` separators
     *
     * @return list<string> in the order they were asked about
     */
    public static function missingFromTheArchive(string $checkAttrOutput, array $files): array
    {
        $ships = [];

        foreach (explode("\n", $checkAttrOutput) as $line) {
            $at = strrpos($line, self::ANSWER);

            // `is_int()` rather than `=== false`, because a comparison
            // against the other boolean is a change nothing can notice:
            // `strrpos()` never answers `true`, and `false` used as an offset
            // reads as 0, which leaves an empty state that matches none of
            // SHIPS. The mutation would be harmless and would still have to
            // be explained to whoever next read the score.
            if (!is_int($at)) {
                continue;
            }

            $state = trim(substr($line, $at + strlen(self::ANSWER)));

            if (in_array($state, self::SHIPS, true)) {
                $ships[] = substr($line, 0, $at);
            }
        }

        $missing = [];

        foreach ($files as $file) {
            foreach (self::pathsDownTo($file) as $path) {
                if (!in_array($path, $ships, true)) {
                    $missing[] = $file;

                    // `break` and not `continue 2`: nothing follows the inner
                    // loop, so they do the same thing, and one file is named
                    // once however many of its parents are missing.
                    break;
                }
            }
        }

        return $missing;
    }

    /**
     * The directories an installed package's own autoloader maps a prefix to.
     *
     * Reads `autoload` and never `autoload-dev`, which is the whole point:
     * Composer writes the development map for the root package alone, so a
     * prefix found only there is unreachable for precisely the audience
     * R-PROD-12 names. An empty list therefore means "a consumer cannot load
     * this", not "this is not in the manifest".
     *
     * PSR-4 allows either one directory or a list of them, and both forms
     * come back as a list so that no caller has to know which was written.
     *
     * The manifest arrives as `mixed` rather than as an array, because
     * `json_decode()` promises nothing and this function already decides
     * about every level it walks. Asking a caller to vouch for the top level
     * would be asking for a guarantee it cannot give, and the cast that
     * followed would be the gate lying to itself about its own input.
     *
     * @param mixed $composer the decoded `composer.json`
     * @param string $prefix the namespace prefix, with its trailing separator
     *
     * @return list<string>
     */
    public static function consumerPathsFor(mixed $composer, string $prefix): array
    {
        $paths = $composer;

        // The chain itself is the statement: "autoload", and never
        // "autoload-dev". Walked rather than written as one expression,
        // because nothing read out of a JSON file may be assumed to be of any
        // shape at all — a manifest is somebody else's file, and the one
        // level this gate cares about is three deep.
        foreach (['autoload', 'psr-4', $prefix] as $key) {
            if (!is_array($paths)) {
                return [];
            }

            if (!array_key_exists($key, $paths)) {
                return [];
            }

            $paths = $paths[$key];
        }

        if (is_string($paths)) {
            return [$paths];
        }

        if (!is_array($paths)) {
            return [];
        }

        return array_values(array_filter($paths, static fn (mixed $path): bool => is_string($path)));
    }
}
