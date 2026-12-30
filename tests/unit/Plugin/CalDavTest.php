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
use DavServices\CalDav\Calendar;
use DavServices\CalDav\Filter\TextMatch;
use DavServices\CalDav\Limits;
use DavServices\CalDav\Method\MkCalendar;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\BeforeCopy;
use DavServices\Dav\Event\BeforeCreateCollection;
use DavServices\Dav\Event\BeforeCreateFile;
use DavServices\Dav\Event\BeforeMove;
use DavServices\Dav\Event\BeforeWriteContent;
use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\INode;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\PropFindForm;
use DavServices\Dav\PropFindResult;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CalDav;
use DavServices\Plugin\DeadProperties;
use DavServices\Tests\Unit\Backend\MemoryCalendarUserBackend;
use DavServices\Tests\Unit\Backend\MemoryPropertyStorage;
use DavServices\Tests\Unit\CalDav\MemoryCalendarHome;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Tests\Unit\Dav\MemoryPropertyCollection;
use DavServices\Tests\Unit\Dav\StreamFile;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the CalDAV plugin. R-CAL-06, P6-01.
 *
 * **What this plugin answers is the question no node can:** §4.2(b) forbids a
 * calendar collection below a calendar collection "at any depth", and that is a
 * question about *where* a path lies. A node knows its name and nothing about
 * where it hangs — so `CalDav\Calendar` does the half it can see, by not being
 * an extended collection, and the other half is here.
 *
 * ## And one thing it deliberately does not do yet
 *
 * **It does not announce `calendar-access`.** §5.1 makes that value a promise
 * with teeth: "A value of 'calendar-access' in the DAV response header MUST
 * indicate that the server supports all MUST level requirements specified in
 * this document" — and **all three of its reports are among them**: "Support
 * for the CALDAV:calendar-query REPORT is REQUIRED" (§7.8), and §7.9 and §7.10
 * say the same of `calendar-multiget` and `free-busy-query`. A server
 * announcing the class before the last of them exists would send every client
 * that reads it straight into a `403`, which is worse than a server a client
 * does not try.
 *
 * So `calendar-query` arriving is not enough, and the class waits for the
 * chunk that finishes the third report.
 */
#[CoversClass(CalDav::class)]
final class CalDavTest extends TestCase
{
    private const LOCATION_OK = 'calendar-collection-location-ok';

    /** RFC 4791 §5.2.2's example, shortened to the one observance it needs. */
    private const US_EASTERN = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//y//EN\r\n"
        . "BEGIN:VTIMEZONE\r\nTZID:US-Eastern\r\nBEGIN:STANDARD\r\nDTSTART:19671029T020000\r\n"
        . "TZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n";

    /**
     * §4.2(b): "Collections contained in calendar collections MUST NOT contain
     * calendar collections at any depth."
     */
    public function testACalendarMayNotBeMadeInsideACalendar(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('MKCALENDAR', '/calendars/work/nested'));

        self::assertSame(403, $response->status());
        self::assertStringContainsString(self::LOCATION_OK, (string) $response->body());
    }

    /**
     * **And not at any depth below one**, which is the half of §4.2(b) that is
     * easy to get wrong: §4.2(a) allows "collections that are not calendar
     * collections" inside a calendar, so there is a legal plain folder in
     * there — and a calendar may not go into it either.
     */
    public function testACalendarMayNotBeMadeInAFolderInsideACalendar(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('MKCALENDAR', '/calendars/work/attachments/nested'));

        self::assertSame(403, $response->status());
        self::assertStringContainsString(self::LOCATION_OK, (string) $response->body());
    }

    /**
     * A calendar somewhere ordinary is the whole point of the method, so the
     * guard has to let it through.
     */
    public function testACalendarSomewhereOrdinaryIsMade(): void
    {
        self::assertSame(201, $this->server()->handle(new Request('MKCALENDAR', '/calendars/soccer'))->status());
    }

    /**
     * §4.2: "Multiple calendar collections MAY be children of the same
     * collection." So a sibling is no reason to refuse.
     */
    public function testASecondCalendarBesideTheFirstIsMade(): void
    {
        $server = $this->server();

        self::assertSame(201, $server->handle(new Request('MKCALENDAR', '/calendars/soccer'))->status());
        self::assertSame(201, $server->handle(new Request('MKCALENDAR', '/calendars/hockey'))->status());
    }

    /**
     * **A plain collection inside a calendar is allowed** — §4.2(a) says so in
     * as many words — so the guard looks at what is being made, not only at
     * where.
     */
    public function testAPlainCollectionInsideACalendarIsNotRefused(): void
    {
        $plugin = new CalDav($this->server());

        $plugin->refuseNesting(new BeforeCreateCollection(
            'calendars/work/attachments',
            ['{DAV:}collection'],
        ));

        $this->expectNotToPerformAssertions();
    }

    /**
     * **§4.2(b) would be a formality without this half:** a client would make
     * the calendar beside and move it in. The same holds for a `COPY`.
     */
    public function testACalendarMayNotBeMovedIntoACalendar(): void
    {
        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('§4.2');

        $this->transfer(new BeforeMove('calendars/holiday', 'calendars/work/holiday'));
    }

    public function testACalendarMayNotBeCopiedIntoACalendar(): void
    {
        $this->expectException(Forbidden::class);

        $this->transfer(new BeforeCopy('calendars/holiday', 'calendars/work/holiday'));
    }

    /**
     * **And not by moving something that merely holds one**, which is what "at
     * any depth" means: a plain folder with a calendar inside it may not come
     * to rest in a calendar either.
     */
    public function testAFolderHoldingACalendarMayNotBeMovedIntoACalendar(): void
    {
        $this->expectException(Forbidden::class);

        $this->transfer(new BeforeMove('spare', 'calendars/work/spare'));
    }

    /**
     * **And a folder that holds no calendar may be moved in**, which is the
     * other half of "at any depth": the walk has to come back empty-handed as
     * readily as it finds something, or §4.2(a)'s own permission — "collections
     * that are not calendar collections" — would be worth nothing.
     *
     * The folder holds one of each, a collection and a file, because the walk
     * has to say no to both: a file is not a calendar and carries nothing at
     * any depth.
     */
    public function testAFolderHoldingNoCalendarMayBeMovedIntoOne(): void
    {
        $this->transfer(new BeforeMove('drafts', 'calendars/work/drafts'));

        $this->expectNotToPerformAssertions();
    }
    /**
     * **And a file carries nothing at any depth**, so §4.2 has nothing to say
     * about one. What §5.3.2.1 has to say about it is checked further down,
     * which is why this case uses an object that is one.
     */
    public function testSomethingThatIsNoCalendarMayBeMovedIntoOne(): void
    {
        $this->transfer(new BeforeMove('spare/good.ics', 'calendars/work/good.ics'));

        $this->expectNotToPerformAssertions();
    }

    /**
     * And a calendar may be moved somewhere ordinary, or the rule would stop a
     * client tidying its own account.
     */
    public function testACalendarMayBeMovedSomewhereOrdinary(): void
    {
        $this->transfer(new BeforeMove('calendars/holiday', 'spare/holiday'));

        $this->expectNotToPerformAssertions();
    }

    /**
     * A source that is not there is a `404` the method raises; a plugin that
     * fell over looking for it would turn that into a `500`.
     */
    public function testASourceThatIsNotThereIsNotThisPluginsBusiness(): void
    {
        $this->transfer(new BeforeMove('calendars/nothing', 'calendars/work/nothing'));

        $this->expectNotToPerformAssertions();
    }

    /**
     * **The `DAV` header says CalDAV since 29.12.2026**, where this case held
     * the opposite from the first day of this library: §5.1 makes
     * `calendar-access` a promise that "the server supports all MUST level
     * requirements specified in this document", and the field went out when
     * the audit that sentence asks for had been taken — 173 MUST-level
     * sentences over 54 sections, every section answered. P3-43 and
     * {@see ATokenNobodyAnnouncedTest} carry the whole of it.
     *
     * **The reason this case gave had lapsed four days before it changed.**
     * It named §6.1.1 as what was missing, and `CALDAV:read-free-busy` has
     * controlled "which calendar collections, regular collections, and
     * calendar object resources are examined" since 25.12.2026 — a case may
     * hold a decision, and the decision's reason has to be read again with it.
     */
    public function testItAnnouncesCalendarAccess(): void
    {
        $server = $this->server();
        $server->onMethod('OPTIONS', (new Options($server))(...));

        (new CalDav($server))->register(new Report($server));

        $response = $server->handle(new Request('OPTIONS', '/calendars'));

        self::assertStringContainsString('calendar-access', $response->headers()->first('DAV') ?? '');
    }

    /**
     * **§7.8: "Support for the CALDAV:calendar-query REPORT is REQUIRED."** So
     * the plugin asks for the `REPORT` method and wires the query itself, the
     * way {@see \DavServices\Plugin\CardDav} wires the two of RFC 6352 — a
     * CalDAV server that did not answer it would not be one, and an
     * application left to remember the line would sooner or later ship without
     * it.
     *
     * What the report answers is tested where it lives, under `CalDav\Report`.
     * What is proved here is that it is reachable at all: without the wiring,
     * `Report` refuses the name with `403` and `DAV:supported-report`.
     */
    public function testRegisterAnswersTheQueryReportTheMemoRequires(): void
    {
        $server = new Server(new Tree($this->tree()));
        $report = new Report($server);

        (new CalDav($server))->register($report);
        $report->register();

        $response = $server->handle(new Request(
            'REPORT',
            '/calendars/work',
            headers: new Headers(['Depth' => '1']),
            body: new Body(
                '<C:calendar-query xmlns:C="urn:ietf:params:xml:ns:caldav">'
                . '<C:filter><C:comp-filter name="VCALENDAR"/></C:filter></C:calendar-query>',
            ),
        ));

        self::assertSame(207, $response->status());
        self::assertStringContainsString('<d:multistatus', (string) $response->body());
        self::assertStringContainsString('/calendars/work/meeting.ics', (string) $response->body());
    }

    /**
     * **§7.9: "Support for the CALDAV:calendar-multiget REPORT is
     * REQUIRED."** The second of the memo's three, wired for the same reason
     * as the first — and the body names one object that is there, so a `207`
     * with its data proves the whole path: the report is reachable, it read
     * the href, and it found the resource.
     */
    public function testRegisterAnswersTheMultigetReportTheMemoRequires(): void
    {
        $server = new Server(new Tree($this->tree()));
        $report = new Report($server);

        (new CalDav($server))->register($report);
        $report->register();

        $response = $server->handle(new Request(
            'REPORT',
            '/calendars/work',
            body: new Body(
                '<C:calendar-multiget xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:D="DAV:">'
                . '<D:prop><C:calendar-data/></D:prop>'
                . '<D:href>/calendars/work/meeting.ics</D:href>'
                . '</C:calendar-multiget>',
            ),
        ));

        self::assertSame(207, $response->status());
        self::assertStringContainsString('BEGIN:VCALENDAR', (string) $response->body());
    }

    /**
     * **§7.10: "Support for the CALDAV:free-busy-query REPORT is REQUIRED."**
     * The third and last of the memo's three, wired for the same reason as the
     * other two.
     *
     * The answer is an iCalendar object rather than a multistatus, which is
     * what makes this report unlike every other one in the library — and the
     * events in this tree are moments rather than stretches, so what comes
     * back is the component with no `FREEBUSY` property that §7.10 makes a
     * MUST where nothing was found — and, since 29.12.2026, a type naming
     * that component, which RFC 5545 §8.1's registration asks of a body of
     * this media type.
     */
    public function testRegisterAnswersTheFreeBusyReportTheMemoRequires(): void
    {
        $server = new Server(new Tree($this->tree()));
        $report = new Report($server);

        (new CalDav($server))->register($report);
        $report->register();

        $response = $server->handle(new Request(
            'REPORT',
            '/calendars/work',
            headers: new Headers(['Depth' => '1']),
            body: new Body(
                '<C:free-busy-query xmlns:C="urn:ietf:params:xml:ns:caldav">'
                . '<C:time-range start="20260105T000000Z" end="20260106T000000Z"/></C:free-busy-query>',
            ),
        ));
        $body = (string) $response->body();

        self::assertSame(200, $response->status());
        self::assertSame(
            'text/calendar; charset=utf-8; component=VFREEBUSY',
            $response->headers()->first('Content-Type'),
        );
        self::assertStringContainsString("BEGIN:VFREEBUSY\r\n", $body);
        self::assertStringNotContainsString('FREEBUSY:', $body);
    }

    /**
     * **§6.1.1's privilege has a name, and this is where it is spelled.**
     * `<!ELEMENT read-free-busy EMPTY>` in the CalDAV namespace — the one
     * privilege this memo adds, which §6.1.1 hangs under `DAV:read` and
     * {@see \DavServices\Acl\Privilege} cannot name itself, access control
     * being the layer below this one.
     */
    public function testItNamesThePrivilegeTheMemoDefines(): void
    {
        self::assertSame('{urn:ietf:params:xml:ns:caldav}read-free-busy', CalDav::FREE_BUSY);
    }

    /**
     * **And it is held to the limits this plugin publishes.** §7.8 makes
     * `CALDAV:min-date-time` and `CALDAV:max-date-time` preconditions of the
     * report "on the calendar collections being targeted", and §5.2.6 and
     * §5.2.7 are the properties that publish them — so the same {@see Limits}
     * travels from here rather than being written out again where it could
     * drift from what a client was told.
     */
    public function testTheReportIsHeldToTheDatesThisPluginPublishes(): void
    {
        $server = new Server(new Tree($this->tree()));
        $report = new Report($server);

        (new CalDav($server, limits: new Limits(earliest: '20200101T000000Z')))->register($report);
        $report->register();

        $response = $server->handle(new Request(
            'REPORT',
            '/calendars/work',
            headers: new Headers(['Depth' => '1']),
            body: new Body(
                '<C:calendar-query xmlns:C="urn:ietf:params:xml:ns:caldav"><C:filter>'
                . '<C:comp-filter name="VCALENDAR"><C:comp-filter name="VEVENT">'
                . '<C:time-range start="20100101T000000Z" end="20100102T000000Z"/>'
                . '</C:comp-filter></C:comp-filter></C:filter></C:calendar-query>',
            ),
        ));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('min-date-time', (string) $response->body());
    }

    /**
     * **§5.2.4: "In the absence of this property, the server MUST only accept
     * data with the media type 'text/calendar' and iCalendar version 2.0."**
     * So saying it says what silence already meant — and saying it is what
     * lets a client know without guessing.
     */
    public function testItSaysWhichCalendarDataItKeeps(): void
    {
        $answer = $this->answerFor('{urn:ietf:params:xml:ns:caldav}supported-calendar-data');

        self::assertInstanceOf(Element::class, $answer);
        self::assertSame(['{urn:ietf:params:xml:ns:caldav}calendar-data'], $answer->childNames());

        $data = $answer->children()[0] ?? self::fail('the property holds no calendar-data element');

        self::assertSame(['content-type' => 'text/calendar', 'version' => '2.0'], $data->attributes());
    }

    /**
     * §5.2.3's own example shape: one `comp` element per kind, with the kind
     * in a `name` attribute.
     */
    public function testItSaysWhichComponentsItTakes(): void
    {
        $answer = $this->answerFor('{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set');

        self::assertInstanceOf(Element::class, $answer);
        self::assertSame(
            ['VEVENT', 'VTODO', 'VJOURNAL', 'VFREEBUSY'],
            array_map(static fn (Element $comp): ?string => $comp->attribute('name'), $answer->children()),
        );
    }

    /**
     * **A calendar may take fewer kinds than the server does**, because §5.2.3
     * says so: "clients can initialize the value of this property when
     * creating a new calendar collection with MKCALENDAR". So where the
     * collection keeps a value, that value is the answer — a plugin that
     * answered its own would make the initialisation pointless.
     */
    public function testACalendarThatNarrowsTheComponentsAnswersForItself(): void
    {
        $narrowed = new Element('{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set');

        $narrowed->append(new Element('{urn:ietf:params:xml:ns:caldav}comp', ['name' => 'VTODO']));

        $store = new MemoryPropertyCollection('todo');

        $store->patchProperties(['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => $narrowed]);

        $answer = $this->answerFor(
            '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set',
            Calendar::of($store),
        );

        self::assertSame($narrowed, $answer);
    }

    /**
     * The four limits the requirements fix, each published as §5.2.5 to §5.2.9
     * define it — R-CAL-08 asks for exactly that: "Sie MÜSSEN über die
     * entsprechenden Properties gemeldet werden."
     *
     * @param string $property The property the case is about
     * @param string $expected What this server publishes for it by default
     */
    #[DataProvider('limits')]
    public function testItPublishesEveryLimitItKeeps(string $property, string $expected): void
    {
        self::assertSame($expected, $this->answerFor('{urn:ietf:params:xml:ns:caldav}' . $property));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function limits(): iterable
    {
        yield 'max-resource-size' => ['max-resource-size', '10485760'];
        yield 'min-date-time' => ['min-date-time', '19000101T000000Z'];
        yield 'max-date-time' => ['max-date-time', '20991231T235959Z'];
        yield 'max-instances' => ['max-instances', '5000'];
        yield 'max-attendees-per-instance' => ['max-attendees-per-instance', '250'];
    }

    /**
     * R-CAL-08: "Die Werte MÜSSEN konfigurierbar sein, die genannten sind
     * Vorgaben." A deployment that sets its own publishes its own.
     */
    public function testTheLimitsItPublishesAreTheOnesItWasGiven(): void
    {
        $plugin = new CalDav($this->server(), limits: new Limits(maxResourceSize: 1024, maxInstances: 7));

        self::assertSame('1024', $this->answerFor('{urn:ietf:params:xml:ns:caldav}max-resource-size', null, $plugin));
        self::assertSame('7', $this->answerFor('{urn:ietf:params:xml:ns:caldav}max-instances', null, $plugin));
    }

    /**
     * **Two properties this deliberately does not answer.** §5.2.1 has
     * `calendar-description` carry "a description of the calendar collection
     * that is suitable for presentation to a user", and §5.2.2 has a client
     * set `calendar-timezone` through `MKCALENDAR` or a `PROPPATCH` — both are
     * values somebody writes, so a plugin answering them would make them
     * unwritable.
     *
     * @param string $property The property that is stored rather than computed
     */
    #[DataProvider('stored')]
    public function testItLeavesTheStoredPropertiesToTheStore(string $property): void
    {
        self::assertNull($this->answerFor('{urn:ietf:params:xml:ns:caldav}' . $property));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stored(): iterable
    {
        yield 'calendar-description' => ['calendar-description'];
        yield 'calendar-timezone' => ['calendar-timezone'];
    }

    /**
     * **And the one that was owed as soon as a report asked for it.** §7.5.1:
     * "This property MUST be defined on any resource that supports a report
     * that does text matching." `calendar-query`'s `text-match` is that
     * report, so the property that was deliberately absent until now is now
     * owed — and §7.5 makes it a promise with teeth: "Clients MUST only use
     * collations from the list advertised by the server", and one the server
     * has not got is a `CALDAV:supported-collation` precondition failure.
     *
     * §7.5 fixes the two that must be in it: "CalDAV servers are REQUIRED to
     * support the 'i;ascii-casemap' and 'i;octet' collations, as described in
     * [RFC4790], and MAY support other collations." The third is one this
     * server has.
     */
    public function testItAnnouncesTheCollationsItHas(): void
    {
        $answer = $this->answerFor('{urn:ietf:params:xml:ns:caldav}supported-collation-set');

        self::assertInstanceOf(Element::class, $answer);
        self::assertSame(
            ['i;ascii-casemap', 'i;octet', 'i;unicode-casemap'],
            array_map(static fn (Element $child): string => $child->text(), $answer->children()),
        );
        self::assertSame(
            ['{urn:ietf:params:xml:ns:caldav}supported-collation'],
            array_unique($answer->childNames()),
        );
    }

    /**
     * **And the list is what the filter honours**, which is the whole reason
     * the property is a promise rather than a remark: a client that picks one
     * of the three gets an answer, and one that picks a fourth gets §7.5's
     * precondition.
     */
    public function testEveryCollationItAnnouncesIsOneTheFilterTakes(): void
    {
        $answer = $this->answerFor('{urn:ietf:params:xml:ns:caldav}supported-collation-set');

        self::assertInstanceOf(Element::class, $answer);

        foreach ($answer->children() as $child) {
            $collation = $child->text();
            $match = new Element('{urn:ietf:params:xml:ns:caldav}text-match', ['collation' => $collation]);

            $match->appendText('Meeting');

            self::assertTrue(TextMatch::of($match)->holds('A Meeting'), $collation);
        }
    }

    /**
     * §6.2.1: "Identifies the URL of any WebDAV collections that contain
     * calendar collections owned by the associated principal resource", and
     * RFC 4918 §5.2 has a collection's URL end in a slash.
     */
    public function testItSaysWhereAPrincipalsCalendarsAre(): void
    {
        $answer = $this->answerFor(
            '{urn:ietf:params:xml:ns:caldav}calendar-home-set',
            $this->principal('bernard'),
        );

        self::assertInstanceOf(Element::class, $answer);
        self::assertSame(['/calendars/bernard/'], $this->hrefsIn($answer));
    }

    /**
     * **RFC 6638 §2.4.1's property is answered only where an application has
     * addresses to give**, and the memo's own last sentence is why: "If not
     * present, then the associated calendar user is not enabled for scheduling
     * on the server." This server does no scheduling, so a deployment that
     * says nothing is described exactly right — and one that does supply
     * addresses is saying something true about itself.
     */
    public function testItSaysAPrincipalsCalendarAddressesWhereItHasThem(): void
    {
        self::assertNull($this->answerFor(
            '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set',
            $this->principal('bernard'),
        ));

        $plugin = new CalDav($this->server(), calendarUsers: self::aDirectory());
        $answer = $this->answerFor(
            '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set',
            $this->principal('bernard'),
            $plugin,
        );

        self::assertInstanceOf(Element::class, $answer);
        self::assertSame(['mailto:bernard@example.com'], $this->hrefsIn($answer));
    }

    /**
     * **Not one of the ten turns up in an `allprop` response.** Every memo
     * that defines one says the same sentence about it — §5.2.3 to §5.2.9,
     * §6.2.1 and §7.5.1 of RFC 4791, and §2.4.1 of RFC 6638: it "SHOULD NOT
     * be returned by a PROPFIND DAV:allprop request". Ten properties nobody
     * asked for, on every calendar and every principal in the response, is
     * what that sentence exists to prevent.
     *
     * **And `DAV:include` is how a client asks for one anyway**, which is why
     * the same case checks both: RFC 4918 §9.1 has that element "used with
     * 'allprop' to instruct the server to also include additional live
     * properties that may not have been returned otherwise", so a server that
     * simply withheld them would leave the client no way to get them in one
     * request.
     *
     * @param string $property The property name the case is about
     * @param bool $principal Whether it hangs on a principal rather than a
     *                        calendar
     */
    #[DataProvider('everyPropertyItAnswers')]
    public function testNothingItAnswersTurnsUpUnderAllprop(string $property, bool $principal): void
    {
        $node = $principal ? $this->principal('bernard') : null;
        $plugin = new CalDav($this->server(), calendarUsers: self::aDirectory());

        self::assertNull(
            $this->answerFor($property, $node, $plugin, PropFindForm::Everything, named: false),
            'An allprop request was answered.',
        );
        self::assertNotNull(
            $this->answerFor($property, $node, $plugin, PropFindForm::Everything),
            'A DAV:include was not answered.',
        );
    }

    /**
     * A directory that knows one address per principal, which is all §2.4.1
     * needs to be answerable.
     */
    private static function aDirectory(): MemoryCalendarUserBackend
    {
        return new MemoryCalendarUserBackend([
            'bernard' => ['mailto:bernard@example.com'],
            'cyrus' => ['mailto:cyrus@example.com'],
        ]);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function everyPropertyItAnswers(): iterable
    {
        $namespace = '{urn:ietf:params:xml:ns:caldav}';

        foreach ([
            'supported-calendar-component-set',
            'supported-calendar-data',
            'max-resource-size',
            'min-date-time',
            'max-date-time',
            'max-instances',
            'max-attendees-per-instance',
            'supported-collation-set',
        ] as $property) {
            yield $property => [$namespace . $property, false];
        }

        yield 'calendar-home-set' => [$namespace . 'calendar-home-set', true];
        yield 'calendar-user-address-set' => [$namespace . 'calendar-user-address-set', true];
    }

    /**
     * None of these belongs on anything but a calendar: a plugin that answered
     * them for every collection would tell a client a plain folder keeps
     * calendar objects.
     */
    public function testItSaysNothingAboutAnOrdinaryCollection(): void
    {
        $plain = new MemoryCollection('spare');

        foreach (
            [
                'supported-calendar-data',
                'supported-calendar-component-set',
                'max-resource-size',
                'min-date-time',
                'max-date-time',
                'max-instances',
                'max-attendees-per-instance',
                'supported-collation-set',
            ] as $property
        ) {
            self::assertNull($this->answerFor('{urn:ietf:params:xml:ns:caldav}' . $property, $plain), $property);
        }
    }

    /**
     * **§5.2.3 to §5.2.9 each say "If defined, it MUST be protected"**, and a
     * protected property is one a `PROPPATCH` cannot change. The plugin
     * answers them, so it is the plugin that has to refuse the change — RFC
     * 4918 §15 makes `403` the answer.
     *
     * @param string $property The protected property the case is about
     */
    #[DataProvider('protectedProperties')]
    public function testAProtectedPropertyCannotBeChanged(string $property): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}' . $property;

        self::assertSame(403, $this->changing([$name => 'whatever'])[$name] ?? null);
    }

    /**
     * **And the refusal names the condition RFC 4918 gives it.** §9.2 of that
     * memo: "403 (Forbidden): The client has attempted to set a protected
     * property, such as DAV:getetag. If returning this error, the server
     * SHOULD use the precondition code 'cannot-modify-protected-property'
     * inside the response body." §16 then makes the placing a MUST, inside
     * the `propstat` of the property it is about.
     */
    public function testTheRefusalOfAProtectedPropertyNamesItsCondition(): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}max-resource-size';

        self::assertSame('{DAV:}cannot-modify-protected-property', $this->conditionOf([$name => '1024'])[$name] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedProperties(): iterable
    {
        yield 'supported-calendar-data' => ['supported-calendar-data'];
        yield 'supported-calendar-component-set' => ['supported-calendar-component-set'];
        yield 'max-resource-size' => ['max-resource-size'];
        yield 'min-date-time' => ['min-date-time'];
        yield 'max-date-time' => ['max-date-time'];
        yield 'max-instances' => ['max-instances'];
        yield 'max-attendees-per-instance' => ['max-attendees-per-instance'];
    }

    /**
     * And `calendar-description` is not protected — §5.2.1 has a user write
     * it — so the plugin says nothing and the store answers.
     */
    public function testADescriptionMayBeChanged(): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}calendar-description';

        self::assertArrayNotHasKey($name, $this->changing([$name => 'Team events']));
    }

    /**
     * **The three properties Apple's clients expect are stored, not
     * answered** (R-CAL-03).
     *
     * `calendar-color` and `calendar-order` appear in no RFC — they come from
     * CalendarServer and from iCal, and what they hold is a colour somebody
     * picked and a position somebody dragged a calendar to. A server has
     * nothing of its own to say about either, so "supported" can only mean
     * stored and handed back: they are dead properties, and
     * {@see \DavServices\Plugin\DeadProperties} or a backend keeping its
     * own is what keeps them.
     *
     * What this plugin owes them is to stay out of the way — neither claiming
     * them on a `PROPFIND` nor refusing them on a `PROPPATCH`. The names are
     * written out in full because the namespace is the whole of the
     * convention: `http://calendarserver.org/ns/` for the first two and
     * `http://apple.com/ns/ical/` for the third, which is the one iCal reads.
     *
     * @param string $property The property name the case is about
     */
    #[DataProvider('whatApplesClientsExpect')]
    public function testAPropertyNoMemoDefinesIsLeftToTheStore(string $property): void
    {
        self::assertNull($this->answerFor($property));
        self::assertArrayNotHasKey($property, $this->changing([$property => '#711A76FF']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whatApplesClientsExpect(): iterable
    {
        yield 'calendar-color' => ['{http://calendarserver.org/ns/}calendar-color'];
        yield 'calendar-order' => ['{http://calendarserver.org/ns/}calendar-order'];
        yield 'apple:calendar-order' => ['{http://apple.com/ns/ical/}calendar-order'];
    }

    /**
     * **A time zone a `PROPPATCH` brings is held to the same rule a
     * `MKCALENDAR` is.** §5.2.2 lets a client set the property either way, and
     * the value it may hold is the same either way — a server that checked
     * only the first would let a client store, at the second attempt, exactly
     * what it refused at the first.
     */
    public function testATimeZoneAPropPatchBringsIsChecked(): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

        self::assertSame(409, $this->changing([$name => 'Europe/Berlin'])[$name] ?? null);
        self::assertArrayNotHasKey($name, $this->changing([$name => self::US_EASTERN]));
    }

    /**
     * **And what a `PROPPATCH` actually carries is an element.** RFC 4918 §9.2
     * wraps each value in `DAV:set`/`DAV:prop`, so {@see \DavServices\Dav\Method\PropPatch}
     * hands a listener the property element itself and the time zone is its
     * text. A guard that could read only a bare string would wave through
     * every real request; the bare string is what another listener or a store
     * may hand on, which is why both are read.
     */
    public function testATimeZoneArrivingAsAnElementIsCheckedToo(): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

        $zone = new Element($name);
        $nonsense = new Element($name);

        $zone->appendText(self::US_EASTERN);
        $nonsense->appendText('Europe/Berlin');

        self::assertArrayNotHasKey($name, $this->changing([$name => $zone]));
        self::assertSame(409, $this->changing([$name => $nonsense])[$name] ?? null);
    }
    /**
     * **A time zone that is no time zone is a `409`, not a `403`**, and both
     * are in RFC 4918 §9.2's own list: "403 (Forbidden): The client has
     * attempted to set a protected property" against "409 (Conflict) - The
     * client has provided a value whose semantics are not appropriate for the
     * property." A `calendar-timezone` is a property a client may write
     * (§5.2.2), so what is wrong is the value — and §16 says which status
     * goes with which situation: "403 (Forbidden) if the request should not be
     * repeated because it will always fail, and 409 (Conflict) if it is
     * expected that the user might be able to resolve the conflict and
     * resubmit the request." A client that sends a good time zone next time
     * succeeds, which is the definition of the second.
     *
     * The condition is §5.2.10's, which exists for exactly this: "(CALDAV:
     * valid-calendar-data): The time zone specified in CALDAV:calendar-timezone
     * property MUST be a valid iCalendar object containing a single valid
     * VTIMEZONE component."
     */
    public function testARefusedTimeZoneNamesTheConditionOfParagraph5210(): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';
        $condition = '{urn:ietf:params:xml:ns:caldav}valid-calendar-data';

        self::assertSame($condition, $this->conditionOf([$name => 'Europe/Berlin'])[$name] ?? null);
    }

    /**
     * Removing it is not setting it to nonsense: §5.2.2 says "In the absence of
     * this property, the server MAY rely on the time zone of their choice", so
     * taking it away is a thing a client may do.
     */
    public function testATimeZoneMayBeRemoved(): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

        self::assertArrayNotHasKey($name, $this->changing([$name => null]));
    }

    /**
     * **§5.3.2.1 applies its preconditions to three methods**, and scopes them
     * itself: "when a PUT operation of a calendar object resource into a
     * calendar collection occurs, or when a COPY or MOVE operation of a
     * calendar object resource into a calendar collection occurs". An object
     * every limit admits is stored.
     */
    public function testAnObjectEveryLimitAdmitsIsStored(): void
    {
        self::assertSame(
            201,
            $this->putting('/calendars/work/new.ics', self::meeting('Another meeting', '5@example.com'))->status(),
        );
    }

    /**
     * **A file outside a calendar is nobody's business here.** The sentence
     * above scopes the preconditions to a calendar collection — a plain WebDAV
     * collection takes whatever a client puts in it, and a CalDAV plugin that
     * validated everything would turn a WebDAV server into a calendar store.
     */
    public function testAFileOutsideACalendarIsNotChecked(): void
    {
        self::assertSame(201, $this->putting('/spare/anything.txt', 'This is a note.')->status());
    }

    /**
     * §5.3.2.1: "(CALDAV:valid-calendar-data): The resource submitted in the
     * PUT request […] MUST be valid data for the media type being specified
     * (i.e., MUST contain valid iCalendar data)."
     */
    public function testRefusesSomethingThatIsNoCalendar(): void
    {
        $response = $this->putting('/calendars/work/new.ics', 'This is a note, not a calendar.');

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * Each limit, refused by its own name through a real request — because a
     * guard that was never wired would let every one of them through.
     *
     * @param string $precondition The precondition the case expects
     * @param int $status The status chosen for it
     * @param string $object The calendar object that breaks it
     * @param Limits|null $limits The limits it is refused under, where the
     *                            default figure is no part of the subject
     */
    #[DataProvider('brokenLimits')]
    public function testEachLimitIsRefusedByName(
        string $precondition,
        int $status,
        string $object,
        ?Limits $limits = null,
    ): void {
        $response = $this->putting('/calendars/work/new.ics', $object, $limits);

        self::assertSame($status, $response->status());
        self::assertStringContainsString($precondition, (string) $response->body());
    }

    /**
     * @return iterable<string, array{string, int, string}|array{string, int, string, Limits}>
     */
    public static function brokenLimits(): iterable
    {
        yield 'supported-calendar-data' => [
            'supported-calendar-data',
            415,
            str_replace("VERSION:2.0\r\n", "VERSION:1.0\r\n", self::meeting()),
        ];

        yield 'supported-calendar-component' => [
            'supported-calendar-component',
            403,
            str_replace('VEVENT', 'VPOLL', self::meeting()),
        ];

        yield 'min-date-time' => [
            'min-date-time',
            403,
            str_replace('20260105T120000Z', '18991231T120000Z', self::meeting()),
        ];

        yield 'max-date-time' => [
            'max-date-time',
            403,
            str_replace('20260105T120000Z', '21000101T120000Z', self::meeting()),
        ];

        // **A series that really ends, and a limit lowered to meet it.** What
        // this case is about is that the guard answers under this name
        // through a real request; the size of the figure is not its subject,
        // and `CalDav/LimitsTest` is where the figure is. Written as a rule
        // that never stops and left at the default 5000, it counted 5001
        // instances through the whole expansion and cost **97.6 s of the
        // 146.5 s** this file takes under path coverage — one case of 97,
        // which made shard 1 the longest job of the run at 266 s and the run
        // itself 333 s. The fifteen-minute CI bound, and the same shape
        // as the eleven turns of #152.
        yield 'max-instances' => [
            'max-instances',
            403,
            str_replace("END:VEVENT\r\n", "RRULE:FREQ=DAILY;COUNT=2\r\nEND:VEVENT\r\n", self::meeting()),
            new Limits(maxInstances: 1),
        ];
    }

    /**
     * The two limits a deployment is most likely to lower, lowered — so that
     * the figure the guard uses is the figure the property published.
     */
    public function testTheLimitsTheGuardKeepsAreTheOnesItWasGiven(): void
    {
        $tiny = $this->putting('/calendars/work/new.ics', self::meeting(), new Limits(maxResourceSize: 10));

        self::assertSame(413, $tiny->status());
        self::assertStringContainsString('max-resource-size', (string) $tiny->body());

        $crowded = str_replace(
            "END:VEVENT\r\n",
            "ATTENDEE:mailto:a@example.com\r\nATTENDEE:mailto:b@example.com\r\nEND:VEVENT\r\n",
            self::meeting(),
        );
        $refused = $this->putting('/calendars/work/new.ics', $crowded, new Limits(maxAttendees: 1));

        self::assertSame(403, $refused->status());
        self::assertStringContainsString('max-attendees-per-instance', (string) $refused->body());
    }

    /**
     * **A calendar that narrows its kinds narrows what it takes**, which is
     * the other half of §5.2.3's permission: the property a client set at
     * `MKCALENDAR` is the one the guard holds an object to.
     */
    public function testACalendarThatTakesOnlyToDosRefusesAnEvent(): void
    {
        $response = $this->putting('/calendars/todo/new.ics', self::meeting());

        self::assertSame(403, $response->status());
        self::assertStringContainsString('supported-calendar-component', (string) $response->body());
    }

    /**
     * §6.3.2 of RFC 6352 and §5.3.2 of this one agree: a `PUT` at a mapped URI
     * updates what is there, and that raises a different event than a creation
     * does. A guard wired to only one of the two would let a client replace a
     * good object with anything at all.
     */
    public function testReplacingAnObjectIsCheckedToo(): void
    {
        $response = $this->putting('/calendars/work/meeting.ics', 'This is a note, not a calendar.');

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * §5.3.2.1 names `COPY` and `MOVE` in the same breath as `PUT`, so an
     * object cannot be reached into a calendar sideways.
     */
    public function testACopyIntoACalendarIsCheckedToo(): void
    {
        $response = $this->transferring('COPY', '/spare/note.txt', '/calendars/work/note.txt');

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    public function testAMoveIntoACalendarIsCheckedToo(): void
    {
        $response = $this->transferring('MOVE', '/spare/note.txt', '/calendars/work/note.txt');

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * And an object that is fine goes through all three ways.
     */
    public function testAGoodObjectMayBeMovedIn(): void
    {
        self::assertSame(201, $this->transferring('MOVE', '/spare/good.ics', '/calendars/work/good.ics')->status());
    }

    /**
     * A collection being transferred is §4.2's business rather than §5.3.2.1's:
     * that section applies to "a calendar object resource", and a folder is not
     * one.
     */
    public function testAFolderMovedIntoACalendarIsNotCheckedAsAnObject(): void
    {
        self::assertSame(201, $this->transferring('MOVE', '/spare/folder', '/calendars/work/folder')->status());
    }

    /**
     * **A calendar that narrows its kinds takes the kinds it named** — all of
     * them, as it spelled them. §5.2.3 lets a client "initialize the value of
     * this property when creating a new calendar collection with MKCALENDAR",
     * and §3.1 of RFC 5545 makes the names case-insensitive, so a plugin that
     * read only the first `comp`, or only a shouted one, would refuse a
     * calendar its own kind.
     */
    public function testACalendarTakesEveryKindItNamedHoweverItSpelledIt(): void
    {
        $journal = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . "BEGIN:VJOURNAL\r\nUID:3@example.com\r\nDTSTAMP:20260101T000000Z\r\nEND:VJOURNAL\r\n"
            . "END:VCALENDAR\r\n";

        self::assertSame(201, $this->putting('/calendars/jobs/note.ics', $journal)->status());
    }

    /**
     * And it still refuses a kind it did not name, which is the other half of
     * the same sentence.
     */
    public function testACalendarRefusesAKindItDidNotName(): void
    {
        $response = $this->putting('/calendars/jobs/meeting.ics', self::meeting());

        self::assertSame(403, $response->status());
        self::assertStringContainsString('supported-calendar-component', (string) $response->body());
    }

    /**
     * **A store that hands out a stream is read as readily as one that hands
     * out a string.** `IFile::get()` says "The content, as a stream wherever
     * the backend has one" — and on the `COPY`/`MOVE` path there is no event
     * to put a stream back into, which is the case this covers.
     */
    public function testAStreamedObjectIsReadOnTheWayIn(): void
    {
        self::assertSame(
            201,
            $this->transferring('MOVE', '/spare/streamed.ics', '/calendars/work/streamed.ics')->status(),
        );
    }

    /**
     * **The guard itself, on both events it listens to.** Each rule above is
     * driven through a real request, which proves the listener is wired; this
     * holds the listener to the two answers it has — nothing to say about a
     * file outside a calendar, and a named refusal for one inside.
     */
    public function testTheGuardHasNothingToSayAboutAFileOutsideACalendar(): void
    {
        (new CalDav($this->server()))->validateTheObject(
            new BeforeCreateFile('spare/anything.txt', 'This is a note, not a calendar.'),
        );

        $this->expectNotToPerformAssertions();
    }

    public function testTheGuardRefusesANonObjectInsideACalendar(): void
    {
        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('valid-calendar-data');

        (new CalDav($this->server()))->validateTheObject(
            new BeforeWriteContent('calendars/work/meeting.ics', 'This is a note, not a calendar.'),
        );
    }

    /**
     * **Every mutation of a `PROPPATCH` is judged, not just the first.**
     * RFC 4918 §9.2 has the instructions carried out in the order they were
     * sent and every property accounted for, so a guard that stopped at the
     * first thing it recognised would wave the rest through.
     *
     * @param array<string, string> $mutations What the request asks for, in
     *                                         the order it asks
     */
    #[DataProvider('mutationsInTheWay')]
    public function testEveryMutationIsJudgedAndNotJustTheFirst(array $mutations): void
    {
        $timezone = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

        self::assertSame(409, $this->changing($mutations)[$timezone] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function mutationsInTheWay(): iterable
    {
        $timezone = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

        yield 'behind a protected one' => [[
            '{urn:ietf:params:xml:ns:caldav}max-resource-size' => '1024',
            $timezone => 'Europe/Berlin',
        ]];

        yield 'behind one nobody here claims' => [[
            '{urn:ietf:params:xml:ns:caldav}calendar-description' => 'Team events',
            $timezone => 'Europe/Berlin',
        ]];
    }

    /**
     * **And a time zone written in lower case is a time zone.** §5.2.10 asks
     * for "a valid iCalendar object containing a single valid VTIMEZONE
     * component", and RFC 5234 §2.3 makes the grammar's own spelling
     * case-insensitive — refusing one would refuse what the memo allows.
     */
    public function testATimeZoneWrittenInLowerCaseIsAccepted(): void
    {
        $name = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';
        $quiet = "begin:vcalendar\r\nversion:2.0\r\nprodid:-//x//y//EN\r\n"
            . "begin:vtimezone\r\ntzid:US-Eastern\r\nbegin:standard\r\ndtstart:19671029T020000\r\n"
            . "tzoffsetfrom:-0400\r\ntzoffsetto:-0500\r\nend:standard\r\nend:vtimezone\r\nend:vcalendar\r\n";

        self::assertArrayNotHasKey($name, $this->changing([$name => $quiet]));
    }

    /**
     * **A description keeps the language it was written in**, which §5.2.1
     * makes a MUST in as many words: "An xml:lang attribute indicating the
     * human language of the description SHOULD be set for this property by
     * clients or through server provisioning. **Servers MUST return any
     * xml:lang attribute if set for the property.**"
     *
     * The property is a dead one here — §5.2.1 says it "MAY be protected", and
     * a description nobody can write is no use to anybody — so keeping the
     * attribute is the storage's and the writer's doing rather than this
     * plugin's. It is asserted through a whole round trip because that is the
     * only place the MUST can be seen: a value flattened to its text on the
     * way in would come back out looking right and saying less.
     */
    public function testADescriptionKeepsTheLanguageItWasWrittenIn(): void
    {
        $server = new Server(new Tree($this->tree()));

        (new CalDav($server))->register(new Report($server));
        (new DeadProperties(new MemoryPropertyStorage()))->registerOn($server->events());

        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));
        $server->onMethod('PROPFIND', (new PropFind($server))(...));

        $patched = $server->handle(new Request('PROPPATCH', '/calendars/work', body: new Body(
            '<D:propertyupdate xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav"><D:set><D:prop>'
            . '<C:calendar-description xml:lang="fr-CA">Calendrier de Mathilde</C:calendar-description>'
            . '</D:prop></D:set></D:propertyupdate>',
        )));

        self::assertSame(207, $patched->status());
        self::assertStringContainsString('200 OK', (string) $patched->body());

        $described = (string) $server->handle(new Request(
            'PROPFIND',
            '/calendars/work',
            new Headers(['Depth' => '0']),
            new Body(
                '<D:propfind xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">'
                . '<D:prop><C:calendar-description/></D:prop></D:propfind>',
            ),
        ))->body();

        self::assertStringContainsString('Calendrier de Mathilde', $described);
        self::assertStringContainsString('fr-CA', $described);
    }

    /**
     * **§4.1's rules reach a real request** (R-CAL-07). The rules themselves
     * are {@see \DavServices\CalDav\CalendarObject}'s, with cases of their
     * own; this is the one that shows the guard asks them at all.
     */
    public function testAnObjectThatIsNoResourceIsRefusedOnAPut(): void
    {
        $twoKinds = str_replace(
            "END:VCALENDAR\r\n",
            "BEGIN:VTODO\r\nUID:2@example.com\r\nDTSTAMP:20260101T000000Z\r\nEND:VTODO\r\nEND:VCALENDAR\r\n",
            self::meeting(),
        );
        $response = $this->putting('/calendars/work/two.ics', $twoKinds);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-object-resource', (string) $response->body());
    }

    /**
     * **§4.1: "The UID property value of the calendar components contained in
     * a calendar object resource MUST be unique in the scope of the calendar
     * collection in which they are stored."** R-CAL-05 asks for it by the name
     * §5.3.2.1 gives it.
     *
     * **And the answer says where it is taken**, which the same section asks
     * for: "Servers SHOULD report the URL of the resource that is already
     * making use of the same UID property value in the DAV:href element."
     */
    public function testAUidAlreadyInUseInThatCalendarIsRefused(): void
    {
        $response = $this->putting('/calendars/work/again.ics', self::meeting());

        self::assertSame(403, $response->status());
        self::assertStringContainsString('no-uid-conflict', (string) $response->body());
        self::assertStringContainsString('/calendars/work/meeting.ics', (string) $response->body());
    }

    /**
     * **Replacing an object is not a conflict with itself.** §5.3.2 has a
     * `PUT` at a mapped URI update what is there, so counting the object being
     * replaced would make a correction impossible.
     */
    public function testReplacingAnObjectWithTheSameUidIsAllowed(): void
    {
        self::assertSame(
            204,
            $this->putting('/calendars/work/meeting.ics', self::meeting('Moved to Tuesday'))->status(),
        );
    }

    /**
     * **The scope is one calendar.** §4.1 says "in the scope of the calendar
     * collection in which they are stored", so the same `UID` in another
     * calendar of the same principal is no conflict — and a server that
     * thought otherwise would stop a client keeping a copy of its own meeting
     * in a second calendar.
     */
    public function testTheSameUidInAnotherCalendarIsNoConflict(): void
    {
        self::assertSame(201, $this->putting('/calendars/holiday/same.ics', self::meeting())->status());
    }

    /**
     * **And it reaches down.** §4.2 lets a calendar hold "collections that are
     * not calendar collections", so an object in a folder inside the calendar
     * is stored in that calendar — and its `UID` is taken.
     */
    public function testTheScopeReachesIntoAFolderInsideTheCalendar(): void
    {
        $response = $this->putting('/calendars/work/attachments/buried.ics', self::meeting());

        self::assertSame(403, $response->status());
        self::assertStringContainsString('no-uid-conflict', (string) $response->body());
    }

    /**
     * **A `UID` taken in a folder inside the calendar is taken**, and the
     * answer names where: §4.1 scopes uniqueness to "the calendar collection
     * in which they are stored", and §4.2 lets that collection hold
     * "collections that are not calendar collections".
     *
     * The same walk passes a file that is no calendar object and one the store
     * kept with an empty `UID` before anything validated it. Neither is a
     * conflict with anything, and neither may stop the walk — a guard that
     * choked on what a store already holds would make the calendar unusable.
     */
    public function testAUidTakenInAFolderInsideTheCalendarIsFound(): void
    {
        $response = $this->putting(
            '/calendars/work/duplicate.ics',
            self::meeting('A second copy', '6@example.com'),
        );

        self::assertSame(403, $response->status());
        self::assertStringContainsString('no-uid-conflict', (string) $response->body());
        self::assertStringContainsString('/calendars/work/attachments/buried.ics', (string) $response->body());
    }

    /**
     * **A resource of nothing but time zones has no `UID` to clash with**, so
     * a calendar that takes one takes two. A `VTIMEZONE` carries a `TZID`
     * instead of a `UID` (RFC 5545 §3.6.5), and a guard that asked the
     * collection about a `UID` there would refuse the second zone a client
     * stored.
     */
    public function testACalendarThatTakesTimeZonesTakesTwoOfThem(): void
    {
        self::assertSame(201, $this->putting('/calendars/zones/eastern.ics', self::zone('US-Eastern'))->status());
        self::assertSame(201, $this->putting('/calendars/zones/berlin.ics', self::zone('Europe/Berlin'))->status());
    }

    /**
     * **And a calendar that does not announce them does not take one**, which
     * is the other half of §5.2.3: the `VTIMEZONE` tag "MUST only be specified
     * if support for calendar object resources that only contain VTIMEZONE
     * components is provided or desired". The server's own default does not
     * name it, so a bare zone belongs nowhere but a calendar that asked for
     * one.
     */
    public function testACalendarThatDoesNotAnnounceThemRefusesABareZone(): void
    {
        $response = $this->putting('/calendars/work/eastern.ics', self::zone('US-Eastern'));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('supported-calendar-component', (string) $response->body());
    }

    /**
     * **Skipping the resource being written does not end the walk.** §5.3.2
     * lets a `PUT` replace what is at a mapped URI, so the object there is not
     * its own conflict — but everything behind it in the calendar still is,
     * and a guard that stopped at the skip would let a client take a `UID`
     * that is already in use one folder along.
     */
    public function testReplacingAnObjectWithAUidTakenElsewhereIsStillRefused(): void
    {
        $response = $this->putting(
            '/calendars/work/meeting.ics',
            self::meeting('Renamed onto a taken UID', '6@example.com'),
        );

        self::assertSame(403, $response->status());
        self::assertStringContainsString('no-uid-conflict', (string) $response->body());
        self::assertStringContainsString('/calendars/work/attachments/buried.ics', (string) $response->body());
    }

    /**
     * **The `UID` behind a time zone is found.** A `VTIMEZONE` comes first in
     * almost every object a client sends and carries no `UID` of its own
     * (RFC 5545 §3.6.5), so a guard that gave up there would ask nothing of
     * the event behind it — and the commonest object of all would walk past
     * the uniqueness rule.
     */
    public function testTheUidBehindATimeZoneIsStillAsked(): void
    {
        $withZone = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:US-Eastern\r\nBEGIN:STANDARD\r\nDTSTART:19671029T020000\r\n"
            . "TZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
            . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART;TZID=US-Eastern:20260105T120000\r\nSUMMARY:A meeting in a zone\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
        $response = $this->putting('/calendars/work/zoned.ics', $withZone);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('no-uid-conflict', (string) $response->body());
    }

    /**
     * **Coming back out of a folder is part of the walk.** §4.2 lets a
     * calendar hold "collections that are not calendar collections", and a
     * listing puts them among the objects — so a walk that stopped when a
     * folder had nothing to say would miss every object after it.
     */
    public function testAUidTakenAfterAFolderIsStillFound(): void
    {
        $response = $this->putting(
            '/calendars/work/another.ics',
            self::meeting('A second copy', '7@example.com'),
        );

        self::assertSame(403, $response->status());
        self::assertStringContainsString('no-uid-conflict', (string) $response->body());
        self::assertStringContainsString('/calendars/work/later.ics', (string) $response->body());
    }

    /**
     * **A `MOVE` does not conflict with itself**, because the object at the
     * source is on its way out — counting it would make renaming an object
     * impossible. A `COPY` leaves the source where it is, so there it is a
     * conflict like any other.
     */
    public function testAMoveWithinACalendarIsNoConflictButACopyIs(): void
    {
        self::assertSame(
            201,
            $this->transferring('MOVE', '/calendars/work/meeting.ics', '/calendars/work/renamed.ics')->status(),
        );

        $copied = $this->transferring('COPY', '/calendars/work/meeting.ics', '/calendars/work/twice.ics');

        self::assertSame(403, $copied->status());
        self::assertStringContainsString('no-uid-conflict', (string) $copied->body());
    }

    /**
     * **`register()` wires the guards, and this is what proves it.** Each rule
     * above is driven through the listener or a real request; without the
     * wiring, every one of them would pass and the server would keep none of
     * them.
     */
    public function testRegisterWiresTheGuards(): void
    {
        $server = new Server(new Tree($this->tree()));

        $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));

        // **The request is aimed where a store would gladly make a calendar**,
        // which is the only shape that tells the plugin apart from the node
        // half: aimed straight at a calendar it is refused either way, because
        // a calendar is deliberately no extended collection.
        self::assertSame(
            201,
            $server->handle(new Request('MKCALENDAR', '/calendars/work/attachments/nested'))->status(),
            'unwired, the store makes it',
        );

        $guarded = new Server(new Tree($this->tree()));

        (new CalDav($guarded))->register(new Report($guarded));
        $guarded->onMethod('MKCALENDAR', (new MkCalendar($guarded))(...));
        $guarded->onMethod('MOVE', (new Move($guarded))(...));

        self::assertSame(
            403,
            $guarded->handle(new Request('MKCALENDAR', '/calendars/work/attachments/nested'))->status(),
        );
        self::assertSame(
            403,
            $guarded->handle(new Request(
                'MOVE',
                '/calendars/holiday',
                headers: new Headers(['Destination' => '/calendars/work/holiday']),
            ))->status(),
        );

        // All three seams, because each is its own `on()` call and each was
        // separately deletable until this looked.
        $guarded->onMethod('COPY', (new Copy($guarded))(...));

        self::assertSame(
            403,
            $guarded->handle(new Request(
                'COPY',
                '/calendars/holiday',
                headers: new Headers(['Destination' => '/calendars/work/copy']),
            ))->status(),
        );

        // And the two property seams, for the same reason: each `on()` call
        // was separately deletable with every property test still green,
        // because those call the listener rather than the server.
        $guarded->onMethod('PROPFIND', (new PropFind($guarded))(...));
        $guarded->onMethod('PROPPATCH', (new PropPatch($guarded))(...));

        $answered = (string) $guarded->handle(new Request(
            'PROPFIND',
            '/calendars/work',
            headers: new Headers(['Depth' => '0']),
            body: new Body(
                '<?xml version="1.0"?><D:propfind xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">'
                . '<D:prop><C:max-resource-size/></D:prop></D:propfind>',
            ),
        ))->body();

        self::assertStringContainsString('10485760', $answered, 'unwired, nobody answers the property');

        $refused = (string) $guarded->handle(new Request(
            'PROPPATCH',
            '/calendars/work',
            body: new Body(
                '<?xml version="1.0"?><D:propertyupdate xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">'
                . '<D:set><D:prop><C:max-resource-size>1024</C:max-resource-size></D:prop></D:set>'
                . '</D:propertyupdate>',
            ),
        ))->body();

        self::assertStringContainsString('cannot-modify-protected-property', $refused);
    }

    /**
     * One `VTIMEZONE` and nothing else, which §5.2.3 calls a calendar object
     * resource of its own kind.
     */
    private static function zone(string $tzid): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . 'BEGIN:VTIMEZONE' . "\r\nTZID:" . $tzid . "\r\nBEGIN:STANDARD\r\n"
            . "DTSTART:19671029T020000\r\nTZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\n"
            . "END:STANDARD\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n";
    }

    /**
     * One `VEVENT` within every limit, in a calendar object a client would
     * send.
     */
    private static function meeting(string $summary = 'One-off Meeting', string $uid = '1@example.com'): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . 'BEGIN:VEVENT' . "\r\nUID:" . $uid . "\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T120000Z\r\n" . 'SUMMARY:' . $summary . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * What the plugin answers for one property on one node, or null where it
     * says nothing.
     */
    private function answerFor(
        string $property,
        ?INode $node = null,
        ?CalDav $plugin = null,
        PropFindForm $form = PropFindForm::Named,
        bool $named = true,
    ): Element|string|null {
        $node ??= Calendar::of(new MemoryCollection('work'));
        $plugin ??= new CalDav($this->server());
        $result = new PropFindResult('calendars/work', $form, $named ? [$property] : []);

        $plugin->describe(new PropertiesRequested($result, $node));

        return ($result->byStatus()[200] ?? [])[$property] ?? null;
    }

    /**
     * What the plugin itself decided about a `PROPPATCH`, as statuses by
     * property name.
     *
     * **What is still open is left out**, and that is the whole point of the
     * helper: `byStatus()` answers for every property of the request, `424` for
     * the ones nobody has settled, so a property this plugin says nothing about
     * would otherwise look refused. An absent key here means the store gets to
     * answer.
     *
     * @param array<string, Element|string|null> $mutations
     *
     * @return array<string, int>
     */
    private function changing(array $mutations): array
    {
        $result = new PropPatchResult('calendars/work', $mutations);

        (new CalDav($this->server()))->guardChangingProperties(new PropertiesChanging(
            $result,
            Calendar::of(new MemoryCollection('work')),
        ));

        $open = $result->open();
        $statuses = [];

        foreach ($result->byStatus() as $status => $properties) {
            foreach (array_keys($properties) as $name) {
                if (!array_key_exists($name, $open)) {
                    $statuses[$name] = $status;
                }
            }
        }

        return $statuses;
    }

    /**
     * The condition the plugin names for each property it refused.
     *
     * @param array<string, Element|string|null> $mutations
     *
     * @return array<string, string>
     */
    private function conditionOf(array $mutations): array
    {
        $result = new PropPatchResult('calendars/work', $mutations);

        (new CalDav($this->server()))->guardChangingProperties(new PropertiesChanging(
            $result,
            Calendar::of(new MemoryCollection('work')),
        ));

        return array_map(
            static fn (Element|string $condition): string => $condition instanceof Element
                ? $condition->name()
                : $condition,
            $result->errors(),
        );
    }

    /**
     * @return list<string>
     */
    private function hrefsIn(Element $property): array
    {
        return array_map(static fn (Element $href): string => $href->text(), $property->children());
    }

    private function principal(string $name): Principal
    {
        return new Principal(new PrincipalInfo($name, $name));
    }

    private function putting(string $path, string $body, ?Limits $limits = null): Response
    {
        $server = $this->serverTaking($limits);

        return $server->handle(new Request('PUT', $path, body: new Body($body)));
    }

    private function transferring(string $method, string $from, string $to): Response
    {
        $server = $this->serverTaking();

        return $server->handle(new Request($method, $from, headers: new Headers(['Destination' => $to])));
    }

    /**
     * A server with the plugin wired and the methods §5.3.2.1 names.
     */
    private function serverTaking(?Limits $limits = null): Server
    {
        $server = new Server(new Tree($this->tree()));

        (new CalDav($server, limits: $limits ?? new Limits()))->register(new Report($server));

        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));

        return $server;
    }

    private function transfer(BeforeCopy|BeforeMove $event): void
    {
        (new CalDav($this->server()))->refuseABadDestination($event);
    }

    private function server(): Server
    {
        $server = new Server(new Tree($this->tree()));

        (new CalDav($server))->register(new Report($server));

        $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));

        return $server;
    }

    /**
     * A home with one calendar that holds a plain folder, a calendar beside
     * it, something that is no calendar, and a folder with a calendar in it.
     */
    private function tree(): MemoryCollection
    {
        // §4.2(a) allows "collections that are not calendar collections"
        // inside a calendar, and a store able to make calendars is one of
        // those — which makes it the only place where this plugin is the
        // *only* thing standing between a client and §4.2(b). Aimed straight
        // at a calendar, a request is refused whether the plugin is there or
        // not, because a calendar is deliberately no extended collection.
        $attachments = new MemoryCalendarHome('attachments');

        $attachments->add(new MemoryFile('buried.ics', self::meeting('Buried', '6@example.com')));
        $attachments->add(new MemoryFile('readme.txt', 'Not a calendar object at all.'));
        $attachments->add(new MemoryFile('broken.ics', str_replace(
            'UID:1@example.com',
            'UID:',
            self::meeting('Kept before anything validated it'),
        )));

        $work = (new MemoryCollection('work'))
            ->add(new MemoryFile('meeting.ics', self::meeting()))
            ->add($attachments)
            ->add(new MemoryFile('later.ics', self::meeting('After the folder', '7@example.com')));

        // A calendar that narrowed its kinds at MKCALENDAR, which §5.2.3
        // licenses — the one shape that shows the guard reading the
        // collection's own property rather than the server's default.
        $narrowed = new Element('{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set');

        $narrowed->append(new Element('{urn:ietf:params:xml:ns:caldav}comp', ['name' => 'VTODO']));

        $todo = new MemoryPropertyCollection('todo');

        $todo->patchProperties(['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => $narrowed]);

        $calendars = new MemoryCalendarHome('calendars');

        // Two kinds, written quietly: §5.2.3 lets a client name them and
        // RFC 5545 §3.1 lets it name them in any case it likes.
        $quiet = new Element('{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set');

        $quiet->append(new Element('{urn:ietf:params:xml:ns:caldav}comp', ['name' => 'vtodo']));
        $quiet->append(new Element('{urn:ietf:params:xml:ns:caldav}comp', ['name' => 'vjournal']));

        $jobs = new MemoryPropertyCollection('jobs');

        $jobs->patchProperties(['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => $quiet]);

        // §5.2.3: "The empty-element tag `<C:comp name="VTIMEZONE"/>` MUST
        // only be specified if support for calendar object resources that
        // only contain VTIMEZONE components is provided or desired." This is
        // the calendar that provides it.
        $onlyZones = new Element('{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set');

        $onlyZones->append(new Element('{urn:ietf:params:xml:ns:caldav}comp', ['name' => 'VTIMEZONE']));

        $zones = new MemoryPropertyCollection('zones');

        $zones->patchProperties(['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => $onlyZones]);

        $calendars->add(Calendar::of($work));
        $calendars->add(Calendar::of($todo));
        $calendars->add(Calendar::of($jobs));
        $calendars->add(Calendar::of($zones));
        $calendars->add(Calendar::of(new MemoryCollection('holiday')));
        $calendars->add(new MemoryFile('loose.ics', 'BEGIN:VCALENDAR'));

        $spare = (new MemoryCollection('spare'))
            ->add(Calendar::of(new MemoryCollection('buried')))
            ->add(new MemoryFile('note.txt', 'This is a note.'))
            ->add(new MemoryFile('good.ics', self::meeting('A spare meeting', '3@example.com')))
            ->add(new StreamFile('streamed.ics', self::meeting('A streamed meeting', '4@example.com')))
            ->add(new MemoryCollection('folder'));

        return (new MemoryCollection(''))
            ->add($calendars)
            ->add($spare)
            ->add((new MemoryCollection('drafts'))
                ->add(new MemoryCollection('notes'))
                ->add(new MemoryFile('sketch.ics', self::meeting())));
    }
}
