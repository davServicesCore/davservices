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

namespace DavServices\CalDav\Schedule;

use DavServices\VObject\Component;
use DavServices\VObject\Property;
use DavServices\VObject\Recur\Override;
use DavServices\VObject\Serializer;

/**
 * What a scheduling object resource says that its own owner is party to
 * (RFC 6638 §3.2.10, §9.3).
 *
 * §9.3 gives the property one line of purpose — "Indicates whether a
 * scheduling object resource has had a 'consequential' change made to it" —
 * so a value worked out from the consequential part of the resource keeps
 * every rule §3.2.10 lists, rather than each rule being kept by hand at the
 * place that could break it.
 *
 * ## Which part that is
 *
 * §3.2.10 says what the word means where it introduces it: an inconsequential
 * change is "one that does not directly impact **the user's own**
 * participation status", and it arises when a scheduling message update
 * "simply updates the status information of 'Attendees' due to a reply from
 * **another** 'Attendee'". §3.2.10.1 draws the same line again, from the
 * other side, telling a server which part of a resource a client's `PUT` does
 * not own: "the server MUST take any 'ATTENDEE' property changes for all
 * 'Attendees' **other than the owner** of the scheduling object resource and
 * apply those to the new resource being stored."
 *
 * So the owner's own `ATTENDEE` property is consequential and every other
 * one's status information is not: {@see self::maskedCopyOf()} takes the
 * `PARTSTAT` and the `SCHEDULE-STATUS` off each of those and leaves
 * everything else where it was. The address stays, so an attendee added or
 * taken away is a change; the `RSVP` stays, because being asked to answer is
 * not an answer; and a `VALARM`'s attendees stay untouched, RFC 5545 §3.6.6
 * making those the properties "which contain the email address of attendees to
 * receive the message" and a reminder nobody's invitation — the reading
 * {@see Instances::of()} already makes.
 *
 * ## Why the `SCHEDULE-STATUS` goes with the `PARTSTAT`
 *
 * Because §4.2 writes both in the same breath, and rule 1 of the organizer's
 * copy forbids the tag to move for either: "The server MUST also update or
 * add the 'SCHEDULE-STATUS' property parameter on each matching 'ATTENDEE'
 * iCalendar property and set its value to that of the 'REQUEST-STATUS'
 * property in the reply". A mask that took only the `PARTSTAT` would still
 * move the tag every time a reply was recorded.
 *
 * The `ORGANIZER`'s own `SCHEDULE-STATUS` is **not** masked. On an attendee's
 * copy that parameter says whether their own answer reached the organizer
 * (§3.2.1.3), which is the owner's own participation and nothing about
 * anybody else's.
 *
 * ## The instance a reply brings into being
 *
 * §4.2 has the server write an answer about one instance of a series that may
 * have no component of its own: "taking into account the fact that an
 * 'Attendee' could have created a new overridden iCalendar component to
 * indicate different participation status on one or more instances of a
 * recurring event". {@see \DavServices\CalDav\Schedule\Reply} therefore makes
 * that component — {@see Override} builds the instance exactly as the series
 * already describes it — and writes the answer on it. A tag taken over the
 * components as they stand would move for such a reply, which rule 1 forbids.
 *
 * {@see self::saysNothingTheSeriesDoesNot()} is what answers it: an overridden
 * component that, with the mask applied, is word for word what the series
 * says about that instance carries no consequential content, and is left out
 * of the reckoning. The parenthesis above is what makes that safe — such a
 * component exists "to indicate different participation status", and that is
 * the very thing the mask takes off.
 *
 * ## The value
 *
 * A SHA-256 of the canonical form, in the `opaque-tag` of RFC 2616 §3.11 that
 * §8.2 and §9.3 both ask for — a `quoted-string`, so the digest arrives
 * between double quotes. Canonical means written out again by
 * {@see Serializer} rather than compared as it arrived: a resource the server
 * has read and written back is byte for byte its own serialisation, and one a
 * client sent is not, so two forms of the same data must not come to two
 * tags.
 *
 * 📌 Rejected is reusing `DAV:getetag`. The entity tag covers the whole
 * content — {@see \DavServices\Backend\File\CalendarBackend} hashes the file —
 * which is what makes it the wrong answer here and the right one for
 * synchronisation, as §3.2.10 says in so many words: "Normal ETag-based
 * precondition tests are used in all other cases, e.g., for synchronization."
 */
final class ScheduleTag
{
    private const ATTENDEE = 'ATTENDEE';

    private const PARTSTAT = 'PARTSTAT';

    private const RECURRENCE_ID = 'RECURRENCE-ID';

    /**
     * The tag of that resource, ready to be sent as a header field value.
     *
     * @param Component $object The `VCALENDAR` of one scheduling object
     *                          resource
     * @param list<string> $owner The calendar user addresses of the owner of
     *                            the collection it is in (§2.4.1)
     */
    public static function of(Component $object, array $owner): string
    {
        $canonical = (new Serializer())->write(self::consequentialPartOf($object, $owner));

        return '"' . hash('sha256', $canonical) . '"';
    }

    /**
     * §3.2.10.1's merge: what the others answered, carried from the stored
     * resource onto the one about to replace it.
     *
     * > the server MUST take any "ATTENDEE" property changes for all
     * > "Attendees" other than the owner of the scheduling object resource
     * > and apply those to the new resource being stored.
     *
     * **This is only ever asked where the two tags agree**, and that is what
     * makes it short. Everything the tag covers is identical in the two
     * resources, so no attendee can have been added, taken away or renamed
     * between them, and the only `ATTENDEE` property change there is room for
     * is the two parameters the mask takes off. Applying those two therefore
     * applies "any" of them.
     *
     * **And a whole component may be carried over for the same reason.** A
     * reply about one instance of a series brings a component into being
     * ({@see self::saysNothingTheSeriesDoesNot()}), and a component the
     * stored resource has while the incoming one does not can only be such a
     * one: a component carrying anything the tag covers would have made the
     * two tags differ, and the request would never have got here. So it is
     * another attendee's answer, which is exactly what this sentence is about.
     *
     * @param Component $incoming What the client is storing, changed in place
     * @param Component $stored The resource as it stands
     * @param list<string> $owner The owner's own calendar user addresses
     *
     * @return bool Whether anything was carried over, and the incoming
     *              resource has to be stored as it now stands
     */
    public static function carriedOver(Component $incoming, Component $stored, array $owner): bool
    {
        $written = false;

        foreach (Instances::of($stored) as $component) {
            $named = $component->property(self::RECURRENCE_ID)?->value();
            $same = $named === null
                ? Instances::theMasterOf($incoming)
                : Instances::theOverrideOf($incoming, $named);

            if ($same === null) {
                $incoming->add($component->copy());
                $written = true;

                continue;
            }

            $written = self::answersCarriedInto($same, $component, $owner) || $written;
        }

        return $written;
    }

    /**
     * The status information of every attendee but the owner, as the stored
     * component holds it, written onto the one that is to replace it.
     *
     * A parameter the stored resource does not carry is taken off rather than
     * left standing: what is being applied is the state of the resource and
     * not a list of additions, and a `SCHEDULE-STATUS` the client sent back
     * would otherwise claim a delivery the server never made.
     *
     * @param Component $same The incoming component, changed in place
     * @param Component $component The stored one it answers to
     * @param list<string> $owner
     *
     * @return bool Whether anything was written
     */
    private static function answersCarriedInto(Component $same, Component $component, array $owner): bool
    {
        $written = false;

        foreach ($component->properties(self::ATTENDEE) as $attendee) {
            if (in_array($attendee->value(), $owner, true)) {
                continue;
            }

            foreach ($same->properties(self::ATTENDEE) as $theirs) {
                if ($theirs->value() === $attendee->value()) {
                    $written = self::statusCarriedInto($theirs, $attendee) || $written;
                }
            }
        }

        return $written;
    }

    /**
     * The two parameters themselves, from the one property to the other.
     *
     * @return bool Whether either of them was different
     */
    private static function statusCarriedInto(Property $theirs, Property $attendee): bool
    {
        $written = false;

        foreach ([self::PARTSTAT, DeliveryStatus::NAME] as $name) {
            $held = $attendee->parameter($name);
            $sent = $theirs->parameter($name);

            if ($held?->values() === $sent?->values()) {
                continue;
            }

            if ($held === null) {
                unset($theirs[$name]);
            } else {
                $theirs[$name] = $held;
            }

            $written = true;
        }

        return $written;
    }

    /**
     * The same object with everything inconsequential taken out of it.
     *
     * The object's own properties travel as they are — `PRODID`, `VERSION`
     * and the rest are nobody's participation status — and so does every
     * component the mask leaves something to say.
     *
     * @param list<string> $owner
     */
    private static function consequentialPartOf(Component $object, array $owner): Component
    {
        $written = new Component($object->name());

        foreach ($object->properties() as $property) {
            $written->add($property->copy());
        }

        $master = Instances::theMasterOf($object);

        foreach ($object->components() as $component) {
            $masked = self::maskedCopyOf($component, $owner);

            if ($master !== null && self::saysNothingTheSeriesDoesNot($masked, $master, $owner)) {
                continue;
            }

            $written->add($masked);
        }

        return $written;
    }

    /**
     * That component with the status information of every attendee but the
     * owner taken off it.
     *
     * Addresses are compared exactly, §3.1's own comparison and the one
     * {@see SchedulingObject} makes for the same reason: "all other property
     * values are case-sensitive, unless otherwise stated" (RFC 5545 §3.1),
     * and nothing states otherwise of a `CAL-ADDRESS`.
     *
     * @param list<string> $owner
     */
    private static function maskedCopyOf(Component $component, array $owner): Component
    {
        $masked = $component->copy();

        foreach ($masked->properties(self::ATTENDEE) as $attendee) {
            if (in_array($attendee->value(), $owner, true)) {
                continue;
            }

            unset($attendee[self::PARTSTAT], $attendee[DeliveryStatus::NAME]);
        }

        return $masked;
    }

    /**
     * Whether that masked instance is exactly what the series already says
     * about it, and so holds nothing of its own to count.
     *
     * A component with no `RECURRENCE-ID` overrides nothing (RFC 5545
     * §3.8.4.4), and one naming an instance the series cannot produce — a
     * date against a date-time, a master with no `DTSTART` — is the series
     * saying nothing about it at all, so both keep what they hold.
     *
     * @param Component $instance The component as the mask leaves it
     * @param Component $master The component that defines the set, unmasked
     * @param list<string> $owner
     */
    private static function saysNothingTheSeriesDoesNot(
        Component $instance,
        Component $master,
        array $owner,
    ): bool {
        $named = $instance->property(self::RECURRENCE_ID);

        if ($named === null) {
            return false;
        }

        $asTheSeriesHasIt = Override::of($master, $named);

        if ($asTheSeriesHasIt === null) {
            return false;
        }

        $serializer = new Serializer();

        return $serializer->write(self::maskedCopyOf($asTheSeriesHasIt, $owner))
            === $serializer->write($instance);
    }
}
