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

namespace DavServices\Tests\Gates;

use Announced;

/**
 * Counter-tests for `bin/check-rfc-matrix.php`.
 *
 * > R-CODE-12: davServices MUSS RFC 4918 vollständig und nachweisbar
 * > einhalten. Die RFC-Konformitätsmatrix (R-REL-03) MUSS je Abschnitt von
 * > RFC 4918, 3744, 4791 und 6352 den Umsetzungsstand und den zugehörigen
 * > Test benennen.
 *
 * The gate asks four questions of one table, and three of them can only go
 * wrong in the tree: a section with no row, a row for a section the memo
 * does not have, a row that claims something is kept and names no case, and
 * a row that names a case somebody has since renamed. Each of those is a
 * table that reads complete and is not.
 *
 * ## Why the memo numbers are read out of the gate
 *
 * `COVERED` is the gate's own promise and lives nowhere else — not in a
 * document, not in `bin/lib`. A fixture that repeated the thirteen numbers
 * would go red on the day a fourteenth memo is added, which is the one day
 * these cases have to stay trustworthy: a counter-test that fails for a
 * reason of its own teaches the next reader to skip it. So the list is read
 * where it is written, and the tree is built from it.
 */
final class RfcMatrixTest extends GateTestCase
{
    /**
     * The one row of a memo that is kept, and the case it rests on.
     */
    private const KEPT = "| 1 | What it asks | ✔ | Where it lives | `ThingTest` |\n";

    /**
     * Where the matrix lives, as the gate reaches it.
     */
    private const MATRIX = 'docs/rfc-compliance.md';

    protected function gate(): string
    {
        return 'check-rfc-matrix.php';
    }

    /**
     * **A section with no row is refused.**
     *
     * The gap R-CODE-12 is about: the memo has a §2 and the table speaks
     * only for §1, which reads as a statement about the memo and is one
     * about half of it.
     */
    public function testASectionWithNoRowIsRefused(): void
    {
        $answer = $this->ranOver(self::files(lists: ['4918' => "1\n2\n"]));

        self::assertRefused($answer, 'RFC 4918 §2 has no row in the matrix');
    }

    /**
     * **A row for a section the memo has not is refused.**
     *
     * The typo nobody would ever notice, because nothing else in the
     * repository reads these numbers.
     */
    public function testARowForASectionTheMemoHasNotIsRefused(): void
    {
        $answer = $this->ranOver(self::files(rows: [
            '4918' => self::KEPT . "| 9 | Invented | ✔ | Nowhere | `ThingTest` |\n",
        ]));

        self::assertRefused($answer, 'RFC 4918 has no §9, and the matrix has a row for it');
    }

    /**
     * **One section with two rows is refused.**
     *
     * Two rows about one section are two answers, and a reader who finds the
     * first stops looking.
     */
    public function testASectionWithTwoRowsIsRefused(): void
    {
        $answer = $this->ranOver(self::files(rows: ['4918' => self::KEPT . self::KEPT]));

        self::assertRefused($answer, 'RFC 4918 §1 has 2 rows in the matrix');
    }

    /**
     * **A row that is kept and names no case is refused.**
     *
     * Naming the test is the second half of the requirement — "den
     * zugehörigen Test benennen" — and a ✔ with an empty last cell is the
     * half that is easiest to leave out.
     */
    public function testARowThatIsKeptAndNamesNoCaseIsRefused(): void
    {
        $answer = $this->ranOver(self::files(rows: [
            '4918' => "| 1 | What it asks | ✔ | Where it lives |  |\n",
        ]));

        self::assertRefused($answer, 'RFC 4918 §1 is kept and names no case');
    }

    /**
     * **A row naming a case that is gone is refused.**
     *
     * The one of the four that time causes rather than haste: the row was
     * true when it was written and the case has been renamed since.
     */
    public function testARowNamingACaseThatIsGoneIsRefused(): void
    {
        $answer = $this->ranOver(self::files(rows: [
            '4918' => "| 1 | What it asks | ✔ | Where it lives | `RenamedTest` |\n",
        ]));

        self::assertRefused($answer, 'RFC 4918 §1 names "RenamedTest", and there is no such case');
    }

    /**
     * **A memo with no section list is refused, and told what to run.**
     */
    public function testAMemoWithNoSectionListIsRefused(): void
    {
        $answer = $this->ranOver(self::files(lists: ['6578' => null]));

        self::assertRefused($answer, 'no section list; run php bin/build-rfc-sections.php 6578');
    }

    /**
     * **A memo with no heading in the matrix is refused.**
     *
     * Adding a number to `COVERED` is what makes the gate red until the rows
     * are written, which the gate's own DocBlock calls deliberate: a promise
     * that went green on its own would be none.
     */
    public function testAMemoWithNoBlockInTheMatrixIsRefused(): void
    {
        $answer = $this->ranOver(self::files(rows: ['6578' => null]));

        self::assertRefused($answer, 'the matrix has no "## RFC 6578" section');
    }

    /**
     * **An open row in a memo whose class goes out is refused.**
     *
     * RFC 4791 §5.1 says a `calendar-access` in the `DAV` header "MUST
     * indicate that the server supports all MUST level requirements
     * specified in this document". A ⚠ row under that heading makes the
     * header a false statement, and the header is the half a reader of the
     * matrix never sees.
     */
    public function testAnOpenRowInAnAnnouncedMemoIsRefused(): void
    {
        $answer = $this->ranOver(self::files(rows: [
            '4791' => "| 1 | What it asks | ⚠ | Where it lives | `ThingTest` |\n",
        ]));

        self::assertRefused($answer, 'RFC 4791 §1 is open, and this library announces "calendar-access"');
    }

    /**
     * **A class the table does not know is refused.**
     *
     * The classes are read out of `src/` rather than listed, so an
     * announcement written beside the others goes out whether or not
     * anybody decided which memo it speaks for.
     */
    public function testAClassTheTableDoesNotKnowIsRefused(): void
    {
        $files = self::files();
        $files['src/davservices/Dav/Server.php'] = self::announcing(['calendar-access', 'calendar-proxy']);

        self::assertRefused(
            $this->ranOver($files),
            'src announces "calendar-proxy", and the table of compliance classes does not know it',
        );
    }

    /**
     * **A class the table knows and nothing announces is refused.**
     *
     * The other direction, and the one that keeps the third check worth
     * having: a table entry nothing sends would hold a memo to a promise
     * this server never made, and every ⚠ under it would be refused for a
     * reason that is not true.
     */
    public function testAClassNothingAnnouncesIsRefused(): void
    {
        $files = self::files();
        $files['src/davservices/Dav/Server.php'] = self::announcing(['calendar-access']);

        self::assertRefused(
            $this->ranOver($files),
            'the table of compliance classes names "access-control", and nothing in src announces it',
        );
    }

    /**
     * **A matrix that is not there is refused, and said so.**
     */
    public function testAMissingMatrixIsRefused(): void
    {
        $files = self::files();
        unset($files[self::MATRIX]);

        self::assertRefused($this->ranOver($files), 'docs/rfc-compliance.md cannot be read');
    }

    /**
     * **A matrix that answers for every memo is accepted.**
     */
    public function testACompleteMatrixIsAccepted(): void
    {
        self::assertAccepted($this->ranOver(self::files()));
    }

    /**
     * **An open row in a memo no class speaks for is accepted.**
     *
     * Nothing is claimed where nothing can be seen. RFC 5545 is the format,
     * not a protocol a compliance class promises, so a ⚠ there says what it
     * says and belies no header — and a gate that refused it would be
     * demanding a thing no requirement asks for.
     */
    public function testAnOpenRowInAMemoNoClassSpeaksForIsAccepted(): void
    {
        $answer = $this->ranOver(self::files(rows: [
            '5545' => "| 1 | What it asks | ⚠ | Where it lives |  |\n",
        ]));

        self::assertAccepted($answer);
    }

    /**
     * A tree the gate accepts, with the named memos changed.
     *
     * A `null` row block leaves the memo out of the matrix altogether, and a
     * `null` list leaves its section list unwritten — the two shapes a memo
     * can be missing in.
     *
     * **The keys are written as text and are integers.** PHP turns a key that
     * reads as a number into one, however it was written — the same thing the
     * gate's own `COVERED` carries a comment about. They are compared and
     * printed as text here, never counted with.
     *
     * @param array<int|string, string|null> $rows per memo: what stands under its heading
     * @param array<int|string, string|null> $lists per memo: what its section list holds
     *
     * @return array<string, string>
     */
    private static function files(array $rows = [], array $lists = []): array
    {
        $files = [
            'src/davservices/Dav/Server.php' => self::announcing(array_keys(Announced::BY_MEMO)),
            'tests/unit/ThingTest.php' => "<?php\n",
        ];

        $matrix = "# RFC conformance\n";

        foreach (self::memos() as $rfc) {
            $list = array_key_exists($rfc, $lists) ? $lists[$rfc] : "# one section\n1\n";

            if ($list !== null) {
                $files['docs/rfc-sections/rfc' . $rfc . '.txt'] = $list;
            }

            $block = array_key_exists($rfc, $rows) ? $rows[$rfc] : self::KEPT;

            if ($block !== null) {
                $matrix .= "\n## RFC " . $rfc . " — a memo\n\n"
                    . "| § | What it asks | State | Where | Case |\n"
                    . "|---|---|---|---|---|\n"
                    . $block;
            }
        }

        $files[self::MATRIX] = $matrix;

        return $files;
    }

    /**
     * The memos the gate speaks for, read where the gate keeps them.
     *
     * @return list<string>
     */
    private static function memos(): array
    {
        $source = (string) file_get_contents(self::repository() . '/bin/check-rfc-matrix.php');

        self::assertSame(1, preg_match('/const COVERED = \[(.*?)\];/s', $source, $held), 'COVERED has moved');

        preg_match_all("/'(\\d+)' =>/", $held[1] ?? '', $numbers);

        self::assertNotEmpty($numbers[1], 'COVERED names no memo');

        return $numbers[1];
    }

    /**
     * A source file that announces these compliance classes.
     *
     * @param list<int|string> $classes
     */
    private static function announcing(array $classes): string
    {
        return "<?php\n\nnamespace DavServices\\Dav;\n\nfinal class Server\n{\n"
            . "    public function boot(Server \$server): void\n    {\n"
            . "        \$server->addCompliance('" . implode("', '", $classes) . "');\n"
            . "    }\n}\n";
    }
}
