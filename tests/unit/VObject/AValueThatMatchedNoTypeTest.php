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

use DavServices\VObject\Reader;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a value that matches no type its own section gives.
 * RFC 5545 §3.8.2.2, §3.8.2.3, §3.8.2.4, §3.8.4.4, §3.8.5.1 and §3.8.5.2.
 *
 * Six properties may be written in more than one value type, and all six
 * sections write the same line under their grammar:
 *
 * > ;Value MUST match value type
 *
 * **Two things can be wrong, and the sentence names both at once.** A value
 * may be in no type at all — `DTSTART:garbage` — or in one the property did
 * not declare: a date where the type says `DATE-TIME`, a date and time where
 * a `VALUE=DATE` says otherwise, a period where no `VALUE=PERIOD` stands.
 * Neither matches the declared type, and the memo asks for a match.
 *
 * **Measured on `4aafea2`, none of the six was asked.** `DTSTART:garbage` in
 * an event, `DTEND:garbage`, `DUE:garbage`, `RECURRENCE-ID:garbage`,
 * `EXDATE:garbage` and `RDATE:garbage` each drew **no finding at all** and
 * were stored as valid calendar data. The only values held to a form were the
 * eight §3.3.5's second form binds, where a value that is no date and time at
 * all draws that section's own finding — `COMPLETED:garbage` and, within a
 * free/busy component, `DTSTART:garbage`.
 *
 * **What it costs to store one.** `CalDav\Moments::isADate()` reads eight
 * digits as a date because it has to compute a moment, so `DTSTART:20261215`
 * is answered as a day by a query and as a `DATE-TIME` by this library's own
 * reading of the type — the two disagree, and the file never said which it
 * meant.
 *
 * 📌 **A type this sentence does not know is left alone.** Each section's own
 * `*param` grammar says which types its property may declare, and a `VALUE`
 * naming anything else breaks that grammar rather than this sentence; nothing
 * here answers for it twice.
 *
 * 📌 **One finding, not two.** Within a free/busy component §3.8.2.2 and
 * §3.8.2.4 already ask their bounds for the UTC form, and a value in no form
 * at all draws that finding — so this sentence stays silent there, as it does
 * for the four properties §3.3.5's second form binds everywhere.
 */
#[CoversClass(Validator::class)]
final class AValueThatMatchedNoTypeTest extends TestCase
{
    private const START_OF_AN_EVENT = [
        Severity::Error,
        'VCALENDAR/VEVENT/DTSTART',
        'Every DTSTART value matches the type it declares (RFC 5545 §3.8.2.4).',
    ];

    public function testAValueInNoTypeAtAllIsRefused(): void
    {
        self::assertContains(
            self::START_OF_AN_EVENT,
            $this->findingsAbout(['DTSTART:garbage']),
        );
    }

    public function testADateWhereTheTypeSaysDateTimeIsRefused(): void
    {
        self::assertContains(
            self::START_OF_AN_EVENT,
            $this->findingsAbout(['DTSTART:20261215']),
        );
    }

    public function testADateTimeWhereTheTypeSaysDateIsRefused(): void
    {
        self::assertContains(
            self::START_OF_AN_EVENT,
            $this->findingsAbout(['DTSTART;VALUE=DATE:20261215T120000']),
        );
    }

    public function testADateWhereTheTypeSaysDateIsKept(): void
    {
        self::assertSame([], $this->findingsAbout(['DTSTART;VALUE=DATE:20261215']));
    }

    public function testADateAndTimeWithNoZoneAtAllIsKept(): void
    {
        self::assertSame([], $this->findingsAbout(['DTSTART:20261215T120000']));
    }

    public function testAnEndThatMatchesNoTypeIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'Every DTEND value matches the type it declares (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsAbout(['DTSTART:20261215T120000Z', 'DTEND:garbage']),
        );
    }

    public function testADueThatMatchesNoTypeIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VTODO/DUE',
                'Every DUE value matches the type it declares (RFC 5545 §3.8.2.3).',
            ],
            $this->findingsAbout(['DTSTART:20261215T120000Z', 'DUE:garbage'], 'VTODO'),
        );
    }

    public function testAnIdentifierThatMatchesNoTypeIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/RECURRENCE-ID',
                'Every RECURRENCE-ID value matches the type it declares (RFC 5545 §3.8.4.4).',
            ],
            $this->findingsAbout(['DTSTART:20261215T120000Z', 'RECURRENCE-ID:garbage']),
        );
    }

    public function testAnExcludedDateThatMatchesNoTypeIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/EXDATE',
                'Every EXDATE value matches the type it declares (RFC 5545 §3.8.5.1).',
            ],
            $this->findingsAbout(['DTSTART:20261215T120000Z', 'EXDATE:garbage']),
        );
    }

    /**
     * §3.8.5.1's grammar carries a list — `exdtval *("," exdtval)` — and the
     * sentence is about a value, so every one of them is asked.
     */
    public function testOneValueOfAListThatMatchesNoTypeIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/EXDATE',
                'Every EXDATE value matches the type it declares (RFC 5545 §3.8.5.1).',
            ],
            $this->findingsAbout([
                'DTSTART:20261215T120000Z',
                'EXDATE:20261216T120000Z,garbage',
            ]),
        );
    }

    public function testAListWhoseValuesAllMatchTheirTypeIsKept(): void
    {
        self::assertSame([], $this->findingsAbout([
            'DTSTART:20261215T120000Z',
            'EXDATE:20261216T120000Z,20261217T120000Z',
        ]));
    }

    /**
     * §3.8.5.2 is the one of the six that may also say `PERIOD`, and a date
     * and time is no period: "`rdtval = date-time / date / period`".
     */
    public function testADateAndTimeWhereTheTypeSaysPeriodIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/RDATE',
                'Every RDATE value matches the type it declares (RFC 5545 §3.8.5.2).',
            ],
            $this->findingsAbout([
                'DTSTART:20261215T120000Z',
                'RDATE;VALUE=PERIOD:20261216T120000Z',
            ]),
        );
    }

    public function testAPeriodWhereTheTypeSaysPeriodIsKept(): void
    {
        self::assertSame([], $this->findingsAbout([
            'DTSTART:20261215T120000Z',
            'RDATE;VALUE=PERIOD:20261216T120000Z/PT1H',
        ]));
    }

    public function testAPeriodWhereNoTypeSaysPeriodIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/RDATE',
                'Every RDATE value matches the type it declares (RFC 5545 §3.8.5.2).',
            ],
            $this->findingsAbout([
                'DTSTART:20261215T120000Z',
                'RDATE:20261216T120000Z/PT1H',
            ]),
        );
    }

    /**
     * 📌 A `VALUE` this section's own parameter grammar does not give is that
     * grammar's finding to make, so this sentence says nothing about it.
     */
    public function testATypeThisSentenceDoesNotKnowIsLeftAlone(): void
    {
        self::assertNotContains(
            self::START_OF_AN_EVENT,
            $this->findingsAbout(['DTSTART;VALUE=TEXT:garbage']),
        );
    }

    /**
     * **And it steps over that property alone, not over the rest.** §3.8.5.1
     * lets a component carry more than one `EXDATE` — §3.6.1's list has it
     * among the properties that may repeat — so the second one's value is
     * asked as the first one's would have been.
     *
     * The case comes from a mutant that lived: turning that `continue` into a
     * `break` left every property after the stepped-over one unasked, and
     * nothing said so.
     */
    public function testATypeThisSentenceDoesNotKnowStopsNothingElse(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/EXDATE',
                'Every EXDATE value matches the type it declares (RFC 5545 §3.8.5.1).',
            ],
            $this->findingsAbout([
                'DTSTART:20261215T120000Z',
                'EXDATE;VALUE=TEXT:whatever',
                'EXDATE:garbage',
            ]),
        );
    }

    /**
     * 📌 Within a free/busy component the bound is asked for the UTC form by
     * §3.8.2.4 itself, and a value in no form at all draws that finding —
     * this sentence adds no second one.
     */
    public function testTheBoundOfAFreeBusyKeepsItsOwnFindingAlone(): void
    {
        $said = $this->findingsAbout(['DTSTART:garbage'], 'VFREEBUSY');

        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VFREEBUSY/DTSTART',
                'A DTSTART in a VFREEBUSY is specified in UTC time (RFC 5545 §3.8.2.4).',
            ],
            $said,
        );
        self::assertNotContains(
            [
                Severity::Error,
                'VCALENDAR/VFREEBUSY/DTSTART',
                'Every DTSTART value matches the type it declares (RFC 5545 §3.8.2.4).',
            ],
            $said,
        );
    }

    /**
     * What the validator said about a calendar holding one component with
     * these lines.
     *
     * @param list<string> $lines
     * @param non-empty-string $kind
     *
     * @return list<array{Severity, string, string}>
     */
    private function findingsAbout(array $lines, string $kind = 'VEVENT'): array
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . 'BEGIN:' . $kind . "\r\nUID:one@example.com\r\nDTSTAMP:20261201T000000Z\r\n"
            . implode("\r\n", $lines) . "\r\n"
            . 'END:' . $kind . "\r\nEND:VCALENDAR\r\n";

        $objects = iterator_to_array((new Reader($body))->objects(), false);
        $said = [];

        foreach ((new Validator())->check($objects[0] ?? self::fail('The fixture is no object.')) as $finding) {
            $said[] = [$finding->severity(), $finding->where(), $finding->message()];
        }

        return $said;
    }
}
