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
use DavServices\CalDav\Schedule\Answer;
use DavServices\CalDav\Schedule\Inbox;
use DavServices\CalDav\Schedule\LocalTransport;
use DavServices\CalDav\Schedule\SchedulingObject;
use DavServices\CalDav\Schedule\Whereabouts;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\AfterUnbind;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\BeforeUnbind;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\Method\Delete;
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
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for what an attendee's removal sends (RFC 6638 §3.2.2.4 with
 * §8.1). R-CAL-32.
 *
 * Measured on `6e9bd55` against an attendee's copy in the attendee's own
 * calendar, organised by somebody else:
 *
 * | Request | messages in the organizer's Inbox |
 * |---|---|
 * | `DELETE`, no header | **none** |
 * | `DELETE` with `Schedule-Reply: T` | **none** |
 * | `DELETE` with `Schedule-Reply: F` | none |
 * | `DELETE`, `ORGANIZER;SCHEDULE-AGENT=CLIENT` | none |
 * | `DELETE` of the organizer's own event (control) | one `CANCEL` |
 *
 * The `DELETE` is answered `204` each time, so the removal happens and only
 * the reply never goes. Two of the five look right and are right by accident:
 * `If-Range`'s lesson again — a field nobody reads answers the same whatever
 * it says, so the row for `F` proves nothing until the row for `T` works.
 *
 * **What is owed**, §8.1:
 *
 * > When an "Attendee" removes a scheduling object resource as per Section
 * > 3.2.2.4, and the Schedule-Reply header is set to the value "T" (true) or
 * > is not present, the server MUST send an appropriate reply scheduling
 * > message with the "Attendee's" "PARTSTAT" iCalendar property parameter
 * > value set to "DECLINED" as part of its normal scheduling operation
 * > processing.
 * >
 * > When the Schedule-Reply header is set to the value "F" (false), the server
 * > MUST NOT send a scheduling message as part of its normal scheduling
 * > operation processing.
 *
 * **Why it matters to the organizer**: without the reply, an attendee who
 * deletes an invitation leaves the organizer's copy saying they are still
 * expected — `NEEDS-ACTION` or, worse, the `ACCEPTED` they had answered
 * before. The organizer plans a room for somebody who has left, and nothing
 * on either side says so.
 *
 * **Which requests are a removal** is §3.2.3.2 for the one door and §3.2.3.1's
 * table for the other: "Scheduling object resource | Calendar object resource
 * | Remove". So a `PUT` that strips the scheduling properties off an
 * attendee's copy is the same operation as a `DELETE` of it, and owes the same
 * reply.
 *
 * 📌 Rejected is the reading that keeps §8.1's header to the `DELETE`, which
 * is the door its last paragraph describes ("when an "Attendee" deletes a
 * scheduling object resource"). The two MUSTs above are keyed to "removes a
 * scheduling object resource as per Section 3.2.2.4", and that section's table
 * is the Remove operation — whichever request performed it.
 *
 * 📌 Rejected is the reading that lets any value but `T` turn the reply off.
 * §8.1's grammar has two values — `Schedule-Reply = "Schedule-Reply" ":" ("T"
 * | "F")` — and the MUST NOT is keyed to the header being "set to the value
 * 'F' (false)". A value the grammar does not have is set to neither, and this
 * server answers it the way it already answers the other `T`-or-`F` header of
 * this protocol: RFC 4918 §10.6's `Overwrite`, which
 * {@see \DavServices\Dav\Method\Transfer} refuses with `400` where it says
 * something else. Guessing would be the worse half of the trade: a client that
 * wrote `Schedule-Reply: false` for privacy's sake and had the reply sent
 * anyway cannot take it back, while a `400` costs it one corrected request.
 */
#[CoversClass(Scheduling::class)]
#[CoversClass(Answer::class)]
#[CoversClass(Whereabouts::class)]
#[CoversClass(LocalTransport::class)]
final class ARemovalNobodyRepliedToTest extends TestCase
{
    private const NS = 'urn:ietf:params:xml:ns:caldav';

    private const HOME_SET = '{' . self::NS . '}calendar-home-set';

    private const ADDRESS_SET = '{' . self::NS . '}calendar-user-address-set';

    private const OWNER = '{DAV:}owner';

    private const HREF = '{DAV:}href';

    private const ADDRESSES = [
        'bernard' => ['mailto:bernard@example.com'],
        'cyrus' => ['mailto:cyrus@example.com'],
    ];

    /** Cyrus's own copy of an event Bernard organises. */
    private const THEIRS = 'calendars/cyrus/work/theirs.ics';

    private ?Tree $tree = null;

    private ?Server $server = null;

    private ?Scheduling $plugin = null;

    /** @var array<string, MemoryCollection> */
    private array $stores = [];

    /**
     * The values that leave the reply where §8.1 puts it by default: "set to
     * the value 'T' (true) or is not present".
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function headersThatAskForTheReply(): iterable
    {
        yield 'no header at all' => [[]];

        yield 'T' => [['Schedule-Reply' => 'T']];

        yield 't' => [['Schedule-Reply' => 't']];
    }

    /**
     * The two ways of saying `F`, which RFC 4918 §10.6's header is read the
     * same way: the grammar's literals are letters, not spellings.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function headersThatTurnItOff(): iterable
    {
        yield 'F' => [['Schedule-Reply' => 'F']];

        yield 'f' => [['Schedule-Reply' => 'f']];
    }

    /**
     * **§8.1's first MUST**: the organizer is told the attendee declined.
     *
     * RFC 5546 §3.2.3 is what a `REPLY` looks like, and the one thing §8.1
     * names of it is the parameter.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('headersThatAskForTheReply')]
    public function testTheOrganizerIsToldTheAttendeeDeclined(array $headers): void
    {
        $this->given();

        self::assertSame(204, $this->delete(self::THEIRS, $headers));

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertStringContainsString('PARTSTAT=DECLINED', $message);
        self::assertStringContainsString('mailto:cyrus@example.com', $message);
    }

    /**
     * **§8.1's second MUST**: and `F` means nothing goes at all. The removal
     * still happens — that is the whole point of the header, which is there
     * "to indicate to a server whether or not a scheduling operation ought to
     * occur".
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('headersThatTurnItOff')]
    public function testTheHeaderTurnsTheReplyOff(array $headers): void
    {
        $this->given();

        self::assertSame(204, $this->delete(self::THEIRS, $headers));
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame([], $this->namesIn('calendars/cyrus/work'));
    }

    /**
     * **A value the grammar does not have is refused**, and the resource stays
     * where it is. `Schedule-Reply = "Schedule-Reply" ":" ("T" | "F")` has two
     * values; a request that sends a third has asked for something this server
     * cannot carry out as asked.
     */
    public function testAValueTheGrammarDoesNotHaveIsRefused(): void
    {
        $this->given();

        self::assertSame(400, $this->delete(self::THEIRS, ['Schedule-Reply' => 'maybe']));
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame(['theirs.ics'], $this->namesIn('calendars/cyrus/work'));
    }

    /**
     * **And it is refused only where it has something to decide.** The header
     * is about "an 'Attendee' removing a scheduling object resource"; a
     * removal of something else is no business of it, and a server that
     * refused that one would be refusing over a field with no bearing on the
     * request.
     */
    public function testTheSameValueIsIgnoredWhereNothingWouldHaveBeenSent(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/cyrus/work', 'lunch.ics', $this->anEvent('SUMMARY:Lunch'));

        self::assertSame(
            204,
            $this->delete('calendars/cyrus/work/lunch.ics', ['Schedule-Reply' => 'maybe']),
        );
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * **§3.2.2.4's second and third rows: no special processing.** §7.1's
     * `CLIENT` means "the client is handling scheduling messages with the
     * calendar user itself", and `NONE` means nobody is being told at all.
     * Here the parameter sits on the `ORGANIZER` property, which is the one
     * §3.2.2.4 names.
     */
    #[DataProvider('agentsThatSendNothing')]
    public function testAnOrganizerThisServerDoesNotReplyToIsNotTold(string $agent): void
    {
        $this->given();
        $this->inTheCalendar('calendars/cyrus/work', 'other.ics', $this->anEvent(
            'ORGANIZER;SCHEDULE-AGENT=' . $agent . ":mailto:bernard@example.com\r\n"
            . 'ATTENDEE:mailto:cyrus@example.com',
        ));

        self::assertSame(204, $this->delete('calendars/cyrus/work/other.ics'));
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function agentsThatSendNothing(): iterable
    {
        yield 'CLIENT' => ['CLIENT'];

        yield 'NONE' => ['NONE'];
    }

    /**
     * **The other door, §3.2.3.1's Remove row**: "Scheduling object resource |
     * Calendar object resource | Remove". A `PUT` that takes the scheduling
     * properties off the copy is the same operation as deleting it, and owes
     * the same reply.
     */
    public function testAPutThatStripsTheSchedulingPropertiesRepliesToo(): void
    {
        $this->given();

        self::assertSame(204, $this->put($this->anEvent('SUMMARY:Mine now'), self::THEIRS));

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertStringContainsString('PARTSTAT=DECLINED', $message);
    }

    /**
     * **And that door is held to the header too**, §8.1's MUST NOT being
     * keyed to the Remove operation rather than to the method that performed
     * it.
     */
    public function testThatPutIsHeldToTheHeaderToo(): void
    {
        $this->given();

        self::assertSame(
            204,
            $this->put($this->anEvent('SUMMARY:Mine now'), self::THEIRS, ['Schedule-Reply' => 'F']),
        );
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertStringContainsString('SUMMARY:Mine now', $this->theStoredObject(self::THEIRS));
    }

    /**
     * **A `PUT` that leaves it a scheduling object resource is no removal**,
     * which is the table's last row: Modify. What that sends is §3.2.2.3's
     * business, and an answer nobody changed sends nothing.
     */
    public function testAPutThatKeepsTheSchedulingPropertiesIsNoRemoval(): void
    {
        $this->given();

        self::assertSame(204, $this->put($this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\n"
            . 'SUMMARY:Still theirs',
        ), self::THEIRS));
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * **Nothing is sent where the removal itself did not happen.** The reply
     * goes out after the resource is gone, which is the same order the
     * cancellation of §3.2.1.3 keeps: a store that refuses the deletion would
     * otherwise have told the organizer that an attendee who is still on the
     * event has declined it.
     */
    public function testNothingIsSentWhereTheRemovalFails(): void
    {
        $this->given();

        $node = ($this->tree ?? self::fail('No tree.'))->node(self::THEIRS);

        self::assertInstanceOf(MemoryFile::class, $node);

        $node->refuseDeletion();

        self::assertSame(403, $this->delete(self::THEIRS));
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame(['theirs.ics'], $this->namesIn('calendars/cyrus/work'));
    }

    /**
     * **The reply names the instances the attendee was on**, §3.2.6's MUST
     * holding for every message about a recurring component, and RFC 5546
     * §3.2.3's constraint keeping a `RECURRENCE-ID` off the one about the
     * series: `Only if referring to an instance of a recurring calendar
     * component. Otherwise, it MUST NOT be present.`
     */
    public function testTheReplyNamesTheInstanceTheyHadAnOverrideFor(): void
    {
        $this->given();
        $this->inTheCalendar(
            'calendars/cyrus/work',
            'series.ics',
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:2\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:2\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261102T110000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
        );

        self::assertSame(204, $this->delete('calendars/cyrus/work/series.ics'));

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("RECURRENCE-ID:20261102T100000Z\r\n", $message);
        self::assertSame(2, substr_count($message, 'PARTSTAT=DECLINED'));
        self::assertStringNotContainsString('PARTSTAT=ACCEPTED', $message);
    }

    /**
     * **An attendee's copy of a series they are on only one instance of** says
     * so and no more: the master names somebody else, so the reply is about
     * the one instance.
     */
    public function testAnInstanceOnlyReplyNamesThatInstanceAlone(): void
    {
        $this->given();
        $this->inTheCalendar(
            'calendars/cyrus/work',
            'one.ics',
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:3\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:eric@example.net\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:3\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261102T110000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
        );

        self::assertSame(204, $this->delete('calendars/cyrus/work/one.ics'));

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertSame(1, substr_count($message, 'PARTSTAT=DECLINED'));
        self::assertStringContainsString("RECURRENCE-ID:20261102T100000Z\r\n", $message);
    }

    /**
     * **A copy that is one detached instance and nothing else** is still
     * declined, and the series it belongs to is not mentioned: there is no
     * master component here for a reply about the whole of it to be built
     * from. RFC 5545 §3.8.4.4 is what makes such a component a thing at all —
     * the `RECURRENCE-ID` "is used in conjunction with the "UID" and
     * "SEQUENCE" properties to identify a specific instance".
     */
    public function testACopyOfOneInstanceAloneIsStillDeclined(): void
    {
        $this->given();
        $this->inTheCalendar(
            'calendars/cyrus/work',
            'detached.ics',
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:4\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261102T110000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
        );

        self::assertSame(204, $this->delete('calendars/cyrus/work/detached.ics'));

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertSame(1, substr_count($message, 'PARTSTAT=DECLINED'));
        self::assertStringContainsString("RECURRENCE-ID:20261102T100000Z\r\n", $message);
    }

    /**
     * **An appointment nobody organises sends nothing**, §3.1 asking for an
     * `ORGANIZER` "present and set in all the calendar components" before any
     * of this applies.
     */
    public function testAnEventThatIsNobodysSchedulingObjectSendsNothing(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/cyrus/work', 'lunch.ics', $this->anEvent('SUMMARY:Lunch'));

        self::assertSame(204, $this->delete('calendars/cyrus/work/lunch.ics'));
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * **Two organizers in one resource send nothing either**, and this is the
     * case that tells §3.1's second kind from the mere presence of the
     * property: an attendee scheduling object resource wants the `ORGANIZER`
     * "present and set in all the calendar components to the same value", so a
     * master and an override that name different ones is no scheduling object
     * resource at all, however plainly the owner is an `ATTENDEE` on both.
     * {@see SchedulingObject::in()} answers null there, and the removal owes
     * nobody anything — there is no one address §4's delivery could take a
     * reply to.
     */
    public function testTwoOrganizersInOneResourceAreNobodysSchedulingObject(): void
    {
        $this->given();
        $this->inTheCalendar(
            'calendars/cyrus/work',
            'two.ics',
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:5\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:5\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261102T110000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nORGANIZER:mailto:eric@example.net\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
        );

        self::assertSame(204, $this->delete('calendars/cyrus/work/two.ics'));
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame(['theirs.ics'], $this->namesIn('calendars/cyrus/work'));
    }

    /**
     * **A removal nobody made a request for still replies**, which is what a
     * missing field means and not what a missing request means. §8.1 keys its
     * first MUST to a header "set to the value "T" (true) or is not present",
     * and the second of those two is what an application that removes a node
     * itself and emits the two events {@see \DavServices\Dav\Method\Delete}
     * emits has presented: no field at all.
     *
     * The emitter is this library's public seam, so this is a deployment and
     * not a contrivance: a nightly tidy-up that drops an attendee's copy owes
     * the organizer the same reply a `DELETE` of it would.
     */
    public function testARemovalWithNoRequestRepliesAsOneThatCarriedNoField(): void
    {
        $this->given();
        $this->aRemovalDrivenByTheApplication('calendars/cyrus/work/theirs.ics');

        $message = $this->theOneResourceIn('calendars/bernard/inbox');

        self::assertStringContainsString("METHOD:REPLY\r\n", $message);
        self::assertStringContainsString('PARTSTAT=DECLINED', $message);
    }

    /**
     * **And the request it was told about is the one it reads the field
     * from.** The field belongs to the request and the removal's seams carry a
     * path, so the plugin is handed the request as it begins — the keeping
     * {@see Scheduling::rememberTheRequest()} does, asked here from outside
     * the class as a deployment's emitter asks it.
     */
    public function testTheFieldIsReadFromTheRequestThePluginWasToldAbout(): void
    {
        $this->given();

        $this->thePlugin()->rememberTheRequest(new BeforeMethod(new Request(
            'DELETE',
            '/calendars/cyrus/work/theirs.ics',
            new Headers(['Schedule-Reply' => 'F']),
        )));

        $this->aRemovalDrivenByTheApplication('calendars/cyrus/work/theirs.ics');

        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
        self::assertSame([], $this->namesIn('calendars/cyrus/work'));
    }

    /**
     * **And the organizer's own removal still cancels** (§3.2.1.3). The two
     * operations are told apart by §3.1's two kinds, and this chunk adds the
     * second without touching the first.
     */
    public function testTheOrganizersOwnRemovalStillCancels(): void
    {
        $this->given();
        $this->inTheCalendar('calendars/bernard/work', 'mine.ics', $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\nATTENDEE:mailto:cyrus@example.com",
        ));

        self::assertSame(204, $this->delete('calendars/bernard/work/mine.ics'));

        self::assertStringContainsString(
            "METHOD:CANCEL\r\n",
            $this->theOneResourceIn('calendars/cyrus/inbox'),
        );
        self::assertSame([], $this->namesIn('calendars/bernard/inbox'));
    }

    /**
     * **The seam itself, asked directly**: every instance the calendar user is
     * on, and none they are not.
     */
    public function testTheSeamDeclinesEveryInstanceTheyAreOn(): void
    {
        $this->given();

        $node = ($this->tree ?? self::fail('No tree.'))->node(self::THEIRS);

        self::assertInstanceOf(IFile::class, $node);

        $object = CalendarObject::in($node->get());

        self::assertNotNull($object);

        $told = Answer::whatTheRemovalTells($object, ['mailto:cyrus@example.com']);

        self::assertCount(1, $told);
        self::assertSame([], Answer::whatTheRemovalTells($object, ['mailto:nobody@example.net']));
    }

    /**
     * The `DELETE` of that path, and the status it was answered with.
     *
     * @param array<string, string> $headers
     */
    private function delete(string $path, array $headers = []): int
    {
        return ($this->server ?? self::fail('No server.'))
            ->handle(new Request('DELETE', '/' . $path, new Headers($headers)))
            ->status();
    }

    /**
     * The `PUT` of that body, and the status it was answered with.
     *
     * @param array<string, string> $headers
     */
    private function put(string $body, string $path, array $headers = []): int
    {
        return ($this->server ?? self::fail('No server.'))
            ->handle(new Request('PUT', '/' . $path, new Headers($headers), body: new Body($body)))
            ->status();
    }

    /**
     * The removal an application performs itself: the node goes and the two
     * events go with it, exactly as `Dav\Method\Delete::removeOne()` emits
     * them — and no request is ever seen.
     */
    private function aRemovalDrivenByTheApplication(string $path): void
    {
        $server = $this->server ?? self::fail('No server.');
        $node = ($this->tree ?? self::fail('No tree.'))->node($path);

        $server->events()->emit(new BeforeUnbind($path));

        $node->delete();

        $server->events()->emit(new AfterUnbind($path));
    }

    /**
     * The plugin registered on that server.
     */
    private function thePlugin(): Scheduling
    {
        return $this->plugin ?? self::fail('No plugin.');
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
     * Cyrus attends and keeps his copy in his own calendar; Bernard organises
     * and has the Inbox the reply is owed to.
     *
     * Cyrus's calendar starts with that one copy, because every case here is
     * about it going away.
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
        ];

        $this->stores['calendars/cyrus/work']->createFile('theirs.ics', $this->anEvent(
            "ORGANIZER:mailto:bernard@example.com\r\nATTENDEE:mailto:cyrus@example.com",
        ));

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))
                    ->add((new MemoryCollection('bernard'))
                        ->add(Calendar::of($this->stores['calendars/bernard/work']))
                        ->add(Inbox::of($this->stores['calendars/bernard/inbox'])))
                    ->add((new MemoryCollection('cyrus'))
                        ->add(Calendar::of($this->stores['calendars/cyrus/work']))
                        ->add(Inbox::of($this->stores['calendars/cyrus/inbox']))))
                ->add((new MemoryCollection('principals'))
                    ->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))
                    ->add(new Principal(new PrincipalInfo('cyrus', 'Cyrus')))),
        );

        $server = new Server($tree, $events, new Writer(['DAV:' => 'd', self::NS => 'C']));

        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('PUT', (new Put($server))(...));

        $plugin = new Scheduling($server, $users);

        $plugin->register();

        $this->tree = $tree;
        $this->server = $server;
        $this->plugin = $plugin;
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
