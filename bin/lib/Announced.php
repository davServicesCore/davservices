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

require_once __DIR__ . '/Scanner.php';

/**
 * The compliance classes this library announces, and what each one promises.
 *
 * A field in the `DAV` response header is not a label. RFC 4791 §5.1 says
 * what it is:
 *
 * > A value of "calendar-access" in the DAV response header MUST indicate
 * > that the server supports all MUST level requirements specified in this
 * > document.
 *
 * RFC 3744 §7.2 and RFC 6352 §6.1 say it word for word of `access-control`
 * and `addressbook`, with "and REQUIRED features" added, and RFC 4918 §18.3
 * says it of the numbered classes in its own words: advertising class `3`
 * beside `1` and `2` "means that the server supports all the requirements in
 * this specification", and beside `1` alone "all the requirements in this
 * specification except possibly those that involve locking support".
 *
 * **The token and the matrix are one claim in two places**, and the matrix is
 * the place where it is written down section by section. So a row that goes
 * back to ⚠ in a memo whose class goes out makes the header a false
 * statement, and that is a thing a gate can see.
 *
 * **The classes are read out of the source rather than listed here.** A list
 * of announcements kept beside the code is a second thing to forget, which is
 * the reading {@see RfcSections} already rests on for the sections of a memo.
 * What is kept here is the other half, which no scan could find: which memo a
 * class speaks for.
 *
 * @license Apache-2.0
 */
final class Announced
{
    /**
     * Which memo each compliance class promises, by RFC number.
     *
     * An empty number is a class that promises no memo of its own:
     * `calendarserver-sharing` names a protocol that was never published as
     * an RFC, so there is no section list to be held to.
     *
     * PHP turns a key that reads as a number into an integer, however it was
     * written, so three of these keys are integers here and the compliance
     * classes they stand for are `1`, `2` and `3`. They are compared and
     * printed as text everywhere they are used, never counted with.
     *
     * @var array<int|string, string>
     */
    public const BY_MEMO = [
        '1' => '4918',
        '2' => '4918',
        '3' => '4918',
        'access-control' => '3744',
        'addressbook' => '6352',
        'calendar-access' => '4791',
        'calendar-auto-schedule' => '6638',
        'calendarserver-sharing' => '',
        'extended-mkcol' => '5689',
    ];

    /**
     * The state a row carries while something is still missing.
     */
    private const OPEN = '⚠';

    /**
     * How a class is announced: handed to the event that writes the header.
     *
     * The arrow is what tells the call from the declaration. `addCompliance()`
     * is declared once, with a variadic parameter, and a scan that read that
     * line would report `string ...$classes` as a compliance class on every
     * run.
     */
    private const CALL = '/->addCompliance\(([^)]*)\)/';

    /**
     * Every compliance class the source below $directory announces, sorted.
     *
     * Three shapes appear and all three are read: a literal, several literals
     * in one call, and the constant a plugin keeps for its own class.
     * **Anything else is handed back as it stands**, unresolved, so that it
     * fails the check that every announced class is one {@see self::BY_MEMO}
     * knows. A scan that quietly dropped what it could not read would answer
     * "nothing is announced" the moment somebody wrote an announcement
     * differently, and would answer it in green.
     *
     * The cast is {@see TestShards}'s reading: `file_get_contents()` answers
     * `false` only for a file the scan has already found and cannot read, and
     * an empty source announces nothing — which is what a file nobody can read
     * announces. A guard there would be a branch no case could reach.
     *
     * @return list<string>
     */
    public static function namedIn(string $directory): array
    {
        $classes = [];

        foreach (Scanner::phpFiles($directory) as $file) {
            $source = (string) file_get_contents($file);

            preg_match_all(self::CALL, $source, $calls, PREG_SET_ORDER);

            foreach ($calls as $call) {
                foreach (explode(',', $call[1]) as $argument) {
                    $named = self::read(trim($argument), $source);

                    // **A call that hands nothing over names nothing**, and
                    // that is the one empty answer there is: a literal is
                    // whatever stands between the quotes, and everything else
                    // comes back as the text it was.
                    if ($named !== '') {
                        $classes[] = $named;
                    }
                }
            }
        }

        $classes = array_unique($classes);

        sort($classes, SORT_STRING);

        return $classes;
    }

    /**
     * The rows of one memo that belie a class this server announces.
     *
     * Nothing is claimed where nothing can be seen: a memo no announced class
     * speaks for comes back with an empty list, which is the standard the
     * matrix itself is held to. **Every open row is named**, not the first of
     * them, so that a reader is not told about one and pushed into the next.
     *
     * @param string $rfc The memo's number, as the matrix writes it
     * @param list<array{string, string, list<string>}> $claims What its rows claim, as `claimsIn()` read them
     * @param list<string> $announced The classes this server sends
     *
     * @return list<string>
     */
    public static function promiseBroken(string $rfc, array $claims, array $announced): array
    {
        $promising = [];

        foreach (self::BY_MEMO as $class => $memo) {
            if ($memo === $rfc) {
                $promising[] = (string) $class;
            }
        }

        // Narrowed to the ones that really go out, in the order the table
        // writes them, which is the order a `DAV` header lists them in.
        $promising = array_intersect($promising, $announced);

        if ($promising === []) {
            return [];
        }

        $broken = [];

        foreach ($claims as [$section, $state]) {
            if ($state === self::OPEN) {
                $broken[] = sprintf(
                    'RFC %s §%s is open, and this library announces "%s"',
                    $rfc,
                    $section,
                    implode('", "', $promising),
                );
            }
        }

        return $broken;
    }

    /**
     * What one argument of such a call names.
     *
     * Only `self::` is resolved, and only against the file the call stands in:
     * a constant of another class is a reference this scan cannot follow, and
     * following it by name would be guessing at which class that is.
     *
     * **Every constant the file keeps is read, and the name looked up among
     * them**, rather than a pattern built around the name. The pattern is
     * then the same on every call, which is one thing fewer to get wrong than
     * a name escaped into a regular expression.
     */
    private static function read(string $argument, string $source): string
    {
        if (preg_match("/^'([^']*)'\$/", $argument, $literal) === 1) {
            return $literal[1];
        }

        if (preg_match('/^self::([A-Z][A-Z0-9_]*)$/', $argument, $constant) !== 1) {
            return $argument;
        }

        preg_match_all("/const\\s+([A-Z][A-Z0-9_]*)\\s*=\\s*'([^']*)'/", $source, $kept, PREG_SET_ORDER);

        foreach ($kept as $held) {
            if ($held[1] === $constant[1]) {
                return $held[2];
            }
        }

        return $argument;
    }
}
