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
use DavServices\VObject\Property;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the values RFC 5545 names by number or by name. P3-27.
 *
 * **The second half of the gap §3.8's row describes.** Since P3-26 the
 * validator asks the eight sections that want a date with UTC time; what was
 * left was every other kind of form a section states of its own value. Two
 * sections state a range:
 *
 * > §3.8.1.8 (`PERCENT-COMPLETE`): The property value is a positive integer
 * > between 0 and 100.
 *
 * > §3.8.1.9 (`PRIORITY`): This priority is specified as an integer in the
 * > range 0 to 9. — and its grammar says it twice: `priovalue = integer ;Must
 * > be in the range [0..9]`.
 *
 * Two more name the value type and no range of their own, §3.8.6.2 (`REPEAT`)
 * and §3.8.7.4 (`SEQUENCE`), which leaves them the one the value type carries:
 *
 * > §3.3.8: The valid range for "integer" is -2147483648 to 2147483647.
 *
 * And one names a value instead of a number, §3.7.1: `calvalue = "GREGORIAN"`.
 *
 * ## Where the duty was left lying
 *
 * `Value\Integer` reads the grammar and refuses what will not fit in a PHP
 * integer, and it leaves every range alone **on purpose**: RFC 6350 §4.5 gives
 * the same grammar sixty-four bits where RFC 5545 §3.3.8 gives it thirty-two,
 * so which range applies depends on which file is in front of it. That is a
 * question about the format, and the memo's §3.3.8 row says in so many words
 * that it belongs with the validation — which is here, and which until today
 * did not ask it. `SEQUENCE:3000000000` was read, stored and served.
 *
 * 📌 **Zero is a percentage.** §3.8.1.8 writes "a positive integer between 0
 * and 100" and then, two sentences on, "A value of '0' indicates the to-do has
 * not yet been started." The section contradicts itself, and it is its own
 * later sentence that decides: the bound is 0, not 1.
 *
 * 📌 **A value that is no integer at all is the same finding**, as P3-26
 * decided for a value that is no date-time: these sections name one range of
 * one value type, and `PRIORITY:high` is outside it. A second finding saying
 * so would tell a client nothing it could act on differently.
 *
 * 📌 **No bound is invented where a section states none.** §3.8.6.2 calls a
 * `REPEAT` "the number of times the alarm should be repeated" and sets no
 * floor, so `REPEAT:-5` is inside the range this memo gives it. That it
 * repeats nothing is a reading of the count, which `CalDav\TimeRange` makes
 * where it matters, and not a rule about the file.
 *
 * 📌 **The scale is read whatever its spelling.** `GREGORIAN` is an enumerated
 * property value, and §3.1 says "All names of properties, property parameters,
 * enumerated property values and property parameter values are
 * case-insensitive"; §3.7.1 writes it as an ABNF literal besides, which
 * RFC 5234 §2.3 reads the same way. The same answer arrived at twice, as
 * `Validator::whatItsActionAsksFor()` reads an `ACTION`.
 */
#[CoversClass(Validator::class)]
final class ANumberOutsideItsRangeTest extends TestCase
{
    /** A moment in the form §3.8.7.2 asks of every component's stamp. */
    private const IN_UTC = '20260301T100000Z';

    private const PERCENTAGE = 'A PERCENT-COMPLETE is an integer between 0 and 100 (RFC 5545 §3.8.1.8).';

    private const PRIORITY = 'A PRIORITY is an integer in the range 0 to 9 (RFC 5545 §3.8.1.9).';

    private const COUNT = 'A REPEAT is an integer in the range -2147483648 to 2147483647 (RFC 5545 §3.3.8).';

    private const REVISION = 'A SEQUENCE is an integer in the range -2147483648 to 2147483647 (RFC 5545 §3.3.8).';

    /**
     * **A percentage above a hundred is refused**, and the case asks at the
     * edge: §3.8.1.8 names both ends of the range, and a case a long way past
     * one of them would leave the end itself unasked.
     */
    public function testAPercentageAboveAHundredIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VTODO/PERCENT-COMPLETE', self::PERCENTAGE],
            $this->findingsIn(self::todo(['PERCENT-COMPLETE' => '101'])),
        );
    }

    /**
     * **And one below zero is refused too**, which is the other end of the
     * same sentence and a bound a sign makes easy to cross.
     */
    public function testAPercentageBelowZeroIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VTODO/PERCENT-COMPLETE', self::PERCENTAGE],
            $this->findingsIn(self::todo(['PERCENT-COMPLETE' => '-1'])),
        );
    }

    /**
     * **Nothing done yet is nothing to report.** §3.8.1.8: "A value of '0'
     * indicates the to-do has not yet been started." The sentence that decides
     * against the same section's "positive integer".
     */
    public function testZeroPercentIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::todo(['PERCENT-COMPLETE' => '0'])));
    }

    /**
     * **And so is a to-do that is done.** §3.8.1.8: "A value of '100'
     * indicates that the to-do has been completed." The bound is inside the
     * range, which is what "between 0 and 100" means where the section names
     * what each end stands for.
     */
    public function testAHundredPercentIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::todo(['PERCENT-COMPLETE' => '100'])));
    }

    /**
     * **A percentage that is no number is the same finding**, because the
     * sentence it breaks is the same one: §3.8.1.8 states a range of integers,
     * and a word is not in it.
     */
    public function testAPercentageWrittenAsAWordIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VTODO/PERCENT-COMPLETE', self::PERCENTAGE],
            $this->findingsIn(self::todo(['PERCENT-COMPLETE' => 'nearly'])),
        );
    }

    /**
     * **The grammar's own spellings are read.** §3.3.8 gives `integer =
     * (["+"] / "-") 1*DIGIT` and adds "If the sign is not specified, then the
     * value is assumed to be positive", so a written plus says what leaving it
     * out says.
     */
    public function testAPercentageWithItsSignIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::todo(['PERCENT-COMPLETE' => '+39'])));
    }

    /**
     * **A priority above nine is refused.** §3.8.1.9 states the range twice,
     * once in prose and once in the grammar — ";Must be in the range [0..9]" —
     * and adds what is outside it: "Other integer values are reserved for
     * future use."
     */
    public function testAPriorityAboveNineIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/PRIORITY', self::PRIORITY],
            $this->findingsIn(self::event(['PRIORITY' => '10'])),
        );
    }

    /**
     * **And one below zero as well**, zero being the floor the same sentence
     * names.
     */
    public function testAPriorityBelowZeroIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/PRIORITY', self::PRIORITY],
            $this->findingsIn(self::event(['PRIORITY' => '-1'])),
        );
    }

    /**
     * **No priority at all is a priority.** §3.8.1.9: "A value of 0 specifies
     * an undefined priority", and its grammar makes it the default.
     */
    public function testTheUndefinedPriorityIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event(['PRIORITY' => '0'])));
    }

    /**
     * **And the lowest one is inside the range.** §3.8.1.9: "A value of 9 is
     * the lowest priority."
     */
    public function testTheLowestPriorityIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event(['PRIORITY' => '9'])));
    }

    /**
     * **A leading zero is a digit like any other.** `1*DIGIT` admits it and
     * says nothing about it, so `09` is the nine the range admits.
     */
    public function testAPriorityWithALeadingZeroIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event(['PRIORITY' => '09'])));
    }

    /**
     * **A priority written as a word is refused**, for the reason a percentage
     * written as one is.
     */
    public function testAPriorityWrittenAsAWordIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/PRIORITY', self::PRIORITY],
            $this->findingsIn(self::event(['PRIORITY' => 'high'])),
        );
    }

    /**
     * **And so is a list of them.** §3.3.8 allows a comma-separated list "If
     * the property permits", and §3.8.1.9's grammar permits nothing of the
     * kind: `priority = "PRIORITY" prioparam ":" priovalue CRLF` carries one
     * value.
     */
    public function testAListOfPrioritiesIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/PRIORITY', self::PRIORITY],
            $this->findingsIn(self::event(['PRIORITY' => '1,2'])),
        );
    }

    /**
     * **Every value under the name is asked**, not the first one: a component
     * carrying a sound priority and an unsound one breaks the same sentence,
     * and the second property is what §3.6's counting rules answer for.
     */
    public function testASecondPriorityIsReadToo(): void
    {
        $event = self::event(['PRIORITY' => '1']);

        $event->add(new Property('PRIORITY', '10'));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/PRIORITY', self::PRIORITY],
            $this->findingsIn($event),
        );
    }

    /**
     * **A count past thirty-two bits is refused.** §3.8.6.2 states no range of
     * its own, so the one that binds is the value type's: §3.3.8, "The valid
     * range for 'integer' is -2147483648 to 2147483647."
     */
    public function testACountAboveThirtyTwoBitsIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/REPEAT', self::COUNT],
            $this->findingsIn(self::eventRepeating('2147483648')),
        );
    }

    /**
     * **And the greatest one inside it is not**, the bound being part of the
     * range §3.3.8 calls valid.
     */
    public function testTheGreatestCountIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::eventRepeating('2147483647')));
    }

    /**
     * **And the least one inside it is not**, the floor belonging to the range
     * as the ceiling does.
     */
    public function testTheLeastCountIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::eventRepeating('-2147483648')));
    }

    /**
     * **The floor is the other end of the same sentence.**
     */
    public function testACountBelowThirtyTwoBitsIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/REPEAT', self::COUNT],
            $this->findingsIn(self::eventRepeating('-2147483649')),
        );
    }

    /**
     * 📌 **A count below zero is not refused.** §3.8.6.2 gives a `REPEAT` no
     * floor of its own, and inventing one would be this library legislating
     * where the memo did not. What a negative count means is a reading, and
     * `CalDav\TimeRange` makes it where an alarm is matched: nothing repeats.
     */
    public function testACountBelowZeroIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::eventRepeating('-5')));
    }

    /**
     * **A count nobody can read is refused**, which is the same sentence
     * again: §3.8.6.2 gives the property the value type `INTEGER`.
     */
    public function testACountNobodyCanReadIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/REPEAT', self::COUNT],
            $this->findingsIn(self::eventRepeating('often')),
        );
    }

    /**
     * **A revision past thirty-two bits is refused.** §3.8.7.4 states no range
     * either, and this is the number a client increments without ever looking
     * at it.
     */
    public function testARevisionAboveThirtyTwoBitsIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/SEQUENCE', self::REVISION],
            $this->findingsIn(self::event(['SEQUENCE' => '3000000000'])),
        );
    }

    /**
     * **And one too large to hold at all is the same finding**, `Value\Integer`
     * refusing RFC 6350's sixty-four bits where this range is thirty-two: the
     * two refusals meet in one sentence, because one range is inside the other.
     */
    public function testARevisionTooLargeToHoldIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/SEQUENCE', self::REVISION],
            $this->findingsIn(self::event(['SEQUENCE' => '99999999999999999999'])),
        );
    }

    /**
     * **The first revision is nothing to report.** §3.8.7.4: "When a calendar
     * component is created, its sequence number is 0."
     */
    public function testTheFirstRevisionIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event(['SEQUENCE' => '0'])));
    }

    /**
     * **A scale this grammar does not admit is refused.** §3.7.1 gives
     * `calvalue = "GREGORIAN"` and one name, and every date in this library is
     * computed in the proleptic Gregorian calendar: a file saying it counts
     * its days another way would be expanded, matched and reported as though
     * it had said so.
     */
    public function testAScaleThisGrammarDoesNotAdmitIsRefused(): void
    {
        self::assertContains(
            [
                Severity::Error,
                'VCALENDAR/CALSCALE',
                'The one calendar scale RFC 5545 §3.7.1 admits is GREGORIAN, and this says "HEBREW".',
            ],
            $this->findingsIn(self::event([]), ['CALSCALE' => 'HEBREW']),
        );
    }

    /**
     * **And the one it admits is not.**
     */
    public function testTheGregorianScaleIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([]), ['CALSCALE' => 'GREGORIAN']));
    }

    /**
     * 📌 **However it is spelled.** §3.1 reads an enumerated property value
     * case-insensitively, and RFC 5234 §2.3 reads the ABNF literal §3.7.1
     * writes it as the same way.
     */
    public function testTheGregorianScaleIsReadWhateverItsSpelling(): void
    {
        self::assertSame([], $this->findingsIn(self::event([]), ['CALSCALE' => 'gregorian']));
    }

    /**
     * **And no scale at all is the same scale.** §3.7.1: "The Gregorian
     * calendar scale is assumed if this property is not specified in the
     * iCalendar object."
     */
    public function testNoScaleAtAllIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn(self::event([])));
    }

    /**
     * What the validator said about a component in a sound calendar: the
     * severity, the place and the sentence, so that a finding filed where
     * §3.6's counting rules file theirs is told apart from one of them.
     *
     * @param array<string, string> $properties What the calendar itself carries
     *
     * @return list<array{Severity, string, string}>
     */
    private function findingsIn(Component $component, array $properties = []): array
    {
        $calendar = new Component('VCALENDAR');

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(new Property('PRODID', '-//davServices//EN'));

        foreach ($properties as $name => $value) {
            $calendar->add(new Property($name, $value));
        }

        $calendar->add($component);

        $said = [];

        foreach ((new Validator())->check($calendar) as $finding) {
            $said[] = [$finding->severity(), $finding->where(), $finding->message()];
        }

        return $said;
    }

    /**
     * An event with the properties §3.6.1 requires and whatever this case
     * writes over them.
     *
     * @param array<string, string> $properties
     */
    private static function event(array $properties): Component
    {
        return self::componentOf('VEVENT', ['DTSTART' => self::IN_UTC, ...$properties]);
    }

    /**
     * A to-do with the properties §3.6.2 requires and whatever this case
     * writes over them.
     *
     * @param array<string, string> $properties
     */
    private static function todo(array $properties): Component
    {
        return self::componentOf('VTODO', $properties);
    }

    /**
     * @param non-empty-string $kind
     * @param array<string, string> $properties
     */
    private static function componentOf(string $kind, array $properties): Component
    {
        $component = new Component($kind);
        $required = ['DTSTAMP' => self::IN_UTC, 'UID' => 'one@example.com'];

        foreach ([...$required, ...$properties] as $name => $value) {
            $component->add(new Property($name, $value));
        }

        return $component;
    }

    /**
     * A sound event holding a sound alarm that repeats the given number of
     * times — §3.6.6 asking for the delay beside the count, whatever the count
     * says.
     */
    private static function eventRepeating(string $count): Component
    {
        $event = self::event([]);
        $alarm = new Component('VALARM');

        $alarm->add(new Property('ACTION', 'DISPLAY'));
        $alarm->add(new Property('DESCRIPTION', 'Ring'));
        $alarm->add(new Property('TRIGGER', '-PT15M'));
        $alarm->add(new Property('REPEAT', $count));
        $alarm->add(new Property('DURATION', 'PT5M'));
        $event->add($alarm);

        return $event;
    }
}
