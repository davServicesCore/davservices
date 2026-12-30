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
use DavServices\CalDav\Method\MkCalendar;
use DavServices\CalDav\TimeZone;
use DavServices\Dav\Event\CollectionPropertiesChanging;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Report;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CalDav;
use DavServices\Tests\Unit\CalDav\MemoryCalendarHome;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryExtendedCollection;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-DAV-08 and R-CAL-04.
 *
 * **RFC 5689 §4 is one sentence, and it is a MUST**: "If a server supports
 * this extension and the other extension listed, then the server MUST support
 * use of the extended MKCOL method to achieve the same result as the MKxxx
 * method of the other extension." §4.1 names the one other extension it lists
 * — "CalDAV defines the MKCALENDAR method to create a calendar collection as
 * well as to set properties during creation" — and says how: by naming
 * `DAV:collection` and the calendar's own element in `DAV:resourcetype`.
 *
 * **Measured on `e2947ae`**, with `Plugin\CalDav` registered and a store that
 * makes calendars:
 *
 * - `MKCALENDAR` with a `CALDAV:calendar-timezone` of `this is not an
 *   iCalendar object` → `403` with `CALDAV:valid-calendar-data`, and nothing
 *   created.
 * - the same calendar asked for with an extended `MKCOL`, carrying the very
 *   same property → **`201 Created`**, and the broken time zone handed to the
 *   store.
 *
 * That is not "the same result". RFC 4791 §5.3.1 names the precondition —
 * "(CALDAV:valid-calendar-data): The time zone specified in the
 * CALDAV:calendar-timezone property MUST be a valid iCalendar object
 * containing a single valid VTIMEZONE component" — and a calendar that keeps
 * a time zone which is no time zone has nothing to resolve a floating time
 * against, which §5.2.2 says is what the property is for.
 *
 * **The answer is RFC 5689 §3's, not RFC 4791 §5.3.1.1's.** §3 asks for "a
 * single DAV:mkcol-response XML element, which MUST contain DAV:propstat XML
 * elements with the status of each property when the request fails due to a
 * failure to set one or more of the properties specified in the request body",
 * and a time zone that may not be stored is a property that failed to be set.
 * The property's own status is the `409` a `PROPPATCH` of the same value gets
 * from `Plugin\CalDav`, because §5.2.2 "lets a client set it either way and
 * the value it may hold is the same either way" — and the condition rides
 * inside the `propstat`, which RFC 4918 §16 asks for: the element MUST "appear
 * inside an 'error' element in the appropriate 'propstat" — the memo leaves
 * that closing apostrophe off, so the quotation stops where the memo does.
 *
 * **One rule, one home.** What counts as a time zone is `CalDav\TimeZone`'s
 * answer, and all three ways in — `MKCALENDAR`, `PROPPATCH` and now the
 * extended `MKCOL` — ask it. What differs is only the shape each memo demands
 * of the answer.
 *
 * @see \DavServices\Tests\Unit\CalDav\Method\MkCalendarTest for the
 *      `MKCALENDAR` side of the same precondition
 */
#[CoversClass(CalDav::class)]
#[CoversClass(MkCol::class)]
#[CoversClass(\DavServices\Xml\MkColResponse::class)]
#[CoversClass(CollectionPropertiesChanging::class)]
final class AResultThatWasNotTheSameTest extends TestCase
{
    /** RFC 4791 §5.2.2's example, shortened to the one observance it needs. */
    private const US_EASTERN = "BEGIN:VCALENDAR\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\nVERSION:2.0\r\n"
        . "BEGIN:VTIMEZONE\r\nTZID:US-Eastern\r\nBEGIN:STANDARD\r\nDTSTART:19671029T020000\r\n"
        . "TZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n";

    private const TIMEZONE = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

    /**
     * Values the precondition refuses, one per way of failing it.
     *
     * @return iterable<string, array{string}>
     */
    public static function timeZonesThatAreNone(): iterable
    {
        yield 'a zone name where an object belongs' => ['Europe/Berlin'];
        yield 'nothing at all' => [''];
        yield 'a calendar with no VTIMEZONE in it' => [
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//EN\r\nEND:VCALENDAR\r\n",
        ];
        yield 'two of them where the memo writes a single one' => [
            "BEGIN:VCALENDAR\r\nPRODID:-//Example Corp.//EN\r\nVERSION:2.0\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:US-Eastern\r\nBEGIN:STANDARD\r\nDTSTART:19671029T020000\r\n"
            . "TZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:US-Pacific\r\nBEGIN:STANDARD\r\nDTSTART:19671029T020000\r\n"
            . "TZOFFSETFROM:-0700\r\nTZOFFSETTO:-0800\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n",
        ];
    }

    /**
     * **§4's MUST, from the side that kept it.** The baseline this chunk is
     * measured against: `MKCALENDAR` refuses each of these.
     */
    #[DataProvider('timeZonesThatAreNone')]
    public function testMakingACalendarRefusesATimeZoneThatIsNone(string $zone): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('MKCALENDAR', '/calendars/work', body: new Body(
            '<C:mkcalendar xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav"><D:set><D:prop>'
            . $this->zone($zone) . '</D:prop></D:set></C:mkcalendar>',
        )));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
        self::assertFalse($server->tree()->exists('calendars/work'));
    }

    /**
     * **And from the side that did not.** Each of these was answered `201`
     * before this chunk, with the broken zone handed to the store.
     */
    #[DataProvider('timeZonesThatAreNone')]
    public function testTheSameCalendarByMkColRefusesItToo(string $zone): void
    {
        $server = $this->server();
        $response = $server->handle($this->asking($this->zone($zone)));

        self::assertSame(403, $response->status());
        self::assertFalse($server->tree()->exists('calendars/work'));
    }

    /**
     * **§3's shape**: the property that failed, its own status, and the
     * condition inside its `propstat`.
     */
    public function testTheAnswerNamesThePropertyAndTheCondition(): void
    {
        $response = $this->server()->handle($this->asking($this->zone('Europe/Berlin')));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:mkcol-response', $body);
        self::assertStringContainsString('calendar-timezone', $body);
        self::assertStringContainsString('valid-calendar-data', $body);
        self::assertStringContainsString('HTTP/1.1 409 Conflict', $body);
        self::assertStringNotContainsString('Europe/Berlin', $body);
    }

    /**
     * **§9.2's atomicity, as RFC 5689 §3 borrows it**: the kind asked for and
     * everything else in the body failed for the time zone's sake.
     */
    public function testEverythingElseIsAFailedDependency(): void
    {
        $response = $this->server()->handle($this->asking(
            $this->zone('Europe/Berlin') . '<D:displayname>Work</D:displayname>',
        ));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:displayname/>', $body);
        self::assertStringContainsString('<d:resourcetype/>', $body);
        self::assertSame(
            1,
            substr_count($body, 'HTTP/1.1 424 Failed Dependency'),
            'Two properties that fared identically are one propstat.',
        );
    }

    /**
     * **Two reasons at one status are two blocks**, because RFC 4918 §14.22
     * gives a `propstat` a single `error?` and §16 puts the condition in the
     * `propstat` it applies to. A time zone that is none and a creation date
     * that is a word are both §9.2.1's `409`, and only one of them has a
     * condition to name.
     */
    public function testTwoReasonsAtOneStatusAreTwoBlocks(): void
    {
        $response = $this->server()->handle($this->asking(
            $this->zone('Europe/Berlin') . '<D:creationdate>yesterday</D:creationdate>',
        ));
        $body = (string) $response->body();

        self::assertSame(2, substr_count($body, 'HTTP/1.1 409 Conflict'));
        self::assertSame(1, substr_count($body, 'valid-calendar-data'));

        // **And each block holds its own name and no other.** A block that
        // listed every property of the status would name a condition that is
        // not that property's, which is the thing §16 is explicit about.
        self::assertSame(1, substr_count($body, ':calendar-timezone/>'));
        self::assertSame(1, substr_count($body, '<d:creationdate/>'));
    }

    /**
     * **A condition that carries detail of its own is kept whole**, which
     * RFC 4918 §16 provides for: a condition element "MAY contain child
     * elements with specific error information". A listener that says how far
     * over a limit the value was would otherwise be left with the headline
     * and none of the news.
     */
    public function testAConditionThatCarriesItsOwnDetailIsKeptWhole(): void
    {
        $server = $this->server();

        $server->events()->on(
            CollectionPropertiesChanging::class,
            static function (CollectionPropertiesChanging $event): void {
                $detail = new Element('{http://example.com/ns/}too-many');

                $detail->append(new Element('{http://example.com/ns/}limit'));
                $event->result()->set('{DAV:}displayname', 409, $detail);
            },
        );

        $body = (string) $server->handle($this->asking('<D:displayname>Work</D:displayname>'))->body();

        self::assertStringContainsString('too-many', $body);
        self::assertStringContainsString('limit', $body);
    }

    /**
     * **And to every refusal belongs a "not".** The zone of §5.2.2's own
     * example reaches the store, and the calendar is made.
     */
    public function testATimeZoneThatIsOneIsStored(): void
    {
        $server = $this->server();
        $response = $server->handle($this->asking($this->zone(self::US_EASTERN)));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    /**
     * **A calendar with no time zone at all is no fault**, which §5.2.2 says
     * itself: "In the absence of this property, the server MAY rely on the
     * time zone of their choice."
     */
    public function testACalendarWithNoTimeZoneIsMade(): void
    {
        $server = $this->server();
        $response = $server->handle($this->asking('<D:displayname>Work</D:displayname>'));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    /**
     * **The name is only live on a calendar.** §5.2.2's purpose is "Specifies
     * a time zone on a calendar collection", so on a plain collection the
     * name is a dead property and RFC 4918 §15 has the server "merely record
     * the value of the property verbatim".
     */
    public function testAPlainCollectionKeepsWhateverItWasSent(): void
    {
        $store = new MemoryExtendedCollection('things');
        $server = $this->serverWith($store);
        $response = $server->handle(new Request('MKCOL', '/things/box', body: new Body(
            '<D:mkcol xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav"><D:set><D:prop>'
            . '<D:resourcetype><D:collection/></D:resourcetype>'
            . $this->zone('Europe/Berlin') . '</D:prop></D:set></D:mkcol>',
        )));

        self::assertSame(201, $response->status());
        self::assertArrayHasKey(self::TIMEZONE, $store->propertiesAsked);
    }

    /**
     * **And a kind that is no calendar is not held to a calendar's rule**
     * either, however the body spells it.
     */
    public function testAKindOfSomebodyElsesIsNotHeldToIt(): void
    {
        $store = new MemoryExtendedCollection('things');
        $server = $this->serverWith($store);
        $response = $server->handle(new Request('MKCOL', '/things/box', body: new Body(
            '<D:mkcol xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:E="http://example.com/ns/">'
            . '<D:set><D:prop><D:resourcetype><D:collection/><E:box/></D:resourcetype>'
            . $this->zone('Europe/Berlin') . '</D:prop></D:set></D:mkcol>',
        )));

        self::assertSame(201, $response->status());
        self::assertArrayHasKey(self::TIMEZONE, $store->propertiesAsked);
    }

    /**
     * **The rule has one home, and the other two ways in still use it.** A
     * `PROPPATCH` of the same value on a calendar that exists is still the
     * `409` of `Plugin\CalDav::guardChangingProperties()`.
     */
    public function testAPropPatchOfTheSameValueIsStillRefused(): void
    {
        $server = $this->server();

        $server->handle($this->asking($this->zone(self::US_EASTERN)));

        $response = $server->handle(new Request('PROPPATCH', '/calendars/work', body: new Body(
            '<D:propertyupdate xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav"><D:set><D:prop>'
            . $this->zone('Europe/Berlin') . '</D:prop></D:set></D:propertyupdate>',
        )));

        self::assertSame(207, $response->status());
        self::assertStringContainsString('HTTP/1.1 409 Conflict', (string) $response->body());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * **A server that is no CalDAV server knows nothing of calendars**, and
     * §4's MUST is conditioned on supporting both extensions. Without the
     * plugin the name is a dead property like any other.
     */
    public function testAServerWithoutThePluginSaysNothingAboutIt(): void
    {
        $store = new MemoryCalendarHome('calendars');
        $server = new Server(new Tree((new MemoryCollection(''))->add($store)));

        $server->onMethod('MKCOL', (new MkCol($server))(...));

        $response = $server->handle($this->asking($this->zone('Europe/Berlin')));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    /**
     * **A value that arrives as plain text is read as text**, which is a
     * thing the event allows: {@see PropPatchResult} takes
     * `Element|string|null`, and a listener earlier in the chain — or a
     * method other than this one — may have put the value there itself.
     * `Dav\Property\LivePropertyValues` reads the same two shapes for the
     * same reason.
     *
     * **Called on the plugin rather than raised at the server**, because the
     * listener is a seam an application may wire by itself — which is what
     * makes it public — and `CalDavTest` asks the other two the same way.
     */
    public function testAZoneHandedOverAsPlainTextIsRefusedToo(): void
    {
        $result = new PropPatchResult('calendars/work', [self::TIMEZONE => 'Europe/Berlin']);

        (new CalDav($this->server()))->guardMakingACalendar(
            new CollectionPropertiesChanging($result, ['{DAV:}collection', Calendar::CALENDAR]),
        );

        self::assertTrue($result->hasFailure());
        self::assertSame([self::TIMEZONE => TimeZone::VALID], $result->errors());
    }

    /**
     * And the same shape the other way round, because a guard that refuses
     * every plain string would refuse every zone a listener ever set.
     */
    public function testAZoneHandedOverAsPlainTextThatIsOneStands(): void
    {
        $result = new PropPatchResult('calendars/work', [self::TIMEZONE => self::US_EASTERN]);

        $this->server()->events()->emit(
            new CollectionPropertiesChanging($result, ['{DAV:}collection', Calendar::CALENDAR]),
        );

        self::assertFalse($result->hasFailure());
        self::assertSame([], $result->errors());
    }

    /** A server with the plugin and a store that makes calendars. */
    private function server(): Server
    {
        return $this->serverWith(new MemoryCalendarHome('calendars'));
    }

    private function serverWith(MemoryCollection $store): Server
    {
        $server = new Server(new Tree((new MemoryCollection(''))->add($store)));

        (new CalDav($server))->register(new Report($server));

        $server->onMethod('MKCOL', (new MkCol($server))(...));
        $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));

        return $server;
    }

    /**
     * What §4.1 says a client sends instead of a `MKCALENDAR`: the collection
     * element and the calendar's own, in `DAV:resourcetype`.
     */
    private function asking(string $properties): Request
    {
        return new Request('MKCOL', '/calendars/work', body: new Body(
            '<D:mkcol xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav"><D:set><D:prop>'
            . '<D:resourcetype><D:collection/><C:calendar/></D:resourcetype>'
            . $properties . '</D:prop></D:set></D:mkcol>',
        ));
    }

    private function zone(string $zone): string
    {
        return sprintf('<C:calendar-timezone>%s</C:calendar-timezone>', htmlspecialchars($zone, ENT_XML1));
    }
}
