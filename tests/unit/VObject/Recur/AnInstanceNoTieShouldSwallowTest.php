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
 * Test list for an overriding component whose identifier reads like one the
 * series generated without being it. RFC 5545 §3.8.4.4 with §3.3.5.
 *
 * §3.8.4.4's Purpose says what the value is:
 *
 * > The property value is the original value of the "DTSTART" property of the
 * > recurrence instance.
 *
 * so `TZID=Europe/Berlin:20041213T120000` is not the value `20041213T120000Z`
 * — it is another value, naming another moment, that happens to read at the
 * same wall clock. {@see ObjectSetTest::testAnIdentifierNamingTheSeriesMomentInAnotherFormGoesToTheSeries()}
 * decided that much: such a component does not take the instance's place, and
 * the series answers for the moment itself.
 *
 * **Measured on `352fcd7`, the component was then dropped whole.** The set
 * walks its identifiers as streams and moved every stream past the moment it
 * had just answered, so the override's own identifier — a second value
 * reading at that same wall clock — went with the first. Its start,
 * `20041213T140000` in Berlin, was nowhere in the answer.
 *
 * **And by this library's own reading it is an instance.** `ObjectSet` holds
 * each override's identifier as a stream of its own because "an identifier the
 * series does not generate is an instance all the same", which is RFC 4791
 * §4.1's object that may "just contain components that represent 'overridden'
 * instances" read at the level of one component. A value the series never
 * generated is such a component, whether or not another value reads alike.
 *
 * ## Every value standing there, and each of them once
 *
 * The set is walked by the earliest **moment** its streams are standing on,
 * and every value standing at that moment is answered rather than only the
 * first of them — each of them once, by the reading
 * {@see ObjectSet::overrideFor()} pairs a component with an instance by, so
 * that the walk and the pairing cannot tell two values apart differently. A
 * series' instance and an overriding component that read alike are no longer
 * one entry: the series' own is answered first — §3.8.4.4 calls it the
 * original — and the component the client sent stands after it with the
 * identifier and the start it wrote.
 *
 * ## What the memo does not settle
 *
 * **In which order two instances reading alike come.** §3.8.4.4 fixes a
 * value "for a given pair of "UID" and "SEQUENCE" property values" and says
 * nothing of two values that read at one wall clock. The series' own is put
 * first here because the memo calls it the original of the pair, and the
 * overrides follow in recurrence identifier order; `docs/rfc-compliance.md`
 * records it as read rather than required.
 */
#[CoversClass(ObjectSet::class)]
#[CoversClass(Instance::class)]
final class AnInstanceNoTieShouldSwallowTest extends TestCase
{
    /**
     * The weekly series of RFC 4791 §4.1, in UTC.
     */
    private const SERIES = "DTSTART:20041206T120000Z\r\nDTEND:20041206T130000Z\r\n"
        . "RRULE:FREQ=WEEKLY;COUNT=3\r\nSUMMARY:the series\r\n";

    /**
     * An override naming its second instance's wall clock in a zone, which is
     * another value: 11:00 UTC rather than 12:00.
     */
    private const IN_A_ZONE = "RECURRENCE-ID;TZID=Europe/Berlin:20041213T120000\r\n"
        . "DTSTART;TZID=Europe/Berlin:20041213T140000\r\nSUMMARY:the override\r\n";

    public function testAnOverrideThatOnlyReadsLikeAnInstanceStandsBesideIt(): void
    {
        self::assertSame(
            [
                '20041206T120000Z 20041206T120000Z the series',
                '20041213T120000Z 20041213T120000Z the series',
                '20041213T120000 20041213T140000 the override',
                '20041220T120000Z 20041220T120000Z the series',
            ],
            self::shapeOf($this->instancesIn(self::SERIES, self::IN_A_ZONE)),
        );
    }

    /**
     * ⚠ Green with the tie as well: the series answered for that moment
     * before this chunk too, and what it did with the component is the case
     * above.
     */
    public function testTheInstanceItReadsLikeStaysTheSeriesOwn(): void
    {
        self::assertSame(
            'the series',
            self::summaryOf(self::nth($this->instancesIn(self::SERIES, self::IN_A_ZONE), 1)),
        );
    }

    public function testTheSeriesKeepsEveryInstanceItsRuleNamed(): void
    {
        self::assertCount(4, $this->instancesIn(self::SERIES, self::IN_A_ZONE));
    }

    /**
     * ⚠ Green with the tie as well, this one: it guards the repair from
     * reaching further than the shape above rather than showing it.
     */
    public function testAnOverrideWrittenAsTheSeriesWroteItStillTakesTheInstancesPlace(): void
    {
        self::assertSame(
            [
                '20041206T120000Z 20041206T120000Z the series',
                '20041213T120000Z 20041213T160000Z the override',
                '20041220T120000Z 20041220T120000Z the series',
            ],
            self::shapeOf($this->instancesIn(
                self::SERIES,
                "RECURRENCE-ID:20041213T120000Z\r\nDTSTART:20041213T160000Z\r\nSUMMARY:the override\r\n",
            )),
        );
    }

    public function testAnOverrideThatPairsAndOneThatOnlyReadsAlikeBothCome(): void
    {
        self::assertSame(
            [
                '20041206T120000Z 20041206T120000Z the series',
                '20041213T120000Z 20041213T160000Z the pairing override',
                '20041213T120000 20041213T140000 the override',
                '20041220T120000Z 20041220T120000Z the series',
            ],
            self::shapeOf($this->instancesIn(
                self::SERIES,
                "RECURRENCE-ID:20041213T120000Z\r\nDTSTART:20041213T160000Z\r\n"
                . "SUMMARY:the pairing override\r\n",
                self::IN_A_ZONE,
            )),
        );
    }

    /**
     * **And the set keeps the order it promises.** `ObjectSet::instances()`
     * answers "in identifier order", so a component naming a moment before
     * the series begins — RFC 4791 §4.1's object may "just contain components
     * that represent "overridden" instances", and one of them is as much an
     * instance here as beside a series — comes before the first instance the
     * rule names, not after it.
     */
    public function testAnOverrideNamingAMomentBeforeTheSeriesComesFirst(): void
    {
        self::assertSame(
            [
                '20041129T120000Z 20041129T160000Z the override',
                '20041206T120000Z 20041206T120000Z the series',
                '20041213T120000Z 20041213T120000Z the series',
                '20041220T120000Z 20041220T120000Z the series',
            ],
            self::shapeOf($this->instancesIn(
                self::SERIES,
                "RECURRENCE-ID:20041129T120000Z\r\nDTSTART:20041129T160000Z\r\n"
                . "SUMMARY:the override\r\n",
            )),
        );
    }

    /**
     * ⚠ Green with the tie as well. Two components written one way are one
     * value however it is compared, so this case only holds the repair to
     * values that differ — and says which of them the set keeps: they are
     * gathered under the identifier each wrote, so the second takes the
     * first's place, which is measured and not asked for by any memo.
     */
    public function testTwoOverridesWrittenOneWayComeToOneInstance(): void
    {
        $instances = $this->instancesIn(
            self::SERIES,
            "RECURRENCE-ID:20041213T120000Z\r\nDTSTART:20041213T160000Z\r\nSUMMARY:the override\r\n",
            "RECURRENCE-ID:20041213T120000Z\r\nDTSTART:20041213T170000Z\r\nSUMMARY:the other\r\n",
        );

        self::assertCount(3, $instances);
        self::assertSame('the other', self::summaryOf(self::nth($instances, 1)));
    }

    /**
     * **A range reaches from an instance of this kind too.** §3.2.13 gives
     * `RANGE=THISANDFUTURE` "a range defined by the recurrence identifier and
     * all subsequent instances", and a component standing on its own is an
     * instance the subsequent ones follow.
     */
    public function testARangeFromAnInstanceOfThisKindReachesTheOnesAfterIt(): void
    {
        self::assertSame(
            [
                '20041206T120000Z 20041206T120000Z the series',
                '20041213T120000Z 20041213T120000Z the series',
                '20041213T120000 20041213T140000 the override',
                '20041220T120000Z 20041220T140000Z the series',
            ],
            self::shapeOf($this->instancesIn(
                self::SERIES,
                "RECURRENCE-ID;RANGE=THISANDFUTURE;TZID=Europe/Berlin:20041213T120000\r\n"
                . "DTSTART;TZID=Europe/Berlin:20041213T140000\r\nSUMMARY:the override\r\n",
            )),
        );
    }

    /**
     * One master and any number of overrides, read as the set they come to.
     *
     * @return list<Instance>
     */
    private function instancesIn(string $master, string ...$overrides): array
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20041201T000000Z\r\n" . $master
            . "END:VEVENT\r\n";

        foreach ($overrides as $override) {
            $body .= "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20041201T000000Z\r\n"
                . $override . "END:VEVENT\r\n";
        }

        $objects = iterator_to_array((new Reader($body . "END:VCALENDAR\r\n"))->objects(), false);

        return iterator_to_array(
            ObjectSet::of(
                $objects[0] ?? self::fail('The fixture is no object.'),
                '1@example.com',
            )->instances(),
            false,
        );
    }

    /**
     * A set as the identifier, start and name of each instance in it, which
     * is everything these cases ask of one.
     *
     * @param list<Instance> $instances
     *
     * @return list<string>
     */
    private static function shapeOf(array $instances): array
    {
        return array_map(
            static fn (Instance $instance): string => sprintf(
                '%s %s %s',
                $instance->recurrenceId()->encode(),
                $instance->start()->encode(),
                self::summaryOf($instance),
            ),
            $instances,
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
