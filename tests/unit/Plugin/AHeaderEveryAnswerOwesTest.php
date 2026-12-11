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

use DavServices\CalDav\Method\MkCalendar;
use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CalDav;
use DavServices\Tests\Unit\CalDav\MemoryCalendarHome;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test list, derived from R-CAL-01.
 *
 * **One sentence, and it names no status.** RFC 4791 §5.3.1 ends its
 * marshalling with "The response MUST include a Cache-Control:no-cache
 * header." Measured on `a927e93`, the `201` carried it and so did the `207`
 * this library had just learned to send — every refusal went out without it:
 * `405`, `409`, `415` and each of the `403`s.
 *
 * **The narrow reading is that "the response" is the successful one**, because
 * the sentence before it reads "If a response body for a successful request is
 * included, it MUST be a CALDAV:mkcalendar-response XML element". It is
 * refused on three counts, all textual:
 *
 * - **Those words are spent in the sentence before.** An editor who qualifies
 *   one sentence with "for a successful request" and drops the qualifier from
 *   the next has said something by dropping it.
 * - **The block is not a block about success.** Three sentences above stands
 *   "if any error occurs during processing, all executed instructions MUST be
 *   undone and a proper error result returned" — the marshalling of this
 *   method speaks about its error results too.
 * - **And §5.3.1.1 settles what "a response to a MKCALENDAR request" means**:
 *   "The following are examples of response codes one would expect to get in
 *   a response to a MKCALENDAR request", and the list runs `201`, `207`,
 *   `403`, `409`, `415`, `507`.
 * - **And the editor of this memo puts the header on a refusal elsewhere.**
 *   RFC 5689 §3.5, the unsuccessful extended `MKCOL`, answers "HTTP/1.1 403
 *   Forbidden" with "Cache-Control: no-cache".
 *
 * Where these memos mean a duty only on success, they say so: RFC 4918 §9.10.1
 * writes "When a new lock is created, the LOCK response: […] MUST include the
 * Lock-Token response header", and §9.10.2 names the refresh separately.
 *
 * **And the refusals are the responses a cache keeps.** RFC 9110 §15.5.6: "A
 * 405 response is heuristically cacheable; i.e., unless otherwise indicated by
 * the method definition or explicit cache controls" — §5.3.1 is that method
 * definition, and `no-cache` that explicit control. The `405` here is
 * `DAV:resource-must-be-null`, so a cache that kept it would refuse the
 * calendar long after the client had cleared the path. RFC 9111 §3 lets a
 * cache store a response when "the request method is understood by the cache",
 * which is what a DAV-aware intermediary is for.
 *
 * ## Why the plugin, and not the method
 *
 * The method builds two of its answers and carries the header on both
 * ({@see \DavServices\Tests\Unit\CalDav\Method\AValueTheMkCalendarNeverCheckedTest}).
 * It builds none of the others: a refusal is raised, and the answer to it is
 * built by {@see Server} — above the method for an authorisation refusal,
 * below it for the store's, and without it for a server that never wired the
 * method at all. So the only place that sees every response to a `MKCALENDAR`
 * request is the seam after the method, and this plugin is what sits on it.
 */
#[CoversClass(CalDav::class)]
final class AHeaderEveryAnswerOwesTest extends TestCase
{
    /**
     * **§5.3.1.1's own list, each refusal reached through a real request.**
     *
     * @return iterable<string, array{Request, int}>
     */
    public static function refusalsOfTheMethod(): iterable
    {
        yield 'something is at the path already (405, DAV:resource-must-be-null)' => [
            new Request('MKCALENDAR', '/calendars/taken'),
            405,
        ];

        yield 'the collection above is not there (409)' => [
            new Request('MKCALENDAR', '/calendars/nowhere/work'),
            409,
        ];

        yield 'the body is no CALDAV:mkcalendar (415)' => [
            new Request('MKCALENDAR', '/calendars/work', body: new Body('<D:prop xmlns:D="DAV:"/>')),
            415,
        ];

        yield 'no calendar may be made there (403, CALDAV:calendar-collection-location-ok)' => [
            new Request('MKCALENDAR', '/work'),
            403,
        ];

        yield 'the time zone is no calendar (403, CALDAV:valid-calendar-data)' => [
            new Request('MKCALENDAR', '/calendars/work', body: new Body(
                '<C:mkcalendar xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav"><D:set><D:prop>'
                . '<C:calendar-timezone>not a calendar at all</C:calendar-timezone>'
                . '</D:prop></D:set></C:mkcalendar>',
            )),
            403,
        ];
    }

    #[DataProvider('refusalsOfTheMethod')]
    public function testEveryRefusalOfTheMethodIsNotToBeCached(Request $request, int $status): void
    {
        $response = $this->server()->handle($request);

        self::assertSame($status, $response->status());
        self::assertSame('no-cache', $response->headers()->first('Cache-Control'));
    }

    /**
     * The header is added to the answer the server built, not instead of it:
     * RFC 4918 §16 asks for the condition in the body, and a refusal that lost
     * it would tell a client less than before.
     */
    public function testTheRefusalStillNamesItsPrecondition(): void
    {
        $response = $this->server()->handle(new Request('MKCALENDAR', '/work'));

        self::assertSame('no-cache', $response->headers()->first('Cache-Control'));
        self::assertStringContainsString('calendar-collection-location-ok', (string) $response->body());
    }

    /**
     * **The answer nobody below the seam could have carried the header on.**
     * RFC 4918 §8.1 has authorisation refused in preference to everything
     * else, so {@see \DavServices\Plugin\Acl} refuses on the event before the
     * method — and the method never runs.
     */
    public function testAnAnswerFromBeforeTheMethodIsNotToBeCached(): void
    {
        $server = $this->server();
        $server->events()->on(BeforeMethod::class, static function (): void {
            throw new Forbidden('You may not bind here.', '{DAV:}need-privileges');
        });

        $response = $server->handle(new Request('MKCALENDAR', '/calendars/work'));

        self::assertSame(403, $response->status());
        self::assertSame('no-cache', $response->headers()->first('Cache-Control'));
    }

    /**
     * **Even what the client is told nothing about.** §5.3.1 qualifies "the
     * response" by nothing at all, and a `500` is a response — one a cache
     * must not keep, because nothing about it is a property of the request.
     */
    public function testAnAnswerThatSaysNothingIsNotToBeCachedEither(): void
    {
        $server = $this->server();
        $server->events()->on(BeforeBind::class, static function (): void {
            throw new RuntimeException('the backend is gone');
        });

        $response = $server->handle(new Request('MKCALENDAR', '/calendars/work'));

        self::assertSame(500, $response->status());
        self::assertNull($response->body());
        self::assertSame('no-cache', $response->headers()->first('Cache-Control'));
    }

    /**
     * **A server that has not got the method owes the header too.** §5.3.1
     * makes support only RECOMMENDED, so the `501` is an answer this library
     * expects to give — and RFC 9110 §15.6.2 makes it heuristically cacheable,
     * which would have a cache refusing `MKCALENDAR` on behalf of a server
     * that has since been given the method.
     */
    public function testTheAnswerOfAServerWithoutTheMethodIsNotToBeCached(): void
    {
        $server = new Server(new Tree(new MemoryCollection('')));

        (new CalDav($server))->register(new Report($server));

        $response = $server->handle(new Request('MKCALENDAR', '/calendars/work'));

        self::assertSame(501, $response->status());
        self::assertSame('no-cache', $response->headers()->first('Cache-Control'));
    }

    /**
     * **And to every "told" belongs a "not told".** Nothing else this server
     * answers is given a caching directive it did not ask for: `no-cache`
     * belongs to one method, by one sentence of one memo. The last of the four
     * is the method token itself — RFC 9110 §9.1: "The method token is
     * case-sensitive because it might be used as a gateway to object-based
     * systems with case-sensitive method names." This server dispatches by the
     * token as it arrived, so `mkcalendar` is another method, one it has not
     * got.
     */
    #[DataProvider('answersToOtherMethods')]
    public function testNoOtherAnswerIsToldHowToBeCached(Request $request, int $status): void
    {
        $server = $this->server();
        $server->onMethod('GET', static fn (): Response => new Response(200, body: 'the file'));

        $response = $server->handle($request);

        self::assertSame($status, $response->status());
        self::assertFalse($response->headers()->has('Cache-Control'));
    }

    /**
     * @return iterable<string, array{Request, int}>
     */
    public static function answersToOtherMethods(): iterable
    {
        yield 'a method that answered' => [new Request('GET', '/calendars/'), 200];
        yield 'a method this server has not got' => [new Request('PROPFIND', '/calendars/'), 501];
        yield 'the other method that creates a collection' => [new Request('MKCOL', '/calendars/plain'), 501];
        yield 'the same token in another case' => [new Request('mkcalendar', '/calendars/work'), 501];
    }

    /**
     * **Once, not twice.** The method puts the header on the two answers it
     * builds itself, so the one answer both of them reach is the place a
     * second value could appear.
     */
    public function testTheHeaderIsGivenOnce(): void
    {
        $response = $this->server()->handle(new Request('MKCALENDAR', '/calendars/work'));

        self::assertSame(201, $response->status());
        self::assertSame(['no-cache'], $response->headers()->all('Cache-Control'));
    }

    /**
     * A calendar home that makes calendars, one path inside it taken, and the
     * root a plain collection — which is the one place this store will not
     * make a calendar.
     */
    private function server(): Server
    {
        $home = (new MemoryCalendarHome('calendars'))->add(new MemoryCollection('taken'));
        $server = new Server(new Tree((new MemoryCollection(''))->add($home)));

        (new CalDav($server))->register(new Report($server));
        $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));

        return $server;
    }
}
