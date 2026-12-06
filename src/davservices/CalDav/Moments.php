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

namespace DavServices\CalDav;

use DateTimeImmutable;
use DateTimeZone;
use DavServices\VObject\Component;
use DavServices\VObject\ParseError;
use DavServices\VObject\Property;
use DavServices\VObject\Recur\Iterator;
use DavServices\VObject\Recur\TooManyIterations;
use DavServices\VObject\Recur\Zone;
use DavServices\VObject\TimeZone\Named;
use DavServices\VObject\TimeZone\Resolver;
use DavServices\VObject\TimeZone\Zones;
use DavServices\VObject\Value\Date;
use DavServices\VObject\Value\DateTime;

/**
 * What moment a dated property names, read in UTC.
 *
 * **The question RFC 4791 §9.9 asks of every property in its tables**, and
 * §7.3 is what makes it a question at all. An iCalendar value may be any of
 * three things (RFC 5545 §3.3.5): a UTC time, which needs nobody's help; a
 * local time in a zone a `TZID` names, which needs that zone; or a floating
 * one, which is no instant until somebody picks a zone for it.
 *
 * ## Who picks the zone, and why it is not this class
 *
 * §7.3 says, for `calendar-query`:
 *
 * > CalDAV servers MUST rely on the value of the CALDAV:timezone XML element,
 * > if specified as part of the request body, to perform the proper conversion
 * > of "floating date" and "floating time" values to date with UTC time
 * > values. If the CALDAV:timezone XML element is not specified in the request
 * > body, CalDAV servers MUST rely on the value of the CALDAV:calendar-timezone
 * > property, if defined, or else the CalDAV servers MAY rely on the time zone
 * > of their choice.
 *
 * Three sources in order, and which one applies is a question about the
 * request and the collection. So the zone arrives already chosen, and this
 * uses it rather than deciding.
 *
 * ## An all-day value becomes an instant here, and only here
 *
 * R-TZ-04 keeps that conversion out of the `VObject` layer —
 * {@see \DavServices\VObject\Recur\Zone::momentOf()} refuses a `DATE`
 * outright — because a date is not a moment and a reader that pretended
 * otherwise would be answering a question nobody asked. §7.3 is where the
 * question is asked: a "floating date" is converted "in the processing of
 * calendaring REPORT requests", with the zone above. So the conversion lives
 * in the CalDAV layer, which is the layer that has a zone to do it with.
 *
 * ## Null is an answer
 *
 * A property that is not there, and a value this library cannot read, both
 * name no moment. §9.9's tables ask "has the DTSTART property?" of every row,
 * so absence is the ordinary case rather than the odd one — and a filter that
 * threw on one unreadable object in a calendar would answer nothing about the
 * other thousand.
 */
final readonly class Moments
{
    /**
     * **A zone, or a `VTIMEZONE`'s own observances.** Both are what §7.3's
     * three sources can yield: a name out of a catalogue, and the component a
     * `CALDAV:timezone` element carries, of which §9.8 says the server "MUST
     * rely on the specified VTIMEZONE component". §5.2.2's own example calls
     * one `US-Eastern`, which is no name in the IANA database — so a reader
     * that took none but nameable zones would refuse the memo's own spelling.
     *
     * @param Component $object The calendar object, for the `VTIMEZONE`
     *                          components it carries
     * @param DateTimeZone|Zone $floating The zone a floating value is read in,
     *                                    chosen as §7.3 says
     * @param int $iterations The hard limit the expansion of a carried
     *                        `VTIMEZONE`'s observances is given (R-CAL-08),
     *                        which a deployment sets on
     *                        {@see \DavServices\CalDav\Limits} and
     *                        {@see \DavServices\CalDav\Report\FloatingZone}
     *                        hands in with the zone
     */
    public function __construct(
        private Component $object,
        private DateTimeZone|Zone $floating,
        private int $iterations = Iterator::ITERATIONS,
    ) {
    }

    /**
     * The moment this property names, in UTC, or null where it names none.
     *
     * The answer is always in UTC, which is the one thing §9.9's tables are
     * written against: "Both attributes MUST be specified as 'date with UTC
     * time' value."
     *
     * **A zone whose onsets outrun the iteration ceiling names no moment
     * either** (R-CAL-09), and that is the one thing the requirement settles
     * outright: „niemals mit Abbruch". There is no `catch` for a
     * `TooManyIterations` out of the observances anywhere between here and a
     * report, so without this arm one object's own time zone turns a whole
     * report into a `500`.
     *
     * **And a refusal would be the wrong answer, which R-CAL-09's own record
     * settles.** When the `VALARM` `REPEAT` was found unbounded, the fix named
     * no new limit, because none fitted and an invented one would have refused
     * data both memos allow. The same holds here: RFC 5545 §3.6.5 constrains
     * neither an observance's frequency nor how far its rule runs, and §5.2
     * of RFC 4791 bounds no zone's onsets, so there is no precondition to
     * refuse with. What is left is the answer an unreadable value already
     * gets, and the reason is the one above — a report that failed over one
     * object would answer nothing about the other thousand.
     */
    public function of(?Property $property): ?DateTimeImmutable
    {
        if ($property === null) {
            return null;
        }

        $written = $property->value();

        try {
            $moment = self::isADate($property)
                ? $this->startOf(Date::decode($written))
                : $this->instantOf($property, DateTime::decode($written));
        } catch (ParseError | TooManyIterations) {
            return null;
        }

        // **Answered in UTC, whichever road the value came by.** Comparing is
        // indifferent to the zone an object carries, but §9.9's own tables are
        // written against "date with UTC time" values, and an answer that
        // sometimes carried a local zone would make every reader of it decide
        // again.
        return $moment?->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * The moment one instance of a series begins, in UTC, or null where it
     * begins at no moment at all.
     *
     * **The instance's start is read as the property it would be written
     * as**, which is what `CALDAV:expand` writes (§9.6.5) and the only thing
     * this class can read: a recurrence is a wall clock repeated — RFC 5545
     * §3.3.10 and §3.8.5.3 both put the arithmetic there — so the value
     * changes and the zone does not. §3.2.19 puts the `TZID` on the property,
     * and the instance is that same property with another value.
     *
     * **Null has two causes and both are ordinary.** A component that names
     * nowhere it begins has no property to write an instance like, and
     * §3.8.5.1 computes a series "from the DTSTART property"; and an instance
     * at a local time that does not exist is no moment, which §3.3.10 settles
     * — "Such recurrence instances MUST be ignored and MUST NOT be counted as
     * part of the recurrence set."
     *
     * @param Component $component What describes the instance: the master of
     *                             the series, or the component overriding it
     * @param Date|DateTime $start Where the series put this instance
     */
    public function ofTheInstance(Component $component, Date|DateTime $start): ?DateTimeImmutable
    {
        $written = $component->property('DTSTART');

        if ($written === null) {
            return null;
        }

        return $this->of(new Property($written->name(), $start->encode(), $written->parameters()));
    }

    /**
     * Whether this property's value is a `DATE` rather than a `DATE-TIME`.
     *
     * **The `VALUE` parameter decides where it is there** (§3.2.20), and the
     * length decides where it is not: §3.3.4 gives a DATE the form
     * `date-fullyear date-month date-mday`, which is eight digits, and clients
     * leave the parameter out.
     */
    public static function isADate(Property $property): bool
    {
        $said = strtoupper($property->parameter('VALUE')?->value() ?? '');

        if ($said !== '') {
            return $said === 'DATE';
        }

        return strlen($property->value()) === 8;
    }

    /**
     * One `DATE-TIME` as an instant: itself where it is UTC, in the zone its
     * `TZID` names where that can be read, and in the chosen zone otherwise.
     *
     * **A `TZID` nothing names and nothing carries leaves the value
     * floating.** That is what {@see Zones} answers — null, "never UTC" — and
     * §9.9 still has to compare the value against a range, so the chosen zone
     * is what is left. Reading it as UTC instead would move an appointment by
     * hours without saying so.
     */
    private function instantOf(Property $property, DateTime $written): ?DateTimeImmutable
    {
        $instant = $written->instant();

        if ($instant !== null) {
            return $instant;
        }

        $zone = $this->zoneOf($property) ?? $this->chosen();

        return $zone->momentOf($written);
    }

    /**
     * The moment an all-day value begins in the chosen zone.
     *
     * **Midnight, by the same road either way.** A named zone can be handed a
     * date ({@see Date::at()}); a `VTIMEZONE`'s observances answer for a wall
     * clock, so the date is asked as the local time it begins at — which is
     * what §7.3 calls converting a "floating date" to a "date with UTC time".
     */
    private function startOf(Date $date): ?DateTimeImmutable
    {
        if ($this->floating instanceof DateTimeZone) {
            return $date->at($this->floating);
        }

        return $this->floating->momentOf(DateTime::decode($date->encode() . 'T000000'));
    }

    /**
     * The chosen zone as the one question a zone is asked.
     */
    private function chosen(): Zone
    {
        return $this->floating instanceof DateTimeZone ? Named::of($this->floating) : $this->floating;
    }

    /**
     * The zone this property's own `TZID` names, or null where it names none
     * this library can read.
     *
     * **Per property, not per component.** §9.9 compares `DTEND` and `DUE`
     * beside `DTSTART`, and §3.2.19 puts the parameter on each of them
     * separately — so a `DTEND` in another zone than its `DTSTART` is a thing
     * a client may write, and {@see Zones::of()} answers for the `DTSTART`
     * alone.
     */
    private function zoneOf(Property $property): ?\DavServices\VObject\Recur\Zone
    {
        $tzid = $property->parameter('TZID')?->value();

        if ($tzid === null || $tzid === '') {
            return null;
        }

        $named = Resolver::forName($tzid);

        if ($named !== null) {
            return Named::of($named);
        }

        return self::carriedBy($this->object, $tzid, $this->iterations);
    }

    /**
     * The zone one of the object's own `VTIMEZONE` components defines, or
     * null.
     *
     * The name is matched exactly, as §3.2.19 asks: "The value of the 'TZID'
     * property parameter will be equal to the value of the 'TZID' property for
     * the matching time zone definition", and §3.1 makes property values
     * case-sensitive.
     *
     * @param int $iterations The hard limit the observances' expansion is
     *                        given (R-CAL-08). **A name out of the catalogue
     *                        spends none of it**: a zone the database has
     *                        carries every rule it has ever had, and no rule
     *                        of this library's is expanded for it.
     */
    private static function carriedBy(
        Component $object,
        string $tzid,
        int $iterations,
    ): ?\DavServices\VObject\Recur\Zone {
        foreach ($object->components('VTIMEZONE') as $zone) {
            if ($zone->property('TZID')?->value() !== $tzid) {
                continue;
            }

            $named = Resolver::resolve($zone);

            if ($named !== null) {
                return Named::of($named);
            }

            return \DavServices\VObject\TimeZone\Definition::of($zone, $iterations);
        }

        return null;
    }
}
