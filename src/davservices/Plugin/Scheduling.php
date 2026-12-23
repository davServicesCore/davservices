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

namespace DavServices\Plugin;

use DateTimeImmutable;
use DavServices\Acl\Principal;
use DavServices\Backend\ICalendarUserBackend;
use DavServices\CalDav\Calendar;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\FreeBusy;
use DavServices\CalDav\Limits;
use DavServices\CalDav\Report\FloatingZone;
use DavServices\CalDav\Schedule\Answer;
use DavServices\CalDav\Schedule\DeliveryStatus;
use DavServices\CalDav\Schedule\ForceSend;
use DavServices\CalDav\Schedule\FreeBusyRequest;
use DavServices\CalDav\Schedule\Inbox;
use DavServices\CalDav\Schedule\Instances;
use DavServices\CalDav\Schedule\Modification;
use DavServices\CalDav\Schedule\Outbox;
use DavServices\CalDav\Schedule\Privileges;
use DavServices\CalDav\Schedule\Reply;
use DavServices\CalDav\Schedule\Reschedule;
use DavServices\CalDav\Schedule\Restriction;
use DavServices\CalDav\Schedule\ScheduleAgent;
use DavServices\CalDav\Schedule\ScheduleResponse;
use DavServices\CalDav\Schedule\ScheduleTag;
use DavServices\CalDav\Schedule\SchedulingMessage;
use DavServices\CalDav\Schedule\SchedulingObject;
use DavServices\Dav\Event\AfterCopy;
use DavServices\Dav\Event\AfterMethod;
use DavServices\Dav\Event\AfterMove;
use DavServices\Dav\Event\AfterUnbind;
use DavServices\Dav\Event\BeforeCopy;
use DavServices\Dav\Event\BeforeCreateFile;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\BeforeMove;
use DavServices\Dav\Event\BeforeUnbind;
use DavServices\Dav\Event\BeforeWriteContent;
use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\INode;
use DavServices\Dav\IResourceType;
use DavServices\Dav\Method\Post;
use DavServices\Dav\Property\Answers;
use DavServices\Dav\PropFindForm;
use DavServices\Dav\PropFindResult;
use DavServices\Dav\Server;
use DavServices\Dav\VisibleMembers;
use DavServices\Event\EventEmitter;
use DavServices\Exception\BadRequest;
use DavServices\Exception\DavException;
use DavServices\Exception\Forbidden;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\PayloadTooLarge;
use DavServices\Exception\PreconditionFailed;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\MalformedPath;
use DavServices\Uri\Path;
use DavServices\VObject\Component;
use DavServices\VObject\Parameter;
use DavServices\VObject\Property;
use DavServices\VObject\Serializer;
use DavServices\Xml\Element;
use Generator;

/**
 * Where a calendar user's scheduling collections are, and what a change to an
 * event sends (R-CAL-30, R-CAL-31, R-CAL-32).
 *
 *     $scheduling = new Scheduling($server, $calendarUsers);
 *
 *     $scheduling->register();
 *
 * With a `POST` to hang §5's busy time request on, where the application
 * answers that method at all:
 *
 *     $post = new Post($server);
 *
 *     $scheduling->register($post);
 *     $server->onMethod('POST', $post(...));
 *
 * RFC 6638, "CalDAV Scheduling", June 2012 — and after three chunks on a
 * vendor document with no RFC, this one has conformance clauses, named
 * preconditions and an IANA registration again.
 *
 * ## It answers two properties, guards two collections, and delivers
 *
 * - **`CALDAV:schedule-inbox-URL`** (§2.2.1) and
 *   **`CALDAV:schedule-outbox-URL`** (§2.1.1) on a principal, each holding a
 *   `DAV:href` to the collection of that name.
 * - §2's "clients have no way to create or delete them", which is a `DELETE`
 *   refused.
 * - **§3.2.1.1's Create and §3.2.1.2's Modify**: an organizer's event reaches
 *   the Inbox of everybody on the attendee list, a change to it tells each of
 *   them what §3.2.1.2's table says they are to be told, and the stored
 *   resource says what came of each delivery
 *   ({@see self::deliverOnWrite()}).
 * - **§3.2.1.3's Remove**: and their removal of it sends the cancellation
 *   ({@see self::readWhatIsGoing()}), which §3.2.3.2 asks for of a `DELETE` of
 *   the resource and of a `DELETE` of the whole calendar collection alike.
 * - **§3.2.3.3's and §3.2.3.4's two notes**: a `MOVE` out of a calendar
 *   collection is that removal ({@see self::readWhatAMoveTakesAway()}), and a
 *   `COPY` or `MOVE` into one from outside is §3.2.3.1's table all over again
 *   ({@see self::readWhatIsArriving()}).
 * - **§3.2.6's restriction on every one of those**: a calendar user is told
 *   about the instances that name them and about no others, which for an
 *   attendee invited to one instance of a series is one component and for one
 *   taken off an instance is an `EXDATE` ({@see Restriction}).
 * - **§3.2.2.2 and §3.2.2.3**, the other side of that `PUT`: an attendee who
 *   answers, or excludes an instance, sends the organizer the `REPLY`
 *   §3.2.2.3 asks for ({@see self::tellTheOrganizerOf()}).
 * - and **§4's processing** of what it delivers, both ways round: §4.1 has an
 *   organizer's message become an event on a calendar of the attendee's own,
 *   and §4.2 has an attendee's reply write their answer onto the organizer's —
 *   each before the message appears in the recipient's Inbox.
 *
 * Both properties are withheld from `allprop`, both sections asking for that
 * in the same words.
 *
 * **The delivery is local, and not behind a seam yet.** R-CAL-33 asks for a
 * replaceable transport and R-CAL-36 for one cut so that iMIP can be added
 * without touching the scheduling core; {@see self::deliver()} is the body
 * that will become it, and the point where a second transport attaches is
 * already named — {@see DeliveryStatus::NoSuchCalendarUser} is every address
 * this server cannot resolve for itself.
 *
 * ## The collections are looked for, not named
 *
 * §2.1.1's description ends: "If not present, then the associated calendar
 * user is not enabled for the sending of scheduling messages on the server."
 * The same sentence `caldav-sharing` §4.1.1 has about a notification
 * collection, and it settles the same question: the property is answered only
 * where the collection really is, because one naming a collection that is not
 * there would send a client to a `404` for ever.
 *
 * **And RFC 6638 says nowhere what they are called.** §2 says only that
 * creating them "is the server's responsibility", so there is no name to
 * assume — this plugin reads the principal's `CALDAV:calendar-home-set`, which
 * is where this server itself says that user's calendars are, and looks there
 * for a child whose `DAV:resourcetype` carries the one it wants. No
 * configuration, and nothing to keep in step with a deployment's layout.
 *
 * A deployment that keeps them somewhere else answers the property from its
 * own store — §2.1.1 makes it "MAY be protected", so a stored value is
 * conforming — and this plugin finding nothing leaves that answer standing.
 *
 * **The cost is a listing of the home** for each of the two properties, and
 * only when a client names one: `wasNamed()` is what keeps that off every
 * `PROPFIND`.
 *
 * ## The token no longer waits
 *
 * §2 puts it on "any resource that supports any scheduling operations,
 * properties, privileges, or methods", and {@see self::announce()} answers
 * that since 22.12.2026. **What it waited for was never §2's wording but
 * what the token is *read for***: a client that sees it stops doing the
 * scheduling itself and leaves it to the server, so anything this server did
 * not do was then done by nobody. Four things stood in this place in turn and
 * each of them left it — §3.2.8's reschedule ({@see Reschedule}), §5's
 * `POST` ({@see self::busyTime()}), §6's privileges, asked now wherever a
 * message would go out, and §3.2.10's `CALDAV:schedule-tag`
 * ({@see ScheduleTag}) with both of its header fields. No row of RFC 6638 is
 * open behind it.
 *
 * **What the waiting cost is worth writing down**, because it is the argument
 * for not letting it run longer than it must: a client that keeps sending its
 * own invitations while this server also delivers makes two messages out of
 * one. §7.1 is the brake the document provides for that —
 * `SCHEDULE-AGENT=CLIENT` on an attendee, and nothing is sent — and of the
 * two ways to be wrong, an invitation too many is the one a calendar user can
 * see and tick off.
 *
 * ## Three things this deliberately does not do
 *
 * **No `CALDAV:calendar-user-address-set`**, although §2.4.1 is this memo's
 * too. It is answered by {@see CalDav}, and it stays there: it is the map from
 * a calendar user address to a principal, which §5.4.1 of `caldav-sharing`
 * needs as much as scheduling does. It belongs to the plugin every CalDAV
 * deployment has rather than to the one only a scheduling deployment has.
 *
 * **No `CALDAV:calendar-user-type`** (§2.4.2). It is a MAY, its value is "the
 * same as the iCalendar CUTYPE property parameter", and §2.4 says of both of
 * its properties that a server "MAY allow them to be written by appropriate
 * users" — so it is a value somebody sets, and a plugin that answered it would
 * make it unwritable. The same reading {@see CalDav} makes of
 * `CALDAV:calendar-description`.
 *
 * **No guard for §2.1's and §2.2's "MUST NOT be a child (at any depth) of a
 * calendar collection resource".** There is no request to guard: a client
 * cannot make one of these collections at all, because nothing registers
 * their resource types with {@see \DavServices\Dav\Method\MkCol}, which
 * refuses an unknown one by name with `DAV:valid-resourcetype`. Where an
 * application puts them is the application's to get right, and that sentence
 * is what it has to go on.
 */
final class Scheduling
{
    /**
     * §2.2.1's property, which says where a principal's Inbox is.
     */
    public const INBOX_URL = '{urn:ietf:params:xml:ns:caldav}schedule-inbox-URL';

    /**
     * §2.1.1's property, which says where their Outbox is.
     */
    public const OUTBOX_URL = '{urn:ietf:params:xml:ns:caldav}schedule-outbox-URL';

    /**
     * §2's field in the `DAV` header of an `OPTIONS` answer.
     */
    public const COMPLIANCE = 'calendar-auto-schedule';

    /**
     * §9.3's property, which says whether a scheduling object resource has
     * had a consequential change made to it.
     */
    public const SCHEDULE_TAG = '{urn:ietf:params:xml:ns:caldav}schedule-tag';

    /**
     * §8.2's header field, which carries that value with an answer.
     */
    public const TAG_FIELD = 'Schedule-Tag';

    /**
     * The limits of RFC 4791 an Inbox carries here, out of the eight §2.2
     * allows.
     *
     * > The following WebDAV properties specified in CalDAV
     * > "calendar-access" [RFC4791] MAY also be defined on scheduling Inbox
     * > collections **and apply to scheduling messages delivered to the
     * > collection**
     *
     * **A MAY, and the second half is what picks which of the eight.** A
     * property written on a collection promises that it applies there, so
     * publishing one this server does not hold a delivery to would promise an
     * enforcement that is not there — the same reasoning §2.2's own iTIP
     * table gets in {@see self::register()}, where half a table enforced
     * would promise more than it keeps.
     *
     * Three are held to, §11.1's three, by
     * {@see \DavServices\CalDav\Limits::mustTakeASchedulingObject()}. The
     * five left out are bounds on what a **calendar** keeps rather than on
     * what may be delivered: the two dates, the two that say which kinds and
     * which data a calendar takes — §2.2 lifts §4.1's restrictions off an
     * Inbox in the same breath — and `CALDAV:calendar-timezone`, a default
     * for queries where an Inbox answers none.
     */
    private const INBOX_LIMITS = [Limits::MAX_RESOURCE_SIZE, Limits::MAX_INSTANCES, Limits::MAX_ATTENDEES];

    /**
     * And the ones an Outbox carries, which are not the same two sets.
     *
     * §2.1 gives it a list of its own — six, without `CALDAV:max-instances`
     * and without `CALDAV:calendar-timezone` — and says they "apply to
     * scheduling messages submitted to the scheduling Outbox collection
     * **with the POST method**".
     *
     * What a `POST` is held to here is the range it asks about, against the
     * two dates ({@see self::busyTime()} and
     * {@see \DavServices\CalDav\Limits::mustTakeTheRange()}). So those two
     * are published and the Inbox's three are not: every one of them is
     * about a calendar object resource being **stored**, and nothing can be
     * stored in an Outbox at all — §2.1 reserves what such a resource would
     * mean, and {@see \DavServices\CalDav\Schedule\Outbox::createFile()}
     * refuses on it.
     */
    private const OUTBOX_LIMITS = [Limits::MIN_DATE_TIME, Limits::MAX_DATE_TIME];

    /**
     * §5.2.2's precondition, used with `403` as that section says.
     */
    private const VALID_ORGANIZER = '{urn:ietf:params:xml:ns:caldav}valid-organizer';

    /**
     * §9.1's property, and the one of its two children that means a calendar
     * is kept out of busy time.
     */
    private const TRANSPARENCY = '{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp';

    private const TRANSPARENT = '{urn:ietf:params:xml:ns:caldav}transparent';

    /**
     * The properties of this memo a deployment keeps that ask to be left out
     * of an `allprop` answer.
     *
     * **One, and the list says which by saying why.** §9.1 closes its
     * Protected clause with "SHOULD NOT be returned by a PROPFIND
     * DAV:allprop request", and the same section puts the property on the
     * deployment — "This property SHOULD be defined on all calendar
     * collections" — so the plain way to define it is to store it, and a
     * stored property is what `allprop` goes looking for. Nothing this plugin
     * answers could keep that sentence for it; only the thing that reads the
     * store can, which is why
     * {@see \DavServices\Plugin\DeadProperties::__construct()} takes this
     * list:
     *
     *     new DeadProperties($storage, Scheduling::WITHHELD_FROM_ALLPROP);
     *
     * **§9.2 is deliberately not here.** `CALDAV:schedule-default-calendar-URL`
     * is a deployment's too, and its Protected clause carries no such
     * sentence — "This property MAY be protected in the case where a server
     * does not support changing the default calendar" and nothing further. A
     * list that withheld it would withhold what the memo lets through.
     *
     * **And §2.1.1 and §2.2.1 are not here either**, although both do close
     * with that sentence: those two are this plugin's own to answer, and
     * {@see self::nameTheCollection()} keeps it for them by asking after the
     * name. This list is for what somebody else keeps.
     */
    public const WITHHELD_FROM_ALLPROP = [self::TRANSPARENCY];

    /**
     * RFC 3744 §5.3's own precondition for "there are more of these than I
     * will report", which {@see \DavServices\CalDav\Report\FreeBusyQuery}
     * answers the same computation with.
     */
    private const WITHIN_LIMITS = '{DAV:}number-of-matches-within-limits';

    /**
     * What this server calls itself in an iCalendar object it wrote, as
     * RFC 5545 §3.7.3 requires of `PRODID`.
     */
    private const PRODUCT = '-//dav.services//davServices//EN';

    /**
     * RFC 4791 §6.2.1's property, which is where this server says a
     * principal's calendars are — and therefore where its scheduling
     * collections are looked for.
     */
    private const CALENDAR_HOME_SET = '{urn:ietf:params:xml:ns:caldav}calendar-home-set';

    /**
     * §2.4.1's property, which is where the owner of a calendar collection
     * says who they are in iCalendar data — and therefore which resources are
     * theirs to send (§3.1).
     */
    private const ADDRESS_SET = '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set';

    /**
     * §9.2's property on an Inbox, which §4.3 reads to decide where a new
     * scheduling object resource goes.
     */
    private const DEFAULT_CALENDAR = '{urn:ietf:params:xml:ns:caldav}schedule-default-calendar-URL';

    /**
     * §4.3.1.1's precondition, "Apply to: DELETE", "Use with: 403 Forbidden".
     */
    private const DEFAULT_CALENDAR_NEEDED = '{urn:ietf:params:xml:ns:caldav}default-calendar-needed';

    /**
     * §4.3.1.2's precondition, "Apply to: PROPPATCH", "Use with: 403
     * Forbidden" — for a value that "doesn't reference a valid calendar
     * collection".
     */
    private const VALID_DEFAULT_CALENDAR = '{urn:ietf:params:xml:ns:caldav}valid-schedule-default-calendar-URL';

    /**
     * RFC 4918 §9.2.1's precondition for a property only the server writes.
     */
    private const CANNOT_MODIFY_PROTECTED = '{DAV:}cannot-modify-protected-property';

    /**
     * §8.3's header field, by which a client guards a request with the tag it
     * last saw.
     */
    private const MATCH_FIELD = 'If-Schedule-Tag-Match';

    private const OWNER = '{DAV:}owner';

    private const HREF = '{DAV:}href';

    private const ATTENDEE = 'ATTENDEE';

    private const ORGANIZER = 'ORGANIZER';

    /**
     * §3.2.4.3's precondition, "Use with: 403 Forbidden".
     */
    private const ALLOWED_ORGANIZER_CHANGE =
        '{urn:ietf:params:xml:ns:caldav}allowed-organizer-scheduling-object-change';

    /**
     * What a removal is to tell whom, between the two events that make one.
     *
     * Keyed by path, because a `DELETE` of a calendar collection takes its
     * members apart one at a time and several removals can be in flight at
     * once. An entry whose removal was refused is never collected, and goes
     * when the request does.
     *
     * **The messages themselves, built while the resource was still there.**
     * §6.2.2 asks the sending privilege of a write "in a way that will trigger
     * the CalDAV server to deliver scheduling messages", and whether a removal
     * triggers any is only known once they are built — which has to happen
     * before the resource goes, so that the refusal can still stop it.
     *
     * **Whose they are travels with them**, because §6.1 asks the recipient's
     * grant of the **sending** calendar user and the owner of the collection
     * is no longer there to be read once the resource has gone.
     *
     * @var array<string, array{string, list<array{string, SchedulingMessage}>}>
     */
    private array $goingWith = [];

    /**
     * What a transfer into a calendar collection is to be measured against
     * once it has carried — whose collection it is, their addresses, and the
     * resource that was at the destination — by destination path.
     *
     * **Read before the transfer and used after it**, which is an order a
     * transfer leaves no choice about. The resource that is there is the first
     * column of §3.2.3.1's table and
     * {@see \DavServices\Dav\Method\Transfer::makeRoom()} destroys it on the
     * way, so it can only be had beforehand; and what the table says is sent
     * may only go out once the resource really is at the destination, which is
     * {@see self::deliverOnArrival()}.
     *
     * **An entry that is not there is a transfer neither table reaches**,
     * which is why the slot is cleared before anything else: a refused transfer
     * leaves its reading behind, and a later one to the same path whose row
     * says `None` has to mean `None`.
     *
     * @var array<string, array{array{string, Principal}, list<string>, Component|null}>
     */
    private array $arrivingAt = [];

    /**
     * The request being answered, where one is being answered at all.
     *
     * §8.1's `Schedule-Reply` belongs to the request and not to the resource,
     * and the seams a removal arrives at carry a path and a body and no fields
     * of their own. This is the keeping {@see Locks} and {@see Principals} do
     * for the same reason.
     *
     * **Null is a header not present**, which §8.1 gives an answer for in its
     * first MUST: "set to the value "T" (true) or is not present". An
     * application that removes a node itself and emits the two events
     * {@see \DavServices\Dav\Method\Delete} emits — the emitter being this
     * library's public seam — has presented no field, and owes the organizer
     * the reply a `DELETE` of the same resource would.
     */
    private ?Request $request = null;

    /**
     * @param ICalendarUserBackend|null $calendarUsers Who is reachable at
     *                                                 which calendar user
     *                                                 address (§2.4.1). With
     *                                                 none, no attendee can
     *                                                 be found and §3.2.9's
     *                                                 `3.7` is every answer
     * @param Limits $limits What this server will be asked for, which §11.1
     *                       makes a MUST of: "Servers MUST ensure that
     *                       clients cannot consume excessive server resources
     *                       by carrying out 'large' scheduling operations."
     *                       §5's busy time request is the one operation that
     *                       reads unbounded data, and the dates it may ask
     *                       about are what bound it
     * @param int $atMost How many calendar object resources one busy time
     *                    request may reach. The same guard
     *                    {@see \DavServices\CalDav\Report\FreeBusyQuery}
     *                    puts on the same computation, and for the same
     *                    sentence — a range inside the dates can still reach
     *                    every object a calendar holds
     */
    public function __construct(
        private readonly Server $server,
        private readonly ?ICalendarUserBackend $calendarUsers = null,
        private readonly Limits $limits = new Limits(),
        private readonly int $atMost = 5_000,
    ) {
    }

    /**
     * Switches the two properties on, the guard on the two collections, and
     * §3.2.1.1's delivery.
     *
     * **The delivery hangs off {@see BeforeCreateFile} and
     * {@see BeforeWriteContent} and could hang nowhere else.** §3.2.1.1 and
     * §3.2.1.2 both say what the operation does to the resource being written —
     * "This will result in the created calendar object resource differing from
     * the calendar data sent in the HTTP request" — so the stamp has to be
     * written before the write rather than after it. An `After…` listener would
     * have to store the resource twice and would leave a moment where it says
     * nothing about a message already sent. And a Modify needs the old content,
     * which is only there until the write happens.
     *
     * **Two listeners for one removal**, because §3.2.1.3 needs the resource
     * read while it is still there and the cancellation sent only once it is
     * gone. {@see self::readWhatIsGoing()} says why that order is the only
     * safe one.
     *
     * **And two apiece for a transfer, for both of those reasons at once.**
     * §3.2.3.3's and §3.2.3.4's note (1) asks for §3.2.3.1's rules at the
     * destination, where what was there is gone by the time the transfer has
     * happened and nothing may be sent before it has
     * ({@see self::readWhatIsArriving()}). A `COPY` is registered on the same
     * pair as a `MOVE` because that row of the two tables is the same row; the
     * row where they differ is note (2), which is the `MOVE`'s alone.
     *
     * **One method, and no report.** §5's `POST` on an Outbox is taken where
     * the application has a `POST` to hang it on, the way
     * {@see Sharing::register()} takes §5.3.2's — see {@see self::busyTime()}.
     * It is optional for the same reason: a deployment that answers no `POST`
     * at all is a deployment without one, and R-ARC-02 has nothing here
     * insist on a method the server does not offer.
     *
     * **§2.3's two report extensions are still to come**, and they are about
     * reading an Inbox rather than about delivering.
     *
     * **And §2.2's other MUST is kept for one half only** — "Scheduling Inbox
     * collections MUST only contain calendar object resources that obey the
     * restrictions specified in iTIP [RFC5546]". What this plugin puts there
     * obeys it, {@see SchedulingMessage} building the message to RFC 5546
     * §3.2. What a client writes into an Inbox itself is not checked: §6's
     * scheduling privileges are what are meant to keep it out, and the
     * restrictions iTIP puts on each `METHOD` are a table of RFC 5546's own.
     * Half of that table enforced would promise more than it keeps.
     */
    public function register(?Post $post = null): void
    {
        $events = $this->server->events();

        $events->on(BeforeMethod::class, $this->rememberTheRequest(...));
        $events->on(OptionsRequested::class, $this->announce(...));
        $events->on(PropertiesRequested::class, $this->describe(...));
        $events->on(PropertiesChanging::class, $this->guardTheDefaultCalendarURL(...));
        $events->on(PropertiesChanging::class, $this->guardTheTag(...));
        $events->on(BeforeUnbind::class, $this->guardTheCollections(...));
        $events->on(BeforeUnbind::class, $this->readWhatIsGoing(...));
        $events->on(AfterUnbind::class, $this->sendOnRemove(...));
        $events->on(BeforeMove::class, $this->readWhatAMoveTakesAway(...));
        $events->on(AfterMove::class, $this->sendOnMove(...));
        $events->on(BeforeCopy::class, $this->readWhatIsArriving(...));
        $events->on(AfterCopy::class, $this->deliverOnArrival(...));
        $events->on(BeforeMove::class, $this->readWhatIsArriving(...));
        $events->on(AfterMove::class, $this->deliverOnArrival(...));
        $events->on(BeforeCreateFile::class, $this->limitWhatAnInboxTakes(...));
        $events->on(BeforeWriteContent::class, $this->limitWhatAnInboxTakes(...));
        $events->on(BeforeCreateFile::class, $this->holdWhatTheTagGuards(...));
        $events->on(BeforeUnbind::class, $this->holdWhatTheTagGuards(...));
        $events->on(BeforeCopy::class, $this->holdATransferToTheTag(...));
        $events->on(BeforeMove::class, $this->holdATransferToTheTag(...));
        $events->on(BeforeWriteContent::class, $this->mergeWhatTheTagGuards(...));
        $events->on(BeforeCreateFile::class, $this->deliverOnWrite(...));
        $events->on(BeforeWriteContent::class, $this->deliverOnWrite(...));
        $events->on(AfterMethod::class, $this->tellWhatTheTagIs(...));

        $post?->forBodyOfType(Limits::MEDIA_TYPE, $this->busyTime(...));
    }

    /**
     * §2's field in the `DAV` header.
     *
     * > Servers include "calendar-auto-schedule" as a field in the DAV
     * > response header from an OPTIONS request on any resource that supports
     * > any scheduling operations, properties, privileges, or methods.
     *
     * **It waited, and what it waited for is what the token is read for**: a
     * client that sees it stops sending invitations itself and leaves them to
     * the server, so anything the server did not do was then done by nobody.
     * Two things stood named in this place, and both are gone — §6's
     * privileges are asked wherever a message would go out, and §3.2.10's
     * `CALDAV:schedule-tag` is answered with both of its header fields.
     */
    public function announce(OptionsRequested $event): void
    {
        $event->addCompliance(self::COMPLIANCE);
    }

    /**
     * Keeps the request, for the one field of this protocol that is read away
     * from the method that carries it (§8.1).
     */
    public function rememberTheRequest(BeforeMethod $event): void
    {
        $this->request = $event->request();
    }

    /**
     * RFC 6638 §5: what one calendar user is told about when others are busy.
     *
     * > Busy time information of one or more calendar users can be determined
     * > by submitting a POST request targeted at the scheduling Outbox
     * > collection of the calendar user requesting the information (the
     * > "Organizer").
     *
     * **Three sentences of §5 are three guards, and each has its own answer.**
     * The target must be an Outbox, which §5.1 answers with `403` in its own
     * words — "The client cannot submit a scheduling message to the specified
     * Request-URI". The body must obey RFC 5546 §3.3.2, which is §5.2.1's
     * precondition with `400`. And the `ORGANIZER` must be one of the Outbox
     * owner's addresses, which is §5.2.2's with `403`.
     *
     * **The order of the three is not free.** Whether this is an Outbox at all
     * is settled first, because every later sentence is written about one — a
     * server that read the body first would be reporting iTIP breaches of a
     * body that had no business being sent here. And the organizer is checked
     * after the body, because §5.2.2 is about "the 'ORGANIZER' property value
     * in the POST request's scheduling message": there is no such value until
     * the message has been read.
     *
     * **A recipient, though, is answered rather than refused.** §5 has the
     * document carry one response per calendar user "containing elements that
     * indicate ... the scheduling status for that calendar user", and
     * Appendix B.5 shows an address nobody is reachable at coming back as
     * `3.7;Invalid calendar user` beside two that worked. The question was
     * well formed; what the server knows about each name is the answer.
     *
     * @throws Forbidden If the target is no Outbox (§5.1), or the organizer
     *                   does not own it (§5.2.2)
     * @throws BadRequest If the body breaks RFC 5546 §3.3.2 (§5.2.1)
     * @throws PayloadTooLarge If the body is longer than a document may be
     *                         (R-HTTP-12)
     */
    private function busyTime(Request $request): Response
    {
        $path = $this->server->path($request);
        $node = $this->server->tree()->node($path);

        if (!self::isOfKind($node, Outbox::OUTBOX)) {
            throw new Forbidden(sprintf(
                'RFC 6638 §5: a busy time request goes to "a resource collection of type CALDAV:schedule-outbox", and "%s" is none.',
                $path,
            ));
        }

        // **Through the server, as every document is** (R-HTTP-12): this one
        // is iCalendar rather than XML, and {@see Server::documentIn()} says
        // why it is held to the same ceiling all the same.
        $asked = FreeBusyRequest::of($this->server->documentIn($request->body()));

        // §11.1's MUST, by the means RFC 4791 §5.2.6 and §5.2.7 already give
        // this server: a request for a century of busy time is the "large
        // scheduling operation" that sentence is about.
        $this->limits->mustTakeTheRange($asked->range());

        // **§6.2.4, and here rather than earlier.** The privilege "controls
        // the use of the POST method to submit scheduling messages that
        // specify the scheduling method 'REQUEST' with a 'VFREEBUSY' calendar
        // component" — a condition on what kind of message this is, which is
        // not known until the body has been read. A body that is no such
        // message is answered §5.2.1's precondition instead, whatever the
        // client holds.
        //
        // **And before §5.2.2**, which compares the `ORGANIZER` against the
        // owner's addresses: a client that may not post at all is told
        // nothing about whose Outbox this is, nor whether an address it
        // guessed is one of theirs.
        $this->mustHold($path, Privileges::SEND_FREEBUSY);

        $owner = $this->ownerAt($path, $node);

        // **An Outbox this server names no owner of is nobody's to ask
        // from.** §5.2.2 compares against "one of the calendar user addresses
        // of the owner of the scheduling Outbox collection", and there are
        // none of those where there is no owner — so the comparison fails,
        // which is the only answer that does not send busy time out on behalf
        // of somebody this server cannot name.
        if ($owner === null || !in_array($asked->organizer(), $this->addressesOf($owner), true)) {
            throw new Forbidden(
                sprintf(
                    'RFC 6638 §5.2.2: the ORGANIZER of a busy time request matches "one of the calendar user addresses of the owner of the scheduling Outbox collection", and "%s" does not.',
                    $asked->organizer(),
                ),
                self::VALID_ORGANIZER,
            );
        }

        [$asker] = $owner;
        $answer = new ScheduleResponse();

        foreach ($asked->recipients() as $recipient) {
            $whose = $this->theCalendarUserAt($recipient);

            if ($whose === null) {
                $answer->tell($recipient, ScheduleResponse::NO_SUCH_USER);

                continue;
            }

            // §6.1.4: and each of them decides whether the asker may ask.
            if (!$this->mayBeAskedBy($asker, $whose)) {
                $answer->tell($recipient, ScheduleResponse::NO_AUTHORITY);

                continue;
            }

            $answer->tell($recipient, ScheduleResponse::SUCCESS, $this->whenTheyAreBusy($whose, $asked, $recipient));
        }

        return (new Response(200, body: $this->server->writer()->write($answer->asElement())))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }

    /**
     * The principal reachable at a calendar user address, or null.
     *
     * Null twice over: where no directory was wired — §2.4.1's "If not
     * present, then the associated calendar user is not enabled for
     * scheduling on the server" — and where the directory knows the address
     * but what it names is not a principal of this server.
     *
     * @return array{string, Principal}|null
     */
    private function theCalendarUserAt(string $address): ?array
    {
        $principal = $this->calendarUsers?->principalFor($address);

        return $principal === null ? null : $this->principalAt($principal);
    }

    /**
     * One calendar user's busy time over the range asked, as the iTIP reply
     * Appendix B.5 writes.
     *
     * **§9.1 is a MUST NOT this walk keeps**: "When the CALDAV:transparent
     * XML element is used, the calendar object resources in the corresponding
     * calendar collection MUST NOT contribute to busy time." And a collection
     * that says nothing is opaque, the same section having "If this property
     * is not present on a calendar collection, then the default value
     * CALDAV:opaque MUST be assumed" — so silence is an answer rather than a
     * reason to skip.
     *
     * The reply carries the request's own `UID`, which is how a client pairs
     * it with what it sent; `FreeBusy` invents one for a report that answers
     * nobody's message, and this one answers a message.
     *
     * @param array{string, Principal} $whose
     */
    private function whenTheyAreBusy(array $whose, FreeBusyRequest $asked, string $recipient): string
    {
        [$principal, $node] = $whose;
        // The same figure this plugin's limits give the rest of its work
        // (R-CAL-08): a busy time request reaches a series the way §7.10's
        // report does, so it spends the ceiling a deployment set and not the
        // one this library ships with.
        $busy = new FreeBusy($asked->range(), $this->limits->iterations());
        // And the zone reads under it as well, because reading a zone walks a
        // rule too: an observance carries an `RRULE` (RFC 5545 §3.6.5), and
        // §7.3 has a floating value resolved with one.
        $zone = FloatingZone::ofTheCollections($this->server, $this->limits->iterations());
        $considered = 0;

        foreach ($this->collectionsOf(Calendar::CALENDAR, $principal, $node) as [$where, $calendar]) {
            if (self::isTransparent($this->server->events(), $where, $calendar)) {
                continue;
            }

            foreach ($this->objectsUnder($where, $calendar) as $at => [$member, $object]) {
                if ($considered === $this->atMost) {
                    throw new Forbidden(
                        sprintf(
                            'This server reaches at most %d calendar object resources for one busy time request: RFC 6638 §11.1 has it "ensure that clients cannot consume excessive server resources".',
                            $this->atMost,
                        ),
                        self::WITHIN_LIMITS,
                    );
                }

                $busy->consider($object, $zone->momentsFor($object, $at, $member));
                ++$considered;
            }
        }

        $written = $busy->component(new DateTimeImmutable());

        $written['UID'] = new Property('UID', $asked->uid());
        $written->add(new Property('ORGANIZER', $asked->organizer()));
        $written->add(new Property('ATTENDEE', $recipient));

        $calendar = new Component('VCALENDAR');

        $calendar->add(new Property('VERSION', Limits::VERSION));
        $calendar->add(new Property('PRODID', self::PRODUCT));
        $calendar->add(new Property('METHOD', 'REPLY'));
        $calendar->add($written);

        return (new Serializer())->write($calendar);
    }

    /**
     * §9.1, read of one calendar collection.
     *
     * Through {@see Answers} rather than from the node, for the reason
     * {@see self::ownerAt()} gives: that is the one way this server finds out
     * what a resource says about a property, dead property store and access
     * control included.
     */
    private static function isTransparent(EventEmitter $events, string $where, ICollection $calendar): bool
    {
        $said = Answers::about($events, $where, $calendar, PropFindForm::Named, [self::TRANSPARENCY])
            ->byStatus()[200][self::TRANSPARENCY] ?? null;

        return $said instanceof Element && $said->child(self::TRANSPARENT) !== null;
    }

    /**
     * Every calendar object resource inside a collection, however deep.
     *
     * **The walk goes all the way down**, because RFC 4791 §4.2 lets a
     * calendar collection hold "collections that are not calendar
     * collections" and §9.1 speaks of "the calendar object resources in the
     * corresponding calendar collection" without a depth. A member that is no
     * calendar object resource is passed over, the way
     * {@see \DavServices\CalDav\Report\FreeBusyQuery} passes one over: a
     * note in a calendar says nothing about when anybody is busy.
     *
     * **A worklist rather than a walk that hands itself the next collection.**
     * Xdebug's path coverage falls over on a generator that both yields and
     * delegates with `yield from` in one frame — Xdebug bug 2252, the same
     * shape and the same cure as
     * {@see \DavServices\Sync\Report\SyncCollection::membersUnder()}, and
     * measured here rather than assumed: this file's tests crashed the
     * collector in 9 of 20 runs before and in 0 of 20 after.
     *
     * **And still a generator**, because §11.1's MUST is about the doing:
     * "Servers MUST ensure that clients cannot consume excessive server
     * resources by carrying out 'large' scheduling operations."
     * {@see self::whenTheyAreBusy()} counts what this walk hands it, one
     * object at a time. A walk that gathered the calendar into an array would
     * read every one of them before anything was counted — so the refusal
     * would arrive after exactly the work the sentence is there to prevent,
     * which is the half of it a status code cannot answer for.
     *
     * **In no order of its own**, because nothing asks for one. What comes
     * back is a set, and {@see \DavServices\CalDav\FreeBusy} orders what it
     * builds from it: RFC 5545 §3.8.2.6 wants the periods "sorted in
     * ascending order, based on start time and then end time", which is the
     * answer's order and not the walk's. So a member is appended and taken
     * from the front, and a deeper collection waits its turn — the plainest
     * worklist there is, rather than one arranged to imitate the recursion it
     * replaced.
     *
     * @return Generator<string, array{INode, Component}>
     */
    private function objectsUnder(string $path, INode $node): Generator
    {
        /** @var list<array{string, INode}> $pending */
        $pending = [[$path, $node]];

        while ($pending !== []) {
            [$where, $member] = array_shift($pending);

            if (!$member instanceof ICollection) {
                $object = CalendarObject::of($member);

                if ($object !== null) {
                    yield $where => [$member, $object];
                }

                continue;
            }

            foreach (VisibleMembers::of($this->server->events(), $where, $member) as $at => $child) {
                $pending[] = [$at, $child];
            }
        }
    }

    /**
     * What the removal of this resource will have to tell whom — §3.2.1.3 for
     * an event the owner organises, §3.2.2.4 for a copy they were invited to.
     *
     * §3.1's two kinds are what tell the two apart, and §3.2.3.2 sends both
     * here: "When the server receives a DELETE method request targeted at a
     * scheduling object resource, it MUST execute the Remove operation."
     * Which Remove that is, is a question about the resource and not about the
     * method.
     *
     * **Read here and sent after**, which is the one safe order and the reason
     * this operation takes two listeners where the other took one. The
     * resource can only be read while it is still there, and what it owes may
     * only go out once it really is gone: a store that refused the deletion
     * would otherwise have left every attendee told that an event they can
     * still see is off, or an organizer told that somebody still on the event
     * has declined it, and no second message would ever put that right.
     * Neither section orders the two, so the order is free to be the careful
     * one.
     *
     * Nothing is refused here **on account of the removal**; §8.1's header and
     * §6's privileges are refusals of their own, and both are raised while the
     * resource is still there. The guard that refuses a deletion outright is
     * {@see self::guardTheCollections()}, registered before this.
     */
    private function readWhatIsGoing(BeforeUnbind $event): void
    {
        $this->readWhatLeavesAt($event->path());
    }

    /**
     * §3.2.3.4's note (2): what a `MOVE` out of a calendar collection will
     * have to tell whom.
     *
     * That table hangs the whole operation on where the two paths are:
     *
     * > | Calendar collection   | Non-calendar           | (2)              |
     * > |                       | collection             |                  |
     * > |                       |                        |                  |
     * > | Calendar collection   | Calendar collection    | None             |
     *
     * > Note (2):  The rules in Section 3.2.3.2 are applied for the source of
     * >            the MOVE request.
     *
     * — and §3.2.3.2's rules are the Remove operation, which is why this is
     * the same reading and the same sending as a `DELETE` of the source makes.
     * A resource moved out of a calendar collection is gone from it as surely
     * as a `DELETE` would have taken it, and the attendees of an event that
     * was archived into a folder are owed what the attendees of a deleted one
     * are.
     *
     * **A destination that is still within a calendar is the row below**, and
     * `None` is the whole of it: the resource has not left the collection it
     * is a scheduling object resource in. Which calendar a path is under is
     * {@see self::calendarOver()}'s question, and it walks up — RFC 4791 §4.2
     * lets a calendar collection hold "collections that are not calendar
     * collections", so a plain folder inside a calendar is inside it. Filing
     * an event one level down is not taking it out, and a reading that
     * cancelled there would cancel an event for everybody because its owner
     * tidied up.
     *
     * **A `COPY` has no listener on this half**, which is §3.2.3.3's table
     * saying `None` in the row where this one says note (2): a copy leaves the
     * original where it is, so nothing has been removed and nobody is owed
     * anything. That table's one action on that side is its own note (2) —
     * "The server MAY reject this as per Section 3.2.4.1" — and this server
     * already refuses a second resource with the same `UID` in one calendar
     * collection, which is RFC 4791 §4.1's rule and answers the MAY without
     * this plugin.
     *
     * **Note (1) is the other half, and both methods have it**:
     * {@see self::readWhatIsArriving()} is where that row is read. Note (2)
     * asks for none of what note (1) does — §3.2.1.3 and §3.2.2.4 want no
     * `SCHEDULE-STATUS`, there being no resource left to carry one.
     */
    private function readWhatAMoveTakesAway(BeforeMove $event): void
    {
        // **And what an earlier attempt read is dropped first.** The reading
        // is before the transfer and the sending after it, so a move refused
        // in between leaves a note behind, and {@see self::sendWhatLeftAt()}
        // would hand that note to the next move of the same path. A `None`
        // row has to clear the slot to mean `None` — every other way into the
        // sending has a reading before it that writes the slot anew.
        unset($this->goingWith[$event->from()]);

        if ($this->calendarOver($event->to()) !== null) {
            return;
        }

        $this->readWhatLeavesAt($event->from());
    }

    /**
     * §3.2.3.3's and §3.2.3.4's note (1): what a transfer into a calendar
     * collection has to be measured against, and everything about it that can
     * still be refused.
     *
     * Both tables have the row, and in both it is the one whose source lies
     * outside every calendar collection and whose destination lies inside one:
     *
     * > | Non-calendar          | Calendar collection    | (1)              |
     * > | collection            |                        |                  |
     *
     * > Note (1):  The rules in Section 3.2.3.1 are applied for the
     * >            destination of the COPY request.
     *
     * — so the operation is §3.2.3.1's table, read off the resource that is
     * there and the one that is arriving. {@see self::deliverOnArrival()}
     * carries it out; what is left here is the two things that cannot be done
     * afterwards.
     *
     * **The resource that is there is read here**, because it is the table's
     * first column and because an overwrite destroys it:
     * {@see \DavServices\Dav\Method\Transfer::makeRoom()} deletes what is at
     * the destination before the transfer, so by the time the transfer has
     * happened there is nothing left to compare against.
     *
     * **And every refusal is raised here**, because §6.2.2 wants its privilege
     * "in order to be allowed to create, modify, or delete scheduling object
     * resources in a way that will trigger the CalDAV server to deliver
     * scheduling messages to 'Attendees'" — a refusal after the resource has
     * arrived would refuse something that has happened. That is where note (2)
     * already asks the same two ({@see self::readWhatLeavesAt()}), and RFC
     * 4918 §10.6 puts authorization ahead of every conditional header in any
     * case: "The server MUST do authorization checks before checking this or
     * any conditional header."
     *
     * **A source already under a calendar is one of the other rows.** Which
     * calendar carries a path is {@see self::calendarOver()}'s question and it
     * walks up, RFC 4791 §4.2 letting a calendar collection hold "collections
     * that are not calendar collections" — so a plain folder inside one is
     * inside it, and carrying an event up out of that folder is not carrying it
     * in from outside.
     *
     * **And a collection is no row of §3.2.3.1's table at all.** Note (1)
     * applies the rules "for the destination of the COPY request", which is
     * the one path the `Destination` field names, and that table knows only
     * `None`, a calendar object resource and a scheduling object resource.
     * §3.2.3.2 is where a collection does get a sentence of its own — "the
     * Remove operation on all scheduling object resources contained in the
     * calendar collection" — and §3.2.3.1 was given none, a `PUT` making no
     * collections.
     *
     * @throws BadRequest If §8.1's header says something its grammar has not
     * @throws Forbidden If what is arriving answers for somebody else (§3.2.1)
     * @throws IHttpFailure If §6.2.2's or §6.2.3's privilege is wanted and not
     *                      held
     */
    private function readWhatIsArriving(BeforeCopy|BeforeMove $event): void
    {
        $to = $event->to();

        // **And what an earlier attempt read is dropped first**, for the reason
        // {@see self::readWhatAMoveTakesAway()} gives about the other half: a
        // transfer refused between the two seams leaves a note behind, and a
        // `None` row has to clear the slot to mean `None`.
        unset($this->arrivingAt[$to]);

        if ($this->calendarOver($event->from()) !== null) {
            return;
        }

        $calendar = $this->calendarOver($to);

        if ($calendar === null) {
            return;
        }

        $object = CalendarObject::of($this->server->tree()->node($event->from()));

        if ($object === null) {
            return;
        }

        [$where, $collection] = $calendar;
        $owner = $this->ownerAt($where, $collection);

        // **A calendar this server names no owner of holds no scheduling
        // object resources**, §3.1 deciding both kinds by comparing against
        // "one of the calendar user addresses of the owner of the calendar
        // collection" — so neither what is there nor what is arriving can be
        // one.
        if ($owner === null) {
            return;
        }

        $addresses = $this->addressesOf($owner);
        $original = $this->theOneAlreadyAt($to);

        // Asked before the slot is filled, because a refusal means no transfer
        // and so no seam on the other side to empty it again.
        $this->mustBeAllowedToSendWhatArrives($owner, $addresses, $original, $object);

        $this->arrivingAt[$to] = [$owner, $addresses, $original];
    }

    /**
     * Every refusal §3.2.3.1's rules raise, and none of what they send.
     *
     * The same three rows {@see self::carryOutTheOperationOn()} walks, asked
     * only for what each of them would refuse: §3.2.1's SHOULD about answering
     * for somebody else, and §6.2.2's and §6.2.3's privileges wherever the
     * operation would set a message off. Nothing is delivered and nothing is
     * written on the resource, those being the parts that have to wait until
     * it really is at the destination.
     *
     * **Which is why what would go is worked out twice.** §6.2.2's privilege
     * hangs on whether the operation triggers anything at all — "in a way that
     * will trigger" is a condition and not decoration — so the question cannot
     * be asked without building what would go; and what finally goes is built
     * from the resource the transfer left, which does not exist until it has.
     * The two readings answer two questions about the same content at two
     * moments, and neither can stand in for the other.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found them
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     * @param Component|null $original The resource at the destination, which
     *                                 is the table's first column
     * @param Component $object The resource that is arriving, which is its
     *                          second
     *
     * @throws BadRequest If §8.1's header says something its grammar has not
     * @throws Forbidden If what is arriving answers for somebody else (§3.2.1)
     * @throws IHttpFailure If §6.2.2's or §6.2.3's privilege is wanted and not
     *                      held
     */
    private function mustBeAllowedToSendWhatArrives(
        array $owner,
        array $addresses,
        ?Component $original,
        Component $object,
    ): void {
        $was = $original === null ? null : SchedulingObject::in($original, $addresses);
        $becoming = SchedulingObject::in($object, $addresses);

        if ($becoming === SchedulingObject::Organizers) {
            $theirs = $was === SchedulingObject::Organizers ? $original : null;

            self::mustLeaveTheirAnswersAlone($theirs, $object, $addresses);

            if (self::whatTheAttendeesAreTold($theirs, $object, $addresses) !== []) {
                $this->mustBeAllowedToSend($owner, Privileges::SEND_INVITE);
            }

            return;
        }

        if ($becoming === SchedulingObject::Attendees) {
            $theirs = $was === SchedulingObject::Attendees ? $original : null;
            $answered = self::whatTheOrganizerIsAnswered(
                $theirs,
                $object,
                $addresses,
                ForceSend::takenOutOf($object),
            );

            if ($answered !== []) {
                $this->mustBeAllowedToSend($owner, Privileges::SEND_REPLY);
            }

            return;
        }

        // "Scheduling object resource → Calendar object resource: Remove", and
        // what it owes is what asks for the privilege — built here and thrown
        // away, {@see self::whatARemovalOwes()} being where both sections' own
        // guard sits.
        if ($original !== null) {
            $this->whatARemovalOwes($owner, $was, $original, $addresses);
        }
    }

    /**
     * What the resource at that path will have to tell whom once it is gone.
     *
     * One reading for both doors, because §3.2.3.2's rules are one operation
     * and the method that performed it changes nothing about what it owes.
     */
    private function readWhatLeavesAt(string $path): void
    {
        $calendar = $this->calendarOver($path);

        if ($calendar === null) {
            return;
        }

        $node = $this->server->tree()->node($path);

        // A collection going away takes its members with it, and each of them
        // arrives here as its own removal — which is §3.2.3.2's second
        // sentence, about a `DELETE` of a whole calendar collection.
        if (!$node instanceof IFile) {
            return;
        }

        $object = CalendarObject::in($node->get());

        if ($object === null) {
            return;
        }

        [$where, $collection] = $calendar;
        $owner = $this->ownerAt($where, $collection);

        // **A calendar this server names no owner of holds no scheduling
        // object resources**, so there is nothing here to tell anybody of.
        // §3.1 decides both kinds by comparing against "one of the calendar
        // user addresses of the owner of the calendar collection", and there
        // are none of those to compare against.
        if ($owner === null) {
            return;
        }

        $addresses = $this->addressesOf($owner);

        // §6.2.2's and §6.2.3's privileges are asked while the resource is
        // still there, which is the last moment a refusal can leave it where
        // it is: the sending itself is §3.2.1.3's or §3.2.2.4's and happens
        // once it is gone.
        [$sender] = $owner;

        $this->goingWith[$path] = [
            $sender,
            $this->whatARemovalOwes($owner, SchedulingObject::in($object, $addresses), $object, $addresses),
        ];
    }

    /**
     * §3.2.1.3: and now that it is gone, the attendees are told.
     *
     * The table is §3.2.1.1's with one word changed — `SERVER` sends a
     * `CANCEL` where it sent a `REQUEST`, `CLIENT` and `NONE` send nothing —
     * and §3.2.1's MUST NOT about the organizer's own `ATTENDEE` property
     * holds here too.
     *
     * **Nothing is written back**, which is the one way this differs from the
     * other two operations: §3.2.1.1 and §3.2.1.2 have the server record what
     * came of each delivery in the resource, and §3.2.1.3 asks for no such
     * thing — there is no resource left to record it in. What {@see
     * self::deliver()} answers is read and let go.
     */
    private function sendOnRemove(AfterUnbind $event): void
    {
        $this->sendWhatLeftAt($event->path());
    }

    /**
     * And the same once a `MOVE` has taken it away.
     *
     * {@see \DavServices\Dav\Method\Transfer} raises this seam only where
     * the transfer carried, which is the half of the careful order this end
     * holds up: nothing goes out for a move a store would not make.
     */
    private function sendOnMove(AfterMove $event): void
    {
        $this->sendWhatLeftAt($event->from());
    }

    /**
     * §3.2.3.3's and §3.2.3.4's note (1), now that the transfer has carried:
     * §3.2.3.1's rules, applied for the destination.
     *
     * **What arrived is read back out of the store**, which is the table's own
     * second column — the "Resulting Destination Resource". A `MOVE` has taken
     * the source away by now, so there is nowhere else to read it from, and
     * reading it here is what makes the two methods one answer.
     *
     * **And §3.2.9's status is written on it in a second store**, there being
     * no `writeInstead()` on this door: §3.2.1.1 has the operation leave "the
     * created calendar object resource differing from the calendar data sent
     * in the HTTP request", and a transfer carries the data before any
     * listener sees where it landed. Nothing is written where the table's
     * operation wrote nothing, which is what {@see
     * self::carryOutTheOperationOn()} answers.
     *
     * {@see \DavServices\Dav\Method\Transfer} raises this seam only where
     * the transfer carried, which is the half of the careful order this end
     * holds up: nothing goes out for a transfer a store would not make.
     */
    private function deliverOnArrival(AfterCopy|AfterMove $event): void
    {
        $to = $event->to();
        $arriving = $this->arrivingAt[$to] ?? null;

        if ($arriving === null) {
            return;
        }

        unset($this->arrivingAt[$to]);

        [$owner, $addresses, $original] = $arriving;
        $node = $this->server->tree()->node($to);

        // **A backend that did the transfer itself is under no promise about
        // what it made of the resource** (R-TREE-06,
        // {@see \DavServices\Dav\ICopyTarget}), and §3.2.3.1's table has no
        // row for a collection: there is nothing at the destination for that
        // table to be about, and nothing to write a status on.
        if (!$node instanceof IFile) {
            return;
        }

        $object = CalendarObject::in($node->get());

        // And one that stored something no server can read as a calendar
        // object resource has left the table its `None` — neither of the two
        // kinds §3.1 names.
        if ($object === null) {
            return;
        }

        if ($this->carryOutTheOperationOn($owner, $addresses, $original, $object)) {
            $node->put((new Serializer())->write($object));
        }
    }

    /**
     * Sends what the resource at that path owed, where it owed anything.
     */
    private function sendWhatLeftAt(string $path): void
    {
        $going = $this->goingWith[$path] ?? null;

        if ($going === null) {
            return;
        }

        unset($this->goingWith[$path]);

        $this->sendWhatIsGoing(...$going);
    }

    /**
     * §3.2.1.3: the cancellation every calendar user on the list is to be
     * sent.
     *
     * The table is §3.2.1.1's with one word changed — `SERVER` sends a `CANCEL`
     * where it sent a `REQUEST`, `CLIENT` and `NONE` send nothing — and
     * §3.2.1's MUST NOT about the organizer's own `ATTENDEE` property holds
     * here too.
     *
     * **A message each, which is the second of the two forms RFC 5546 §3.2.5
     * allows**: "This can be done using a single 'CANCEL' message for all
     * 'Attendees' or by using multiple messages with different subsets of the
     * affected 'Attendees' in each." §3.2.6 is what settles the choice — a
     * calendar user invited to one instance of a series may not be handed the
     * series — and §3.2.5 has the form for what they are told instead:
     * "Individual recurrence instances may be cancelled by specifying multiple
     * 'VEVENT' components each with a 'RECURRENCE-ID' property corresponding to
     * one of the instances to be cancelled."
     *
     * **Built apart from being sent**, because §6.2.2 asks its privilege of a
     * write "in a way that will trigger the CalDAV server to deliver
     * scheduling messages" — and whether this one triggers any is the
     * question this list answers. An empty list is a removal that tells
     * nobody, which §6.2.2 does not reach.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found
     *                                        them
     * @param Component $object The resource as it stood, which is both the
     *                          attendee list and what each message is built
     *                          from
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     *
     * @throws IHttpFailure If §6.2.2's privilege is wanted and not held
     *
     * @return list<array{string, SchedulingMessage}> Each calendar user with
     *                                                the message they are sent
     */
    private function theCancellationsOf(array $owner, Component $object, array $addresses): array
    {
        $cancellations = [];

        foreach (self::attendeesOf($object) as [$address, $agent]) {
            if (in_array($address, $addresses, true) || $agent !== ScheduleAgent::Server) {
                continue;
            }

            $cancellations[] = [
                $address,
                SchedulingMessage::cancelling(Restriction::whatTheyMayBeTold($object, $address)),
            ];
        }

        if ($cancellations !== []) {
            $this->mustBeAllowedToSend($owner, Privileges::SEND_INVITE);
        }

        return $cancellations;
    }

    /**
     * What a Remove owes, which is a question about the resource rather than
     * about the request that performed it.
     *
     * §3.1's two kinds are the whole of the answer: an event the owner
     * organises owes §3.2.1.3's cancellations to its attendees, a copy they
     * were invited to owes §3.2.2.4's reply to its organizer, and something
     * that is neither owes nothing — §3.2.3.1's table has a Remove only in the
     * row whose existing resource was a scheduling object resource.
     *
     * **Both doors come through here** so that the two operations are told
     * apart in one place: the `DELETE` of §3.2.3.2, and the `PUT` of
     * §3.2.3.1's Remove row.
     *
     * **The last arm is `default` and not `null`**, which the type above
     * already makes the same thing: the parameter is `?SchedulingObject`, so
     * what is neither case is null and nothing else. Written as `null` the
     * match is exhaustive and PHP still compiles the arm that raises
     * `UnhandledMatchError` behind it — measured on 14.12.2026, that cost two
     * branches of this file that no test can reach, because the only value
     * that would reach them cannot be passed. A `default` leaves the same
     * three paths and no fourth.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found them
     * @param SchedulingObject|null $kind What the resource was, if it was
     *                                    either kind
     * @param Component $object The resource as it stood
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     *
     * @throws BadRequest If §8.1's header says something its grammar has not
     * @throws IHttpFailure If §6.2.2's or §6.2.3's privilege is wanted and not
     *                      held
     *
     * @return list<array{string, SchedulingMessage}> Each calendar user with
     *                                                the message they are sent
     */
    private function whatARemovalOwes(
        array $owner,
        ?SchedulingObject $kind,
        Component $object,
        array $addresses,
    ): array {
        return match ($kind) {
            SchedulingObject::Organizers => $this->theCancellationsOf($owner, $object, $addresses),
            SchedulingObject::Attendees => $this->theDeclineOf($owner, $object, $addresses),
            // Null: §3.1's two kinds are the only ones there are, and
            // §3.2.3.1's table has a Remove in neither of its other rows.
            default => [],
        };
    }

    /**
     * §3.2.2.4: the reply an attendee's removal owes the organizer, or nothing
     * where this server has none to send.
     *
     * That section is one table, and it hangs the whole operation on one
     * parameter:
     *
     * > When a scheduling object resource is removed by an "Attendee", the
     * > server's behavior depends on the value of the "SCHEDULE-AGENT"
     * > iCalendar property parameter on the "ORGANIZER" iCalendar properties:
     * >
     * > +----------------+--------------------------------------------------+
     * > | SCHEDULE-AGENT | Action                                           |
     * > +----------------+--------------------------------------------------+
     * > | SERVER         | The server will attempt to process the removal,  |
     * > | (default)      | taking into account any "Schedule-Reply" request |
     * > |                | header as per Section 8.1.                       |
     * > |                |                                                  |
     * > | CLIENT         | The server does no special processing of the     |
     * > |                | resource.  The client is assumed to be handling  |
     * > |                | any "Attendee" replies, etc.                     |
     * > |                |                                                  |
     * > | NONE           | The server does no special processing of the     |
     * > |                | resource.                                        |
     * > +----------------+--------------------------------------------------+
     *
     * **The parameter is read off the `ORGANIZER` property**, which is the one
     * this table names, and not off the attendee's own `ATTENDEE` property,
     * where §3.2.1's tables read it. The two ask about different sides of the
     * same event: an organizer asks of each attendee whether this server
     * sends to them, and an attendee asks of the organizer whether this server
     * sends for them at all.
     *
     * **What goes is §8.1's one sentence**, built by
     * {@see Answer::whatTheRemovalTells()}: every instance they were on,
     * declined.
     *
     * **A list of one**, so that it travels the way the cancellations do and
     * is sent by the same two lines: §4's delivery is one message to one
     * calendar user, and an attendee has one organizer to tell.
     *
     * **The order of the three questions is the order of what they cost.** The
     * parameter and the instances are read off the resource; the header is
     * read only where a message would otherwise go, because §8.1 is about
     * whether "a scheduling operation ought to occur" and there is nothing for
     * it to decide where none would; and §6.2.3's privilege is asked last,
     * that section wanting it of a removal "in a way that will trigger the
     * CalDAV server to deliver scheduling message replies to the "Organizer""
     * — and a reply the header turned off triggers nothing.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found them
     * @param Component $object The resource as it stood
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     *
     * @throws BadRequest If §8.1's header says something its grammar has not
     * @throws IHttpFailure If §6.2.3's privilege is wanted and not held
     *
     * @return list<array{string, SchedulingMessage}> The organizer with the
     *                                                reply they are sent, or
     *                                                nothing
     */
    private function theDeclineOf(array $owner, Component $object, array $addresses): array
    {
        $organizer = self::theOrganizersThisServerAnswers($object)[0] ?? null;

        if ($organizer === null) {
            return [];
        }

        $declined = Answer::whatTheRemovalTells($object, $addresses);

        if ($declined === [] || !$this->aReplyWasAskedFor()) {
            return [];
        }

        $this->mustBeAllowedToSend($owner, Privileges::SEND_REPLY);

        return [[$organizer->value(), SchedulingMessage::replying($object, $declined)]];
    }

    /**
     * §8.1: whether the client left the reply to this server.
     *
     * > Schedule-Reply = "Schedule-Reply" ":" ("T" | "F")
     *
     * Two values, and §8.1 keys a MUST to each: "set to the value "T" (true)
     * or is not present" sends, and "set to the value "F" (false)" sends
     * nothing. The header exists for the removal nobody is to hear about —
     * "There are situations in which unsolicited scheduling messages need to
     * be silently removed (or ignored) for security or privacy reasons."
     *
     * **A value the grammar has not is refused**, which is how this server
     * already answers the other `T`-or-`F` header of this protocol family (RFC
     * 4918 §10.6's `Overwrite`, in {@see \DavServices\Dav\Method\Transfer}).
     * Neither of §8.1's two MUSTs covers a third value, so the choice is this
     * library's, and it is made by what cannot be taken back: a client that
     * wrote the suppression in a spelling of its own and had the reply sent
     * anyway has had exactly the harm the section is there to prevent, while a
     * `400` costs it one corrected request.
     *
     * **The letters are letters and not spellings**, so case is no part of
     * them — `Overwrite` is read the same way.
     *
     * @throws BadRequest If the field says something else
     */
    private function aReplyWasAskedFor(): bool
    {
        $given = $this->request?->headers()->first('Schedule-Reply');

        if ($given === null) {
            return true;
        }

        $wanted = strtoupper($given);

        if ($wanted !== 'T' && $wanted !== 'F') {
            throw new BadRequest('A Schedule-Reply is T or F.');
        }

        return $wanted === 'T';
    }

    /**
     * And sends them, which is all a removal has left to do — §3.2.1.3's
     * cancellations to the attendees, or §3.2.2.4's reply to the organizer.
     *
     * What {@see self::deliver()} answers is read and let go: §3.2.1.1 and
     * §3.2.1.2 have the server record what came of each delivery in the
     * resource, and neither removal asks for any such thing — there is no
     * resource left to record it in.
     *
     * @param list<array{string, SchedulingMessage}> $messages
     */
    private function sendWhatIsGoing(string $sender, array $messages): void
    {
        foreach ($messages as [$address, $message]) {
            $this->deliver($message, $address, $sender);
        }
    }

    /**
     * **RFC 6638 §6.2.2 and §6.2.3: the sending is the owner's to allow, not
     * the writer's.**
     *
     * > Users granted the DAV:bind privilege on a calendar collection, or the
     * > DAV:write privilege on scheduling object resources, will also need the
     * > CALDAV:schedule-send-invite privilege granted on the scheduling Outbox
     * > collection of the owner of the calendar collection or scheduling
     * > object resource in order to be allowed to create, modify, or delete
     * > scheduling object resources in a way that will trigger the CalDAV
     * > server to deliver scheduling messages to "Attendees".
     *
     * **Without this, whoever holds `DAV:bind` on somebody else's calendar can
     * make this server send invitations in that owner's name.** §6.2.2 and
     * §6.2.3 divide the work by who is sending — "by 'Organizers'" against "by
     * 'Attendees'" — so the caller names which, each of them knowing which
     * section it is carrying out.
     *
     * **Asked only where something is actually going.** "In a way that will
     * trigger" is a condition and not decoration: an event nobody but the
     * owner is on, and an attendee's copy whose organizer left the sending to
     * the client, set nothing off and are not this section's business. So
     * every caller asks after the messages are known and before the first one
     * is sent — which is also what keeps a refusal from leaving an invitation
     * in somebody's Inbox for a resource that was never stored.
     *
     * **One question, asked once per write.** The privilege does not vary by
     * recipient: it is granted on the sender's Outbox, so the first answer is
     * the answer for all of them.
     *
     * **An owner with no Outbox is not refused**, and that is not a hole.
     * §6.2.2 wants the privilege "granted on the scheduling Outbox collection
     * of the owner", so a deployment that publishes none leaves nowhere a
     * grant could have been made — and "insufficient privileges" describes
     * nothing there. Refusing instead would make this server unusable
     * wherever scheduling is wanted without an Outbox.
     * {@see PrivilegeNeeded} says what the other way out is: nobody
     * answering.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found
     *                                        them
     * @param string $privilege §6.2.2's or §6.2.3's, by who is sending
     *
     * @throws IHttpFailure If whoever manages access says it is not held
     */
    private function mustBeAllowedToSend(array $owner, string $privilege): void
    {
        [$principal, $who] = $owner;
        $outbox = $this->find(Outbox::OUTBOX, $principal, $who);

        if ($outbox === null) {
            return;
        }

        $this->mustHold($outbox, $privilege);
    }

    /**
     * **RFC 6638 §6.2.4: the one privilege that guards a method rather than
     * an operation.**
     *
     * > The CALDAV:schedule-send-freebusy privilege controls **the use of the
     * > POST method** to submit scheduling messages that specify the
     * > scheduling method "REQUEST" with a "VFREEBUSY" calendar component.
     *
     * So it is the request that is refused, and §5 says in what shape: §5.1
     * gives "403 (Forbidden) - The client cannot submit a scheduling message
     * to the specified Request-URI", and §5.2 lists `DAV:need-privileges`
     * among the "existing preconditions that are reused for the POST method
     * on an Outbox collection". Appendix B.6 shows that body for the sibling
     * privilege of §6.2.2, down to the Outbox href.
     *
     * **About whoever is asking**, unlike {@see self::mayBeAskedBy()}: there
     * is no sending in anybody's name here, only a client using a method on
     * a collection it named itself.
     *
     * @throws IHttpFailure If whoever manages access says it is not held
     */
    private function mustHold(string $where, string $privilege): void
    {
        $refusal = $this->refusalOf($where, $privilege);

        if ($refusal !== null) {
            throw $refusal;
        }
    }

    /**
     * **RFC 6638 §6.1.4: and each calendar user asked about decides whether
     * the asker may ask.**
     *
     * > The CALDAV:schedule-query-freebusy privilege controls freebusy
     * > requests targeted at the owner of the scheduling Inbox collection.
     *
     * **Whose right it is, is Appendix A.1's own sentence**: its tables
     * "specify which scheduling privileges grant the right to **a calendar
     * user** to deliver a scheduling message to the scheduling Inbox
     * collection of **another calendar user**", and `schedule-query-freebusy`
     * is in the `VFREEBUSY` table there. So the right belongs to the asking
     * calendar user, who is the owner of the Outbox the request was posted to
     * (§5, tied to the `ORGANIZER` by §5.2.2) and not whoever is signed in —
     * a delegate posting for them asks on their standing.
     *
     * **A calendar user with no Inbox is not refused.** §6.1.4 wants the
     * privilege on "the scheduling Inbox collection", and §6.1 adds that its
     * privileges "are ignored if applied to a resource other than a
     * scheduling Inbox collection": where this server publishes none there is
     * nowhere the grant could have been made, and "no authority" would
     * describe a privilege nobody could hold. The same reading
     * {@see self::mustBeAllowedToSend()} makes of §6.2.2's Outbox.
     *
     * @param string $asker The asking calendar user, as the path of their
     *                      principal
     * @param array{string, Principal} $whose The calendar user being asked
     *                                        about, as
     *                                        {@see self::theCalendarUserAt()}
     *                                        found them
     */
    private function mayBeAskedBy(string $asker, array $whose): bool
    {
        [$principal, $node] = $whose;
        $inbox = $this->find(Inbox::INBOX, $principal, $node);

        if ($inbox === null) {
            return true;
        }

        return $this->refusalOf($inbox, Privileges::QUERY_FREEBUSY, $asker) === null;
    }

    /**
     * Why that privilege is not held there, or null where nothing says it is
     * not.
     *
     * The one place {@see PrivilegeNeeded} is asked, because the three things
     * this plugin does with the answer are three and the question is one: a
     * write refuses (§6.2.2, §6.2.3), a `POST` refuses (§6.2.4), and a
     * delivery reports (§6.1, §3.2.9's `3.8`).
     *
     * @param string|null $principal Whose holding is in question; null is
     *                               whoever is asking
     */
    private function refusalOf(string $where, string $privilege, ?string $principal = null): ?IHttpFailure
    {
        return $this->server->events()->emit(new PrivilegeNeeded($where, $privilege, $principal))->refusal();
    }

    /**
     * §11.1's three preconditions, on what a client writes into an Inbox.
     *
     * > Servers MUST ensure that clients cannot consume excessive server
     * > resources by carrying out "large" scheduling operations. In
     * > particular, servers SHOULD enforce CALDAV:max-resource-size,
     * > CALDAV:max-instances, and CALDAV:max-attendees-per-instance
     * > preconditions as applicable for scheduling Inbox and Outbox
     * > collections.
     *
     * **"As applicable" leaves the Outbox out**, and leaves it out of itself
     * rather than by a choice made here: all three are about a calendar
     * object resource being **stored**, and nothing can be stored in an
     * Outbox — §2.1 reserves what such a resource would mean, so
     * {@see \DavServices\CalDav\Schedule\Outbox::createFile()} refuses before
     * any limit is reached. What §11.1 does reach there is §5's `POST`, held
     * to the two date limits and to a count of the objects it may walk by
     * {@see self::busyTime()}.
     *
     * **Before the delivery**, which is why it is registered first: the MUST
     * is about carrying out, and a message built and sent and then refused
     * would be about a resource that was never stored — the same ordering
     * {@see self::deliverOnWrite()} keeps within itself.
     *
     * **And the parent alone is asked, where {@see self::calendarOver()}
     * walks all the way up.** That difference is not a shortcut but the two
     * memos saying opposite things. RFC 4791 §4.2 lets a calendar collection
     * hold "collections that are not calendar collections", so a resource
     * there can lie several steps below the calendar it belongs to. §2.2 says
     * the other thing of an Inbox:
     *
     * > scheduling Inbox collections MUST NOT contain any types of collection
     * > resources.
     *
     * {@see \DavServices\CalDav\Schedule\Inbox::createCollection()} refuses
     * on that sentence, so a resource in an Inbox is a child of it, and a
     * walk looking for a grandparent would be asking after something this
     * server will not make.
     *
     * {@see \DavServices\CalDav\Limits::mustTakeASchedulingObject()} is where
     * the three questions are asked, and why they are three.
     */
    private function limitWhatAnInboxTakes(BeforeCreateFile|BeforeWriteContent $event): void
    {
        [$parent] = Path::split($event->path());

        if (!$this->server->tree()->node($parent) instanceof Inbox) {
            return;
        }

        $bytes = self::bytesIn($event);

        $this->limits->mustTakeASchedulingObject($bytes, CalendarObject::in($bytes));
    }

    /**
     * §3.2.1.1 and §3.2.1.2: an organizer writing a scheduling object resource
     * tells the attendees.
     *
     * §3.2.3.1's table says which operation a `PUT` is, and four of its six
     * rows turn on what was there before:
     *
     * > +------------------------+--------------------------+---------------+
     * > | Existing Destination   | Resulting Destination    | Server        |
     * > | Resource               | Resource                 | Operation     |
     * > +------------------------+--------------------------+---------------+
     * > | None                   | Calendar object resource | None          |
     * > | None                   | Scheduling object        | Create        |
     * > |                        | resource                 |               |
     * > | Calendar object        | Calendar object resource | None          |
     * > | resource               |                          |               |
     * > | Calendar object        | Scheduling object        | Create        |
     * > | resource               | resource                 |               |
     * > | Scheduling object      | Calendar object resource | Remove        |
     * > | resource               |                          |               |
     * > | Scheduling object      | Scheduling object        | Modify        |
     * > | resource               | resource                 |               |
     * > +------------------------+--------------------------+---------------+
     *
     * **Create and Modify are one table and so one path**, which is
     * {@see Modification}: §3.2.1.1's three rows are §3.2.1.2's `<Absent>` row
     * read off, so a creation is a modification with nothing to compare
     * against.
     *
     * **"Scheduling object resource" is either kind** (§3.1), and whose it is
     * picks the section: §3.2.1's operations are the organizer's, §3.2.2's the
     * attendee's. An attendee's own copy being modified is §3.2.2.3's and is
     * not here yet — which also settles the row that reads oddest. A resource
     * whose `ORGANIZER` moves from the owner to somebody else is a Modify by
     * this table, and RFC 5546 §3.2.2.4 calls it "Changing the Organizer":
     * neither §3.2.1.2 nor §3.2.2.3 describes it on its own, so nothing is sent
     * for it yet.
     *
     * The order below is the order the sections are read in, and each step
     * answers a question the next one would otherwise have to guess at:
     *
     * 1. is this a calendar collection's member at all (§3.1),
     * 2. is it one calendar object resource (RFC 4791 §5.3.2.1),
     * 3. was what is there the owner's to send, and is this (§3.1),
     * 4. does it answer for anybody else (§3.2.1's SHOULD),
     * 5. and then, per calendar user and per instance, §3.2.1.2's table.
     *
     * **A body that is no calendar object is left alone**, and left to
     * {@see CalDav}: refusing it is that plugin's
     * `CALDAV:valid-calendar-data` precondition, and two plugins refusing one
     * request in their own words would answer it twice. What is *underneath*
     * and cannot be read is no original either, so the write is a creation:
     * §3.2.3.1's rows ask what the existing resource is, and something no
     * server can read as a calendar object resource is neither of the two kinds
     * it names.
     *
     * **One thing here refuses the write, and a failed delivery is not it.**
     * §3.2.1's SHOULD about somebody else's `PARTSTAT` is a refusal; §3.2.9
     * exists so that a delivery that failed is reported on the resource
     * instead, and an organizer's event is not lost because one attendee's
     * Inbox would not take a message.
     */
    private function deliverOnWrite(BeforeCreateFile|BeforeWriteContent $event): void
    {
        $path = $event->path();
        $calendar = $this->calendarOver($path);

        if ($calendar === null) {
            return;
        }

        $object = CalendarObject::in(self::bytesIn($event));

        if ($object === null) {
            return;
        }

        [$where, $node] = $calendar;

        // The owner is kept rather than only their addresses, because §6.2.2
        // has the sending privilege granted on their Outbox.
        $owner = $this->ownerAt($where, $node);

        // **A calendar this server names no owner of holds no scheduling
        // object resources**: §3.1 decides both kinds by comparing against
        // "one of the calendar user addresses of the owner of the calendar
        // collection", and there are none of those to compare against — so
        // neither what is there nor what is arriving can be one.
        if ($owner === null) {
            return;
        }

        $addresses = $this->addressesOf($owner);

        if ($this->carryOutTheOperationOn($owner, $addresses, $this->theOneAlreadyAt($path), $object)) {
            $event->writeInstead((new Serializer())->write($object));
        }
    }

    /**
     * §3.2.3.1's table, carried out on what a write or a transfer has made of
     * a resource.
     *
     * **One table and so one method**, which is note (1) of §3.2.3.3 and
     * §3.2.3.4 in as many words: "The rules in Section 3.2.3.1 are applied for
     * the destination of the MOVE request." What differs between the two doors
     * is where the resource comes from and how the status is written back, and
     * both of those are the caller's — {@see self::deliverOnWrite()} has
     * `writeInstead()`, {@see self::deliverOnArrival()} stores a second time.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found them
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     * @param Component|null $original The existing resource, which is the
     *                                 table's first column; null is its `None`
     * @param Component $object What the resource has become, which is its
     *                          second
     *
     * @throws BadRequest If §8.1's header says something its grammar has not
     * @throws Forbidden If the write answers for somebody else (§3.2.1)
     * @throws IHttpFailure If §6.2.2's or §6.2.3's privilege is wanted and not
     *                      held
     *
     * @return bool Whether anything was written on the resource, and it has to
     *              be stored as it now stands
     */
    private function carryOutTheOperationOn(
        array $owner,
        array $addresses,
        ?Component $original,
        Component $object,
    ): bool {
        $was = $original === null ? null : SchedulingObject::in($original, $addresses);
        $becoming = SchedulingObject::in($object, $addresses);

        if ($becoming === SchedulingObject::Organizers) {
            // Only where the original was the owner's to send: a resource that
            // was an attendee's copy and is now an event of their own is this
            // table's Create, with nothing to compare against.
            $theirs = $was === SchedulingObject::Organizers ? $original : null;

            // Before anything is sent: a message delivered and then refused
            // would be about a resource that was never stored.
            self::mustLeaveTheirAnswersAlone($theirs, $object, $addresses);

            // **And before the messages are built, which is an ordering with
            // a reason.** §3.2.8 takes back the answers a reschedule makes
            // stale, and §3.2.1.2's `REQUEST` is made out of the object
            // (§3.2.6) — so an attendee told afterwards reads the answer they
            // no longer have, and one told first reads the invitation as it
            // now stands.
            //
            // **Its own answer is asked for**, although every answer it takes
            // back sits on an `ATTENDEE` whose `SCHEDULE-AGENT` is `SERVER`,
            // and such an attendee is sent a `REQUEST` whose status is stamped
            // on that same property. The two are different questions asked of
            // different things, and a resource that breaks §7.1's "MUST be the
            // same on each 'ATTENDEE' property whose values match" can have
            // the stamp say nothing where the reset wrote.
            //
            // **And the ceiling it walks the two revisions under is this
            // deployment's own** (R-CAL-08), which is the same number
            // {@see \DavServices\CalDav\Limits} refuses a resource over: a
            // series this server would not keep is one §3.2.8's doubt is
            // resolved about rather than one it compares.
            $reset = Reschedule::appliedTo($theirs, $object, $addresses, $this->limits->iterations());

            // **§7.2's first MUST NOT, answered by reading the parameter and
            // taking it away in the same breath**: "Servers MUST NOT preserve
            // this property parameter in scheduling object resources". What it
            // asked for travels on instead of in the resource, and the
            // write-back carries the taking away even where nothing was sent.
            $forced = ForceSend::takenOutOf($object);
            $told = $this->tellTheAttendeesOf($owner, $theirs, $object, $addresses, $forced);

            return $told || $reset || $forced->wasThere();
        }

        if ($becoming === SchedulingObject::Attendees) {
            $theirs = $was === SchedulingObject::Attendees ? $original : null;
            $forced = ForceSend::takenOutOf($object);

            return $this->tellTheOrganizerOf($owner, $theirs, $object, $addresses, $forced) || $forced->wasThere();
        }

        // "Scheduling object resource → Calendar object resource: Remove", and
        // §3.2.1.3's Remove is the whole-event cancellation: an event the owner
        // no longer organises leaves the attendees nothing either way. Nothing
        // is written back, §3.2.1.3 asking for no `SCHEDULE-STATUS` and what
        // the resource has become being nothing to carry one.
        //
        // **An attendee's copy that stops being one is §3.2.2.4's Remove**,
        // and §8.1's `Schedule-Reply` request header decides whether the reply
        // it owes goes out — §3.2.2.4's table is the Remove operation itself,
        // whichever request performed it. What it must not become is the
        // sentence above it: an attendee editing their own copy does not
        // cancel anybody's event.
        // **And §7.2's parameter is left where it is**, which is the one place
        // its MUST NOT does not reach: "Servers MUST NOT preserve this property
        // parameter in scheduling object resources", and what is being written
        // here is §3.2.3.1's other row — a calendar object resource that is
        // nobody's scheduling object. What a client writes into one of those is
        // its own data, and a server that tidied it would be editing a resource
        // it has no part in.
        if ($original === null) {
            return false;
        }

        [$sender] = $owner;

        $this->sendWhatIsGoing($sender, $this->whatARemovalOwes($owner, $was, $original, $addresses));

        return false;
    }

    /**
     * The resource at that path as it stands, or null where there is none and
     * where it is no calendar object resource.
     *
     * **Read while it is still there**, which is the whole reason this hangs
     * off a `Before…` event: {@see \DavServices\Dav\Method\Put} raises the event
     * and then writes, so this is the last moment the old content can be had.
     *
     * Which of §3.2.3.1's rows the write is, is decided by the caller, because
     * the table asks two questions of it: what the existing resource is and
     * what it is becoming. A resource no server can read as a calendar object
     * resource is neither of the two kinds the table names, and that is what
     * null says here.
     */
    private function theOneAlreadyAt(string $path): ?Component
    {
        $tree = $this->server->tree();

        return $tree->exists($path) ? CalendarObject::of($tree->node($path)) : null;
    }

    /**
     * The body as bytes, whichever of the two shapes it arrived in.
     *
     * **A stream that is read has to be put back**, and at once:
     * {@see BeforeCreateFile} says what a listener owes — "A listener that
     * means to look at it has to put back something the write can use […]
     * reading the stream without replacing it is a way to store an empty
     * file."
     *
     * The same shape {@see CalDav::bytesIn()} has, for the same reason: both
     * plugins read the body of the same two events.
     */
    private static function bytesIn(BeforeCreateFile|BeforeWriteContent $event): string
    {
        $content = $event->content();

        if (is_string($content)) {
            return $content;
        }

        $bytes = (string) stream_get_contents($content);

        $event->writeInstead($bytes);

        return $bytes;
    }

    /**
     * §3.2.1: an organizer does not answer for their attendees.
     *
     * > The server SHOULD reject any attempt to set the "PARTSTAT" iCalendar
     * > property parameter value of the "ATTENDEE" iCalendar property of other
     * > users in the calendar object resource to a value other than
     * > "NEEDS-ACTION" if the "SCHEDULE-AGENT" property parameter value is not
     * > present or set to the value "SERVER".
     *
     * §3.2.4.3 is the code to refuse it with, and names this very case as what
     * it is for: "For instance, servers MAY prevent the 'Organizer' from
     * setting the 'PARTSTAT' property parameter to a value other than
     * 'NEEDS-ACTION'".
     *
     * **The owner's own participation is none of its business**, the sentence
     * being about "the 'ATTENDEE' iCalendar property of other users".
     * {@see Modification::whoseAnswerItSets()} keeps the rest: §7.1's `CLIENT`
     * and `NONE` are the condition the sentence states, and an answer the
     * resource already carried is nobody's attempt to set one — §4.2 writes
     * those onto the organizer's own copy, and they come back with every
     * modification a client makes.
     *
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     *
     * @throws Forbidden If the write answers for somebody else
     */
    private static function mustLeaveTheirAnswersAlone(
        ?Component $original,
        Component $object,
        array $addresses,
    ): void {
        foreach (Modification::whoseAnswerItSets($original, $object) as $address) {
            if (in_array($address, $addresses, true)) {
                continue;
            }

            throw new Forbidden(
                sprintf(
                    'An organizer does not set the PARTSTAT of "%s" (RFC 6638 §3.2.1): the CALDAV:allowed-organizer-scheduling-object-change precondition of §3.2.4.3.',
                    $address,
                ),
                self::ALLOWED_ORGANIZER_CHANGE,
            );
        }
    }

    /**
     * What each calendar user on the attendee list is to be sent, and the
     * properties of theirs §7.3's status then goes on.
     *
     * §3.2.1.2's table read per calendar user: a cancellation where the
     * modification took them off instances they were on, a `REQUEST` where
     * there is anything for them to be told, and both where both.
     *
     * **The owner is left out altogether**, which is §3.2.1's MUST NOT — "the
     * server MUST NOT send a scheduling message to the 'Attendee' that matches
     * the 'Organizer'" — and what matches there is a calendar user rather than
     * a property value, so every address of theirs is them.
     *
     * **Built apart from being sent**, because §6.2.2 asks its privilege of a
     * write "in a way that will trigger the CalDAV server to deliver
     * scheduling messages", and whether this one triggers any is the question
     * this list answers. {@see self::mustBeAllowedToSendWhatArrives()} asks it
     * of a transfer before the transfer, where nothing may be sent yet.
     *
     * @param Component|null $original The resource as it stands, where it is
     *                                 the owner's to send; null makes every
     *                                 attendee `<Absent>`, which is §3.2.1.1
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     *
     * @return list<array{string, list<SchedulingMessage>, list<Property>}>
     */
    private static function whatTheAttendeesAreTold(
        ?Component $original,
        Component $object,
        array $addresses,
    ): array {
        $sending = [];

        foreach (Modification::whatEachCalendarUserIsTold($original, $object) as $told) {
            [$address, $requested, $cancelled, $properties] = $told;

            if (in_array($address, $addresses, true)) {
                continue;
            }

            $messages = [];

            // A cancellation says somebody is off a list they were on, so it is
            // built from the side that still has them on it.
            if ($original !== null && $cancelled !== []) {
                $messages[] = SchedulingMessage::uninviting($original, $cancelled, $address);
            }

            // Built per calendar user, because §3.2.6 makes it a different
            // message for each of them.
            if ($requested) {
                $messages[] = SchedulingMessage::requesting(Restriction::whatTheyMayBeTold($object, $address));
            }

            if ($messages !== []) {
                $sending[] = [$address, $messages, $properties];
            }
        }

        return $sending;
    }

    /**
     * Sends what §3.2.1.2's table asks for, and writes back what came of it.
     *
     * **Each calendar user is told once per message and stamped everywhere.**
     * The table is read per instance while a `REQUEST` is the resource as far
     * as it concerns them, so an attendee on the master and on an overridden
     * instance gets one — and §7.3 asks for the parameter "on any 'ATTENDEE'
     * properties corresponding to calendar users who were sent a scheduling
     * message", which is both of their properties.
     *
     * **A message each, which is §3.2.6**: "Servers MUST ensure that
     * 'Attendees' only get information about recurrence instances that
     * explicitly include them as an 'Attendee'". {@see Restriction} is what
     * each one is built from, so the resource is read per calendar user rather
     * than copied once for all of them.
     *
     * **And a message built after another's property was stamped carries
     * nothing of that stamp**, which is not an ordering to keep but a property
     * of the builder: §7.1 and §7.3 both forbid their parameter in a message,
     * and {@see SchedulingMessage} leaves both out of every property it
     * copies.
     *
     * **The cancellation goes before the request**, where one calendar user
     * gets both: an instance they are off, and the series they are still on.
     * §4 has each message update their own copy as it arrives, and the modified
     * data is what they are to be left with. That also settles which status is
     * written here, §7.3 asking for "the status codes returned from processing
     * of the most recent scheduling message sent to the corresponding
     * 'Attendee'" — so the second of the two overwrites the first.
     *
     * **The owner gets nothing and keeps nothing**, which is §3.2.1's MUST NOT:
     * "The 'Organizer' of a calendar component can also be an 'Attendee' of
     * that calendar component. In such cases, the server MUST NOT send a
     * scheduling message to the 'Attendee' that matches the 'Organizer'." What
     * matches there is a calendar user rather than a property value — §1.2:
     * «"Organizer" refers to a role of a calendar user» — so every address of
     * the owner's is the owner.
     *
     * They are not stamped either, which is the MUST NOT that fences the MUST
     * in: "Servers MUST NOT set the 'SCHEDULE-STATUS' property parameter on the
     * 'ATTENDEE' property of 'Attendees' for which it did not attempt to
     * deliver a scheduling message." Neither is anybody §7.1 leaves to the
     * client, and neither is an attendee the modification removed — there is no
     * property of theirs left to write on.
     *
     * **And a forced `REQUEST` asks for what this does anyway**, which is why
     * nothing here reads {@see ForceSend} for an attendee but its 2.3.
     * §3.2.1.2's table has one cell for an attendee this server delivers for,
     * and that cell is `REQUEST` with no condition on it — so §3.2.7's
     * "situation where the server would not normally send a scheduling
     * message" does not arise on this side of the exchange. The parameter is
     * still taken off the resource, §7.2 asking for that of every property.
     *
     * **What is to go is worked out before any of it goes**, and that is
     * §6.2.2: the privilege it wants is of a write "in a way that will trigger
     * the CalDAV server to deliver scheduling messages to 'Attendees'", so
     * whether anything is wanted at all is only known once the messages are.
     * {@see self::mustBeAllowedToSend()} is then asked once — and asked before
     * the first delivery, so that a refusal leaves nothing in anybody's Inbox
     * about a resource that was never stored.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found
     *                                        them
     * @param Component|null $original The resource as it stands, where it is
     *                                 the owner's to send; null makes every
     *                                 attendee `<Absent>`, which is §3.2.1.1
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     * @param ForceSend $forced What §7.2's parameter asked for before it was
     *                          taken away
     *
     * @throws IHttpFailure If §6.2.2's privilege is wanted and not held
     *
     * @return bool Whether anything was written on the resource
     */
    private function tellTheAttendeesOf(
        array $owner,
        ?Component $original,
        Component $object,
        array $addresses,
        ForceSend $forced,
    ): bool {
        $sending = self::whatTheAttendeesAreTold($original, $object, $addresses);

        if ($sending !== []) {
            $this->mustBeAllowedToSend($owner, Privileges::SEND_INVITE);
        }

        [$sender] = $owner;
        $stamped = false;

        foreach ($sending as [$address, $messages, $properties]) {
            foreach ($messages as $message) {
                $status = self::schedulingStatus(
                    $forced->wasIgnoredOnTheAttendee($address),
                    $this->deliver($message, $address, $sender)->value,
                );

                foreach ($properties as $property) {
                    $property[DeliveryStatus::NAME] = $status;
                    $stamped = true;
                }
            }
        }

        return $stamped;
    }

    /**
     * What an attendee's copy answers the organizer, which is nothing where it
     * answers nothing new.
     *
     * §3.2.2.2's creation and §3.2.2.3's modification, as {@see Answer} reads
     * them off the two revisions — and §3.2.7's forced reply as the one case
     * where a copy that answers nothing new answers all the same: "a situation
     * where the server would not normally send a scheduling message" is then
     * read as §3.2.2.2's creation reads it, every instance answered as though
     * for the first time.
     *
     * **Built apart from being sent**, for the sentence §6.2.3 is on this side
     * of the exchange: {@see self::mustBeAllowedToSendWhatArrives()} has to
     * know whether a transfer will set a `REPLY` off before it lets the
     * transfer happen.
     *
     * **And §7.1's table is asked of the resource before any of it**, by
     * {@see self::theOrganizersThisServerAnswers()}: an `ORGANIZER` whose
     * `SCHEDULE-AGENT` is `CLIENT` or `NONE` gets "no special processing of
     * the resource", so there is nothing to answer and nothing for §6.2.3's
     * privilege to guard. Both callers would otherwise ask it for themselves,
     * and the one that sends would then ask it twice.
     *
     * @param Component|null $original The resource as it stands, where it is
     *                                 the owner's own copy; null makes every
     *                                 answer new, which is §3.2.2.2
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     * @param ForceSend $forced What §7.2's parameter asked for before it was
     *                          taken away
     *
     * @return list<array{Component, ?Property, Property}>
     */
    private static function whatTheOrganizerIsAnswered(
        ?Component $original,
        Component $object,
        array $addresses,
        ForceSend $forced,
    ): array {
        $organizer = self::theOrganizersThisServerAnswers($object)[0] ?? null;

        if ($organizer === null) {
            return [];
        }

        $answered = Answer::whatTheOrganizerIsTold($original, $object, $addresses);

        if ($answered === [] && $forced->asksForAReplyTo($organizer->value())) {
            return Answer::whatTheOrganizerIsTold(null, $object, $addresses);
        }

        return $answered;
    }

    /**
     * Sends the organizer what §3.2.2.3 asks for, and writes back what came of
     * it.
     *
     * **One message and one recipient.** §3.2.2.3 asks for "an iTIP 'REPLY'
     * scheduling message to the 'Organizer'" in both of its sentences, and
     * §3.1's second sentence is what makes that one address: the `ORGANIZER`
     * value "MUST be the same in every component". Every instance answered
     * travels in the one message, RFC 5546 §3.2.3 having `VEVENT | 1+`.
     *
     * **Whether anything is sent at all is the organizer's parameter to
     * decide**, and {@see self::theOrganizersThisServerAnswers()} is where
     * that is read: the table §3.2.2.3 shares with §3.2.2.2 and §3.2.2.4 has
     * `SERVER` — the default — "attempt to process the update", and `CLIENT`
     * and `NONE` each do "no special processing of the resource". Which is why
     * the properties to write on are taken from there too: a resource with
     * none of them left to this server is one with nothing to send and nothing
     * to stamp, and both answers come of the one reading.
     *
     * **And the status goes on every one of them**, which is where §3.2.2.3
     * puts it: "'SCHEDULE-STATUS' iCalendar property parameters are added or
     * changed on 'ORGANIZER' iCalendar properties in the scheduling object
     * resource being modified as described in Section 7.3". §7.3's MUST NOT is
     * satisfied by there being nothing to write on where nothing was sent.
     *
     * **The owner is never the organizer here**, so §3.2.1's MUST NOT about
     * sending a calendar user their own message needs no second guard:
     * {@see SchedulingObject::in()} answers `Organizers` wherever every
     * `ORGANIZER` is one of the owner's addresses, and this is the other case.
     *
     * **And this is the side §3.2.7 has work on.** §3.2.2.3's two MUSTs are
     * conditional, so an attendee who stores their copy again unchanged tells
     * the organizer nothing — "a situation where the server would not normally
     * send a scheduling message", in §3.2.7's own words. A `REPLY` asked for
     * on the `ORGANIZER` is answered by reading the resource as §3.2.2.2's
     * creation reads it: every instance answered as though for the first time,
     * which is what the organizer has not been told.
     *
     * **And §6.2.3's privilege is asked for where there is a `REPLY` to
     * send**, which is the sentence §6.2.2 is for the other side: the
     * privilege "controls the sending of scheduling messages by 'Attendees'".
     * Asked after the answers are worked out and before the message goes, for
     * the reason {@see self::mustBeAllowedToSend()} gives — an organizer who
     * left the sending to the client sets nothing off, so nothing is wanted.
     *
     * @param array{string, Principal} $owner Whose collection it is, as
     *                                        {@see self::ownerAt()} found
     *                                        them
     * @param Component|null $original The resource as it stands, where it is
     *                                 the owner's own copy; null makes every
     *                                 answer new, which is §3.2.2.2
     * @param list<string> $addresses The owner's own addresses (§2.4.1)
     * @param ForceSend $forced What §7.2's parameter asked for before it was
     *                          taken away
     *
     * @throws IHttpFailure If §6.2.3's privilege is wanted and not held
     *
     * @return bool Whether anything was written on the resource
     */
    private function tellTheOrganizerOf(
        array $owner,
        ?Component $original,
        Component $object,
        array $addresses,
        ForceSend $forced,
    ): bool {
        $organizers = self::theOrganizersThisServerAnswers($object);
        $organizer = $organizers[0] ?? null;

        if ($organizer === null) {
            return false;
        }

        $address = $organizer->value();
        $answered = self::whatTheOrganizerIsAnswered($original, $object, $addresses, $forced);
        $ignored = $forced->wasIgnoredOnTheOrganizer($address);

        // **Nothing to send and §7.2 still has something to say** is a case of
        // its own, and it is where that section's last MUST and §7.3's fence
        // disagree: the narrower sentence wins, because a 2.3 claims no
        // delivery — it answers what the client wrote.
        if ($answered === [] && !$ignored) {
            return false;
        }

        $delivered = null;

        if ($answered !== []) {
            $this->mustBeAllowedToSend($owner, Privileges::SEND_REPLY);

            [$sender] = $owner;

            // Built before anything is written on the resource, because §7.3
            // keeps its parameter out of a message and the resource is about
            // to carry one.
            $delivered = $this->deliver(
                SchedulingMessage::replying($object, $answered),
                $address,
                $sender,
            )->value;
        }

        $status = self::schedulingStatus($ignored, $delivered);

        foreach ($organizers as $property) {
            $property[DeliveryStatus::NAME] = $status;
        }

        return true;
    }

    /**
     * The one value §7.3 writes, which is a list where both of its kinds of
     * status have something to say.
     *
     * > schedulestatusparam = "SCHEDULE-STATUS" "="
     * >                     ( statcode
     * >                    / DQUOTE statcode *("," statcode) DQUOTE)
     *
     * **A list is one value and not several**, so the commas are inside a
     * quoted string — the reading {@see Reply::reportedIn()} already makes of
     * the same grammar, and {@see \DavServices\VObject\Serializer} is what
     * puts the quotes there.
     *
     * **What was ignored comes first**, which §7.3 does not decide and this
     * does: §7.2's 2.3 is about the parameter the client wrote, and the
     * delivery status is what came of the sending that followed it.
     *
     * A null code is the one case where nothing was sent and there is still
     * something to say — §7.2's 2.3 on its own.
     */
    private static function schedulingStatus(bool $ignored, ?string $code): Parameter
    {
        $codes = $ignored ? [ForceSend::IGNORED] : [];

        if ($code !== null) {
            $codes[] = $code;
        }

        return new Parameter(DeliveryStatus::NAME, [implode(',', $codes)]);
    }

    /**
     * Every `ORGANIZER` property the object's own components carry, in the
     * order they appear.
     *
     * The components §3.1 asks about, which {@see Instances::of()} is: a
     * `VTIMEZONE` may hold none of these (RFC 5545 §3.6.5), and what is inside
     * a component is nobody's organizer.
     *
     * @return list<Property>
     */
    private static function organizersOf(Component $object): array
    {
        $found = [];

        foreach (Instances::of($object) as $component) {
            foreach ($component->properties(self::ORGANIZER) as $organizer) {
                $found[] = $organizer;
            }
        }

        return $found;
    }

    /**
     * The same properties where RFC 6638 §7.1 leaves this server to answer for
     * them, and nothing where it does not.
     *
     * §7.1 is where that is decided, and it decides it of the parameter rather
     * than of a method: "The value determines whether or not a scheduling
     * operation on a server will cause a scheduling message to be sent to the
     * corresponding calendar user identified by the 'ORGANIZER' or 'ATTENDEE'
     * property value." Under `SERVER` — the value of an absent parameter — "it
     * is the server's responsibility to send a scheduling message as part of a
     * scheduling operation"; under `CLIENT` "the client is handling scheduling
     * messages with the calendar user itself"; and under `NONE` "no scheduling
     * messages are being sent to the calendar user". So an `ORGANIZER`
     * carrying either of the latter two is one no reply is owed to and none is
     * ever stamped on — which is what the tables of §3.2.2.2, §3.2.2.3 and
     * §3.2.2.4 say of this side in one word: the server "does no special
     * processing of the resource".
     *
     * **The first property answers for the rest**, §7.1 allowing exactly that
     * — "The parameter value MUST be the same on every 'ORGANIZER' property in
     * a scheduling object resource" — and a resource with no `ORGANIZER` that
     * {@see Instances::of()} can see is one this server answers nothing for.
     *
     * **Asked in one place for the three readings that ask it.** What an
     * attendee's copy answers ({@see self::whatTheOrganizerIsAnswered()}),
     * what its removal answers ({@see self::theDeclineOf()}) and what is
     * written back on it ({@see self::tellTheOrganizerOf()}) are three
     * questions about one resource, and §7.1 cannot answer them differently.
     *
     * @return list<Property> Every `ORGANIZER` property of the object, or
     *                        nothing where §7.1 puts them outside this
     *                        server's scheduling
     */
    private static function theOrganizersThisServerAnswers(Component $object): array
    {
        $organizers = self::organizersOf($object);
        $organizer = $organizers[0] ?? null;

        if ($organizer === null || ScheduleAgent::on($organizer) !== ScheduleAgent::Server) {
            return [];
        }

        return $organizers;
    }

    /**
     * Every calendar user on the attendee list: their address, what §7.1 says
     * about telling them, and each of the properties that names them.
     *
     * **One entry per calendar user and not per property**, because the
     * message is the whole resource: an attendee named in an overridden
     * instance as well as in the master is one person to tell.
     *
     * **And §7.1 is asked once of them**, which that section is what allows:
     * "The parameter value MUST be the same on each 'ATTENDEE' property whose
     * values match in a scheduling object resource." So the first of them
     * answers for all, and a resource that breaks that rule is read by the
     * sentence it broke.
     *
     * **The components {@see Instances::of()} answers for**, which is where
     * §3.1 looks for an `ATTENDEE` as well. A `VALARM` has attendees of its
     * own — RFC 5545 §3.6.6 makes them "the attendees… to be sent an email" —
     * and inviting somebody to an event because the organizer set a reminder
     * would be a stranger's invitation out of nowhere.
     *
     * **And a zone is skipped, although §3.6.5 lets one hold no `ATTENDEE`
     * anyway.** What comes back is what each message is then built for
     * (§3.2.6, {@see Restriction}), and a name taken from a `VTIMEZONE` is on
     * no instance of anything — so what would go out for it is a cancellation
     * about nothing.
     *
     * The addresses are told apart as written, for the reason
     * {@see SchedulingObject} gives: RFC 5545 §3.1 makes a property value
     * case-sensitive, and whether two spellings name one person is a question
     * only a directory can answer.
     *
     * The records are keyed by the address, which nothing reads: it travels in
     * the record itself, and a caller that took it from the key would find a
     * number wherever an address looked like one.
     *
     * @return array<array-key, array{string, ScheduleAgent}>
     */
    private static function attendeesOf(Component $object): array
    {
        $found = [];

        foreach (Instances::of($object) as $component) {
            foreach ($component->properties(self::ATTENDEE) as $attendee) {
                $address = $attendee->value();

                $found[$address] ??= [$address, ScheduleAgent::on($attendee)];
            }
        }

        return $found;
    }

    /**
     * Puts the message where that calendar user will find it, and says what
     * came of it (§3.2.9).
     *
     * The way there is §2.4.1's own: "This property is needed to map calendar
     * user addresses in iCalendar data to principal resources and their
     * associated scheduling Inbox and Outbox collections." So an address
     * becomes a principal, a principal becomes the Inbox §2.2.1 names, and
     * each step that leads nowhere has a code of its own.
     *
     * **A message that is already there is delivered.** Its name is a digest
     * of itself ({@see SchedulingMessage::name()}), so the same message
     * arriving twice — two calendars of one owner holding one event — leaves
     * the calendar user one thing to acknowledge rather than two.
     *
     * **And a store that refuses is not the organizer's fault.** §3.2.9's
     * `5.1` is for exactly that: "the server could not complete delivery of
     * the message. This is likely a temporary failure, and the originator can
     * try to send the message again at a later time."
     */
    private function deliver(SchedulingMessage $message, string $address, string $sender): DeliveryStatus
    {
        $url = $this->calendarUsers?->principalFor($address);

        if ($url === null) {
            return DeliveryStatus::NoSuchCalendarUser;
        }

        $who = $this->principalAt($url);

        if ($who === null) {
            return DeliveryStatus::NoWayToDeliver;
        }

        [$principal, $node] = $who;
        $inbox = $this->collectionsOf(Inbox::INBOX, $principal, $node)[0] ?? null;

        if ($inbox === null) {
            return DeliveryStatus::NoWayToDeliver;
        }

        [$where, $collection] = $inbox;

        // **§6.1: the recipient decides who may schedule with them**, and
        // §3.2.9's `3.8` is how a no is answered — nothing is delivered and
        // the request carries on. Asked of the **sender**, which §6.1 says in
        // so many words: the privileges "determine whether delivery of
        // scheduling messages from a calendar user is allowed by the calendar
        // user who 'owns' the scheduling Inbox collection".
        //
        // **Before everything else the delivery does**, including §4's
        // automatic processing: §6.1's second paragraph puts that under this
        // same grant — "the ability to create or update the scheduling object
        // resource in the calendar is controlled by the privileges assigned
        // to the scheduling Inbox collection" — so a delivery that was not
        // allowed must not have written on a calendar of theirs either. And
        // before the shortcut below, because a message nobody may deliver is
        // not delivered whether or not one like it arrived once.
        if ($this->refusalOf($where, $message->deliveryPrivilege(), $sender) !== null) {
            return DeliveryStatus::InsufficientPrivileges;
        }

        // **The same message again has been processed already.** A second copy
        // would overwrite whatever the calendar user has made of the first —
        // their answer, most of all — and §4 has the Inbox hold an indicator
        // rather than a log.
        if ($collection->hasChild($message->name())) {
            return DeliveryStatus::Delivered;
        }

        $failed = $this->processedForTheRecipient($message, $principal, $node, $where);

        // §4.1 and §4.2 ask for the same order in the same words: "the
        // scheduling message MUST only appear in the […] scheduling Inbox
        // collection once all automatic processing has been done." A notice
        // without the event behind it would send a client looking for
        // something that is not there.
        if ($failed !== null) {
            return $failed;
        }

        try {
            $collection->createFile($message->name(), $message->text());
        } catch (IHttpFailure) {
            return DeliveryStatus::NotCompleted;
        }

        return DeliveryStatus::Delivered;
    }

    /**
     * §4: what the recipient's server makes of the message, before anything
     * says it arrived.
     *
     * **Two halves, and the `METHOD` says which.** §4.1 is "for a scheduling
     * message sent by an 'Organizer'" and §4.2 "for a scheduling message reply
     * sent by an 'Attendee'", and the two ask for different things of
     * different resources: one creates or updates the recipient's copy, the
     * other writes two parameters on a resource they already have.
     *
     * {@see SchedulingMessage::whatTheOrganizerProcesses()} is where that is
     * read, because the message is the one thing that knows which it is.
     *
     * @return DeliveryStatus|null What came of it, or null where it was done
     */
    private function processedForTheRecipient(
        SchedulingMessage $message,
        string $principal,
        Principal $node,
        string $inbox,
    ): ?DeliveryStatus {
        $reply = $message->whatTheOrganizerProcesses();

        return $reply === null
            ? $this->copyForTheRecipient($message, $principal, $node, $inbox)
            : $this->answeredOnTheirCopy($message, $reply, $principal, $node);
    }

    /**
     * §4.2: the answer written onto the organizer's own copy.
     *
     * > For a scheduling message reply sent by an "Attendee", the server first
     * > locates the corresponding scheduling object resource belonging to the
     * > "Organizer". If the corresponding scheduling object resource cannot be
     * > found, the server SHOULD ignore the scheduling message.
     *
     * **"Ignore" is about the processing that sentence leads into**, and the
     * notice stays in the Inbox: §4 puts one there "as an indicator to the
     * client that a scheduling operation has taken place", and a reply about
     * an event the organizer has deleted is something only they can make sense
     * of — RFC 5546 §3.2.3 leaves the uninvited attendee to them in the same
     * way. The delivery itself succeeded, and §3.2.9 has no code for a message
     * that arrived and changed nothing.
     *
     * **The resource is stored again only where the reply reached something**,
     * which is what {@see Reply::appliedTo()} answers. §7.3 forbids the
     * parameter where nothing was sent, and a write that changed nothing would
     * still change the bytes: the serialiser folds what a client wrote in one
     * line (RFC 5545 §3.1).
     *
     * @return DeliveryStatus|null What came of it, or null where it was done
     */
    private function answeredOnTheirCopy(
        SchedulingMessage $message,
        Component $reply,
        string $principal,
        Principal $node,
    ): ?DeliveryStatus {
        $calendars = $this->collectionsOf(Calendar::CALENDAR, $principal, $node);

        // Whatever their store refuses — a listing, a read, a write — is one
        // answer, as it is for the other half of §4: §3.2.9's `5.1`, "the
        // server could not complete delivery of the message".
        try {
            $theirs = self::theirCopyFor($message, $calendars);

            if ($theirs === null) {
                return null;
            }

            [$file, $object] = $theirs;

            // Asked before the answer is written, there being nothing left to
            // compare it against afterwards.
            $replied = Reply::whoseAnswerItChanges($object, $reply);

            if (Reply::appliedTo($object, $reply)) {
                $this->tellTheOtherAttendeesOf([$principal, $node], $object, $replied);
                $file->put((new Serializer())->write($object));
            }
        } catch (IHttpFailure) {
            return DeliveryStatus::NotCompleted;
        }

        return null;
    }

    /**
     * §4.2's last SHOULD: the other attendees hear what the answer was.
     *
     * > The server SHOULD send scheduling messages to all the other
     * > "Attendees" indicating the change in participation status of the
     * > "Attendee" replying, subject to the recurrence requirements of Section
     * > 3.2.6.
     *
     * **The message is an unsolicited `REQUEST`.** §4.2 names no method; RFC
     * 5546 §3.2.2.2 names this one and says in the same breath what it is for:
     * "The 'Organizer' of an event may also send unsolicited 'REQUEST'
     * methods. The unsolicited 'REQUEST' methods may be used to update the
     * details of the event without rescheduling it, to update the 'PARTSTAT'
     * parameter of 'Attendees', or to reconfirm the event." **Nothing moves
     * the `SEQUENCE`**: a rescheduling this is not — "An update to an existing
     * event does not involve changes to the time or recurrence intervals" —
     * and §3.2.2.7 says of its own unsolicited `REQUEST` that "The 'SEQUENCE'
     * property for the event is not changed from its previous value."
     *
     * **Told afresh is the right reading of the table**, which is why
     * {@see Modification::whatEachCalendarUserIsTold()} is asked with no
     * original: an unsolicited `REQUEST` carries the resource as a whole, as
     * far as it concerns the calendar user it goes to, and that is §3.2.1.1's
     * `<Absent>` row. A reply takes nobody off a list, so there is no
     * cancellation here for an original to be needed for.
     *
     * **Which is why §7.1 is not asked again here.** Every record that reader
     * returns for an absent original is a `SERVER` one: the other three cells
     * of the table read a previous component, and a calendar user whose
     * property says `CLIENT` or `NONE` is left out of the records altogether
     * where nothing is being cancelled.
     *
     * **§6.2.2's privilege is not asked**, by that section's own sentence: it
     * grants what a user needs "in order to be allowed to create, modify, or
     * delete scheduling object resources in a way that will trigger the CalDAV
     * server to deliver scheduling messages to 'Attendees'". No user creates,
     * modifies or deletes this resource — the attendee wrote their own copy,
     * where §6.2.3's privilege was asked and held, and the organizer asked for
     * nothing at all. A refusal here would also throw in the middle of §4.2,
     * which is to say break its two MUSTs for the sake of its SHOULD.
     *
     * **The organizer is not one of the others**, their own addresses being
     * left out as they are everywhere this server sends; §4 has already put the
     * reply itself in their Inbox.
     *
     * @param array{string, Principal} $owner Whose copy this is — the
     *                                        organizer, the Inbox the reply
     *                                        arrived in being theirs
     * @param Component $object That copy, with the answer written on it
     * @param list<string> $replied The calendar users whose participation
     *                              status this reply changed, and so the
     *                              attendees §4.2's "all the other" excludes
     */
    private function tellTheOtherAttendeesOf(array $owner, Component $object, array $replied): void
    {
        if ($replied === []) {
            return;
        }

        $addresses = $this->addressesOf($owner);
        [$sender] = $owner;

        foreach (Modification::whatEachCalendarUserIsTold(null, $object) as $told) {
            [$address, , , $properties] = $told;

            if (in_array($address, $replied, true) || in_array($address, $addresses, true)) {
                continue;
            }

            // Built per calendar user, because §3.2.6 makes it a different
            // message for each of them.
            $message = SchedulingMessage::requesting(Restriction::whatTheyMayBeTold($object, $address));

            // **What their store refuses stays theirs.** §4.2's two MUSTs are
            // kept on this resource already and are written by the caller; a
            // refusal let out of here would take them back for the sake of
            // this SHOULD, and leave the organizer looking at the answer the
            // reply superseded. §3.2.9's `5.1` is what the attempt was worth:
            // "the server could not complete delivery of the message".
            try {
                $sent = $this->deliver($message, $address, $sender);
            } catch (IHttpFailure) {
                $sent = DeliveryStatus::NotCompleted;
            }

            $status = self::schedulingStatus(false, $sent->value);

            foreach ($properties as $property) {
                $property[DeliveryStatus::NAME] = $status;
            }
        }
    }

    /**
     * §4.1: the event itself, on a calendar of the recipient's own.
     *
     * > Servers MUST automatically process incoming scheduling messages using
     * > the rules defined by [RFC5546], by creating or updating the
     * > corresponding scheduling object resources on calendars owned by the
     * > owner of the scheduling Inbox collection.
     *
     * **New or not is decided by the `UID`**, which is RFC 5546 §3.2.2 — the
     * rules §4 sends us to: "If the 'UID' property value in the 'REQUEST' is
     * not found on the recipient's calendar, then the 'REQUEST' is for a new
     * 'VEVENT' calendar component. If the 'UID' property value is found on the
     * recipient's calendar, then the 'REQUEST' is for a rescheduling, an
     * update, or a reconfirmation of the 'VEVENT' calendar component."
     *
     * That is the `UID` **alone**, with nothing asked about whose resource it
     * is. RFC 5545 §3.8.4.7 makes it "the persistent, globally unique
     * identifier", so two resources carrying one are one event, and a client
     * that reuses one has said as much. The alternative — holding the match to
     * {@see SchedulingObject::Attendees} as well — would leave a second
     * resource with that `UID` in the same collection, which RFC 4791 §4.1
     * forbids outright.
     *
     * **An update keeps the resource's name**, so that a client watching that
     * URL sees it change rather than losing one and gaining another. What goes
     * with it is the attendee's own `PARTSTAT`: RFC 5546 §3.2.2.2 lets an
     * organizer's `REQUEST` carry participation status, and what arrived is
     * what is written.
     *
     * **§3.2.10 is what tells their client about it**, and it is the one
     * thing that section calls consequential without qualification — an
     * inconsequential change being "one that does not directly impact the
     * user's own participation status". So the `CALDAV:schedule-tag` moves
     * here ({@see ScheduleTag}), a client guarding a write with the value it
     * last saw is answered `412`, and the old answer is not written back over
     * the question.
     *
     * @return DeliveryStatus|null What came of it, or null where it was done
     */
    private function copyForTheRecipient(
        SchedulingMessage $message,
        string $principal,
        Principal $node,
        string $inbox,
    ): ?DeliveryStatus {
        $kept = $message->whatTheRecipientKeeps();

        // **One message leaves their calendar alone**, and §4 is why: the two
        // things it names are "creating or updating the corresponding
        // scheduling object resources", and an uninvitation
        // ({@see SchedulingMessage::uninviting()}) asks for neither. The notice
        // in the Inbox is the whole of it, which is what §4 puts one there for.
        if ($kept === null) {
            return null;
        }

        $calendars = $this->collectionsOf(Calendar::CALENDAR, $principal, $node);

        // Whatever the recipient's store refuses — a listing, a read, a write
        // — is one answer: §3.2.9's `5.1`, "the server could not complete
        // delivery of the message". The organizer's own event is not lost over
        // somebody else's calendar.
        try {
            $theirs = self::theirCopyFor($message, $calendars);

            if ($theirs !== null) {
                [$file] = $theirs;

                $file->put($kept);

                return null;
            }

            $where = $this->whereANewOneGoes($calendars, $inbox, $node);

            // §4.3: "If there is no valid calendar collection, then the server
            // MUST reject the attempt to deliver the scheduling message to the
            // 'Attendee'."
            if ($where === null) {
                return DeliveryStatus::Rejected;
            }

            $where->createFile($message->name(), $kept);
        } catch (IHttpFailure) {
            return DeliveryStatus::NotCompleted;
        }

        return null;
    }

    /**
     * The resource on one of these calendars that this message is about, with
     * what it holds, or null where there is none.
     *
     * Every calendar of theirs is asked, because §4.1 and §4.2 both look for a
     * resource "belonging to" a calendar user rather than one in any
     * particular collection — and RFC 4791 §4.1 makes a `UID` unique only "in
     * the scope of the calendar collection in which they are stored", so the
     * one copy can be in any of them.
     *
     * **Both the file and the object**, because the two halves of §4 need one
     * each and reading a resource twice is two chances to disagree about what
     * it says.
     *
     * **A message about no event at all corresponds to nothing.** RFC 5546
     * §2.1.5 makes the `UID` "the primary key for referencing a particular
     * iCalendar component", so a message carrying none names no resource of
     * anybody's — and RFC 5545 §3.6.1 makes the property REQUIRED, so one that
     * does is data no client should have written.
     *
     * **What is no calendar object resource is walked past**, not tripped over:
     * RFC 4791 §4.2 lets a calendar hold "collections that are not calendar
     * collections", and a member this server cannot read as one object carries
     * no `UID` to match.
     *
     * @param list<array{string, ICollection}> $calendars
     *
     * @return array{IFile, Component}|null
     */
    private static function theirCopyFor(SchedulingMessage $message, array $calendars): ?array
    {
        $uid = $message->uid();

        if ($uid === null) {
            return null;
        }

        foreach ($calendars as [, $calendar]) {
            foreach ($calendar->children() as $child) {
                if (!$child instanceof IFile) {
                    continue;
                }

                $object = CalendarObject::in($child->get());

                if ($object !== null && CalendarObject::uidIn($object) === $uid) {
                    return [$child, $object];
                }
            }
        }

        return null;
    }

    /**
     * Which of these calendars a new copy goes into, or null where there is
     * none to go into.
     *
     * §4.3 asks for the default calendar where there is one — "Servers SHOULD
     * create new scheduling object resources in the default calendar
     * collection, if the CALDAV:schedule-default-calendar-URL WebDAV property
     * is set" — and leaves the choice open where there is not. §9.2: "When
     * there is no default calendar, the server is free to choose the calendar
     * in which a new scheduling object resource is created."
     *
     * **The first of their calendars is the choice this server makes**, which
     * is the only one it can make without a rule the memo does not state — the
     * same reading {@see self::find()} makes of §2.1.1's single `DAV:href`.
     *
     * And nothing at all is §4.3's rejection: "A calendar user that is an
     * 'Attendee' in a scheduling operation MUST have at least one valid
     * calendar collection available."
     *
     * @param list<array{string, ICollection}> $calendars
     */
    private function whereANewOneGoes(array $calendars, string $inbox, Principal $node): ?ICollection
    {
        $first = $calendars[0] ?? null;

        if ($first === null) {
            return null;
        }

        $named = $this->defaultCalendarAt($inbox, $node);

        foreach ($calendars as [$path, $calendar]) {
            if ($path === $named) {
                return $calendar;
            }
        }

        // **A default this server cannot find among their calendars is passed
        // over**, which is what §4.3 holds the property to: "the server MUST
        // ensure that any new value for that property refers to a valid
        // calendar collection belonging to the owner of the scheduling Inbox
        // collection". What a store answers is read rather than trusted, and
        // delivering into somebody else's calendar on the strength of a
        // property would be the worst way to honour a SHOULD.
        return $first[1];
    }

    /**
     * The path §9.2's property names on this Inbox, or null where it names
     * none.
     *
     * > If present, it contains zero or one DAV:href XML elements. When a
     * > DAV:href element is present, its value indicates a URL to a calendar
     * > collection that is used as the default calendar. When no DAV:href
     * > element is present, it indicates that there is no default calendar. In
     * > the absence of this property, there is no default calendar.
     *
     * So all three of those come back as null here, and the caller cannot tell
     * them apart — nor needs to, §9.2 making them one answer.
     *
     * **Read through {@see Answers} rather than from the node**, for the reason
     * {@see self::addressesOf()} gives: that is the one way this
     * server finds out what it says about a property. The property is nobody's
     * to answer here — §9.2 makes it "MAY be defined" and "MAY be protected",
     * which is a deployment's decision — and a deployment that keeps a default
     * calendar says so from its own store.
     */
    private function defaultCalendarAt(string $inbox, Principal $node): ?string
    {
        $href = self::hrefsIn(
            Answers::about(
                $this->server->events(),
                $inbox,
                $this->server->tree()->node($inbox),
                PropFindForm::Named,
                [self::DEFAULT_CALENDAR],
            )->byStatus()[200][self::DEFAULT_CALENDAR] ?? null,
        )[0] ?? null;

        return $href === null ? null : $this->pathOf($href);
    }

    /**
     * The path inside this tree that an href names, or null where it names
     * none.
     *
     * **One resolution for every href this plugin reads**, and they all come
     * from somewhere this server does not control: a store's `DAV:owner`, a
     * directory's principal URL, another plugin's `calendar-home-set`, a
     * default calendar somebody configured. Two of them failing in two
     * different ways is how a server ends up more trusting of one than of the
     * other.
     *
     * Both refusals are the same answer here. {@see Path::normalise()} throws
     * where the target climbs above the root or decodes into a name that
     * cannot be addressed; {@see Server::pathOf()} throws where it lies
     * outside what this server is mounted at. Neither names anything this
     * server can reach.
     */
    private function pathOf(string $href): ?string
    {
        try {
            return $this->server->pathOf($href);
        } catch (DavException | MalformedPath) {
            return null;
        }
    }

    /**
     * The principal this URL names, with its path, or null where it names
     * none.
     *
     * **Both, from one resolution**, which is what the callers need: one that
     * had the node and wanted the path would have to resolve the URL again,
     * and two resolutions of one URL are two chances to disagree about whose
     * it is. The same shape {@see Sharing::principalAt()} has.
     *
     * Null wherever that leads nowhere: a URL this server cannot address, a
     * path outside its tree, nothing there, or something there that is no
     * principal. All four are a directory answering with something this server
     * cannot deliver to, and the caller treats them alike.
     *
     * @return array{string, Principal}|null
     */
    private function principalAt(string $url): ?array
    {
        $path = $this->pathOf($url);

        if ($path === null || !$this->server->tree()->exists($path)) {
            return null;
        }

        $node = $this->server->tree()->node($path);

        return $node instanceof Principal ? [$path, $node] : null;
    }

    /**
     * The calendar collection this path lies in, with its own path, or null
     * where it lies in none.
     *
     * **The walk goes up rather than one step**, because RFC 4791 §4.2 lets a
     * calendar collection hold "collections that are not calendar
     * collections": a resource in such a folder is still "contained in a
     * calendar collection" as §3.1 puts it, and the owner whose addresses
     * decide everything is the owner of the calendar rather than of the
     * folder. The same walk {@see CalDav} makes for §4.2's sake.
     *
     * Nothing here asks whether a path is there. **A creation has a parent
     * collection and is not the root**, both of which
     * {@see \DavServices\Dav\Method\Put} settled before raising the event, and
     * everything above a path that is there is there too.
     *
     * @return array{string, Calendar}|null
     */
    private function calendarOver(string $path): ?array
    {
        [$parent] = Path::split($path);

        while ($parent !== '') {
            $node = $this->server->tree()->node($parent);

            if ($node instanceof Calendar) {
                return [$parent, $node];
            }

            [$parent] = Path::split($parent);
        }

        return null;
    }

    /**
     * The calendar user addresses of the owner of a collection (§2.4.1).
     *
     * Read through {@see Answers} rather than off the node, because that is
     * the one way this server finds out what it says about a property: it is
     * where a dead property store is reached and where access control gets
     * the first word. The same reading {@see Sharing::sharerOf()} makes of
     * §5.5.5.
     *
     * An empty answer is §2.4.1's own: "If not present, then the associated
     * calendar user is not enabled for scheduling on the server." A calendar
     * whose owner has no addresses holds no scheduling object resources,
     * which is what {@see SchedulingObject::in()} makes of an empty list.
     *
     * **The owner is passed in rather than looked up here**, because every
     * caller goes on to need them: §6.2.2 has the sending privilege granted
     * on *their* Outbox and §6.1.4 asks on *their* standing, and finding them
     * twice would be two readings of `DAV:owner` that a store is free to
     * answer differently.
     *
     * @param array{string, Principal} $owner As {@see self::ownerAt()}
     *                                        answers
     *
     * @return list<string>
     */
    private function addressesOf(array $owner): array
    {
        [$where, $who] = $owner;

        return self::hrefsIn(
            Answers::about($this->server->events(), $where, $who, PropFindForm::Named, [self::ADDRESS_SET])
                ->byStatus()[200][self::ADDRESS_SET] ?? null,
        );
    }

    /**
     * The principal `DAV:owner` names on this node, with its path, or null
     * where it names none.
     *
     * Read through {@see Answers} rather than from the node, because that is
     * the one way this server finds out what it says about a property: it is
     * where a dead property store is reached, and where access control gets
     * the first word. A plugin that asked the node directly would read a value
     * this server would not hand over. The same reading
     * {@see Sharing::sharerOf()} makes of §5.5.5.
     *
     * **It has to be a principal**, which is what the property is for. RFC
     * 3744 §5.1 opens on it:
     *
     * > This property identifies a particular principal as being the "owner"
     * > of the resource.
     *
     * Its grammar admits one thing, `<!ELEMENT owner (href?)>`, so an href
     * naming anything but a principal has named no owner — and whose a
     * calendar is decides both who may send from it (§3.1) and whose Inbox
     * says which of their calendars is the default one (§4.3).
     *
     * **And nobody may name themselves it**, which is what makes the reading
     * worth anything: {@see Acl} refuses a `PROPPATCH` of the property under
     * the second MAY of RFC 3744 §5.1.
     *
     * @return array{string, Principal}|null
     */
    private function ownerAt(string $path, INode $node): ?array
    {
        $href = self::hrefsIn(
            Answers::about($this->server->events(), $path, $node, PropFindForm::Named, [self::OWNER])
                ->byStatus()[200][self::OWNER] ?? null,
        )[0] ?? null;

        return $href === null ? null : $this->principalAt($href);
    }

    /**
     * §3.2.10's header field, on every answer that owes one.
     *
     * Three sentences, and each of them a MUST about a successful answer:
     *
     * > A response to any successful GET or PUT request targeting a
     * > scheduling object resource MUST include a Schedule-Tag response header
     * > with the value set to the same value as the CALDAV:schedule-tag
     * > WebDAV property of the resource.
     * >
     * > A response to any successful COPY or MOVE request that specifies a
     * > Destination request header targeting a scheduling object resource
     * > MUST include a Schedule-Tag response header with the value set to the
     * > same value as the CALDAV:schedule-tag WebDAV property of the
     * > destination resource.
     *
     * **"Successful" is read as 2xx**, which is what RFC 9110 §15.3 calls
     * that class: "the client's request was successfully received, understood,
     * and accepted" — asked of the hundreds digit, there being no status below
     * `200` this server ever answers with. The one neighbour worth naming is
     * `304`, which a conditional
     * `GET` may be answered with and which §15.4.5 gives its own closed list
     * of fields — "the server generating a 304 response MUST generate any of
     * the following header fields that would have been sent in a 200 response
     * to the same request: Content-Location, Date, ETag, Vary,
     * Cache-Control, Expires" — a list this field is not on.
     *
     * **`HEAD` is carried along by RFC 9110 §9.3.2**, which §3.2.10 leaves to
     * it: "The server SHOULD send the same header fields in response to a
     * HEAD request as it would have sent if the request method had been GET."
     * A client that reads the tag with a `HEAD` is doing exactly what §8.3
     * then asks of it.
     */
    private function tellWhatTheTagIs(AfterMethod $event): void
    {
        $response = $event->response();

        if (intdiv($response->status(), 100) !== 2) {
            return;
        }

        $path = $this->whichResourceIsOwedTheTag($event->request());
        $tag = $path === null ? null : $this->tagAt($path);

        if ($tag === null) {
            return;
        }

        $event->answerWith($response->withHeader(self::TAG_FIELD, $tag));
    }

    /**
     * Which path the answer's tag is taken from, or null where the method is
     * not one of the four.
     *
     * The Request-URI for the two that read it and the one that stores it;
     * the destination for the two that carry it, §3.2.10 asking there for
     * "the CALDAV:schedule-tag WebDAV property of the destination resource"
     * and the source of a `MOVE` being gone by now anyway.
     */
    private function whichResourceIsOwedTheTag(Request $request): ?string
    {
        $method = $request->method();

        if (in_array($method, ['GET', 'HEAD', 'PUT'], true)) {
            return $this->server->path($request);
        }

        if (!in_array($method, ['COPY', 'MOVE'], true)) {
            return null;
        }

        $destination = $request->headers()->first('Destination');

        return $destination === null ? null : $this->server->pathOfUrl($destination, $request);
    }

    /**
     * The tag of whatever is at that path, or null where nothing there is
     * owed one.
     *
     * §9.3 and §8.2 each name the same resources and no others — "The
     * CALDAV:schedule-tag property MUST be defined on all scheduling object
     * resources" and "All scheduling object resources MUST support the
     * Schedule-Tag header" — so a path outside a calendar collection, one
     * holding no calendar object at all, and one holding a calendar object
     * that is neither of §3.1's two kinds are each answered with nothing.
     *
     * **A calendar this server names no owner of holds no scheduling object
     * resources**, the same reading {@see self::readWhatIsArriving()} makes:
     * §3.1 decides both kinds by comparing against "one of the calendar user
     * addresses of the owner of the calendar collection", and with no owner
     * there is nothing to compare.
     */
    private function tagAt(string $path): ?string
    {
        $found = $this->theSchedulingObjectAt($path);

        return $found === null ? null : ScheduleTag::of($found[0], $found[1]);
    }

    /**
     * The scheduling object resource at that path together with the addresses
     * that make it one, or null where there is none.
     *
     * Both halves travel because both are needed wherever this is asked: the
     * tag is worked out from the resource against the owner's own addresses,
     * and so is §3.2.10.1's merge.
     *
     * @return array{Component, list<string>}|null
     */
    private function theSchedulingObjectAt(string $path): ?array
    {
        $calendar = $this->calendarOver($path);

        if ($calendar === null) {
            return null;
        }

        $object = $this->theOneAlreadyAt($path);

        if ($object === null) {
            return null;
        }

        [$where, $collection] = $calendar;
        $owner = $this->ownerAt($where, $collection);

        if ($owner === null) {
            return null;
        }

        $addresses = $this->addressesOf($owner);

        return SchedulingObject::in($object, $addresses) === null ? null : [$object, $addresses];
    }

    /**
     * §8.3's header field, held to at the Request-URI.
     *
     * §3.2.10.1 and §3.2.10.2 give it the same two outcomes in the same
     * words — "If the value of the If-Schedule-Tag-Match header matches the
     * current value of the CALDAV:schedule-tag property" the request goes on,
     * and "Otherwise, the server MUST fail the request with a 412
     * Precondition Failed status code" — so one guard answers for all five
     * methods they name between them.
     *
     * **A resource with no such property has none to match.** §9.3 defines
     * the property on scheduling object resources, so a `PUT` that would
     * create a resource, a path holding a calendar object that is neither of
     * §3.1's two kinds, and a path holding nothing at all each take the
     * second outcome. The alternative — passing the field over where it
     * cannot be weighed — is the thing a conditional header may never be: a
     * condition the server silently pretends to have honoured.
     *
     * **Compared as the text arrived.** §8.3's grammar is
     * `If-Schedule-Tag-Match = "If-Schedule-Tag-Match" ":" opaque-tag`, and
     * an `opaque-tag` (RFC 2616 §3.11) is a `quoted-string` with no weak
     * form, so there is nothing to normalise away and a value carrying `W/`
     * is not one this field can hold.
     *
     * **Only ever the Request-URI**, which §3.2.10 asks for in a sentence of
     * its own: "The If-Schedule-Tag-Match request header applies only to the
     * Request-URI, and not to the destination of a COPY or MOVE." That is
     * kept by where this is asked rather than by a test inside it — the three
     * seams that reach it carry the path the method was addressed to, a
     * transfer being asked at {@see BeforeCopy::from()} and never at its
     * destination.
     *
     * @throws PreconditionFailed If the field is there and names another value
     *
     * @return array{Component, list<string>}|null What the tag was matched
     *                                             against, or null where the
     *                                             field was not sent at all
     */
    private function whatTheTagGuards(string $path): ?array
    {
        $given = $this->request?->headers()->first(self::MATCH_FIELD);

        if ($given === null) {
            return null;
        }

        $found = $this->theSchedulingObjectAt($path);

        if ($found !== null && ScheduleTag::of($found[0], $found[1]) === $given) {
            return $found;
        }

        throw new PreconditionFailed(sprintf(
            'The If-Schedule-Tag-Match header of this request names a value "%s" does not carry.',
            $path,
        ));
    }

    /**
     * §3.2.10.2 at the three methods that carry no content: `DELETE`, and the
     * `PUT` that would create where §3.2.10.1 has nothing to merge into.
     *
     * `DELETE` is the method the gap cost most: a request naming a value the
     * resource never had removed it all the same.
     */
    private function holdWhatTheTagGuards(BeforeCreateFile|BeforeUnbind $event): void
    {
        $this->whatTheTagGuards($event->path());
    }

    /**
     * And §3.2.10.2 at the two that move one somewhere else, where the value
     * is weighed against the resource being carried and never against where
     * it is going.
     */
    private function holdATransferToTheTag(BeforeCopy|BeforeMove $event): void
    {
        $this->whatTheTagGuards($event->from());
    }

    /**
     * §3.2.10.1, which is the one place the field does more than refuse:
     *
     * > If the value of the If-Schedule-Tag-Match header matches the current
     * > value of the CALDAV:schedule-tag property, the server MUST take any
     * > "ATTENDEE" property changes for all "Attendees" other than the owner
     * > of the scheduling object resource and apply those to the new resource
     * > being stored.
     *
     * **Before anything is delivered**, and the order is why this is a seam
     * of its own rather than part of {@see self::deliverOnWrite()}: what
     * §3.2.3.1's table is applied to is "what the resource has become", and
     * what it has become is the merged resource. An invitation sent from the
     * client's own body would tell the attendees their answers had been
     * thrown away.
     *
     * A body this server cannot read is left for whoever can refuse it
     * honestly — RFC 4791 §5.3.2's `CALDAV:valid-calendar-data` precondition,
     * which {@see CalDav} answers — rather than being merged into on a guess.
     */
    private function mergeWhatTheTagGuards(BeforeWriteContent $event): void
    {
        $found = $this->whatTheTagGuards($event->path());

        if ($found === null) {
            return;
        }

        $incoming = CalendarObject::in(self::bytesIn($event));

        if ($incoming !== null && ScheduleTag::carriedOver($incoming, $found[0], $found[1])) {
            $event->writeInstead((new Serializer())->write($incoming));
        }
    }

    /**
     * Answers whatever a node of this plugin's was asked for by name.
     *
     * A principal is asked where its two collections are (§2.1.1, §2.2.1);
     * the collections themselves are asked for the limits they keep, each
     * from its own list — {@see self::INBOX_LIMITS} and
     * {@see self::OUTBOX_LIMITS} say which, and why those.
     */
    private function describe(PropertiesRequested $event): void
    {
        $node = $event->node();

        if ($node instanceof Inbox) {
            $this->publishTheLimits($event->result(), self::INBOX_LIMITS);

            return;
        }

        if ($node instanceof Outbox) {
            $this->publishTheLimits($event->result(), self::OUTBOX_LIMITS);

            return;
        }

        if ($node instanceof IFile) {
            $this->publishTheTag($event->result());

            return;
        }

        if (!$node instanceof Principal) {
            return;
        }

        $result = $event->result();

        $this->nameTheCollection($result, $node, self::INBOX_URL, Inbox::INBOX);
        $this->nameTheCollection($result, $node, self::OUTBOX_URL, Outbox::OUTBOX);
    }

    /**
     * §9.3's protection: "This property MUST be protected, as only the server
     * can update the value."
     *
     * The status and the precondition are RFC 4918 §9.2.1's, which names a
     * property of exactly this kind in its own example: "403 (Forbidden): The
     * client has attempted to set a protected property, such as DAV:getetag.
     * If returning this error, the server SHOULD use the precondition code
     * 'cannot-modify-protected-property' inside the response body."
     *
     * **A removal is a change**, the same reading
     * {@see \DavServices\Dav\Property\ProtectedProperties} makes of §14.23:
     * `DAV:remove` is an instruction of the same `DAV:propertyupdate` as
     * `DAV:set`, and a property only the server can update is one no client
     * may take away either. So the name is answered wherever it is named.
     */
    private function guardTheTag(PropertiesChanging $event): void
    {
        $result = $event->result();

        if (array_key_exists(self::SCHEDULE_TAG, $result->mutations())) {
            $result->set(self::SCHEDULE_TAG, 403, self::CANNOT_MODIFY_PROTECTED);
        }
    }

    /**
     * §9.3's property, where the resource is one that has it.
     *
     * **Asked for by name only.** RFC 4918 §14.2 says what `DAV:allprop`
     * covers: "Specifies that all names and values of dead properties and the
     * live properties defined by this document existing on the resource are
     * to be returned." A property this memo defines is neither of those, and
     * §9.3 — unlike §9.1 and §9.2, which each carry the sentence — says
     * nothing to widen it. {@see PropFindResult::wasNamed()} is what keeps
     * that, and counts both a `DAV:include` and a `DAV:propname` request as
     * naming one, so nothing is hidden from a client that asks.
     *
     * The value is never set to anything a client wrote: §9.3 has "Protected:
     * This property MUST be protected, as only the server can update the
     * value", which is kept where every other protected name is kept
     * ({@see \DavServices\Dav\Property\ProtectedProperties}).
     */
    private function publishTheTag(PropFindResult $result): void
    {
        if (!$result->wasNamed(self::SCHEDULE_TAG)) {
            return;
        }

        $tag = $this->tagAt($result->path());

        if ($tag !== null) {
            $result->set(self::SCHEDULE_TAG, $tag);
        }
    }

    /**
     * Those of this server's limits, and no others.
     *
     * **Each only to a client that named it.** RFC 4791 §5.2.5 to §5.2.9 each
     * close with "SHOULD NOT be returned by a PROPFIND DAV:allprop request",
     * and borrowing a property onto another collection borrows that sentence
     * with it: they are limits, uninteresting in bulk.
     * {@see PropFindResult::wasNamed()} is what keeps that, and counts a
     * `DAV:include` as naming one.
     *
     * @param list<string> $names
     */
    private function publishTheLimits(PropFindResult $result, array $names): void
    {
        $values = [
            Limits::MAX_RESOURCE_SIZE => (string) $this->limits->maxResourceSize(),
            Limits::MAX_INSTANCES => (string) $this->limits->maxInstances(),
            Limits::MAX_ATTENDEES => (string) $this->limits->maxAttendees(),
            Limits::MIN_DATE_TIME => $this->limits->earliest(),
            Limits::MAX_DATE_TIME => $this->limits->latest(),
        ];

        foreach ($values as $name => $value) {
            if (in_array($name, $names, true) && $result->wasNamed($name)) {
                $result->set($name, $value);
            }
        }
    }

    /**
     * §2.1.1 and §2.2.1, where the principal has such a collection.
     *
     * **Asked for by name only**, both sections' PROPFIND behaviour being
     * "This property SHOULD NOT be returned by a PROPFIND DAV:allprop
     * request" — the same sentence {@see PropFindResult::wasNamed()} exists
     * for, and the thing that keeps the home from being listed on every
     * request.
     *
     * The collection is named with its trailing slash, which RFC 4918 §5.2
     * asks for wherever a server produces the URL of a collection.
     */
    private function nameTheCollection(
        PropFindResult $result,
        Principal $node,
        string $property,
        string $kind,
    ): void {
        if (!$result->wasNamed($property)) {
            return;
        }

        $where = $this->find($kind, $result->path(), $node);

        if ($where === null) {
            return;
        }

        $url = new Element($property);
        $href = new Element(self::HREF);

        $href->appendText($this->server->href($where) . '/');
        $url->append($href);

        $result->set($property, $url);
    }

    /**
     * The path of the collection of this kind in the principal's calendar
     * home, or null where there is none.
     *
     * Each home is asked in the order the property names them, and the first
     * such collection is the answer: RFC 4791 §6.2.1 allows more than one home
     * — "There can be multiple" — while §2.1.1 and §2.2.1 each hold a single
     * `DAV:href`, so the question is which one, and the first is the only
     * answer this server can give without a rule the memo does not state.
     */
    private function find(string $kind, string $principal, Principal $node): ?string
    {
        return $this->collectionsOf($kind, $principal, $node)[0][0] ?? null;
    }

    /**
     * Every collection of this kind in the principal's calendar homes, with
     * its path, in the order the homes name them.
     *
     * One walk for three questions: §2.1.1's Outbox, §2.2.1's Inbox, and
     * §4.3's calendars. The first two want the first of them and the third
     * wants all — §4.1 looking for a resource "belonging to the 'Attendee'"
     * wherever it is — so the walk answers in full and
     * {@see self::find()} takes the first.
     *
     * **A collection, and not merely something that says it is one.** §2.1,
     * §2.2 and RFC 4791 §4.2 each call these collections, so a store that
     * publishes one of their resource types on anything else has published
     * nothing this server can use: nowhere to deliver to, and nothing to list.
     *
     * The nodes come back with the paths, because every caller needs both and
     * fetching the node again from a path is a second lookup that can disagree
     * with the first.
     *
     * @return list<array{string, ICollection}>
     */
    private function collectionsOf(string $kind, string $principal, Principal $node): array
    {
        $homes = Answers::about(
            $this->server->events(),
            $principal,
            $node,
            PropFindForm::Named,
            [self::CALENDAR_HOME_SET],
        )->byStatus()[200][self::CALENDAR_HOME_SET] ?? null;

        $found = [];

        foreach (self::hrefsIn($homes) as $home) {
            $found = [...$found, ...$this->theOnesIn($kind, $home)];
        }

        return $found;
    }

    /**
     * Every `DAV:href` such a property holds, in order.
     *
     * Three properties are read this way — §2.4.1's addresses, RFC 4791
     * §6.2.1's calendar homes and `DAV:owner` — and all three hold hrefs and
     * nothing else. **What is in them is read rather than assumed**, because
     * whatever answered is another plugin or a store: an element of some other
     * name is not an href, and one that arrives pretty-printed carries its own
     * indentation.
     *
     * @return list<string>
     */
    private static function hrefsIn(mixed $property): array
    {
        if (!$property instanceof Element) {
            return [];
        }

        $hrefs = [];

        foreach ($property->children() as $child) {
            if ($child->name() === self::HREF) {
                $hrefs[] = trim($child->text());
            }
        }

        return $hrefs;
    }

    /**
     * The children of this home whose resource type carries that kind.
     *
     * @return list<array{string, ICollection}>
     */
    private function theOnesIn(string $kind, string $home): array
    {
        $path = $this->pathOf($home);

        if ($path === null || !$this->server->tree()->exists($path)) {
            return [];
        }

        $node = $this->server->tree()->node($path);

        if (!$node instanceof ICollection) {
            return [];
        }

        $found = [];

        foreach ($node->children() as $child) {
            if ($child instanceof ICollection && self::isOfKind($child, $kind)) {
                $found[] = [Path::join($path, $child->name()), $child];
            }
        }

        return $found;
    }

    /**
     * §2: a client may not delete either collection.
     *
     * > It is the server's responsibility to create these collection
     * > resources, and clients have no way to create or delete them.
     *
     * **A user who may empty their own calendar home would otherwise be able
     * to take their own Inbox away** and stop every invitation ever sent to
     * them, with one request and no way back. Creating one needs no guard:
     * nothing registers these resource types with
     * {@see \DavServices\Dav\Method\MkCol}, which refuses an unknown one by
     * name.
     *
     * This is a client's `DELETE` and not an application's `delete()`: a
     * deployment that takes a user away takes their collections with them, and
     * {@see Inbox::delete()} passes that straight to the store.
     *
     * @throws Forbidden If the path holds an Inbox or an Outbox
     */
    private function guardTheCollections(BeforeUnbind $event): void
    {
        $node = $this->server->tree()->node($event->path());

        foreach ([Inbox::INBOX, Outbox::OUTBOX] as $kind) {
            if (self::isOfKind($node, $kind)) {
                throw new Forbidden(
                    'RFC 6638 §2: a scheduling collection is the server to create and nobody to delete.',
                );
            }
        }

        $this->guardTheDefaultCalendar($event->path(), $node);
    }

    /**
     * §4.3's MUST on a value a client sends, with §4.3.1.2's name for the
     * refusal.
     *
     * > Servers **MAY** allow clients to change the default calendar
     * > collection by changing the value of the
     * > CALDAV:schedule-default-calendar-URL WebDAV property on the scheduling
     * > Inbox collection. However, the server **MUST** ensure that any new
     * > value for that property refers to a valid calendar collection
     * > belonging to the owner of the scheduling Inbox collection.
     *
     * **The MAY is a deployment's to answer and the MUST is this library's.**
     * Whether a client may choose at all is said elsewhere — a deployment that
     * says no hands the name to {@see DeadProperties}, which refuses it with
     * RFC 4918 §16's `DAV:cannot-modify-protected-property`, exactly as
     * §4.3.1.2's own note describes. What is left here is the one thing a
     * deployment cannot answer for itself: whether the value is any good.
     *
     * **One question answers the whole sentence**: is this one of the owner's
     * calendars? Nothing there, no calendar there, somebody else's calendar,
     * no `DAV:href` at all, another server's URL — each of them fails it, and
     * none of them needs a rule of its own.
     *
     * **It is the same question {@see self::whereANewOneGoes()} asks**, which
     * is what keeps the two halves of §4.3 from disagreeing: a value accepted
     * here is one the delivery will honour. Were this guard the more generous
     * of the two, the server would have "ensured" a value it then passes over.
     *
     * **A removal is §4.3.1.1's question, not this one** — "attempted to
     * remove the CALDAV:schedule-default-calendar-URL property on the
     * scheduling Inbox collection on a server that doesn't allow such
     * operations" — so it goes by untouched here.
     */
    private function guardTheDefaultCalendarURL(PropertiesChanging $event): void
    {
        $result = $event->result();
        $mutations = $result->mutations();

        if (!array_key_exists(self::DEFAULT_CALENDAR, $mutations)) {
            return;
        }

        $wanted = $mutations[self::DEFAULT_CALENDAR];

        if ($wanted === null || $this->isACalendarOfTheOwner($result->path(), $event->node(), $wanted)) {
            return;
        }

        $result->set(self::DEFAULT_CALENDAR, 403, self::VALID_DEFAULT_CALENDAR);
    }

    /**
     * Whether that value names one of the calendars of whoever owns this node.
     *
     * **Whose calendars those are is the calendar home set's answer**, and
     * that is a decision at the wording. RFC 4791 §6.2.1 defines the property
     * as naming "the URL of any WebDAV collections that contain calendar
     * collections **owned by** the associated principal resource", so a
     * deployment that answers a home set has already said where the owner's
     * calendars are. A calendar that `DAV:owner` calls theirs while no home
     * set of theirs holds it is a deployment contradicting itself, and
     * {@see self::whereANewOneGoes()} passes such a default over.
     *
     * **And where no owner is answered, nothing is valid.** A server that
     * cannot tell whose Inbox this is cannot ensure what §4.3 tells it to, and
     * writing the value would promise a client a default that can never take
     * effect.
     */
    private function isACalendarOfTheOwner(string $path, INode $node, Element|string $wanted): bool
    {
        $href = self::hrefsIn($wanted)[0] ?? null;
        $owner = $this->ownerAt($path, $node);

        if ($href === null || $owner === null) {
            return false;
        }

        [$principal, $who] = $owner;

        // **An href this server cannot resolve matches no calendar of
        // theirs**, which is the answer without a guard of its own: a path is
        // what the comparison below has on the other side, and null is not
        // one. The same reading {@see self::whereANewOneGoes()} makes.
        $named = $this->pathOf($href);

        foreach ($this->collectionsOf(Calendar::CALENDAR, $principal, $who) as [$calendar]) {
            if ($calendar === $named) {
                return true;
            }
        }

        return false;
    }

    /**
     * §4.3: "Servers MUST reject any attempt to delete the default calendar
     * collection."
     *
     * **Without this a calendar user could take away the collection every
     * invitation to them is filed in**, with one request and no way back — and
     * §4.3's other MUST would then refuse every delivery to them, because "a
     * calendar user that is an 'Attendee' in a scheduling operation MUST have
     * at least one valid calendar collection available".
     *
     * §4.3.1.1 is the code to say it with, and it is worth more than the
     * `403`: "The client attempted to delete the calendar collection currently
     * referenced by the CALDAV:schedule-default-calendar-URL property."
     *
     * The guard asks §9.2's property on the Inbox of whoever owns the
     * calendar, so a deployment that keeps no default calendar — which §9.2
     * allows, the property being "MAY be defined" — has nothing refused.
     *
     * @throws Forbidden If the path holds somebody's default calendar
     */
    private function guardTheDefaultCalendar(string $path, INode $node): void
    {
        if (!$node instanceof Calendar) {
            return;
        }

        $owner = $this->ownerAt($path, $node);

        if ($owner === null) {
            return;
        }

        [$principal, $who] = $owner;
        $inbox = $this->find(Inbox::INBOX, $principal, $who);

        if ($inbox === null || $this->defaultCalendarAt($inbox, $who) !== $path) {
            return;
        }

        throw new Forbidden(
            'RFC 6638 §4.3: the default calendar collection is not to be deleted: '
                . 'the CALDAV:default-calendar-needed precondition of §4.3.1.1.',
            self::DEFAULT_CALENDAR_NEEDED,
        );
    }

    /**
     * Whether this node says it is of that kind.
     */
    private static function isOfKind(INode $node, string $kind): bool
    {
        return $node instanceof IResourceType && in_array($kind, $node->resourceTypes(), true);
    }
}
