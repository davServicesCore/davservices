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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for an identifier naming a day its series never had. P3-40.
 *
 * **The third sentence of §3.8.4.4, and the last one of §3.8 this library had
 * not read.** P3-29 asked the two sentences about the *form* of the value;
 * this one asks the value itself:
 *
 * > If the value of the "DTSTART" property is a DATE type value, then the
 * > value MUST be the calendar date for the recurrence instance.
 *
 * ## Which day, not which form
 *
 * The sentence could be read as saying the value is **a** calendar date,
 * which the `Value Type` paragraph four paragraphs above it has already said:
 * "This property MUST have the same value type as the 'DTSTART' property
 * contained within the recurring component." A reading that makes one MUST
 * say what another MUST has already said is the weaker of the two, and the
 * memo's own next sentence settles it by standing in parallel: "The DATE-TIME
 * value is set to the time when the **original recurrence instance** would
 * occur". The pair says which moment the value names, each for one of the two
 * value types, and the Purpose paragraph says it a third time: "The property
 * value is the original value of the 'DTSTART' property of the recurrence
 * instance."
 *
 * So the day has to be one the recurrence set has, and the recurrence set is
 * {@see \DavServices\VObject\Recur\ExpandedSet}'s answer — gathered from the
 * start, the rules and the `RDATE`s and then thinned by the `EXDATE`s, which
 * is §3.8.5.1's paragraph word for word.
 *
 * ## The decisions
 *
 * 📌 **Only where the start is a `DATE`.** The DATE-TIME sentence beside it
 * carries no key word of §2's at all, where this one carries a capital MUST,
 * and the Purpose sentence that says the same for both is a statement rather
 * than a requirement. A timed series whose override names a moment the rule
 * never generated is left alone here, and
 * {@see \DavServices\VObject\Recur\ObjectSet} serves it as an instance in its
 * own right — reading an object and judging it being two jobs.
 *
 * 📌 **A day an `EXDATE` took out again is no day of the series.** §3.8.5.1
 * ends its paragraph with the exclusions — "and then excluding any start
 * DATE-TIME values specified by 'EXDATE' properties" — so what is left after
 * them is the set, and "The 'EXDATE' property can be used to exclude the
 * value specified in 'DTSTART'" puts even the first day inside that reach.
 *
 * 📌 **A `RANGE` does not excuse the day.** This section's own words for the
 * parameter are "the effective range of recurrence instances from the instance
 * specified by the 'RECURRENCE-ID' property value", and what it does to those
 * instances is that they are "rescheduled by the same time difference" — all
 * of it about an instance the identifier specifies. §3.2.13 says the same of a
 * property carrying no such parameter: "the default range is the single
 * instance specified by the recurrence identifier value of the property."
 * Neither of them says the value may name a day that is no instance at all.
 *
 * 📌 **And a set that cannot be walked that far says nothing.** R-CAL-08's
 * hard limit stops the expansion at
 * {@see \DavServices\VObject\Recur\Iterator::ITERATIONS}, and an identifier
 * past it is left alone rather than reported on a walk that never reached it. §3.8.5.3 asks the same silence of a rule
 * that cannot be read beside its start: "The recurrence set generated with a
 * 'DTSTART' property value not synchronized with the recurrence rule is
 * undefined", and nothing can be said about which days an undefined set has.
 */
#[CoversClass(Validator::class)]
final class ADayTheSeriesNeverHadTest extends TestCase
{
    /** A Tuesday, where the series of these cases begins. */
    private const FIRST_DAY = '20261215';

    /** The Tuesday after it, which a weekly series has. */
    private const THE_NEXT_TUESDAY = '20261222';

    /** The Thursday between the two, which it has not. */
    private const THE_THURSDAY_BETWEEN = '20261217';

    /** The sentence, in the words §3.8.4.4 writes it. */
    private const OF_NO_INSTANCE =
        'A RECURRENCE-ID on a series of dates is the calendar date of one of its instances (RFC 5545 §3.8.4.4).';

    /** The grammar's own sentence, which P3-37 reports (#281). */
    private const OF_ANOTHER_TYPE_THAN_DECLARED =
        'Every RECURRENCE-ID value matches the type it declares (RFC 5545 §3.8.4.4).';

    /** The first of the two sentences P3-29 reports. */
    private const OF_ANOTHER_TYPE_THAN_THE_START =
        'A RECURRENCE-ID has the same value type as the DTSTART it identifies (RFC 5545 §3.8.4.4).';

    /** And the second of them. */
    private const OF_ANOTHER_FORM =
        'A RECURRENCE-ID is a date with local time if and only if the DTSTART it identifies is '
        . '(RFC 5545 §3.8.4.4).';

    /**
     * **A Thursday out of a series of Tuesdays.** The plainest breach of the
     * sentence, and the one a client makes by writing the day it moved the
     * instance **to** where the memo asks for the day it moved it **from**.
     */
    public function testADayTheWeeklySeriesSkipsIsRefused(): void
    {
        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE]],
            $this->findingsIn(
                self::series('FREQ=WEEKLY'),
                self::override(self::THE_THURSDAY_BETWEEN),
            ),
        );
    }

    /**
     * **And the Tuesday after it is a day the series has**, which is what an
     * override names when it is written as §3.8.4.4 asks.
     */
    public function testADayTheSeriesGeneratesIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series('FREQ=WEEKLY'),
            self::override(self::THE_NEXT_TUESDAY),
        ));
    }

    /**
     * **The first day of the series is one of its instances.** §3.8.5.1 says
     * so twice over: the set is generated "by considering the initial
     * 'DTSTART' property along with" the rest, and "The 'DTSTART' property
     * defines the first instance in the recurrence set."
     */
    public function testTheFirstDayOfTheSeriesIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series('FREQ=WEEKLY'),
            self::override(self::FIRST_DAY),
        ));
    }

    /**
     * **A day before the series begins is a day it never had**, the set being
     * walked from its start and nothing standing before that.
     */
    public function testADayBeforeTheSeriesBeginsIsRefused(): void
    {
        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE]],
            $this->findingsIn(
                self::series('FREQ=WEEKLY'),
                self::override('20261208'),
            ),
        );
    }

    /**
     * **And a day after a counted series ends is another**, where the walk
     * runs out instead of passing the day asked about.
     */
    public function testADayAfterACountedSeriesEndsIsRefused(): void
    {
        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE]],
            $this->findingsIn(
                self::series('FREQ=WEEKLY;COUNT=3'),
                self::override('20270115'),
            ),
        );
    }

    /**
     * **A series with no rule at all has exactly one day.** §3.8.5.1's set is
     * gathered from the start as well as the rules, so a component carrying
     * neither an `RRULE` nor an `RDATE` still has the instance its `DTSTART`
     * names — and no other.
     */
    public function testASeriesWithNoRuleAtAllHasOneDay(): void
    {
        $series = self::componentOf('VEVENT', [self::dated('DTSTART', self::FIRST_DAY)]);

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE]],
            $this->findingsIn($series, self::override(self::THE_THURSDAY_BETWEEN)),
        );
    }

    /**
     * **A day an `RDATE` puts in the set is a day of the series**, the memo
     * gathering the set from "any of the specified 'RRULE' and 'RDATE'
     * properties".
     */
    public function testADayAnRdateAddsIsNotRefused(): void
    {
        $series = self::componentOf('VEVENT', [
            self::dated('DTSTART', self::FIRST_DAY),
            self::dated('RDATE', self::THE_THURSDAY_BETWEEN),
        ]);

        self::assertSame([], $this->findingsIn($series, self::override(self::THE_THURSDAY_BETWEEN)));
    }

    /**
     * 📌 **And the day of an instance is the day it is written on.** An
     * `RDATE` may name a moment where the series' own start names a day, and
     * the sentence asks for "the calendar date for the recurrence instance"
     * rather than for the instance's own writing of it — so an identifier
     * naming that calendar date names the instance the `RDATE` put there.
     */
    public function testADayAnRdateNamesAsAMomentIsStillThatDay(): void
    {
        $moment = new Property('RDATE', '20261217T120000Z');

        $moment->add(new Parameter('VALUE', ['DATE-TIME']));

        $series = self::componentOf('VEVENT', [self::dated('DTSTART', self::FIRST_DAY), $moment]);

        self::assertSame([], $this->findingsIn($series, self::override(self::THE_THURSDAY_BETWEEN)));
    }

    /**
     * 📌 **And a day an `EXDATE` took out again is not.** The same paragraph
     * ends by "excluding any start DATE-TIME values specified by 'EXDATE'
     * properties", so the day the rule generated is not in the set the
     * identifier has to name.
     */
    public function testADayAnExdateTookOutAgainIsRefused(): void
    {
        $series = self::series('FREQ=WEEKLY');

        $series->add(self::dated('EXDATE', self::THE_NEXT_TUESDAY));

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE]],
            $this->findingsIn($series, self::override(self::THE_NEXT_TUESDAY)),
        );
    }

    /**
     * **A day far along an endless series is still one of its days**, which
     * the walk reaches by walking: a daily rule from this series' start has
     * the first of June next year, a hundred and sixty-eight days on.
     */
    public function testADayFarAlongAnEndlessSeriesIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series('FREQ=DAILY'),
            self::override('20270601'),
        ));
    }

    /**
     * 📌 **And a day no walk can reach is passed over.** R-CAL-08's hard
     * limit ends the expansion long before a daily rule has counted the
     * thirty-three years to this one, and a walk that never reached the day
     * has seen nothing to report.
     */
    public function testADayNoWalkCanReachIsPassedOver(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series('FREQ=DAILY'),
            self::override('20600101'),
        ));
    }

    /**
     * 📌 **A timed series is asked nothing here.** The sentence beside this
     * one — "The DATE-TIME value is set to the time when the original
     * recurrence instance would occur" — carries no key word of §2's, so a
     * moment the rule never generated is not refused at the gate.
     */
    public function testATimedSeriesIsAskedNothingHere(): void
    {
        $series = self::componentOf('VEVENT', [
            new Property('DTSTART', '20261215T120000Z'),
            new Property('RRULE', 'FREQ=WEEKLY'),
        ]);
        $override = self::componentOf('VEVENT', [
            new Property('RECURRENCE-ID', '20261217T120000Z'),
            new Property('DTSTART', '20261217T120000Z'),
        ]);

        self::assertSame([], $this->findingsIn($series, $override));
    }

    /**
     * 📌 **And asked nothing of a day beside a timed series either.** This is
     * the case that holds the condition: the identifier is a calendar date and
     * names a Thursday the weekly series never had, and the sentence still
     * says nothing of it, because the value type it names is the `DTSTART`'s
     * and that one is counted in moments. The sentence it does break — the
     * value type it declares against the series' — is reported alone.
     */
    public function testATimedSeriesIsAskedNothingHereEvenOfADay(): void
    {
        $series = self::componentOf('VEVENT', [
            new Property('DTSTART', '20261215T120000Z'),
            new Property('RRULE', 'FREQ=WEEKLY'),
        ]);

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE_THAN_THE_START]],
            $this->findingsIn($series, self::override(self::THE_THURSDAY_BETWEEN)),
        );
    }

    /**
     * **An identifier in no form at all is left to the sentence that reads
     * it.** §3.8.4.4's grammar carries ";Value MUST match value type", which
     * P3-37 reports; a value that is no date names no day, and saying so
     * twice would make two faults out of one.
     */
    public function testAnIdentifierInNoFormAtAllIsAskedNothingHere(): void
    {
        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE_THAN_DECLARED]],
            $this->findingsIn(self::series('FREQ=WEEKLY'), self::componentOf('VEVENT', [
                self::dated('RECURRENCE-ID', 'garbage'),
                self::dated('DTSTART', self::THE_THURSDAY_BETWEEN),
            ])),
        );
    }

    /**
     * **And an identifier naming a moment beside a series of days is left to
     * the first sentence**, which is the one it breaks: a `DATE-TIME` is not
     * the value type of a `DTSTART` that is a `DATE`.
     */
    public function testAnIdentifierNamingAMomentIsAskedNothingHere(): void
    {
        $override = self::componentOf('VEVENT', [
            new Property('RECURRENCE-ID', '20261217T120000Z'),
            self::dated('DTSTART', self::THE_THURSDAY_BETWEEN),
        ]);

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE_THAN_THE_START]],
            $this->findingsIn(self::series('FREQ=WEEKLY'), $override),
        );
    }

    /**
     * **A series whose rule cannot be read has no days to compare with.**
     * `FREQ=NEVER` is no `freq` of §3.3.10's, so the set cannot be gathered
     * at all, and an identifier is not told it misses a day of a series
     * nobody can work out.
     *
     * **What is said instead is said about the rule**, since P3-42: the one
     * finding names the `RRULE`, and the identifier beside it is asked
     * nothing. That is the whole claim of this case — the sentence about which
     * day an identifier may name says nothing where there is no series to
     * name a day of.
     */
    public function testASeriesWhoseRuleCannotBeReadIsAskedNothing(): void
    {
        self::assertSame(
            [[
                Severity::Error,
                'VCALENDAR/VEVENT/RRULE',
                'Every RRULE value matches the RECUR grammar (RFC 5545 §3.3.10).',
            ]],
            $this->findingsIn(self::series('FREQ=NEVER'), self::override(self::THE_THURSDAY_BETWEEN)),
        );
    }

    /**
     * 📌 **And a rule that does not go with its start is the same silence.**
     * An hourly rule on a day has no hour to step by, and §3.8.5.3 names the
     * outcome itself: "The recurrence set generated with a 'DTSTART' property
     * value not synchronized with the recurrence rule is undefined."
     */
    public function testARuleThatDoesNotGoWithItsStartIsAskedNothing(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series('FREQ=HOURLY'),
            self::override(self::THE_THURSDAY_BETWEEN),
        ));
    }

    /**
     * 📌 **A `RANGE` does not excuse the day.** The parameter carries "the
     * effective range of recurrence instances from the instance specified by
     * the 'RECURRENCE-ID' property value" — an instance the identifier
     * specifies, which a day the series never had is not.
     */
    public function testARangeDoesNotExcuseTheDay(): void
    {
        $identifier = self::dated('RECURRENCE-ID', self::THE_THURSDAY_BETWEEN);

        $identifier->add(new Parameter('RANGE', ['THISANDFUTURE']));

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE]],
            $this->findingsIn(
                self::series('FREQ=WEEKLY'),
                self::componentOf('VEVENT', [$identifier, self::dated('DTSTART', self::THE_THURSDAY_BETWEEN)]),
            ),
        );
    }

    /**
     * 📌 **An identifier that forgot its `VALUE=DATE` is asked which day it
     * names all the same**, the sentence naming one value type and it being
     * the `DTSTART`'s. The three sentences such a value breaks about its form
     * are reported beside this one, and none of them is this one's business.
     */
    public function testAnIdentifierThatForgotItsValueDateIsAskedWhichDay(): void
    {
        $override = self::componentOf('VEVENT', [
            new Property('RECURRENCE-ID', self::THE_THURSDAY_BETWEEN),
            self::dated('DTSTART', self::THE_THURSDAY_BETWEEN),
        ]);

        self::assertSame(
            [
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE_THAN_DECLARED],
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE_THAN_THE_START],
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_FORM],
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE],
            ],
            $this->findingsIn(self::series('FREQ=WEEKLY'), $override),
        );
    }

    /**
     * **And told nothing here where the day is one the series has.** This is
     * the case that tells the reading apart from its neighbour: the day is
     * the whole of what this sentence asks, so a value that names one and
     * declares the wrong type is left to the three sentences about its form.
     */
    public function testAnIdentifierThatForgotItsValueDateOnARightDayIsNotRefusedHere(): void
    {
        $override = self::componentOf('VEVENT', [
            new Property('RECURRENCE-ID', self::THE_NEXT_TUESDAY),
            self::dated('DTSTART', self::THE_NEXT_TUESDAY),
        ]);

        self::assertSame(
            [
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE_THAN_DECLARED],
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE_THAN_THE_START],
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_FORM],
            ],
            $this->findingsIn(self::series('FREQ=WEEKLY'), $override),
        );
    }

    /**
     * **Every kind that recurs is asked the same**, §3.8.4.4 naming the three:
     * "a specific instance of a recurring 'VEVENT', 'VTODO', or 'VJOURNAL'
     * calendar component".
     *
     * @param non-empty-string $kind
     */
    #[DataProvider('whatRecurs')]
    public function testEveryKindThatRecursIsAskedTheSame(string $kind): void
    {
        $series = self::componentOf($kind, [
            self::dated('DTSTART', self::FIRST_DAY),
            new Property('RRULE', 'FREQ=WEEKLY'),
        ]);
        $override = self::componentOf($kind, [
            self::dated('RECURRENCE-ID', self::THE_THURSDAY_BETWEEN),
            self::dated('DTSTART', self::THE_THURSDAY_BETWEEN),
        ]);

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/' . $kind . '/RECURRENCE-ID', self::OF_NO_INSTANCE]],
            $this->findingsIn($series, $override),
        );
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function whatRecurs(): iterable
    {
        yield 'an event' => ['VEVENT'];

        yield 'a to-do' => ['VTODO'];

        yield 'a journal' => ['VJOURNAL'];
    }

    /**
     * **Every override is asked, not the first one**, which is what a
     * validator is for: somebody repairing a file wants the list.
     */
    public function testASecondOverrideIsAskedAsWell(): void
    {
        self::assertSame(
            [
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE],
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_NO_INSTANCE],
            ],
            $this->findingsIn(
                self::series('FREQ=WEEKLY'),
                self::override(self::THE_THURSDAY_BETWEEN),
                self::override('20261218'),
            ),
        );
    }

    /**
     * What the validator said about these components in a sound calendar: the
     * severity, the place and the sentence.
     *
     * @return list<array{Severity, string, string}>
     */
    private function findingsIn(Component ...$components): array
    {
        $calendar = new Component('VCALENDAR');

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(new Property('PRODID', '-//davServices//EN'));

        foreach ($components as $component) {
            $calendar->add($component);
        }

        $said = [];

        foreach ((new Validator())->check($calendar) as $finding) {
            $said[] = [$finding->severity(), $finding->where(), $finding->message()];
        }

        return $said;
    }

    /**
     * The component that defines the series: an all-day event with the
     * properties §3.6.1 requires and the rule this case names.
     */
    private static function series(string $rule): Component
    {
        return self::componentOf('VEVENT', [
            self::dated('DTSTART', self::FIRST_DAY),
            new Property('RRULE', $rule),
        ]);
    }

    /**
     * And one that overrides the instance of that day, which RFC 4791 §4.1
     * tells apart from the series by its `RECURRENCE-ID`.
     */
    private static function override(string $day): Component
    {
        return self::componentOf('VEVENT', [
            self::dated('RECURRENCE-ID', $day),
            self::dated('DTSTART', $day),
        ]);
    }

    /**
     * @param non-empty-string $kind
     * @param list<Property> $properties
     */
    private static function componentOf(string $kind, array $properties): Component
    {
        $component = new Component($kind);

        $component->add(new Property('DTSTAMP', '20261201T000000Z'));
        $component->add(new Property('UID', 'weekly@example.com'));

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
}
