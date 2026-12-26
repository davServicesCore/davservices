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
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CalDav;
use DavServices\Tests\Unit\CalDav\MemoryCalendarHome;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryPropertyCollection;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **RFC 4791 §5.3.3, the sentence no case held this server to.**
 *
 * > Servers MUST support the use of non-standard components, properties,
 * > and parameters in calendar object resources stored via the PUT
 * > method.
 *
 * ## What the memo means by a non-standard component
 *
 * RFC 5545 §3.6 puts `x-comp` among the alternatives of `component`:
 *
 * > component  = 1*(eventc / todoc / journalc / freebusyc /
 * >              timezonec / iana-comp / x-comp)
 *
 * > x-comp     = "BEGIN" ":" x-name CRLF
 * >              1*contentline
 * >              "END" ":" x-name CRLF
 *
 * So a non-standard component is well-formed iCalendar, and **the grammar
 * gives it no required property at all** — only `1*contentline`. Nothing in
 * RFC 5545 makes it carry a `UID`: §3.6.1, §3.6.2, §3.6.3 and §3.6.4 make
 * `uid` REQUIRED in `VEVENT`, `VTODO`, `VJOURNAL` and `VFREEBUSY`, §3.6.5
 * gives `VTIMEZONE` a `TZID` instead, and §3.6.6 gives `VALARM` an `ACTION`
 * and a `TRIGGER`. Those are all the components this memo defines.
 *
 * ## Who carries the duty
 *
 * The server, and §5.3.3's sentence is a **lower bound** — what it may not
 * refuse. The permission beside it is an upper bound and does not reach here:
 * it lets a server "reject any attempt by the client to change **those**",
 * meaning the server's own "private" names, not the client's.
 *
 * ## Which calendar takes one, and which does not
 *
 * §5.2.3 lets a collection say what it keeps — "Any attempt by the client to
 * store calendar object resources with component types not listed in this
 * property, if it exists, MUST result in an error" — and this server answers
 * that property on every calendar, from the collection's own value or from
 * `CalDav\Limits`. So a calendar that names an `X-` kind has said it keeps
 * one, and a calendar that does not has said it does not.
 *
 * 📌 **The two sentences do not contradict each other**, and §5.3.3 is not read
 * as overriding §5.2.3: the duty is to keep what is inside the kinds a
 * calendar publishes. Reading it the other way would make §5.2.3's mechanism
 * void for exactly the names §5.3.3 is about.
 *
 * 📌 **And an `X-` kind beside a `VEVENT` stays refused.** §4.1 admits one
 * exception to its one-kind rule and names it — "with the exception of
 * VTIMEZONE components, which MUST be specified for each unique TZID
 * parameter value specified in the iCalendar object" — a necessity rather
 * than a kindness. Inventing a second exception would go against a sentence
 * whose authors plainly had `X-` in mind three sections later. §5.3.3 is kept
 * all the same, because the component goes in a resource of its own, which is
 * what §4.1 asks of a `VEVENT` and a `VTODO` too.
 */
#[CoversClass(CalDav::class)]
#[CoversClass(CalendarObject::class)]
final class AnXKindACalendarSaysItKeepsTest extends TestCase
{
    private const EVENT = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
        . "PRODID:-//Example Corp.//CalDAV Client//EN\r\nBEGIN:VEVENT\r\nUID:1@example.com\r\n"
        . "DTSTAMP:20260101T000000Z\r\nDTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\n"
        . "SUMMARY:An hour\r\n";

    private const THING = "BEGIN:X-ABC-THING\r\nX-ABC-WHAT:something\r\nEND:X-ABC-THING\r\n";

    /**
     * **The sentence itself, for properties and parameters.** Both travel
     * inside a `VEVENT`, which is a kind every calendar here keeps, so no
     * other rule is in the way.
     */
    public function testStoresTheNonStandardPropertiesAndParametersOfAnEvent(): void
    {
        $body = self::EVENT . "X-ABC-PRIVATE:kept\r\nX-ABC-OTHER;X-ABC-P=1:also kept\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        $server = $this->serverTaking();

        self::assertSame(201, $this->putting($server, '/calendars/things/x.ics', $body)->status());

        // **And they are still there**, which is what "support the use of"
        // asks for: a server that took them and dropped them would answer the
        // same `201`. RFC 5545 §3.6 says as much of components — "SHOULD NOT
        // silently drop any components as that can lead to user data loss".
        $stored = (string) $this->getting($server, '/calendars/things/x.ics')->body();

        self::assertStringContainsString('X-ABC-PRIVATE:kept', $stored);
        self::assertStringContainsString('X-ABC-OTHER;X-ABC-P=1:also kept', $stored);
    }

    /**
     * And the same for a non-standard component **inside** an event, which is
     * no kind of its own and so answers to no rule of §4.1.
     */
    public function testStoresANonStandardComponentInsideAnEvent(): void
    {
        $body = self::EVENT . self::THING . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        $server = $this->serverTaking();

        self::assertSame(201, $this->putting($server, '/calendars/things/inner.ics', $body)->status());
        self::assertStringContainsString(
            'BEGIN:X-ABC-THING',
            (string) $this->getting($server, '/calendars/things/inner.ics')->body(),
        );
    }

    /**
     * **The kind a calendar said it keeps.** `/calendars/things/` names
     * `X-ABC-THING` in its own `CALDAV:supported-calendar-component-set`,
     * which §5.2.3 lets a client initialise at `MKCALENDAR`, so this server
     * has told the client it takes one.
     */
    public function testStoresTheNonStandardKindTheCalendarSaysItKeeps(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::THING . "END:VCALENDAR\r\n";

        $server = $this->serverTaking();

        self::assertSame(201, $this->putting($server, '/calendars/things/thing.ics', $body)->status());
        self::assertStringContainsString(
            'X-ABC-WHAT:something',
            (string) $this->getting($server, '/calendars/things/thing.ics')->body(),
        );
    }

    /**
     * **And a calendar that never said so refuses it**, with the precondition
     * §5.2.3 names for exactly this: `/calendars/work/` publishes the four
     * standard kinds and nothing else.
     */
    public function testRefusesTheNonStandardKindACalendarDoesNotKeep(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::THING . "END:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/work/thing.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('supported-calendar-component', (string) $response->body());
    }

    /**
     * **Two kinds stay two kinds**, even where the calendar keeps both: §4.1's
     * only exception is `VTIMEZONE`, and this answers with the precondition it
     * names for its own restrictions.
     */
    public function testRefusesTheNonStandardKindBesideAnEvent(): void
    {
        $body = self::EVENT . "END:VEVENT\r\n" . self::THING . "END:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/things/both.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-object-resource', (string) $response->body());
    }

    /**
     * **And the four kinds that do carry a `UID` are still asked for one**,
     * which is the other half of the same list: taking the question off the
     * kinds the memo never defined is not taking it off the kinds it did.
     *
     * Each of these four grammars — `eventprop`, `todoprop`, `jourprop` and
     * `fbprop` — opens with `dtstamp / uid` under two comment lines of its
     * own, "; The following are REQUIRED," and "; but MUST NOT occur more
     * than once.", and `/calendars/things/` publishes all four, so nothing
     * else is in the way.
     *
     * **The precondition is the one about valid data**, and was
     * `CALDAV:valid-calendar-object-resource` when this case was written.
     * §4.1's three sentences about a `UID` presuppose a value rather than
     * asking for one, so what a `VEVENT` without one breaks outright is RFC
     * 5545 §3.6.1 — see
     * {@see \DavServices\Tests\Unit\Plugin\AnInvalidCalendarNobodyCheckedTest}.
     *
     * @param non-empty-string $kind
     */
    #[DataProvider('theKindsThatCarryAUid')]
    public function testRefusesAKindThatCarriesAUidWithoutOne(string $kind): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . "BEGIN:{$kind}\r\nDTSTAMP:20260101T000000Z\r\nEND:{$kind}\r\nEND:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/things/no-uid.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function theKindsThatCarryAUid(): iterable
    {
        yield 'an event' => ['VEVENT'];

        yield 'a task' => ['VTODO'];

        yield 'a journal entry' => ['VJOURNAL'];

        yield 'free and busy time' => ['VFREEBUSY'];
    }

    /**
     * A server of its own per case, handed about rather than held in a field,
     * because a `GET` asks what the `PUT` before it left behind.
     */
    private function serverTaking(): Server
    {
        $server = new Server(new Tree($this->tree()));

        (new CalDav($server))->register(new Report($server));

        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('GET', (new Get($server))(...));

        return $server;
    }

    private function putting(Server $server, string $path, string $body): Response
    {
        return $server->handle(new Request('PUT', $path, body: new Body($body)));
    }

    private function getting(Server $server, string $path): Response
    {
        return $server->handle(new Request('GET', $path));
    }

    /**
     * The tree each case gets, with one calendar that publishes an `X-` kind
     * beside the standard ones and one that publishes the standard ones
     * alone.
     */
    private function tree(): MemoryCollection
    {
        $keeps = new Element('{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set');

        foreach (['VEVENT', 'VTODO', 'VJOURNAL', 'VFREEBUSY', 'X-ABC-THING'] as $kind) {
            $keeps->append(new Element('{urn:ietf:params:xml:ns:caldav}comp', ['name' => $kind]));
        }

        $things = new MemoryPropertyCollection('things');

        $things->patchProperties(['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => $keeps]);

        $calendars = new MemoryCalendarHome('calendars');

        $calendars->add(Calendar::of($things));
        $calendars->add(Calendar::of(new MemoryCollection('work')));

        return (new MemoryCollection(''))->add($calendars);
    }
}
