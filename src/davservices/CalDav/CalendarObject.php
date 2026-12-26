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
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;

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
     * §5.3.2.1: "(CALDAV:valid-calendar-data): The resource submitted in the
     * PUT request, or targeted by a COPY or MOVE request, MUST be valid data
     * for the media type being specified (i.e., MUST contain valid iCalendar
     * data)".
     *
     * **The charset half, asked of the octets before anything reads them**, and
     * §8.1 is what makes it this precondition's: it registers the type that
     * sentence means by "the media type being specified", and the charset it
     * registers is one — "The charset supported by this revision of iCalendar
     * is UTF-8." §3.1.4 says the same of a stream, so octets no UTF-8 decoder
     * can read are not valid data for the type.
     *
     * **The duty itself is §6's first half**: "Applications MUST generate
     * iCalendar streams in the UTF-8 charset". This server gives back the
     * octets it was given — what a client wrote is what a client reads — so
     * octets it stores are octets it will one day serve, and a stream no UTF-8
     * decoder can read is not one generated in the UTF-8 charset. Refusing at
     * the door is the only place the question can be asked, a writer that
     * transcoded or choked later being the wrong answer for a writer.
     *
     * 📌 **The second half is rejected as the ground**, and names the same
     * charset: "and MUST accept an iCalendar stream in the UTF-8 or US-ASCII
     * charset." A duty to accept is a lower bound on what the server takes in
     * and says nothing whatever about what it may refuse; read as a ground for
     * refusing, it would be read backwards.
     *
     * It is kept whole all the same. It asks for two charsets and this knows
     * one, which costs nothing, because RFC 3629 §1 makes every US-ASCII
     * stream a UTF-8 stream: "US-ASCII characters are encoded in one octet
     * having the normal US-ASCII value, and any octet with such a value can
     * only stand for a US-ASCII character, and nothing else."
     *
     * @throws Forbidden If the octets are no UTF-8
     */
    public static function mustBeWrittenInUtf8(string $bytes): void
    {
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return;
        }

        throw new Forbidden(
            'A calendar object is written in UTF-8 (RFC 5545 §8.1): '
                . 'the CALDAV:valid-calendar-data precondition of RFC 4791 §5.3.2.1.',
            TimeZone::VALID,
        );
    }

    /**
     * And the other half of the same precondition: everything RFC 5545 asks of
     * what the octets turned out to hold, which is what {@see Validator} has
     * answered from the start and nothing on this path ever asked it.
     *
     * **A `Severity::Repair` is refused beside a `Severity::Error`**, because
     * both of them name a broken MUST — they differ in whether the
     * specification leaves one way to put it right, and no sentence of RFC
     * 4791 lets this server put a client's submission right instead of
     * refusing it. RFC 5545 §3.6 argues the same way from the other side:
     * "SHOULD NOT silently drop any components as that can lead to user data
     * loss".
     *
     * **A `Severity::Warning` is let through**, because it says nothing is
     * broken. The rules behind one stand under the grammar's "; The following
     * is OPTIONAL," and "; but SHOULD NOT occur more than once.", and a SHOULD
     * NOT that is not followed leaves the data valid.
     *
     * @throws Forbidden If anything in the object breaks a MUST
     */
    public static function mustHoldValidData(Component $object): void
    {
        foreach ((new Validator())->check($object) as $finding) {
            if ($finding->severity() === Severity::Warning) {
                continue;
            }

            throw new Forbidden(
                sprintf(
                    'A calendar object holds valid iCalendar data, and this does not at %s: %s '
                        . '(the CALDAV:valid-calendar-data precondition of RFC 4791 §5.3.2.1).',
                    $finding->where(),
                    $finding->message(),
                ),
                TimeZone::VALID,
            );
        }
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
     * So a resource carries at most one `UID`, which is half of what R-CAL-07
     * asks for.
     *
     * **A component without one is passed over here**, and the other half is
     * answered by {@see self::mustHoldValidData()} instead. §4.1 has no
     * sentence making a component carry a `UID`: all three of its sentences
     * speak of components "that have different UID property values" or "with
     * the same UID property value", which presuppose a value rather than
     * asking for one. The kinds that must have one are made to by RFC 5545
     * §§3.6.1 to 3.6.4, so a `VEVENT` without a `UID` is not valid iCalendar
     * data, and §5.3.2.1's precondition about valid data is the one that
     * plainly fits it.
     *
     * 📌 **Answering it here instead is rejected**, which is what this guard
     * did until the validator reached the write path. It read §4.1's rule as
     * unsatisfiable where there is no `UID` and called the resource no
     * resource — an inference, against a sentence of RFC 5545 that is broken
     * outright. Neither memo fixes an order between the preconditions, so the
     * one whose sentence is plainly broken answers.
     *
     * **A resource of nothing but zones carries no `UID` either way**, because
     * a `VTIMEZONE` has none — §3.6.5 gives it a `TZID` instead — and §5.2.3
     * licenses such a resource.
     *
     * @throws Forbidden If it holds more than one `UID`
     */
    private static function mustHoldOneUid(Component $object): void
    {
        $uids = [];

        foreach ($object->components() as $component) {
            $uid = $component->property(self::UID)?->value() ?? '';

            // **Counted wherever there is one**, whatever the kind, because
            // the sentence above is about components "that have different UID
            // property values" and says nothing about which kinds they are.
            if ($uid === '') {
                continue;
            }

            if (!in_array($uid, $uids, true)) {
                $uids[] = $uid;
            }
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
