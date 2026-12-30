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
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Scheduling;
use DavServices\Tests\Unit\Backend\MemoryCalendarUserBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the `MOVE` that takes a scheduling object resource out of a
 * calendar collection (RFC 6638 §3.2.3.4, note (2)). R-CAL-32.
 *
 * Measured on `8fb6f09`, with both tables walked row by row:
 *
 * | Request | Source | Destination | owed | sent |
 * |---|---|---|---|---|
 * | `COPY` | plain | plain | None | nothing |
 * | `COPY` | plain | calendar | (1) | nothing |
 * | `COPY` | calendar | plain | None | nothing |
 * | `COPY` | calendar | calendar | (2) | `403` from the UID rule |
 * | `MOVE` | plain | plain | None | nothing |
 * | `MOVE` | plain | calendar | (1) | nothing |
 * | `MOVE` | calendar | plain | **(2)** | **nothing** |
 * | `MOVE` | calendar | calendar | None | nothing |
 *
 * Five of the eight rows are right, and this time they are right on purpose
 * rather than by accident: the controls below each send what the row says
 * nothing about. A `DELETE` of the same organizer's event sends one
 * `METHOD:CANCEL`, a `DELETE` of the same attendee's copy sends one
 * `METHOD:REPLY` with `PARTSTAT=DECLINED`, and a `PUT` of the same body sends
 * one `METHOD:REQUEST` — so the machinery works and the `MOVE` simply never
 * reaches it.
 *
 * **What is owed**, §3.2.3.4:
 *
 * > When the server receives a MOVE method request, it MUST execute the
 * > following operations based on the source and destination collections in
 * > the request:
 * >
 * > +-----------------------+------------------------+------------------+
 * > | Source Collection     | Destination Collection | Server Operation |
 * > +-----------------------+------------------------+------------------+
 * > | Non-calendar          | Non-calendar           | None             |
 * > | collection            | collection             |                  |
 * > |                       |                        |                  |
 * > | Non-calendar          | Calendar collection    | (1)              |
 * > | collection            |                        |                  |
 * > |                       |                        |                  |
 * > | Calendar collection   | Non-calendar           | (2)              |
 * > |                       | collection             |                  |
 * > |                       |                        |                  |
 * > | Calendar collection   | Calendar collection    | None             |
 * > +-----------------------+------------------------+------------------+
 * >
 * > Note (1):  The rules in Section 3.2.3.1 are applied for the
 * >            destination of the MOVE request.
 * >
 * > Note (2):  The rules in Section 3.2.3.2 are applied for the source of
 * >            the MOVE request.
 *
 * **Why it matters**: §3.2.3.2's rules are the Remove operation, and a resource
 * moved out of a calendar collection is gone from it as surely as a `DELETE`
 * would have taken it. An organizer whose event leaves owes every attendee
 * §3.2.1.3's `CANCEL`; an attendee whose copy leaves owes the organizer
 * §3.2.2.4's reply. Without them, a client that tidies its calendar by moving
 * events into a folder leaves everybody else's copy saying the event is still
 * on — and a `MOVE` is how more than one client archives.
 *
 * **Note (1) was not in this chunk, and that was said rather than left to be
 * noticed.** It asks for §3.2.3.1's rules at the *destination*, which stamp
 * §3.2.9's `SCHEDULE-STATUS` back onto the stored resource — the `PUT` door
 * does that through `writeInstead()`, and `AfterCopy` carries two paths and no
 * body. Note (2) needs none of that: §3.2.1.3 and §3.2.2.4 ask for no
 * `SCHEDULE-STATUS`, there being no resource left to carry one. Since
 * 22.12.2026 note (1) is kept as well, which is
 * {@see ATransferThatLeftNoStatusTest}: the rules are carried out once the
 * transfer has carried and the status written in a second store, and the
 * overwrite this library had written down as an open question — in
 * `Dav\Method\Transfer::makeRoom()` — turned out to be the first column of
 * §3.2.3.1's own table.
 *
 * 📌 Rejected is the reading that asks whether the collection a resource sits
 * in *is itself* a calendar collection. This library answers "which calendar is
 * this under" by walking up until it finds one, because RFC 4791 §4.2 lets a
 * calendar collection hold "collections that are not calendar collections" and
 * §4.1 scopes a `UID` to "the calendar collection in which they are stored" —
 * so a plain folder inside a calendar is within it. §3.2.3.4's table is read
 * the same way: moving an event into a plain folder **inside** its own calendar
 * is Calendar → Calendar and sends nothing, and only leaving the calendar
 * altogether is note (2)'s row. The other reading would cancel an event for
 * everybody because its owner filed it in a subfolder.
 *
 * 📌 Rejected is the reading that gives the `COPY` the same row. §3.2.3.3's
 * table has `None` where §3.2.3.4's has note (2), and the difference is the
 * whole point of the two tables: a copy leaves the original where it is, so
 * nothing has been removed from the calendar collection and nobody is owed
 * anything. The one row where §3.2.3.3 does act is its note (2) — "The server
 * MAY reject this as per Section 3.2.4.1" — and that is a MAY, already
 * answered here by RFC 4791 §4.1's `UID` rule with a `403`.
 */
#[CoversClass(Scheduling::class)]
#[CoversClass(Whereabouts::class)]
#[CoversClass(LocalTransport::class)]
final class AMoveThatCancelledNothingTest extends TestCase
{
    private const NS = 'urn:ietf:params:xml:ns:caldav';

    private const HOME_SET = '{' . self::NS . '}calendar-home-set';

    private const ADDRESS_SET = '{' . self::NS . '}calendar-user-address-set';

    private const OWNER = '{DAV:}owner';

    private const HREF = '{DAV:}href';

    /** @var array<string, list<string>> */
    private const ADDRESSES = [
        'bernard' => ['mailto:bernard@example.com'],
        'cyrus' => ['mailto:cyrus@example.com'],
    ];

    /** The event Bernard organises and Cyrus attends. */
    private const MINE = 'calendars/bernard/work/mine.ics';

    /** Cyrus's own copy of that same event. */
    private const THEIRS = 'calendars/cyrus/work/theirs.ics';

    private ?Tree $tree = null;

    private ?Server $server = null;

    /** @var array<string, MemoryCollection> */
    private array $stores = [];

    /**
     * The parameters §3.2.2.4's table answers with no special processing.
     *
     * @return iterable<string, array{string}>
     */
    public static function agentsThatSendNothing(): iterable
    {
        yield 'CLIENT' => ['CLIENT'];

        yield 'NONE' => ['NONE'];
    }

    /**
     * The two destinations that are not a calendar collection at all.
     *
     * @return iterable<string, array{string}>
     */
    public static function destinationsOutsideAnyCalendar(): iterable
    {
        yield 'a plain collection beside it' => ['calendars/bernard/files/filed.ics'];

        yield 'a plain collection elsewhere' => ['calendars/cyrus/files/filed.ics'];
    }

    /**
     * **The organizer's event moved out of its calendar cancels** — §3.2.3.4's
     * note (2) sends the source through §3.2.3.2, whose Remove is §3.2.1.3's
     * whole-event `CANCEL` to everybody on the list.
     */
    #[DataProvider('destinationsOutsideAnyCalendar')]
    public function testTheOrganizersEventMovedOutOfACalendarCancels(string $to): void
    {
        $this->given();

        self::assertSame(201, $this->move(self::MINE, $to));

        $message = $this->theOneResourceIn('calendars/cyrus/inbox');

        self::assertStringContainsString("METHOD:CANCEL\r\n", $message);
        self::assertSame(['archive'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **And an attendee's copy moved out declines**, §3.2.3.2 reaching
     * §3.2.2.4 for that side of the same event.
     */
    public function testAnAttendeesCopyMovedOutDeclines(): void
    {
        $this->given();

        self::assertSame(201, $this->move(self::THEIRS, 'calendars/cyrus/files/filed.ics'));

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertStringContainsString('PARTSTAT=DECLINED', $message);
    }

    /**
     * **§8.1's header holds the `MOVE` too**, the operation being the same one
     * whichever request performs it: "set to the value "F" (false), the
     * server MUST NOT send a scheduling message as part of its normal
     * scheduling operation processing."
     */
    public function testTheHeaderTurnsThatReplyOffToo(): void
    {
        $this->given();

        self::assertSame(
            201,
            $this->move(self::THEIRS, 'calendars/cyrus/files/filed.ics', ['Schedule-Reply' => 'F']),
        );

        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame(['filed.ics'], $this->namesIn('calendars/cyrus/files'));
    }

    /**
     * **And an organizer this server does not reply to is not told** — the two
     * rows of §3.2.2.4's table that ask for "no special processing of the
     * resource".
     */
    #[DataProvider('agentsThatSendNothing')]
    public function testAnOrganizerThisServerDoesNotReplyToIsNotTold(string $agent): void
    {
        $this->given();
        $this->inTheCalendar(
            'calendars/cyrus/work',
            'other.ics',
            $this->anEvent(
                'ORGANIZER;SCHEDULE-AGENT=' . $agent . ":mailto:bernard@example.com\r\n"
                . 'ATTENDEE:mailto:cyrus@example.com',
                '2',
            ),
        );

        self::assertSame(
            201,
            $this->move('calendars/cyrus/work/other.ics', 'calendars/cyrus/files/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * **A move within the calendar sends nothing**, which is the table's
     * fourth row: the resource has not left the collection it is a scheduling
     * object resource in.
     */
    public function testAMoveWithinTheCalendarSendsNothing(): void
    {
        $this->given();

        self::assertSame(201, $this->move(self::MINE, 'calendars/bernard/work/renamed.ics'));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['archive', 'renamed.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **And a plain folder inside the calendar is still inside it** (RFC 4791
     * §4.2 with §4.1). Filing an event one level down is not taking it out of
     * the calendar, so nobody is cancelled on.
     */
    public function testAMoveIntoAPlainFolderInsideTheCalendarIsNoRemoval(): void
    {
        $this->given();

        self::assertSame(201, $this->move(self::MINE, 'calendars/bernard/work/archive/filed.ics'));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['filed.ics'], $this->namesIn('calendars/bernard/work/archive'));
    }

    /**
     * **And a move that never touched a calendar sends nothing**, the table's
     * first row.
     */
    public function testAMoveBetweenPlainCollectionsSendsNothing(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(
            201,
            $this->move('calendars/bernard/files/loose.ics', 'calendars/cyrus/files/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **A copy out of a calendar sends nothing** — §3.2.3.3's third row, and
     * the reason is the one word the two tables differ by: the original is
     * still there.
     */
    public function testACopyOutOfACalendarSendsNothing(): void
    {
        $this->given();

        self::assertSame(201, $this->copy(self::MINE, 'calendars/bernard/files/filed.ics'));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['archive', 'mine.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **And neither does a copy between plain collections**, the first row of
     * the other table.
     */
    public function testACopyBetweenPlainCollectionsSendsNothing(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(
            201,
            $this->copy('calendars/bernard/files/loose.ics', 'calendars/cyrus/files/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **Nothing is sent where the move fails**, which is the whole reason the
     * reading and the sending are two listeners: a store that would not give
     * the resource up leaves it where it is, and an attendee told it was off
     * could never be put right.
     */
    public function testNothingIsSentWhereTheMoveFails(): void
    {
        $this->given();

        $node = ($this->tree ?? self::fail('No tree.'))->node(self::MINE);

        self::assertInstanceOf(MemoryFile::class, $node);

        $node->refuseDeletion();

        self::assertSame(403, $this->move(self::MINE, 'calendars/bernard/files/filed.ics'));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['archive', 'mine.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **And what that refused move read is not sent by the next one.** The
     * reading happens before the transfer and the sending after it, so a
     * refusal in between leaves a note nobody is owed. §3.2.3.4's row for a
     * destination still under a calendar says `None`, and `None` is not "the
     * cancellation the previous attempt had in hand": an attendee told the
     * event is off, because its owner renamed it after a store said no, is
     * told something that was never true.
     */
    public function testARefusedMoveLeavesNothingForAMoveWithinTheCalendar(): void
    {
        $this->given();
        $this->theCollection('calendars/bernard/files')->refuseCreation();

        self::assertSame(403, $this->move(self::MINE, 'calendars/bernard/files/filed.ics'));
        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));

        self::assertSame(201, $this->move(self::MINE, 'calendars/bernard/work/renamed.ics'));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['archive', 'renamed.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **Nor by a removal that owes nothing.** §3.2.2.4 and §3.2.1.3 both ask
     * what the resource says at the moment it goes; a resource that is nobody's
     * scheduling object by then owes nothing at all, whatever an earlier
     * attempt had read off it.
     */
    public function testARefusedMoveLeavesNothingForARemovalThatOwesNothing(): void
    {
        $this->given();
        $this->theCollection('calendars/bernard/files')->refuseCreation();

        self::assertSame(403, $this->move(self::MINE, 'calendars/bernard/files/filed.ics'));

        $node = ($this->tree ?? self::fail('No tree.'))->node(self::MINE);

        self::assertInstanceOf(MemoryFile::class, $node);

        $node->put($this->anEvent('SUMMARY:Alone'));

        self::assertSame(204, $this->remove(self::MINE));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['archive'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **An event nobody organises sends nothing either**, §3.1 asking for an
     * `ORGANIZER` "present and set in all the calendar components" before any
     * of this applies.
     */
    public function testAnEventThatIsNobodysSchedulingObjectSendsNothing(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/bernard/work', 'lunch.ics', $this->anEvent('SUMMARY:Lunch', '3'));

        self::assertSame(
            201,
            $this->move('calendars/bernard/work/lunch.ics', 'calendars/bernard/files/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **And the cancellation names every attendee the event had**, §3.2.1.3
     * wanting it of everybody on the list.
     */
    public function testTheCancellationGoesToEveryAttendee(): void
    {
        $this->given();
        $this->inTheCalendar(
            'calendars/bernard/work',
            'both.ics',
            $this->anEvent(
                "ORGANIZER:mailto:bernard@example.com\r\n"
                . "ATTENDEE:mailto:cyrus@example.com\r\n"
                . 'ATTENDEE:mailto:eric@example.net',
                '4',
            ),
        );

        self::assertSame(
            201,
            $this->move('calendars/bernard/work/both.ics', 'calendars/bernard/files/filed.ics'),
        );

        self::assertStringContainsString(
            "METHOD:CANCEL\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
    }

    /**
     * The `MOVE` of that path, and the status it was answered with.
     *
     * @param array<string, string> $headers
     */
    private function move(string $from, string $to, array $headers = []): int
    {
        return $this->ask('MOVE', $from, $to, $headers);
    }

    /**
     * The `COPY` of that path, and the status it was answered with.
     *
     * @param array<string, string> $headers
     */
    private function copy(string $from, string $to, array $headers = []): int
    {
        return $this->ask('COPY', $from, $to, $headers);
    }

    /**
     * The `DELETE` of that path, and the status it was answered with.
     */
    private function remove(string $path): int
    {
        return ($this->server ?? self::fail('No server.'))
            ->handle(new Request('DELETE', '/' . $path, new Headers([])))
            ->status();
    }

    /**
     * @param array<string, string> $headers
     */
    private function ask(string $method, string $from, string $to, array $headers): int
    {
        return ($this->server ?? self::fail('No server.'))
            ->handle(new Request(
                $method,
                '/' . $from,
                new Headers($headers + ['Destination' => '/' . $to]),
            ))
            ->status();
    }

    /**
     * The event Bernard organises and Cyrus attends.
     */
    private function theEvent(): string
    {
        return $this->anEvent("ORGANIZER:mailto:bernard@example.com\r\nATTENDEE:mailto:cyrus@example.com");
    }

    /**
     * One event carrying those properties.
     */
    private function anEvent(string $properties, string $uid = '1'): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:" . $uid . "\r\nDTSTAMP:20261101T090000Z\r\n"
            . "DTSTART:20261101T100000Z\r\n"
            . $properties . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * Puts something into one of the collections.
     */
    private function inTheCalendar(string $path, string $name, string $content): void
    {
        $this->theCollection($path)->createFile($name, $content);
    }

    /**
     * The store behind the collection at that path.
     */
    private function theCollection(string $path): MemoryCollection
    {
        return $this->stores[$path] ?? self::fail('No such collection: ' . $path);
    }

    /**
     * The one resource in that collection.
     */
    private function theOneResourceIn(string $path): string
    {
        $names = $this->namesIn($path);
        $name = $names[0] ?? self::fail(sprintf('Nothing in "%s".', $path));

        self::assertCount(1, $names);

        $node = ($this->tree ?? self::fail('No tree.'))->node(Path::join($path, $name));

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
     * Bernard organises and Cyrus attends, and each of them has a calendar, an
     * Inbox and a plain collection that is no calendar at all. Bernard's
     * calendar also holds a plain folder, which RFC 4791 §4.2 allows and which
     * this table has to be read against.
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
            'calendars/bernard/work/archive' => new MemoryCollection('archive'),
            'calendars/bernard/inbox' => new MemoryCollection('inbox'),
            'calendars/bernard/files' => new MemoryCollection('files'),
            'calendars/cyrus/work' => new MemoryCollection('work'),
            'calendars/cyrus/inbox' => new MemoryCollection('inbox'),
            'calendars/cyrus/files' => new MemoryCollection('files'),
        ];

        $this->stores['calendars/bernard/work']->add($this->stores['calendars/bernard/work/archive']);
        $this->stores['calendars/bernard/work']->createFile('mine.ics', $this->theEvent());
        $this->stores['calendars/cyrus/work']->createFile('theirs.ics', $this->theEvent());

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))
                    ->add((new MemoryCollection('bernard'))
                        ->add(Calendar::of($this->stores['calendars/bernard/work']))
                        ->add(Inbox::of($this->stores['calendars/bernard/inbox']))
                        ->add($this->stores['calendars/bernard/files']))
                    ->add((new MemoryCollection('cyrus'))
                        ->add(Calendar::of($this->stores['calendars/cyrus/work']))
                        ->add(Inbox::of($this->stores['calendars/cyrus/inbox']))
                        ->add($this->stores['calendars/cyrus/files'])))
                ->add((new MemoryCollection('principals'))
                    ->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))
                    ->add(new Principal(new PrincipalInfo('cyrus', 'Cyrus')))),
        );

        $server = new Server($tree, $events, new Writer(['DAV:' => 'd', self::NS => 'C']));

        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));

        (new Scheduling($server, $users))->register();

        $this->tree = $tree;
        $this->server = $server;
    }

    /**
     * The three properties this plugin reads, answered the way a deployment
     * answers them.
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
                $result->set(
                    self::ADDRESS_SET,
                    self::naming(self::ADDRESS_SET, $users->addressesOf($node->name())),
                );
            }

            return;
        }

        $segments = Path::segments($result->path());

        if (!$result->wants(self::OWNER) || count($segments) < 3) {
            return;
        }

        $result->set(self::OWNER, self::naming(self::OWNER, ['/principals/' . $segments[1] . '/']));
    }

    /**
     * A property holding those hrefs.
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
