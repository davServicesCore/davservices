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
use DavServices\VObject\Parameter;
use DavServices\VObject\Property;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for what the end of a component owes its start. P3-28.
 *
 * **The last kind of form §3.8's row still names.** P3-26 closed the one form
 * eight sections ask of their own value and P3-27 the ranges; what was left is
 * the form that is no form of a value at all but of a **relation**. Two
 * sections state it of the property that ends a component, each in three
 * sentences, and the appendix states the first of them a fourth time:
 *
 * > §3.8.2.2 (`DTEND`), within a `VEVENT`: The value type of this property
 * > MUST be the same as the "DTSTART" property, and its value MUST be later in
 * > time than the value of the "DTSTART" property. Furthermore, this property
 * > MUST be specified as a date with local time if and only if the "DTSTART"
 * > property is also specified as a date with local time.
 *
 * > §3.8.2.3 (`DUE`): For cases where this property is specified in a "VTODO"
 * > calendar component that also specifies a "DTSTART" property, the value
 * > type of this property MUST be the same as the "DTSTART" property, and the
 * > value of this property MUST be later in time than the value of the
 * > "DTSTART" property.
 *
 * > §A.1: The value type of the "DTEND" or "DUE" properties MUST match the
 * > value type of "DTSTART" property.
 *
 * §3.8.2.2 says the order sentence a second time for a free/busy component —
 * "The value MUST be later in time than the value of the "DTSTART" property." —
 * where the two sentences about the type and the local time have no place,
 * both components' bounds being UTC there (P3-26). And §3.6.1 says the same of
 * an all-day event from the component's side: "If such a "VEVENT" has a
 * "DTEND" property, it MUST be specified as a DATE value also. … If such a
 * "VEVENT" has a "DURATION" property, it MUST be specified as a "dur-day" or
 * "dur-week" value." §3.8.2.5 says that last one of the property: "When the
 * "DURATION" property relates to a "DTSTART" property that is specified as a
 * DATE value, then the "DURATION" property MUST be specified as a "dur-day" or
 * "dur-week" value."
 *
 * ## The decisions
 *
 * 📌 **The value type compared is the one the file declares.** A `VALUE`
 * parameter says it (§3.2.20) and §3.8.2.2 gives the default — "The default
 * value type is DATE-TIME." — so that pair is what these sentences are about.
 * `CalDav\Moments` reads an eight-digit value with no parameter as a date
 * because it has to **compute** a moment from whatever a client wrote; a
 * validator judges what is written, and a value that does not match its own
 * declared type is what `dtendval = date-time / date ;Value MUST match value
 * type` says, which is a sentence of its own and not this one.
 *
 * 📌 **Equal is not later.** "MUST be later in time" admits no tie, so an event
 * that ends when it begins is refused, and so are two dates naming one day.
 * §3.6.1 reads the same way from the other side: the anniversary event "can
 * span more than one date (i.e., "DTEND" property value is set to a calendar
 * date after the "DTSTART" property value)".
 *
 * 📌 **Two values in different zones are compared as the moments they
 * name.** "Later in time" is a moment and not a wall clock, and §3.2.19 puts
 * the parameter that turns one into the other on each property for itself — it
 * names the `VTIMEZONE` "to be used when evaluating the time portion of the
 * property". So one bound in `Europe/Berlin` and the other in
 * `America/New_York` are read in their own zones and then held against each
 * other; where the written values settle it on their own — two dates, two UTC
 * values, two floating values, or two naming the same zone — no zone is asked
 * at all. {@see AnEndThatNamedAnotherZoneTest} is where that is read out,
 * including the four answers that are no moment.
 */
#[CoversClass(Validator::class)]
final class ATypeThatDidNotMatchTest extends TestCase
{
    /** §3.3.5's second form, the value with a `Z` on the end. */
    private const IN_UTC = '20260301T100000Z';

    /** An hour later in the same form. */
    private const LATER_IN_UTC = '20260301T110000Z';

    /** §3.3.5's first form: the same wall clock with no zone at all. */
    private const FLOATING = '20260301T100000';

    private const A_DATE = '20260301';

    private const THE_NEXT_DAY = '20260302';

    /**
     * **A date where the start is a date-time is refused.** The first of the
     * three sentences, and the one §A.1 lists among the restrictions this memo
     * added: `DTSTART:20260301T100000Z` with `DTEND;VALUE=DATE:20260302` is an
     * event that begins at an hour and ends on a day.
     */
    public function testAnEndTypedAsADateBesideADateTimeStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND has the same value type as its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                new Property('DTSTART', self::IN_UTC),
                self::dated('DTEND', self::THE_NEXT_DAY),
            ])),
        );
    }

    /**
     * **And a date-time where the start is a date is refused as well**, which
     * is §3.6.1's sentence from the component's side: "If such a "VEVENT" has
     * a "DTEND" property, it MUST be specified as a DATE value also."
     */
    public function testAnEndTypedAsADateTimeBesideADateStartIsRefused(): void
    {
        $findings = $this->findingsIn(self::event([
            self::dated('DTSTART', self::A_DATE),
            new Property('DTEND', self::IN_UTC),
        ]));

        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND has the same value type as its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $findings,
        );

        // And that is the one finding: a date is no date with local time, that
        // being a form of a DATE-TIME (§3.3.5), so the third sentence says
        // nothing here and one fault is reported once.
        self::assertNotContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is a date with local time if and only if its DTSTART is (RFC 5545 §3.8.2.2).',
            ],
            $findings,
        );
    }

    /**
     * **The value type is read whatever its spelling.** §3.1: "property
     * parameter values are case-insensitive", so `VALUE=date` sets the same
     * type `VALUE=DATE` does and the two bounds match.
     */
    public function testAValueTypeWrittenInLowerCaseIsTheSameType(): void
    {
        $end = new Property('DTEND', self::THE_NEXT_DAY);

        $end->add(new Parameter('VALUE', ['date']));

        self::assertSame([], $this->findingsIn(self::event([
            self::dated('DTSTART', self::A_DATE),
            $end,
        ])));
    }

    /**
     * **Where the two types differ the order is not reported as well.** One
     * fault is one finding: a date and a date-time are not two moments to put
     * in order, and §3.8.2.2's sentence about the order is about two values of
     * one type.
     */
    public function testAnEndOfAnotherTypeIsNotAlsoCalledTooEarly(): void
    {
        self::assertNotContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                new Property('DTSTART', '20260302T100000'),
                self::dated('DTEND', self::A_DATE),
            ])),
        );
    }

    /**
     * **A journal is asked nothing about an end.** §3.8.2.2 says what it says
     * "Within the "VEVENT" calendar component" and within a `VFREEBUSY`, and
     * §3.6.3's `journalprop` has no `DTEND` at all: a property no paragraph of
     * that section speaks of is one this library may not legislate about.
     */
    public function testAJournalIsAskedNothingAboutAnEnd(): void
    {
        self::assertSame([], $this->findingsIn(self::componentOf('VJOURNAL', [
            new Property('DTSTART', self::LATER_IN_UTC),
            new Property('DTEND', self::IN_UTC),
        ])));
    }

    /**
     * **Two dates are nothing to report**, so long as the second is a later
     * one: the all-day event this memo calls the anniversary type.
     */
    public function testAnAllDayEventIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([
            self::dated('DTSTART', self::A_DATE),
            self::dated('DTEND', self::THE_NEXT_DAY),
        ])));
    }

    /**
     * **And two date-times are not either.**
     */
    public function testAnOrdinaryEventIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([
            new Property('DTSTART', self::IN_UTC),
            new Property('DTEND', self::LATER_IN_UTC),
        ])));
    }

    /**
     * **A to-do's due date is held to the same sentence**, §3.8.2.3 saying it
     * of a `DUE` in the words §3.8.2.2 uses of a `DTEND`.
     */
    public function testADueTypedAsADateBesideADateTimeStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VTODO/DUE',
                'A DUE has the same value type as its DTSTART (RFC 5545 §3.8.2.3).',
            ],
            $this->findingsIn(self::todo([
                new Property('DTSTART', self::IN_UTC),
                self::dated('DUE', self::THE_NEXT_DAY),
            ])),
        );
    }

    /**
     * **A due date with no start is nothing to compare it with.** §3.8.2.3
     * writes the condition into the sentence — "For cases where this property
     * is specified in a "VTODO" calendar component that also specifies a
     * "DTSTART" property" — and a to-do may have none.
     */
    public function testADueWithNoStartIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::todo([
            self::dated('DUE', self::THE_NEXT_DAY),
        ])));
    }

    /**
     * **An end that floats where the start does not is refused.** The third
     * sentence: a date with local time is §3.3.5's first form, and the memo
     * asks for it on both or on neither.
     */
    public function testAFloatingEndBesideAUtcStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is a date with local time if and only if its DTSTART is (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                new Property('DTSTART', self::IN_UTC),
                new Property('DTEND', '20260301T110000'),
            ])),
        );
    }

    /**
     * **And a start that floats where the end does not**, which is the same
     * sentence read in the other direction.
     */
    public function testAUtcEndBesideAFloatingStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is a date with local time if and only if its DTSTART is (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                new Property('DTSTART', self::FLOATING),
                new Property('DTEND', self::LATER_IN_UTC),
            ])),
        );
    }

    /**
     * **Two floating values are what the sentence allows.** A wall-clock
     * appointment is written in no zone at both ends.
     */
    public function testAWallClockEventIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([
            new Property('DTSTART', self::FLOATING),
            new Property('DTEND', '20260301T110000'),
        ])));
    }

    /**
     * **And a zone reference is no local time.** §3.3.5's third form is a form
     * of its own, so a `TZID` on both ends satisfies a sentence that speaks of
     * the first.
     */
    public function testAZonedEventIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([
            self::zoned('DTSTART', self::FLOATING),
            self::zoned('DTEND', '20260301T110000'),
        ])));
    }

    /**
     * **A to-do's due date floats with its start or not at all**, §3.8.2.3
     * carrying the same third sentence.
     */
    public function testAFloatingDueBesideAUtcStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VTODO/DUE',
                'A DUE is a date with local time if and only if its DTSTART is (RFC 5545 §3.8.2.3).',
            ],
            $this->findingsIn(self::todo([
                new Property('DTSTART', self::IN_UTC),
                new Property('DUE', '20260301T110000'),
            ])),
        );
    }

    /**
     * **An end before its start is refused.** The second sentence, and the one
     * a client meets by subtracting where it meant to add.
     */
    public function testAnEndBeforeItsStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                new Property('DTSTART', self::LATER_IN_UTC),
                new Property('DTEND', self::IN_UTC),
            ])),
        );
    }

    /**
     * 📌 **And so is an end at its start**, "later in time" admitting no tie.
     */
    public function testAnEndAtItsStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                new Property('DTSTART', self::IN_UTC),
                new Property('DTEND', self::IN_UTC),
            ])),
        );
    }

    /**
     * **Two dates naming one day are refused too**, §3.6.1 having it that the
     * anniversary type spans more than one date where it spans several.
     */
    public function testAnAllDayEventEndingOnItsOwnDayIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                self::dated('DTSTART', self::A_DATE),
                self::dated('DTEND', self::A_DATE),
            ])),
        );
    }

    /**
     * **A to-do due before it starts is refused**, §3.8.2.3 saying so in its
     * own words.
     */
    public function testADueBeforeItsStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VTODO/DUE',
                'A DUE is later in time than its DTSTART (RFC 5545 §3.8.2.3).',
            ],
            $this->findingsIn(self::todo([
                new Property('DTSTART', self::LATER_IN_UTC),
                new Property('DUE', self::IN_UTC),
            ])),
        );
    }

    /**
     * **The order is asked of a free/busy component as well.** §3.8.2.2 says
     * that one sentence a second time where it describes what the two bounds
     * mean "Within the "VFREEBUSY" calendar component".
     */
    public function testAFreeBusyEndingBeforeItBeganIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VFREEBUSY/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::componentOf('VFREEBUSY', [
                new Property('DTSTART', self::LATER_IN_UTC),
                new Property('DTEND', self::IN_UTC),
            ])),
        );
    }

    /**
     * **And one in order is nothing to report.**
     */
    public function testAFreeBusyInOrderIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::componentOf('VFREEBUSY', [
            new Property('DTSTART', self::IN_UTC),
            new Property('DTEND', self::LATER_IN_UTC),
        ])));
    }

    /**
     * **And a free/busy component is asked nothing else.** §3.8.2.2 writes the
     * two sentences about the value type and the local time where it describes
     * the property "Within the "VEVENT" calendar component"; the paragraph
     * about a free/busy component says the one about the order and no more.
     * What is wrong with a floating start there is that it is floating, which
     * §3.8.2.4 says in its own words, and the finding says so and nothing
     * about the end.
     */
    public function testAFreeBusyIsAskedOnlyWhatItsOwnParagraphSays(): void
    {
        $findings = $this->findingsIn(self::componentOf('VFREEBUSY', [
            new Property('DTSTART', self::FLOATING),
            self::dated('DTEND', self::THE_NEXT_DAY),
        ]));

        self::assertNotContains(
            [
                Severity::Error,
                'VCALENDAR/VFREEBUSY/DTEND',
                'A DTEND has the same value type as its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $findings,
        );
        self::assertNotContains(
            [
                Severity::Error,
                'VCALENDAR/VFREEBUSY/DTEND',
                'A DTEND is a date with local time if and only if its DTSTART is (RFC 5545 §3.8.2.2).',
            ],
            $findings,
        );
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VFREEBUSY/DTSTART',
                'A DTSTART in a VFREEBUSY is specified in UTC time (RFC 5545 §3.8.2.4).',
            ],
            $findings,
        );
    }

    /**
     * 📌 **A `Z` is read before a `TZID`.** §3.3.5: "The "TZID" property
     * parameter MUST NOT be applied to DATE-TIME properties whose time values
     * are specified in UTC." A value carrying both says where it stands twice,
     * and the half the memo admits is the half that decides — so this start is
     * in UTC, the two bounds stand in one frame, and the end is too early.
     */
    public function testAUtcValueCarryingAZoneIsReadAsUtc(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                self::zoned('DTSTART', self::LATER_IN_UTC),
                new Property('DTEND', self::IN_UTC),
            ])),
        );
    }

    /**
     * 📌 **Two zones are compared through the zones themselves.** Both
     * values are a date with local time and a zone reference, so the two
     * sentences about the type and the form are satisfied — and the third one
     * is about moments: 18:00 in Berlin on that day is 17:00 UTC and 08:00 in
     * New York is 13:00 UTC, so this event ends four hours before it begins.
     *
     * Green before 29.12.2026 because the two were not compared at all; the
     * reading of a zone is what makes the sentence reach them.
     */
    public function testTwoValuesInDifferentZonesAreComparedAsMoments(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $this->findingsIn(self::event([
                self::zoned('DTSTART', '20260301T180000'),
                self::zoned('DTEND', '20260301T080000', 'America/New_York'),
            ])),
        );
    }

    /**
     * **A value nobody can read is another sentence's business.** A comparison
     * needs two values to compare, and what a `DATE-TIME` looks like is this
     * section's own grammar: ";Value MUST match value type".
     *
     * Green with an empty list until 29.12.2026, because **no** sentence asked
     * the form of these two. Now one does — {@see AValueThatMatchedNoTypeTest}
     * — and this case holds that the order is still not among them.
     */
    public function testAnEndNobodyCanReadIsNotComparedHere(): void
    {
        $said = $this->findingsIn(self::event([
            new Property('DTSTART', self::IN_UTC),
            new Property('DTEND', 'tomorrow'),
        ]));

        self::assertNotContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'A DTEND is later in time than its DTSTART (RFC 5545 §3.8.2.2).',
            ],
            $said,
        );
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DTEND',
                'Every DTEND value matches the type it declares (RFC 5545 §3.8.2.2).',
            ],
            $said,
        );
    }

    /**
     * **An hour beside a date is refused.** §3.8.2.5: "When the "DURATION"
     * property relates to a "DTSTART" property that is specified as a DATE
     * value, then the "DURATION" property MUST be specified as a "dur-day" or
     * "dur-week" value." An hour added to a date is an hour added to midnight
     * in whichever zone the reader happened to choose.
     */
    public function testAnHourBesideADateStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DURATION',
                'A DURATION beside a DTSTART of value type DATE is a dur-day or a dur-week value '
                . '(RFC 5545 §3.8.2.5).',
            ],
            $this->findingsIn(self::event([
                self::dated('DTSTART', self::A_DATE),
                new Property('DURATION', 'PT1H'),
            ])),
        );
    }

    /**
     * **A day is a `dur-day` value.**
     */
    public function testADayBesideADateStartIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([
            self::dated('DTSTART', self::A_DATE),
            new Property('DURATION', 'P1D'),
        ])));
    }

    /**
     * **And a week is a `dur-week` value**, which §3.3.6's grammar makes an
     * alternative to `dur-date` rather than a part of it.
     */
    public function testAWeekBesideADateStartIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([
            self::dated('DTSTART', self::A_DATE),
            new Property('DURATION', 'P1W'),
        ])));
    }

    /**
     * **A day and an hour is neither.** `dur-day = 1*DIGIT "D"` is the whole
     * production, and `P1DT1H` is a `dur-date` — the two sentences name the
     * day and the week and no third thing.
     */
    public function testADayAndAnHourBesideADateStartIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VEVENT/DURATION',
                'A DURATION beside a DTSTART of value type DATE is a dur-day or a dur-week value '
                . '(RFC 5545 §3.8.2.5).',
            ],
            $this->findingsIn(self::event([
                self::dated('DTSTART', self::A_DATE),
                new Property('DURATION', 'P1DT1H'),
            ])),
        );
    }

    /**
     * **Beside a date-time the sentence says nothing**, its condition being
     * the value type of the start.
     */
    public function testAnHourBesideADateTimeStartIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([
            new Property('DTSTART', self::IN_UTC),
            new Property('DURATION', 'PT1H'),
        ])));
    }

    /**
     * **A to-do is held to it as well**, §3.8.2.5 naming the property and the
     * relation rather than a kind of component.
     */
    public function testAnHourBesideADateStartInATodoIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/VTODO/DURATION',
                'A DURATION beside a DTSTART of value type DATE is a dur-day or a dur-week value '
                . '(RFC 5545 §3.8.2.5).',
            ],
            $this->findingsIn(self::todo([
                self::dated('DTSTART', self::A_DATE),
                new Property('DURATION', 'PT1H'),
            ])),
        );
    }

    /**
     * **An alarm's delay is not measured from a date.** §3.8.2.5 speaks of a
     * `DURATION` that "relates to a "DTSTART" property", and the one in a
     * `VALARM` relates to a `REPEAT`: the alarm has no start of its own, and
     * the event's is none of that sentence's business.
     */
    public function testAnAlarmDelayBesideADateStartIsNotRefused(): void
    {
        $event = self::event([
            self::dated('DTSTART', self::A_DATE),
            self::dated('DTEND', self::THE_NEXT_DAY),
        ]);
        $alarm = new Component('VALARM');

        $alarm->add(new Property('ACTION', 'DISPLAY'));
        $alarm->add(new Property('DESCRIPTION', 'Ring'));
        $alarm->add(new Property('TRIGGER', '-PT15M'));
        $alarm->add(new Property('REPEAT', '2'));
        $alarm->add(new Property('DURATION', 'PT5M'));
        $event->add($alarm);

        self::assertSame([], $this->findingsIn($event));
    }

    /**
     * What the validator said about a component in a sound calendar: the
     * severity, the place and the sentence.
     *
     * @return list<array{Severity, string, string}>
     */
    private function findingsIn(Component $component): array
    {
        $calendar = new Component('VCALENDAR');

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(new Property('PRODID', '-//davServices//EN'));
        $calendar->add($component);

        $said = [];

        foreach ((new Validator())->check($calendar) as $finding) {
            $said[] = [$finding->severity(), $finding->where(), $finding->message()];
        }

        return $said;
    }

    /**
     * An event with the properties §3.6.1 requires and whatever this case
     * writes beside them.
     *
     * @param list<Property> $properties
     */
    private static function event(array $properties): Component
    {
        return self::componentOf('VEVENT', $properties);
    }

    /**
     * A to-do with the properties §3.6.2 requires and whatever this case
     * writes beside them.
     *
     * @param list<Property> $properties
     */
    private static function todo(array $properties): Component
    {
        return self::componentOf('VTODO', $properties);
    }

    /**
     * @param non-empty-string $kind
     * @param list<Property> $properties
     */
    private static function componentOf(string $kind, array $properties): Component
    {
        $component = new Component($kind);

        $component->add(new Property('DTSTAMP', self::IN_UTC));
        $component->add(new Property('UID', 'one@example.com'));

        foreach ($properties as $property) {
            $component->add($property);
        }

        return $component;
    }

    /**
     * The same property with `VALUE=DATE` on it, which is how §3.2.20 says a
     * value type that is not the default.
     *
     * @param non-empty-string $name
     */
    private static function dated(string $name, string $value): Property
    {
        $property = new Property($name, $value);

        $property->add(new Parameter('VALUE', ['DATE']));

        return $property;
    }

    /**
     * The same property with a `TZID` on it: §3.3.5's third form, a date with
     * local time and a time zone reference.
     *
     * @param non-empty-string $name
     */
    private static function zoned(string $name, string $value, string $zone = 'Europe/Berlin'): Property
    {
        $property = new Property($name, $value);

        $property->add(new Parameter('TZID', [$zone]));

        return $property;
    }
}
