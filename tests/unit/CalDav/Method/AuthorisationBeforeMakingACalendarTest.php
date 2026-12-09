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
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\CalDav\MemoryCalendarHome;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §8.1 against RFC 4791 §5.3.1 and §5.3.1.1.
 *
 * **The sixth site of §8.1, and both of the kinds already closed elsewhere.**
 * `MKCALENDAR` asked the tree twice before it emitted the bind seam: once
 * whether something is at the path, and once for the collection above it.
 * Measured anonymously with nothing granted, on 09.12.2026:
 *
 * | `MKCALENDAR` | Was | Same leak as |
 * |---|---|---|
 * | `/missing/deep/`, ancestors missing | **`409`** | #194 |
 * | `/calendars/fresh`, free | `403` | — |
 * | `/calendars/work`, taken | **`405`** | #195 |
 * | `/calendars/fresh` with an unreadable body | **`415`** | — |
 *
 * Three answers out of four told a stranger what is at a path they may not
 * write to at all, which is what §8.1 forbids: "Servers MUST return
 * authorization errors in preference to other errors."
 *
 * ## This memo asks for the privilege itself
 *
 * §5.3.1 names it among the method's own preconditions, and in the strongest
 * words any of the six sites has had:
 *
 * > (DAV:needs-privilege): The DAV:bind privilege MUST be granted to the
 * > current user on the parent collection of the Request-URI.
 *
 * So the privilege is a MUST of `MKCALENDAR`, on the collection RFC 3744 §3.9
 * names, and no reading of §3.9 is needed to find it. **Against it stands
 * nothing**: §5.3.1.1 opens with "The following are **examples** of response
 * codes one would expect to get in a response to a MKCALENDAR request. Note
 * that this list is **by no means exhaustive**", and it is there — and only
 * there — that the `409` appears. The `405` is not in that list at all; it is
 * this library's answer to the `DAV:resource-must-be-null` precondition, which
 * names no code of its own (RFC 4918 §16 calls `403` and `409` merely "the most
 * common").
 *
 * That makes this the lightest argument of the six: #194 had two MUSTs wanting
 * different answers, #195 had three sentences to read, #196 had none at all —
 * and here the memo asks for the authorisation check in a MUST and offers the
 * codes it would displace as examples.
 *
 * ## The body is read after the question, as in `MKCOL`
 *
 * §8.1's sentence is unqualified — authorisation errors come before **other
 * errors**, not only before those that read the tree — and `Dav\Method\MkCol`
 * has been written that way since #194: "a malformed `MKCOL` body from somebody
 * who may not create anything here is an authorisation error first and a bad
 * request second." The same now holds here, so the two methods that make a
 * collection answer alike.
 */
#[CoversClass(MkCalendar::class)]
final class AuthorisationBeforeMakingACalendarTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const BODY = '<C:mkcalendar xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">'
        . '<D:set><D:prop><D:displayname>Soccer</D:displayname></D:prop></D:set></C:mkcalendar>';

    public function testARefusalWinsOverTheConflictForAMissingAncestor(): void
    {
        self::assertSame(403, $this->making('/missing/deep/')->status());
    }

    public function testARefusalWinsOverWhatIsAtThePathAlready(): void
    {
        self::assertSame(403, $this->making('/calendars/work')->status());
    }

    /**
     * **The three answers that were the leak.** They now agree, and none of
     * them says what is at the path.
     */
    public function testTheAnswersNoLongerSayWhatIsAtThePath(): void
    {
        $free = $this->making('/calendars/fresh')->status();

        self::assertSame($free, $this->making('/missing/deep/')->status());
        self::assertSame($free, $this->making('/calendars/work')->status());
    }

    /**
     * **The "not".** Whoever holds `DAV:bind` on the collection the calendar
     * would go into still hears §5.3.1.1's `409` — and RFC 3744 §3.9 and
     * §5.3.1 agree that this is where the grant belongs, so it is on
     * `missing`.
     */
    public function testWhoeverMayBindStillHearsTheConflict(): void
    {
        self::assertSame(409, $this->making('/missing/deep/', ['missing' => ['{DAV:}bind']])->status());
    }

    /**
     * And still hears that something is there already, with
     * `DAV:resource-must-be-null`.
     */
    public function testWhoeverMayBindStillHearsThatSomethingIsThere(): void
    {
        self::assertSame(405, $this->making('/calendars/work', ['calendars' => ['{DAV:}bind']])->status());
    }

    /**
     * **The body comes after the question**, as in `MKCOL`: an unreadable body
     * from somebody who may not create anything here is an authorisation error
     * first.
     */
    public function testARefusalComesBeforeTheBodyIsRead(): void
    {
        self::assertSame(403, $this->making('/calendars/fresh', body: 'not xml at all')->status());
    }

    /**
     * And whoever may bind there hears what is wrong with their body.
     */
    public function testWhoeverMayBindStillHearsThatTheBodyIsWrong(): void
    {
        $response = $this->making(
            '/calendars/fresh',
            ['calendars' => ['{DAV:}bind']],
            body: 'not xml at all',
        );

        self::assertSame(415, $response->status());
    }

    /**
     * And what is allowed still happens: §5.3.1.1's `201`, with the
     * `Cache-Control: no-cache` §5.3.1 asks for.
     */
    public function testWhatIsAllowedStillHappens(): void
    {
        $response = $this->making('/calendars/soccer', ['calendars' => ['{DAV:}bind']]);

        self::assertSame(201, $response->status());
        self::assertSame('no-cache', $response->headers()->first('Cache-Control'));
    }

    /**
     * **And the root is asked about nothing**, because §5.3.1 puts the
     * privilege "on the parent collection of the Request-URI" and the root has
     * none — `Uri\Path::split('')` refuses to split it. So `MKCALENDAR /`
     * keeps `DAV:resource-must-be-null`'s `405`.
     *
     * That the root answers everybody alike gives nothing away: a server's own
     * mount point is no secret it keeps from its clients. The same reasoning as
     * #196's `DELETE /`.
     */
    public function testTheRootIsAskedAboutNoCollectionAboveIt(): void
    {
        self::assertSame(405, $this->making('/')->status());
    }

    /**
     * A server with no access control at all answers as it always did
     * (R-ARC-02: nobody answering the question means yes).
     */
    public function testWithoutAccessControlTheOldAnswersStand(): void
    {
        $bare = $this->bareServer();

        self::assertSame(409, $this->ask($bare, '/missing/deep/')->status());
        self::assertSame(405, $this->ask($bare, '/calendars/work')->status());
        self::assertSame(415, $this->ask($bare, '/calendars/fresh', 'not xml at all')->status());
    }

    /**
     * @param array<string, list<string>> $granted
     */
    private function making(string $path, array $granted = [], ?string $body = null): Response
    {
        $server = $this->bareServer();

        if ($granted !== []) {
            $server->events()->on(
                CurrentPrincipalRequested::class,
                static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/alice'),
            );
        }

        (new Acl($server, new ArrayPrivilegeResolver([self::ALICE => $granted])))->register(new Report($server));

        return $this->ask($server, $path, $body);
    }

    private function ask(Server $server, string $path, ?string $body = null): Response
    {
        return $server->handle(new Request('MKCALENDAR', $path, body: new Body($body ?? self::BODY)));
    }

    /**
     * A calendar home that can make calendars, with one already in it.
     */
    private function bareServer(): Server
    {
        $calendars = new MemoryCalendarHome('calendars');

        $calendars->createExtendedCollection(
            'work',
            ['{DAV:}collection', '{urn:ietf:params:xml:ns:caldav}calendar'],
            [],
        );

        $server = new Server(new Tree((new MemoryCollection(''))->add($calendars)));

        $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));

        return $server;
    }
}
