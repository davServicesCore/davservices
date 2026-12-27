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
 * Test list for what a recurrence identifier owes the series it names. P3-29.
 *
 * **The same two sentences as P3-28, about a third property.** §3.8.2.2 asks
 * a `DTEND` to agree with its own component's `DTSTART`; §3.8.4.4 asks a
 * `RECURRENCE-ID` to agree with the `DTSTART` of **another** component — the
 * one it is an instance of:
 *
 * > This property MUST have the same value type as the "DTSTART" property
 * > contained within the recurring component. Furthermore, this property MUST
 * > be specified as a date with local time if and only if the "DTSTART"
 * > property contained within the recurring component is specified as a date
 * > with local time.
 *
 * ## The one sentence this house read two ways
 *
 * `Recur\ObjectSet` has refused a mismatched identifier since P4-09, and it
 * read "a date with local time" as **anything but UTC**, which puts §3.3.5's
 * third form on the same side as its first. P3-28 read the same words the
 * other way, and §3.3.5 says which is right where it names the first form:
 *
 * > FORM #1: DATE WITH LOCAL TIME  The date with local time form is simply a
 * > DATE-TIME value that **does not contain the UTC designator nor does it
 * > reference a time zone**.
 *
 * So a value carrying a `TZID` is not "a date with local time" — it is
 * "FORM #3: DATE WITH LOCAL TIME AND TIME ZONE REFERENCE", which the memo
 * names as a form of its own. A series written in `Europe/Berlin` whose
 * override carries a floating identifier breaks the sentence, and until this
 * chunk nothing in this library said so.
 *
 * ## The decisions
 *
 * 📌 **A fixed time is not compared with a fixed time.** Where one value
 * carries a `Z` and the other a `TZID`, neither is a date with local time, so
 * the "if and only if" is met — §3.3.5 puts both on the same side itself: "To
 * properly communicate a fixed time in a property value, either UTC time or
 * local time with time zone reference MUST be specified." The sentence keeps
 * a floating value apart from a fixed one; it says nothing to keep two fixed
 * ones apart.
 *
 * 📌 **Which zone each of them names is another question.** Two identifiers
 * naming two zones meet both sentences, and which moment either of them is
 * belongs to §3.2.19's row rather than to these words.
 *
 * 📌 **The series is the component with the same `UID` and no identifier of
 * its own.** RFC 4791 §4.1 gives the two words — a "master" recurring
 * component "does not contain any RECURRENCE-ID property", and an overridden
 * instance does — and §3.8.4.4 pairs them by the `UID`: the property "is used
 * in conjunction with the 'UID' and 'SEQUENCE' properties to identify a
 * specific instance". So a component carrying no `UID` is asked nothing here,
 * a missing one being §3.6.1's finding and not this one's.
 */
#[CoversClass(Validator::class)]
final class AnIdentifierThatMissedItsStartTest extends TestCase
{
    /** §3.3.5's second form, the value with a `Z` on the end. */
    private const IN_UTC = '20260301T100000Z';

    /** A week later in the same form: the instance an override names. */
    private const A_WEEK_LATER_IN_UTC = '20260308T100000Z';

    /** The same wall clock an hour on, where an override moves its instance. */
    private const AN_HOUR_LATER_IN_UTC = '20260308T110000Z';

    /** §3.3.5's first form: a wall clock with no zone at all. */
    private const FLOATING = '20260301T100000';

    private const A_WEEK_LATER_FLOATING = '20260308T100000';

    private const A_DATE = '20260301';

    private const A_WEEK_LATER_AS_A_DATE = '20260308';

    /** The sentence about the value type, in the words §3.8.4.4 writes it. */
    private const OF_ANOTHER_TYPE =
        'A RECURRENCE-ID has the same value type as the DTSTART it identifies (RFC 5545 §3.8.4.4).';

    /** And the one about the form of the time, said in the same breath. */
    private const OF_ANOTHER_FORM =
        'A RECURRENCE-ID is a date with local time if and only if the DTSTART it identifies is '
        . '(RFC 5545 §3.8.4.4).';

    /**
     * **A day cannot name an instance of a series counted in moments.** The
     * first sentence, and the one a client breaks by writing
     * `RECURRENCE-ID;VALUE=DATE` against a timed series: the override then
     * matches no instance at all.
     */
    public function testAnIdentifierTypedAsADateBesideATimedSeriesIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE],
            $this->findingsIn(
                self::series([new Property('DTSTART', self::IN_UTC)]),
                self::override([
                    self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE),
                    new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC),
                ]),
            ),
        );
    }

    /**
     * **And a moment cannot name an instance of a series counted in days.**
     * The same sentence from the other side.
     */
    public function testAnIdentifierTypedAsADateTimeBesideASeriesOfDaysIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE],
            $this->findingsIn(
                self::series([self::dated('DTSTART', self::A_DATE)]),
                self::override([
                    new Property('RECURRENCE-ID', self::A_WEEK_LATER_IN_UTC),
                    self::dated('DTSTART', self::A_WEEK_LATER_AS_A_DATE),
                ]),
            ),
        );
    }

    /**
     * **An identifier of the series' own value type is what the sentence
     * asks**, and RFC 4791 §4.1's own example is exactly that: a weekly
     * meeting with one instance moved an hour later.
     */
    public function testAnIdentifierOfTheSameValueTypeIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series([new Property('DTSTART', self::IN_UTC)]),
            self::override([
                new Property('RECURRENCE-ID', self::A_WEEK_LATER_IN_UTC),
                new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC),
            ]),
        ));
    }

    /**
     * **A floating identifier beside a series in a zone is refused**, which is
     * the reading this chunk settles. §3.3.5 defines its first form as one
     * that "does not contain the UTC designator nor does it reference a time
     * zone", so a `TZID` puts a value in the third form and out of the first:
     * one of these two is a date with local time and the other is not.
     */
    public function testAFloatingIdentifierBesideASeriesInAZoneIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_FORM],
            $this->findingsIn(
                self::series([self::zoned('DTSTART', self::FLOATING)]),
                self::override([
                    new Property('RECURRENCE-ID', self::A_WEEK_LATER_FLOATING),
                    self::zoned('DTSTART', self::A_WEEK_LATER_FLOATING),
                ]),
            ),
        );
    }

    /**
     * **And an identifier in a zone beside a floating series is refused too**,
     * the sentence binding both ways round.
     */
    public function testAnIdentifierInAZoneBesideAFloatingSeriesIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_FORM],
            $this->findingsIn(
                self::series([new Property('DTSTART', self::FLOATING)]),
                self::override([
                    self::zoned('RECURRENCE-ID', self::A_WEEK_LATER_FLOATING),
                    new Property('DTSTART', self::A_WEEK_LATER_FLOATING),
                ]),
            ),
        );
    }

    /**
     * **A floating identifier beside a series in UTC is refused**, the plainest
     * reading of the sentence and the one this library already made.
     */
    public function testAFloatingIdentifierBesideASeriesInUtcIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_FORM],
            $this->findingsIn(
                self::series([new Property('DTSTART', self::IN_UTC)]),
                self::override([
                    new Property('RECURRENCE-ID', self::A_WEEK_LATER_FLOATING),
                    new Property('DTSTART', self::A_WEEK_LATER_IN_UTC),
                ]),
            ),
        );
    }

    /**
     * 📌 **Two values that both name a zone are one form**, whichever zones
     * they name: neither is a date with local time, so the "if and only if" is
     * met on both sides. Which moment either of them is belongs to §3.2.19.
     */
    public function testTwoValuesThatBothNameAZoneAreOneForm(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series([self::zoned('DTSTART', self::FLOATING)]),
            self::override([
                self::zoned('RECURRENCE-ID', self::A_WEEK_LATER_FLOATING, 'America/New_York'),
                self::zoned('DTSTART', self::A_WEEK_LATER_FLOATING, 'America/New_York'),
            ]),
        ));
    }

    /**
     * 📌 **And a fixed time is not compared with a fixed time.** §3.3.5 puts
     * UTC and a zone reference on one side itself — "To properly communicate a
     * fixed time in a property value, either UTC time or local time with time
     * zone reference MUST be specified." — and this sentence keeps a floating
     * value apart from a fixed one, not two fixed ones from each other.
     */
    public function testAnIdentifierInUtcBesideASeriesInAZoneIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series([self::zoned('DTSTART', self::FLOATING)]),
            self::override([
                new Property('RECURRENCE-ID', self::A_WEEK_LATER_IN_UTC),
                self::zoned('DTSTART', self::A_WEEK_LATER_FLOATING),
            ]),
        ));
    }

    /**
     * **A date is no date with local time**, so a series of days and an
     * identifier naming a day meet the second sentence as well as the first.
     */
    public function testTwoDatesAreAskedNothingAboutALocalTime(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series([self::dated('DTSTART', self::A_DATE)]),
            self::override([
                self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE),
                self::dated('DTSTART', self::A_WEEK_LATER_AS_A_DATE),
            ]),
        ));
    }

    /**
     * **A component with no identifier overrides nothing**, and the series
     * itself is never compared with its own start.
     */
    public function testAComponentWithNoIdentifierIsAskedNothing(): void
    {
        self::assertSame([], $this->findingsIn(
            self::series([self::zoned('DTSTART', self::FLOATING)]),
        ));
    }

    /**
     * **An override with no series in the object is asked nothing.** RFC 4791
     * §4.1 allows a resource to "just contain components that represent
     * 'overridden' instances … without also including the 'master' recurring
     * component", and §3.8.4.4 names what the comparison needs: "the 'DTSTART'
     * property contained within the recurring component". With no such
     * component there is nothing to compare with, and nothing to guess.
     */
    public function testAnIdentifierWithNoSeriesInTheObjectIsAskedNothing(): void
    {
        self::assertSame([], $this->findingsIn(
            self::override([
                self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE),
                new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC),
            ]),
        ));
    }

    /**
     * **And a series with no start of its own is asked nothing either**: the
     * sentence compares two values and there is only one. A to-do carries the
     * case, §3.6.2 asking no `DTSTART` of it where §3.6.1 asks one of an event.
     */
    public function testASeriesWithNoStartIsAskedNothing(): void
    {
        self::assertSame([], $this->findingsIn(
            self::componentOf('VTODO', []),
            self::componentOf('VTODO', [
                self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE),
            ]),
        ));
    }

    /**
     * **A component carrying another `UID` is another series.** Its start may
     * disagree with this identifier in every way without that being a word
     * against either of them.
     */
    public function testAComponentCarryingAnotherUidIsNotTheSeries(): void
    {
        $other = new Component('VEVENT');

        $other->add(new Property('DTSTAMP', self::IN_UTC));
        $other->add(new Property('UID', 'another@example.com'));
        $other->add(self::dated('DTSTART', self::A_DATE));
        $other->add(new Property('RRULE', 'FREQ=WEEKLY'));

        self::assertSame([], $this->findingsIn(
            $other,
            self::override([
                new Property('RECURRENCE-ID', self::A_WEEK_LATER_IN_UTC),
                new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC),
            ]),
        ));
    }

    /**
     * 📌 **An identifier on a component with no `UID` is asked nothing**, that
     * being what §3.8.4.4 pairs the two components by. The missing `UID` is
     * §3.6.1's finding, and reading a component with none as the instance of
     * every other one with none would make a second fault out of the first.
     */
    public function testAnIdentifierOnAComponentWithNoUidIsAskedNothing(): void
    {
        $namelessSeries = new Component('VEVENT');

        $namelessSeries->add(new Property('DTSTAMP', self::IN_UTC));
        $namelessSeries->add(new Property('DTSTART', self::IN_UTC));
        $namelessSeries->add(new Property('RRULE', 'FREQ=WEEKLY'));

        $namelessOverride = new Component('VEVENT');

        $namelessOverride->add(new Property('DTSTAMP', self::IN_UTC));
        $namelessOverride->add(self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE));
        $namelessOverride->add(new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC));

        self::assertSame(
            [
                [Severity::Error, 'VCALENDAR/VEVENT/UID', 'UID MUST be specified once, and is here 0 times.'],
                [Severity::Error, 'VCALENDAR/VEVENT/UID', 'UID MUST be specified once, and is here 0 times.'],
            ],
            $this->findingsIn($namelessSeries, $namelessOverride),
        );
    }

    /**
     * **A component with no `UID` standing beside the series is passed over.**
     * Its own missing `UID` is §3.6.1's finding, and the identifier two
     * components along is still compared with the series that carries one:
     * looking for the series means looking at everything beside it, including
     * what cannot be paired with anything.
     */
    public function testAComponentWithNoUidBesideTheSeriesIsPassedOver(): void
    {
        $nameless = new Component('VEVENT');

        $nameless->add(new Property('DTSTAMP', self::IN_UTC));
        $nameless->add(new Property('DTSTART', self::IN_UTC));

        self::assertSame(
            [
                [Severity::Error, 'VCALENDAR/VEVENT/UID', 'UID MUST be specified once, and is here 0 times.'],
                [Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE],
            ],
            $this->findingsIn(
                $nameless,
                self::series([new Property('DTSTART', self::IN_UTC)]),
                self::override([
                    self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE),
                    new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC),
                ]),
            ),
        );
    }

    /**
     * **A to-do is asked the same**, §3.8.4.4 naming the three kinds that
     * recur: "a specific instance of a recurring 'VEVENT', 'VTODO', or
     * 'VJOURNAL' calendar component".
     */
    public function testATodoIsAskedTheSame(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VTODO/RECURRENCE-ID', self::OF_ANOTHER_FORM],
            $this->findingsIn(
                self::componentOf('VTODO', [new Property('DTSTART', self::IN_UTC)]),
                self::componentOf('VTODO', [
                    new Property('RECURRENCE-ID', self::A_WEEK_LATER_FLOATING),
                ]),
            ),
        );
    }

    /**
     * **And a journal is the third of them.**
     */
    public function testAJournalIsAskedTheSame(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VJOURNAL/RECURRENCE-ID', self::OF_ANOTHER_TYPE],
            $this->findingsIn(
                self::componentOf('VJOURNAL', [new Property('DTSTART', self::IN_UTC)]),
                self::componentOf('VJOURNAL', [
                    self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE),
                ]),
            ),
        );
    }

    /**
     * **Every override is asked, not the first one.** Somebody repairing a
     * file wants the list, which is what the validator is for.
     */
    public function testASecondOverrideIsAskedToo(): void
    {
        $findings = $this->findingsIn(
            self::series([new Property('DTSTART', self::IN_UTC)]),
            self::override([
                new Property('RECURRENCE-ID', self::A_WEEK_LATER_IN_UTC),
                new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC),
            ]),
            self::override([
                self::dated('RECURRENCE-ID', self::A_WEEK_LATER_AS_A_DATE),
                new Property('DTSTART', self::AN_HOUR_LATER_IN_UTC),
            ]),
        );

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/RECURRENCE-ID', self::OF_ANOTHER_TYPE]],
            $findings,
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
     * The component that defines the series: an event with the properties
     * §3.6.1 requires, a weekly rule, and whatever this case writes beside
     * them.
     *
     * @param list<Property> $properties
     */
    private static function series(array $properties): Component
    {
        $component = self::componentOf('VEVENT', $properties);

        $component->add(new Property('RRULE', 'FREQ=WEEKLY'));

        return $component;
    }

    /**
     * And one that overrides an instance of it, which RFC 4791 §4.1 tells
     * apart from the series by the `RECURRENCE-ID` this case writes.
     *
     * @param list<Property> $properties
     */
    private static function override(array $properties): Component
    {
        return self::componentOf('VEVENT', $properties);
    }

    /**
     * @param non-empty-string $kind
     * @param list<Property> $properties
     */
    private static function componentOf(string $kind, array $properties): Component
    {
        $component = new Component($kind);

        $component->add(new Property('DTSTAMP', self::IN_UTC));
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

    /**
     * The same property with a `TZID` on it: §3.3.5's third form, a date with
     * local time **and a time zone reference**, which that section's first
     * form excludes by name.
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
