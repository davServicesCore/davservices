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

use DavServices\CalDav\Schedule\Inbox;
use DavServices\Dav\IFile;
use DavServices\Dav\INode;
use DavServices\Dav\IResourceType;
use DavServices\Dav\Tree;
use DavServices\Exception\DavException;
use DavServices\Exception\Forbidden;
use DavServices\Uri\Path;
use DavServices\VObject\Component;
use DavServices\VObject\ParseError;
use DavServices\VObject\Reader;

/**
 * Whether a node of the tree is a calendar object, and which one (RFC 4791
 * §4.1).
 *
 * **The question CalDAV asks at every write.** The limits of §5.2 are each
 * about "a calendar object resource stored in a calendar collection", and
 * §4.1's own restrictions are about the same thing — so "is this one, and what
 * is in it" is asked in one place, the way {@see \DavServices\CardDav\AddressObject}
 * asks it for a card.
 *
 * **And what §4.1 asks of a resource is asked here too** — one type of
 * component, no `METHOD` property, one `UID`, and a `VTIMEZONE` for every zone
 * the object names. {@see mustBeOneResource()} is that half, and it is the
 * `CALDAV:valid-calendar-object-resource` precondition of §5.3.2.1: "The
 * resource submitted in the PUT request, or targeted by a COPY or MOVE
 * request, MUST obey all restrictions specified in Section 4.1".
 *
 * **What it cannot ask is whether the `UID` is free**, because that is a
 * question about the collection and not about the object: §4.1 wants it
 * "unique in the scope of the calendar collection in which they are stored",
 * which only the layer that can see the collection knows.
 * {@see \DavServices\Plugin\CalDav} asks it, with
 * `CALDAV:no-uid-conflict`.
 *
 * ## `VTIMEZONE` is not a kind of its own, except when it is
 *
 * §5.2.3 draws that line in one sentence: "The empty-element tag
 * `<C:comp name="VTIMEZONE"/>` MUST only be specified if support for calendar
 * object resources that only contain VTIMEZONE components is provided or
 * desired. Support for VTIMEZONE components in calendar object resources that
 * contain VEVENT or VTODO components is always assumed."
 *
 * So an event and the zone that event needs are **one** kind, not two — §4.1
 * says the same thing from the other side, excepting "VTIMEZONE components,
 * which MUST be specified for each unique TZID parameter value specified in
 * the iCalendar object". An object of nothing but zones, on the other hand,
 * has to be able to name its kind, or a collection could not be said to take
 * it.
 */
final class CalendarObject
{
    private const VCALENDAR = 'VCALENDAR';

    private const VTIMEZONE = 'VTIMEZONE';

    /** §5.3.2.1's precondition for everything §4.1 asks of a resource. */
    public const VALID_OBJECT = '{urn:ietf:params:xml:ns:caldav}valid-calendar-object-resource';

    /**
     * The property §4.1 forbids outright, and the parameter that asks for a
     * zone.
     */
    private const METHOD = 'METHOD';

    private const TZID = 'TZID';

    private const UID = 'UID';

    /**
     * The components RFC 5545 makes carry a `UID`: the grammars of §3.6.1,
     * §3.6.2, §3.6.3 and §3.6.4 each open with `dtstamp / uid` under two
     * comment lines of their own —
     *
     * > ; The following are REQUIRED,
     * > ; but MUST NOT occur more than once.
     *
     * **Written as the kinds that have one rather than the kinds that have
     * not**, because the list of the latter cannot be finished. §3.6.5 gives
     * `VTIMEZONE` a `TZID` instead and §3.6.6 gives `VALARM` an `ACTION` and a
     * `TRIGGER`, which are the memo's other two components — but §3.6's
     * grammar also admits `x-comp` and `iana-comp`, whose only content is
     * `1*contentline`, and RFC 4791 §5.3.3 makes a server support them:
     * "Servers MUST support the use of non-standard components, properties,
     * and parameters in calendar object resources stored via the PUT method."
     * A kind nobody has defined yet cannot be named in an exception.
     *
     * @var list<string>
     */
    private const CARRIES_A_UID = ['VEVENT', 'VTODO', 'VJOURNAL', 'VFREEBUSY'];

    /**
     * The one iCalendar object this node holds, or null where it holds none.
     */
    public static function of(INode $node): ?Component
    {
        if (!$node instanceof IFile) {
            return null;
        }

        return self::in($node->get());
    }

    /**
     * The one iCalendar object this text holds, or null.
     *
     * The same question asked of bytes rather than of a node, because
     * §5.3.2.1 asks it of "the resource submitted in the PUT request" — a body
     * on its way in, which has no node yet.
     *
     * @param resource|string $text As {@see Reader} takes it
     */
    public static function in(mixed $text): ?Component
    {
        $object = null;

        try {
            foreach ((new Reader($text))->objects() as $read) {
                if ($object !== null) {
                    // A second one is read far enough to know that it is there
                    // and no further: whatever else the file holds, it is not
                    // one calendar object.
                    return null;
                }

                $object = $read;
            }
        } catch (ParseError) {
            return null;
        }

        // **Compared without regard to case**, because RFC 5234 §2.3 says what
        // the quotes in §3.4's `"BEGIN" ":" "VCALENDAR"` mean: "ABNF strings
        // are case insensitive". RFC 5545 §3.1 says the same of the names
        // inside, and {@see \DavServices\VObject\Component} already looks them
        // up that way — a reader that answered only to the shouted spelling
        // would refuse legal iCalendar as invalid.
        if ($object === null || strcasecmp($object->name(), self::VCALENDAR) !== 0) {
            return null;
        }

        return $object;
    }

    /**
     * The collections whose direct children are calendar object resources,
     * each named by the memo that says so.
     *
     * RFC 4791 §3 for the first: "each calendar collection contains a number
     * of resources representing calendar objects as its direct child
     * resource." RFC 6638 §2.2 for the second, in as many words: "Scheduling
     * Inbox collections MUST only contain calendar object resources that obey
     * the restrictions specified in iTIP".
     *
     * **A scheduling Outbox is not one of them.** §2.1 makes it "the target
     * for busy time information requests, and to manage privileges that apply
     * to outgoing scheduling requests", and no sentence there says its
     * children are calendar object resources — so it is left out rather than
     * added for symmetry.
     *
     * @var list<string>
     */
    private const HOLDS_OBJECTS = [Calendar::CALENDAR, Inbox::INBOX];

    /**
     * **Whether a collection holds calendar object resources as its direct
     * children**, asked of whatever a deployment published rather than of this
     * library's own classes: a backend that answers `CALDAV:calendar` in its
     * `DAV:resourcetype` has said so as plainly as {@see Calendar} does.
     */
    public static function containsCalendarObjects(INode $node): bool
    {
        if (!$node instanceof IResourceType) {
            return false;
        }

        foreach ($node->resourceTypes() as $type) {
            if (in_array($type, self::HOLDS_OBJECTS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * **Whether anything above a path holds calendar object resources**, which
     * is what makes the thing at it one at all.
     *
     * §7.2 forbids a report considering anything else: "servers MUST only
     * consider calendar object resources contained in calendar collections that
     * are targeted by the REPORT request". A file loose in a folder that no
     * calendar holds is therefore not a match a filter rejected — it is not a
     * candidate, and §7.8 says the same from the other side, searching "for
     * all calendar object resources that match a specified filter".
     *
     * 📌 **Anywhere above, not the direct collection alone**, and that is
     * §4.2 restriction (b)'s own doing: a calendar may hold "collections that
     * are not calendar collections", and of those the memo says "This
     * specification does not define how collections contained in a calendar
     * collection are used or how they relate to any calendar object resources
     * contained in the calendar collection." Where a memo says in as many words
     * that it defines nothing, there is nothing to obey, and the narrower
     * reading would have been this library inventing a restriction and
     * silently dropping what deployments already store. §7.9 points the same
     * way for the hrefs of a `calendar-multiget`, which "MAY refer to calendar
     * object resources at any depth within the collection".
     *
     * **A path whose collections are not there is in none**, which is the
     * honest answer rather than an error: a report that fell over on a href
     * pointing nowhere would say nothing about the calendars it was asked
     * about.
     */
    public static function standsInACollectionOfThem(Tree $tree, string $path): bool
    {
        [$collection] = Path::split($path);

        while ($collection !== '') {
            try {
                if (self::containsCalendarObjects($tree->node($collection))) {
                    return true;
                }
            } catch (DavException) {
                return false;
            }

            [$collection] = Path::split($collection);
        }

        return false;
    }

    /**
     * The kinds of component in the object, each once, in the order they first
     * appear.
     *
     * `VTIMEZONE` is left out where anything else is there, for the reason
     * §5.2.3 gives — and is the answer where it is all there is.
     *
     * @return list<string>
     */
    public static function kindsIn(Component $object): array
    {
        $kinds = [];

        foreach ($object->components() as $component) {
            $name = strtoupper($component->name());

            if (!in_array($name, $kinds, true)) {
                $kinds[] = $name;
            }
        }

        $besideTheZones = array_values(array_filter(
            $kinds,
            static fn (string $kind): bool => $kind !== self::VTIMEZONE,
        ));

        return $besideTheZones === [] ? $kinds : $besideTheZones;
    }

    /**
     * The one `UID` an object carries, or null where it carries none.
     *
     * **This is what identifies the event rather than the resource.** RFC 5545
     * §3.8.4.7 calls it "the persistent, globally unique identifier", §4.1 of
     * RFC 4791 makes it unique within a calendar collection, and RFC 5546
     * §3.2.2 decides by it alone whether an incoming `REQUEST` is a new event
     * or a change to one the recipient already has: "If the 'UID' property
     * value in the 'REQUEST' is not found on the recipient's calendar, then the
     * 'REQUEST' is for a new 'VEVENT' calendar component."
     *
     * One `UID` is all there is to ask for in a stored resource, which is what
     * {@see mustBeOneResource()} holds an object to. Asked of anything else it
     * answers with the first one it finds.
     *
     * **Null is the resource of nothing but time zones**: a `VTIMEZONE` has a
     * `TZID` and no `UID` (RFC 5545 §3.6.5), and §5.2.3 licenses such a
     * resource. A component carrying an empty `UID` is passed over for the
     * same reason it is refused by {@see mustBeOneResource()} — the empty
     * string identifies nothing, and reading it as an identifier would make
     * every broken object the same event.
     */
    public static function uidIn(Component $object): ?string
    {
        foreach ($object->components() as $component) {
            $uid = $component->property(self::UID)?->value();

            if ($uid !== null && $uid !== '') {
                return $uid;
            }
        }

        return null;
    }
    /**
     * Holds an object to everything §4.1 asks of a calendar object resource.
     *
     * Four sentences of that section, each refused with
     * `CALDAV:valid-calendar-object-resource` because §5.3.2.1 says the
     * precondition covers "all restrictions specified in Section 4.1".
     *
     * **What is not here is the uniqueness of the `UID`**, which §4.1 asks for
     * "in the scope of the calendar collection in which they are stored" — a
     * question about the collection, answered by the layer that can see one.
     *
     * @throws Forbidden If the object is not one resource
     */
    public static function mustBeOneResource(Component $object): void
    {
        self::mustSpecifyNoMethod($object);
        self::mustHoldOneKind($object);
        self::mustHoldOneUid($object);
        self::mustCarryEveryZoneItNames($object);
    }

    /**
     * §4.1: "Calendar object resources contained in calendar collections MUST
     * NOT specify the iCalendar METHOD property."
     *
     * The property belongs to iTIP, where an object is a message between
     * calendar users — RFC 5546 §1.4 — rather than something a collection
     * keeps. §5.3.2.1 names it as one of its two examples.
     *
     * @throws Forbidden If it specifies one
     */
    private static function mustSpecifyNoMethod(Component $object): void
    {
        if ($object->property(self::METHOD) === null) {
            return;
        }

        throw new Forbidden(
            'A calendar object resource specifies no METHOD property (RFC 4791 §4.1): the CALDAV:valid-calendar-object-resource precondition of §5.3.2.1.',
            self::VALID_OBJECT,
        );
    }

    /**
     * §4.1: "MUST NOT contain more than one type of calendar component (e.g.,
     * VEVENT, VTODO, VJOURNAL, VFREEBUSY, etc.) with the exception of
     * VTIMEZONE components".
     *
     * {@see kindsIn()} has the exception in it already, so one kind coming
     * back is one kind in the sense the sentence means.
     *
     * @throws Forbidden If it holds more than one
     */
    private static function mustHoldOneKind(Component $object): void
    {
        $kinds = self::kindsIn($object);

        if (count($kinds) <= 1) {
            return;
        }

        throw new Forbidden(
            sprintf(
                'A calendar object resource holds one type of component, not %s (RFC 4791 §4.1): '
                    . 'the CALDAV:valid-calendar-object-resource precondition of §5.3.2.1.',
                implode(' and ', $kinds),
            ),
            self::VALID_OBJECT,
        );
    }

    /**
     * §4.1, both halves of one rule: "Calendar components in a calendar
     * collection that have different UID property values MUST be stored in
     * separate calendar object resources. Calendar components with the same
     * UID property value, in a given calendar collection, MUST be contained in
     * the same calendar object resource."
     *
     * So a resource carries exactly one `UID`, which is what R-CAL-07 asks
     * for. **Not none either**, of the kinds that have to have one: RFC 5545
     * makes `uid` REQUIRED in each of the four {@see self::CARRIES_A_UID}
     * names, and the rule above has nothing to hold on a component without
     * one.
     *
     * **A resource of nothing but zones has no `UID` to carry**, because a
     * `VTIMEZONE` has none — §3.6.5 gives it a `TZID` instead — and §5.2.3
     * licenses such a resource. The same holds of a component this memo never
     * defined, which RFC 4791 §5.3.3 makes a server support: asking a
     * `X-ABC-THING` for a `UID` would be asking for a property no grammar
     * gives it, and refusing what §5.2.3 let the calendar publish.
     *
     * @throws Forbidden If it holds more than one `UID`, or a component of a
     *                   kind that carries one without one
     */
    private static function mustHoldOneUid(Component $object): void
    {
        $uids = [];

        foreach ($object->components() as $component) {
            $uid = $component->property(self::UID)?->value() ?? '';

            // **Counted wherever there is one**, whatever the kind, because
            // the sentence below is about components "that have different UID
            // property values" and says nothing about which kinds they are.
            if ($uid !== '') {
                if (!in_array($uid, $uids, true)) {
                    $uids[] = $uid;
                }

                continue;
            }

            // **And asked only of the kinds the memo gives one.** A component
            // without a `UID` breaks no rule unless RFC 5545 made it carry
            // one, which {@see self::CARRIES_A_UID} is the list of.
            if (!in_array(strtoupper($component->name()), self::CARRIES_A_UID, true)) {
                continue;
            }

            throw new Forbidden(
                sprintf(
                    'A %s in a calendar carries a UID (RFC 5545 §3.6.1 to §3.6.4, RFC 4791 §4.1): '
                        . 'the CALDAV:valid-calendar-object-resource precondition of §5.3.2.1.',
                    strtoupper($component->name()),
                ),
                self::VALID_OBJECT,
            );
        }

        if (count($uids) <= 1) {
            return;
        }

        throw new Forbidden(
            'Components with different UIDs belong in separate calendar object resources (RFC 4791 §4.1): the CALDAV:valid-calendar-object-resource precondition of §5.3.2.1.',
            self::VALID_OBJECT,
        );
    }

    /**
     * §4.1's exception has a duty in it: `VTIMEZONE` components "MUST be
     * specified for each unique TZID parameter value specified in the
     * iCalendar object". RFC 5545 §3.2.19 says the same sentence, and adds
     * what the two values have to do with each other: "The value of the 'TZID'
     * property parameter will be equal to the value of the 'TZID' property for
     * the matching time zone definition."
     *
     * **A solidus is no exemption.** §3.2.19 reads "The presence of the SOLIDUS
     * character as a prefix, indicates that this 'TZID' represents a unique ID
     * in a globally defined time zone registry (when such registry is
     * defined)" — and the parenthesis is the point, because none of the memos
     * here defines one. The grammar puts the prefix inside the parameter value
     * (`tzidparam = "TZID" "=" [tzidprefix] paramtext`), so a prefixed
     * identifier is one of the "unique TZID parameter value[s]" the sentence
     * asks for a component for.
     *
     * **The comparison is exact.** RFC 5545 §3.1 makes names case-insensitive
     * and leaves values alone — "Property values are case sensitive unless
     * otherwise stated" — and both of these are values.
     *
     * @throws Forbidden If the object names a zone it does not carry
     */
    private static function mustCarryEveryZoneItNames(Component $object): void
    {
        $carried = [];

        foreach ($object->components(self::VTIMEZONE) as $zone) {
            $carried[] = $zone->property(self::TZID)?->value() ?? '';
        }

        foreach (self::zonesNamedIn($object) as $named) {
            if (!in_array($named, $carried, true)) {
                throw new Forbidden(
                    sprintf(
                        'The object names the time zone "%s" without carrying it (RFC 4791 §4.1): '
                            . 'the CALDAV:valid-calendar-object-resource precondition of §5.3.2.1.',
                        $named,
                    ),
                    self::VALID_OBJECT,
                );
            }
        }
    }

    /**
     * Every zone a `TZID` parameter names, anywhere in the object.
     *
     * **Anywhere**, because §4.1 says "specified in the iCalendar object"
     * rather than naming the properties: a `VALARM`'s `TRIGGER` carries one as
     * readily as a `DTSTART` does, and it sits a component deeper.
     *
     * @return list<string>
     */
    private static function zonesNamedIn(Component $component): array
    {
        $named = [];

        foreach ($component->properties() as $property) {
            $zone = $property->parameter(self::TZID)?->value();

            if ($zone !== null && $zone !== '' && !in_array($zone, $named, true)) {
                $named[] = $zone;
            }
        }

        foreach ($component->components() as $inside) {
            foreach (self::zonesNamedIn($inside) as $zone) {
                if (!in_array($zone, $named, true)) {
                    $named[] = $zone;
                }
            }
        }

        return $named;
    }
}
