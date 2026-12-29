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
 * The sections a memo holds, read out of the memo.
 *
 * R-CODE-12 wants a conformance matrix that names, per section of the memos
 * this library implements, the state and the test. **A matrix is only worth
 * having if it is complete**, and a list of sections kept by hand beside one
 * is a second thing to forget: a section added to the matrix's own idea of
 * the memo is not a section of the memo. So the gate behind the matrix asks
 * the text.
 *
 * **A heading is a line that starts in the first column.** RFC text indents
 * prose by three spaces and headings by none, and that is what tells a
 * heading from the table of contents, where the same numbers and titles
 * appear indented with a run of dots and a page number after them. It is
 * also, since 29.12.2026, the only thing that tells them apart: see
 * {@see self::HEADING} for the two memos whose typesetting showed that the
 * rest of the old rule was about one publisher's habit rather than about
 * headings.
 *
 * **The numbers alone are read.** RFC 6638's Appendix B.6 wraps its title
 * across two lines, so a gate that compared titles would be a gate about
 * typesetting rather than about completeness.
 *
 * @license Apache-2.0
 */
final class RfcSections
{
    /**
     * How a heading is printed: the number, a full stop where the memo uses
     * one, and white space before the title.
     *
     * Three shapes of number appear: `6.2.4` for a numbered section,
     * `Appendix A` for an appendix, and `A.2` for a section inside one.
     *
     * **The full stop and the run of spaces are both the memo's business,
     * not this gate's.** Until 29.12.2026 this asked for a full stop and two
     * spaces, called that "RFC typesetting", and named prose beginning with
     * a number as the thing the two spaces kept out. 📌 **It was fitted to
     * the memos that happened to be covered first**, and two of the eleven
     * memos read in here print a heading otherwise:
     *
     * - RFC 3744 writes "Appendix A. WebDAV XML Document Type Definition
     *   Addendum" with **one** space, so neither of its two appendices was
     *   read — and Appendix B carries "(Normative)" in its own title.
     * - RFC 2426 writes "2.1 Predefined Type Usage" with **no full stop at
     *   all**, so ten of its sixty sections were read and the fifty under
     *   them were not.
     *
     * 📌 **What keeps prose out is the first column**, which it did all
     * along: RFC text indents prose by three spaces and headings by none.
     * Measured on 29.12.2026 over all 38 memos in `docs/referenzen/rfc`,
     * this reading answers no line that is not a heading, and it answers RFC
     * 2119's own nine sections — whose titles are `MUST`, `MUST NOT` and the
     * rest — where the old one answered none of them.
     *
     * 📌 **Something after the space is still asked for, and a space before
     * it.** A number and a full stop alone is a list item in an example
     * rather than a heading, and a number run straight into a word is
     * neither: every one of those 38 memos puts at least one space between
     * the two. Spaces rather than white space generally, because that is
     * what they put there — a `\s` would take the line ending with it.
     */
    private const HEADING = '/^(?:Appendix (?<appendix>[A-Z])|(?<number>\d+(?:\.\d+)*|[A-Z](?:\.\d+)+))\.? +\S/';

    /**
     * Every section of that memo, in the order it prints them.
     *
     * An appendix comes back as its letter alone — `A` for "Appendix A" — so
     * that it reads the way the memo cites it and the way a matrix row names
     * it.
     *
     * @param string $text The memo as published, line breaks and page
     *                     furniture and all
     *
     * @return list<string>
     */
    public static function of(string $text): array
    {
        $sections = [];

        // **Normalised first, then split on one character**, so that there is
        // no failure to answer for: a split that can fail is a branch no case
        // could ever reach.
        //
        // **One replacement does it**, and that it is the lone carriage return
        // rather than the pair is the whole of the reason: a heading is read
        // from the start of its line, so a `\r` left at the end of one changes
        // nothing — while a text that separates its lines with `\r` alone
        // would otherwise arrive as a single line with one heading in it. A
        // `\r\n` turned into two line endings costs an empty line, and an
        // empty line is not a heading.
        foreach (explode("\n", str_replace("\r", "\n", $text)) as $line) {
            if (preg_match(self::HEADING, $line, $found) !== 1) {
                continue;
            }

            $number = $found['appendix'] === '' ? $found['number'] : $found['appendix'];

            // A memo prints each heading once. Saying so here rather than
            // trusting it keeps a second copy — a stray line in an example,
            // say — from asking the matrix for two rows that are one section.
            if (!in_array($number, $sections, true)) {
                $sections[] = $number;
            }
        }

        return $sections;
    }
}
