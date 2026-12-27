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

namespace DavServices\Tests\Unit\VObject\Value;

use DateTimeZone;
use DavServices\VObject\Component;
use DavServices\VObject\Reader;
use DavServices\VObject\Recur\ExpandedSet;
use DavServices\VObject\Recur\Iterator;
use DavServices\VObject\Recur\ObjectSet;
use DavServices\VObject\TimeZone\Definition;
use DavServices\VObject\TimeZone\Named;
use DavServices\VObject\TimeZone\Observance;
use DavServices\VObject\Value\Date;
use DavServices\VObject\Value\DateTime;
use DavServices\VObject\Value\Period;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the leap second of RFC 5545 §3.3.5.
 *
 * The section allows the second 60 and then says what a reader that cannot
 * keep it should do with it:
 *
 * > "A time value MUST only specify the second 60 when specifying a positive
 * > leap second."
 *
 * > "Implementations that do not support leap seconds SHOULD interpret the
 * > second 60 as equivalent to the second 59."
 *
 * **This library is such an implementation**: PHP's `DateTimeImmutable` has
 * no leap second, and handed `19970630T235960Z` it answers the second
 * **after** the one the memo asks for — midnight of the next day. That is the
 * reading these cases pin, at every surface where a written value becomes a
 * moment.
 *
 * **The written value is not touched.** `encode()` answers the second 60 it
 * was given, which {@see TimeTest} has pinned since it was written: the
 * SHOULD is about reading, not about rewriting, and a store that rewrote the
 * body would lose its strong tags — RFC 4791 §5.3.4 asks for one on "all
 * calendar object resources" and then forbids one in the answer to a `PUT`
 * whose stored result "is not equivalent by octet equality to the submitted
 * calendar object resource".
 */
#[CoversClass(Date::class)]
#[CoversClass(DateTime::class)]
#[CoversClass(Period::class)]
#[CoversClass(Iterator::class)]
#[CoversClass(ExpandedSet::class)]
#[CoversClass(ObjectSet::class)]
#[CoversClass(Definition::class)]
#[CoversClass(Named::class)]
#[CoversClass(Observance::class)]
final class ASecondNobodyCountedTest extends TestCase
{
    /**
     * The leap second of 30 June 1997, the example §3.3.5 prints itself.
     */
    private const LEAP = '19970630T235960Z';

    /**
     * The same wall clock without the `Z`, which is FORM #1.
     */
    private const LOCAL = '19970630T235960';

    public function testTheLeapSecondIsReadAsTheSecondBefore(): void
    {
        self::assertSame(
            '1997-06-30T23:59:59+00:00',
            DateTime::decode(self::LEAP)->instant()?->format('c'),
        );
    }

    public function testTheValueKeepsTheSecondItWasWrittenWith(): void
    {
        $value = DateTime::decode(self::LEAP);

        self::assertSame(self::LEAP, $value->encode());
        self::assertSame(60, $value->time()->second());
    }

    public function testALocalLeapSecondKeepsItsWallClock(): void
    {
        self::assertSame(
            '1997-06-30T23:59:59+02:00',
            DateTime::decode(self::LOCAL)->in(new DateTimeZone('Europe/Berlin'))->format('c'),
        );
    }

    public function testANamedZoneReadsItTheSameWay(): void
    {
        self::assertSame(
            '1997-06-30T21:59:59+00:00',
            Named::of(new DateTimeZone('Europe/Berlin'))
                ->momentOf(DateTime::decode(self::LOCAL))
                ?->format('c'),
        );
    }

    public function testAWrittenZoneReadsItTheSameWay(): void
    {
        $definition = Definition::of(self::zoneIn(self::aZoneAtTheLeapSecond()));

        self::assertInstanceOf(Definition::class, $definition);
        self::assertSame(
            '1997-06-30T23:59:59+00:00',
            $definition->momentOf(DateTime::decode(self::LOCAL))?->format('c'),
        );
    }

    public function testAnOnsetAtTheLeapSecondBeginsThere(): void
    {
        $zone = self::zoneIn(self::aZoneAtTheLeapSecond());
        $standard = $zone->component('STANDARD');

        self::assertInstanceOf(Component::class, $standard);
        self::assertSame(
            '1997-06-30T23:59:59+00:00',
            Observance::of($standard, 20)->first()->format('c'),
        );
    }

    public function testAPeriodRunsFromTheSecondItIsReadAt(): void
    {
        $period = Period::decode(self::LEAP . '/PT1H');

        [$from, $to] = $period->instants();

        self::assertSame(self::LEAP . '/PT1H', $period->encode());
        self::assertSame('1997-06-30T23:59:59+00:00', $from->format('c'));
        self::assertSame('1997-07-01T00:59:59+00:00', $to->format('c'));
    }

    public function testASeriesBeginsOnTheSecondItIsReadAt(): void
    {
        self::assertSame(
            ['19970630T235959Z', '19970701T235959Z'],
            self::expand('DTSTART:' . self::LEAP . "\r\n" . 'RRULE:FREQ=DAILY;COUNT=2'),
        );
    }

    public function testADayHasNoSecondToRead(): void
    {
        self::assertSame(
            ['19970630', '19970701'],
            self::expand('DTSTART;VALUE=DATE:19970630' . "\r\n" . 'RRULE:FREQ=DAILY;COUNT=2'),
        );
    }

    /**
     * @param non-empty-string $written
     * @param non-empty-string $read
     */
    #[DataProvider('formsAndHowTheyRead')]
    public function testTheFormAValueIsReadInKeepsEverythingButTheSecond(string $written, string $read): void
    {
        $value = strlen($written) === 8 ? Date::decode($written) : DateTime::decode($written);

        self::assertSame($read, $value->asRead());
        self::assertSame($written, $value->encode());
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-string}>
     */
    public static function formsAndHowTheyRead(): iterable
    {
        yield 'the leap second in UTC' => [self::LEAP, '19970630T235959Z'];
        yield 'the leap second as local time' => [self::LOCAL, '19970630T235959'];
        yield 'the second before it' => ['19970630T235959Z', '19970630T235959Z'];
        yield 'a date, which has no second' => ['19970630', '19970630'];
    }

    public function testAnExclusionWrittenAtTheLeapSecondReachesTheInstance(): void
    {
        self::assertSame(
            ['19970630T235959Z', '19970702T235959Z'],
            self::expand(
                'DTSTART:' . self::LEAP . "\r\n"
                . 'RRULE:FREQ=DAILY;COUNT=3' . "\r\n"
                . 'EXDATE:19970701T235960Z',
            ),
        );
    }

    public function testAPeriodAnRDateNamedKeepsItsLength(): void
    {
        $event = self::eventIn(
            'DTSTART:19970630T120000Z' . "\r\n"
            . 'RDATE;VALUE=PERIOD:' . self::LEAP . '/PT3H',
        );
        $set = ExpandedSet::of($event, 20);
        $lengths = [];

        foreach ($set->instances() as $instance) {
            $lengths[$instance->encode()] = $set->periodStartingAt($instance)?->encode();
        }

        self::assertSame(
            [
                '19970630T120000Z' => null,
                self::LEAP => self::LEAP . '/PT3H',
            ],
            $lengths,
        );
    }

    /**
     * **And this is where the reading repairs something.** Measured on
     * `782b8ab`, the same object came to **three** instances: the series
     * generated two at midnight of the following days, and the overriding
     * component stood beside them as an instance of its own, because its
     * `RECURRENCE-ID` landed on no moment the series had. It is two now, the
     * second of them overridden.
     */
    public function testAnOverrideAtTheSecondItIsReadAtTakesItsPlace(): void
    {
        self::assertSame(
            [
                '19970630T235959Z' => 'master',
                '19970701T235959Z' => 'override',
            ],
            self::seriesWithAnOverrideAt('19970701T235959Z'),
        );
    }

    /**
     * ⚠ **And this one is not what §3.8.4.4 asks for, before this change or
     * after it.** A `RECURRENCE-ID` written at the leap second names the same
     * moment as the instance read at the second 59, and the component that
     * carries it is dropped all the same, because
     * {@see \DavServices\VObject\Recur\ObjectSet} matches an override to an
     * instance by the **written** value. Measured on `782b8ab` it was dropped
     * too — there the series stood at midnight and the identifier a day
     * later — so the case pins what the library does and not what the section
     * wants. It belongs to §3.8.4.4's open row, where the identity of an
     * instance is the question.
     */
    public function testAnOverrideWrittenAtTheLeapSecondFindsNoInstanceOfItsOwn(): void
    {
        self::assertSame(
            [
                '19970630T235959Z' => 'master',
                '19970701T235959Z' => 'master',
            ],
            self::seriesWithAnOverrideAt('19970701T235960Z'),
        );
    }

    /**
     * @param non-empty-string $written
     * @param non-empty-string $read
     */
    #[DataProvider('secondsBesideIt')]
    public function testEverySecondBesideItIsReadAsItWasWritten(string $written, string $read): void
    {
        self::assertSame($read, DateTime::decode($written)->instant()?->format('c'));
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-string}>
     */
    public static function secondsBesideIt(): iterable
    {
        yield 'the second before it' => ['19970630T235959Z', '1997-06-30T23:59:59+00:00'];
        yield 'the second after it' => ['19970701T000000Z', '1997-07-01T00:00:00+00:00'];
        yield 'a minute without one' => ['19970630T235900Z', '1997-06-30T23:59:00+00:00'];
        yield 'a six that is no sixty' => ['19970630T235906Z', '1997-06-30T23:59:06+00:00'];
    }

    /**
     * The values a one-component object comes to, written as they come.
     *
     * @return list<string>
     */
    private static function expand(string $properties): array
    {
        $written = [];

        foreach (ExpandedSet::of(self::eventIn($properties), 20)->instances() as $instance) {
            $written[] = $instance->encode();
        }

        return $written;
    }

    /**
     * A two-day series beginning at the leap second, with one component
     * overriding the instance its `RECURRENCE-ID` names.
     *
     * @return array<string, string> The summary of each instance, by the
     *                               value its `RECURRENCE-ID` holds
     */
    private static function seriesWithAnOverrideAt(string $identifier): array
    {
        $object = self::wrap(
            self::component(
                'DTSTART:' . self::LEAP . "\r\n"
                . 'RRULE:FREQ=DAILY;COUNT=2' . "\r\n"
                . 'SUMMARY:master',
            )
            . "\r\n"
            . self::component(
                'RECURRENCE-ID:' . $identifier . "\r\n"
                . 'DTSTART:19970701T120000Z' . "\r\n"
                . 'SUMMARY:override',
            ),
        );
        $objects = iterator_to_array((new Reader($object))->objects(), false);
        $calendar = $objects[0] ?? null;

        self::assertInstanceOf(Component::class, $calendar);

        $summaries = [];

        foreach (ObjectSet::of($calendar, 'a-second-nobody-counted', 20)->instances() as $instance) {
            $summaries[$instance->recurrenceId()->encode()] = $instance->component()
                ->property('SUMMARY')
                ?->value() ?? 'none';
        }

        return $summaries;
    }

    /**
     * The one event of an object written around these properties.
     */
    private static function eventIn(string $properties): Component
    {
        $objects = iterator_to_array((new Reader(self::wrap(self::component($properties))))->objects(), false);
        $calendar = $objects[0] ?? null;

        self::assertInstanceOf(Component::class, $calendar);

        $event = $calendar->component('VEVENT');

        self::assertInstanceOf(Component::class, $event);

        return $event;
    }

    /**
     * One `VEVENT` of the series, with what every component of it needs.
     */
    private static function component(string $properties): string
    {
        return "BEGIN:VEVENT\r\nUID:a-second-nobody-counted\r\nDTSTAMP:19970630T000000Z\r\n"
            . $properties . "\r\nEND:VEVENT";
    }

    /**
     * A zone whose one observance begins at the leap second, offset nought on
     * both sides so that the reading is the whole of what the case asks.
     */
    private static function aZoneAtTheLeapSecond(): string
    {
        return "BEGIN:VTIMEZONE\r\nTZID:Probe/TheLeapSecond\r\n"
            . "BEGIN:STANDARD\r\nDTSTART:" . self::LOCAL . "\r\n"
            . "TZOFFSETFROM:+0000\r\nTZOFFSETTO:+0000\r\nTZNAME:PROBE\r\n"
            . "END:STANDARD\r\nEND:VTIMEZONE";
    }

    /**
     * The `VTIMEZONE` of an object written around it.
     */
    private static function zoneIn(string $text): Component
    {
        $objects = iterator_to_array((new Reader(self::wrap($text)))->objects(), false);
        $calendar = $objects[0] ?? null;

        self::assertInstanceOf(Component::class, $calendar);

        $zone = $calendar->component('VTIMEZONE');

        self::assertInstanceOf(Component::class, $zone);

        return $zone;
    }

    /**
     * One component in the calendar an object needs around it.
     */
    private static function wrap(string $text): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//davServices//Tests//EN\r\n"
            . $text . "\r\nEND:VCALENDAR\r\n";
    }
}
