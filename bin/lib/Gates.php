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
 * The two stages the gates run at, and what a local run still cannot say.
 *
 * **Running the gates locally is about learning the answer before GitHub
 * does.** Splitting them in two is about the answer still being wanted:
 * `git commit --no-verify` is one flag away, and a hook that costs minutes
 * teaches people to reach for it. A check that gets switched off protects
 * nothing.
 *
 * The requirements already draw that line for the slowest gate there is —
 * R-QS-26: „Der Mutationslauf ist zu langsam für jeden Commit und läuft
 * nächtlich sowie vor jedem Release." The same reasoning reaches two more:
 * the **sharded coverage run** takes minutes, because Xdebug's branch check
 * makes every call slower than the last ({@see TestShards}), and the **fuzz
 * sweep** spends tens of thousands of runs on purpose. Both belong before a
 * push, where they are paid for once per claim instead of once per save
 * point. What is left costs seconds and names a mistake where it was made.
 *
 * ## There is no list in this file, and that is the point
 *
 * What each stage runs lives in `composer.json` beside every other script,
 * and `gates:push` is `@check` itself — the very list CI runs. A second list
 * here would be a second thing to keep in step, and the day somebody added a
 * gate to `check` and forgot this file is the day the hook started lying. So
 * this reads the manifest, and the test list holds what it finds there to
 * three promises: a commit runs only gates `check` runs too, a push runs the
 * whole of `check`, and the slow ones are left out of a commit on purpose.
 *
 * It is a plain class in the global namespace like the rest of `bin/lib`,
 * because `bin/` is tooling and runs before anything is installed.
 *
 * @license Apache-2.0
 */
final class Gates
{
    /** Before a commit: the gates that cost seconds. */
    public const COMMIT = 'commit';

    /** Before a push: everything CI runs. */
    public const PUSH = 'push';

    /** @var list<string> */
    public const STAGES = [self::COMMIT, self::PUSH];

    /**
     * The Composer script a hook for that stage runs.
     *
     * @throws InvalidArgumentException If there are no gates for that stage
     */
    public static function scriptFor(string $stage): string
    {
        if (!in_array($stage, self::STAGES, true)) {
            throw new InvalidArgumentException(
                sprintf('There are no gates for "%s"; there are %s.', $stage, implode(' and ', self::STAGES)),
            );
        }

        return 'gates:' . $stage;
    }

    /**
     * What that stage runs, as the manifest has it and without the `@` that
     * marks a reference to another script.
     *
     * @param array<array-key, mixed> $manifest `composer.json`, decoded
     *
     * @throws InvalidArgumentException If there are no gates for that stage,
     *                                  or the manifest does not define them
     *
     * @return list<string>
     */
    public static function before(string $stage, array $manifest): array
    {
        $script = self::scriptFor($stage);
        $scripts = $manifest['scripts'] ?? null;
        $steps = is_array($scripts) ? $scripts[$script] ?? null : null;

        if (!is_array($steps)) {
            throw new InvalidArgumentException(sprintf('The manifest defines no "%s".', $script));
        }

        $gates = [];

        foreach ($steps as $step) {
            // **A step that is no command is refused rather than read as
            // none.** An empty name is a gate nobody can run, and a hook that
            // printed a blank line where a check should be would say the run
            // was complete.
            if (!is_string($step)) {
                throw new InvalidArgumentException(
                    sprintf('"%s" holds a step that is no command.', $script),
                );
            }

            $gates[] = ltrim($step, '@');
        }

        return $gates;
    }

    /**
     * Every file of this repository a Composer script ends up running.
     *
     * **The files are what a workflow can be held to.** A workflow names the
     * command it runs, and `php bin/check-layers.php` in a YAML file is the
     * same string as in `composer.json` — while a Composer script *name* may
     * or may not appear there, depending on whether the workflow calls the
     * script or the command behind it. Both are legitimate; only the file is
     * common to both.
     *
     * That is what makes R-REL-08's second sentence measurable — "Ein Tag
     * DARF NICHT etwas veröffentlichen, das die Pipeline zurückgewiesen
     * hätte". It names a standard, **the pipeline**, and a standard that can
     * be read off one file and looked for in another is one nobody has to
     * remember.
     *
     * References are followed, because `composer check` is almost nothing
     * but references. A step that runs no file of this repository —
     * `@putenv`, `composer validate`, a vendor tool — is stepped over rather
     * than broken off: `@putenv XDEBUG_MODE=coverage` is the *first* step of
     * `test:coverage`, and stopping there would lose the whole coverage run.
     * A reference that goes nowhere is stepped over for the same reason, and
     * {@see self::before()} is where a named gate is held to existing.
     *
     * @param string $script the script to follow, e.g. `check`
     * @param array<array-key, mixed> $manifest `composer.json`, decoded
     *
     * @throws InvalidArgumentException If the manifest does not define that
     *                                  script, or any script it reaches holds
     *                                  a step that is no command
     *
     * @return list<string> repository-relative paths, each once, in first-seen order
     */
    public static function filesRunBy(string $script, array $manifest): array
    {
        $scripts = $manifest['scripts'] ?? null;

        if (!is_array($scripts) || !isset($scripts[$script])) {
            throw new InvalidArgumentException(sprintf('The manifest defines no "%s".', $script));
        }

        return self::filesUnder($script, $scripts, []);
    }

    /**
     * Those of the given files a workflow does not run.
     *
     * In the order asked after, so a message reads down the list of checks
     * rather than down the workflow.
     *
     * A workflow runs a file two ways, and both count:
     *
     * - **by naming its path**, as `php bin/check-layers.php` — a line
     *   copied from `composer.json`, which is a line that can fall behind;
     * - **by calling a Composer script**, as `composer check` — which copies
     *   nothing and therefore cannot. This is the form that takes the list
     *   out of the workflow altogether, so a reading that only looked at
     *   paths would call such a workflow empty and report every check as
     *   missing. That is the most misleading answer available: wrong about
     *   the one arrangement that cannot drift.
     *
     * Only the script actually called, though, and not any script. `ci.yml`
     * calls `composer check:fuzz` and not `composer check`, so a reading
     * that took one Composer call for the whole list would declare a
     * pipeline complete whatever it left out. A script the manifest does
     * not define covers nothing and is stepped over — a workflow may call
     * `composer install` like anything else.
     *
     * **A comment does not count.** `docs.yml` names
     * `bin/check-docblocks.php` in its header to say where the API
     * documentation comes from, and reading that as a step would make that
     * workflow a gate run.
     *
     * @param string $workflow the workflow file as it stands
     * @param list<string> $files what it is held to running
     * @param array<array-key, mixed> $manifest `composer.json`, decoded
     *
     * @return list<string>
     */
    public static function filesMissingFrom(string $workflow, array $files, array $manifest): array
    {
        $kept = [];

        foreach (explode("\n", $workflow) as $line) {
            // Trimmed on the left because every comment in these files is
            // indented — they sit inside a `steps:` list — and a reading that
            // only knew a comment at column zero would know none of them. Not
            // trimmed on the right: a carriage return there reaches neither a
            // file path nor the whitespace a script name is looked for
            // against, as a mutation run showed by taking an `rtrim()` out
            // and changing nothing.
            $line = ltrim($line);

            // A `run:` block's own lines carry no `run:` of their own, so the
            // whole of a multi-line step is taken once its first line is
            // seen, and a comment is dropped wherever it stands.
            if (!str_starts_with($line, '#')) {
                $kept[] = $line;
            }
        }

        $ran = implode("\n", $kept);

        $scripts = $manifest['scripts'] ?? null;
        $byScript = [];

        if (is_array($scripts)) {
            foreach (array_keys($scripts) as $name) {
                if (is_string($name) && preg_match('/composer ' . preg_quote($name, '/') . '(?:\s|$)/', $ran) === 1) {
                    foreach (self::filesUnder($name, $scripts, []) as $file) {
                        $byScript[] = $file;
                    }
                }
            }
        }

        $missing = [];

        foreach ($files as $file) {
            if (!str_contains($ran, $file) && !in_array($file, $byScript, true)) {
                $missing[] = $file;
            }
        }

        return $missing;
    }

    /**
     * The files a script and everything it refers to run.
     *
     * @param array<array-key, mixed> $scripts the manifest's whole `scripts` table
     * @param list<string> $seen the scripts already being followed
     *
     * @throws InvalidArgumentException If a step is no command
     *
     * @return list<string>
     */
    private static function filesUnder(string $script, array $scripts, array $seen): array
    {
        if (in_array($script, $seen, true)) {
            return [];
        }

        $steps = $scripts[$script] ?? null;
        $steps = is_array($steps) ? $steps : [$steps];
        $files = [];

        foreach ($steps as $step) {
            // **Refused rather than stepped over**, the same answer
            // {@see self::before()} gives and for the same reason: a step
            // with no command in it is a gate nobody can run, and passing
            // over it would take a check out of the list while still
            // reporting the list complete. A release is what hangs on this
            // reading, so that is the one wrong answer it must not give.
            if (!is_string($step)) {
                throw new InvalidArgumentException(
                    sprintf('"%s" holds a step that is no command.', $script),
                );
            }

            $step = ltrim($step, '@');

            // A reference is a step that names another script of the
            // manifest; everything else is a command, and a command runs a
            // file of this repository or it does not.
            if (isset($scripts[$step])) {
                foreach (self::filesUnder($step, $scripts, [...$seen, $script]) as $file) {
                    $files[] = $file;
                }

                continue;
            }

            if (preg_match('#(?:^|\s)((?:bin|tests|src)/[^\s]+\.php)#', $step, $found) === 1) {
                $files[] = $found[1];
            }
        }

        $once = [];

        foreach ($files as $file) {
            if (!in_array($file, $once, true)) {
                $once[] = $file;
            }
        }

        return $once;
    }

    /**
     * What a green run here still does not say.
     *
     * **A hook that implied it had answered CI would be the most expensive
     * kind of wrong**, because the answer would arrive late and be believed
     * in the meantime. Three things are out of reach of any one machine: the
     * other PHP versions, Litmus against the example server, and whichever
     * side of `intl` this machine is not on — R-ENV-03 asks that the library
     * work without it, and CI proves both sides.
     *
     * @param bool $intlIsHere Whether this machine has the extension loaded
     *
     * @return list<string>
     */
    public static function whatOnlyTheCiCanTry(bool $intlIsHere): array
    {
        return [
            'the suite on PHP 8.3 and 8.4',
            $intlIsHere ? 'the library without intl (R-ENV-03)' : 'the library with intl loaded (R-ENV-03)',
            'Litmus against examples/minimal-webdav (R-QS-04)',
        ];
    }
}
