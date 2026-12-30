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

namespace DavServices\Tests\Unit\Dav\Method;

use DateTimeImmutable;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Locks\LockInfo;
use DavServices\Dav\Locks\LockScope;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Acl;
use DavServices\Plugin\Locks;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §8.1 against §9.7.2, §9.3 and §10.6.
 *
 * **Three answers about what is in the way, each of which came before anybody
 * was asked whether the client may be there at all.** §8.1: "Servers MUST
 * return authorization errors in preference to other errors. This avoids
 * leaking information about protected resources". The three were measured on
 * 08.12.2026 and are the remainder of §8.1 after #192, #193 and #194:
 *
 * | Request | Was | Leaks |
 * |---|---|---|
 * | `PUT` over an existing collection | `405` | a collection is here |
 * | `MKCOL` where something is already | `405` | something is here |
 * | `COPY`/`MOVE` with `Overwrite: F` onto something | `412` | something is at the destination |
 *
 * Each is a pair with a `403`, and the pair is the leak — the same shape #194
 * closed for the `409`. An anonymous `PUT` to a path holding a **file** is
 * refused `403` at the write seam; to a path holding a **collection** it was
 * `405`. Comparing the two told a stranger which kind of thing is there.
 *
 * ## Why none of the three is the contradiction #194 had to decide
 *
 * **§9.7.2 is a MAY**: "This specification does not define the behavior of the
 * PUT method for existing collections. A PUT request to an existing collection
 * MAY be treated as an error (405 Method Not Allowed)." The `405` is this
 * library's choice under a permission, and a permission does not outrank §8.1's
 * MUST. What §8.1 settles is only **when the choice may be shown**.
 *
 * **§9.3 demands a failure and names no code**: "If the Request-URI is already
 * mapped to a resource, then the MKCOL MUST fail." A `403` is a failure. The
 * `405` of §9.3.1 — "MKCOL can only be executed on an unmapped URL" — is a
 * description in a list of status codes, not a sentence about which error wins.
 * So the MUST is kept either way, and §8.1 picks which failure is reported.
 *
 * **§10.6 decides itself, in the same paragraph as the `412`**: "If a COPY or
 * MOVE is not performed due to the value of the Overwrite header, the method
 * MUST fail with a 412 (Precondition Failed) status code. **The server MUST do
 * authorization checks before checking this or any conditional header.**" The
 * memo calls `Overwrite` a conditional header and orders the two itself — the
 * same sentence §8.5 makes about the `If` header, which #192 was about.
 *
 * ## Each sentence keeps its own case
 *
 * Whoever may write there still hears `405`, and whoever may carry the
 * resource over still hears `412`. The honest answer is owed to the client
 * that was allowed to ask.
 *
 * ## What is asked, and of whom
 *
 * The question has to be **the same one** the leaking `403` came from,
 * otherwise the pair still differs:
 *
 * - `PUT` over a collection asks `DAV:write-content` **on the path**, because
 *   that is what the write seam asks for the file case it was mistaken for.
 * - `MKCOL` on an occupied path asks `DAV:bind` **on the parent** (RFC 3744
 *   §3.9), because that is what the bind seam asks where the path is free.
 * - `COPY`/`MOVE` ask nothing new: the `412` simply moved behind the seams
 *   that were already there.
 */
#[CoversClass(Put::class)]
#[CoversClass(MkCol::class)]
#[CoversClass(Copy::class)]
#[CoversClass(Move::class)]
final class AuthorisationBeforeWhatIsInTheWayTest extends TestCase
{
    private const ALICE = '/principals/alice';

    /**
     * §9.7.2's `405` is a MAY, and §8.1's preference is a MUST.
     */
    public function testAnAuthorisationRefusalWinsOverTheRefusalToWriteOverACollection(): void
    {
        $response = $this->server(granted: [])
            ->handle(new Request('PUT', '/coll', body: new Body('mine now')));

        self::assertSame(403, $response->status());
    }

    /**
     * **The "not".** Whoever may write the content of that path is told what
     * is actually the matter: nothing can write the content of a collection.
     */
    public function testWhoeverMayWriteTheContentIsStillToldACollectionIsNoFile(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['coll' => ['{DAV:}write-content']]], signedIn: true)
            ->handle(new Request('PUT', '/coll', body: new Body('mine now')));

        self::assertSame(405, $response->status());
    }

    /**
     * And the answer the `405` was distinguishable from, for the comparison
     * the leak was made of: a path holding a **file** is refused the same way.
     */
    public function testAPathHoldingAFileIsRefusedTheSameWayAsOneHoldingACollection(): void
    {
        $server = $this->server(granted: []);

        $overAFile = $server->handle(new Request('PUT', '/file.txt', body: new Body('mine now')));
        $overACollection = $server->handle(new Request('PUT', '/coll', body: new Body('mine now')));

        self::assertSame($overAFile->status(), $overACollection->status());
    }

    /**
     * §9.3's MUST is that the `MKCOL` fails, and a `403` is a failure.
     */
    public function testAnAuthorisationRefusalWinsOverTheRefusalOfAnOccupiedPath(): void
    {
        $response = $this->server(granted: [])->handle(new Request('MKCOL', '/file.txt'));

        self::assertSame(403, $response->status());
    }

    /**
     * **The "not".** RFC 3744 §3.9 puts `DAV:bind` on the collection the new
     * member would go into, so the grant is on the root.
     */
    public function testWhoeverMayBindIsStillToldThePathIsOccupied(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['' => ['{DAV:}bind']]], signedIn: true)
            ->handle(new Request('MKCOL', '/file.txt'));

        self::assertSame(405, $response->status());
    }

    /**
     * §10.6: "The server MUST do authorization checks before checking this or
     * any conditional header."
     */
    public function testAnAuthorisationRefusalWinsOverTheDestinationThatMayNotBeReplaced(): void
    {
        $response = $this->server(granted: [])->handle($this->carry('MOVE', '/work.ics', '/archive.ics'));

        self::assertSame(403, $response->status());
    }

    /**
     * **The "not".** A `MOVE` wants `DAV:unbind` where the resource is and
     * `DAV:bind` where it is going, which here is the same collection.
     */
    public function testWhoeverMayMoveIsStillToldTheDestinationIsTaken(): void
    {
        $response = $this
            ->server(
                granted: [self::ALICE => ['' => ['{DAV:}bind', '{DAV:}unbind']]],
                signedIn: true,
            )
            ->handle($this->carry('MOVE', '/work.ics', '/archive.ics'));

        self::assertSame(412, $response->status());
    }

    /**
     * **`COPY` leaks the same way, and it is not covered by being a reading
     * method.** `Plugin\Acl::READING` asks `DAV:read` on the request target,
     * which is the **source**; the `412` is about the **destination**, and
     * nothing had asked about that path yet.
     */
    public function testAnAuthorisationRefusalAlsoWinsForACopyOntoSomething(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['work.ics' => ['{DAV:}read']]], signedIn: true)
            ->handle($this->carry('COPY', '/work.ics', '/archive.ics'));

        self::assertSame(403, $response->status());
    }

    /**
     * 📌 **The grant gained two privileges on 29.12.2026.** RFC 3744's
     * normative Appendix B asks `DAV:write-content` and
     * `DAV:write-properties` on a destination a `COPY` lands on where
     * something is already there, and this server asked for neither until
     * then ({@see ACopyNoPrivilegeStoppedTest}). So the `412` this case is
     * about was reached past a refusal that should have come first — which
     * is the very order §10.6 sets, read here for the `412` and there for
     * the `403`.
     */
    public function testWhoeverMayCopyIsStillToldTheDestinationIsTaken(): void
    {
        $response = $this
            ->server(
                granted: [self::ALICE => [
                    'work.ics' => ['{DAV:}read'],
                    '' => ['{DAV:}bind'],
                    'archive.ics' => ['{DAV:}write-content', '{DAV:}write-properties'],
                ]],
                signedIn: true,
            )
            ->handle($this->carry('COPY', '/work.ics', '/archive.ics'));

        self::assertSame(412, $response->status());
    }

    /**
     * And a server assembled without access control answers all three as it
     * always did. Nothing here costs a deployment that guards nothing
     * (R-ARC-02): with no plugin to answer, {@see
     * \DavServices\Dav\Event\PrivilegeNeeded} hands back no refusal, and "no
     * refusal" is the same as "allowed".
     */
    public function testWithoutAccessControlAllThreeAnswersAreWhatTheyWere(): void
    {
        $server = $this->bareServer();

        $overACollection = $server->handle(new Request('PUT', '/coll', body: new Body('mine now')));
        $ontoSomething = $server->handle(new Request('MKCOL', '/file.txt'));
        $ontoATakenDestination = $server->handle($this->carry('MOVE', '/work.ics', '/archive.ics'));

        self::assertSame(405, $overACollection->status());
        self::assertSame(405, $ontoSomething->status());
        self::assertSame(412, $ontoATakenDestination->status());
    }

    /**
     * A `MOVE` that may replace what is there still replaces it: the order
     * changed, not what the method does.
     */
    public function testAMoveThatIsAllowedToReplaceStillReplaces(): void
    {
        $response = $this->bareServer()->handle(
            new Request('MOVE', '/work.ics', new Headers(['Destination' => '/archive.ics'])),
        );

        self::assertSame(204, $response->status());
    }

    /**
     * `Overwrite: F` onto a destination that is free is no condition at all,
     * and the move happens.
     */
    public function testAnOverwriteRefusedNothingWhereTheDestinationIsFree(): void
    {
        $response = $this->bareServer()->handle($this->carry('MOVE', '/work.ics', '/fresh.ics'));

        self::assertSame(201, $response->status());
    }

    /**
     * **Where the line is drawn, and why it is not drawn at §8.1's full
     * width.** The sentence is unqualified — "in preference to other errors"
     * — but the reason it gives in the same breath is not: "This avoids
     * leaking information about protected resources." A refusal worked out
     * from the request **and nothing else** cannot leak that, because it says
     * only what the client itself sent.
     *
     * So these two stay where they are: an `Overwrite` that is neither `T`
     * nor `F`, and a `Depth` this method does not have. Both are `400` for an
     * anonymous client who would be refused `403` a line later. Neither reads
     * the tree.
     *
     * And the first of the three has to stay first whatever one makes of
     * §8.1: there is no authorisation question until the request names a
     * destination, because the question is about the collection that
     * destination lies in.
     */
    public function testARefusalWorkedOutFromTheRequestAloneMayStillComeFirst(): void
    {
        $server = $this->server(granted: []);

        $unreadableOverwrite = $server->handle(new Request('MOVE', '/work.ics', new Headers([
            'Destination' => '/archive.ics',
            'Overwrite' => 'maybe',
        ])));

        $aDepthAMoveDoesNotHave = $server->handle(new Request('MOVE', '/work.ics', new Headers([
            'Destination' => '/archive.ics',
            'Depth' => '1',
        ])));

        self::assertSame(400, $unreadableOverwrite->status());
        self::assertSame(400, $aDepthAMoveDoesNotHave->status());
    }

    /**
     * **A lock refusal moved ahead of the `412` as well, and that closes the
     * same leak a second time.**
     *
     * The seams the access checks hang on are the seams `Plugin\Locks` hangs
     * on, so moving the `412` behind them moved it behind the lock guard too.
     * Measured on 08.12.2026, a `MOVE` with `Overwrite: F` under a deep lock
     * somebody else holds:
     *
     * | Destination | Was | Is |
     * |---|---|---|
     * | taken | `412` | `423` |
     * | free | `423` | `423` |
     *
     * `412` against `423` told a stranger whether anything is at the
     * destination, exactly as `412` against `403` did. And §10.6 is not
     * displaced: its sentence begins "If a COPY or MOVE is not performed **due
     * to the value of the Overwrite header**", and a request refused for a
     * lock is not performed for the lock. Its case never arises — the same
     * reading #194 gave §9.7.1's "would result in the creation of a
     * resource".
     */
    public function testALockRefusalAlsoComesBeforeTheTakenDestination(): void
    {
        $server = $this->bareServer();

        $locks = new MemoryLockBackend();
        $locks->set(new LockInfo(
            '',
            'opaquelocktoken:somebody-else',
            LockScope::Exclusive,
            true,
            (new Reader())->parse('<D:owner xmlns:D="DAV:"><D:href>/principals/bob</D:href></D:owner>'),
            new DateTimeImmutable('+1 hour'),
        ));

        (new Locks($server, $locks, 3600, static fn (): DateTimeImmutable => new DateTimeImmutable()))
            ->register();

        $takenDestination = $server->handle($this->carry('MOVE', '/work.ics', '/archive.ics'));
        $freeDestination = $server->handle($this->carry('MOVE', '/work.ics', '/fresh.ics'));

        self::assertSame(423, $takenDestination->status());
        self::assertSame(423, $freeDestination->status());
    }

    private function carry(string $method, string $target, string $destination): Request
    {
        return new Request($method, $target, new Headers([
            'Destination' => $destination,
            'Overwrite' => 'F',
        ]));
    }

    /**
     * **A regression of this very chunk, found on 09.12.2026 while mirroring
     * it in `MKCALENDAR`.** Moving `Uri\Path::split()` above the `exists`
     * check made `MKCOL /` answer `400` where it answered §9.3.1's `405`
     * before: the root cannot be split, and the `MalformedPath` that comes of
     * trying reaches the client as a bad request.
     *
     * §9.3's "the MKCOL MUST fail" was met either way, which is why no gate
     * and no test caught it — but `400` says the request was malformed, and it
     * was not, and the `DAV:resource-must-be-null` element was lost with it.
     * The privilege is asked for only where there is a collection to ask
     * about, as in `MKCALENDAR` and in #196's `DELETE`.
     */
    public function testMakingACollectionAtTheRootStillSaysWhatIsTheMatter(): void
    {
        $response = $this->bareServer()->handle(new Request('MKCOL', '/'));

        self::assertSame(405, $response->status());
    }

    /**
     * @param array<string, array<string, list<string>>> $granted
     */
    private function server(array $granted, bool $signedIn = false): Server
    {
        $server = $this->bareServer();

        if ($signedIn) {
            $server->events()->on(
                CurrentPrincipalRequested::class,
                static function (CurrentPrincipalRequested $event): void {
                    $event->answerWith('principals/alice');
                },
            );
        }

        (new Acl($server, new ArrayPrivilegeResolver($granted)))->register(new Report($server));

        return $server;
    }

    private function bareServer(): Server
    {
        $root = (new MemoryCollection(''))
            ->add(new MemoryFile('file.txt', 'what is there now'))
            ->add(new MemoryFile('work.ics', 'a meeting'))
            ->add(new MemoryFile('archive.ics', 'the old one'))
            ->add(new MemoryCollection('coll'));

        $server = new Server(new Tree($root));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('MKCOL', (new MkCol($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));

        return $server;
    }
}
