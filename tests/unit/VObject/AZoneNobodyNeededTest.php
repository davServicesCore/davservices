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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a `TZID` on a value that names its own zone or has no time at
 * all. RFC 5545 §3.2.19, written again in §3.3.5.
 *
 * > The "TZID" property parameter MUST NOT be applied to DATE properties and
 * > DATE-TIME or TIME properties whose time values are specified in UTC.
 * > (§3.2.19)
 *
 * > The "TZID" property parameter MUST NOT be applied to DATE-TIME properties
 * > whose time values are specified in UTC. (§3.3.5)
 *
 * **Measured on `e936b54`, nothing held it.** Seventeen shapes ran — the five
 * properties §3.2.19 names with a UTC value and with a `VALUE=DATE`, and
 * `DTSTAMP`, `CREATED`, `COMPLETED` and `RECURRENCE-ID` in UTC beside a zone —
 * and every one of them drew **no finding at all**. The readers ignore the
 * parameter, which is the behaviour this prohibition asks for, but nothing said
 * that the file broke a MUST NOT.
 *
 * 📌 **Both halves are asked of the properties whose own section gives a date
 * or a time**, and of no others. A `TZID` on a `SUMMARY` is outside this
 * sentence, which names "DATE properties and DATE-TIME or TIME properties"; so
 * is a `FREEBUSY`, whose value is a `PERIOD` (§3.8.2.6) and neither of those.
 *
 * 📌 **A value in no form at all is specified in no UTC either.** It draws the
 * finding of the sentence about its own type (§3.8.2.2, kept since
 * 29.12.2026), and this one steps back: one sentence, one finding.
 */
#[CoversClass(Validator::class)]
final class AZoneNobodyNeededTest extends TestCase
{
    private const BECAUSE = 'A TZID is applied to no DATE value and to no value in UTC (RFC 5545 §3.2.19).';

    /**
     * The five properties §3.2.19 names, each with a UTC value and a zone
     * beside it.
     *
     * @return iterable<string, array{non-empty-string, list<string>, non-empty-string}>
     */
    public static function whatIsInUtcBesideAZone(): iterable
    {
        yield 'DTSTART' => [
            'DTSTART',
            ['DTSTART;TZID=Europe/Berlin:20261215T120000Z'],
            'VEVENT',
        ];
        yield 'DTEND' => [
            'DTEND',
            ['DTSTART:20261215T120000Z', 'DTEND;TZID=Europe/Berlin:20261215T130000Z'],
            'VEVENT',
        ];
        yield 'DUE' => [
            'DUE',
            ['DTSTART:20261215T120000Z', 'DUE;TZID=Europe/Berlin:20261216T120000Z'],
            'VTODO',
        ];
        yield 'EXDATE' => [
            'EXDATE',
            [
                'DTSTART:20261215T120000Z',
                'RRULE:FREQ=DAILY',
                'EXDATE;TZID=Europe/Berlin:20261216T120000Z',
            ],
            'VEVENT',
        ];
        yield 'RDATE' => [
            'RDATE',
            ['DTSTART:20261215T120000Z', 'RDATE;TZID=Europe/Berlin:20261216T120000Z'],
            'VEVENT',
        ];
    }

    /**
     * @param non-empty-string $name
     * @param list<string> $lines
     * @param non-empty-string $kind
     */
    #[DataProvider('whatIsInUtcBesideAZone')]
    public function testAZoneBesideAValueInUtcIsRefused(string $name, array $lines, string $kind): void
    {
        self::assertContains(
            $this->aZoneOn($name, $kind),
            $this->findingsAbout($lines, $kind),
        );
    }

    /**
     * The same five, each as a date with a zone beside it. A `DATE` carries no
     * time for a zone to move.
     *
     * @return iterable<string, array{non-empty-string, list<string>, non-empty-string}>
     */
    public static function whatIsADateBesideAZone(): iterable
    {
        yield 'DTSTART' => [
            'DTSTART',
            ['DTSTART;VALUE=DATE;TZID=Europe/Berlin:20261215'],
            'VEVENT',
        ];
        yield 'DTEND' => [
            'DTEND',
            [
                'DTSTART;VALUE=DATE:20261215',
                'DTEND;VALUE=DATE;TZID=Europe/Berlin:20261216',
            ],
            'VEVENT',
        ];
        yield 'DUE' => [
            'DUE',
            [
                'DTSTART;VALUE=DATE:20261215',
                'DUE;VALUE=DATE;TZID=Europe/Berlin:20261216',
            ],
            'VTODO',
        ];
        yield 'EXDATE' => [
            'EXDATE',
            [
                'DTSTART;VALUE=DATE:20261215',
                'RRULE:FREQ=DAILY',
                'EXDATE;VALUE=DATE;TZID=Europe/Berlin:20261216',
            ],
            'VEVENT',
        ];
        yield 'RDATE' => [
            'RDATE',
            [
                'DTSTART;VALUE=DATE:20261215',
                'RDATE;VALUE=DATE;TZID=Europe/Berlin:20261216',
            ],
            'VEVENT',
        ];
    }

    /**
     * @param non-empty-string $name
     * @param list<string> $lines
     * @param non-empty-string $kind
     */
    #[DataProvider('whatIsADateBesideAZone')]
    public function testAZoneBesideADateIsRefused(string $name, array $lines, string $kind): void
    {
        self::assertContains(
            $this->aZoneOn($name, $kind),
            $this->findingsAbout($lines, $kind),
        );
    }

    /**
     * The sentence names "DATE-TIME or TIME properties" and not only the five
     * it asks the parameter of, so a property whose own section puts its value
     * in UTC is asked as well.
     *
     * @return iterable<string, array{non-empty-string, list<string>, non-empty-string}>
     */
    public static function whatCarriesAMomentOfItsOwn(): iterable
    {
        yield 'CREATED' => [
            'CREATED',
            ['DTSTART:20261215T120000Z', 'CREATED;TZID=Europe/Berlin:20261201T000000Z'],
            'VEVENT',
        ];
        yield 'LAST-MODIFIED' => [
            'LAST-MODIFIED',
            ['DTSTART:20261215T120000Z', 'LAST-MODIFIED;TZID=Europe/Berlin:20261201T000000Z'],
            'VEVENT',
        ];
        yield 'COMPLETED' => [
            'COMPLETED',
            ['DTSTART:20261215T120000Z', 'COMPLETED;TZID=Europe/Berlin:20261216T120000Z'],
            'VTODO',
        ];
        yield 'RECURRENCE-ID' => [
            'RECURRENCE-ID',
            ['DTSTART:20261215T120000Z', 'RECURRENCE-ID;TZID=Europe/Berlin:20261215T120000Z'],
            'VEVENT',
        ];
    }

    /**
     * @param non-empty-string $name
     * @param list<string> $lines
     * @param non-empty-string $kind
     */
    #[DataProvider('whatCarriesAMomentOfItsOwn')]
    public function testAZoneOnAPropertyOutsideTheFiveIsRefused(string $name, array $lines, string $kind): void
    {
        self::assertContains(
            $this->aZoneOn($name, $kind),
            $this->findingsAbout($lines, $kind),
        );
    }

    /**
     * A `DTSTAMP` is asked the same, and it stands in every component this
     * memo defines (§3.8.7.2).
     */
    public function testAZoneOnTheStampIsRefused(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:one@example.com\r\n"
            . "DTSTAMP;TZID=Europe/Berlin:20261201T000000Z\r\n"
            . "DTSTART:20261215T120000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        self::assertContains($this->aZoneOn('DTSTAMP'), $this->findingsIn($body));
    }

    /**
     * An absolute trigger is a `DATE-TIME` property whose value MUST be in UTC
     * (§3.8.6.3), so a zone beside it breaks this prohibition too.
     */
    public function testAZoneOnAnAbsoluteTriggerIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/TRIGGER', self::BECAUSE],
            $this->findingsAbout([
                'DTSTART:20261215T120000Z',
                "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:x\r\n"
                . "TRIGGER;VALUE=DATE-TIME;TZID=Europe/Berlin:20261215T110000Z\r\nEND:VALARM",
            ]),
        );
    }

    /**
     * **Every value of a list is asked for itself**, as §3.8.5.1's and
     * §3.8.5.2's are (kept since 29.12.2026): the parameter stands on the
     * property, so one value in UTC is enough to break the sentence.
     */
    public function testOneValueOfAListInUtcIsEnough(): void
    {
        self::assertContains(
            $this->aZoneOn('RDATE'),
            $this->findingsAbout([
                'DTSTART;TZID=Europe/Berlin:20261215T120000',
                'RDATE;TZID=Europe/Berlin:20261216T120000,20261217T120000Z',
            ]),
        );
    }

    /**
     * **A value this library cannot read does not end the list either.**
     * §3.8.5.2 writes the list into its grammar and the parameter stands on the
     * property, so the value after an unreadable one is still asked. The
     * unreadable one draws the finding of §3.8.5.2's own type sentence, which
     * is a second sentence and not this one.
     */
    public function testAnUnreadableValueDoesNotEndTheList(): void
    {
        self::assertContains(
            $this->aZoneOn('RDATE'),
            $this->findingsAbout([
                'DTSTART;TZID=Europe/Berlin:20261215T120000',
                'RDATE;TZID=Europe/Berlin:garbage,20261217T120000Z',
            ]),
        );
    }

    /**
     * **A property without the parameter does not end the search.** §3.8.5.2
     * lets an `RDATE` stand more than once, so the one that carries a zone may
     * be the second.
     */
    public function testTheSecondPropertyIsAskedAsWell(): void
    {
        self::assertContains(
            $this->aZoneOn('RDATE'),
            $this->findingsAbout([
                'DTSTART:20261215T120000Z',
                'RDATE:20261216T120000Z',
                'RDATE;TZID=Europe/Berlin:20261217T120000Z',
            ]),
        );
    }

    /**
     * §3.1: "All names of properties, property parameters, enumerated property
     * values, and property parameter values are case-insensitive." So a
     * parameter written small is the same parameter.
     */
    public function testAZoneWrittenSmallIsTheSameZone(): void
    {
        self::assertContains(
            $this->aZoneOn('DTSTART'),
            $this->findingsAbout(['DTSTART;tzid=Europe/Berlin:20261215T120000Z']),
        );
    }

    /**
     * The three forms §3.3.5 gives, each as this memo writes it.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function whatCarriesItsZoneRightly(): iterable
    {
        yield 'local time with a zone, which is form #3' => [
            ['DTSTART;TZID=Europe/Berlin:20261215T120000'],
        ];
        yield 'UTC without a zone, which is form #2' => [
            ['DTSTART:20261215T120000Z'],
        ];
        yield 'a date without a zone' => [
            ['DTSTART;VALUE=DATE:20261215'],
        ];
        yield 'floating without a zone, which is form #1' => [
            ['DTSTART:20261215T120000'],
        ];

        // §3.8.2.6's periods are UTC, but a FREEBUSY value is a PERIOD and
        // this sentence names a DATE or a DATE-TIME.
        yield 'a free/busy period, whose value is no date and time' => [
            [
                'DTSTART:20261215T120000Z',
                'FREEBUSY;TZID=Europe/Berlin:20261215T130000Z/20261215T140000Z',
            ],
        ];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('whatCarriesItsZoneRightly')]
    public function testWhatBreaksNothingIsNotRefused(array $lines): void
    {
        $said = $this->findingsAbout($lines);

        foreach (['DTSTART', 'FREEBUSY'] as $name) {
            self::assertNotContains($this->aZoneOn($name), $said);
        }
    }

    /**
     * 📌 **A value in no form at all is in no UTC either.** §3.8.2.4's sentence
     * about the type answers for it, and this one says nothing: one sentence,
     * one finding.
     */
    public function testAValueInNoFormAtAllIsNotAskedThis(): void
    {
        self::assertNotContains(
            $this->aZoneOn('DTSTART'),
            $this->findingsAbout(['DTSTART;TZID=Europe/Berlin:garbage']),
        );
    }

    /**
     * The finding this prohibition draws where that property carries a zone it
     * may not.
     *
     * @param non-empty-string $name
     * @param non-empty-string $kind
     *
     * @return array{Severity, string, string}
     */
    private function aZoneOn(string $name, string $kind = 'VEVENT'): array
    {
        return [Severity::Error, 'VCALENDAR/' . $kind . '/' . $name, self::BECAUSE];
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
        return $this->findingsIn(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . 'BEGIN:' . $kind . "\r\nUID:one@example.com\r\nDTSTAMP:20261201T000000Z\r\n"
            . implode("\r\n", $lines) . "\r\n"
            . 'END:' . $kind . "\r\nEND:VCALENDAR\r\n",
        );
    }

    /**
     * What the validator said about this object as it stands.
     *
     * @return list<array{Severity, string, string}>
     */
    private function findingsIn(string $body): array
    {
        $objects = iterator_to_array((new Reader($body))->objects(), false);
        $said = [];

        foreach ((new Validator())->check($objects[0] ?? self::fail('The fixture is no object.')) as $finding) {
            $said[] = [$finding->severity(), $finding->where(), $finding->message()];
        }

        return $said;
    }
}
