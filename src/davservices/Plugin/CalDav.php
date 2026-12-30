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

use DavServices\Acl\Principal;
use DavServices\Backend\ICalendarUserBackend;
use DavServices\CalDav\Calendar;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Limits;
use DavServices\CalDav\Report\CalendarMultiGet;
use DavServices\CalDav\Report\CalendarQuery;
use DavServices\CalDav\Report\FreeBusyQuery;
use DavServices\CalDav\TimeZone;
use DavServices\Dav\Collation\Collations;
use DavServices\Dav\Event\AfterMethod;
use DavServices\Dav\Event\BeforeCopy;
use DavServices\Dav\Event\BeforeCreateCollection;
use DavServices\Dav\Event\BeforeCreateFile;
use DavServices\Dav\Event\BeforeMove;
use DavServices\Dav\Event\BeforeWriteContent;
use DavServices\Dav\Event\CollectionPropertiesChanging;
use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\INode;
use DavServices\Dav\IProperties;
use DavServices\Dav\Method\Report;
use DavServices\Dav\PropFindResult;
use DavServices\Dav\Server;
use DavServices\Exception\Forbidden;
use DavServices\Exception\NotFound;
use DavServices\Exception\PayloadTooLarge;
use DavServices\Exception\UnsupportedMediaType;
use DavServices\Uri\Path;
use DavServices\VObject\Component;
use DavServices\Xml\Element;

/**
 * What a client is told about calendars, and the rules §4.2 and §5.3.2.1 cannot
 * leave to a node (RFC 4791).
 *
 * Switched on in one line, like everything else here:
 *
 *     (new CalDav($server, 'calendars'))->register();
 *
 * ## The one rule about where a calendar may be
 *
 * §4.2 puts two restrictions on what a calendar may contain, and the second is
 * the one with teeth:
 *
 * - (a) "Calendar collections MUST only contain calendar object resources and
 *   collections that are **not** calendar collections";
 * - (b) "Collections contained in calendar collections MUST NOT contain
 *   calendar collections **at any depth**."
 *
 * So a plain collection inside a calendar is allowed — the memo says so in as
 * many words — and what is forbidden is a calendar, anywhere below one. That
 * is a question about where a path lies, and a node knows its name and nothing
 * about where it hangs: {@see Calendar} does the half it can see by not being
 * an {@see \DavServices\Dav\IExtendedCollection}, and this answers the other
 * half on both seams a calendar can arrive through — being made, and being
 * moved or copied in. Without the second the rule would be a formality: a
 * client would make the calendar beside and move it in.
 *
 * ## The one header a method owes on every answer
 *
 * §5.3.1 ends the marshalling of `MKCALENDAR` with "The response MUST include
 * a Cache-Control:no-cache header", and the sentence before it is the one that
 * says "for a successful request". {@see \DavServices\CalDav\Method\MkCalendar}
 * carries it on the two answers it builds; every refusal is built from
 * something raised, so the only place all of them pass is the seam after the
 * method — which is here. {@see self::sayTheAnswerIsNotToBeCached()} has the
 * reading, and why a `501` is told the same thing.
 *
 * ## The properties, and why a plugin answers them
 *
 * **Seven are limits the server sets** rather than data a store holds —
 * §5.2.3 to §5.2.9 — and each says of itself "If defined, it MUST be
 * protected", which is why they are answered here and refused on a
 * `PROPPATCH`. R-CAL-08 makes every value configurable through
 * {@see Limits}, and R-CAL-09 has each one refuse with its own precondition
 * rather than fail: §5.2.5 to §5.2.9 each say "MUST result in an error, with
 * the CALDAV:… precondition (Section 5.3.2.1) being violated".
 *
 * **`CALDAV:supported-calendar-component-set` is the one a calendar may answer
 * for itself.** §5.2.3: "clients can initialize the value of this property
 * when creating a new calendar collection with MKCALENDAR" — so where the
 * collection keeps a value, that value is the answer, and the server's default
 * only fills in for a calendar that never narrowed it. A plugin that answered
 * its own regardless would make the initialisation pointless.
 *
 * **Two are about where something is.** `CALDAV:calendar-home-set` (§6.2.1)
 * and `CALDAV:calendar-user-address-set` (RFC 6638 §2.4.1) hang on a
 * principal, and a node knows its name and nothing about where it hangs — the
 * same reason {@see Principals} exists.
 *
 * ## Three properties this deliberately does not answer
 *
 * **`CALDAV:calendar-description`** (§5.2.1) carries "a description of the
 * calendar collection that is suitable for presentation to a user", and
 * **`CALDAV:calendar-timezone`** (§5.2.2) is set by a client through
 * `MKCALENDAR` or a `PROPPATCH`. Both are values somebody writes, so a plugin
 * that answered them would make them unwritable. They are stored — by the
 * backend through `IProperties`, or by {@see DeadProperties}.
 *
 * **`calendar-color` and `calendar-order`** (R-CAL-03) are the same kind of
 * thing from outside the RFCs: CalendarServer's
 * `{http://calendarserver.org/ns/}calendar-color` and `…}calendar-order`, and
 * iCal's `{http://apple.com/ns/ical/}calendar-order`, hold a colour somebody
 * picked and a position somebody dragged a calendar to. No memo defines them
 * and a server has nothing of its own to say about either, so supporting them
 * is storing them and handing them back — which is what this plugin leaving
 * them alone achieves.
 *
 * ## And one it answers now that a report does text matching
 *
 * **`CALDAV:supported-collation-set`** (§7.5.1) was deliberately absent while
 * no report of this server matched text, and the sentence that excused it is
 * the one that now owes it: "This property MUST be defined on any resource
 * that supports a report that does text matching." `calendar-query` carries
 * `CALDAV:text-match` ({@see \DavServices\CalDav\Filter\TextMatch}), so a
 * calendar owes the list — and §7.5 gives the list teeth: "Clients MUST only
 * use collations from the list advertised by the server", and one the server
 * has not got draws a `CALDAV:supported-collation` precondition. It is read
 * from {@see Collations} rather than written out a second time, so what is
 * advertised and what is honoured cannot drift apart.
 *
 * ## And the compliance class, announced since 29.12.2026
 *
 * §5.1 makes `calendar-access` a promise that "the server supports all MUST
 * level requirements specified in this document". **All three of this memo's
 * reports are answered** — "Support for the CALDAV:calendar-query REPORT is
 * REQUIRED" (§7.8), and §7.9 and §7.10 say the same of `calendar-multiget`
 * and `free-busy-query`.
 *
 * **§6.1.1 is kept since 25.12.2026**: {@see self::FREE_BUSY} now controls
 * "which calendar collections, regular collections, and calendar object
 * resources are examined when a CALDAV:free-busy-query REPORT request is
 * processed". The report is registered with it twice over — once so that
 * {@see Acl} lets a holder past the method guard at all (Appendix A: "REPORT
 * | DAV:read or CALDAV:read-free-busy"), and once so that the walk over the
 * members is asked for it rather than for `DAV:read`.
 *
 * **The field was withheld until the audit its second sentence asks for was
 * taken.** On `ed06986` the memo's own text carries **173 sentences with a
 * MUST-level key word over 54 sections**, every one of those sections has a
 * row in `docs/rfc-compliance.md`, and all of them stand on ✔ but §5.1 itself
 * and four whose duty somebody else carries: §1.1 (RFC 2119's key words),
 * §3.1 and §8.6 (sentences to clients) and §5.3 (prose pointing at its own
 * subsections). 📌 **Announcing it for the MUSTs that are kept stayed
 * rejected to the end** — a client that reads the field stops asking, so a
 * field that means "most of it" means nothing, and what went out is the field
 * with the audit behind it. One of those rows was ✔ over a narrower
 * question than its own text: §5.3.2.1 asked every part of a submitted
 * object but the value of a `RRULE`, so the field waited for the commit that
 * closed that hole rather than going out on the tree the audit was read from.
 *
 * 📌 **The transport is the deployment's.** §2's seven MUSTs include "MUST
 * support transport over TLS", which no library is in a position to keep or
 * break: this one is handed a request and hands back an answer. The same
 * reading already carries RFC 6352 §3's secure transport and the `addressbook`
 * field {@see CardDav} announces, so this one goes out on that ground rather
 * than on a new one.
 */
final class CalDav
{
    private const NS = 'urn:ietf:params:xml:ns:caldav';

    /**
     * The one privilege this memo adds (§6.1.1).
     *
     *     <!ELEMENT read-free-busy EMPTY>
     *
     * > The CALDAV:read-free-busy privilege controls which calendar
     * > collections, regular collections, and calendar object resources are
     * > examined when a CALDAV:free-busy-query REPORT request is processed.
     *
     * It hangs under `DAV:read`, and {@see \DavServices\Acl\Privilege}
     * cannot name it: access control is the layer below this one, so the
     * tree is grown from outside instead. **Which is also why the report is
     * handed this name as a value** rather than reaching for it: see
     * {@see self::register()}.
     *
     *     $tree = Privilege::standard()->with('{DAV:}read', new Privilege(
     *         CalDav::FREE_BUSY,
     *         'see when this calendar is busy, without seeing what is in it',
     *     ));
     *
     * **And it controls that examination since 25.12.2026.**
     * {@see \DavServices\CalDav\Report\FreeBusyQuery} is handed it, and
     * {@see \DavServices\Dav\Event\ListingMembers::reachedBy()} is the seam
     * that carries it to whoever decides which members may be named.
     */
    public const FREE_BUSY = '{' . self::NS . '}read-free-busy';

    /**
     * The compliance class of §5.1, and everything the word promises.
     *
     * > A value of "calendar-access" in the DAV response header MUST indicate
     * > that the server supports all MUST level requirements specified in this
     * > document.
     *
     * What stands behind it is the audit this class's own prose records, and
     * `docs/rfc-compliance.md` is where it is kept up: a row of this memo that
     * went back to ⚠ would make the field a false statement, so the field and
     * that table are one claim in two places.
     */
    public const COMPLIANCE = 'calendar-access';

    /**
     * The method §5.3.1 defines, spelled as a client has to spell it: RFC 9110
     * §9.1 makes the token case-sensitive, and this is the token
     * {@see Server} dispatches on.
     */
    private const MKCALENDAR = 'MKCALENDAR';

    /**
     * The precondition §5.3.1 defines for a calendar that would go where one
     * may not.
     */
    private const LOCATION_OK = '{' . self::NS . '}calendar-collection-location-ok';

    /**
     * §5.3.2.1: the body is valid data for its media type. §5.2.10 gives the
     * same condition a second job — the time zone a `PROPPATCH` sets "MUST be
     * a valid iCalendar object containing a single valid VTIMEZONE component".
     */
    private const VALID_CALENDAR_DATA = TimeZone::VALID;

    /**
     * RFC 4918 §9.2, for a `PROPPATCH` that goes for one of the eight: "If
     * returning this error, the server SHOULD use the precondition code
     * 'cannot-modify-protected-property' inside the response body."
     */
    private const CANNOT_MODIFY_PROTECTED = '{DAV:}cannot-modify-protected-property';

    /**
     * §5.3.2.1, for the rule §4.1 states: a `UID` "MUST be unique in the scope
     * of the calendar collection in which they are stored".
     */
    private const NO_UID_CONFLICT = '{' . self::NS . '}no-uid-conflict';

    private const COMPONENT_SET = '{' . self::NS . '}supported-calendar-component-set';

    private const COMP = '{' . self::NS . '}comp';

    private const CALENDAR_DATA = '{' . self::NS . '}calendar-data';

    private const TIMEZONE = '{' . self::NS . '}calendar-timezone';

    private const HOME_SET = '{' . self::NS . '}calendar-home-set';

    private const USER_ADDRESSES = '{' . self::NS . '}calendar-user-address-set';

    /** §9.5's element, and the name §7.8's report answers to. */
    private const QUERY = '{' . self::NS . '}calendar-query';

    /** §9.10's element, and the name §7.9's report answers to. */
    private const MULTIGET = '{' . self::NS . '}calendar-multiget';

    /** §7.10's report, which §9.11 defines as `(time-range)`. */
    private const FREE_BUSY_QUERY = '{' . self::NS . '}free-busy-query';

    private const COLLATION_SET = '{' . self::NS . '}supported-collation-set';

    private const COLLATION = '{' . self::NS . '}supported-collation';

    /**
     * The properties §5.2.3 to §5.2.9 and §7.5.1 each call protected, in the
     * order the memo defines them.
     *
     * @var list<string>
     */
    private const PROTECTED = [
        self::COMPONENT_SET,
        Limits::SUPPORTED_DATA,
        Limits::MAX_RESOURCE_SIZE,
        Limits::MIN_DATE_TIME,
        Limits::MAX_DATE_TIME,
        Limits::MAX_INSTANCES,
        Limits::MAX_ATTENDEES,
        self::COLLATION_SET,
    ];

    private readonly Limits $limits;


    /**
     * @param string $calendarsAt Where the calendar homes are mounted, as a
     *                            path inside the tree; nothing in this library
     *                            assumes one, which is why it is said here. A
     *                            principal's home set is that path with the
     *                            principal's name under it
     * @param Limits|null $limits What this server will keep (§5.2.3 to §5.2.9).
     *                            R-CAL-08 makes every value configurable and
     *                            the ones {@see Limits} names the defaults
     * @param ICalendarUserBackend|null $calendarUsers Which calendar
     *                                                 addresses belong to whom (RFC 6638 §2.4.1).
     *                                                 **Nothing is the right answer where there is
     *                                                 nothing**: §2.4.1 reads an absent property as
     *                                                 "the associated calendar user is not enabled
     *                                                 for scheduling on the server", which is true
     *                                                 of a server that does no scheduling
     */
    public function __construct(
        private readonly Server $server,
        private readonly string $calendarsAt = 'calendars',
        ?Limits $limits = null,
        private readonly ?ICalendarUserBackend $calendarUsers = null,
    ) {
        $this->limits = $limits ?? new Limits();
    }

    /**
     * Switches the rules on, at every seam they are about.
     *
     * @param Report $report The `REPORT` method, which this plugin owes a
     *                       `calendar-query` (§7.8) and a `calendar-multiget`
     *                       (§7.9). It is asked for rather than optional for
     *                       the reason {@see answerTheReportsItOwes()} gives
     */
    public function register(Report $report): void
    {
        $events = $this->server->events();

        $events->on(AfterMethod::class, $this->sayTheAnswerIsNotToBeCached(...));
        $events->on(OptionsRequested::class, $this->announce(...));
        $events->on(PropertiesRequested::class, $this->describe(...));
        $events->on(PropertiesChanging::class, $this->guardChangingProperties(...));
        $events->on(BeforeCreateCollection::class, $this->refuseNesting(...));
        $events->on(CollectionPropertiesChanging::class, $this->guardMakingACalendar(...));
        $events->on(BeforeCopy::class, $this->refuseABadDestination(...));
        $events->on(BeforeMove::class, $this->refuseABadDestination(...));
        $events->on(BeforeCreateFile::class, $this->validateTheObject(...));
        $events->on(BeforeWriteContent::class, $this->validateTheObject(...));

        $this->answerTheReportsItOwes($report);
    }

    /**
     * Names §5.1's field, on every resource of a server with this plugin.
     *
     * 📌 **The sentence is a floor and not a ceiling.** It asks for the field
     * "on any resource that supports any calendar properties, reports, method,
     * or privilege", and a server with CalDAV switched on answers the three
     * reports of §7 and the `MKCALENDAR` method of §5.3.1 wherever a
     * collection may be made. §5.1.1's own example asks `OPTIONS` of a
     * calendar **home** rather than of a calendar, so even the memo's example
     * names a resource that is no calendar collection — and
     * {@see \DavServices\Dav\Event\OptionsRequested} carries the other half
     * of the reading: a class named by a plugin that is registered is a
     * promise the server can keep.
     */
    public function announce(OptionsRequested $event): void
    {
        $event->addCompliance(self::COMPLIANCE);
    }

    /**
     * The reports this memo makes REQUIRED, as far as they exist.
     *
     * **This is why `register()` asks for the `REPORT` method** rather than
     * leaving the lines to an application: §7.8 says "Support for the
     * CALDAV:calendar-query REPORT is REQUIRED" and §7.9 says the same of the
     * multiget, and a CalDAV server that did not answer the report every
     * client reads a month with — or the one it stays in step with — would not
     * be one. An application left to remember the lines would sooner or later
     * ship without one.
     *
     * **It is handed the limits this plugin publishes.** §5.2.6 and §5.2.7
     * define the two properties, and §7.8 makes the same two values
     * preconditions of the report "on the calendar collections being targeted
     * by the REPORT request" — so they travel from here rather than being
     * written out again where they could drift from what a client was told.
     *
     * **The third answers with iCalendar rather than a multistatus**, which
     * is §7.10's own doing: "The response body for a successful request MUST
     * be an iCalendar object that contains exactly one VFREEBUSY component."
     * It is wired here all the same, because the sentence that matters is the
     * same one — "Support for the CALDAV:free-busy-query REPORT is REQUIRED".
     */
    private function answerTheReportsItOwes(Report $report): void
    {
        $report->on(self::QUERY, (new CalendarQuery($this->server, $this->limits))(...));
        $report->on(self::MULTIGET, (new CalendarMultiGet($this->server, $this->limits))(...));
        // **And this is the one report §6.1.1's privilege reaches**, which
        // the method's registry is told here: RFC 4791 Appendix A, marked
        // Normative, pairs `REPORT` with "DAV:read or CALDAV:read-free-busy",
        // and §6.1.1's closing paragraph names the operations the privilege
        // does *not* reach — "GET, HEAD, OPTIONS, and PROPFIND" — with this
        // method deliberately absent from the list.
        $report->on(
            self::FREE_BUSY_QUERY,
            (new FreeBusyQuery($this->server, $this->limits, reachedBy: self::FREE_BUSY))(...),
            self::FREE_BUSY,
        );
    }

    /**
     * §5.3.1's last sentence of marshalling: "The response MUST include a
     * Cache-Control:no-cache header."
     *
     * **It says "the response", and the sentence before it says "for a
     * successful request".** That is the whole argument for holding every
     * answer to a `MKCALENDAR` to it, refusals included — an editor who spends
     * those words on one sentence and drops them from the next has said
     * something by dropping them. Three sentences above, the same block of
     * marshalling speaks of "a proper error result", so it is no block about
     * success; §5.3.1.1 settles what the phrase covers by opening its list of
     * `201`, `207`, `403`, `409`, `415` and `507` with "examples of response
     * codes one would expect to get in a response to a MKCALENDAR request";
     * and the editor of this memo puts the header on a refusal elsewhere —
     * RFC 5689 §3.5, the unsuccessful extended `MKCOL`, answers "HTTP/1.1 403
     * Forbidden" with "Cache-Control: no-cache". Where these memos mean a duty
     * only on success they say so: RFC 4918 §9.10.1 has "When a new lock is
     * created, the LOCK response: […] MUST include the Lock-Token response
     * header", and §9.10.2 names the refresh separately.
     *
     * **And the refusals are the ones a cache would keep.** RFC 9110 §15.5.6:
     * "A 405 response is heuristically cacheable; i.e., unless otherwise
     * indicated by the method definition or explicit cache controls" — §5.3.1
     * is that method definition and `no-cache` that explicit control. The
     * `405` of this method is `DAV:resource-must-be-null`, so a cache keeping
     * it would go on refusing the calendar after the client had cleared the
     * path; RFC 9111 §3 stores a response where "the request method is
     * understood by the cache", which is what a DAV-aware intermediary is
     * for.
     *
     * **Why here and not in the method.**
     * {@see \DavServices\CalDav\Method\MkCalendar} carries the header on the
     * two answers it builds itself, and builds none of the others: the answer
     * to a refusal is built by {@see Server}, above the method where the
     * access control refuses, below it where the tree or the store does, and
     * without the method at all where an application never wired it. The seam
     * after the method is the only place every one of them passes.
     *
     * **A server that has not got the method is told the same thing**, because
     * the `501` is an answer RFC 9110 §15.6.2 also calls heuristically
     * cacheable, and §5.3.1 makes support only RECOMMENDED — a cache may not
     * answer for a server that is given the method tomorrow. The token is read
     * as it arrived, which is how this server dispatches and what RFC 9110
     * §9.1 asks for: "The method token is case-sensitive because it might be
     * used as a gateway to object-based systems with case-sensitive method
     * names."
     *
     * **Private, where this plugin's other listeners are public**, because
     * nothing outside calls this one: the others answer or guard a question an
     * application can also ask directly, and a header a memo puts on one
     * method's answers is this plugin's own business. `register()` reaches it
     * as a first-class callable, which needs no visibility at all.
     */
    private function sayTheAnswerIsNotToBeCached(AfterMethod $event): void
    {
        if ($event->request()->method() !== self::MKCALENDAR) {
            return;
        }

        $event->answerWith($event->response()->withHeader('Cache-Control', 'no-cache'));
    }

    /**
     * Answers whichever of the nine properties was asked for.
     */
    public function describe(PropertiesRequested $event): void
    {
        $node = $event->node();
        $result = $event->result();

        if ($node instanceof Calendar) {
            $this->describeTheCalendar($result, $node);
        }

        if ($node instanceof Principal) {
            $this->describeThePrincipal($result, $node);
        }
    }

    /**
     * §5.2.3 to §5.2.9: "If defined, it MUST be protected."
     *
     * A protected property is one a `PROPPATCH` cannot change, and since this
     * plugin is what answers them it is this plugin that has to refuse —
     * RFC 4918 §15 makes `403` the answer.
     *
     * **And a time zone a `PROPPATCH` brings is held to the rule a
     * `MKCALENDAR` is held to**, because §5.2.2 lets a client set it either
     * way and the value it may hold is the same either way. A server that
     * checked only the first would let a client store at the second attempt
     * exactly what it refused at the first.
     */
    public function guardChangingProperties(PropertiesChanging $event): void
    {
        $result = $event->result();

        foreach ($result->mutations() as $name => $value) {
            if (in_array($name, self::PROTECTED, true)) {
                $result->set($name, 403, self::CANNOT_MODIFY_PROTECTED);

                continue;
            }

            // Removing it is not setting it to nonsense: §5.2.2 has it that
            // "in the absence of this property, the server MAY rely on the
            // time zone of their choice", so taking it away is a thing a
            // client may do.
            if ($name !== self::TIMEZONE || $value === null) {
                continue;
            }

            if (TimeZone::in($value instanceof Element ? $value->text() : $value) === null) {
                $result->set($name, 409, self::VALID_CALENDAR_DATA);
            }
        }
    }

    /**
     * §5.3.1's time zone precondition, for a calendar made by an extended
     * `MKCOL` instead of by `MKCALENDAR`.

     * **RFC 5689 §4 is why this exists at all**: "If a server supports this
     * extension and the other extension listed, then the server MUST support
     * use of the extended MKCOL method to achieve the same result as the MKxxx
     * method of the other extension", and §4.1 names this memo's `MKCALENDAR`
     * as the one other extension it lists. Measured on 30.12.2026: a
     * `CALDAV:calendar-timezone` of `Europe/Berlin` was refused `403` with
     * `CALDAV:valid-calendar-data` by `MKCALENDAR` and **taken with a `201` by
     * the extended `MKCOL`**, which then handed it to the store. That is not
     * the same result.
     *
     * **The rule itself is nowhere near here.** What counts as a time zone is
     * {@see TimeZone}'s answer, and all three ways in ask it: `MKCALENDAR`
     * through its own precondition, a `PROPPATCH` through
     * {@see self::guardChangingProperties()}, and this. What differs is only
     * the shape each memo wants the answer in — RFC 4791 §5.3.1.1's `207` for
     * one, RFC 5689 §3.5's `DAV:mkcol-response` for the other.
     *
     * **Only on a calendar**, because §5.2.2 says what the property is for:
     * "Specifies a time zone on a calendar collection." On anything else the
     * name is a dead property, and RFC 4918 §15 has the server "merely record
     * the value of the property verbatim" — judging it there would be this
     * plugin deciding what a name means outside the collections it speaks for.
     *
     * **And removing it is not setting it to nonsense**: §5.2.2 has it that
     * "in the absence of this property, the server MAY rely on the time zone
     * of their choice", so a request that carries none asks for nothing this
     * can refuse.
     */
    public function guardMakingACalendar(CollectionPropertiesChanging $event): void
    {
        if (!in_array(Calendar::CALENDAR, $event->resourceTypes(), true)) {
            return;
        }

        $result = $event->result();
        $zone = $result->mutations()[self::TIMEZONE] ?? null;

        if ($zone === null) {
            return;
        }

        if (TimeZone::in($zone instanceof Element ? $zone->text() : $zone) === null) {
            $result->set(self::TIMEZONE, 409, self::VALID_CALENDAR_DATA);
        }
    }

    /**
     * §4.2(b), for a calendar being made.
     *
     * **It looks at what is being made as well as at where**, because §4.2(a)
     * allows a plain collection inside a calendar: refusing every creation
     * below one would be stricter than the specification this cites.
     *
     * @throws Forbidden If a calendar would end up below a calendar
     */
    public function refuseNesting(BeforeCreateCollection $event): void
    {
        if (!in_array(Calendar::CALENDAR, $event->resourceTypes(), true)) {
            return;
        }

        if (!$this->isBelowACalendar($event->path())) {
            return;
        }

        throw new Forbidden(
            sprintf('No calendar may be made below the calendar above "%s" (RFC 4791 §4.2).', $event->path()),
            self::LOCATION_OK,
        );
    }

    /**
     * §4.2(b) and §5.3.2.1, for whatever is being moved or copied in.
     *
     * Two rules meet here, and they are about different things: a
     * **collection** may not carry a calendar into a calendar (§4.2(b)), and a
     * **calendar object** going into a calendar is held to every limit
     * (§5.3.2.1, which names `COPY` and `MOVE` beside `PUT`).
     *
     * **"At any depth" is why the first asks what the source *holds*** rather
     * than only what it is: a plain folder with a calendar inside it may not
     * come to rest in a calendar either.
     *
     * @throws Forbidden If a calendar would end up below a calendar, or an
     *                   object breaks a limit
     * @throws UnsupportedMediaType If an object is not the iCalendar version
     *                              this server keeps
     * @throws PayloadTooLarge If an object is larger than the limit
     */
    public function refuseABadDestination(BeforeCopy|BeforeMove $event): void
    {
        $moving = $this->nodeAt($event->from());

        if ($moving === null) {
            return;
        }

        if ($moving instanceof IFile) {
            // **A `MOVE` does not conflict with itself.** The object at the
            // source is on its way out, so counting it would make renaming one
            // impossible. A `COPY` leaves the source where it is, so there it
            // is a conflict like any other.
            $this->checkTheObjectGoingTo(
                $event->to(),
                self::bytesIn($moving->get()),
                $event instanceof BeforeMove ? $event->from() : null,
            );

            return;
        }

        // The walk is paid for only where it can matter: a destination that is
        // not below a calendar takes nothing with it that §4.2 forbids,
        // whatever the source holds.
        if (!$this->isBelowACalendar($event->to())) {
            return;
        }

        if (!$this->holdsACalendar($moving)) {
            return;
        }

        throw new Forbidden(
            sprintf('A calendar may not come to rest inside the calendar above "%s" (RFC 4791 §4.2).', $event->to()),
            self::LOCATION_OK,
        );
    }

    /**
     * §5.3.2.1's preconditions, for an object on its way into a calendar.
     *
     * **A file outside a calendar is nobody's business here.** The section
     * scopes itself to "a PUT operation of a calendar object resource into a
     * calendar collection" — a plain WebDAV collection takes whatever a client
     * puts in it, and a CalDAV plugin that validated everything would turn a
     * WebDAV server into a calendar store.
     *
     * @throws Forbidden If the body is no iCalendar, or breaks a limit
     * @throws UnsupportedMediaType If it is not the version this server keeps
     * @throws PayloadTooLarge If it is larger than the limit
     */
    public function validateTheObject(BeforeCreateFile|BeforeWriteContent $event): void
    {
        $this->checkTheObjectGoingTo($event->path(), self::bytesIn($event->content(), $event));
    }

    /**
     * Holds the bytes to every limit of the calendar they are going into.
     *
     * @throws Forbidden If the body is no iCalendar, or breaks a limit
     * @throws UnsupportedMediaType If it is not the version this server keeps
     * @throws PayloadTooLarge If it is larger than the limit
     */
    private function checkTheObjectGoingTo(string $path, string $bytes, ?string $leaving = null): void
    {
        $calendar = $this->calendarOver($path);

        if ($calendar === null) {
            return;
        }

        [$where, $collection] = $calendar;

        CalendarObject::mustBeWrittenInUtf8($bytes);

        $object = CalendarObject::in($bytes) ?? throw new Forbidden(
            'A calendar object holds one iCalendar object: the CALDAV:valid-calendar-data precondition of RFC 4791 §5.3.2.1.',
            self::VALID_CALENDAR_DATA,
        );

        $this->limits->mustTake($bytes, $object, $this->kindsOf($collection));

        CalendarObject::mustHoldValidData($object);

        CalendarObject::mustBeOneResource($object);

        $this->mustNotClash($object, $where, $collection, $path, $leaving);
    }

    /**
     * §4.1: a `UID` "MUST be unique in the scope of the calendar collection in
     * which they are stored".
     *
     * **One `UID` is all there is to ask about**, because
     * {@see CalendarObject::mustBeOneResource()} has just said so — and a
     * resource of nothing but time zones has none, which is why there may be
     * nothing to ask.
     *
     * @throws Forbidden If the `UID` is already in use in that calendar
     */
    private function mustNotClash(
        Component $object,
        string $where,
        ICollection $collection,
        string $path,
        ?string $leaving,
    ): void {
        $uid = CalendarObject::uidIn($object);

        if ($uid === null) {
            return;
        }

        $taken = $this->whoAlreadyHas($uid, $where, $collection, $path, $leaving);

        if ($taken === null) {
            return;
        }

        throw new Forbidden(
            sprintf(
                'The UID "%s" is already in use in this calendar (RFC 4791 §4.1): the CALDAV:no-uid-conflict precondition of §5.3.2.1.',
                $uid,
            ),
            $this->holdingHrefs(self::NO_UID_CONFLICT, [$this->server->href($taken)]),
        );
    }

    /**
     * The path of the object in that calendar already holding this `UID`, or
     * null.
     *
     * **The scope is the whole calendar**, subfolders included: §4.1 asks for
     * a `UID` unique "in the scope of the calendar collection in which they
     * are stored", and §4.2 lets a calendar hold "collections that are not
     * calendar collections" — so the walk goes down.
     *
     * **It walks the collection rather than what a client may see.** An object
     * concealed from this client still holds its `UID`; a guard that asked
     * {@see \DavServices\Dav\VisibleMembers} instead would let two people
     * create the same `UID` and leave the store with two.
     */
    private function whoAlreadyHas(
        string $uid,
        string $where,
        ICollection $collection,
        string $path,
        ?string $leaving,
    ): ?string {
        foreach ($collection->children() as $child) {
            $at = Path::join($where, $child->name());

            if ($child instanceof ICollection) {
                $found = $this->whoAlreadyHas($uid, $at, $child, $path, $leaving);

                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            // The resource being written is not its own neighbour, and neither
            // is the one a `MOVE` is emptying.
            if ($at === $path || $at === $leaving) {
                continue;
            }

            $object = CalendarObject::of($child);

            if ($object !== null && CalendarObject::uidIn($object) === $uid) {
                return $at;
            }
        }

        return null;
    }

    /**
     * The eight properties a calendar owes a client.
     *
     * **Each is answered only to a client that named it**, which every one of
     * the memos asks for in the same words: §5.2.3 to §5.2.9 and §7.5.1 each
     * close with "SHOULD NOT be returned by a PROPFIND DAV:allprop request".
     * They are limits and capabilities, uninteresting in bulk, and listing
     * them on every calendar of a response is what that line exists to
     * prevent — {@see PropFindResult::wasNamed()} is what keeps it, and counts
     * a `DAV:include` as naming one.
     */
    private function describeTheCalendar(PropFindResult $result, Calendar $node): void
    {
        if ($result->wasNamed(self::COMPONENT_SET)) {
            $result->set(self::COMPONENT_SET, self::keptBy($node, self::COMPONENT_SET) ?? $this->theComponents());
        }

        if ($result->wasNamed(Limits::SUPPORTED_DATA)) {
            $result->set(Limits::SUPPORTED_DATA, $this->theCalendarDataItKeeps());
        }

        if ($result->wasNamed(self::COLLATION_SET)) {
            $result->set(self::COLLATION_SET, $this->theCollationsItHas());
        }

        foreach ($this->theLimitsItSets() as $name => $value) {
            if ($result->wasNamed($name)) {
                $result->set($name, $value);
            }
        }
    }

    /**
     * The four numbers and two dates §5.2.5 to §5.2.9 publish.
     *
     * @return array<string, string>
     */
    private function theLimitsItSets(): array
    {
        return [
            Limits::MAX_RESOURCE_SIZE => (string) $this->limits->maxResourceSize(),
            Limits::MIN_DATE_TIME => $this->limits->earliest(),
            Limits::MAX_DATE_TIME => $this->limits->latest(),
            Limits::MAX_INSTANCES => (string) $this->limits->maxInstances(),
            Limits::MAX_ATTENDEES => (string) $this->limits->maxAttendees(),
        ];
    }

    /**
     * §5.2.3's element: one `comp` per kind, with the kind in a `name`
     * attribute.
     */
    private function theComponents(): Element
    {
        $property = new Element(self::COMPONENT_SET);

        foreach ($this->limits->kinds() as $kind) {
            $property->append(new Element(self::COMP, ['name' => $kind]));
        }

        return $property;
    }

    /**
     * §5.2.4's element, which says what silence already meant: "In the absence
     * of this property, the server MUST only accept data with the media type
     * 'text/calendar' and iCalendar version 2.0."
     */
    private function theCalendarDataItKeeps(): Element
    {
        $property = new Element(Limits::SUPPORTED_DATA);

        $property->append(new Element(
            self::CALENDAR_DATA,
            ['content-type' => Limits::MEDIA_TYPE, 'version' => Limits::VERSION],
        ));

        return $property;
    }

    /**
     * §7.5.1's element: one `supported-collation` per identifier.
     *
     * **The list is read rather than written out**, because §7.5 makes it a
     * promise with teeth: "If the client chooses a collation not supported by
     * the server, the server MUST respond with a CALDAV:supported-collation
     * precondition error response." A property naming a fourth collation would
     * owe a client a match this server cannot give, and a literal written
     * twice is how that happens.
     */
    private function theCollationsItHas(): Element
    {
        $property = new Element(self::COLLATION_SET);

        foreach (Collations::names() as $identifier) {
            $collation = new Element(self::COLLATION);

            $collation->appendText($identifier);
            $property->append($collation);
        }

        return $property;
    }

    /**
     * The two properties a principal owes a client.
     */
    private function describeThePrincipal(PropFindResult $result, Principal $node): void
    {
        if ($result->wasNamed(self::HOME_SET)) {
            $result->set(self::HOME_SET, $this->holdingHrefs(
                self::HOME_SET,
                [$this->server->href(Path::join($this->calendarsAt, $node->name())) . '/'],
            ));
        }

        if (!$result->wasNamed(self::USER_ADDRESSES)) {
            return;
        }

        // Asked only where somebody asked for the answer: the directory
        // may well be somewhere else entirely, and a `PROPFIND` for
        // `DAV:displayname` has no business costing that.
        $addresses = $this->calendarUsers?->addressesOf($node->name()) ?? [];

        if ($addresses !== []) {
            $result->set(self::USER_ADDRESSES, $this->holdingHrefs(self::USER_ADDRESSES, $addresses));
        }
    }

    /**
     * One property holding an href per URL.
     *
     * **The URLs arrive ready**, unlike {@see CardDav}'s, and that is the
     * difference between the two properties: a home set is a path inside this
     * tree, which only the server can turn into a URL, while a calendar user
     * address is "mailto:bernard@example.com" or a principal's URL — something
     * the application knows and this server has no business rewriting (RFC
     * 6638 §2.4.1).
     *
     * **A collection is named with a trailing slash**, which RFC 4918 §5.2
     * asks for: "Wherever a server produces a URL referring to a collection,
     * the server SHOULD include the trailing slash."
     *
     * @param list<string> $urls
     */
    private function holdingHrefs(string $name, array $urls): Element
    {
        $property = new Element($name);

        foreach ($urls as $url) {
            $href = new Element('{DAV:}href');

            $href->appendText($url);
            $property->append($href);
        }

        return $property;
    }

    /**
     * The kinds of component this calendar takes.
     *
     * §5.2.3 lets a client narrow them per calendar at `MKCALENDAR`, so the
     * collection's own value wins and the server's default only fills in.
     *
     * @return list<string>
     */
    private function kindsOf(Calendar $calendar): array
    {
        $kept = self::keptBy($calendar, self::COMPONENT_SET);

        if (!$kept instanceof Element) {
            return $this->limits->kinds();
        }

        $kinds = [];

        foreach ($kept->children() as $comp) {
            $name = $comp->attribute('name');

            if ($name !== null) {
                $kinds[] = strtoupper($name);
            }
        }

        return $kinds;
    }

    /**
     * What a node keeps for a property of its own, or null where it keeps
     * none.
     */
    private static function keptBy(INode $node, string $property): Element|string|null
    {
        if (!$node instanceof IProperties) {
            return null;
        }

        return $node->properties([$property])[$property] ?? null;
    }

    /**
     * The calendar a path lies in, with its own path, or null where there is
     * none above it.
     *
     * §4.2(b) forbids a calendar inside a calendar, so the first one upwards
     * is the only one there can be.
     *
     * @return array{string, Calendar}|null
     */
    private function calendarOver(string $path): ?array
    {
        [$parent] = Path::split($path);

        while ($parent !== '') {
            $node = $this->nodeAt($parent);

            if ($node instanceof Calendar) {
                return [$parent, $node];
            }

            [$parent] = Path::split($parent);
        }

        return null;
    }

    /**
     * Whether a path has a calendar anywhere above it.
     */
    private function isBelowACalendar(string $path): bool
    {
        return $this->calendarOver($path) !== null;
    }

    /**
     * Whether this node is a calendar or has one somewhere inside it.
     *
     * **The "somewhere inside" half is what makes §4.2(b) more than a
     * formality.** Without it a client would make a plain folder, make a
     * calendar in it, and move the folder into a calendar — and every rule
     * about nesting would have been kept at each step.
     */
    private function holdsACalendar(INode $node): bool
    {
        if ($node instanceof Calendar) {
            return true;
        }

        if (!$node instanceof ICollection) {
            return false;
        }

        foreach ($node->children() as $child) {
            if ($this->holdsACalendar($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The node at a path, or null where nothing is there.
     *
     * **A path that is not in the tree is no business of this plugin.** A
     * `MOVE` from a source that is not there is a `404` the method raises, and
     * a plugin that fell over looking for it would turn that into a `500`.
     */
    private function nodeAt(string $path): ?INode
    {
        try {
            return $this->server->tree()->node($path);
        } catch (NotFound) {
            return null;
        }
    }

    /**
     * Content as bytes, whichever of the two shapes it arrived in.
     *
     * **A stream that is read has to be put back.** `BeforeCreateFile` says
     * what a listener owes: "A listener that means to look at it has to put
     * back something the write can use […] reading the stream without
     * replacing it is a way to store an empty file." So where an event is
     * handed in, what was read is written back to it.
     *
     * @param resource|string $content
     */
    private static function bytesIn(mixed $content, BeforeCreateFile|BeforeWriteContent|null $event = null): string
    {
        if (is_string($content)) {
            return $content;
        }

        $bytes = (string) stream_get_contents($content);

        $event?->writeInstead($bytes);

        return $bytes;
    }
}
