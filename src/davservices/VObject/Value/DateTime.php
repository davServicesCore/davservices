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

namespace DavServices\VObject\Value;

use DateTimeImmutable;
use DateTimeZone;
use DavServices\VObject\ParseError;

/**
 * The `DATE-TIME` value type: a day and a time of day.
 *
 *     date-time = date "T" time
 *
 * **This is where R-TZ-03 lives**, and RFC 5545 §3.3.5 is unusually explicit
 * about why. It names three forms and rules a fourth out:
 *
 * > "The form of date and time with UTC offset MUST NOT be used. For example,
 * > the following is not valid for a DATE-TIME value: `19980119T230000-0800`"
 *
 * - **FORM #1, local time**: "said to be 'floating' and are not bound to any
 *   time zone in particular … the same hour, minute, and second value
 *   regardless of which time zone is currently being observed".
 * - **FORM #2, UTC**: "identified by a LATIN CAPITAL LETTER Z suffix
 *   character".
 * - **FORM #3, local time with a time zone reference**: form #1 plus a `TZID`
 *   parameter — and a parameter belongs to the property, not to the value.
 *
 * **So this tells UTC from local and no more**, which is exactly as much as
 * the value says.
 *
 * ## Why nothing here simply hands over a moment
 *
 * §3.3.5: "The use of local time in a DATE-TIME value without the 'TZID'
 * property parameter is to be interpreted as floating time, **regardless of
 * the existence of 'VTIMEZONE' calendar components** in the iCalendar
 * object."
 *
 * A floating time has no instant until a zone is named. {@see self::instant()}
 * therefore answers null for anything that is not UTC, and {@see self::in()}
 * is where the zone gets named by a caller who can be held to it. Reading a
 * floating time as UTC is the fault that moves every appointment in a file by
 * the offset of wherever the server happens to stand.
 */
final class DateTime
{
    private const SEPARATOR = 'T';

    private function __construct(
        private readonly Date $date,
        private readonly Time $time,
    ) {
    }

    /**
     * The day and time a raw value names.
     *
     * @throws ParseError If it is no date-time, which includes the offset
     *                    form §3.3.5 forbids: there is no `T` in
     *                    `19980119T230000-0800` for the offset to hide behind,
     *                    so the time half is simply no time
     */
    public static function decode(string $raw): self
    {
        $at = strpos($raw, self::SEPARATOR);

        if ($at === false) {
            throw new ParseError(sprintf('"%s" is no date and time: there is no T between them.', $raw));
        }

        return new self(Date::decode(substr($raw, 0, $at)), Time::decode(substr($raw, $at + 1)));
    }

    /**
     * The day half.
     */
    public function date(): Date
    {
        return $this->date;
    }

    /**
     * The time half.
     */
    public function time(): Time
    {
        return $this->time;
    }

    /**
     * Whether this is FORM #2, the one the `Z` fixes to UTC.
     *
     * Anything else is local time — floating unless the property carries a
     * `TZID`, which this value cannot see.
     */
    public function isUtc(): bool
    {
        return $this->time->isUtc();
    }

    /**
     * The moment this names, or null where it names none.
     *
     * **Null is the honest answer for a local time** (R-TZ-03): it is the
     * same wall clock everywhere, and which instant that is depends on a zone
     * nobody has named yet. Use {@see self::in()} and name one.
     */
    public function instant(): ?DateTimeImmutable
    {
        return $this->isUtc() ? $this->in(new DateTimeZone('UTC')) : null;
    }

    /**
     * This value read in a named zone.
     *
     * A local value keeps its wall clock and takes the zone's offset, which
     * is what FORM #1 and FORM #3 both mean. A UTC value keeps its instant
     * and is merely said differently, because the `Z` has already fixed it.
     *
     * **This is where a written value becomes a moment**, which is why the
     * leap second is read here: {@see self::secondAsRead()}. A reader that
     * needs the written form rather than the moment asks
     * {@see self::asRead()}, which carries the same reading.
     */
    public function in(DateTimeZone $zone): DateTimeImmutable
    {
        $wall = sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d',
            $this->date->year(),
            $this->date->month(),
            $this->date->day(),
            $this->time->hour(),
            $this->time->minute(),
            $this->secondAsRead(),
        );

        if (!$this->isUtc()) {
            return new DateTimeImmutable($wall, $zone);
        }

        return (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->setTimezone($zone);
    }

    /**
     * The raw value, as the grammar has it.
     */
    public function encode(): string
    {
        return $this->date->encode() . self::SEPARATOR . $this->time->encode();
    }

    /**
     * The value as this library reads it, which is the written form with the
     * leap second taken to the second before it
     * ({@see self::secondAsRead()}).
     *
     * **For the readers that need the form and not the moment**: a zone shifts
     * a wall clock by an offset in seconds and needs it as a clock first, and
     * a recurrence set compares two values with one another. Both would read
     * `19970630T235960Z` a day on if they took {@see self::encode()}, which
     * answers what a client wrote.
     */
    public function asRead(): string
    {
        return $this->date->encode() . self::SEPARATOR . sprintf(
            '%02d%02d%02d',
            $this->time->hour(),
            $this->time->minute(),
            $this->secondAsRead(),
        ) . ($this->isUtc() ? 'Z' : '');
    }

    /**
     * The second as an implementation without leap seconds reads it.
     *
     * §3.3.5 allows the second 60 — "A time value MUST only specify the
     * second 60 when specifying a positive leap second." — and then says what
     * a reader that cannot keep it is to do: "Implementations that do not
     * support leap seconds SHOULD interpret the second 60 as equivalent to
     * the second 59."
     *
     * **This library is one of those implementations.** PHP's clock has no
     * leap second, so a wall clock built with `60` in it rolls over: handed
     * `19970630T235960Z` it answers midnight of the next day, the second
     * **after** the one the memo asks for.
     *
     * **The written value is not touched.** {@see self::encode()} answers the
     * second it was given, because the SHOULD is about reading and the second
     * 60 is the one thing a client may mean by it — a store that rewrote it
     * would be answering a question nobody asked.
     */
    private function secondAsRead(): int
    {
        return min(59, $this->time->second());
    }
}
