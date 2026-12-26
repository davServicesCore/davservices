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

use DavServices\CalDav\Calendar;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Report\CalendarMultiGet;
use DavServices\CalDav\Report\CalendarQuery;
use DavServices\CalDav\Report\FreeBusyQuery;
use DavServices\CalDav\Schedule\Inbox;
use DavServices\CalDav\Schedule\Outbox;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CalDav;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * **RFC 4791 §7.2, the sentence that says what a report may look at.**
 *
 * > Servers MAY support the reports defined in this document on ordinary
 * > collections (collections that are not calendar collections), in
 * > addition to calendar collections or calendar object resources.  In
 * > computing responses to the reports on ordinary collections, servers
 * > MUST only consider calendar object resources contained in calendar
 * > collections that are targeted by the REPORT request, based on the
 * > value of the Depth request header.
 *
 * ## Who carries the duty, and which way it points
 *
 * The server. The MAY is a permission and this library takes it — the reports
 * answer everywhere. The MUST beside it is an **upper bound**: "MUST only
 * consider" says what a server may *not* look at, so taking the permission
 * brings the limit with it.
 *
 * ## What a calendar object resource is
 *
 * §3: "each calendar collection contains a number of resources representing
 * calendar objects as its direct child resource." A file that parses as one
 * `VCALENDAR` but is nobody's direct child in a calendar collection is
 * therefore **not** a calendar object resource, however well it reads.
 *
 * 📌 **The depth is not widened by this, only narrowed.** The sentence adds a
 * condition to what may be considered; it does not make a calendar's children
 * reachable at a depth that would not reach them.
 *
 * 📌 **And the condition is asked of everything above the file, not of its
 * collection alone** — the narrower reading was measured and dropped. §4.2
 * restriction (b) says of an ordinary collection inside a calendar: "This
 * specification does not define how collections contained in a calendar
 * collection are used or how they relate to any calendar object resources
 * contained in the calendar collection." A memo that says it defines nothing
 * leaves nothing to obey, so asking only for a direct child would have been
 * this library inventing a restriction — and it would have dropped objects
 * five cases of this suite already keep. §7.9 points the same way, letting a
 * `calendar-multiget`'s hrefs "refer to calendar object resources at any depth
 * within the collection".
 *
 * 📌 **A scheduling Inbox holds them too**, which is why the question is
 * not "is this a calendar". RFC 6638 §2.2: "Scheduling Inbox collections MUST
 * only contain calendar object resources that obey the restrictions specified
 * in iTIP". §2.1 says nothing of the sort about an Outbox, so an Outbox is
 * left out rather than added for symmetry.
 */
#[CoversClass(CalendarObject::class)]
#[CoversClass(CalendarQuery::class)]
#[CoversClass(CalendarMultiGet::class)]
#[CoversClass(FreeBusyQuery::class)]
final class AnIcsFileLooseInAFolderTest extends TestCase
{
    private const A_QUERY = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<C:calendar-query xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:D="DAV:">'
        . '<D:prop><D:getetag/></D:prop>'
        . '<C:filter><C:comp-filter name="VCALENDAR"/></C:filter>'
        . '</C:calendar-query>';

    private const A_FREE_BUSY = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<C:free-busy-query xmlns:C="urn:ietf:params:xml:ns:caldav">'
        . '<C:time-range start="20260105T000000Z" end="20260106T000000Z"/>'
        . '</C:free-busy-query>';

    private const A_MULTIGET = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<C:calendar-multiget xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:D="DAV:">'
        . '<D:prop><D:getetag/></D:prop>'
        . '<D:href>/folders/loose.ics</D:href>'
        . '<D:href>/folders/work/meeting.ics</D:href>'
        . '</C:calendar-multiget>';

    /**
     * **The one in the calendar is reported**, which is the half this
     * library always kept.
     */
    public function testReportsTheObjectInsideTheCalendar(): void
    {
        $body = (string) $this->reporting(self::A_QUERY)->body();

        self::assertStringContainsString('/folders/work/meeting.ics', $body);
    }

    /**
     * **And the one loose in the folder is not.** It parses as one
     * `VCALENDAR` and reads like an event, but §3 makes it no calendar object
     * resource, so §7.2 forbids considering it.
     */
    public function testLeavesTheFileLooseInTheFolderOutOfTheQuery(): void
    {
        self::assertStringNotContainsString('/folders/loose.ics', (string) $this->reporting(self::A_QUERY)->body());
    }

    /**
     * **`calendar-multiget` answers the loose href `404`.**
     *
     * §7.2 names "the reports defined in this document", so a href a client
     * wrote is no licence to consider what §3 says is not there. §7.9 decides
     * the shape: the body "MUST contain a DAV:response element for each
     * calendar object resource referenced by the provided set of DAV:href
     * elements", and the loose file is none — but the same section asks for a
     * response all the same, because "In the case of an error accessing any of
     * the provided DAV:href resources, the server MUST return the appropriate
     * error status code in the DAV:status element of the corresponding DAV:
     * response element". The appropriate code is `404`: a client that may read
     * the folder plainly sees the file, and what is absent is a calendar
     * object resource at that URL.
     *
     * 📌 **Dropping the href from the answer is rejected**, though §7.9's first
     * sentence alone would allow it: a client that sent five hrefs and got
     * four responses would have to work out which one went missing, and the
     * error sentence is there to spare it that.
     */
    public function testAnswersTheLooseHrefNotFound(): void
    {
        $body = (string) $this->reporting(self::A_MULTIGET)->body();

        self::assertStringContainsString(
            '<d:href>/folders/loose.ics</d:href><d:status>HTTP/1.1 404 Not Found</d:status>',
            $body,
        );

        // **And the object in the calendar is not answered that way**, which
        // the assertion above does not say on its own: a href appears in a
        // `404` response as surely as in a `207` one, so a guard that refused
        // everything would have passed this case. The mutation run found
        // exactly that.
        self::assertStringNotContainsString(
            '<d:href>/folders/work/meeting.ics</d:href><d:status>HTTP/1.1 404 Not Found</d:status>',
            $body,
        );

        // **And once**, §7.9 asking for "a DAV:response element for each
        // calendar object resource" and not for two. Added on 26.12.2026 from
        // the CardDAV twin of this case (RFC 6352 §8.2): a guard that says its
        // piece and then reads the body anyway answers the same href twice,
        // and both assertions above still hold while it does.
        self::assertSame(1, substr_count($body, '/folders/loose.ics'));
    }

    /**
     * And of `free-busy-query`, where considering the loose file would put an
     * hour into the answer that no calendar of this server holds.
     */
    public function testLeavesTheFileLooseInTheFolderOutOfTheFreeBusy(): void
    {
        $body = (string) $this->reporting(self::A_FREE_BUSY)->body();

        self::assertStringContainsString('20260105T120000Z/20260105T130000Z', $body);
        self::assertStringNotContainsString('20260105T150000Z', $body);
    }

    /**
     * **And what lies under a folder inside the calendar is still reported**,
     * which is the other side of the same question: §4.2 (b) leaves the
     * relation undefined, so nothing here may refuse it.
     */
    public function testReportsAnObjectUnderAFolderInsideTheCalendar(): void
    {
        self::assertStringContainsString(
            '/folders/work/inner/deep.ics',
            (string) $this->reporting(self::A_QUERY)->body(),
        );
    }

    /**
     * **A scheduling Inbox holds calendar object resources**, in as many words
     * — RFC 6638 §2.2: "Scheduling Inbox collections MUST only contain
     * calendar object resources that obey the restrictions specified in iTIP".
     */
    public function testReportsTheMessageInTheSchedulingInbox(): void
    {
        self::assertStringContainsString(
            '/folders/inbox/invite.ics',
            (string) $this->reporting(self::A_QUERY)->body(),
        );
    }

    /**
     * **And a scheduling Outbox does not.** §2.1 makes it "the target for busy
     * time information requests, and to manage privileges that apply to
     * outgoing scheduling requests", and names nothing it contains — so it is
     * left out of the list rather than added for symmetry, and this case is
     * what holds that decision.
     */
    public function testLeavesWhatLiesInASchedulingOutboxAlone(): void
    {
        self::assertStringNotContainsString(
            '/folders/outbox/',
            (string) $this->reporting(self::A_QUERY)->body(),
        );
    }

    /**
     * **A path a calendar holds stands in a collection of them**, which is the
     * affirmative the walk needs beside the refusal below.
     */
    public function testAPathInsideTheCalendarStandsInACollectionOfThem(): void
    {
        self::assertTrue(CalendarObject::standsInACollectionOfThem(
            new Tree($this->tree()),
            '/folders/work/meeting.ics',
        ));
    }

    /**
     * **A path whose collections are not in the tree stands in none**, which
     * is the answer the walk gives rather than an error: the method is public,
     * and a caller that asks about a path the tree never had should get an
     * answer rather than an exception.
     */
    public function testAPathThatIsNowhereStandsInNoCollectionOfThem(): void
    {
        self::assertFalse(CalendarObject::standsInACollectionOfThem(
            new Tree($this->tree()),
            '/nowhere/at/all.ics',
        ));
    }

    private function reporting(string $report): Response
    {
        $server = new Server(new Tree($this->tree()));
        $handler = new Report($server);

        (new CalDav($server))->register($handler);

        $server->onMethod('REPORT', $handler(...));

        return $server->handle(new Request(
            'REPORT',
            '/folders',
            headers: new Headers(['Depth' => 'infinity']),
            body: new Body($report),
        ));
    }

    /**
     * An ordinary collection with a calendar inside it and a calendar file
     * beside that calendar rather than in it.
     */
    private function tree(): MemoryCollection
    {
        $inner = (new MemoryCollection('inner'))
            ->add(new MemoryFile('deep.ics', self::event('3@example.com', '180000', '190000', 'Deep')));

        $work = (new MemoryCollection('work'))
            ->add(new MemoryFile('meeting.ics', self::event('1@example.com', '120000', '130000', 'An hour')))
            ->add($inner);

        $inbox = (new MemoryCollection('inbox'))
            ->add(new MemoryFile('invite.ics', self::event('4@example.com', '210000', '220000', 'Invited')));

        $outbox = (new MemoryCollection('outbox'))
            ->add(new MemoryFile('sent.ics', self::event('5@example.com', '230000', '233000', 'Sent')));

        $folders = (new MemoryCollection('folders'))
            ->add(Calendar::of($work))
            ->add(Inbox::of($inbox))
            ->add(Outbox::of($outbox))
            ->add(new MemoryFile('loose.ics', self::event('2@example.com', '150000', '160000', 'Loose')));

        return (new MemoryCollection(''))->add($folders);
    }

    private static function event(string $uid, string $from, string $to, string $summary): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T{$from}Z\r\nDTEND:20260105T{$to}Z\r\n"
            . "SUMMARY:{$summary}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }
}
