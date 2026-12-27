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

namespace DavServices\Tests\Unit\VObject\Recur;

use DavServices\VObject\Reader;
use DavServices\VObject\Recur\Instance;
use DavServices\VObject\Recur\ObjectSet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for an override written another way than the instance it names.
 * RFC 5545 §3.8.4.4 with §3.3.5.
 *
 * §3.8.4.4 says what the value is for:
 *
 * > The property value is the original value of the "DTSTART" property of the
 * > recurrence instance.
 *
 * and then what it holds:
 *
 * > The DATE-TIME value is set to the time when the original recurrence
 * > instance would occur; meaning that if the intent is to change a Friday
 * > meeting to Thursday, the DATE-TIME is still set to the original Friday
 * > meeting.
 *
 * **A time, and not a spelling.** §3.3.5 says how a time carrying the second
 * 60 is read — "Implementations that do not support leap seconds SHOULD
 * interpret the second 60 as equivalent to the second 59" — and this library
 * reads it that way everywhere a value becomes a moment. A series whose
 * `DTSTART` is written at a leap second therefore begins at the second before
 * it, and an override written the way that `DTSTART` was written names that
 * same instance.
 *
 * **Measured on `d80a03d`, it named nothing.** The overriding component was
 * dropped whole: `ObjectSet::overrideFor()` compared the written forms, found
 * none equal, and the stream had already moved past the moment both of them
 * named — so neither the override nor anything in its place came back, and the
 * series answered with its own two instances as though the component were not
 * there.
 *
 * ## Read for the comparison, written in the answer
 *
 * The values are compared as read. What an instance **carries** is still what
 * the client wrote: §3.8.4.4 has the value fixed "for a given pair of "UID"
 * and "SEQUENCE" property values", and an identifier a server had rewritten
 * would be one no client could name again.
 *
 * ## What the memo does not settle
 *
 * **Two components naming one instance.** RFC 4791 §4.1 knows one master
 * recurring component per resource — it is "the one that defines the
 * recurrence "set" and does not contain any RECURRENCE-ID property" — and it
 * says nothing of a second override. §3.8.4.4 says only that "the
 * "RECURRENCE-ID" value for a recurrence instance is fixed". The one that
 * stands is therefore the first in recurrence identifier order, which is the
 * order the set is walked in anyway, and `docs/rfc-compliance.md` records it
 * as read rather than required.
 */
#[CoversClass(ObjectSet::class)]
#[CoversClass(Instance::class)]
final class AnOverrideItsSeriesMissedTest extends TestCase
{
    private const LEAP = '19970630T235960Z';

    private const READ = '19970630T235959Z';

    public function testAnOverrideWrittenAtTheLeapSecondStandsForTheInstance(): void
    {
        self::assertSame('the override', self::summaryOf(self::nth($this->instancesOf(self::LEAP), 0)));
    }

    public function testTheSeriesKeepsTheInstancesItsRuleNamed(): void
    {
        self::assertCount(2, $this->instancesOf(self::LEAP));
    }

    public function testTheIdentifierTheInstanceCarriesIsTheOneTheClientWrote(): void
    {
        self::assertSame(
            self::LEAP,
            self::nth($this->instancesOf(self::LEAP), 0)->recurrenceId()->encode(),
        );
    }

    public function testTheOverridesOwnStartIsTheOneItWrote(): void
    {
        self::assertSame(
            '19970701T120000Z',
            self::nth($this->instancesOf(self::LEAP), 0)->start()->encode(),
        );
    }

    public function testAnOverrideWrittenAtTheSecondItIsReadAsStandsAsWell(): void
    {
        self::assertSame('the override', self::summaryOf(self::nth($this->instancesOf(self::READ), 0)));
    }

    public function testTheSecondInstanceIsStillTheSeriesOwn(): void
    {
        self::assertSame('the series', self::summaryOf(self::nth($this->instancesOf(self::LEAP), 1)));
    }

    public function testADateSeriesPairsItsOverrideByTheDate(): void
    {
        $instances = $this->instancesIn(
            "DTSTART;VALUE=DATE:19970630\r\nRRULE:FREQ=DAILY;COUNT=2\r\nSUMMARY:the series\r\n",
            "RECURRENCE-ID;VALUE=DATE:19970630\r\nDTSTART;VALUE=DATE:19970702\r\nSUMMARY:the override\r\n",
        );

        self::assertSame('the override', self::summaryOf(self::nth($instances, 0)));
        self::assertCount(2, $instances);
    }

    public function testAFloatingSeriesPairsItsFloatingOverride(): void
    {
        $instances = $this->instancesIn(
            "DTSTART:19970630T235960\r\nRRULE:FREQ=DAILY;COUNT=2\r\nSUMMARY:the series\r\n",
            "RECURRENCE-ID:19970630T235960\r\nDTSTART:19970701T120000\r\nSUMMARY:the override\r\n",
        );

        self::assertSame('the override', self::summaryOf(self::nth($instances, 0)));
        self::assertCount(2, $instances);
    }

    public function testTheFirstOfTwoOverridesNamingOneInstanceStands(): void
    {
        $instances = $this->instancesIn(
            "DTSTART:19970630T235960Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\nSUMMARY:the series\r\n",
            "RECURRENCE-ID:19970630T235959Z\r\nDTSTART:19970701T120000Z\r\nSUMMARY:the override\r\n"
            . "END:VEVENT\r\nBEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:19970101T000000Z\r\n"
            . "RECURRENCE-ID:19970630T235960Z\r\nDTSTART:19970701T130000Z\r\nSUMMARY:the other\r\n",
        );

        self::assertSame('the override', self::summaryOf(self::nth($instances, 0)));
        self::assertCount(2, $instances);
    }

    /**
     * The instances of a series written at the leap second, overridden by a
     * component whose identifier is written that way.
     *
     * @return list<Instance>
     */
    private function instancesOf(string $identifier): array
    {
        return $this->instancesIn(
            "DTSTART:19970630T235960Z\r\nDTEND:19970701T005960Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=2\r\nSUMMARY:the series\r\n",
            'RECURRENCE-ID:' . $identifier . "\r\nDTSTART:19970701T120000Z\r\nSUMMARY:the override\r\n",
        );
    }

    /**
     * One master and one override, read as the set they come to.
     *
     * @return list<Instance>
     */
    private function instancesIn(string $master, string $override): array
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:19970101T000000Z\r\n" . $master
            . "END:VEVENT\r\nBEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:19970101T000000Z\r\n"
            . $override . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        $objects = iterator_to_array((new Reader($body))->objects(), false);

        return iterator_to_array(
            ObjectSet::of(
                $objects[0] ?? self::fail('The fixture is no object.'),
                '1@example.com',
            )->instances(),
            false,
        );
    }

    /**
     * One instance of a set, or a failure naming the one that is missing.
     *
     * @param list<Instance> $instances
     */
    private static function nth(array $instances, int $n): Instance
    {
        return $instances[$n] ?? self::fail(sprintf('The set holds no instance %d.', $n));
    }

    /**
     * What a component calls itself, which is how a case tells the override
     * from the instance the series would have put there.
     */
    private static function summaryOf(Instance $instance): string
    {
        return $instance->component()->property('SUMMARY')?->value()
            ?? self::fail('The instance carries no SUMMARY.');
    }
}
