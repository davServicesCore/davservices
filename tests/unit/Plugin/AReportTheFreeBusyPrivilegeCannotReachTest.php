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

use DavServices\Acl\Privilege;
use DavServices\CalDav\Calendar;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\ListingMembers;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Plugin\CalDav;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The one report `CALDAV:read-free-busy` exists for cannot be run with it.
 *
 * ## The sentences
 *
 * RFC 4791 §6.1.1 defines the privilege and says what it is for:
 *
 * > The CALDAV:read-free-busy privilege controls which calendar collections,
 * > regular collections, and calendar object resources are examined when a
 * > CALDAV:free-busy-query REPORT request is processed (see Section 7.10).
 *
 * and binds the server three times over: "Servers MUST support this privilege
 * on all calendar collections, regular collections, and calendar object
 * resources", "The CALDAV:read-free-busy privilege MUST be aggregated in the
 * DAV: read privilege", and "Servers MUST allow the CALDAV:read-free-busy to
 * be granted without the DAV:read privilege being granted."
 *
 * §7.10 says what a request then gets: the answer describes the resources
 * "for which the current user is at least granted the CALDAV:read-free-busy
 * privilege", and only "If the current user is not granted the
 * CALDAV:read-free-busy or DAV:read privileges on the Request-URI" does the
 * report "MUST fail and return a 404 (Not Found) status value".
 *
 * And Appendix A, which the memo marks **Normative**, extends RFC 3744's
 * method privilege table with one line for this method:
 *
 * > REPORT | DAV:read or CALDAV:read-free-busy (on all referenced resources)
 *
 * ## Who carries the duty
 *
 * The server, with four MUSTs of its own and a normative table. All four are
 * lower bounds — what the server may not refuse — so nothing here is a
 * server's choice.
 */
#[CoversClass(Acl::class)]
#[CoversClass(CalDav::class)]
#[CoversClass(ListingMembers::class)]
#[CoversClass(Report::class)]
final class AReportTheFreeBusyPrivilegeCannotReachTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const BODY = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<C:free-busy-query xmlns:C="urn:ietf:params:xml:ns:caldav">'
        . '<C:time-range start="20260105T000000Z" end="20260106T000000Z"/>'
        . '</C:free-busy-query>';

    private const A_QUERY = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<C:calendar-query xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:D="DAV:">'
        . '<D:prop><D:getetag/></D:prop>'
        . '<C:filter><C:comp-filter name="VCALENDAR"/></C:filter>'
        . '</C:calendar-query>';

    /**
     * **Measured on 016872a**: the report answers `403` where the principal
     * holds `CALDAV:read-free-busy` and nothing else.
     */
    public function testRunsTheReportForWhoeverHoldsOnlyTheFreeBusyPrivilege(): void
    {
        $response = $this->report([CalDav::FREE_BUSY]);

        self::assertSame(200, $response->status());

        // **The busy hour itself**, not merely a `VFREEBUSY` wrapper: an
        // answer that reached the report and then saw no member would carry
        // the empty component §7.10 asks for where nothing was found, and
        // would pass a test that only looked for the component.
        self::assertStringContainsString(
            'FREEBUSY:20260105T120000Z/20260105T130000Z',
            (string) $response->body(),
        );
    }

    /**
     * And `DAV:read` still reaches it, which is the other half of Appendix A's
     * "DAV:read or CALDAV:read-free-busy".
     */
    public function testRunsTheReportForWhoeverHoldsTheReadPrivilege(): void
    {
        $response = $this->report(['{DAV:}read']);

        self::assertSame(200, $response->status());
        self::assertStringContainsString(
            'FREEBUSY:20260105T120000Z/20260105T130000Z',
            (string) $response->body(),
        );
    }

    /**
     * **And no other report is reached by it.** The method guard asks
     * Appendix A's "or" and cannot know which report was named, so a
     * `calendar-query` from the same principal runs — and answers nothing,
     * because §6.1.1's privilege reaches members for one report only and
     * `DAV:read` is what a listing is otherwise asked for. The answer is an
     * empty Multi-Status rather than a refusal, which is what a collection
     * whose members are all concealed has always answered (R-ACL-06).
     */
    public function testTellsNothingAboutTheCalendarToWhoeverHoldsOnlyTheFreeBusyPrivilege(): void
    {
        $response = $this->report([CalDav::FREE_BUSY], self::A_QUERY);
        $body = (string) $response->body();

        self::assertSame(207, $response->status());
        self::assertStringNotContainsString('meeting.ics', $body);
        self::assertStringNotContainsString('An hour', $body);
    }

    /**
     * And `DAV:read` sees it, which is what makes the case above about the
     * privilege rather than about the report.
     */
    public function testTellsWhoeverHoldsTheReadPrivilegeAboutTheCalendar(): void
    {
        self::assertStringContainsString('meeting.ics', (string) $this->report(['{DAV:}read'], self::A_QUERY)->body());
    }

    /**
     * **RFC 4918 §8.1 before anything else**: a principal holding neither
     * privilege is refused before the body is read, as every other reading
     * method is. §7.10 asks for `404` here — "If the current user is not
     * granted the CALDAV:read-free-busy or DAV:read privileges on the
     * Request-URI" — and this deployment answers `403` with §7.1.1's
     * `DAV:need-privileges`, which is R-ACL-06's setting rather than this
     * report's decision: the same guard answers `404` where a deployment
     * hides what cannot be read.
     */
    public function testRefusesWhoeverHoldsNeitherPrivilege(): void
    {
        $response = $this->report([]);

        self::assertSame(403, $response->status());

        // **And it names `DAV:read`**, which is the privilege RFC 3744
        // Appendix B gives this method. Naming the other would tell the
        // client that this server grants reports by it on this resource,
        // which is a question for the report that was named and not for a
        // guard that has not read the body.
        self::assertStringContainsString(
            '<d:need-privileges><d:resource><d:href>/calendars/work/</d:href>'
            . '<d:privilege><d:read/></d:privilege></d:resource></d:need-privileges>',
            (string) $response->body(),
        );
    }

    /**
     * A server whose reports brought no privilege of their own asks for
     * `DAV:read` and nothing else — which is every report of RFC 4918 and
     * RFC 3744, and the state this one was in before.
     */
    public function testAsksForTheReadPrivilegeWhereNoReportBroughtAnother(): void
    {
        self::assertSame([], (new Report(new Server(new Tree(new MemoryCollection('')))))->alsoReachedBy());
    }

    /**
     * And a privilege two reports bring is kept once, which is what the
     * refusal above reads.
     */
    public function testKeepsAPrivilegeTwoReportsBringOnlyOnce(): void
    {
        $report = new Report(new Server(new Tree(new MemoryCollection(''))));
        $answer = static fn (): Response => new Response(200);

        $report->on('{x}one', $answer, CalDav::FREE_BUSY);
        $report->on('{x}two', $answer, CalDav::FREE_BUSY);
        $report->on('{x}three', $answer, '{DAV:}read');

        self::assertSame([CalDav::FREE_BUSY, '{DAV:}read'], $report->alsoReachedBy());
    }

    /**
     * **The guard can be asked before a report has reached it**, because
     * {@see Acl::guardTheRequest()} is public and {@see Acl::register()} is
     * where the report arrives. A server in that state runs no report at
     * all, so `DAV:read` is the whole of what can reach one — and whoever
     * holds it is let through.
     */
    public function testLetsTheReadPrivilegeThroughWhereNoReportHasReachedTheGuardYet(): void
    {
        // **And it answers nothing itself.** A guard that let the request
        // through by answering it would stop the method from ever running,
        // which is the one way a `200` and a refusal look alike from here.
        self::assertNull($this->guardWithNoReport(['{DAV:}read'])->response());
    }

    /**
     * And the free/busy privilege is refused there, which says the reach of
     * RFC 4791 §6.1.1's privilege really is carried by a registered report
     * rather than written into the guard.
     */
    public function testRefusesTheFreeBusyPrivilegeWhereNoReportHasReachedTheGuardYet(): void
    {
        $this->expectException(Forbidden::class);

        $this->guardWithNoReport([CalDav::FREE_BUSY]);
    }

    /**
     * @param list<string> $granted
     *
     * @throws Forbidden If the guard refuses what was granted
     */
    private function guardWithNoReport(array $granted): BeforeMethod
    {
        $events = new EventEmitter();

        $events->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/alice'),
        );

        $event = new BeforeMethod(new Request('REPORT', '/calendars/work'));

        (new Acl(
            new Server(new Tree(new MemoryCollection('')), $events),
            new ArrayPrivilegeResolver(
                [self::ALICE => ['calendars/work' => $granted]],
                Privilege::standard()->with('{DAV:}read', new Privilege(
                    CalDav::FREE_BUSY,
                    'see when this calendar is busy, without seeing what is in it',
                )),
            ),
        ))->guardTheRequest($event);

        return $event;
    }

    /**
     * @param list<string> $granted
     */
    private function report(array $granted, string $body = self::BODY): Response
    {
        $events = new EventEmitter();

        $events->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/alice'),
        );

        $work = new MemoryCollection('work');

        $work->add(new MemoryFile('meeting.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "PRODID:-//Example Corp.//CalDAV Client//EN\r\nBEGIN:VEVENT\r\nUID:1@example.com\r\n"
            . "DTSTAMP:20260101T000000Z\r\nDTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\n"
            . "SUMMARY:An hour\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"));

        $server = new Server(
            new Tree((new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))->add(Calendar::of($work)))),
            $events,
        );

        $report = new Report($server);

        (new Acl(
            $server,
            new ArrayPrivilegeResolver(
                [self::ALICE => ['calendars/work' => $granted, 'calendars/work/meeting.ics' => $granted]],
                Privilege::standard()->with('{DAV:}read', new Privilege(
                    CalDav::FREE_BUSY,
                    'see when this calendar is busy, without seeing what is in it',
                )),
            ),
        ))->register($report);

        (new CalDav($server))->register($report);

        $server->onMethod('REPORT', $report(...));

        return $server->handle(new Request(
            'REPORT',
            '/calendars/work',
            headers: new Headers(['Depth' => '1']),
            body: new Body($body),
        ));
    }
}
