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
use DavServices\VObject\TimeZone\Zones;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a `DTEND` or `DUE` written in another zone than its start.
 * RFC 5545 §3.8.2.2 and §3.8.2.3 with §3.2.19.
 *
 * Both sections ask the same thing of the property that ends a component:
 *
 * > its value MUST be later in time than the value of the "DTSTART" property
 *
 * **Later in time, and not later on the page.** A wall clock is not a moment,
 * and §3.2.19 puts the parameter that turns one into the other on each
 * property for itself: it "specifies a text value that uniquely identifies the
 * "VTIMEZONE" calendar component to be used when evaluating the time portion
 * of the property". So `DTEND;TZID=America/New_York:20261215T050000` is 10:00
 * UTC, and beside `DTSTART;TZID=Europe/Berlin:20261215T120000` — 11:00 UTC —
 * it is an hour **before** the event it ends began.
 *
 * **Measured on `d8ead10`, nothing was said about any of that.** The
 * comparison was made on the written values, so it only ran where the two
 * stood in one frame — two dates, two UTC values, two floating values, or two
 * naming one zone. Where the frames differed the rule was skipped whole, and
 * an end before its start passed the gate even where one of the two was
 * written in UTC and needed no table at all.
 *
 * ## What a zone is asked, and what it answers
 *
 * {@see Zones::ofProperty()} reads the zone of one property: the `VTIMEZONE`
 * the object defines for that name, or the name itself where the catalogue
 * knows it, which is the reading R-TZ-02 already holds for a `DTSTART`.
 * {@see \DavServices\VObject\Recur\Zone::momentOf()} then says which moment a
 * local time names — and both of its edges reach this rule:
 *
 * 📌 **A local time that does not exist has no moment**, so a bound written in
 * the hour a zone skips is not compared. The memo says what a zone owes a
 * reader, not what a reader owes a value that its zone does not have.
 *
 * 📌 **A zone nothing here can read is not compared either.** §3.2.19 asks the
 * file for a definition — "An individual "VTIMEZONE" calendar component MUST
 * be specified for each unique "TZID" parameter value specified in the
 * iCalendar object." — and that sentence is §3.2.19's own finding to make.
 * This rule says nothing where it cannot say which moment is meant, rather
 * than guessing an offset.
 */
#[CoversClass(Validator::class)]
#[CoversClass(Zones::class)]
final class AnEndThatNamedAnotherZoneTest extends TestCase
{
    /**
     * Noon in Berlin on a winter day, which is 11:00 UTC.
     */
    private const IN_BERLIN = 'DTSTART;TZID=Europe/Berlin:20261215T120000';

    private const ORDER_OF_AN_EVENT = [
        Severity::Error,
        'VCALENDAR/VEVENT/DTEND',
        'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
    ];

    private const ORDER_OF_A_TODO = [
        Severity::Error,
        'VCALENDAR/VTODO/DUE',
        'A DUE is later in time than its DTSTART (RFC 5545 §3.8.2.3).',
    ];

    public function testAnEndEarlierInTimeInAnotherZoneIsRefused(): void
    {
        self::assertContains(
            self::ORDER_OF_AN_EVENT,
            $this->findingsAbout(self::IN_BERLIN, 'DTEND;TZID=America/New_York:20261215T050000'),
        );
    }

    public function testAnEndLaterInTimeInAnotherZoneIsKept(): void
    {
        self::assertSame(
            [],
            $this->findingsAbout(self::IN_BERLIN, 'DTEND;TZID=America/New_York:20261215T070000'),
        );
    }

    public function testAnEndInAnotherZoneAtTheMomentItBeganIsRefused(): void
    {
        self::assertContains(
            self::ORDER_OF_AN_EVENT,
            $this->findingsAbout(self::IN_BERLIN, 'DTEND;TZID=America/New_York:20261215T060000'),
        );
    }

    public function testAZonedEndEarlierInTimeThanAUtcStartIsRefused(): void
    {
        self::assertContains(
            self::ORDER_OF_AN_EVENT,
            $this->findingsAbout(
                'DTSTART:20261215T120000Z',
                'DTEND;TZID=America/New_York:20261215T050000',
            ),
        );
    }

    public function testAUtcEndEarlierInTimeThanAZonedStartIsRefused(): void
    {
        self::assertContains(
            self::ORDER_OF_AN_EVENT,
            $this->findingsAbout(self::IN_BERLIN, 'DTEND:20261215T100000Z'),
        );
    }

    public function testADueEarlierInTimeInAnotherZoneIsRefused(): void
    {
        self::assertContains(
            self::ORDER_OF_A_TODO,
            $this->findingsAbout(
                'DTSTART;TZID=Europe/Berlin:20261215T120000',
                'DUE;TZID=America/New_York:20261215T050000',
                'VTODO',
            ),
        );
    }

    /**
     * The catalogue rather than the file: no `VTIMEZONE` is supplied here, and
     * the name is one R-TZ-02 lets this library read all the same.
     */
    public function testAnEndEarlierInTimeInAZoneOnlyNamedIsRefused(): void
    {
        self::assertContains(
            self::ORDER_OF_AN_EVENT,
            $this->findingsAbout(
                self::IN_BERLIN,
                'DTEND;TZID=America/New_York:20261215T050000',
                'VEVENT',
                '',
            ),
        );
    }

    public function testAZoneNothingHereCanReadIsNotCompared(): void
    {
        self::assertSame(
            [],
            $this->findingsAbout(
                self::IN_BERLIN,
                'DTEND;TZID=Mars/Olympus:20261215T050000',
                'VEVENT',
                '',
            ),
        );
    }

    /**
     * Europe/Berlin moves its clock forward on 28.03.2027 at 02:00, so
     * `20270328T023000` is a local time that zone does not have.
     */
    public function testALocalTimeItsZoneDoesNotHaveIsNotCompared(): void
    {
        self::assertSame(
            [],
            $this->findingsAbout(
                'DTSTART:20270328T050000Z',
                'DTEND;TZID=Europe/Berlin:20270328T023000',
            ),
        );
    }

    /**
     * ⚠ Green before this chunk as well: two values naming one zone stood in
     * one frame and were compared on the page. The case is here so that the
     * reading of a zone cannot quietly take the written comparison's place.
     */
    public function testAnEndEarlierInTimeInTheSameZoneIsStillRefused(): void
    {
        self::assertContains(
            self::ORDER_OF_AN_EVENT,
            $this->findingsAbout(self::IN_BERLIN, 'DTEND;TZID=Europe/Berlin:20261215T110000'),
        );
    }

    /**
     * **A definition that cannot be read says nothing about the order.**
     * §3.6.5 asks an observance for its onset and both its offsets, and this
     * one has no `TZOFFSETTO` — which is that section's finding to make, and
     * is made. The moment the `DTSTART` names cannot be worked out from it, so
     * the sentence about the order says nothing rather than guessing an
     * offset.
     */
    public function testADefinitionThatCannotBeReadIsNotCompared(): void
    {
        $said = $this->findingsAbout(
            'DTSTART;TZID=Mars/Olympus:20261215T120000',
            'DTEND:20261215T100000Z',
            'VEVENT',
            self::BROKEN,
        );

        self::assertNotContains(self::ORDER_OF_AN_EVENT, $said);
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VTIMEZONE/STANDARD/TZOFFSETTO',
                'TZOFFSETTO MUST be specified once, and is here 0 times.',
            ],
            $said,
        );
    }

    /**
     * **A bound in no form at all never reaches this sentence.**
     * `Validator::theTwoBoundsOf()` answers nothing where either value is in
     * no form this memo gives, so the comparison steps aside before any zone
     * is asked — which is why reading the value in `theMomentOf()` needs no
     * guard of its own.
     *
     * ⚠ **And no other sentence asks either**, measured on 29.12.2026: this
     * calendar draws no finding at all, where §3.8.2.2's own grammar says
     * "Value MUST match value type". Whose that sentence is remains open;
     * this case holds only that it is not this one's.
     */
    public function testABoundInNoFormAtAllIsNotCompared(): void
    {
        self::assertNotContains(
            self::ORDER_OF_AN_EVENT,
            $this->findingsAbout(self::IN_BERLIN, 'DTEND:garbage'),
        );
    }

    /**
     * What the validator said about a calendar holding one component with
     * these two bounds, and the definitions §3.2.19 asks of the zones they
     * name — which a case may take away or break.
     *
     * @param non-empty-string $kind
     *
     * @return list<array{Severity, string, string}>
     */
    private function findingsAbout(
        string $start,
        string $end,
        string $kind = 'VEVENT',
        ?string $zones = null,
    ): array {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . ($zones ?? self::BERLIN . self::NEW_YORK)
            . 'BEGIN:' . $kind . "\r\nUID:one@example.com\r\nDTSTAMP:20261201T000000Z\r\n"
            . $start . "\r\n" . $end . "\r\n"
            . 'END:' . $kind . "\r\nEND:VCALENDAR\r\n";

        $objects = iterator_to_array((new Reader($body))->objects(), false);
        $said = [];

        foreach ((new Validator())->check($objects[0] ?? self::fail('The fixture is no object.')) as $finding) {
            $said[] = [$finding->severity(), $finding->where(), $finding->message()];
        }

        return $said;
    }

    /**
     * The two definitions §3.2.19 asks of an object that names these zones:
     * "An individual "VTIMEZONE" calendar component MUST be specified for each
     * unique "TZID" parameter value specified in the iCalendar object."
     */
    private const BERLIN = "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\n"
        . "BEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\n"
        . "RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10\r\nTZNAME:CET\r\nEND:STANDARD\r\n"
        . "BEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\n"
        . "RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=3\r\nTZNAME:CEST\r\nEND:DAYLIGHT\r\n"
        . "END:VTIMEZONE\r\n";

    /**
     * A definition §3.6.5 refuses: an observance "names its onset and both its
     * offsets", and this `STANDARD` has no `TZOFFSETTO`. The name is one no
     * catalogue holds, so nothing else can answer for it.
     */
    private const BROKEN = "BEGIN:VTIMEZONE\r\nTZID:Mars/Olympus\r\n"
        . "BEGIN:STANDARD\r\nDTSTART:19700101T000000\r\nTZOFFSETFROM:+0000\r\n"
        . "TZNAME:MOT\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";

    private const NEW_YORK = "BEGIN:VTIMEZONE\r\nTZID:America/New_York\r\n"
        . "BEGIN:STANDARD\r\nDTSTART:19701101T020000\r\nTZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\n"
        . "RRULE:FREQ=YEARLY;BYDAY=1SU;BYMONTH=11\r\nTZNAME:EST\r\nEND:STANDARD\r\n"
        . "BEGIN:DAYLIGHT\r\nDTSTART:19700308T020000\r\nTZOFFSETFROM:-0500\r\nTZOFFSETTO:-0400\r\n"
        . "RRULE:FREQ=YEARLY;BYDAY=2SU;BYMONTH=3\r\nTZNAME:EDT\r\nEND:DAYLIGHT\r\n"
        . "END:VTIMEZONE\r\n";
}
