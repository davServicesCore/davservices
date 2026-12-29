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

namespace DavServices\Tests\Unit\VObject;

use DavServices\VObject\Component;
use DavServices\VObject\Finding;
use DavServices\VObject\Mode;
use DavServices\VObject\ParseError;
use DavServices\VObject\Reader;
use DavServices\VObject\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a parameter on `BEGIN` or `END`. P3-47.
 *
 * **Both specifications write the delimiters with no room for a parameter.**
 * RFC 6350 §6.1.1 says it in a line of its own:
 *
 *     BEGIN-param = 0" "  ; no parameter allowed
 *     BEGIN-value = "VCARD"
 *
 * and §6.1.2 the same for `END`. RFC 5545 §3.4 says it by writing the
 * delimiters out whole — `icalobject = "BEGIN" ":" "VCALENDAR" CRLF` — with
 * no `*(";" param)` between the name and the colon, which is what every
 * other content line of that grammar has. So `BEGIN;X-A=1:VCARD` is no vCard
 * and `BEGIN;X-A=1:VCALENDAR` no iCalendar object.
 *
 * **This was the one rule of the two specifications this library read past**,
 * and both {@see Reader} and {@see \DavServices\VObject\Validator} said so in
 * their own words: the reader turns `BEGIN` and `END` into structure, so by
 * the time a validator sees an object the parameters are gone with them.
 * **Measured on `52aca6e`** and written down at RFC 6350 §6.1.1 and §6.1.2 of
 * the conformance matrix: a card whose `BEGIN` carried a parameter went into
 * the store without a word. The place to ask is here, where the line is still
 * a line.
 *
 * ## Which mode does what
 *
 * 📌 **Strict refuses**, because an ill-formed object is what a `ParseError`
 * is for, and because the protocol layer above turns one into the precondition
 * its own memo names — `CARDDAV:valid-address-data` (RFC 6352 §6.3.2.1) or
 * `CALDAV:valid-calendar-data` (RFC 4791 §5.3.2.1).
 *
 * 📌 **Lenient repairs it**, and that is the test {@see Mode} sets: a repair
 * is for what has a single right answer. The grammar allows no parameter
 * there at all, so there is exactly one object this line could have meant,
 * and nothing else about it is in doubt. The parameter is dropped and the
 * drop is recorded, like every other repair — none happens quietly.
 *
 * 📌 **A group is not a parameter.** RFC 6350 §3.3 writes `[group "."]` into
 * every content line, its two delimiters included, and only the parameters
 * are forbidden. `work.BEGIN:VCARD` is therefore read as it always was.
 */
#[CoversClass(Reader::class)]
final class AParameterTheReaderForgotTest extends TestCase
{
    private const CARD = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nEND:VCARD\r\n";

    /**
     * **The delimiter of either specification, with a parameter on it**, is
     * refused where nothing was asked before.
     */
    #[DataProvider('delimitersCarryingAParameter')]
    public function testADelimiterWithAParameterIsNoObject(string $stream, string $says): void
    {
        $this->expectException(ParseError::class);
        $this->expectExceptionMessage($says);

        iterator_to_array((new Reader($stream))->objects());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function delimitersCarryingAParameter(): iterable
    {
        yield 'a card' => [
            "BEGIN;X-A=1:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nEND:VCARD\r\n",
            'BEGIN takes no parameters',
        ];
        yield 'a calendar' => [
            "BEGIN;X-A=1:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//y//EN\r\nEND:VCALENDAR\r\n",
            'BEGIN takes no parameters',
        ];
        yield 'a component inside one' => [
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//y//EN\r\n"
                . "BEGIN;X-A=1:VEVENT\r\nUID:a\r\nDTSTAMP:20261229T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
            'BEGIN takes no parameters',
        ];
        yield 'the end of a card' => [
            "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nEND;X-A=1:VCARD\r\n",
            'END takes no parameters',
        ];
        yield 'the end of a component inside one' => [
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//y//EN\r\n"
                . "BEGIN:VEVENT\r\nUID:a\r\nDTSTAMP:20261229T100000Z\r\nEND;X-A=1:VEVENT\r\nEND:VCALENDAR\r\n",
            'END takes no parameters',
        ];
    }

    /**
     * **The message names the parameter it refused**, because somebody
     * repairing a file by hand needs to find it.
     */
    public function testTheRefusalNamesTheParameter(): void
    {
        $this->expectExceptionMessage('X-A');

        iterator_to_array((new Reader("BEGIN;X-A=1:VCARD\r\nFN:Jane\r\nEND:VCARD\r\n"))->objects());
    }

    /**
     * **And a delimiter with no parameter is read as it always was**, which
     * is the half of the guard that says what it does not reach.
     */
    #[DataProvider('delimitersWithNothingOnThem')]
    public function testADelimiterWithNoParameterIsReadAsBefore(string $stream, string $name): void
    {
        $objects = iterator_to_array((new Reader($stream))->objects());

        self::assertCount(1, $objects);
        self::assertSame($name, ($objects[0] ?? null)?->name());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function delimitersWithNothingOnThem(): iterable
    {
        yield 'a card' => [self::CARD, 'VCARD'];
        yield 'a group on the delimiter, which is no parameter' => [
            "work.BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nwork.END:VCARD\r\n",
            'VCARD',
        ];
        yield 'a calendar' => [
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//y//EN\r\nEND:VCALENDAR\r\n",
            'VCALENDAR',
        ];
    }

    /**
     * **A parameter anywhere else is nobody's business here**: the guard is
     * about the two names that become structure, and `FN;LANGUAGE=en:Jane`
     * keeps every parameter it arrived with.
     */
    public function testAParameterOnAnOrdinaryPropertyIsUntouched(): void
    {
        $objects = iterator_to_array(
            (new Reader("BEGIN:VCARD\r\nVERSION:4.0\r\nFN;LANGUAGE=en:Jane\r\nEND:VCARD\r\n"))->objects(),
        );

        self::assertSame(['en'], ($objects[0] ?? null)?->property('FN')?->parameter('LANGUAGE')?->values());
    }

    /**
     * **Lenient reads the object and says what it dropped.** The grammar
     * leaves one reading, so there is one object to hand back — and the
     * parameter that was not allowed is on the list of repairs rather than
     * gone without trace.
     */
    #[DataProvider('delimitersCarryingAParameterLeniently')]
    public function testLenientDropsTheParameterAndSaysSo(string $stream, string $where, string $message): void
    {
        $reader = new Reader($stream, Mode::Lenient);
        $objects = iterator_to_array($reader->objects());
        $repairs = $reader->repairs();
        $first = $repairs[0] ?? null;

        self::assertCount(1, $objects);
        self::assertSame('VCARD', ($objects[0] ?? null)?->name());
        self::assertCount(1, $repairs);
        self::assertInstanceOf(Finding::class, $first);
        self::assertSame(Severity::Repair, $first->severity());
        self::assertSame($where, $first->where());
        self::assertSame($message, $first->message());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function delimitersCarryingAParameterLeniently(): iterable
    {
        yield 'on the beginning' => [
            "BEGIN;X-A=1:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nEND:VCARD\r\n",
            'VCARD/BEGIN',
            'BEGIN takes no parameters, and what it carried — "X-A" — is left out.',
        ];
        yield 'on the end' => [
            "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nEND;X-A=1:VCARD\r\n",
            'VCARD/END',
            'END takes no parameters, and what it carried — "X-A" — is left out.',
        ];
        yield 'on the beginning of a component inside one' => [
            "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nBEGIN;X-A=1:X-INNER\r\nEND:X-INNER\r\nEND:VCARD\r\n",
            'VCARD/X-INNER/BEGIN',
            'BEGIN takes no parameters, and what it carried — "X-A" — is left out.',
        ];
        yield 'on the end of a component inside one' => [
            "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane\r\nBEGIN:X-INNER\r\nEND;X-A=1:X-INNER\r\nEND:VCARD\r\n",
            'VCARD/X-INNER/END',
            'END takes no parameters, and what it carried — "X-A" — is left out.',
        ];
    }

    /**
     * **Every parameter of the line is named, not the first of them**, so
     * that a repair report is a list of what went and not a sample of it.
     */
    public function testEveryParameterOfTheLineIsNamed(): void
    {
        $reader = new Reader("BEGIN;X-A=1;X-B=2:VCARD\r\nFN:Jane\r\nEND:VCARD\r\n", Mode::Lenient);

        iterator_to_array($reader->objects());

        $first = $reader->repairs()[0] ?? null;

        self::assertInstanceOf(Finding::class, $first);
        self::assertSame(
            'BEGIN takes no parameters, and what it carried — "X-A", "X-B" — is left out.',
            $first->message(),
        );
    }

    /**
     * **A line that is dropped whole is not reported twice.** An `END` that
     * closes nothing is left out as it stands — the parameter goes with
     * the line, not instead of it — so the reader says the larger thing
     * and says it once. The same holds for an `END` naming a component that
     * is open nowhere.
     *
     * @param list<string> $said What the reader should have recorded, in order
     */
    #[DataProvider('linesThatGoWholeAnyway')]
    public function testAParameterOnALineThatIsDroppedWholeIsNotSaidTwice(string $stream, array $said): void
    {
        $reader = new Reader($stream, Mode::Lenient);

        iterator_to_array($reader->objects());

        self::assertSame($said, array_map(
            static fn (Finding $finding): string => $finding->message(),
            $reader->repairs(),
        ));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function linesThatGoWholeAnyway(): iterable
    {
        yield 'an END with nothing open at all' => [
            "BEGIN:VCARD\r\nFN:Jane\r\nEND:VCARD\r\nEND;X-A=1:VTODO\r\n",
            ['"END:VTODO" closes nothing that is open, and is left out.'],
        ];
        yield 'an END naming a component that is open nowhere' => [
            "BEGIN:VCARD\r\nFN:Jane\r\nEND;X-A=1:VTODO\r\nEND:VCARD\r\n",
            ['"END:VTODO" closes nothing that is open, and is left out.'],
        ];
    }

    /**
     * **A stream with nothing wrong with it leaves no repair behind**, in
     * lenient mode as in strict — a reader that reported one on a clean file
     * would make the list worthless.
     */
    public function testACleanStreamLeavesNoRepair(): void
    {
        $reader = new Reader(self::CARD, Mode::Lenient);

        $objects = iterator_to_array($reader->objects());

        self::assertCount(1, $objects);
        self::assertInstanceOf(Component::class, $objects[0] ?? null);
        self::assertSame([], $reader->repairs());
    }
}
