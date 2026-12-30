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
use DavServices\CalDav\Schedule\Outbox;
use DavServices\CalDav\Schedule\Privileges;
use DavServices\CalDav\Schedule\Whereabouts;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\PrivilegeNeeded;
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
use DavServices\Exception\Forbidden;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Scheduling;
use DavServices\Tests\Unit\Backend\MemoryCalendarUserBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryTransferCollection;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for note (1) of RFC 6638 §3.2.3.3 and §3.2.3.4 — §3.2.3.1's rules
 * at the **destination** of a `COPY` or a `MOVE`. R-CAL-32, R-CAL-45.
 *
 * Both tables hang the operation on where the two paths are, and note (1) is
 * the one row they share:
 *
 * > | Non-calendar          | Calendar collection    | (1)              |
 * > | collection            |                        |                  |
 *
 * > Note (1):  The rules in Section 3.2.3.1 are applied for the
 * >            destination of the COPY request.
 *
 * — §3.2.3.4's note (1) being that very sentence with "destination of the MOVE
 * request" in its place, and §3.2.3.1's rules one table of six rows about the
 * resource:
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
 * Measured on `d39f140`, one row of that table at a time, carried in out of a
 * plain collection:
 *
 * | Existing | Arriving | Operation | sent | stamped |
 * |---|---|---|---|---|
 * | None | calendar object | None | nothing | — |
 * | None | scheduling object | **Create** | **nothing** | **nothing** |
 * | calendar object | scheduling object | **Create** | **nothing** | **nothing** |
 * | scheduling object | calendar object | **Remove** | **nothing** | — |
 * | scheduling object | scheduling object | **Modify** | **nothing** | **nothing** |
 *
 * Every one of them by `COPY` and by `MOVE` alike, and the same for an
 * attendee's own copy. The controls beside them send what each row asks for:
 * a `PUT` of that very body to that very path answered `201`/`204` and put one
 * `METHOD:REQUEST` in the attendee's Inbox with `SCHEDULE-STATUS=1.2` written
 * back on the `ATTENDEE`, a `PUT` that takes the `ORGANIZER` away sent one
 * `METHOD:CANCEL`, and a `PUT` of an attendee's answered copy sent one
 * `METHOD:REPLY` with `1.2` on the `ORGANIZER`. So the machinery works and the
 * transfer simply never reaches it.
 *
 * **Why it matters**: a client that keeps its events in a folder and files
 * them into a calendar — a restore from a backup collection, an import, a
 * draft moved in once it is settled — creates a scheduling object resource
 * without anybody being invited, and the organizer's own copy then says
 * nothing about a delivery that never happened. §3.2.9's `SCHEDULE-STATUS` is
 * what a client reads to know whether an attendee has been told, and a
 * resource that carries none claims nothing while looking like an invitation
 * that went out.
 *
 * 📌 Rejected is the reading that sends at the `Before…` seam, the way the
 * `PUT` door does. {@see \DavServices\Dav\Method\Transfer} raises
 * {@see \DavServices\Dav\Event\BeforeCopy} and
 * {@see \DavServices\Dav\Event\BeforeMove} **before** RFC 4918 §10.6's `412`,
 * before the `DAV:unbind` an overwrite asks for, and before the transfer
 * itself — so a message sent there would go out for a request answered `412`,
 * about a resource that never arrived. The sending waits for
 * {@see \DavServices\Dav\Event\AfterCopy} and
 * {@see \DavServices\Dav\Event\AfterMove}, which that method raises only where
 * the transfer carried.
 *
 * 📌 Rejected is the reading that asks §6.2.2's and §6.2.3's privileges at
 * that later seam too. §6.2.2 wants the privilege "in order to be allowed to
 * create, modify, or delete scheduling object resources in a way that will
 * trigger the CalDAV server to deliver scheduling messages", so a refusal
 * after the resource is already at the destination would refuse something that
 * has happened. They are asked where §3.2.3.4's note (2) already asks them,
 * at the `Before…` seam — and RFC 4918 §10.6 puts authorization in front of
 * every conditional header anyway: "The server MUST do authorization checks
 * before checking this or any conditional header."
 *
 * 📌 Rejected is the reading that gives §3.2.3.1's table to each member of a
 * collection carried into a calendar. Note (1) applies the rules "for the
 * destination of the COPY request", which is the one path the `Destination`
 * header names, and that table knows only `None`, "Calendar object resource"
 * and "Scheduling object resource" — it has no row for a collection, because
 * a `PUT` makes none. §3.2.3.2 is where a collection does get a sentence of
 * its own, "the Remove operation on all scheduling object resources contained
 * in the calendar collection", and §3.2.3.1 was given no such sentence.
 *
 * 📌 Rejected is the reading that an overwrite inside a calendar owes a
 * cancellation — the question
 * {@see \DavServices\Dav\Method\Transfer::makeRoom()} wrote down and left
 * open. Both tables answer it where they say `None`: a `MOVE` from one
 * calendar collection to another is `None` however much it destroys at the
 * destination, and a `COPY` between them is note (2)'s MAY and "otherwise,
 * None". Only note (1)'s row reaches §3.2.3.1, and there the overwrite is the
 * table's own first column.
 */
#[CoversClass(Scheduling::class)]
#[CoversClass(Whereabouts::class)]
#[CoversClass(LocalTransport::class)]
#[CoversClass(DeliveryStatus::class)]
final class ATransferThatLeftNoStatusTest extends TestCase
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
        'dorothy' => ['mailto:dorothy@example.com'],
    ];

    /** Where a transfer starts: a plain collection that is no calendar. */
    private const LOOSE = 'calendars/bernard/files/loose.ics';

    /** And where it ends: a member of Bernard's calendar collection. */
    private const FILED = 'calendars/bernard/work/filed.ics';

    private ?Tree $tree = null;

    private ?Server $server = null;

    /** @var array<string, MemoryCollection> */
    private array $stores = [];

    /** @var list<string> */
    private array $withheld = [];

    /**
     * Both methods note (1) is a row of.
     *
     * @return iterable<string, array{string}>
     */
    public static function bothTransfers(): iterable
    {
        yield 'COPY' => ['COPY'];

        yield 'MOVE' => ['MOVE'];
    }

    /**
     * The two rows of each table that are not note (1), named by the source
     * the transfer starts from.
     *
     * @return iterable<string, array{string}>
     */
    public static function sourcesThatAreNotNoteOne(): iterable
    {
        yield 'a calendar collection' => ['calendars/bernard/work/mine.ics'];

        yield 'a plain folder inside one' => ['calendars/bernard/work/archive/mine.ics'];
    }

    /**
     * **An event carried into a calendar invites its attendees** — §3.2.3.1's
     * second row, Create, reached through note (1).
     */
    #[DataProvider('bothTransfers')]
    public function testAnEventCarriedIntoACalendarInvitesItsAttendees(string $method): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(201, $this->ask($method, self::LOOSE, self::FILED));

        self::assertStringContainsString(
            "METHOD:REQUEST\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
    }

    /**
     * **And §3.2.9's status is written back onto the resource that arrived**,
     * which is what §3.2.3.1's rules do to it: "This will result in the created
     * calendar object resource differing from the calendar data sent in the
     * HTTP request."
     */
    #[DataProvider('bothTransfers')]
    public function testTheStatusOfThatDeliveryIsWrittenOntoTheStoredResource(string $method): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(201, $this->ask($method, self::LOOSE, self::FILED));

        self::assertStringContainsString(
            'ATTENDEE;SCHEDULE-STATUS=1.2:mailto:cyrus@example.com',
            $this->theStoredObject(self::FILED),
        );
    }

    /**
     * **A `MOVE` takes the resource with it**, so what the status is written on
     * is the one copy there is.
     */
    public function testAMoveLeavesNothingBehindAtTheSource(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(201, $this->ask('MOVE', self::LOOSE, self::FILED));

        self::assertSame([], $this->namesIn('calendars/bernard/files'));
        self::assertSame(['archive', 'handled', 'mine.ics', 'filed.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **Something that is nobody's scheduling object invites nobody**, which
     * is the table's first row: §3.1 wants an `ORGANIZER` "present and set in
     * all the calendar components" before any of this applies.
     */
    public function testACalendarObjectThatSchedulesNothingInvitesNobody(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->anEvent('SUMMARY:Alone'));

        self::assertSame(201, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertStringNotContainsString('SCHEDULE-STATUS', $this->theStoredObject(self::FILED));
    }

    /**
     * **And nothing of this server's is written on it either**, which is
     * §3.2.1.1's sentence read the other way about: a stored resource differs
     * from what the request carried because a status went on it — "This will
     * result in the created calendar object resource differing from the
     * calendar data sent in the HTTP request" — so a row that stamps nothing
     * has nothing to differ by. **The folding is what shows it.** RFC 5545
     * §3.1 has it that "Lines of text SHOULD NOT be longer than 75 octets",
     * which is how this server writes them, so a longer line that is still
     * whole at the destination is one it never wrote: what a client puts in a
     * resource this server has no part in stays its own.
     */
    public function testACalendarObjectResourceIsLeftAsItArrived(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->aLongLinedEvent());

        self::assertSame(201, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame($this->aLongLinedEvent(), $this->theRawResourceAt(self::FILED));
    }

    /**
     * **And so is the one a cancellation went out over**, the Remove row being
     * where this is easiest to get wrong: a message does go, and §3.2.1.3 asks
     * for no `SCHEDULE-STATUS` all the same — what the resource has become
     * carries nothing to put one on.
     */
    public function testAndSoIsTheOneACancellationWentOutOver(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->aLongLinedEvent());
        $this->put('calendars/bernard/work', 'filed.ics', $this->theEvent());

        self::assertSame(204, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertStringContainsString(
            "METHOD:CANCEL\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
        self::assertSame($this->aLongLinedEvent(), $this->theRawResourceAt(self::FILED));
    }

    /**
     * **What was only a calendar object resource is the same Create**, the
     * table's fourth row: there is nothing to compare an invitation against,
     * so every attendee is told as though for the first time.
     */
    public function testWhatWasOnlyACalendarObjectIsTheSameCreate(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());
        $this->put('calendars/bernard/work', 'filed.ics', $this->anEvent('SUMMARY:Alone'));

        self::assertSame(204, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertStringContainsString(
            "METHOD:REQUEST\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
    }

    /**
     * **And a Modify is measured against what was there**, the table's last
     * row — so an attendee the arriving resource no longer names is told the
     * one thing a `REQUEST` cannot say. §3.2.1.2's table has that cell as a
     * `CANCEL`, and this is the case that shows the existing resource was read
     * before the overwrite destroyed it.
     */
    public function testAnAttendeeTheArrivingResourceDroppedIsCancelledOn(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());
        $this->put('calendars/bernard/work', 'filed.ics', $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\n"
            . 'ATTENDEE:mailto:dorothy@example.com',
        ));

        self::assertSame(204, $this->ask('MOVE', self::LOOSE, self::FILED));

        self::assertStringContainsString(
            "METHOD:CANCEL\r\n",
            $this->theOneResourceIn('calendars/dorothy/inbox'),
        );
        self::assertStringContainsString(
            "METHOD:REQUEST\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
    }

    /**
     * **An event that stops being one cancels**, the table's fifth row: the
     * Remove operation, which §3.2.1.3 makes the whole-event cancellation to
     * everybody on the list.
     */
    #[DataProvider('bothTransfers')]
    public function testAnEventThatStopsBeingOneCancels(string $method): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->anEvent('SUMMARY:Alone'));
        $this->put('calendars/bernard/work', 'filed.ics', $this->theEvent());

        self::assertSame(204, $this->ask($method, self::LOOSE, self::FILED));

        self::assertStringContainsString(
            "METHOD:CANCEL\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
    }

    /**
     * **An attendee's own copy carried in replies to the organizer** — the
     * same two Create rows read by §3.2.2.2 instead of §3.2.1.1, "scheduling
     * object resource" being either kind (§3.1).
     */
    public function testAnAttendeesCopyCarriedInRepliesToTheOrganizer(): void
    {
        $this->given();
        $this->put('calendars/cyrus/files', 'loose.ics', $this->theAnsweredCopy());

        self::assertSame(
            201,
            $this->ask('COPY', 'calendars/cyrus/files/loose.ics', 'calendars/cyrus/work/filed.ics'),
        );

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertStringContainsString('PARTSTAT=ACCEPTED', $message);
        self::assertStringContainsString(
            'ORGANIZER;SCHEDULE-STATUS=1.2:mailto:bernard@example.com',
            $this->theStoredObject('calendars/cyrus/work/filed.ics'),
        );
    }

    /**
     * **And every instance it answers travels in that one message**, which is
     * §3.2.6's MUST about "delivering scheduling messages for recurring
     * calendar components" and RFC 5546 §3.2.3's `VEVENT | 1+` for a `REPLY`.
     * A copy answered on the series and on one overridden instance answers two
     * things, and a reply carrying one of them would leave the organizer told
     * the opposite of what the attendee wrote.
     */
    public function testEveryInstanceThatCopyAnswersIsInTheReply(): void
    {
        $this->given();
        $this->put('calendars/cyrus/files', 'loose.ics', $this->aCopyAnsweredTwice());

        self::assertSame(
            201,
            $this->ask('COPY', 'calendars/cyrus/files/loose.ics', 'calendars/cyrus/work/filed.ics'),
        );

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertSame(2, substr_count($message, "BEGIN:VEVENT\r\n"));
        self::assertStringContainsString('PARTSTAT=ACCEPTED', $message);
        self::assertStringContainsString('PARTSTAT=DECLINED', $message);
        self::assertStringContainsString('RECURRENCE-ID:20261102T100000Z', $message);
    }

    /**
     * **And an answer over an earlier one replies once**, the table's last row
     * read by §3.2.2.3 — which is where the resource that was at the
     * destination decides what is new about the one arriving.
     */
    public function testAnAnsweredCopyOverAnUnansweredOneRepliesToTheOrganizer(): void
    {
        $this->given();
        $this->put('calendars/cyrus/files', 'loose.ics', $this->theAnsweredCopy());
        $this->put('calendars/cyrus/work', 'filed.ics', $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:cyrus@example.com',
        ));

        self::assertSame(
            204,
            $this->ask('COPY', 'calendars/cyrus/files/loose.ics', 'calendars/cyrus/work/filed.ics'),
        );

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertStringContainsString('PARTSTAT=ACCEPTED', $message);
    }

    /**
     * **And one that stops being one declines**, §3.2.2.4 being the Remove
     * this side of the exchange owes.
     */
    public function testAnAttendeesCopyThatStopsBeingOneDeclines(): void
    {
        $this->given();
        $this->put('calendars/cyrus/files', 'loose.ics', $this->anEvent('SUMMARY:Alone'));
        $this->put('calendars/cyrus/work', 'filed.ics', $this->theAnsweredCopy());

        self::assertSame(
            204,
            $this->ask('MOVE', 'calendars/cyrus/files/loose.ics', 'calendars/cyrus/work/filed.ics'),
        );

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertStringContainsString('PARTSTAT=DECLINED', $message);
    }

    /**
     * **And §8.1's header turns that reply off here too**, the table being the
     * operation and not the method: "set to the value "F" (false), the server
     * MUST NOT send a scheduling message as part of its normal scheduling
     * operation processing."
     */
    public function testTheHeaderTurnsThatReplyOff(): void
    {
        $this->given();
        $this->put('calendars/cyrus/files', 'loose.ics', $this->anEvent('SUMMARY:Alone'));
        $this->put('calendars/cyrus/work', 'filed.ics', $this->theAnsweredCopy());

        self::assertSame(204, $this->ask(
            'MOVE',
            'calendars/cyrus/files/loose.ics',
            'calendars/cyrus/work/filed.ics',
            ['Schedule-Reply' => 'F'],
        ));

        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * **A source already under a calendar is not this row at all**, whichever
     * of the two tables is read: §3.2.3.3 has `None` and note (2) there, and
     * §3.2.3.4 has note (2) and `None`. A plain folder inside a calendar is
     * inside it (RFC 4791 §4.2 with §4.1), so filing an event one level up is
     * not carrying it in from outside.
     */
    #[DataProvider('sourcesThatAreNotNoteOne')]
    public function testASourceAlreadyUnderACalendarInvitesNobody(string $from): void
    {
        $this->given();

        self::assertSame(201, $this->ask('MOVE', $from, self::FILED));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertStringNotContainsString('SCHEDULE-STATUS', $this->theStoredObject(self::FILED));
    }

    /**
     * **And a destination outside every calendar is not either**, which is the
     * first row of both tables.
     */
    public function testADestinationOutsideEveryCalendarInvitesNobody(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(
            201,
            $this->ask('COPY', self::LOOSE, 'calendars/bernard/files/second.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **A calendar this server names no owner of holds no scheduling object
     * resources**, §3.1 deciding both kinds by comparing against "one of the
     * calendar user addresses of the owner of the calendar collection".
     */
    public function testACalendarThatNamesNoOwnerInvitesNobody(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(
            201,
            $this->ask('COPY', self::LOOSE, 'calendars/nobody/work/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **And something no server can read as a calendar object resource is
     * neither of the table's two kinds**, so the row it lands in is `None`.
     */
    public function testSomethingThatIsNoCalendarObjectInvitesNobody(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', 'not a calendar object at all');

        self::assertSame(201, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **A collection carried into a calendar is no row of that table either**,
     * which is 📌 above: note (1) applies §3.2.3.1's rules "for the destination
     * of the COPY request", and the destination here is a collection — a kind
     * that table does not name.
     */
    public function testACollectionCarriedIntoACalendarInvitesNobody(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(
            201,
            $this->ask('COPY', 'calendars/bernard/files', 'calendars/bernard/work/carried'),
        );

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **Without §6.2.2's privilege the transfer is refused and nothing
     * moves**, which is why that question is asked before the transfer and not
     * after it: "in order to be allowed to create, modify, or delete
     * scheduling object resources in a way that will trigger the CalDAV server
     * to deliver scheduling messages to 'Attendees'".
     */
    #[DataProvider('bothTransfers')]
    public function testWithoutTheInvitePrivilegeNothingIsCarriedIn(string $method): void
    {
        $this->given([Privileges::SEND_INVITE]);
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());

        self::assertSame(403, $this->ask($method, self::LOOSE, self::FILED));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['archive', 'handled', 'mine.ics'], $this->namesIn('calendars/bernard/work'));
        self::assertSame(['loose.ics'], $this->namesIn('calendars/bernard/files'));
    }

    /**
     * **And without §6.2.3's, an attendee's copy is not carried in either** —
     * the privilege that "controls the sending of scheduling messages by
     * 'Attendees'".
     */
    public function testWithoutTheReplyPrivilegeNoAnsweredCopyIsCarriedIn(): void
    {
        $this->given([Privileges::SEND_REPLY]);
        $this->put('calendars/cyrus/files', 'loose.ics', $this->theAnsweredCopy());

        self::assertSame(
            403,
            $this->ask('COPY', 'calendars/cyrus/files/loose.ics', 'calendars/cyrus/work/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame([], $this->namesIn('calendars/cyrus/work'));
    }

    /**
     * **And an organizer this server does not answer for is not refused
     * either** — §7.1's `CLIENT`, which is "no special processing of the
     * resource": there is no `REPLY` for §6.2.3's privilege to guard, so the
     * transfer is none of that section's business.
     */
    public function testACopyAnsweringNoOrganizerThisServerRepliesToIsNotRefused(): void
    {
        $this->given([Privileges::SEND_REPLY]);
        $this->put('calendars/cyrus/files', 'loose.ics', $this->anEvent(
            "ORGANIZER;SCHEDULE-AGENT=CLIENT:mailto:bernard@example.com\r\n"
            . 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com',
        ));

        self::assertSame(
            201,
            $this->ask('COPY', 'calendars/cyrus/files/loose.ics', 'calendars/cyrus/work/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame(['filed.ics'], $this->namesIn('calendars/cyrus/work'));
    }

    /**
     * **And neither is a copy that answers nothing the organizer has not been
     * told.** §3.2.2.3 keys both of its MUSTs to a change: the server replies
     * where an attendee "changes one or more 'PARTSTAT' iCalendar property
     * values on any component" or "adds an 'EXDATE' property value to
     * effectively remove a recurrence instance". So a copy carrying the answer
     * the destination carried already sets no `REPLY` off, and §6.2.3 wants
     * its privilege only of a write "in a way that will trigger the CalDAV
     * server to deliver scheduling message replies". The privilege is
     * withheld here to say so: were the overwritten resource not read, this
     * transfer would be refused for a message nobody is sending.
     */
    public function testACopyThatAnswersNothingNewIsNotRefusedEither(): void
    {
        $this->given([Privileges::SEND_REPLY]);
        $this->put('calendars/cyrus/files', 'loose.ics', $this->theAnsweredCopy());
        $this->put('calendars/cyrus/work', 'filed.ics', $this->theAnsweredCopy());

        self::assertSame(
            204,
            $this->ask('COPY', 'calendars/cyrus/files/loose.ics', 'calendars/cyrus/work/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * **And a transfer whose Remove row cancels is refused without §6.2.2's
     * privilege**, that section naming the deletion beside the other two: "to
     * create, modify, or delete scheduling object resources in a way that will
     * trigger".
     */
    public function testWithoutThatPrivilegeNoRemovalIsCarriedInEither(): void
    {
        $this->given([Privileges::SEND_INVITE]);
        $this->put('calendars/bernard/files', 'loose.ics', $this->anEvent('SUMMARY:Alone'));
        $this->put('calendars/bernard/work', 'filed.ics', $this->theEvent());

        self::assertSame(403, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertStringContainsString(
            'ATTENDEE:mailto:cyrus@example.com',
            $this->theStoredObject(self::FILED),
        );
    }

    /**
     * **A transfer that triggers nothing is not refused**, "in a way that will
     * trigger" being a condition and not decoration: a calendar object
     * resource nobody is on sets nothing off, so neither privilege is wanted.
     */
    public function testATransferThatTriggersNothingIsNotRefused(): void
    {
        $this->given([Privileges::SEND_INVITE, Privileges::SEND_REPLY]);
        $this->put('calendars/bernard/files', 'loose.ics', $this->anEvent('SUMMARY:Alone'));

        self::assertSame(201, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame(['archive', 'handled', 'mine.ics', 'filed.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **And neither is a removal that cancels nothing**, the Remove row where
     * what was there was nobody's scheduling object.
     */
    public function testARemovalThatCancelsNothingIsNotRefused(): void
    {
        $this->given([Privileges::SEND_INVITE, Privileges::SEND_REPLY]);
        $this->put('calendars/bernard/files', 'loose.ics', $this->anEvent('SUMMARY:Alone'));
        $this->put('calendars/bernard/work', 'filed.ics', $this->anEvent('SUMMARY:Quiet'));

        self::assertSame(204, $this->ask('COPY', self::LOOSE, self::FILED));
    }

    /**
     * **And an event only its owner attends is not refused either**, §3.2.1's
     * MUST NOT leaving nobody for it to be sent to: "the server MUST NOT send
     * a scheduling message to the 'Attendee' that matches the 'Organizer'".
     * This is the Create row that triggers nothing, where the row above is the
     * Remove row that does the same.
     */
    public function testAnEventOnlyItsOwnerAttendsIsNotRefused(): void
    {
        $this->given([Privileges::SEND_INVITE, Privileges::SEND_REPLY]);
        $this->put('calendars/bernard/files', 'loose.ics', $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE:mailto:bernard@example.com',
        ));

        self::assertSame(201, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame(
            ['archive', 'handled', 'mine.ics', 'filed.ics'],
            $this->namesIn('calendars/bernard/work'),
        );
    }

    /**
     * **§3.2.1's SHOULD refuses the transfer as it refuses the `PUT`**, and
     * for the same reason: an organizer does not answer for their attendees.
     * §3.2.4.3 is the code, and without this a client could set a foreign
     * `PARTSTAT` by carrying a file in that a `PUT` would have been refused.
     */
    public function testATransferThatAnswersForSomebodyElseIsRefused(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com',
        ));

        self::assertSame(403, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame(['archive', 'handled', 'mine.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * **But an answer that was already at the destination is nobody setting
     * one.** §3.2.1's SHOULD is about "any attempt to set the 'PARTSTAT'
     * iCalendar property parameter value of the 'ATTENDEE' iCalendar property
     * of other users", and a `PARTSTAT` the overwritten resource carried
     * already is one this transfer leaves where it was. Read as though the
     * destination had been empty, the very same transfer would be refused for
     * what does not change — which is what makes this the case that the
     * table's first column is read for.
     */
    public function testAnAnswerTheDestinationAlreadyHeldIsNotBeingSet(): void
    {
        $this->given();
        $answered = $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com',
        );
        $this->put('calendars/bernard/files', 'loose.ics', $answered);
        $this->put('calendars/bernard/work', 'filed.ics', $answered);

        self::assertSame(204, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertStringContainsString(
            "METHOD:REQUEST\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
    }

    /**
     * **Nothing is sent where the transfer fails**, which is the whole reason
     * the question is asked at one seam and the sending done at the other: a
     * store that would not take the resource leaves the destination as it was,
     * and an attendee invited to an event that is nowhere could never be put
     * right.
     */
    public function testNothingIsSentWhereTheTransferFails(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());
        $this->theCollection('calendars/bernard/work')->refuseCreation();

        self::assertSame(403, $this->ask('COPY', self::LOOSE, self::FILED));

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **And what a transfer refused after that reading read is not used by the
     * next one.** The reading happens at the `Before…` seam and the sending at
     * the other, and between the two stand RFC 4918 §10.6's `412`, the
     * `DAV:unbind` an overwrite asks for, and the transfer itself — so a note
     * can be left behind, and a later transfer to the same path whose row says
     * `None` has to clear it to mean `None`.
     *
     * **Refused by `Overwrite: F`**, which is the refusal that lies past the
     * reading and still leaves both collections able to take the next request:
     * "If a COPY or MOVE is not performed due to the value of the Overwrite
     * header, the method MUST fail with a 412 (Precondition Failed) status
     * code." Nothing is rebuilt in between, a note being a note only while the
     * plugin that took it lives.
     */
    public function testARefusedTransferLeavesNothingForATransferThatOwesNothing(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());
        $this->put('calendars/bernard/work', 'filed.ics', $this->theEvent());

        self::assertSame(412, $this->ask('COPY', self::LOOSE, self::FILED, ['Overwrite' => 'F']));
        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));

        self::assertSame(
            204,
            $this->ask('MOVE', 'calendars/bernard/work/archive/mine.ics', self::FILED),
        );

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
        self::assertSame([], $this->namesIn('calendars/bernard/work/archive'));
    }

    /**
     * **A backend that made a collection of what it was given tells nobody.**
     * `ICopyTarget` promises this server that the backend can do the work and
     * says nothing about what it ends up with, so what §3.2.3.1's table is
     * about has to be read back rather than assumed — and that table has no row
     * for a collection.
     */
    public function testABackendThatMadeACollectionOfItInvitesNobody(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());
        $this->theHandledFolder()->makesACollectionOfAFile();

        self::assertSame(
            201,
            $this->ask('COPY', self::LOOSE, 'calendars/bernard/work/handled/filed.ics'),
        );

        self::assertSame([], $this->namesIn('calendars/bernard/work/handled/filed.ics'));
        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **And neither does one that stored something else**, which is the same
     * surprise one layer down: there is a resource at the destination, and what
     * it holds is neither of §3.1's two kinds.
     */
    public function testABackendThatStoredSomethingElseInvitesNobody(): void
    {
        $this->given();
        $this->put('calendars/bernard/files', 'loose.ics', $this->theEvent());
        $this->theHandledFolder()->writesSomethingElse('not a calendar object at all');

        self::assertSame(
            201,
            $this->ask('MOVE', self::LOOSE, 'calendars/bernard/work/handled/filed.ics'),
        );

        self::assertSame(
            'not a calendar object at all',
            $this->theStoredObject('calendars/bernard/work/handled/filed.ics'),
        );
        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * The request, and the status it was answered with.
     *
     * @param array<string, string> $headers
     */
    private function ask(string $method, string $from, string $to, array $headers = []): int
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
     * The same meeting as Cyrus keeps it, with his answer on it — so storing
     * it in his own calendar replies to the organizer.
     */
    private function theAnsweredCopy(): string
    {
        return $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com',
        );
    }

    /**
     * The same meeting again, held daily and answered twice: accepted for the
     * series, declined for the one instance that was moved.
     */
    private function aCopyAnsweredTwice(): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nDTSTART:20261102T110000Z\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=DECLINED:mailto:cyrus@example.com\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
    }

    /**
     * An event nobody schedules whose `SUMMARY` is one content line of 128
     * octets: longer than RFC 5545 §3.1 would have this server write, and a
     * line a client may hand it whole all the same.
     */
    private function aLongLinedEvent(): string
    {
        return $this->anEvent('SUMMARY:' . str_repeat('a', 120));
    }

    /**
     * One event carrying those properties.
     */
    private function anEvent(string $properties, string $uid = '1'): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . 'BEGIN:VEVENT' . "\r\nUID:" . $uid . "\r\nDTSTAMP:20261101T090000Z\r\n"
            . "DTSTART:20261101T100000Z\r\n"
            . $properties . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * Puts something into one of the collections, past every seam.
     */
    private function put(string $path, string $name, string $content): void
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
     * The folder inside Bernard's calendar whose backend does transfers itself
     * (R-TREE-06), so that what ends up at the destination is its choice.
     */
    private function theHandledFolder(): MemoryTransferCollection
    {
        $folder = $this->theCollection('calendars/bernard/work/handled');

        self::assertInstanceOf(MemoryTransferCollection::class, $folder);

        return $folder;
    }

    /**
     * The one resource in that collection.
     */
    private function theOneResourceIn(string $path): string
    {
        $names = $this->namesIn($path);
        $name = $names[0] ?? self::fail(sprintf('Nothing in "%s".', $path));

        self::assertCount(1, $names);

        return $this->theStoredObject(Path::join($path, $name));
    }

    /**
     * What is stored at that path, with RFC 5545 §3.1's folding undone so that
     * a parameter can be looked for whole.
     */
    private function theStoredObject(string $path): string
    {
        return str_replace("\r\n ", '', $this->theRawResourceAt($path));
    }

    /**
     * And what is stored there byte for byte, folding and all, for the rows
     * that are to leave it exactly as it came.
     */
    private function theRawResourceAt(string $path): string
    {
        $node = ($this->tree ?? self::fail('No tree.'))->node($path);

        self::assertInstanceOf(IFile::class, $node);

        $content = $node->get();

        return is_string($content)
            ? $content
            : self::fail('The double keeps its content as a string.');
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
     * Bernard organises, Cyrus and Dorothy attend. Each of them has a calendar
     * collection and an Inbox; Bernard and Cyrus have an Outbox as well, which
     * is where §6.2.2 and §6.2.3 have their privileges granted. Bernard's
     * calendar holds a plain folder, which RFC 4791 §4.2 allows and which both
     * tables have to be read against, and a calendar nobody owns stands beside
     * them.
     *
     * @param list<string> $withheld What whoever manages access will not grant
     */
    private function given(array $withheld = []): void
    {
        $users = new MemoryCalendarUserBackend(self::ADDRESSES);
        $events = new EventEmitter();

        $this->withheld = $withheld;

        $events->on(PropertiesRequested::class, static function (PropertiesRequested $event) use ($users): void {
            self::answer($event, $users);
        });

        $events->on(PrivilegeNeeded::class, function (PrivilegeNeeded $event): void {
            if (in_array($event->privilege(), $this->withheld, true)) {
                $event->refuseWith(new Forbidden('Not granted: ' . $event->privilege()));
            }
        });

        $this->stores = [
            'calendars/bernard/work' => new MemoryCollection('work'),
            'calendars/bernard/work/archive' => new MemoryCollection('archive'),
            'calendars/bernard/work/handled' => new MemoryTransferCollection('handled'),
            'calendars/bernard/inbox' => new MemoryCollection('inbox'),
            'calendars/bernard/files' => new MemoryCollection('files'),
            'calendars/cyrus/work' => new MemoryCollection('work'),
            'calendars/cyrus/inbox' => new MemoryCollection('inbox'),
            'calendars/cyrus/files' => new MemoryCollection('files'),
            'calendars/dorothy/work' => new MemoryCollection('work'),
            'calendars/dorothy/inbox' => new MemoryCollection('inbox'),
            'calendars/nobody/work' => new MemoryCollection('work'),
        ];

        $this->theCollection('calendars/bernard/work')->add($this->theCollection('calendars/bernard/work/archive'));
        $this->theCollection('calendars/bernard/work')->add($this->theCollection('calendars/bernard/work/handled'));
        $this->put('calendars/bernard/work', 'mine.ics', $this->theEvent());
        $this->put('calendars/bernard/work/archive', 'mine.ics', $this->theEvent());

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))
                    ->add((new MemoryCollection('bernard'))
                        ->add(Calendar::of($this->theCollection('calendars/bernard/work')))
                        ->add(Inbox::of($this->theCollection('calendars/bernard/inbox')))
                        ->add(Outbox::of(new MemoryCollection('outbox')))
                        ->add($this->theCollection('calendars/bernard/files')))
                    ->add((new MemoryCollection('cyrus'))
                        ->add(Calendar::of($this->theCollection('calendars/cyrus/work')))
                        ->add(Inbox::of($this->theCollection('calendars/cyrus/inbox')))
                        ->add(Outbox::of(new MemoryCollection('outbox')))
                        ->add($this->theCollection('calendars/cyrus/files')))
                    ->add((new MemoryCollection('dorothy'))
                        ->add(Calendar::of($this->theCollection('calendars/dorothy/work')))
                        ->add(Inbox::of($this->theCollection('calendars/dorothy/inbox'))))
                    ->add((new MemoryCollection('nobody'))
                        ->add(Calendar::of($this->theCollection('calendars/nobody/work')))))
                ->add((new MemoryCollection('principals'))
                    ->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))
                    ->add(new Principal(new PrincipalInfo('cyrus', 'Cyrus')))
                    ->add(new Principal(new PrincipalInfo('dorothy', 'Dorothy')))),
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
     * answers them. The calendar under `nobody` is the one exception: nothing
     * names an owner there, because no such principal is in the tree.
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
