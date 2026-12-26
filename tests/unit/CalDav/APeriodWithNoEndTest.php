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

namespace DavServices\Tests\Unit\CalDav;

use DateTimeZone;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Expander;
use DavServices\CalDav\Filter\CompFilter;
use DavServices\CalDav\Moments;
use DavServices\CalDav\TimeRange;
use DavServices\VObject\Recur\ExpandedSet;
use DavServices\VObject\Recur\Instance;
use DavServices\VObject\Recur\ObjectSet;
use DavServices\VObject\Serializer;
use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for an instance an `RDATE` of type `PERIOD` put there. RFC 5545
 * §5, RFC 4791 §9.9 and §9.6.5, R-CAL-14, P3-25.
 *
 * > RFC 5545 §5: When the combination of the "RRULE" and "RDATE" properties in
 * > a recurring component produces multiple instances having the same start
 * > DATE-TIME value, they should be collapsed to, and considered as, a single
 * > instance. If the "RDATE" property is specified as a PERIOD value the
 * > duration of the recurrence instance will be the one specified by the
 * > "RDATE" property, and not the duration of the recurrence instance defined
 * > by the "DTSTART" property.
 *
 * > RFC 4791 §9.9: Time range tests MUST consider every recurrence instance
 * > when testing the time range condition; if any one instance matches, then
 * > the test returns true. Testing recurrence instances requires the server to
 * > infer an effective value for DTSTART, DTEND, DURATION, and DUE properties
 * > for an instance based on the recurrence patterns and any overrides.
 *
 * **The two sentences are one duty.** A period says how long its instance
 * lasts, so the effective end §9.9 asks a server to infer is that period's
 * end — and until 26.12.2026 every instance of a series was tested and
 * written with the length its component carried, which is right for an
 * instance an `RRULE` put there and wrong for one an explicit period did.
 *
 * ## Where the end is written
 *
 * The instance is the component it is described by, with its end moved to
 * where the period puts it: a `DTEND` in a `VEVENT`, a `DUE` in a `VTODO`,
 * and a `DURATION` taken away, each of the three being a way of saying the
 * one thing §9.9 asks to be inferred. 📌 **A period is an end and not a
 * length**, RFC 5545 §3.3.9 writing it as one — "The start of the period MUST
 * be before the end of the period" — so the end form is what it is written
 * as, whichever form the component itself used.
 *
 * 📌 **And nothing is written into a kind that has no end**: RFC 5545 §3.6.3
 * gives a `VJOURNAL` neither a `DTEND` nor a `DURATION`, so a period on one
 * names a duration this memo has nowhere to put, and §9.9's own row for that
 * kind decides as before.
 */
#[CoversClass(CompFilter::class)]
#[CoversClass(ExpandedSet::class)]
#[CoversClass(Expander::class)]
#[CoversClass(Instance::class)]
#[CoversClass(ObjectSet::class)]
final class APeriodWithNoEndTest extends TestCase
{
    /** An hour on 1 March, with eight hours of it on 1 April. */
    private const EIGHT_HOURS = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
        . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z\r\nEND:VEVENT\r\n";

    /** The same, with the period written as the length it lasts. */
    private const EIGHT_HOURS_AS_A_LENGTH = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
        . "RDATE;VALUE=PERIOD:20260401T100000Z/PT8H\r\nEND:VEVENT\r\n";

    /** An hour on 1 March, with a quarter of an hour of it on 1 April. */
    private const A_QUARTER_HOUR = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
        . "RDATE;VALUE=PERIOD:20260401T100000Z/PT15M\r\nEND:VEVENT\r\n";

    /**
     * **The range reaches the instance by the period's own end.** The seventh
     * hour of 1 April lies inside the period and outside the hour the
     * component carries, so a server that tested the component's length would
     * answer that nothing is there.
     */
    public function testTheRangeReachesAnInstanceByThePeriodsOwnEnd(): void
    {
        self::assertTrue($this->holds('20260401T170000Z', '20260401T173000Z', self::EIGHT_HOURS));
    }

    /**
     * **And stops where the period does**, §9.9's end being "the
     * non-inclusive end of the time range" and its table asking
     * `start < DTEND`: a range that begins where the period ends reaches
     * nothing.
     */
    public function testTheRangeStopsWhereThePeriodEnds(): void
    {
        self::assertFalse($this->holds('20260401T180000Z', '20260401T190000Z', self::EIGHT_HOURS));
    }

    /**
     * **A period shorter than the component shortens its instance**, which is
     * the same sentence read the other way: the duration "will be the one
     * specified by the 'RDATE' property, and not the duration of the
     * recurrence instance defined by the 'DTSTART' property". The half hour
     * the component would have been there for is a half hour the instance is
     * not.
     */
    public function testAShorterPeriodShortensTheInstance(): void
    {
        self::assertFalse($this->holds('20260401T103000Z', '20260401T104500Z', self::A_QUARTER_HOUR));
    }

    /**
     * **The initial instance keeps the component's own length**, the period
     * speaking for the instance it adds and for no other.
     */
    public function testTheInitialInstanceKeepsTheComponentsOwnLength(): void
    {
        self::assertFalse($this->holds('20260301T170000Z', '20260301T173000Z', self::EIGHT_HOURS));
        self::assertTrue($this->holds('20260301T103000Z', '20260301T104500Z', self::A_QUARTER_HOUR));
    }

    /**
     * **And so does an instance an `RRULE` put there.** A rule names start
     * values and nothing else — §3.8.5.3 gathers "all of the start DATE-TIME
     * values" — so the length of such an instance is the component's, which
     * is what every answer of this library has always given.
     */
    public function testAnInstanceARuleProducedKeepsTheComponentsLength(): void
    {
        $monthly = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
            . "RRULE:FREQ=MONTHLY;COUNT=2\r\nEND:VEVENT\r\n";

        self::assertFalse($this->holds('20260401T170000Z', '20260401T173000Z', $monthly));
        self::assertTrue($this->holds('20260401T103000Z', '20260401T104500Z', $monthly));
    }

    /**
     * **And so does an instance that comes after the period's.** §5 writes
     * "the duration of the recurrence instance" in the singular, so a period
     * says how long one instance lasts and leaves the series as it found it:
     * the component the other instances are described by is the one the
     * client wrote, not one an earlier instance left changed behind it.
     */
    public function testAnInstanceAfterThePeriodsKeepsTheComponentsLength(): void
    {
        $mixed = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
            . "RRULE:FREQ=MONTHLY;COUNT=3\r\n"
            . "RDATE;VALUE=PERIOD:20260315T100000Z/20260315T180000Z\r\nEND:VEVENT\r\n";

        self::assertTrue($this->holds('20260315T170000Z', '20260315T173000Z', $mixed));

        // The rule's own instance a fortnight later is still the hour the
        // component carries, and the eight hours of the fifteenth are no part
        // of it.
        self::assertFalse($this->holds('20260401T170000Z', '20260401T173000Z', $mixed));
        self::assertTrue($this->holds('20260401T103000Z', '20260401T104500Z', $mixed));
    }

    /**
     * **An `RDATE` that names no period does not end the reading.** A
     * component may carry several — §3.8.5.2 has this property "and MAY occur
     * more than once" — so the one that names plain dates is passed over and
     * the one behind it is still read for the length it gives.
     */
    public function testAPlainDateInFrontOfAPeriodIsNoFullStop(): void
    {
        $both = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
            . "RDATE:20260320T100000Z\r\n"
            . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z\r\nEND:VEVENT\r\n";

        self::assertTrue($this->holds('20260401T170000Z', '20260401T173000Z', $both));

        // And the plain date in front of it is an instance of the component's
        // own length, which is what an `RDATE` without a period says.
        self::assertFalse($this->holds('20260320T170000Z', '20260320T173000Z', $both));
        self::assertTrue($this->holds('20260320T103000Z', '20260320T104500Z', $both));
    }

    /**
     * **Every period of one value is read.** §3.1.1 writes a list of values in
     * one property separated by commas — "There is no significance to the
     * order of values in a list" — and §5's sentence is about each of them:
     * the second period names the length of the instance it begins just as
     * the first does.
     */
    public function testEveryPeriodOfOneValueIsRead(): void
    {
        $two = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
            . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z,"
            . "20260501T100000Z/20260501T200000Z\r\nEND:VEVENT\r\n";

        self::assertTrue($this->holds('20260401T170000Z', '20260401T173000Z', $two));
        self::assertTrue($this->holds('20260501T190000Z', '20260501T193000Z', $two));
    }

    /**
     * **The kind is read whatever its spelling.** §3.1: "All names of
     * properties, property parameters, enumerated property values and property
     * parameter values are case-insensitive." So `begin:vevent` opens a
     * `VEVENT`, and the end a period names goes on the property that kind
     * has.
     */
    public function testTheKindIsReadWhateverItsSpelling(): void
    {
        $lower = "begin:vevent\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
            . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z\r\nend:vevent\r\n";

        self::assertTrue($this->holds('20260401T170000Z', '20260401T173000Z', $lower));
    }

    /**
     * **A period written as a length says the same thing**, §3.3.9 giving it
     * two forms — "period-explicit" and "period-start" — and this library
     * reading both to the same pair of moments.
     */
    public function testAPeriodWrittenAsALengthSaysTheSame(): void
    {
        self::assertTrue($this->holds('20260401T170000Z', '20260401T173000Z', self::EIGHT_HOURS_AS_A_LENGTH));
    }

    /**
     * **Where a rule and a period name the same instance, the period says how
     * long it lasts.** §5's second practice is one sentence about both: the
     * two "should be collapsed to, and considered as, a single instance", and
     * that instance's duration "will be the one specified by the 'RDATE'
     * property". So the length is looked up by the moment itself rather than
     * by which of the two streams brought it.
     */
    public function testWhereARuleAndAPeriodMeetThePeriodSaysHowLongItLasts(): void
    {
        $both = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDTEND:20260301T110000Z\r\n"
            . "RRULE:FREQ=MONTHLY;COUNT=2\r\n"
            . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z\r\nEND:VEVENT\r\n";

        self::assertTrue($this->holds('20260401T170000Z', '20260401T173000Z', $both));

        // "collapsed to, and considered as, a single instance" — so the one
        // instance is written once, with that end and no second response for
        // the rule's own reading of the same moment.
        $written = $this->expanded('start="20260101T000000Z" end="20270101T000000Z"', $both);

        self::assertSame(1, substr_count($written, 'DTSTART:20260401T100000Z'));
        self::assertStringContainsString("DTEND:20260401T180000Z\r\n", $written);
    }

    /**
     * **A `VTODO` is asked by its `DUE`**, which is where that kind says its
     * end: §9.9's row for a `VTODO` with a `DTSTART` and a `DUE` is
     * "((start < DUE) OR (start <= DTSTART)) AND ((end > DTSTART) OR (end >=
     * DUE))", and the `DUE` it is asked about is the one §9.9 has the server
     * infer for the instance.
     */
    public function testATodoIsAskedByTheDueItsPeriodNames(): void
    {
        $todo = "BEGIN:VTODO\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDUE:20260301T110000Z\r\n"
            . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z\r\nEND:VTODO\r\n";

        self::assertTrue($this->holds('20260401T170000Z', '20260401T173000Z', $todo, 'VTODO'));
    }

    /**
     * **An overriding component still speaks for its own instance**, RFC 4791
     * §4.1 making it what tells the two apart: a period adds an instance to
     * the series, and an override replaces what describes one. Where both
     * name the same recurrence identifier, the override is what the client
     * wrote about that instance.
     */
    public function testAnOverrideStillSpeaksForItsOwnInstance(): void
    {
        $overridden = self::EIGHT_HOURS
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "RECURRENCE-ID:20260401T100000Z\r\n"
            . "DTSTART:20260401T100000Z\r\nDTEND:20260401T110000Z\r\nEND:VEVENT\r\n";

        self::assertFalse($this->holds('20260401T170000Z', '20260401T173000Z', $overridden));
        self::assertTrue($this->holds('20260401T103000Z', '20260401T104500Z', $overridden));
    }

    /**
     * **`CALDAV:expand` writes the instance with that end**, §9.6.5 asking
     * for "calendar components that define exactly one recurrence instance"
     * and for "the same logic as defined for CALDAV:time-range": a component
     * written with another length would be one the client dates differently
     * from the server that sent it.
     */
    public function testTheWrittenInstanceCarriesThePeriodsOwnEnd(): void
    {
        $written = $this->expanded('start="20260101T000000Z" end="20270101T000000Z"', self::EIGHT_HOURS);

        self::assertStringContainsString("DTEND:20260401T180000Z\r\n", $written);
        self::assertStringContainsString("DTEND:20260301T110000Z\r\n", $written);
    }

    /**
     * **And where the component said its length instead, the instance says
     * its end.** §9.9 has a server infer "DTSTART, DTEND, DURATION, and DUE"
     * for an instance, and a period is an end: RFC 5545 §3.3.9's first form is
     * a "period of time consisting of a start and end", and its second
     * resolves to one. So the written instance carries the `DTEND` the period
     * names and no `DURATION` beside it, §3.6.1 admitting either and not both.
     */
    public function testAComponentWrittenWithALengthGetsTheEndThePeriodNames(): void
    {
        $lasting = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\nDURATION:PT1H\r\n"
            . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z\r\nEND:VEVENT\r\n";
        $written = $this->expanded('start="20260301T000000Z" end="20260501T000000Z"', $lasting);

        self::assertStringContainsString("DTEND:20260401T180000Z\r\n", $written);
        self::assertSame(1, substr_count($written, 'DURATION:PT1H'));
    }

    /**
     * **The end is written against the component's own start, parameters and
     * all.** A value says nothing about the zone it is read in — RFC 5545
     * §3.3.5's third form, "FORM #3: DATE WITH LOCAL TIME AND TIME ZONE
     * REFERENCE", is a `TZID` parameter beside the value rather than part of
     * it — so an end written without the parameters its start carries would
     * be a wall clock in whatever zone the request chose instead, and the
     * period's eight hours would come out as nine.
     */
    public function testTheEndKeepsTheParametersOfTheStartItIsWrittenAgainst(): void
    {
        $berlin = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART;TZID=Europe/Berlin:20260301T100000\r\n"
            . "DTEND;TZID=Europe/Berlin:20260301T110000\r\n"
            . "RDATE;TZID=Europe/Berlin;VALUE=PERIOD:20260401T100000/20260401T180000\r\nEND:VEVENT\r\n";

        // Ten in the morning to six in the evening in Berlin is 08:00Z to
        // 16:00Z on 1 April, summer time having begun there a week before.
        self::assertTrue($this->holds('20260401T153000Z', '20260401T163000Z', $berlin));
        self::assertFalse($this->holds('20260401T161500Z', '20260401T164500Z', $berlin));
    }

    /**
     * 📌 **A kind with no end is left to §9.9's own row for it**: RFC 5545
     * §3.6.3 gives a `VJOURNAL` neither a `DTEND` nor a `DURATION`, so there
     * is no property of it for a period's end to be, and writing one would
     * make the answer no `VJOURNAL` at all.
     */
    public function testAJournalIsLeftToTheRowItsKindHas(): void
    {
        $journal = "BEGIN:VJOURNAL\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260301T100000Z\r\n"
            . "RDATE;VALUE=PERIOD:20260401T100000Z/20260401T180000Z\r\nEND:VJOURNAL\r\n";
        $written = $this->expanded('start="20260101T000000Z" end="20270101T000000Z"', $journal);

        self::assertStringContainsString("RECURRENCE-ID:20260401T100000Z\r\n", $written);
        self::assertStringNotContainsString('DTEND', $written);
        self::assertStringNotContainsString('DURATION', $written);
    }

    /**
     * Whether a `VEVENT` filter over that range finds anything in the object.
     *
     * @param string $from The range's `start`
     * @param string $until The range's `end`
     * @param string $components What the object holds
     * @param string $kind The component the inner filter names
     */
    private function holds(string $from, string $until, string $components, string $kind = 'VEVENT'): bool
    {
        $text = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . $components . "END:VCALENDAR\r\n";
        $object = CalendarObject::in($text) ?? self::fail('The case built something that is no calendar object.');
        $inner = new Element(CompFilter::NAME, ['name' => $kind]);

        $inner->append(new Element(TimeRange::NAME, ['start' => $from, 'end' => $until]));

        $outer = new Element(CompFilter::NAME, ['name' => 'VCALENDAR']);

        $outer->append($inner);

        return CompFilter::of($outer)->holdsTheObject($object, new Moments($object, new DateTimeZone('UTC')));
    }

    /**
     * The same object, expanded over that range and written back out.
     */
    private function expanded(string $range, string $components): string
    {
        $text = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . $components . "END:VCALENDAR\r\n";
        $object = CalendarObject::in($text) ?? self::fail('The case built something that is no calendar object.');
        $element = (new Reader())->parse(
            sprintf('<expand xmlns="urn:ietf:params:xml:ns:caldav" %s/>', $range),
        );

        return (new Serializer())->write(
            Expander::of($element)->appliedTo($object, new Moments($object, new DateTimeZone('UTC'))),
        );
    }
}
