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

namespace DavServices\Tests\Unit\Plugin;

use DavServices\Acl\Principal;
use DavServices\Backend\ICalendarUserBackend;
use DavServices\CalDav\Calendar;
use DavServices\CalDav\Schedule\DeliveryStatus;
use DavServices\CalDav\Schedule\Inbox;
use DavServices\CalDav\Schedule\LocalTransport;
use DavServices\CalDav\Schedule\Whereabouts;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Scheduling;
use DavServices\Tests\Unit\Backend\MemoryCalendarUserBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a guest this server cannot reach (R-CAL-37, P8-04).
 *
 * **The point of all of it is that a meeting with an outside guest still
 * works.** §1 says the memo stops at the edge of one system, and says what it
 * leaves standing at that edge:
 *
 * > This specification only addresses how scheduling occurs with users on a
 * > single system (i.e., scheduling between CalDAV servers, or some other
 * > calendaring and scheduling system, is not defined). However, this
 * > specification is compatible with servers being able to send or receive
 * > scheduling messages with "external" users (e.g., using the iCalendar
 * > Message-Based Interoperability Protocol (iMIP) [RFC6047]).
 *
 * This library ships one way of delivering — {@see LocalTransport}, the Inbox
 * of a principal on this server (R-CAL-33) — so an address outside it reaches
 * nobody. §3.2.9's table has the code for exactly that, and says twice over
 * whom it covers:
 *
 * > | 3.7 | The scheduling message was not delivered because the server did
 * > not recognize the calendar user address as a valid calendar user. Note
 * > that this code applies to both "Organizer" and "Attendee" calendar user
 * > addresses.
 *
 * **A code is not a refusal**, and that is the whole of this list. The row
 * says the message was not delivered and says nothing about the request that
 * carried it; §3.2.1.1's MUST then writes the code "to the 'ATTENDEE'
 * iCalendar property in the scheduling object resource being created", so
 * there is a created resource to write it on. A server that answered `403`
 * instead would have nowhere to put the code it is told to write.
 *
 * ## What no other list keeps
 *
 * The `PUT` side is kept several times over in {@see SchedulingDeliveryTest}
 * and {@see SchedulingReplyTest}, both of which read a stored resource and
 * find `3.7` on it. **The other three operations were kept by nothing.** §3.2.3
 * gives `DELETE`, `COPY` and `MOVE` a subsection each, and every one of them
 * can reach a guest nobody can reach:
 *
 * - §3.2.3.2's removal sends §3.2.1.3's `CANCEL`, which goes nowhere.
 * - §3.2.3.3's note (1) and §3.2.3.4's note (1) put §3.2.3.1's table at the
 *   destination of a transfer, so an arriving resource invites whoever it
 *   names.
 *
 * A server that refused those would make an outside guest an event nobody can
 * call off, file or copy.
 *
 * **And the guest has to be in the invitation the others get**, or a meeting
 * with an outside guest works for the server and for nobody at the table.
 *
 * ## Not every address is an e-mail address
 *
 * R-CAL-37 writes the case as a `mailto:` address, and the memo does not:
 * §3.2.9's row above is about "the calendar user address" with no scheme in
 * it, and §2.4.1 says an address need not look like an e-mail address at all —
 * "In the event that a user has no well-defined identifier for his calendar
 * user address, the URI of his principal resource can be used." So the rule is
 * kept on the address rather than on its scheme, and
 * {@see self::testAnAddressOfAnotherSchemeIsReportedTheSameWay()} is that
 * reading measured.
 *
 * @see \DavServices\CalDav\Schedule\DeliveryStatus::NoSuchCalendarUser
 */
#[CoversClass(Scheduling::class)]
#[CoversClass(Whereabouts::class)]
#[CoversClass(LocalTransport::class)]
#[CoversClass(DeliveryStatus::class)]
final class AnAttendeeNobodyCouldReachTest extends TestCase
{
    private const NS = 'urn:ietf:params:xml:ns:caldav';

    private const HOME_SET = '{' . self::NS . '}calendar-home-set';

    private const ADDRESS_SET = '{' . self::NS . '}calendar-user-address-set';

    private const OWNER = '{DAV:}owner';

    private const HREF = '{DAV:}href';

    /**
     * The guest. No directory here answers for this address, so no principal
     * and no Inbox stand behind it.
     */
    private const STRANGER = 'mailto:stranger@example.net';

    private const BERNARD = 'mailto:bernard@example.com';

    private const CYRUS = 'mailto:cyrus@example.com';

    private const ADDRESSES = [
        'bernard' => [self::BERNARD],
        'cyrus' => [self::CYRUS],
    ];

    private ?Tree $tree = null;

    private ?Server $server = null;

    /** @var array<string, MemoryCollection> */
    private array $stores = [];

    /**
     * **All three of R-CAL-37's clauses on one write**: the request is
     * answered, the property is still there, and it carries `3.7`.
     *
     * The first is what makes the other two reachable at all, and it is the
     * one nothing asserted — the lists that find `3.7` on a stored resource
     * throw the status away, and so could not tell a server that stores and
     * answers `201` from one that stores and answers `403`.
     */
    public function testAPutForAnAttendeeNobodyCanReachIsAnsweredAndStamped(): void
    {
        $this->given();

        self::assertSame(201, $this->put('calendars/bernard/work/new.ics', $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\nATTENDEE:" . self::STRANGER,
        )));

        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=3.7:' . self::STRANGER,
            $this->theStoredObject('calendars/bernard/work/new.ics'),
        );
    }

    /**
     * **A meeting with an outside guest can be called off.** §3.2.3.2's table
     * sends §3.2.1.3's `CANCEL` on a removal, and this one reaches nobody —
     * which changes nothing about the removal: §3.2.9's row says a message was
     * not delivered, and the resource is still the calendar user's to take
     * away.
     *
     * There is no `SCHEDULE-STATUS` to read afterwards, there being no
     * resource left to carry one, so what is asserted is the removal itself.
     */
    public function testARemovalForAnAttendeeNobodyCanReachIsAnswered(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/bernard/work', 'event.ics', $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\nATTENDEE:" . self::STRANGER,
        ));

        self::assertSame(204, $this->ask('DELETE', 'calendars/bernard/work/event.ics', 'unused'));
        self::assertSame([], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **A meeting with an outside guest can be filed.** §3.2.3.4's note (1) is
     * a `MOVE` whose source lies outside any calendar collection and whose
     * destination lies inside one, and it asks for §3.2.3.1's rules at the
     * destination — so the arriving resource invites whoever it names, which
     * here is nobody reachable.
     *
     * §3.2.9's stamp belongs on the resource the transfer left behind, so it
     * is read at the destination.
     */
    public function testAMoveForAnAttendeeNobodyCanReachIsAnsweredAndStamped(): void
    {
        $this->given();
        $this->inTheCalendar('plain', 'event.ics', $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\nATTENDEE:" . self::STRANGER,
        ));

        self::assertSame(201, $this->ask('MOVE', 'plain/event.ics', 'calendars/bernard/work/moved.ics'));
        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=3.7:' . self::STRANGER,
            $this->theStoredObject('calendars/bernard/work/moved.ics'),
        );
    }

    /**
     * **And it can be copied.** §3.2.3.3's note (1) is the same row for a
     * `COPY`: the original stays where it is, and the copy that arrives in a
     * calendar collection is a creation there.
     */
    public function testACopyForAnAttendeeNobodyCanReachIsAnsweredAndStamped(): void
    {
        $this->given();
        $this->inTheCalendar('plain', 'event.ics', $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\nATTENDEE:" . self::STRANGER,
        ));

        self::assertSame(201, $this->ask('COPY', 'plain/event.ics', 'calendars/bernard/work/copied.ics'));
        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=3.7:' . self::STRANGER,
            $this->theStoredObject('calendars/bernard/work/copied.ics'),
        );
    }

    /**
     * **The guest nobody could reach is in the invitation the others get.**
     * This is what R-CAL-37 is for, and it is about the message rather than
     * the stored resource: an attendee who cannot see who else was asked is at
     * a different meeting.
     *
     * **And no stamp travels with it.** §7.3 is flat about that:
     *
     * > Servers MUST NOT include this parameter in any scheduling messages
     * > sent as the result of a scheduling operation.
     *
     * Which is why the body written here carries a `SCHEDULE-STATUS` of its
     * own on both attendees. The same section is what lets a client write
     * one — "In the case where the client is handling the scheduling, the
     * client MAY add, change, or remove this parameter to indicate the last
     * scheduling message status it received" — and the message to Cyrus is
     * built from the object the client sent, so without §7.3's MUST NOT being
     * kept the parameter would ride out on it. **A body without one proves
     * nothing here**: there would be no parameter to leave behind, and the
     * assertion would hold against a server that never stripped anything.
     */
    public function testTheInvitationNamesTheGuestNobodyCouldReach(): void
    {
        $this->given();
        $this->put('calendars/bernard/work/new.ics', $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\n"
            . 'ATTENDEE;SCHEDULE-STATUS=1.2:' . self::CYRUS . "\r\n"
            . 'ATTENDEE;SCHEDULE-STATUS=1.2:' . self::STRANGER,
        ));

        $message = $this->theOneMessageIn('cyrus');

        self::assertStringContainsString('ATTENDEE:' . self::STRANGER, $message);
        self::assertStringNotContainsString(DeliveryStatus::NAME, $message);
    }

    /**
     * **Forcing a send to somebody nobody can reach is reported, not
     * refused.** §3.2.7 has `SCHEDULE-FORCE-SEND` force a message "in a
     * situation where the server would not normally send a scheduling
     * message", and this is not such a situation: the server would normally
     * send and cannot. So the parameter changes nothing about the answer, and
     * §3.2.9's row still says what came of it.
     *
     * The parameter itself is gone from the stored resource, which is §7.2's
     * own MUST NOT and {@see \DavServices\CalDav\Schedule\ForceSend}'s work;
     * it is asserted here because a stored `SCHEDULE-FORCE-SEND` would have a
     * client force the same unreachable send again on every write.
     */
    public function testAForcedSendToAnAttendeeNobodyCanReachIsReported(): void
    {
        $this->given();

        self::assertSame(201, $this->put('calendars/bernard/work/new.ics', $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\nATTENDEE;SCHEDULE-FORCE-SEND=REQUEST:" . self::STRANGER,
        )));

        $stored = $this->theStoredObject('calendars/bernard/work/new.ics');

        self::assertStringContainsString('ATTENDEE;SCHEDULE-STATUS=3.7:' . self::STRANGER, $stored);
        self::assertStringNotContainsString('SCHEDULE-FORCE-SEND', $stored);
    }

    /**
     * **The rule is on the address, not on its scheme.** R-CAL-37 writes the
     * case as a `mailto:` address; §3.2.9's row is about "the calendar user
     * address", and §2.4.1 says an address need not look like an e-mail
     * address at all:
     *
     * > In the event that a user has no well-defined identifier for his
     * > calendar user address, the URI of his principal resource can be used.
     *
     * So a `urn:uuid:` nobody answers for is the same case as a `mailto:`
     * nobody answers for, and a server that only knew how to report the latter
     * would be reading a scheme where the memo reads an address.
     */
    public function testAnAddressOfAnotherSchemeIsReportedTheSameWay(): void
    {
        $this->given();

        self::assertSame(201, $this->put('calendars/bernard/work/new.ics', $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\nATTENDEE:urn:uuid:4e4e4e4e",
        )));

        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=3.7:urn:uuid:4e4e4e4e',
            $this->theStoredObject('calendars/bernard/work/new.ics'),
        );
    }

    /**
     * **An answer coming back leaves the outside guest standing, and tries
     * them again.** §3.2.2.3 has an attendee's changed `PARTSTAT` send a `REPLY`, and §4.2
     * has the organizer's copy take that answer in — a write over the very
     * resource the guest is named on. A server that rebuilt the attendee list
     * out of what it could resolve would lose the guest on the first answer
     * anybody sent.
     *
     * **And the guest is told about the answer, or the attempt is made.** §4.2
     * closes with a SHOULD of its own:
     *
     * > The server SHOULD send scheduling messages to all the other
     * > "Attendees" indicating the change in participation status of the
     * > "Attendee" replying, subject to the recurrence requirements of Section
     * > 3.2.6.
     *
     * The guest is one of the other attendees, so that message is attempted
     * and goes nowhere — which is why the property that went in bare comes out
     * carrying `3.7`. **That stamp is the attempt, not decoration**, and it is
     * what §3.2.1.1's MUST NOT asks after: "Servers MUST NOT set the
     * 'SCHEDULE-STATUS' property parameter on the 'ATTENDEE' property of
     * 'Attendees' for which it did not attempt to deliver a scheduling
     * message." A server that left the guest off §4.2's walk would answer a
     * bare property here, and the outside guest would never hear who accepted.
     *
     * Cyrus's own property carries `2.0` instead, which is the same section's
     * MUST about a reply that brought no `REQUEST-STATUS` — a different code
     * for a different question, on the same write.
     */
    public function testAReplyLeavesTheGuestNobodyCouldReachStanding(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/bernard/work', 'event.ics', $this->theMeeting('NEEDS-ACTION'));
        $this->inTheCalendar('calendars/cyrus/work', 'event.ics', $this->theMeeting('NEEDS-ACTION'));

        self::assertSame(204, $this->put('calendars/cyrus/work/event.ics', $this->theMeeting('ACCEPTED')));

        $stored = $this->theStoredObject('calendars/bernard/work/event.ics');

        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-STATUS=2.0:' . self::CYRUS,
            $stored,
        );
        self::assertStringContainsString('ATTENDEE;SCHEDULE-STATUS=3.7:' . self::STRANGER, $stored);
    }

    /**
     * **The other direction, and §3.2.2.2 writes this very case down.** Its
     * first paragraph is a meeting that came from outside and a calendar user
     * who wants to keep it:
     *
     * > Typically, an "Attendee" does not create scheduling object resources,
     * > as scheduling messages delivered to him on the server are
     * > automatically processed by the server and placed on one of his
     * > calendars (see Section 4). However, in some cases, a scheduling
     * > message can get delivered directly to the client (e.g., via email
     * > [RFC6047]), and the "Attendee" might wish to store that on the server.
     *
     * So the resource is stored and the organizer's address survives on it,
     * even though nobody here can reach that address — §3.2.9's row saying
     * this "applies to both 'Organizer' and 'Attendee' calendar user
     * addresses".
     *
     * **The answer travels with it**, which is what makes this a creation
     * worth measuring: a client that handled the exchange itself stores the
     * meeting already accepted, the server attempts the reply, and the
     * attempt is what §7.3 asks for before a stamp may go on an `ORGANIZER`
     * — "calendar users who were sent a scheduling message reply by an
     * 'Attendee' via a scheduling operation".
     *
     * 📌 **This is the creation, and nothing kept it.**
     * {@see SchedulingReplyTest::testAnOrganizerTheServerCannotFindIsReported()}
     * is §3.2.2.3's modification — a resource that was already there and
     * whose `PARTSTAT` changed — and the two sections are separate tables
     * with separate rows.
     */
    public function testAnInvitationFromOutsideIsStoredAndTheReplyIsReported(): void
    {
        $this->given();

        self::assertSame(201, $this->put('calendars/bernard/work/new.ics', $this->anEvent(
            'ORGANIZER:' . self::STRANGER . "\r\n"
            . 'ATTENDEE;PARTSTAT=ACCEPTED:' . self::BERNARD,
        )));

        self::assertStringContainsString(
            'ORGANIZER;SCHEDULE-STATUS=3.7:' . self::STRANGER,
            $this->theStoredObject('calendars/bernard/work/new.ics'),
        );
    }

    /**
     * The `PUT` of that body, and the status it was answered with.
     */
    private function put(string $path, string $body): int
    {
        return ($this->server ?? self::fail('No server.'))
            ->handle(new Request('PUT', '/' . $path, body: new Body($body)))
            ->status();
    }

    /**
     * The request, and the status it was answered with. A `DELETE` reads no
     * `Destination` and is asked here with the same helper.
     */
    private function ask(string $method, string $from, string $to): int
    {
        return ($this->server ?? self::fail('No server.'))
            ->handle(new Request($method, '/' . $from, new Headers(['Destination' => '/' . $to])))
            ->status();
    }

    /**
     * Bernard's meeting with Cyrus and the guest nobody can reach, Cyrus
     * answering as it says.
     */
    private function theMeeting(string $partstat): string
    {
        return $this->anEvent(
            'ORGANIZER:' . self::BERNARD . "\r\n"
            . 'ATTENDEE;PARTSTAT=' . $partstat . ':' . self::CYRUS . "\r\n"
            . 'ATTENDEE:' . self::STRANGER,
        );
    }

    /**
     * One event carrying those properties.
     */
    private function anEvent(string $properties): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . $properties . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * The one message in that calendar user's Inbox.
     */
    private function theOneMessageIn(string $who): string
    {
        $path = 'calendars/' . $who . '/inbox';
        $names = $this->namesIn($path);

        self::assertCount(1, $names);

        return $this->theStoredObject($path . '/' . ($names[0] ?? self::fail('Nothing in ' . $path)));
    }

    /**
     * Puts something into one of the collections.
     */
    private function inTheCalendar(string $path, string $name, string $content): void
    {
        ($this->stores[$path] ?? self::fail('No such collection: ' . $path))->createFile($name, $content);
    }

    /**
     * What is stored at that path now.
     */
    private function theStoredObject(string $path): string
    {
        $node = ($this->tree ?? self::fail('No tree.'))->node($path);

        self::assertInstanceOf(IFile::class, $node);

        $content = $node->get();

        return is_string($content) ? $content : self::fail('The double keeps its content as a string.');
    }

    /**
     * The names of what is in that collection.
     *
     * @return list<string>
     */
    private function namesIn(string $path): array
    {
        $collection = ($this->tree ?? self::fail('No tree.'))->node($path);

        self::assertInstanceOf(ICollection::class, $collection);

        $names = [];

        foreach ($collection->children() as $child) {
            $names[] = $child->name();
        }

        return $names;
    }

    /**
     * Bernard organises, Cyrus attends, and `stranger@example.net` is in no
     * directory at all — which is the whole fixture: §2.4.1's map answers
     * nothing for that address, so {@see Whereabouts::principalAt()} finds no
     * principal and {@see LocalTransport} has no Inbox to write to.
     *
     * `plain` is no calendar collection, so that a transfer *into* a calendar
     * can be asked for: §3.2.3.3's and §3.2.3.4's note (1) is the row where
     * the source lies outside any calendar collection and the destination
     * inside one.
     */
    private function given(): void
    {
        $users = new MemoryCalendarUserBackend(self::ADDRESSES);
        $events = new EventEmitter();

        $events->on(PropertiesRequested::class, static function (PropertiesRequested $event) use ($users): void {
            self::answer($event, $users);
        });

        $this->stores = [
            'calendars/bernard/work' => new MemoryCollection('work'),
            'calendars/bernard/inbox' => new MemoryCollection('inbox'),
            'calendars/cyrus/work' => new MemoryCollection('work'),
            'calendars/cyrus/inbox' => new MemoryCollection('inbox'),
            'plain' => new MemoryCollection('plain'),
        ];

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))
                    ->add((new MemoryCollection('bernard'))
                        ->add(Calendar::of($this->stores['calendars/bernard/work']))
                        ->add(Inbox::of($this->stores['calendars/bernard/inbox'])))
                    ->add((new MemoryCollection('cyrus'))
                        ->add(Calendar::of($this->stores['calendars/cyrus/work']))
                        ->add(Inbox::of($this->stores['calendars/cyrus/inbox']))))
                ->add($this->stores['plain'])
                ->add((new MemoryCollection('principals'))
                    ->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))
                    ->add(new Principal(new PrincipalInfo('cyrus', 'Cyrus')))),
        );

        $server = new Server($tree, $events, new Writer(['DAV:' => 'd', self::NS => 'C']));

        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));

        (new Scheduling($server, $users))->register();

        $this->tree = $tree;
        $this->server = $server;
    }

    /**
     * The three properties this plugin reads, answered the way a deployment
     * answers them — the addresses out of the same table the directory answers
     * backwards from, which is what {@see ICalendarUserBackend} is for.
     */
    private static function answer(PropertiesRequested $event, ICalendarUserBackend $users): void
    {
        $node = $event->node();
        $result = $event->result();

        if ($node instanceof Principal) {
            if ($result->wants(self::HOME_SET)) {
                $result->set(self::HOME_SET, self::naming(self::HOME_SET, ['/calendars/' . $node->name() . '/']));
            }

            if ($result->wants(self::ADDRESS_SET)) {
                $result->set(self::ADDRESS_SET, self::naming(self::ADDRESS_SET, $users->addressesOf($node->name())));
            }

            return;
        }

        $segments = Path::segments($result->path());

        if (!$result->wants(self::OWNER) || count($segments) !== 3) {
            return;
        }

        $result->set(self::OWNER, self::naming(self::OWNER, ['/principals/' . $segments[1] . '/']));
    }

    /**
     * A property holding a `DAV:href` for each of those.
     *
     * @param list<string> $hrefs
     */
    private static function naming(string $property, array $hrefs): Element
    {
        $element = new Element($property);

        foreach ($hrefs as $href) {
            $child = new Element(self::HREF);

            $child->appendText($href);
            $element->append($child);
        }

        return $element;
    }
}
