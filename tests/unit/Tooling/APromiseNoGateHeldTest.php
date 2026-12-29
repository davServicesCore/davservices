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

use Announced;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../bin/lib/Announced.php';

/**
 * Test list for the promise a compliance class makes. P3-45.
 *
 * **A field in the `DAV` header is a claim about a whole memo**, and until
 * this chunk the only thing holding that claim was prose and the care of
 * whoever wrote the next row. RFC 4791 §5.1 says it plainly:
 *
 * > A value of "calendar-access" in the DAV response header MUST indicate that
 * > the server supports all MUST level requirements specified in this
 * > document.
 *
 * RFC 3744 §7.2 and RFC 6352 §6.1 write it word for word of `access-control`
 * and `addressbook`, with "and REQUIRED features" added, and RFC 4918 §18.3
 * says it of the numbered classes in its own words ("all the requirements in
 * this specification", or all but locking where class `2` is withheld). Four
 * memos, one sentence:
 * **the token and the matrix are one claim in two places**, so a row that
 * went back to ⚠ in a memo whose class goes out would make the header a false
 * statement.
 *
 * ## What the gate holds
 *
 * Three things, and the first two are what make the third worth having:
 *
 * * every compliance class this library announces is one the table knows,
 *   so a new announcement cannot slip in unregistered;
 * * every class the table names is one the library announces, so the table
 *   cannot claim a memo this server says nothing about;
 * * and a memo whose class goes out carries no ⚠ row.
 *
 * 📌 **The scan reads the source rather than a list.** A table of classes kept
 * beside the code is a second thing to forget, which is the reading
 * {@see \RfcSections} already rests on for the sections of a memo.
 *
 * 📌 **An argument this scan cannot read is handed back as it stands**, so it
 * fails the first of the three checks rather than passing silently. A gate
 * that quietly ignored `addCompliance($whatever)` would be a gate that says
 * "no class is announced" the moment somebody writes one differently.
 *
 * 📌 **Where the memo is not one the matrix speaks for, nothing is checked**
 * and nothing is claimed: `extended-mkcol` is RFC 5689's and
 * `calendarserver-sharing` is no memo's at all. The gate says what it can
 * see, which is the standard the matrix itself is held to.
 */
#[CoversClass(Announced::class)]
final class APromiseNoGateHeldTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/davservices-announced-' . bin2hex(random_bytes(8));

        if (!mkdir($root)) {
            self::fail(sprintf('The test could not make "%s".', $root));
        }

        $this->root = $root;
    }

    protected function tearDown(): void
    {
        $entries = glob($this->root . '/*');

        foreach ($entries === false ? [] : $entries as $entry) {
            unlink($entry);
        }

        rmdir($this->root);
    }

    /**
     * **Every class this library announces is one the table knows.** Without
     * this the table would be a list of what somebody remembered, and the
     * check below would pass by being asked about nothing.
     */
    public function testEveryClassTheLibraryAnnouncesIsOneTheTableKnows(): void
    {
        $unregistered = array_diff(
            Announced::namedIn(__DIR__ . '/../../../src'),
            array_keys(Announced::BY_MEMO),
        );

        self::assertSame([], array_values($unregistered));
    }

    /**
     * **And every class the table names is one the library announces**, so a
     * memo cannot be held to a promise this server never made.
     */
    public function testEveryClassTheTableNamesIsOneTheLibraryAnnounces(): void
    {
        $unsaid = array_diff(
            array_keys(Announced::BY_MEMO),
            Announced::namedIn(__DIR__ . '/../../../src'),
        );

        self::assertSame([], array_values($unsaid));
    }

    /**
     * **The nine, by name**, which is the list the two checks above compare
     * against each other — the numbered classes of RFC 4918, the four feature
     * tokens of the memos this matrix speaks for, RFC 5689's and the sharing
     * protocol's.
     */
    public function testTheClassesItFindsAreTheNineThisServerSends(): void
    {
        self::assertSame(
            [
                '1',
                '2',
                '3',
                'access-control',
                'addressbook',
                'calendar-access',
                'calendar-auto-schedule',
                'calendarserver-sharing',
                'extended-mkcol',
            ],
            Announced::namedIn(__DIR__ . '/../../../src'),
        );
    }

    /**
     * **A memo whose class goes out and a row that is open**: the message
     * names the section and the class, because the two together are what
     * makes the header untrue.
     */
    public function testAMemoWhoseClassGoesOutMayNotCarryAnOpenRow(): void
    {
        self::assertSame(
            ['RFC 4791 §9.6.5 is open, and this library announces "calendar-access"'],
            Announced::promiseBroken(
                '4791',
                [['9.6.4', '✔', ['AnyTest']], ['9.6.5', '⚠', []]],
                ['calendar-access'],
            ),
        );
    }

    /**
     * **Every open row of such a memo is named**, not the first of them: a
     * gate that stopped at one would have the next push report a second
     * failure nobody had seen coming.
     */
    public function testEveryOpenRowOfSuchAMemoIsNamed(): void
    {
        self::assertCount(
            2,
            Announced::promiseBroken(
                '4791',
                [['5.1', '⚠', []], ['9.6.4', '✔', ['AnyTest']], ['9.6.5', '⚠', []]],
                ['calendar-access'],
            ),
        );
    }

    /**
     * **And the message names every class that memo's row would belie.** RFC
     * 4918 has three — `1`, `2` and `3` — and a reader of the failure should
     * not have to look up which of them the section belongs to.
     */
    public function testTheMessageNamesEveryClassOfThatMemo(): void
    {
        $broken = Announced::promiseBroken('4918', [['10.4', '⚠', []]], ['1', '2', '3']);

        self::assertCount(1, $broken);
        self::assertStringContainsString('"1", "2", "3"', $broken[0] ?? '');
    }

    /**
     * **A memo whose rows are all kept breaks nothing**, which is the state
     * this repository is in and the reason the gate is green.
     */
    public function testAMemoWithNoOpenRowBreaksNothing(): void
    {
        self::assertSame(
            [],
            Announced::promiseBroken('4791', [['5.1', '✔', ['AnyTest']]], ['calendar-access']),
        );
    }

    /**
     * **And a memo whose class this server does not send is not held to it.**
     * Two ways that happens, and the gate must be silent for both: a class
     * the table knows and nothing announces, and a memo the table has no
     * class for at all.
     *
     * @param list<string> $announced
     */
    #[DataProvider('memosNotHeldToIt')]
    public function testAMemoThisServerAnnouncesNothingForIsNotHeldToIt(string $rfc, array $announced): void
    {
        self::assertSame([], Announced::promiseBroken($rfc, [['1', '⚠', []]], $announced));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function memosNotHeldToIt(): iterable
    {
        yield 'a class nothing announces' => ['4791', ['addressbook']];
        yield 'a memo with no class of its own' => ['9110', ['calendar-access']];
    }

    /**
     * **The scan reads what a plugin hands the event**, in every shape the
     * source uses: a literal, several literals in one call, and the constant
     * a plugin keeps for its own class.
     *
     * @param list<string> $expected
     */
    #[DataProvider('shapesTheSourceUses')]
    public function testItReadsTheClassesOutOfTheSource(string $source, array $expected): void
    {
        file_put_contents($this->root . '/Plugin.php', $source);

        self::assertSame($expected, Announced::namedIn($this->root));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function shapesTheSourceUses(): iterable
    {
        yield 'one literal' => ["<?php\n\$event->addCompliance('access-control');\n", ['access-control']];
        yield 'several in one call' => ["<?php\n\$event->addCompliance('1', '3');\n", ['1', '3']];
        yield 'the constant of the file' => [
            "<?php\npublic const COMPLIANCE = 'addressbook';\n\$event->addCompliance(self::COMPLIANCE);\n",
            ['addressbook'],
        ];
        yield 'a class named twice' => [
            "<?php\n\$event->addCompliance('2');\n\$event->addCompliance('2');\n",
            ['2'],
        ];
        yield 'nothing of the kind' => ["<?php\n\$event->allowMethod('REPORT');\n", []];
        yield 'a call that hands nothing over' => ["<?php\n\$event->addCompliance();\n", []];
    }

    /**
     * **An argument it cannot read comes back as it stands**, so that the
     * first of the three checks fails on it. A `self::COMPLIANCE` in a file
     * that keeps no such constant is the same case: the text is handed over
     * rather than guessed at.
     *
     * **And a shape that merely begins or ends like one it can read is one it
     * cannot.** A literal with something after it, a constant with something
     * after it, and a constant chosen between two — each of the three would
     * be half-read by a scan that looked for its shape anywhere in the
     * argument rather than over the whole of it, and half-read is the one
     * answer worse than none: it would name a class the header never carries.
     */
    #[DataProvider('argumentsItCannotRead')]
    public function testAnArgumentItCannotReadIsHandedBackAsItStands(string $source, string $expected): void
    {
        file_put_contents($this->root . '/Plugin.php', $source);

        self::assertSame([$expected], Announced::namedIn($this->root));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function argumentsItCannotRead(): iterable
    {
        yield 'a variable' => ["<?php\n\$event->addCompliance(\$whatever);\n", '$whatever'];
        yield 'another class\'s constant' => [
            "<?php\n\$event->addCompliance(CalDav::COMPLIANCE);\n",
            'CalDav::COMPLIANCE',
        ];
        yield 'a constant the file has not' => [
            "<?php\n\$event->addCompliance(self::COMPLIANCE);\n",
            'self::COMPLIANCE',
        ];
        yield 'a literal with something after it' => [
            "<?php\n\$event->addCompliance('cal' . \$rest);\n",
            "'cal' . \$rest",
        ];
        yield 'a constant with something after it' => [
            "<?php\npublic const COMPLIANCE = 'addressbook';\n\$event->addCompliance(self::COMPLIANCE . 'x');\n",
            "self::COMPLIANCE . 'x'",
        ];
        yield 'a constant chosen between two' => [
            "<?php\npublic const COMPLIANCE = 'addressbook';\n"
                . "\$event->addCompliance(\$shared ? self::SHARED : self::COMPLIANCE);\n",
            '$shared ? self::SHARED : self::COMPLIANCE',
        ];
    }

    /**
     * **The declaration of the method is no announcement.** `addCompliance()`
     * is declared once, with a variadic parameter, and a scan that read that
     * line would report `string ...$classes` as a compliance class on every
     * run.
     */
    public function testTheDeclarationOfTheMethodIsNoAnnouncement(): void
    {
        file_put_contents(
            $this->root . '/Event.php',
            "<?php\npublic function addCompliance(string ...\$classes): void\n{\n}\n",
        );

        self::assertSame([], Announced::namedIn($this->root));
    }

    /**
     * **And a directory that is not there names nothing**, which is
     * {@see \Scanner::phpFiles()}'s answer and not this class's to invent.
     */
    public function testADirectoryThatIsNotThereNamesNothing(): void
    {
        self::assertSame([], Announced::namedIn($this->root . '/nowhere'));
    }
}
