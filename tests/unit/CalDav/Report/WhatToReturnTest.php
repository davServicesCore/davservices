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

namespace DavServices\Tests\Unit\CalDav\Report;

use DateTimeZone;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Moments;
use DavServices\CalDav\Report\WhatToReturn;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Property\LiveProperties;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\VObject\Component;
use DavServices\Xml\MultiStatus;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for what a report returns about one calendar object. R-CAL-10,
 * R-CAL-11. P6-06.
 *
 * **The three reports of RFC 4791 answer the same question about an object.**
 * §7.9 says so of the multiget — it "is similar to the CALDAV:calendar-query
 * REPORT (see Section 7.8), except that it takes a list of DAV:href elements,
 * instead of a CALDAV:filter element, to determine which calendar object
 * resources to return" — and §7.8 and §7.9 both read the same optional
 * property group and both answer calendar data "in the CALDAV:calendar-data
 * XML element inside the DAV:propstat XML element". Written twice, the two
 * would sooner or later disagree about which of them was right.
 *
 * The piece that makes this more than a parser is §9.6's note: the
 * `CALDAV:calendar-data` element "is not a WebDAV property and, as such, is
 * not returned in PROPFIND responses". It arrives inside `DAV:prop` all the
 * same, so it has to be taken out before the property machinery is asked —
 * otherwise the one thing the client came for comes back as `404`.
 */
#[CoversClass(WhatToReturn::class)]
final class WhatToReturnTest extends TestCase
{
    private const OBJECT = '/calendars/work/meeting.ics';

    private const MEETING = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nSUMMARY:A Meeting\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    private const DATA = '<calendar-data xmlns="urn:ietf:params:xml:ns:caldav"/>';
    /**
     * An event whose end falls in the hour New York skips on 8 March 2026, so
     * that the start names a moment and the end names none at all.
     */
    private const ACROSS_THE_GAP = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
        . "BEGIN:VEVENT\r\nUID:11@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART;TZID=America/New_York:20260308T013000\r\n"
        . "DTEND;TZID=America/New_York:20260308T023000\r\n"
        . "SUMMARY:Across The Gap\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** A rule that names a day which never comes, so the walk never ends. */
    private const A_RULE_THAT_SPINS = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
        . "BEGIN:VEVENT\r\nUID:13@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260308T013000Z\r\nDTEND:20260308T023000Z\r\nSUMMARY:Never Comes\r\n"
        . "RRULE:FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** The same hour on the near side of the gap, where both ends are moments. */
    private const BEFORE_THE_GAP = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
        . "BEGIN:VEVENT\r\nUID:12@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART;TZID=America/New_York:20260308T003000\r\n"
        . "DTEND;TZID=America/New_York:20260308T013000\r\n"
        . "SUMMARY:Before The Gap\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** The day the clocks go forward in New York, as an expansion asks for it. */
    private const THE_DAY = '<calendar-data xmlns="urn:ietf:params:xml:ns:caldav">'
        . '<expand xmlns="urn:ietf:params:xml:ns:caldav" start="20260308T000000Z" end="20260309T000000Z"/>'
        . '</calendar-data>';

    /** The same expansion with a WebDAV property beside it, which fares its own way. */
    private const THE_DAY_AND_AN_ETAG = '<D:prop xmlns:D="DAV:"><D:getetag/>' . self::THE_DAY . '</D:prop>';

    /** The expansion on its own, where no WebDAV property was asked for. */
    private const ONLY_THE_DAY = '<D:prop xmlns:D="DAV:">' . self::THE_DAY . '</D:prop>';


    /**
     * **§7.8: "Calendar data is being returned in the CALDAV:calendar-data XML
     * element inside the DAV:propstat XML element."** So it comes back beside
     * the WebDAV properties and under their status.
     */
    public function testTheObjectAndThePropertiesComeBackTogether(): void
    {
        $written = $this->describing('<D:prop xmlns:D="DAV:"><D:getetag/>' . self::DATA . '</D:prop>');

        self::assertStringContainsString('<d:getetag>', $written);
        self::assertStringContainsString('SUMMARY:A Meeting', $written);
        self::assertStringContainsString('<d:status>HTTP/1.1 200 OK</d:status>', $written);
        self::assertSame(1, substr_count($written, '<d:propstat>'), 'one status for both');
    }

    /**
     * A `DAV:prop` naming properties and no calendar data is the ordinary
     * `PROPFIND`-shaped request, and §7.8 asks for it to be answered as one:
     * "the response should follow the same behavior as PROPFIND with respect
     * to the DAV:multistatus response elements used to return specific
     * property results".
     */
    public function testPropertiesWithoutTheObjectAreAnsweredOnTheirOwn(): void
    {
        $written = $this->describing('<D:prop xmlns:D="DAV:"><D:getetag/></D:prop>');

        self::assertStringContainsString('<d:getetag>', $written);
        self::assertStringNotContainsString('BEGIN:VCALENDAR', $written);
    }

    /**
     * **And a property nobody has is a `404`**, which §7.8 makes a MUST: "a
     * request to retrieve the value of a property that does not exist is an
     * error and MUST be noted with a response XML element that contains a 404
     * (Not Found) status value."
     */
    public function testAPropertyNobodyHasIsReportedAsMissing(): void
    {
        $written = $this->describing('<D:prop xmlns:D="DAV:"><D:displayname/></D:prop>');

        self::assertStringContainsString('<d:status>HTTP/1.1 404 Not Found</d:status>', $written);
        self::assertStringContainsString('<d:displayname/>', $written);
    }

    /**
     * **The calendar data is never one of those.** §9.6 is explicit that it is
     * no WebDAV property, so asking the property machinery about it would hand
     * the client a `404` for the only thing it came for.
     */
    public function testTheObjectIsNotReportedAsAPropertyNobodyHas(): void
    {
        $written = $this->describing('<D:prop xmlns:D="DAV:">' . self::DATA . '</D:prop>');

        self::assertStringContainsString('BEGIN:VCALENDAR', $written);
        self::assertStringNotContainsString('404', $written);
    }

    /**
     * A `DAV:prop` holding nothing but the calendar data leaves no WebDAV
     * property to ask about — and an empty `DAV:propstat` is not a shape
     * RFC 4918 §14.24 admits, so there is one propstat and it holds the data.
     */
    public function testAPropHoldingOnlyTheDataProducesOnePropstat(): void
    {
        $written = $this->describing('<D:prop xmlns:D="DAV:">' . self::DATA . '</D:prop>');

        self::assertSame(1, substr_count($written, '<d:propstat>'));
    }

    /**
     * RFC 4918 §14.24 gives a `DAV:response` two shapes, and this is the other
     * one: an href with a status. §9.5 makes the property group optional —
     * `((DAV:allprop | DAV:propname | DAV:prop)?, filter, timezone?)` — so a
     * client that named nothing wanted nothing, and answering `allprop` would
     * send calendar data nobody asked for.
     */
    public function testWithoutAPropertyRequestTheHrefComesBackWithAStatus(): void
    {
        $written = $this->describing('');

        self::assertStringContainsString('HTTP/1.1 200 OK', $written);
        self::assertStringNotContainsString('<d:propstat>', $written);
        self::assertStringNotContainsString('BEGIN:VCALENDAR', $written);
    }

    public function testPropnameAsksForTheNamesAlone(): void
    {
        $written = $this->describing('<D:propname xmlns:D="DAV:"/>');

        self::assertStringContainsString('<d:getetag/>', $written);
        self::assertStringNotContainsString('BEGIN:VCALENDAR', $written);
    }

    /**
     * §9.6's note again: `DAV:allprop` is about WebDAV properties, and
     * calendar data is not one of them.
     */
    public function testAllpropBringsThePropertiesAndNotTheObject(): void
    {
        $written = $this->describing('<D:allprop xmlns:D="DAV:"/>');

        self::assertStringContainsString('<d:getetag>', $written);
        self::assertStringNotContainsString('BEGIN:VCALENDAR', $written);
    }

    /**
     * §7.8's `CALDAV:supported-calendar-data` precondition is about the
     * request, so it is raised while the body is read rather than once per
     * object: a precondition is a reason not to run the report at all.
     */
    public function testAMediaTypeTheServerNeverAdvertisedIsRefusedWhileReading(): void
    {
        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('text/x-vcalendar');

        $this->whatToReturn(
            '<D:prop xmlns:D="DAV:"><calendar-data xmlns="urn:ietf:params:xml:ns:caldav" '
            . 'content-type="text/x-vcalendar"/></D:prop>',
        );
    }

    /**
     * And so is an expansion that names no range it can be read as: §9.6.5
     * makes both attributes `#REQUIRED`, and the whole `CALDAV:calendar-data`
     * is read once, before an object is fetched, rather than per object.
     */
    public function testAnExpansionThatNamesNoRangeIsRefusedWhileReading(): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('#REQUIRED');

        $this->whatToReturn(
            '<D:prop xmlns:D="DAV:"><calendar-data xmlns="urn:ietf:params:xml:ns:caldav">'
            . '<expand xmlns="urn:ietf:params:xml:ns:caldav" start="20260101T000000Z"/>'
            . '</calendar-data></D:prop>',
        );
    }

    /**
     * **And an expansion that does name one reaches the answer** (R-CAL-14):
     * §9.6.5 has the server "expand the recurrence set into calendar
     * components that define exactly one recurrence instance, and […] return
     * only those whose scheduled time intersect a specified time range".
     */
    public function testAnExpansionReachesTheAnswer(): void
    {
        $written = $this->describing(
            '<D:prop xmlns:D="DAV:"><calendar-data xmlns="urn:ietf:params:xml:ns:caldav">'
            . '<expand xmlns="urn:ietf:params:xml:ns:caldav" start="20260105T000000Z" end="20260106T000000Z"/>'
            . '</calendar-data></D:prop>',
        );

        self::assertStringContainsString('SUMMARY:A Meeting', $written);
        self::assertStringNotContainsString(
            'SUMMARY:A Meeting',
            $this->describing(
                '<D:prop xmlns:D="DAV:"><calendar-data xmlns="urn:ietf:params:xml:ns:caldav">'
                . '<expand xmlns="urn:ietf:params:xml:ns:caldav" start="20260301T000000Z" end="20260302T000000Z"/>'
                . '</calendar-data></D:prop>',
            ),
            'an instance outside the range',
        );
    }

    /**
     * **And a client that asked for less is answered with less**, which is
     * §9.6's own sentence: "one can explicitly specify the calendar components
     * and properties that should be returned in the calendar object resource
     * data". Which parts those are is
     * {@see \DavServices\CalDav\CalendarData}'s business; that it is asked at
     * all is this one's.
     */
    public function testTheDataComesBackAsNarrowlyAsItWasAskedFor(): void
    {
        $written = $this->describing(
            '<D:prop xmlns:D="DAV:"><calendar-data xmlns="urn:ietf:params:xml:ns:caldav">'
            . '<comp xmlns="urn:ietf:params:xml:ns:caldav" name="VCALENDAR">'
            . '<prop xmlns="urn:ietf:params:xml:ns:caldav" name="VERSION"/>'
            . '</comp></calendar-data></D:prop>',
        );

        self::assertStringContainsString('VERSION:2.0', $written);
        self::assertStringNotContainsString('PRODID', $written);
        self::assertStringNotContainsString('SUMMARY', $written);
    }

    /**
     * **A property that cannot be answered gets a status of its own**, which
     * is what a `DAV:propstat` is for: RFC 4918 §9.1 has the response "list
     * the properties and their values", and §13 groups them by the status each
     * came to. §7.9 wants an answer for every `DAV:href` the client named, so
     * the one property that failed may not take the response down with it.
     *
     * **409, and argued rather than picked.** RFC 7231 §6.5.8: "the request
     * could not be completed due to a conflict with the current state of the
     * target resource" — and the conflict is exactly that, the resource
     * holding a wall clock that §9.6.5's conversion has no moment for.
     * RFC 4918 §9.2.1 already spends 409 inside a `propstat` for a value
     * "whose semantics are not appropriate for the property", so the status is
     * WebDAV's own and not borrowed. `404` would deny a property §9.6 defines
     * and this resource has; `403` is about authority (RFC 7231 §6.5.3) and
     * nothing here is unauthorised; `500` would blame the server, which did
     * what was asked and found the answer unwritable — and R-CAL-09 forbids
     * answering a limit with a breakdown.
     *
     * **And no `DAV:error`.** §9.6.5 names no precondition and RFC 4918 §16
     * lists none that fits, so there is nothing to name; RFC 7231 §6.5.8 asks
     * instead for "enough information for a user to recognize the source of
     * the conflict", which RFC 4918 §14.25's `DAV:responsedescription`
     * carries.
     */
    public function testAnExpansionWithNoUtcEquivalentGetsAStatusOfItsOwn(): void
    {
        $written = $this->describing(self::ONLY_THE_DAY, self::ACROSS_THE_GAP);

        self::assertStringContainsString('HTTP/1.1 409 Conflict', $written);
        self::assertStringContainsString('calendar-data/>', $written);
        self::assertStringContainsString('<d:responsedescription>', $written);
        self::assertStringNotContainsString('SUMMARY', $written);
        self::assertStringNotContainsString('TZID', $written);
    }

    /**
     * **And the other half of that sentence is answered the same way.** §9.6.5
     * forbids the recurrence properties and the references to a zone in one
     * breath, and a series this server cannot write out as instances leaves
     * the same single shape of the object: one §9.6.5 does not admit. A rule
     * that names a day which never comes reaches R-CAL-08's hard limit, so the
     * ceiling needs no configuring to be met.
     */
    public function testAnExpansionThatKeptItsRuleGetsTheSameStatus(): void
    {
        $written = $this->describing(self::ONLY_THE_DAY, self::A_RULE_THAT_SPINS);

        self::assertStringContainsString('HTTP/1.1 409 Conflict', $written);
        self::assertStringContainsString('calendar-data/>', $written);
        self::assertStringContainsString('<d:responsedescription>', $written);
        // The four names are in the description, this section writing them
        // out itself, so it is the rule's own value that may not be there.
        self::assertStringNotContainsString('FREQ=YEARLY', $written);
        self::assertStringNotContainsString('SUMMARY', $written);
    }

    /**
     * **And an expansion that can be written in UTC keeps the ordinary
     * status**, without which the case above would hold on a report that
     * answered `409` to everything it was asked.
     */
    public function testAnExpansionWrittenInUtcKeepsItsOrdinaryStatus(): void
    {
        $written = $this->describing(self::ONLY_THE_DAY, self::BEFORE_THE_GAP);

        self::assertStringContainsString('HTTP/1.1 200 OK', $written);
        self::assertStringContainsString('DTEND:20260308T063000Z', $written);
        self::assertStringNotContainsString('409', $written);
        self::assertStringNotContainsString('<d:responsedescription>', $written);
    }

    /**
     * **And the properties that did come back are unaffected**, which is why
     * the status goes in the `DAV:propstat` and not on the response: RFC 4918
     * §13 has it that "a 'propstat' XML element MUST contain one 'prop' XML
     * element and one 'status' XML element", so a resource whose properties
     * fared two ways comes back as two of them under one `DAV:href`. The etag
     * is what a client came for in the first place — §7.9's whole purpose is
     * asking about the objects whose etags changed — and a failure to expand
     * one of them is no reason to withhold it.
     */
    public function testThePropertiesBesideItAreAnsweredAsUsual(): void
    {
        $written = $this->describing(self::THE_DAY_AND_AN_ETAG, self::ACROSS_THE_GAP);

        self::assertSame(1, substr_count($written, '<d:response>'));
        self::assertSame(2, substr_count($written, '<d:propstat>'));
        self::assertStringContainsString('<d:getetag>', $written);
        self::assertStringContainsString('HTTP/1.1 200 OK', $written);
        self::assertStringContainsString('HTTP/1.1 409 Conflict', $written);
    }

    /**
     * The href is handed in rather than worked out, because the reports answer
     * with different ones: a query names the resource it found, a multiget
     * echoes what the client asked for (§7.9).
     */
    public function testTheHrefIsTheOneItWasGiven(): void
    {
        $written = $this->describing('', self::MEETING, '/whatever/the/caller/says');

        self::assertStringContainsString('<d:href>/whatever/the/caller/says</d:href>', $written);
    }

    /**
     * §9.5 and §9.10 write the group as `(DAV:allprop | DAV:propname |
     * DAV:prop)?`, and RFC 4918 A.3 makes a body naming two of them an error
     * rather than a choice for this reader. It used to answer the `propname`.
     */
    public function testABodyThatAsksTwoWaysAtOnceIsRefused(): void
    {
        $this->expectException(BadRequest::class);

        $this->whatToReturn('<D:allprop xmlns:D="DAV:"/><D:propname xmlns:D="DAV:"/>');
    }

    private function describing(string $properties, string $object = self::MEETING, ?string $href = null): string
    {
        $server = $this->server();
        $report = new MultiStatus();

        $read = $this->object($object);

        $this->whatToReturn($properties, $server)->describe(
            $report,
            $href ?? self::OBJECT,
            self::OBJECT,
            $server->tree()->node(self::OBJECT),
            $read,
            new Moments($read, new DateTimeZone('UTC')),
        );

        return (new Writer())->write($report->toElement());
    }

    private function whatToReturn(string $properties, ?Server $server = null): WhatToReturn
    {
        $server ??= $this->server();
        $body = sprintf('<report xmlns="urn:ietf:params:xml:ns:caldav">%s</report>', $properties);

        return WhatToReturn::of($server, $server->reader()->parse($body));
    }

    private function server(): Server
    {
        $calendar = (new MemoryCollection('work'))->add(new MemoryFile('meeting.ics', self::MEETING));
        $home = (new MemoryCollection('calendars'))->add($calendar);
        $root = (new MemoryCollection(''))->add($home);

        // The live properties are wired up because §7.8 has the report answer
        // properties the way a `PROPFIND` does, and a server without them
        // would let these cases pass on a report that answered none.
        $events = new EventEmitter();
        $events->on(PropertiesRequested::class, (new LiveProperties())(...));

        return new Server(new Tree($root), $events);
    }

    private function object(string $text): Component
    {
        return CalendarObject::in($text) ?? self::fail('The case built something that is no calendar object.');
    }
}
