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

namespace DavServices\Tests\Unit\CalDav\Method;

use DavServices\CalDav\Method\MkCalendar;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\CalDav\MemoryCalendarHome;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-PROP-01 and R-CAL-04.
 *
 * **The same sentence as for the extended `MKCOL`, and a different answer,
 * because RFC 4791 names one.** RFC 4918 §4.1 holds every instance of a live
 * property to its definition — "the server performs syntax checking on
 * submitted values. All instances of a given live property MUST comply with
 * the definition associated with that property name" — and `MKCALENDAR`
 * carries a `DAV:set` like any other method that writes properties. Measured
 * on `bbac2ec`: `yesterday`, a thirteenth month, an element where
 * `DAV:displayname` wants text, `en GB` and `de_DE` were each answered `201`,
 * and the calendar stood afterwards.
 *
 * **§5.3.1.1 names the answer outright**, which is why this method does not
 * copy `MKCOL`'s: "207 (Multi-Status) - The calendar collection resource was
 * not created since one or more DAV:set instructions specified in the request
 * body could not be processed successfully", and inside it "409 (Conflict) -
 * The client has provided a value whose semantics are not appropriate for the
 * property" beside "424 (Failed Dependency) - The DAV:set instruction on the
 * specified resource would have succeeded if it were not for the failure of
 * another DAV:set instruction specified in the request body". RFC 5689 §3.2
 * sends the extended `MKCOL` to RFC 4918 §9.3.1 instead, which lists no
 * `207`, and §3.5's example answers `403` with a `DAV:mkcol-response`. Two
 * methods, two memos, two shapes — each method answers in its own.
 *
 * **And §5.3.1 keeps one sentence that costs a header**: "The response MUST
 * include a Cache-Control:no-cache header." The refusal is a response.
 *
 * @see \DavServices\Tests\Unit\Dav\Method\AValueTheMkColNeverCheckedTest
 *      for the extended `MKCOL` half, and
 *      {@see \DavServices\Tests\Unit\Dav\Property\AValueTheDefinitionDoesNotAllowTest}
 *      for the three definitions themselves.
 */
#[CoversClass(MkCalendar::class)]
final class AValueTheMkCalendarNeverCheckedTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesNoDefinitionAllows(): iterable
    {
        yield 'a creation date that is a word' => ['<D:creationdate>yesterday</D:creationdate>'];
        yield 'a creation date in a thirteenth month' => ['<D:creationdate>1990-13-01T00:00:00Z</D:creationdate>'];
        yield 'a display name that is an element' => ['<D:displayname><D:collection/></D:displayname>'];
        yield 'a language tag with a space in it' => ['<D:getcontentlanguage>en GB</D:getcontentlanguage>'];
        yield 'a language tag joined with an underscore' => ['<D:getcontentlanguage>de_DE</D:getcontentlanguage>'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesTheDefinitionsAllow(): iterable
    {
        yield 'a creation date in RFC 3339 §5.6' => ['<D:creationdate>1990-01-01T00:00:00Z</D:creationdate>'];
        yield 'any text at all, which §15.2 asks for' => ['<D:displayname>Work</D:displayname>'];
        yield 'a language tag RFC 5646 §2.1 calls well-formed' => ['<D:getcontentlanguage>en-GB</D:getcontentlanguage>'];
    }

    /**
     * **§5.3.1.1's `207`**, and not this library's `403`: the memo names the
     * status for exactly this case.
     */
    #[DataProvider('valuesNoDefinitionAllows')]
    public function testAValueNoDefinitionAllowsIsRefused(string $property): void
    {
        $server = $this->server();
        $response = $this->making($server, $this->bodySetting($property));

        self::assertSame(207, $response->status());
        self::assertStringContainsString('HTTP/1.1 409 Conflict', (string) $response->body());
    }

    /**
     * **§5.3.1: "If a MKCALENDAR request fails, the server state preceding
     * the request MUST be restored."** Nothing is begun, so there is nothing
     * to restore.
     */
    #[DataProvider('valuesNoDefinitionAllows')]
    public function testNoCalendarIsMade(string $property): void
    {
        $server = $this->server();

        $this->making($server, $this->bodySetting($property));

        self::assertFalse($server->tree()->exists('calendars/work'));
    }

    /**
     * A `207` carries RFC 4918 §13's `DAV:multistatus`, and it is about the
     * one resource the request named.
     */
    public function testTheAnswerIsAMultiStatusAboutTheRequestUri(): void
    {
        $response = $this->making($this->server(), $this->bodySetting('<D:creationdate>yesterday</D:creationdate>'));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:multistatus', $body);
        self::assertStringContainsString('<d:href>/calendars/work</d:href>', $body);
        self::assertStringContainsString('<d:creationdate/>', $body);
        self::assertStringNotContainsString('yesterday', $body);
        self::assertStringContainsString('application/xml', (string) $response->headers()->first('Content-Type'));
    }

    /**
     * **§5.3.1: "The response MUST include a Cache-Control:no-cache
     * header."** It says "the response", with no exception for one that
     * refuses — and a cached refusal would outlive the mistake that caused
     * it.
     */
    public function testTheRefusalIsNotToBeCached(): void
    {
        $response = $this->making($this->server(), $this->bodySetting('<D:creationdate>yesterday</D:creationdate>'));

        self::assertSame(207, $response->status(), 'A `201` carries the header already and would prove nothing.');
        self::assertSame('no-cache', $response->headers()->first('Cache-Control'));
    }

    /**
     * RFC 4918 §16 defines seven conditions, RFC 5689 §3.3 adds one, and
     * RFC 4791 §5.3.1 names four preconditions of this method — not one of
     * them is about a value a definition forbids.
     */
    public function testNoConditionElementIsGiven(): void
    {
        $response = $this->making($this->server(), $this->bodySetting('<D:getcontentlanguage>en GB</D:getcontentlanguage>'));

        self::assertSame(207, $response->status(), 'An answer that took the value proves nothing here.');
        self::assertStringNotContainsString('<d:error', (string) $response->body());
    }

    /**
     * **§5.3.1.1's `424`**: a name that was never wrong still fails, because
     * §5.3.1 asks that instructions "either all be executed or none
     * executed".
     */
    public function testWhatWasNotWrongFailsForItsSake(): void
    {
        $response = $this->making($this->server(), $this->bodySetting(
            '<D:creationdate>yesterday</D:creationdate><D:displayname>Work</D:displayname>',
        ));
        $body = (string) $response->body();

        self::assertStringContainsString('HTTP/1.1 409 Conflict', $body);
        self::assertStringContainsString('HTTP/1.1 424 Failed Dependency', $body);
        self::assertStringContainsString('<d:displayname/>', $body);
    }

    /**
     * **A precondition this method names keeps its own answer.**
     * `CALDAV:valid-calendar-data` is one of §5.3.1's four, and RFC 4918 §16
     * asks for the element in a `403`; a `409` in a `207` would hide the name
     * the memo gives the fault.
     */
    public function testTheTimeZoneIsStillAnsweredAsItsOwnPrecondition(): void
    {
        $response = $this->making($this->server(), $this->bodySetting(
            '<C:calendar-timezone>not a calendar at all</C:calendar-timezone>'
            . '<D:creationdate>yesterday</D:creationdate>',
        ));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * **And to every refusal belongs a "not".** §5.3.1 asks clients to send a
     * name with the request — "Clients SHOULD use the DAV:displayname property
     * for a human-readable name of the calendar" — so a value the definitions
     * allow must still make a calendar.
     */
    #[DataProvider('valuesTheDefinitionsAllow')]
    public function testAValueTheDefinitionsAllowStillMakesACalendar(string $property): void
    {
        $server = $this->server();
        $response = $this->making($server, $this->bodySetting($property));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    /**
     * A name of the client's own has no definition this server enforces.
     */
    public function testANameOfTheClientsOwnIsLeftAlone(): void
    {
        $server = $this->server();
        $response = $this->making($server, $this->bodySetting(
            '<E:colour xmlns:E="http://example.com/ns/">a word no definition reads</E:colour>',
        ));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    /**
     * A request with no body sets nothing, so the check has nothing to read
     * and no new way to refuse it.
     */
    public function testABareRequestStillMakesACalendar(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('MKCALENDAR', '/calendars/work'));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    private function server(): Server
    {
        $root = (new MemoryCollection(''))->add(new MemoryCalendarHome('calendars'));
        $server = new Server(new Tree($root));

        $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));

        return $server;
    }

    private function making(Server $server, Body $body): Response
    {
        return $server->handle(new Request('MKCALENDAR', '/calendars/work', body: $body));
    }

    private function bodySetting(string $properties): Body
    {
        return new Body(trim('
            <C:mkcalendar xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
                <D:set>
                    <D:prop>
                        ' . $properties . '
                    </D:prop>
                </D:set>
            </C:mkcalendar>
        '));
    }
}
