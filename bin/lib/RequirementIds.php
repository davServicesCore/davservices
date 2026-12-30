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
 * Whether every requirement identifier the tree cites can be looked up.
 *
 * **An identifier a reader cannot resolve is worse than none.** It reads as a
 * citation and answers nothing, and the reader who goes looking for it spends
 * their time proving a negative. This tree carried two such identifiers at
 * eleven places until 30.12.2026, three of them in `src/`: `R-QS-32` at nine,
 * among them `src/davservices/CalDav/Limits.php` and `bin/lib/TestShards.php`,
 * which called it "that requirement" while the shipped `docs/requirements.md`
 * has no such row, and `R-ACL-09` at the other two, beside an RFC section
 * that carried the whole of it anyway.
 *
 * ## The two ways to be resolvable
 *
 * The second is why a repository can keep this green without rewriting its
 * own requirement documents:
 *
 * - **A row of `docs/requirements.md`.** That is the shipped document, and
 *   it carries "Status: normativ".
 * - **A line of its "Kennungen außerhalb dieser Fassung" section**, for
 *   identifiers that are real and kept somewhere else. That document has the
 *   state of 25.08.2026 while the identifier register of 12.11.2026 counts
 *   more, so some citations are correct and simply not answered there.
 *   Naming them in that section is what sends a reader to the right place.
 *
 * Either way the identifier ends up written in the shipped document, which is
 * where somebody holding only the package will look.
 *
 * It is a plain class in the global namespace like the rest of `bin/lib`,
 * because `bin/` is tooling and runs before anything is installed.
 *
 * @license Apache-2.0
 */
final class RequirementIds
{
    /** The shipped requirement document, relative to the repository root. */
    public const SPEC = 'docs/requirements.md';

    /** The heading under which an identifier kept elsewhere is named. */
    public const EXCUSED_UNDER = '## Kennungen außerhalb dieser Fassung';

    /**
     * The shape of an identifier: a prefix of capitals, then a number.
     *
     * Bounded at both ends so that a longer word around it does not match.
     * `R-DAV2-01` is not one of these, and neither is `r-dav-01`: this
     * repository writes them one way, and a pattern that also accepted the
     * other would report faults nobody can act on.
     */
    private const SHAPE = '/\bR-[A-Z]+-\d+\b/';

    /**
     * Every identifier the document defines, in the order it defines them.
     *
     * A definition is an identifier **alone in the first cell** of a table
     * row. Requirement texts cross-reference each other constantly — "siehe
     * R-QS-24" — and reading those as definitions would make the document
     * define whatever it happened to mention, which is the opposite of what
     * this is for.
     *
     * @param string $markdown the document as it stands
     *
     * @return list<string>
     */
    public static function definedIn(string $markdown): array
    {
        preg_match_all('/^\|\s*(R-[A-Z]+-\d+)\s*\|/m', $markdown, $rows);

        return self::once($rows[1]);
    }

    /**
     * Every identifier named under {@see self::EXCUSED_UNDER}.
     *
     * Anywhere in that section, not only in its table: a withdrawn
     * identifier is explained in the prose below it, and the explanation is
     * precisely what makes it resolvable.
     *
     * The price is that an identifier written there **in passing** is excused
     * too, and a hand probe found one. The notice said "the `R-QS` list here
     * ends at `R-QS-31`" — a sentence about a boundary, not about that
     * identifier — and it kept the gate quiet about `R-QS-31` for as long as
     * it stood, row or no row. The sentence now says "ends one number
     * earlier". Naming an identifier in that section is a statement that a
     * reader can look it up there, so the section is no place for a passing
     * mention.
     *
     * The section ends at the next heading of any depth or at a horizontal
     * rule, so that the requirement tables after it are not read as excuses
     * for themselves.
     *
     * @param string $markdown the document as it stands
     *
     * @return list<string>
     */
    public static function excusedIn(string $markdown): array
    {
        $found = [];
        $inside = false;

        foreach (explode("\n", $markdown) as $line) {
            $line = rtrim($line, "\r");

            if ($line === self::EXCUSED_UNDER) {
                $inside = true;

                continue;
            }

            if (!$inside) {
                continue;
            }

            if (str_starts_with($line, '#') || str_starts_with($line, '---')) {
                break;
            }

            foreach (self::citedIn($line) as $identifier) {
                $found[] = $identifier;
            }
        }

        return self::once($found);
    }

    /**
     * Every identifier a text mentions, wherever it stands in it.
     *
     * No distinction is drawn between a citation and a passing mention,
     * because none can be drawn reliably — and because the document is asked
     * about every one of them either way, which costs a line in the notice
     * and buys an answer for whoever reads the mention.
     *
     * @param string $text any file's contents
     *
     * @return list<string>
     */
    public static function citedIn(string $text): array
    {
        preg_match_all(self::SHAPE, $text, $found);

        return self::once($found[0]);
    }

    /**
     * Where each identifier is cited, read from what `git grep` wrote.
     *
     * ## Why git is asked rather than imitated
     *
     * Because the identifiers in this tree are not where an extension list
     * would look. Besides PHP and Markdown they stand in `.gitattributes`,
     * in `.githooks/pre-commit`, in a shell script and in
     * `phpunit.xml.dist` — so a gate that walked directories and filtered on
     * `php`, `md`, `yml` would have missed four files on the day it was
     * written. That is the same drifting-list fault this gate exists to
     * catch, and writing a second one here would be hard to defend.
     *
     * Git also already knows what this needs: which files are tracked, which
     * are binary, and which the caller excluded — all of it from the
     * repository's own configuration rather than from a copy of it.
     *
     * ## What a line looks like
     *
     * `path:line:contents`, split twice and no further: the contents are
     * whatever stood in the file, colons and all, and a three-way split
     * without a limit would read a DocBlock's first word as part of the line
     * number. A line that does not name a place — a blank one, or the
     * `Binary file … matches` that git writes without `-I` — is stepped
     * over rather than reported, because it is not a citation and the gate
     * has nothing to say about it. Stepped over, not broken off: a stray
     * line says nothing about the lines below it.
     *
     * The second field has to be a line number **whole**, digits from its
     * first character to its last. A path may itself hold a colon, which
     * puts a piece of the path where the line number belongs — and a path
     * piece can start with digits as readily as it can end with them, so
     * either half-anchored reading takes one of those for a line.
     *
     * Nothing is trimmed. A carriage return lands in the contents, which are
     * searched for a shape rather than compared with anything, and a line
     * short enough for it to reach the line-number field has fewer than
     * three fields and is dropped before that. An `rtrim()` stood here until
     * a mutation run showed that taking it out changed nothing.
     *
     * @param string $gitGrepOutput what `git grep -n -I -E <shape>` wrote
     *
     * @return array<string, list<string>> identifier => the `path:line` of each place, in the order given
     */
    public static function citationsIn(string $gitGrepOutput): array
    {
        /** @var array<string, list<string>> $citations */
        $citations = [];

        foreach (explode("\n", $gitGrepOutput) as $line) {
            $fields = explode(':', $line, 3);

            if (count($fields) < 3 || preg_match('/^\d+$/', $fields[1]) !== 1) {
                continue;
            }

            $place = $fields[0] . ':' . $fields[1];

            foreach (self::citedIn($fields[2]) as $identifier) {
                $citations[$identifier][] = $place;
            }
        }

        return $citations;
    }

    /**
     * The same list with each entry kept once, in first-seen order.
     *
     * Order is kept rather than sorted: a gate's failure message reads best
     * in the order of the document it is about, and a reader comparing the
     * message with the file goes down it once.
     *
     * @param list<string> $identifiers
     *
     * @return list<string>
     */
    private static function once(array $identifiers): array
    {
        $seen = [];

        foreach ($identifiers as $identifier) {
            if (!in_array($identifier, $seen, true)) {
                $seen[] = $identifier;
            }
        }

        return $seen;
    }
}
