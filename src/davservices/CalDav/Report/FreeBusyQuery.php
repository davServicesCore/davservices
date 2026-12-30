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

namespace DavServices\CalDav\Report;

use Closure;
use DateTimeImmutable;
use DavServices\Acl\Principal;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\FreeBusy;
use DavServices\CalDav\Limits;
use DavServices\CalDav\Schedule\Inbox;
use DavServices\CalDav\TimeRange;
use DavServices\Dav\ICollection;
use DavServices\Dav\INode;
use DavServices\Dav\IResourceType;
use DavServices\Dav\Property\Answers;
use DavServices\Dav\PropFindForm;
use DavServices\Dav\ReportDepth;
use DavServices\Dav\Server;
use DavServices\Dav\VisibleMembers;
use DavServices\Exception\BadRequest;
use DavServices\Exception\DavException;
use DavServices\Exception\Forbidden;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\MalformedPath;
use DavServices\VObject\Component;
use DavServices\VObject\Property;
use DavServices\VObject\Serializer;
use DavServices\Xml\Element;
use Generator;

/**
 * Answers `CALDAV:free-busy-query`: when is this calendar busy (RFC 4791 §7.10).
 *
 * **This is how one person's time is seen without their calendar being read.**
 * §6.1.1 is where the memo says why: "Calendar users often wish to allow other
 * users to see their busy time information, without viewing the other details
 * of the calendar components (e.g., location, summary, attendees). This allows
 * a significant amount of privacy while still allowing other users to schedule
 * meetings at times when the user is likely to be free." Support for the
 * report is REQUIRED.
 *
 * Given to {@see \DavServices\Dav\Method\Report} like any other, which
 * {@see \DavServices\Plugin\CalDav} does for every server it is registered on:
 *
 *     $report->on(
 *         '{urn:ietf:params:xml:ns:caldav}free-busy-query',
 *         (new FreeBusyQuery($server))(...),
 *     );
 *
 * The body is §9.11's, and it is the shortest of the three:
 *
 *     <!ELEMENT free-busy-query (time-range)>
 *
 * ## It is the one report that does not answer with a multistatus
 *
 * §7.10: "The response body for a successful request MUST be an iCalendar
 * object that contains exactly one VFREEBUSY component that describes the busy
 * time intervals for the calendar object resources containing VEVENT, or
 * VFREEBUSY components that satisfy the Depth value and for which the current
 * user is at least granted the CALDAV:read-free-busy privilege."
 *
 * So there are no properties in the answer, no `DAV:response` elements, and no
 * `207` — a `200` carrying `text/calendar`, as §7.10.1's example shows. What
 * the busy time of those resources comes to is {@see FreeBusy}; this class is
 * what finds them and writes the object around the component.
 *
 * **The media type says more than that example does**, and both parameters
 * come from the memo that registers it rather than from this one: RFC 5545
 * §3.1.4 asks for the `charset` of a body in a MIME transport, and §8.1's
 * registration for a `component` parameter naming "the type of iCalendar
 * calendar component within the body part" — which here is
 * {@see FreeBusy::KIND} and can be nothing else, this report writing the
 * object itself. 📌 **§7.10.1's bare `Content-Type: text/calendar` does not
 * settle it**, an example being no definition; it is the same reading
 * {@see FreeBusy} already makes of the `UID` that example leaves out, where
 * §3.6.4 of RFC 5545 makes the property REQUIRED.
 *
 * **If nothing is found, the answer is still an answer**: "If no calendar
 * object resources are found to satisfy these conditions, a VFREEBUSY
 * component with no FREEBUSY property MUST be returned." A `404` would say the
 * collection is not there, which is a different thing from a quiet day.
 *
 * ## Exactly one range, and nothing else is needed
 *
 * §9.11's definition is one child, named, and not optional, and §7.10 says it
 * again: the body "MUST contain exactly one CALDAV:time-range XML element, as
 * defined in Section 9.9". A body that names none, or two, is refused whole —
 * a report over a range nobody named is a question that was not asked.
 *
 * **A child §9.11 does not name is left where it is.** It cannot change what
 * comes back, the one range deciding that, which is the reading
 * {@see CalendarMultiGet} gives a body carrying more than §9.10's own children
 * as well.
 *
 * **The range may be open at one end**, §9.9's attributes being `#IMPLIED`:
 * "Time ranges open at one end can be specified by including only one
 * attribute". The window the answer covers is then open at that end too, and
 * {@see FreeBusy} writes no property for an edge there is none of. A series
 * that never ends cannot be written out over such a range, and what comes back
 * for it is what comes back for any series past the hard limit — the component
 * as it stands.
 *
 * ## The Request-URI is a collection, and the `Depth` header says how far
 *
 * §7.10: "The CALDAV:free-busy-query REPORT request can only be run against a
 * collection (either a regular collection or a calendar collection). An attempt
 * to run the report on a calendar object resource MUST fail and return a 403
 * (Forbidden) status value." The memo names the calendar object resource
 * because that is the mistake a client makes; the sentence before it is the
 * rule, so a member that is no calendar object is refused by it as well.
 *
 * §7.10 words the depth exactly as §7.8 does — "The request MAY include a
 * Depth header. If no Depth header is included, Depth:0 is assumed" — so it is
 * read in the one place that sentence lives, {@see ReportDepth::of()}. At
 * depth zero a collection holds no calendar object resource of its own (§4.2),
 * and the answer is the empty `VFREEBUSY` above: the memo's own default rather
 * than a server's choice, and a client that wants the calendar read sends
 * `Depth: 1`, as §7.10.1's example does.
 *
 * **The members are walked through {@see VisibleMembers}**, so an object
 * concealed from a client says nothing about its busy time either. §7.10 asks
 * for the busy time of the resources "that have the CALDAV:read-free-busy or
 * DAV:read privilege granted to the current user", and which members a client
 * may see is the question a listing is already asked — keeping the answer in
 * one place is what stops the two from drifting.
 *
 * ## §6.1.1's privilege, which reaches the members and only here
 *
 * **The listing is told which privilege reaches a member**, and for this
 * report that is `CALDAV:read-free-busy`, handed in as `$reachedBy` rather
 * than named here — the memo that defines it sits a layer up. §6.1.1 is a
 * sentence about members: the privilege "controls which calendar collections,
 * regular collections, and calendar object resources are examined when a
 * CALDAV:free-busy-query REPORT request is processed", which is this walk and
 * no other. Whoever holds `DAV:read` holds it too — the same section has it
 * "aggregated in the DAV:read privilege" — so asking for the weaker one asks
 * for both, and a client that was granted only the weaker one gets the one
 * report it exists for.
 *
 * **Reaching the method is a separate question**, answered before the body is
 * read: RFC 4791 Appendix A, marked Normative, pairs `REPORT` with "DAV:read
 * or CALDAV:read-free-busy", and {@see \DavServices\Dav\Method\Report::on()}
 * is where this report says which privilege that is for it.
 * {@see \DavServices\Plugin\Acl} asks the one question it can ask that early
 * — whether any of them is held at all — and §7.10's `404` for a client
 * holding neither is R-ACL-06's setting.
 *
 * ## The organiser a publication owes
 *
 * RFC 5545 §3.6.4 gives a `VFREEBUSY` three uses — it describes "either a
 * request for free/busy time, describe a response to a request for free/busy
 * time, or describe a published set of busy time" — and what comes back here
 * is the third. Nobody sent an iTIP request, so there is nothing to reply to,
 * and this answer carries no `METHOD` at all.
 *
 * **Which makes §3.8.4.3's second conformance sentence this answer's**: "This
 * property MUST be specified in an iCalendar object that specifies the
 * publication of a calendar user's busy time." Which user it names is in its
 * description — "When publishing a "VFREEBUSY" calendar component, the
 * property is used to specify the calendar that the published busy time came
 * from" — and that is the collection the report ran on, written as the first
 * calendar user address of the principal its `DAV:owner` names. The other
 * sentence of that description, the one about "the calendar user requesting
 * the free or busy time", belongs to a reply, and that is the one
 * {@see \DavServices\Plugin\Scheduling} writes on an Outbox: the organiser
 * of the request it answers.
 *
 * **Where this server can name nobody, nothing is written.** RFC 3744 §5.1
 * lets a server "return an empty DAV:owner element as property value in case
 * no owner information is available", and RFC 6638 §2.4.1 has an address set
 * that is "not present" mean "the associated calendar user is not enabled for
 * scheduling on the server". Both are shapes the protocol admits, and busy
 * time published under a name nobody holds would specify nothing, which is
 * the one thing the sentence asks the property to do.
 *
 * ## The preconditions, and the postcondition that refuses rather than truncates
 *
 * §7.10 lists no preconditions of its own — "Preconditions: None" — but §7.8's
 * two date ones are about "any XML element specifying a range of time", and
 * this body is nothing but such an element. {@see Limits::mustTakeTheRange()}
 * holds it to §5.2.6 and §5.2.7, before an object is fetched, because a
 * precondition is a reason not to run the report.
 *
 * The postcondition is `DAV:number-of-matches-within-limits`: "The number of
 * matching calendar object resources must fall within server-specific,
 * predefined limits. For example, this postcondition might fail if the
 * specified CALDAV:time-range would cause an extremely large number of
 * calendar object resources to be considered in computing the response."
 *
 * **It counts what is considered, not what turns out to be busy.** That is the
 * memo's own word — "considered in computing the response" — and the cost of
 * the report is in the objects read rather than in the periods they come to.
 * And it refuses rather than answering in part: a `VFREEBUSY` that quietly
 * left a calendar's afternoon out would be read as a free afternoon, which is
 * worse than a refusal a client can see.
 */
final class FreeBusyQuery
{
    /**
     * What this library calls itself in an object it made.
     *
     * RFC 5545 §3.7.3 makes `PRODID` REQUIRED in a `VCALENDAR` and leaves the
     * value free, recommending the formal public identifier of ISO 9070. This
     * is the one place in the library that **produces** an iCalendar object
     * rather than passing one through — everywhere else, writing this name
     * over somebody else's work would be a lie in the file.
     */
    public const PRODUCT = '-//davServices//CalDAV Server//EN';

    /**
     * RFC 3253 §3.1.5's precondition for a report a resource does not
     * support, which is what RFC 6638 §2.3 makes of this one on an Inbox.
     */
    private const SUPPORTED_REPORT = '{DAV:}supported-report';

    private const WITHIN_LIMITS = '{DAV:}number-of-matches-within-limits';

    private const CALENDAR = 'VCALENDAR';

    /**
     * RFC 5545 §3.8.4.3, the property a publication of busy time owes.
     */
    private const ORGANIZER = 'ORGANIZER';

    /**
     * RFC 3744 §5.1, which says whose this collection is.
     */
    private const OWNER = '{DAV:}owner';

    /**
     * RFC 6638 §2.4.1, which says what that principal is called in a calendar.
     */
    private const ADDRESS_SET = '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set';

    /**
     * The one child both of those properties are read out of.
     */
    private const HREF = '{DAV:}href';

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /**
     * @param Limits $limits What the targeted collection keeps (§5.2.6,
     *                       §5.2.7), which the range is held to
     * @param int $atMost How many calendar object resources will be considered
     *                    before the report is refused (§7.10's
     *                    postcondition). R-CAL-08 makes the figure
     *                    configurable, and it is the same order of magnitude
     *                    as the memo's own cap on generated instances
     * @param (callable(): DateTimeImmutable)|null $now The clock, handed in so
     *                                                  that a test can say
     *                                                  what time it is and so
     *                                                  that one request reads
     *                                                  it once (R-ARC-05)
     * @param string $product What the answer says made it, for a deployment
     *                        that would rather be named than name this library
     * @param string|null $reachedBy The privilege that lets a member be
     *                               examined here, §6.1.1's
     *                               `CALDAV:read-free-busy`. It arrives as a
     *                               value rather than being named here
     *                               because the plugin that defines it sits a
     *                               layer up; `null` leaves every member to
     *                               whatever a listing is otherwise asked for
     */
    public function __construct(
        private readonly Server $server,
        private readonly Limits $limits = new Limits(),
        private readonly int $atMost = 5_000,
        ?callable $now = null,
        private readonly string $product = self::PRODUCT,
        private readonly ?string $reachedBy = null,
    ) {
        $this->now = $now === null
            ? static fn (): DateTimeImmutable => new DateTimeImmutable()
            : $now(...);
    }

    /**
     * Reports the busy time of everything the request reaches.
     *
     * @throws BadRequest If the body does not carry exactly one
     *                    `CALDAV:time-range`, that range is not one §9.9
     *                    admits, or the `Depth` header names a depth this
     *                    report is not defined at
     * @throws Forbidden If the Request-URI is no collection, or the
     *                   postcondition of §7.10 is violated
     */
    public function __invoke(Request $request, Element $asked): Response
    {
        $depth = ReportDepth::of($request);
        $range = self::theOneRangeIn($asked);

        $this->limits->mustTakeTheRange($range);

        $path = $this->server->path($request);
        $node = $this->server->tree()->node($path);

        if (!$node instanceof ICollection) {
            throw new Forbidden(
                'A CALDAV:free-busy-query "can only be run against a collection (either a regular collection or a calendar collection)" (RFC 4791 §7.10), and this is neither.',
            );
        }

        // **RFC 6638 §2.3's last sentence**: "Note that the
        // CALDAV:free-busy-query REPORT is not supported on scheduling Inbox
        // collections."
        //
        // A note, and it still says what the protocol is: the report has no
        // meaning there. §2.2 has an Inbox hold iTIP messages — somebody
        // else's invitations and replies — so busy time worked out from them
        // would report the owner busy at every hour anybody had ever proposed
        // to them, which is worse than refusing: it would be an answer, and a
        // wrong one.
        //
        // Refused the way RFC 3253 §3.1.5 refuses a report a resource does not
        // support. The same shape {@see \DavServices\Dav\Method\Report} uses
        // for a name it does not know — this one it does know, and not here.
        if ($node instanceof IResourceType && in_array(Inbox::INBOX, $node->resourceTypes(), true)) {
            throw new Forbidden(
                'RFC 6638 §2.3: "the CALDAV:free-busy-query REPORT is not supported on scheduling Inbox collections".',
                self::SUPPORTED_REPORT,
            );
        }

        // **The ceiling comes from this report's own limits** (R-CAL-08):
        // §5.2's values are a deployment's to set, and the expansion's hard
        // ceiling is among them, so the figure the walk spends is the one
        // configured here rather than the one this library ships with.
        $busy = new FreeBusy($range, $this->limits->iterations());
        // And the zone reads under it as well, because reading a zone walks a
        // rule too: an observance carries an `RRULE` (RFC 5545 §3.6.5), and
        // §7.3 has a floating value resolved with one.
        $zone = FloatingZone::ofTheCollections($this->server, $this->limits->iterations());
        $considered = 0;

        foreach ($this->objectsUnder($path, $node, $depth) as $where => [$member, $object]) {
            if ($considered === $this->atMost) {
                throw new Forbidden(
                    sprintf(
                        'This server considers at most %d calendar object resources in one free-busy query, and this range reaches more.',
                        $this->atMost,
                    ),
                    self::WITHIN_LIMITS,
                );
            }

            $busy->consider($object, $zone->momentsFor($object, $where, $member));
            ++$considered;
        }

        return (new Response(200, body: (new Serializer())->write(
            $this->objectAround($busy, $this->organizerOf($path, $node)),
        )))
            ->withHeader('Content-Type', Limits::MEDIA_TYPE . '; charset=utf-8; component=' . FreeBusy::KIND);
    }

    /**
     * §9.11's one child.
     *
     * @throws BadRequest If the body carries no such element, or more than one
     */
    private static function theOneRangeIn(Element $asked): TimeRange
    {
        $found = [];

        foreach ($asked->children() as $child) {
            if ($child->name() === TimeRange::NAME) {
                $found[] = $child;
            }
        }

        if (count($found) !== 1) {
            throw new BadRequest(sprintf(
                'A CALDAV:free-busy-query body "MUST contain exactly one CALDAV:time-range XML element" (RFC 4791 §7.10), and this one carries %d.',
                count($found),
            ));
        }

        return TimeRange::of($found[0]);
    }

    /**
     * The iCalendar object the component goes in.
     *
     * RFC 5545 §3.6 makes `PRODID` and `VERSION` mandatory in a `VCALENDAR`
     * and §3.4 puts the properties before the components; §5.2.4 of RFC 4791
     * has this server keep version 2.0. The order is §7.10.1's own.
     *
     * **And the organiser goes inside the busy time, not beside it.** RFC 5545
     * §3.8.4.3 is specified "within the "VFREEBUSY" calendar component", and
     * §3.6 gives a `VCALENDAR` no such property at all.
     *
     * @param string|null $organizer A calendar user address of the collection
     *                               this answers for, or null where this
     *                               server can name none
     */
    private function objectAround(FreeBusy $busy, ?string $organizer): Component
    {
        $calendar = new Component(self::CALENDAR);
        $written = $busy->component(($this->now)());

        if ($organizer !== null) {
            $written->add(new Property(self::ORGANIZER, $organizer));
        }

        $calendar->add(new Property('VERSION', Limits::VERSION));
        $calendar->add(new Property('PRODID', $this->product));
        $calendar->add($written);

        return $calendar;
    }

    /**
     * A calendar user address of whoever owns this collection, or null where
     * this server can name none.
     *
     * **The calendar the busy time came from is the collection the report ran
     * on**, whoever its members belong to: §7.10 answers about "all the
     * calendar object resources targeted by the request", and the request
     * targets one collection.
     *
     * **Read through {@see Answers} rather than from the node**, which is the
     * one way this server finds out what it says about a property: a dead
     * property store is reached there, and access control gets the first word.
     * The same reading {@see \DavServices\Plugin\Scheduling::ownerAt()} makes
     * of `DAV:owner`, and the same one it makes of the address set.
     *
     * **The first address of the set.** RFC 6638 §2.4.1 lets a user have
     * several and gives no order a reader could mean by one of them, so the
     * value this writes is the first the set holds — one address names the
     * calendar user, and that is the whole of what the sentence asks for,
     * §3.6.4's `fbprop` admitting one `ORGANIZER`.
     */
    private function organizerOf(string $path, INode $node): ?string
    {
        $href = self::firstHrefIn($this->whatIsSaidAbout($path, $node, self::OWNER));

        if ($href === null) {
            return null;
        }

        $owner = $this->principalAt($href);

        if ($owner === null) {
            return null;
        }

        [$where, $who] = $owner;

        return self::firstHrefIn($this->whatIsSaidAbout($where, $who, self::ADDRESS_SET));
    }

    /**
     * What this server answers about one property of one node.
     */
    private function whatIsSaidAbout(string $path, INode $node, string $name): mixed
    {
        return Answers::about($this->server->events(), $path, $node, PropFindForm::Named, [$name])
            ->byStatus()[200][$name] ?? null;
    }

    /**
     * The principal a URL names, with its path, or null where it names none.
     *
     * **It has to be a principal.** RFC 3744 §5.1 opens on `DAV:owner` with
     * "This property identifies a particular principal as being the "owner" of
     * the resource", so an href naming anything else has named no owner — and
     * an address read off something that is not a principal would publish busy
     * time under a name nobody holds. The same reading
     * {@see \DavServices\CalDav\Schedule\Whereabouts::principalAt()} makes.
     *
     * @return array{string, Principal}|null
     */
    private function principalAt(string $href): ?array
    {
        try {
            $path = $this->server->pathOf($href);
        } catch (DavException | MalformedPath) {
            return null;
        }

        if (!$this->server->tree()->exists($path)) {
            return null;
        }

        $node = $this->server->tree()->node($path);

        return $node instanceof Principal ? [$path, $node] : null;
    }

    /**
     * The first href such a property holds, or null where it holds none.
     *
     * Two properties are read this way here, `DAV:owner` and §2.4.1's
     * addresses, and both are defined as holding hrefs and nothing else.
     * **What is in them is read rather than assumed**, because whatever
     * answered is another plugin or a store: an element of some other name is
     * not an href, and one that arrives pretty-printed carries its own
     * indentation. The same reading
     * {@see \DavServices\CalDav\Schedule\Whereabouts::hrefsIn()} makes of the three it
     * reads there.
     *
     * **The first, and not the list**, because one href is the whole of what
     * this report can write: `fbprop` admits one `ORGANIZER`, and the rest of
     * §2.4.1's set would be read only to be dropped.
     */
    private static function firstHrefIn(mixed $property): ?string
    {
        if (!$property instanceof Element) {
            return null;
        }

        foreach ($property->children() as $child) {
            if ($child->name() === self::HREF) {
                return trim($child->text());
            }
        }

        return null;
    }

    /**
     * The calendar object resources below this path, by path.
     *
     * The walk is lazy so that the caller can stop where it must: §7.10's
     * postcondition is about a range too wide to compute over, and a report
     * refused at the limit is one that has not read the rest of the calendar.
     *
     * Each one comes with the member it was read from, so that §7.3's zone can
     * be worked out for the collection it actually sits in.
     *
     * @return Generator<string, array{INode, Component}>
     */
    private function objectsUnder(string $path, INode $node, int $depth): Generator
    {
        // **A list of what is left to visit, rather than a generator that
        // delegates to itself.** Xdebug's coverage collector falls over on a
        // generator that yields and delegates in one frame, and
        // bin/lib/TestShards.php records the three this has now cost.
        //
        // The worklist visits the same members, depth first as the recursion
        // did — and **nothing this report answers can depend on that order**,
        // which is why no test pins it: every period is folded into one
        // `VFREEBUSY`, and a range that reaches past the ceiling is refused
        // rather than cut short. Two hand probes that walked the members the
        // other way round went unnoticed for exactly that reason.
        $pending = [[$path, $node, $depth, CalendarObject::standsInACollectionOfThem(
            $this->server->tree(),
            $path,
        )]];

        while ($pending !== []) {
            [$at, $member, $left, $inACalendar] = array_shift($pending);

            if (!$member instanceof ICollection) {
                // **§7.2's upper bound.** A member that reads as one
                // `VCALENDAR` is no calendar object resource unless a calendar
                // collection holds it directly (§3), and this report may
                // "only consider calendar object resources contained in
                // calendar collections that are targeted by the REPORT
                // request". An hour from a file loose in a folder would
                // otherwise be reported as busy time of calendars that never
                // held it.
                $object = $inACalendar ? CalendarObject::of($member) : null;

                // §4.1 says what a calendar object resource is, and a member
                // that is not one — a note, something that is no file — is
                // passed over: a report that fell over on it would say nothing
                // about the calendar holding it.
                if ($object !== null) {
                    yield $at => [$member, $object];
                }

                continue;
            }

            if ($left === 0) {
                continue;
            }

            $below = [];
            $holdsObjects = $inACalendar || CalendarObject::containsCalendarObjects($member);

            foreach (
                VisibleMembers::of($this->server->events(), $at, $member, $this->reachedBy) as $under => $child
            ) {
                $below[] = [$under, $child, $left - 1, $holdsObjects];
            }

            $pending = [...$below, ...$pending];
        }
    }
}
