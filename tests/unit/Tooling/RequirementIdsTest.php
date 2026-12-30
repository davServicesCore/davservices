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
use RequirementIds;

require_once __DIR__ . '/../../../bin/lib/RequirementIds.php';

/**
 * Test list for keeping every cited requirement identifier resolvable.
 *
 * **An identifier a reader cannot look up is worse than none.** It reads as a
 * citation and answers nothing, and the reader who goes looking spends their
 * time proving a negative. This tree carried two such identifiers at eleven
 * places until 30.12.2026 — `R-QS-32` at nine of them, naming a project
 * instruction that was never a numbered requirement, and `R-ACL-09` at the
 * other two, beside the RFC section that carried the whole of it anyway.
 *
 * ## What counts as resolvable
 *
 * Either of two things, and the second is why this can be green at all:
 *
 * - **A row of `docs/requirements.md`**, which is the shipped document and
 *   carries "Status: normativ".
 * - **A line of its "Kennungen außerhalb dieser Fassung" section**, for
 *   identifiers that are real but kept elsewhere: that document is the state
 *   of 25.08.2026, and the identifier register of 12.11.2026 counts more.
 *   Naming them there is what tells a reader where to go instead.
 *
 * Both are the document's own words, so adding an identifier to the tree
 * means writing it into the document either way — which is the point.
 */
final class RequirementIdsTest extends TestCase
{
    /**
     * **A row of the table defines its identifier.**
     */
    public function testATableRowDefinesItsIdentifier(): void
    {
        $markdown = <<<'MD'
            | ID | Anforderung |
            |---|---|
            | R-DAV-01 | Etwas MUSS geschehen. |
            | R-DAV-02 | Etwas anderes MUSS geschehen. |
            MD;

        self::assertSame(
            ['R-DAV-01', 'R-DAV-02'],
            RequirementIds::definedIn($markdown),
        );
    }

    /**
     * **An identifier inside the prose of a row defines nothing.**
     *
     * Requirement texts cross-reference each other constantly — "siehe
     * R-QS-24" — and a reading that took those as definitions would make the
     * document define whatever it happened to mention.
     *
     * Every identifier in this file is one the document resolves, because
     * this file is part of the tree the gate asks about and the gate cannot
     * tell a sample from a citation — by design, since nothing reliably
     * tells them apart. An invented one stood here until the commit that
     * first made the file tracked, at which point the gate reported it,
     * correctly — and writing that identifier out in this very sentence
     * brought the gate back a second time, which is the same lesson twice.
     * The cases lose nothing by it: each one reads a Markdown
     * fragment of its own, so whether the identifiers in that fragment exist
     * anywhere else never enters into the answer.
     */
    public function testAnIdentifierInsideARowDefinesNothing(): void
    {
        $markdown = '| R-DAV-01 | Etwas MUSS geschehen, siehe R-QS-24 und R-ACL-09. |';

        self::assertSame(['R-DAV-01'], RequirementIds::definedIn($markdown));
    }

    /**
     * **Each identifier is counted once, however often it is defined.**
     */
    public function testAnIdentifierIsCountedOnce(): void
    {
        $markdown = "| R-DAV-01 | Erst so. |\n| R-DAV-01 | Dann so. |";

        self::assertSame(['R-DAV-01'], RequirementIds::definedIn($markdown));
    }

    /**
     * **The notice section excuses the identifiers it names.**
     *
     * Anywhere in the section, not only in its table: the prose below it is
     * where a withdrawn identifier is explained, and an explanation is
     * exactly what makes it resolvable.
     */
    public function testTheNoticeSectionExcusesWhatItNames(): void
    {
        $markdown = <<<'MD'
            ## Kennungen außerhalb dieser Fassung

            | Kennung | Wo sie geführt wird |
            |---|---|
            | `R-CAL-42`, `R-CAL-43` | anderswo |

            **`R-QS-32` ist keine Anforderung.** Und zwar darum.

            ---

            ## 2. Rahmenbedingungen

            | R-DAV-01 | Etwas MUSS geschehen. |
            MD;

        self::assertSame(
            ['R-CAL-42', 'R-CAL-43', 'R-QS-32'],
            RequirementIds::excusedIn($markdown),
        );
    }

    /**
     * **A document without the notice excuses nothing.**
     *
     * @param string $markdown a document with no such section
     */
    #[DataProvider('documentsWithoutTheNotice')]
    public function testADocumentWithoutTheNoticeExcusesNothing(string $markdown): void
    {
        self::assertSame([], RequirementIds::excusedIn($markdown));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function documentsWithoutTheNotice(): iterable
    {
        yield 'no headings at all' => ['| R-DAV-01 | Etwas. |'];
        yield 'another section' => ["## Geltungsbereich\n\n`R-QS-32` hier.\n"];
        yield 'the heading inside a longer one' => ["### Kennungen außerhalb dieser Fassung\n\n`R-QS-32`\n"];
        yield 'nothing at all' => [''];
    }

    /**
     * **Every identifier in a text is cited, wherever it stands.**
     */
    public function testEveryIdentifierInATextIsCited(): void
    {
        $php = <<<'PHP'
            /**
             * Does a thing (RFC 3744 §8.1, R-ACL-09).
             *
             * R-DAV-01 asks for it, and so does R-DAV-01 again.
             */
            PHP;

        self::assertSame(
            ['R-ACL-09', 'R-DAV-01'],
            RequirementIds::citedIn($php),
        );
    }

    /**
     * **What is not an identifier is not cited.**
     *
     * @param string $text something that looks close enough to matter
     */
    #[DataProvider('textsWithoutIdentifiers')]
    public function testWhatIsNotAnIdentifierIsNotCited(string $text): void
    {
        self::assertSame([], RequirementIds::citedIn($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsWithoutIdentifiers(): iterable
    {
        yield 'a lower-case prefix' => ['r-dav-01'];
        yield 'no number' => ['R-DAV-'];
        yield 'no prefix' => ['R--01'];
        yield 'a digit in the prefix' => ['R-DAV2-01'];
        yield 'glued to a longer word' => ['FOR-DAV-01S'];
        yield 'nothing at all' => [''];
    }

    /**
     * **A matched line is a citation at a place.**
     *
     * The gate asks `git grep` rather than walking directories itself,
     * because the identifiers in this tree are not where an extension list
     * would look: besides PHP and Markdown they sit in `.gitattributes`, in
     * `.githooks/pre-commit`, in a shell script and in `phpunit.xml.dist`. A
     * hand-written list of extensions would have missed four files on the
     * day it was written, which is the same drifting-list fault this gate
     * exists to catch.
     *
     * So what is parsed here is `path:line:contents`, and the place is kept
     * because a message that names only the identifier leaves the reader to
     * find it.
     */
    public function testAMatchedLineIsACitationAtItsPlace(): void
    {
        self::assertSame(
            ['R-DAV-01' => ['src/Thing.php:12']],
            RequirementIds::citationsIn("src/Thing.php:12: * Holds R-DAV-01.\n"),
        );
    }

    /**
     * **Two identifiers on one line are two citations at the same place.**
     */
    public function testTwoIdentifiersOnOneLineBothKeepThatPlace(): void
    {
        self::assertSame(
            [
                'R-DAV-01' => ['src/Thing.php:12'],
                'R-DAV-02' => ['src/Thing.php:12'],
            ],
            RequirementIds::citationsIn("src/Thing.php:12: R-DAV-01 and R-DAV-02.\n"),
        );
    }

    /**
     * **The same identifier in two files keeps both places, in order.**
     */
    public function testTheSameIdentifierKeepsEveryPlaceItStandsIn(): void
    {
        $output = "src/Thing.php:12: R-DAV-01\ntests/ThingTest.php:40: R-DAV-01\n";

        self::assertSame(
            ['R-DAV-01' => ['src/Thing.php:12', 'tests/ThingTest.php:40']],
            RequirementIds::citationsIn($output),
        );
    }

    /**
     * **Twice on one line is one place, not two.**
     *
     * A sentence that names an identifier at both ends is one citation to
     * answer, and counting it twice would make the message argue with
     * itself about how much work is left.
     */
    public function testTwiceOnOneLineIsNamedOnce(): void
    {
        self::assertSame(
            ['R-DAV-01' => ['src/Thing.php:12']],
            RequirementIds::citationsIn("src/Thing.php:12: R-DAV-01 supersedes R-DAV-01.\n"),
        );
    }

    /**
     * **A colon in the matched line does not move the place.**
     *
     * The contents are whatever stood in the file, colons and all, so the
     * split takes the first two fields and leaves the rest alone. A
     * three-way split without a limit would read `12` as the line and the
     * first word of a DocBlock as part of it.
     */
    public function testAColonInTheContentsLeavesThePlaceAlone(): void
    {
        self::assertSame(
            ['R-DAV-01' => ['docs/notes.md:7']],
            RequirementIds::citationsIn("docs/notes.md:7:note: see R-DAV-01: it holds.\n"),
        );
    }

    /**
     * **A line that is not a place is stepped over.**
     *
     * `git grep` is asked with `-I`, so a binary file is passed over rather
     * than announced — but the announcement is what it writes without that
     * flag, and it carries no place. Neither does a blank trailing line,
     * which every output ends with.
     *
     * @param string $line what stood in the output
     */
    #[DataProvider('linesThatNameNoPlace')]
    public function testALineThatNamesNoPlaceIsSteppedOver(string $line): void
    {
        self::assertSame([], RequirementIds::citationsIn($line));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linesThatNameNoPlace(): iterable
    {
        yield 'nothing at all' => [''];
        yield 'a blank line' => ["\n"];
        yield 'an announced binary file' => ["Binary file docs/rfc/rfc4791.pdf matches\n"];
        yield 'a path with no line number' => ["src/Thing.php: R-DAV-01\n"];
        yield 'a line number that is no number' => ["src/Thing.php:twelve: R-DAV-01\n"];
        yield 'a place with no identifier' => ["src/Thing.php:12: nothing here\n"];
    }

    /**
     * **A carriage return on the end of a line changes nothing.**
     *
     * It lands in the contents, which are searched for a shape rather than
     * compared with anything, and the place is built from the two fields
     * before it. So nothing is trimmed: a mutation run showed an `rtrim()`
     * here to be dead, because a line short enough for the carriage return
     * to reach the line-number field has fewer than three fields and is
     * dropped before that.
     */
    public function testACarriageReturnOnTheEndChangesNothing(): void
    {
        self::assertSame(
            ['R-DAV-01' => ['src/Thing.php:12']],
            RequirementIds::citationsIn("src/Thing.php:12: R-DAV-01\r\n"),
        );
    }

    /**
     * **A piece of a path is not a line number.**
     *
     * Git writes `path:line:contents`, so a path that itself holds a colon
     * puts a piece of the path where the line number belongs — and on Linux
     * such a name is legal. The second field therefore has to be digits from
     * its first character to its last: a path piece can start with digits
     * (`12log`) as readily as it can end with them (`log2`), and a reading
     * anchored at only one end takes one of those for a line. A mutation run
     * found both halves escaping.
     *
     * @param string $line what git wrote
     */
    #[DataProvider('linesWhoseSecondFieldIsNoLineNumber')]
    public function testAPieceOfAPathIsNotALineNumber(string $line): void
    {
        self::assertSame([], RequirementIds::citationsIn($line));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linesWhoseSecondFieldIsNoLineNumber(): iterable
    {
        yield 'a field ending in digits' => ["src/odd:log2:R-DAV-01\n"];
        yield 'a field starting with digits' => ["src/odd:12log:R-DAV-01\n"];
    }

    /**
     * **A stray line does not end the reading.**
     *
     * The usable line comes **after** the unusable one on purpose. With a
     * `break` where the step-over stands, everything below the first stray
     * line is dropped — and a case whose stray line came last would agree
     * with both readings.
     */
    public function testAStrayLineDoesNotStopTheRest(): void
    {
        $output = "Binary file docs/rfc/rfc4791.pdf matches\nsrc/Thing.php:12: R-DAV-01\n";

        self::assertSame(
            ['R-DAV-01' => ['src/Thing.php:12']],
            RequirementIds::citationsIn($output),
        );
    }

    /**
     * **A document with CRLF line endings is read the same way.**
     *
     * The heading of the notice section is matched whole, so a carriage
     * return left on the end of it makes a different string, the section is
     * never entered, and every identifier it excuses goes unresolved. A
     * mutation run found this: taking the `rtrim()` out changed nothing any
     * case could see.
     */
    public function testTheNoticeSectionIsFoundWithCrlfLineEndings(): void
    {
        $markdown = "# Anforderungen\r\n\r\n"
            . RequirementIds::EXCUSED_UNDER . "\r\n\r\n"
            . "`R-CAL-42` wird woanders geführt.\r\n\r\n"
            . "---\r\n";

        self::assertSame(['R-CAL-42'], RequirementIds::excusedIn($markdown));
    }

    /**
     * **The shipped document explains the identifier it withdrew.**
     *
     * The cases above prove the reading. This one is asked of the real
     * document, because the notice section is the whole reason this can be
     * green without writing requirement texts nobody can verify — and when
     * first written, it was not there.
     */
    public function testTheShippedDocumentExplainsTheWithdrawnIdentifier(): void
    {
        $root = __DIR__ . '/../../../';
        $spec = (string) file_get_contents($root . RequirementIds::SPEC);

        $resolvable = array_merge(
            RequirementIds::definedIn($spec),
            RequirementIds::excusedIn($spec),
        );

        self::assertNotSame([], $resolvable, 'the document resolves something');
        self::assertContains('R-QS-32', $resolvable, 'the withdrawn one is explained');
    }
}
