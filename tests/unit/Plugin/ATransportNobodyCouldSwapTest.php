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
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Schedule\DeliveryStatus;
use DavServices\CalDav\Schedule\Inbox;
use DavServices\CalDav\Schedule\ITransport;
use DavServices\CalDav\Schedule\LocalTransport;
use DavServices\CalDav\Schedule\SchedulingMessage;
use DavServices\CalDav\Schedule\Transports;
use DavServices\CalDav\Schedule\Whereabouts;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Plugin\Scheduling;
use DavServices\Tests\Unit\Backend\MemoryCalendarUserBackend;
use DavServices\Tests\Unit\CalDav\Schedule\RecordingTransport;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Uri\Path;
use DavServices\VObject\Component;
use DavServices\Xml\Element;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the transport a deployment can put in place (R-CAL-33,
 * R-CAL-36, P8-03).
 *
 * **RFC 6638 writes the seam into its own introduction.** §1:
 *
 * > This specification only addresses how scheduling occurs with users on a
 * > single system (i.e., scheduling between CalDAV servers, or some other
 * > calendaring and scheduling system, is not defined). However, this
 * > specification is compatible with servers being able to send or receive
 * > scheduling messages with "external" users (e.g., using the iCalendar
 * > Message-Based Interoperability Protocol (iMIP) [RFC6047]).
 *
 * **And into its table of status codes.** Two of §3.2.9's eleven rows exist for
 * nothing else: `1.0` is "the server is still in the process of sending the
 * message", and `1.1` is "The scheduling message has been successfully sent.
 * However, the server does not have explicit information about whether the
 * scheduling message was successfully delivered to the recipient. This state
 * can occur with 'store and forward' style scheduling protocols such as iMIP
 * [RFC6047] (iTIP using email)." A server that delivers into an Inbox on its
 * own disk either has written the resource or has not, so it can never answer
 * either of those two — and until this chunk there was no way to give it
 * something that could.
 *
 * **So "compatible with" is read as a thing to be measured.** The reading
 * rejected is that §1's sentence is prose about other people's servers: it says
 * what *this* specification is compatible with, and the table it goes on to
 * define reserves two codes for a transport the memo does not define. A server
 * whose delivery cannot be exchanged keeps those two rows of the table empty by
 * construction, and no deployment can fill them without changing the library.
 *
 * ## What a transport is, and what it is not
 *
 * {@see ITransport} is handed a message, the address it is for and the calendar
 * user sending it, and says what came of it. Nothing else: the privileges of
 * §6.1, the restrictions of §3.2.6 and the automatic processing of §4 are all
 * decided before a transport is reached or by the transport that reaches a
 * calendar user on this server.
 *
 * **Null means "no calendar user of mine"**, which is the one answer a
 * transport gives that is not a status: §3.2.9's `3.7` is the server's word
 * and not a transport's, since it is true only once *every* transport has been
 * asked. {@see Scheduling} is what turns an unserved address into it, which is
 * also why §1's sentence does not change what a deployment without an iMIP
 * transport answers.
 *
 * ## The onward message of §4.2
 *
 * §4.2 has the recipient's server send again:
 *
 * > The server SHOULD send scheduling messages to all the other "Attendees"
 * > indicating the change in participation status of the "Attendee" replying,
 * > subject to the recurrence requirements of Section 3.2.6.
 *
 * Those attendees have addresses of their own, and one of them can be external
 * where the one who replied was not. So the onward sending goes through the
 * whole list of transports rather than through the one that is sending it, and
 * that is what the fourth parameter of {@see ITransport::deliver()} is for.
 * **A transport that never sends on ignores it**, which is every transport
 * carrying a message off this server.
 */
#[CoversClass(Scheduling::class)]
#[CoversClass(LocalTransport::class)]
#[CoversClass(Transports::class)]
#[CoversClass(Whereabouts::class)]
#[CoversClass(DeliveryStatus::class)]
final class ATransportNobodyCouldSwapTest extends TestCase
{
    private const NS = 'urn:ietf:params:xml:ns:caldav';

    private const HOME_SET = '{' . self::NS . '}calendar-home-set';

    private const ADDRESS_SET = '{' . self::NS . '}calendar-user-address-set';

    private const OWNER = '{DAV:}owner';

    private const HREF = '{DAV:}href';

    private const ORGANISED = 'ORGANIZER:mailto:bernard@example.com';

    private const CYRUS = 'mailto:cyrus@example.com';

    private const DOROTHY = 'mailto:dorothy@example.com';

    /** Nobody in the directory is reachable here, which is §3.2.9's `3.7`. */
    private const STRANGER = 'mailto:stranger@example.net';

    /** Bernard's own calendar, where the organizer's resources are created. */
    private const HIS = 'calendars/bernard/work';

    /** Where Cyrus keeps his copy, and so what his `PUT` targets. */
    private const THEIRS = 'calendars/cyrus/work/event.ics';

    /** @var array<string, list<string>> */
    private const ADDRESSES = [
        'bernard' => ['mailto:bernard@example.com'],
        'cyrus' => [self::CYRUS],
        'dorothy' => [self::DOROTHY],
    ];

    private ?Tree $tree = null;

    private ?Server $server = null;

    /** @var array<string, MemoryCollection> */
    private array $stores = [];

    /**
     * **A deployment puts its own transport in place**, and the message goes
     * there instead of into an Inbox on this server. The status is the
     * transport's own: §3.2.9's `1.1` is the one a local delivery can never
     * answer, so a resource carrying it is proof that something else sent it.
     */
    public function testADeploymentPutsItsOwnTransportInPlace(): void
    {
        $carrier = new RecordingTransport(DeliveryStatus::Sent);

        $this->given($carrier);
        $this->invite('ATTENDEE:' . self::CYRUS);

        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=1.1:' . self::CYRUS,
            $this->theStoredObject(),
        );
        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **Three things and no more**: the message, the address it is for, and the
     * calendar user sending it. §3.2.9's codes are about the one message to the
     * one recipient, and a transport given the whole resource would have to
     * work out for itself what §3.2.6 already decided.
     */
    public function testTheTransportIsToldTheMessageTheAddressAndTheSender(): void
    {
        $carrier = new RecordingTransport(DeliveryStatus::Sent);

        $this->given($carrier);
        $this->invite('ATTENDEE:' . self::CYRUS);

        self::assertCount(1, $carrier->sent);

        [$message, $address, $sender] = $carrier->sent[0] ?? self::fail('Nothing was sent.');

        self::assertSame(self::CYRUS, $address);
        self::assertSame('principals/bernard', $sender);
        self::assertStringContainsString("METHOD:REQUEST\r\n", $message->text());
        self::assertStringContainsString('ATTENDEE:' . self::CYRUS, $message->text());
    }

    /**
     * **An address no transport serves is still §3.2.9's `3.7`**, which is the
     * server's own answer rather than any transport's: "the server did not
     * recognize the calendar user address as a valid calendar user". It is true
     * only once every transport has been asked and none owned the address.
     */
    public function testAnAddressNoTransportServesIsStillThreeSeven(): void
    {
        $carrier = new RecordingTransport(null);

        $this->given($carrier);
        $this->invite('ATTENDEE:' . self::CYRUS);

        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=3.7:' . self::CYRUS,
            $this->theStoredObject(),
        );
    }

    /**
     * **The first transport that owns the address answers**, and the ones
     * before it are passed over. Which transport carries which calendar user is
     * the transport's own to say — §2.4.1's mapping is what a local one reads,
     * and an iMIP one would read the address itself.
     */
    public function testTheFirstTransportThatOwnsTheAddressAnswers(): void
    {
        $passing = new RecordingTransport(null);
        $carrier = new RecordingTransport(DeliveryStatus::Sent);

        $this->given($passing, $carrier);
        $this->invite('ATTENDEE:' . self::CYRUS);

        self::assertCount(1, $passing->sent);
        self::assertCount(1, $carrier->sent);
        self::assertStringContainsString('SCHEDULE-STATUS=1.1', $this->theStoredObject());
    }

    /**
     * **And a transport behind one that answered is not asked at all.** Two
     * transports owning one address would be two messages to one calendar user,
     * which §4 has an Inbox hold "as an indicator" of one scheduling operation.
     */
    public function testATransportBehindOneThatAnsweredIsNotAsked(): void
    {
        $carrier = new RecordingTransport(DeliveryStatus::Sent);
        $behind = new RecordingTransport(DeliveryStatus::Sent);

        $this->given($carrier, $behind);
        $this->invite('ATTENDEE:' . self::CYRUS);

        self::assertCount(1, $carrier->sent);
        self::assertSame([], $behind->sent);
    }

    /**
     * **A deployment that names no transport gets the local one**, which is
     * R-CAL-33's "verbindlich in v1.0: ausschließlich lokale Zustellung" and
     * what every other test of this plugin measures. `1.2` is §3.2.9.3's "The
     * iTIP message has been sent and delivered", and the message is in the
     * calendar user's own Inbox.
     */
    public function testADeploymentThatNamesNoTransportGetsTheLocalOne(): void
    {
        $this->given();
        $this->invite('ATTENDEE:' . self::CYRUS);

        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=1.2:' . self::CYRUS,
            $this->theStoredObject(),
        );
        self::assertCount(1, $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **And it can be named beside another**, which is the whole of R-CAL-36:
     * an iMIP transport is added by listing it, and the scheduling core is not
     * touched. The calendar user §2.4.1 knows goes into their Inbox with `1.2`;
     * the one it does not is the other transport's, and says `1.1`.
     */
    public function testTheLocalTransportCanBeNamedBesideAnother(): void
    {
        $carrier = new RecordingTransport(DeliveryStatus::Sent);

        $this->givenAlongside($carrier);
        $this->invite("ATTENDEE:" . self::CYRUS . "\r\nATTENDEE:" . self::STRANGER);

        $stored = $this->theStoredObject();

        self::assertStringContainsString('ATTENDEE;SCHEDULE-STATUS=1.2:' . self::CYRUS, $stored);
        self::assertStringContainsString('ATTENDEE;SCHEDULE-STATUS=1.1:' . self::STRANGER, $stored);
        self::assertCount(1, $this->namesIn('calendars/cyrus/inbox'));
        self::assertCount(1, $carrier->sent);
        self::assertSame(self::STRANGER, ($carrier->sent[0] ?? self::fail('Nothing was sent.'))[1]);
    }

    /**
     * **§4.2's onward message goes through the transports too.** The reply
     * arrives for a calendar user of this server, and the other attendee it
     * sets off a `REQUEST` to is the other transport's — so a deployment that
     * adds iMIP gets external attendees told of an answer without the core
     * changing. A local transport sending that message itself would leave them
     * out for ever.
     */
    public function testTheOnwardMessageOfAReplyGoesThroughTheTransportsToo(): void
    {
        $carrier = new RecordingTransport(DeliveryStatus::Sent);

        $this->givenAlongside($carrier, external: true);

        self::assertSame(204, $this->answering('ACCEPTED'));

        self::assertCount(1, $carrier->sent);
        [$message, $address] = $carrier->sent[0] ?? self::fail('Nothing was sent.');

        self::assertSame(self::STRANGER, $address);
        self::assertStringContainsString("METHOD:REQUEST\r\n", $message->text());
    }

    /**
     * **A list that owns nobody answers nothing, and not a code.** A list is an
     * {@see ITransport} itself, so null is the one answer the interface leaves
     * it: §3.2.9's `3.7` says "the server did not recognize the calendar user
     * address as a valid calendar user", and a list is not the server — it is
     * one of the places the server looked.
     */
    public function testAListThatOwnsNobodyAnswersNothing(): void
    {
        $passing = new RecordingTransport(null);
        $ways = new Transports($passing);

        self::assertNull($ways->deliver(self::aMessage(), self::CYRUS, 'principals/bernard', $ways));
        self::assertCount(1, $passing->sent);
    }

    /**
     * **And that is what lets one list sit inside another.** An outer walk that
     * read a code where nothing owned the address would stop at the first inner
     * list, leaving every transport behind it unasked — a deployment grouping
     * its transports would silently lose the groups after the first.
     */
    public function testAListInsideAListThatOwnsNobodyIsPassedOver(): void
    {
        $passing = new RecordingTransport(null);
        $carrier = new RecordingTransport(DeliveryStatus::Sent);
        $ways = new Transports(new Transports($passing), $carrier);

        self::assertSame(
            DeliveryStatus::Sent,
            $ways->deliver(self::aMessage(), self::CYRUS, 'principals/bernard', $ways),
        );
        self::assertCount(1, $carrier->sent);
    }

    /**
     * One invitation, which is all these two cases need of a message.
     */
    private static function aMessage(): SchedulingMessage
    {
        $object = CalendarObject::in(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . self::ORGANISED . "\r\nATTENDEE:" . self::CYRUS
            . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
        );

        self::assertInstanceOf(Component::class, $object);

        return SchedulingMessage::requesting($object);
    }

    /**
     * Bernard organises and invites Cyrus; the given transports answer for
     * everybody, the directory being left out so that nothing is local.
     */
    private function given(ITransport ...$transports): void
    {
        $this->build(array_values($transports), false);
    }

    /**
     * The local transport first and the given one behind it, which is how a
     * deployment adds a second way of reaching a calendar user.
     *
     * @param bool $external Whether the stranger is on the attendee list from
     *                       the start, which is what §4.2's onward message
     *                       needs
     */
    private function givenAlongside(ITransport $carrier, bool $external = false): void
    {
        $this->build([$carrier], true, $external);
    }

    /**
     * @param list<ITransport> $transports
     */
    private function build(array $transports, bool $local, bool $external = false): void
    {
        $users = new MemoryCalendarUserBackend(self::ADDRESSES);
        $events = new EventEmitter();

        $events->on(PropertiesRequested::class, static function (PropertiesRequested $event) use ($users): void {
            self::answer($event, $users);
        });

        $this->stores = [
            self::HIS => new MemoryCollection('work'),
            'calendars/bernard/inbox' => new MemoryCollection('inbox'),
            'calendars/cyrus/work' => new MemoryCollection('work'),
            'calendars/cyrus/inbox' => new MemoryCollection('inbox'),
            'calendars/dorothy/work' => new MemoryCollection('work'),
            'calendars/dorothy/inbox' => new MemoryCollection('inbox'),
        ];

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))
                    ->add((new MemoryCollection('bernard'))
                        ->add(Calendar::of($this->stores[self::HIS]))
                        ->add(Inbox::of($this->stores['calendars/bernard/inbox'])))
                    ->add((new MemoryCollection('cyrus'))
                        ->add(Calendar::of($this->stores['calendars/cyrus/work']))
                        ->add(Inbox::of($this->stores['calendars/cyrus/inbox'])))
                    ->add((new MemoryCollection('dorothy'))
                        ->add(Calendar::of($this->stores['calendars/dorothy/work']))
                        ->add(Inbox::of($this->stores['calendars/dorothy/inbox']))))
                ->add((new MemoryCollection('principals'))
                    ->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))
                    ->add(new Principal(new PrincipalInfo('cyrus', 'Cyrus')))
                    ->add(new Principal(new PrincipalInfo('dorothy', 'Dorothy')))),
        );

        $server = new Server($tree, $events, new Writer(['DAV:' => 'd', self::NS => 'C']));

        $server->onMethod('PUT', (new Put($server))(...));

        $this->tree = $tree;
        $this->server = $server;

        if ($external) {
            $this->stores['calendars/cyrus/work']->createFile(
                'event.ics',
                $this->anEvent(
                    'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS,
                    'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::STRANGER,
                ),
            );
            $this->stores[self::HIS]->createFile(
                'event.ics',
                $this->anEvent(
                    'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS,
                    'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::STRANGER,
                ),
            );
        }

        $named = $local
            ? [new LocalTransport($server, $users), ...$transports]
            : $transports;

        (new Scheduling($server, $users, transports: $named))->register();
    }

    /**
     * One event, organised by Bernard, carrying those properties.
     */
    private function anEvent(string ...$properties): string
    {
        $written = '';

        foreach ([self::ORGANISED, ...$properties] as $property) {
            $written .= $property . "\r\n";
        }

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "SEQUENCE:2\r\n" . $written
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * Bernard creates the event, which is §3.2.3.1's Create row.
     */
    private function invite(string $attendees): int
    {
        return $this->put(self::HIS . '/event.ics', $this->anEvent(...explode("\r\n", $attendees)));
    }

    /**
     * Cyrus answers on his own copy, which is §3.2.2.2's Modify row and what
     * sets off §4.2.
     */
    private function answering(string $status): int
    {
        return $this->put(
            self::THEIRS,
            $this->anEvent(
                'ATTENDEE;PARTSTAT=' . $status . ':' . self::CYRUS,
                'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::STRANGER,
            ),
        );
    }

    private function put(string $path, string $body): int
    {
        return $this->server?->handle(
            new Request('PUT', '/' . $path, body: new Body($body)),
        )->status() ?? 0;
    }

    private function theStoredObject(): string
    {
        $node = $this->tree?->node(self::HIS . '/event.ics');

        return $node instanceof IFile ? (string) $node->get() : '';
    }

    /**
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
     * The three properties this plugin reads, answered the way a deployment
     * would.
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
     * @param list<string> $hrefs
     */
    private static function naming(string $name, array $hrefs): Element
    {
        $element = new Element($name);

        foreach ($hrefs as $href) {
            $child = new Element(self::HREF);
            $child->appendText($href);
            $element->append($child);
        }

        return $element;
    }
}
