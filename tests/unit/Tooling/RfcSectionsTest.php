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

namespace DavServices\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RfcSections;

require_once __DIR__ . '/../../../bin/lib/RfcSections.php';

/**
 * Test list for reading the sections of a memo out of its own text.
 *
 * R-CODE-12 wants a conformance matrix that names, **per section**, the state
 * and the test. A matrix is only worth having if it is complete, and the one
 * authority on which sections there are is the memo — so the gate behind the
 * matrix asks the text rather than a list somebody kept by hand.
 *
 * **A heading is a line that starts in the first column.** RFC text indents
 * its prose by three spaces and its headings by none, which is what tells a
 * heading from the table of contents — where the same numbers and titles
 * appear, indented, with a run of dots and a page number after them.
 *
 * The numbers alone are read, not the titles: RFC 6638's Appendix B.6 wraps
 * its title across two lines, and a gate that compared titles would be a gate
 * about typesetting.
 */
final class RfcSectionsTest extends TestCase
{
    /**
     * @param string $text The memo, or as much of it as the case is about
     * @param list<string> $numbers The sections it holds, in document order
     */
    #[DataProvider('memos')]
    public function testItReadsTheSectionsOutOfTheText(string $text, array $numbers): void
    {
        self::assertSame($numbers, RfcSections::of($text));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function memos(): iterable
    {
        yield 'a heading in the first column' => [
            "5.  Request for Busy Time Information\n",
            ['5'],
        ];

        yield 'however deeply it is numbered' => [
            "3.2.10.1.  PUT\n",
            ['3.2.10.1'],
        ];

        yield 'an appendix, and the sections under it' => [
            "Appendix A.  Scheduling Privileges Summary\n\nA.1.  Scheduling Inbox Privileges\n",
            ['A', 'A.1'],
        ];

        yield 'in the order the memo puts them' => [
            "2.  Scheduling Support\n\n2.1.  Scheduling Outbox Collection\n\n3.  Scheduling Operations\n",
            ['2', '2.1', '3'],
        ];

        // **The table of contents says the same things**, which is why the
        // first column is what decides: every line of it is indented.
        yield 'the table of contents is not a heading' => [
            "Table of Contents\n\n   1. Introduction ...........5\n      1.1. Terminology ......6\n",
            [],
        ];

        // RFC text puts the memo's name and date at the top of every page and
        // the authors at the bottom. Neither is a section, and neither is the
        // form feed between them.
        yield 'a running head is not a heading' => [
            "RFC 6638                    CalDAV Scheduling                  June 2012\n",
            [],
        ];

        yield 'a page footer is not a heading' => [
            "Daboo & Desruisseaux         Standards Track                    [Page 1]\n",
            [],
        ];

        // **One space after the dot is a heading too**, which this case said
        // the opposite of until 29.12.2026. The old rule asked for two
        // spaces, as "RFC typesetting", with prose beginning with a number
        // given as the thing it kept out. 📌 **It was fitted to the memos
        // that happened to be covered first.** RFC 3744 prints
        // "Appendix A. WebDAV XML Document Type Definition Addendum" with
        // one — so two of its sections, one of them marked "(Normative)",
        // were never asked about at all.
        yield 'one space after the number' => [
            "5. Request for Busy Time Information\n",
            ['5'],
        ];

        yield 'an appendix with one space after the dot' => [
            "Appendix B. WebDAV Method Privilege Table (Normative)\n",
            ['B'],
        ];

        // **And the full stop itself is optional.** RFC 2426 prints every
        // subsection without one: "2.1 Predefined Type Usage". Measured on
        // 29.12.2026, the old rule read ten of that memo's sixty sections.
        yield 'no full stop after the number' => [
            "2.1 Predefined Type Usage\n",
            ['2.1'],
        ];

        yield 'nor after a deeply numbered one' => [
            "3.6.5 SORT-STRING Type Definition\n",
            ['3.6.5'],
        ];

        // 📌 **What keeps prose out is the first column**, which it did all
        // along: RFC text indents prose by three spaces and headings by
        // none. Measured over every memo in `docs/referenzen/rfc`, 38 of
        // them, the looser reading answers nothing that is not a heading —
        // and it answers RFC 2119's own nine sections, whose titles are
        // `MUST`, `MUST NOT` and the rest, where the old rule answered none.
        yield 'prose that begins with a number is indented' => [
            "   5. Request for Busy Time Information\n",
            [],
        ];

        yield 'a heading with nothing after it is no heading' => [
            "5.  \n",
            [],
        ];

        yield 'a number and a full stop alone is no heading' => [
            "5.\n",
            [],
        ];

        yield 'a number alone is no heading' => [
            "5\n",
            [],
        ];

        // **At least one space between the number and the title**, which is
        // what every one of those 38 memos puts there.
        yield 'a number run straight into a title is no heading' => [
            "5.Request for Busy Time Information\n",
            [],
        ];

        // And a tab is not what they use, so it is not what is asked for: a
        // rule written for white space in general would take the line ending
        // with it.
        yield 'a tab between the number and the title is no heading' => [
            "5.\tRequest for Busy Time Information\n",
            [],
        ];

        // 📌 **A letter on its own is only a heading after the word
        // "Appendix".** A memo cites its appendices that way and prints them
        // that way, so a line beginning with a letter, a full stop and a
        // space is somebody's name rather than a section. Measured over the
        // 38 memos in `docs/referenzen/rfc`, reading one as a section would
        // change not one of their answers — the case is here for what the
        // rule means, not for a line any of them holds.
        yield 'a name at the start of a line is no appendix' => [
            "B. Smith\n",
            [],
        ];

        yield 'and a letter with a number after it still is one' => [
            "B.8 Privileges for the scheduling methods\n",
            ['B.8'],
        ];

        // **A heading printed twice is one section**, because the matrix
        // wants one row per section and a stray second copy — in an example,
        // say — would ask for two.
        yield 'a heading printed twice is one section' => [
            "1.  One\n2.  Two\n1.  One\n",
            ['1', '2'],
        ];

        yield 'nothing at all' => ['', []];

        // **However the text ends its lines.** A memo arrives with `\r\n`,
        // and a heading is read from the start of its line, so the `\r` left
        // at the end of one changes nothing. A text that separates its lines
        // with `\r` **alone** is the one that would arrive as a single line,
        // with every heading but the first inside it.
        yield 'lines ended the way a memo ends them' => [
            "1.  One\r\n2.  Two\r\n",
            ['1', '2'],
        ];
        yield 'lines ended with a carriage return alone' => [
            "1.  One\r2.  Two\r",
            ['1', '2'],
        ];
    }

    /**
     * **Asked of the memo this repository keeps**, because a parser that
     * reads the cases above and not the real thing would be a parser about
     * the cases. RFC 6638 is the one the matrix covers first.
     */
    public function testItReadsEveryNumberedSectionOfRfc6638(): void
    {
        $sections = self::sectionsOf('6638');

        self::assertContains('1', $sections);
        self::assertContains('3.2.10.1', $sections);
        self::assertContains('6.2.4', $sections);
        self::assertContains('A.2', $sections);
        self::assertContains('B.8', $sections);

        // The last of the twelve numbered sections before the back matter,
        // which is what says the walk did not stop at a page break.
        self::assertContains('12.4.2', $sections);

        self::assertSame($sections, array_values(array_unique($sections)));
        self::assertGreaterThan(100, count($sections));
    }

    /**
     * **And of the memo that prints its appendices the other way.** RFC 3744
     * writes "Appendix A. WebDAV XML Document Type Definition Addendum" with
     * one space after the full stop, so until 29.12.2026 neither appendix
     * was read — and `docs/rfc-sections/rfc3744.txt`, which
     * `bin/check-rfc-matrix.php` holds the matrix against, named neither.
     * Appendix B is marked "(Normative)" in its own title.
     */
    public function testItReadsTheAppendicesOfRfc3744(): void
    {
        $sections = self::sectionsOf('3744');

        self::assertContains('A', $sections);
        self::assertContains('B', $sections);
        self::assertContains('1', $sections);
        self::assertContains('3.12', $sections);
    }

    /**
     * **And of the memo that prints no full stop at all.** RFC 2426 writes
     * "2.1 Predefined Type Usage", so the old rule read its ten top-level
     * sections and none of the fifty under them — a tenth of the memo RFC
     * 6352 §3 makes a MUST of.
     */
    public function testItReadsEverySectionOfRfc2426(): void
    {
        $sections = self::sectionsOf('2426');

        self::assertContains('2.1.1', $sections);
        self::assertContains('2.4.4', $sections);
        self::assertContains('3.1.1', $sections);
        self::assertContains('3.6.5', $sections);
        self::assertContains('3.8', $sections);

        // The back matter, which is what says the walk did not stop at a
        // page break.
        self::assertContains('10', $sections);

        self::assertSame($sections, array_values(array_unique($sections)));
        self::assertCount(60, $sections);
    }

    /**
     * **And it finds nothing that is not there**: every number it answers is
     * one the memo prints at the start of a line.
     */
    public function testEverySectionItAnswersIsInTheText(): void
    {
        $memo = self::theMemo('6638');

        foreach (RfcSections::of($memo) as $number) {
            $heading = preg_match('/^[A-Z]/', $number) === 1
                ? (str_contains($number, '.') ? $number : 'Appendix ' . $number)
                : $number;

            self::assertStringContainsString("\n" . $heading . '.  ', $memo);
        }
    }

    /**
     * The sections of one memo this repository keeps a copy of.
     *
     * @return list<string>
     */
    private static function sectionsOf(string $rfc): array
    {
        return RfcSections::of(self::theMemo($rfc));
    }

    /**
     * **Skipped where the memo is not here, rather than failed.**
     * `docs/referenzen/README.md` says why the texts are not committed — "sie
     * mitzuliefern hieße, fremde Dokumente zu verteilen" — and
     * `download-rfcs.sh` fetches them on demand. So a clean checkout has none
     * of them, and a case that insisted would fail the build over a file the
     * repository deliberately does not carry.
     *
     * What does not depend on the memo is what matters: the rules above are
     * asked of text written out in the case, and the gate is held against
     * `docs/rfc-sections/`, which **is** committed. The cases that read a
     * memo are the sanity check that the rules describe the real thing, and
     * they run wherever somebody has fetched it.
     */
    private static function theMemo(string $rfc): string
    {
        $path = __DIR__ . '/../../../docs/referenzen/rfc/rfc' . $rfc . '.txt';

        // Asked before it is read, not caught afterwards: this suite has
        // `failOnWarning`, so a read of a file that is not there would fail
        // the case it was meant to skip.
        if (!is_file($path)) {
            self::markTestSkipped(sprintf('No copy of RFC %s here; see docs/referenzen/README.md.', $rfc));
        }

        $text = file_get_contents($path);

        return is_string($text)
            ? $text
            : self::fail(sprintf('The copy of RFC %s here cannot be read.', $rfc));
    }
}
