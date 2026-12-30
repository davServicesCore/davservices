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
 * Whether the published compatibility matrix still describes what is run.
 *
 * > R-REL-02: Eine Kompatibilitätsmatrix für davServices, PHP-Versionen und
 * > die mitgelieferten Referenz-Backends MUSS veröffentlicht werden.
 *
 * That is `docs/requirements.md`, which carries "Status: normativ". A second
 * wording exists and names different axes; {@see self::AXES} says which, why
 * both are answered, and why the difference is a salvage artefact.
 *
 * **A matrix that has drifted is worse than no matrix at all.** Somebody who
 * finds no table knows to go and ask. Somebody who finds one believes it, and
 * a version named there but run nowhere is support this project never
 * checked — which is the same sentence R-QS-26 makes about a gate that says
 * nothing while something is wrong.
 *
 * So the page is not prose to be kept up by hand. It is held against the two
 * places that decide what is really supported: the version matrices of the
 * workflows, and `require` in `composer.json`.
 *
 * ## The direction that catches real mistakes
 *
 * Adding `8.5` to a workflow is one line. The table that should have grown
 * with it is in another file, in a change nobody opens at the same time — so
 * the gate asks not only whether every documented version is run, but whether
 * **every version run is documented**.
 *
 * It is a plain class in the global namespace like the rest of `bin/lib`,
 * because `bin/` is tooling and runs before anything is installed.
 *
 * @license Apache-2.0
 */
final class CompatibilityMatrix
{
    /** The page that carries the table, relative to the repository root. */
    public const PAGE = 'docs/compatibility.md';

    /** The heading the PHP table sits under. */
    public const HEADING = '## PHP';

    /**
     * Every axis R-REL-02 names, each as the word a heading must carry.
     *
     * **Five, because the requirement exists in two wordings and this is
     * their union.** The shipped `docs/requirements.md` is the normative one
     * — "Fassung 1.0 · Stand 25.08.2026 · Status: normativ" — and asks for
     * "davServices, PHP-Versionen und die mitgelieferten Referenz-Backends".
     * The working copy under `.TODO/` asks instead for "die Anwendung ×
     * davServices × PHP-Version × Datenbankdialekt", and that file says in
     * its own header that it was reconstructed from a session log on
     * 14.12.2026 after a patch script emptied it.
     *
     * Which one governs is settled — the normative document does — but a
     * page that answers only it would leave a reader holding the other
     * wording with two axes unanswered, over a difference that is a salvage
     * artefact rather than a decision. Publishing both costs two sections
     * and makes the question moot, which is cheaper than being right about
     * it.
     *
     * The key is how a violation is reported, the value is what is searched
     * for. They differ because a report reads better in words and a search
     * works better on the one word that cannot be paraphrased away:
     * "Datenbankdialekt" may be headed "Database dialect" or "SQL dialect",
     * and both answer the requirement.
     *
     * **A heading rather than a mention, because a mention is how an axis
     * goes missing.** The dialect can be told as part of the reference
     * backends, which do speak it, and a page doing that says everything
     * true about it while giving a reader checking the axes nothing to find.
     *
     * @var array<string, string>
     */
    public const AXES = [
        'the application'        => 'application',
        'davServices itself'     => 'davServices',
        'the PHP version'        => 'PHP',
        'the database dialect'   => 'dialect',
        'the reference backends' => 'backends',
    ];

    /**
     * Every PHP version a workflow's matrices run, in ascending order.
     *
     * **Only a matrix is read, never a pinned `php-version:`.** Pinning one
     * version for a single job — the gates, the Litmus run — is a choice
     * about where that check runs cheaply. A matrix is the file saying which
     * versions the library is held to, which is what a compatibility table
     * is about.
     *
     * Two matrices in one file are joined into one set, because the table
     * documents support and not how many jobs happen to exist.
     *
     * @param string $yaml the workflow file as it stands
     *
     * @return list<string>
     */
    public static function phpVersionsInWorkflow(string $yaml): array
    {
        // The whole matched line is read rather than a capture group of the
        // list inside it. The group would be exactly as good, and therefore
        // not worth having: the versions are found by their quotes, and
        // `php:` carries none.
        preg_match_all('/^\s*php:\s*\[[^\]]*\]/m', $yaml, $matrices);

        $found = [];

        foreach ($matrices[0] as $matrix) {
            preg_match_all('/[\'"]([^\'"]+)[\'"]/', $matrix, $versions);

            foreach ($versions[1] as $version) {
                // Two matrices in one file can name the same version, and
                // this is a list of what is supported rather than of how
                // many jobs run it. Kept out here rather than filtered
                // afterwards, so that what comes back is a list by
                // construction instead of by a second call nothing checks.
                if (!in_array($version, $found, true)) {
                    $found[] = $version;
                }
            }
        }

        return self::sorted($found);
    }

    /**
     * Every PHP version the published table names, in ascending order.
     *
     * Anchored on {@see self::HEADING} and ending at the next heading of any
     * depth, so that a second table on the same page cannot be mistaken for
     * this one. A cell that is not a version — the table's own header, its
     * rule — is not read as one.
     *
     * **The heading has to be the whole line.** Compared as text rather than
     * as a line, `## PHP` is also found inside `### PHP`, and the gate would
     * then read a sub-section of something else as the matrix. A test caught
     * exactly that.
     *
     * Walked line by line rather than cut out by offsets. The offsets were
     * the first form of this and worked, but three of its four steps could
     * be changed without any case noticing: `preg_quote` over a heading with
     * no metacharacter in it, and a `substr` whose bounds only ever moved a
     * newline from one end to the other. A step nothing can hold to its word
     * is a step that should not be there.
     *
     * @param string $markdown the page as it stands
     *
     * @return list<string>
     */
    public static function phpVersionsInMatrix(string $markdown): array
    {
        $found = [];
        $inside = false;

        foreach (explode("\n", $markdown) as $line) {
            $line = rtrim($line, "\r");

            if ($line === self::HEADING) {
                $inside = true;

                continue;
            }

            if (!$inside) {
                continue;
            }

            // Any heading, of any depth, ends the section: a table under the
            // next one is somebody else's.
            if (str_starts_with($line, '#')) {
                break;
            }

            if (preg_match('/^\|\s*(\d+\.\d+)\s*\|/', $line, $cell) === 1) {
                $found[] = $cell[1];
            }
        }

        return self::sorted($found);
    }

    /**
     * Whether a constraint allows a version, or null where it cannot be read.
     *
     * **Only `^X.Y` is understood, and anything else answers null.**
     * Composer's constraint language is large, this repository writes one
     * shape of it, and a half-built parser that quietly answered "yes" to a
     * form it had not understood would make the gate agree with everything.
     * Null is therefore not "no" — it is "ask a person", and the gate reports
     * it as its own kind of violation.
     *
     * @param string $constraint as `composer.json` writes it
     * @param string $version the version asked about
     */
    public static function allows(string $constraint, string $version): ?bool
    {
        if (preg_match('/^\^(\d+)\.(\d+)$/', $constraint, $lowest) !== 1) {
            return null;
        }

        if (preg_match('/^(\d+)\.(\d+)$/', $version, $asked) !== 1) {
            return null;
        }

        // A caret keeps the major and allows any minor from the one named
        // upwards, which is what "^8.2" means and the whole of what this
        // repository relies on.
        if ($asked[1] !== $lowest[1]) {
            return false;
        }

        // Compared as the numeric strings they are. The regexes above have
        // already established that both are nothing but digits, and PHP
        // compares two numeric strings as numbers, so "8.10" sorts above
        // "8.2" here as it should. A cast would read as caution and be
        // nothing of the kind: no input can tell one apart from the other.
        return $asked[2] >= $lowest[2];
    }

    /**
     * Which of R-REL-02's axes the page gives no heading of its own.
     *
     * Headings of every depth count, because the requirement asks for the
     * axes to be published and not for a page of a particular shape. A
     * heading carries an axis when it contains the axis's word, so that
     * "Database dialect", "SQL dialect" and "Dialect of the database" all
     * answer it; the word is the part that cannot be paraphrased away while
     * still naming the axis.
     *
     * @param string $markdown the page as it stands
     *
     * @return list<string> the axes not carried, named as {@see self::AXES}
     *                      names them, in the order the requirement lists
     *                      them
     */
    public static function axesMissingFrom(string $markdown): array
    {
        // The whole heading line, hashes and all. A capture group for the
        // text after them would make no difference — no axis word can hide
        // in a run of `#` — and a step that makes no difference is one more
        // place to be wrong.
        preg_match_all('/^#+.*$/m', $markdown, $headings);

        $missing = [];

        foreach (self::AXES as $axis => $word) {
            foreach ($headings[0] as $heading) {
                if (stripos($heading, $word) !== false) {
                    // `continue 2` and not `break`: the axis has been found,
                    // so the line below — which records it as missing — must
                    // be skipped, which is the one thing `break` would not do.
                    continue 2;
                }
            }

            $missing[] = $axis;
        }

        return $missing;
    }

    /**
     * Every PHP extension `require` names, with the `ext-` prefix dropped.
     *
     * **`require-dev` is not read.** What a contributor's machine needs to
     * run the suite is not what a consumer's machine needs to run the
     * library, and a compatibility page that conflated the two would turn a
     * development tool into a published prerequisite.
     *
     * Takes `mixed` because `json_decode()` promises nothing about the shape
     * it returns, so each step down is asked about rather than assumed.
     *
     * @param mixed $composer the decoded manifest
     *
     * @return list<string>
     */
    public static function extensionsRequired(mixed $composer): array
    {
        if (!is_array($composer) || !is_array($composer['require'] ?? null)) {
            return [];
        }

        $extensions = [];

        foreach (array_keys($composer['require']) as $package) {
            if (!is_string($package)) {
                continue;
            }

            if (!str_starts_with($package, 'ext-')) {
                continue;
            }

            $extensions[] = substr($package, strlen('ext-'));
        }

        return $extensions;
    }

    /**
     * Version strings in ascending order, compared as numbers.
     *
     * `sort()` would put "8.10" before "8.2", because it compares text, and a
     * gate that listed the versions wrongly in its own failure message would
     * be read as confused about more than the order.
     *
     * @param list<string> $versions
     *
     * @return list<string>
     */
    private static function sorted(array $versions): array
    {
        usort($versions, static fn (string $a, string $b): int => version_compare($a, $b));

        return $versions;
    }
}
