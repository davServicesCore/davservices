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
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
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
 * Test list, derived from RFC 4918 §8.1 against §9.7.1 and §9.3.1.
 *
 * **Two MUSTs that looked as though they wanted different answers.**
 *
 * §9.7.1: a `PUT` "that would result in the creation of a resource without an
 * appropriately scoped parent collection MUST fail with a 409 (Conflict)."
 * §9.3.1 words the same thing for `MKCOL`. And §8.1: "Servers MUST return
 * authorization errors in preference to other errors."
 *
 * Until this chunk the `409` won, because both methods asked the tree for the
 * parent collection before emitting the seam the access checks hang on.
 *
 * ## What decided it
 *
 * Not which sentence is more specific, but what the pair of answers tells a
 * client that is not allowed to know it. A `PUT` to `/secret/x` where
 * `/secret` is there and the asker may not bind into it answers `403`. The
 * same `PUT` where `/secret` is **not** there answered `409`. **Comparing the
 * two reveals whether `/secret` exists**, which is the whole of what §8.1 is
 * written to prevent — its own example, "a client that finds that a hidden
 * resource exists by seeing a 423 Locked response to an anonymous request",
 * is the same trick with a different pair of codes.
 *
 * Reading §9.7.1 as immune to §8.1 would also leave §8.1 with nothing to do.
 * Every other error this memo asks for is a MUST somewhere; a preference that
 * may not displace any of them is not a preference.
 *
 * ## So each sentence keeps its own case
 *
 * Whoever may not bind is told `403`, whether or not the parent is there —
 * one answer, nothing to compare. Whoever **may** bind and finds no parent is
 * told §9.7.1's `409`, which is the honest answer to the request they were
 * allowed to make. The two sentences were never about the same request.
 *
 * Whether a deployment can grant `DAV:bind` on a collection that does not
 * exist is the deployment's business and not this library's: `IPrivilegeResolver`
 * is asked, and an implementation that inherits from an ancestor (RFC 3744
 * §5.5) answers for a path that holds nothing. A server that decided this for
 * the application would be deciding who may create a tree.
 */
#[CoversClass(Put::class)]
#[CoversClass(MkCol::class)]
final class AuthorisationBeforeTheConflictTest extends TestCase
{
    private const ALICE = '/principals/alice';

    public function testAnAuthorisationRefusalWinsOverTheConflictForAMissingParent(): void
    {
        $response = $this->server(granted: [])
            ->handle(new Request('PUT', '/missing/file.txt', body: new Body('mine now')));

        self::assertSame(403, $response->status());
    }

    /**
     * **§9.7.1's own case, kept.** Whoever may bind into a collection that is
     * not there is told what is actually wrong rather than that they may not.
     */
    public function testWhoeverMayBindStillGetsTheConflictForAMissingParent(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['missing' => ['{DAV:}bind']]], signedIn: true)
            ->handle(new Request('PUT', '/missing/file.txt', body: new Body('mine now')));

        self::assertSame(409, $response->status());
    }

    /**
     * §9.3.1 words it the same way for `MKCOL`, so it answers the same way.
     */
    public function testAnAuthorisationRefusalWinsOverTheConflictForACollectionsMissingParent(): void
    {
        $response = $this->server(granted: [])->handle(new Request('MKCOL', '/missing/inside/'));

        self::assertSame(403, $response->status());
    }

    public function testWhoeverMayBindStillGetsTheConflictForACollectionsMissingParent(): void
    {
        $response = $this
            // RFC 3744 §3.9: `DAV:bind` belongs to the collection the new
            // member goes into, so the grant is on `missing` — the parent of
            // the collection being made, not the collection itself.
            ->server(granted: [self::ALICE => ['missing' => ['{DAV:}bind']]], signedIn: true)
            ->handle(new Request('MKCOL', '/missing/inside/'));

        self::assertSame(409, $response->status());
    }

    /**
     * **The "not".** Moving the seam ahead of the conflict may not turn a
     * sound request into a refusal: with the collection there and the
     * privilege granted, the file is created.
     */
    public function testAWriteIntoACollectionThatIsThereStillCreatesTheFile(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['' => ['{DAV:}bind']]], signedIn: true)
            ->handle(new Request('PUT', '/fresh.txt', body: new Body('new here')));

        self::assertSame(201, $response->status());
    }

    public function testAMakingOfACollectionThatIsAllowedStillHappens(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['' => ['{DAV:}bind']]], signedIn: true)
            ->handle(new Request('MKCOL', '/fresh/'));

        self::assertSame(201, $response->status());
    }

    /**
     * And a server assembled without access control answers §9.7.1's `409`
     * as it always did. Nothing here is a cost to a deployment that does not
     * guard anything (R-ARC-02).
     */
    public function testWithoutAccessControlTheConflictIsStillTheAnswer(): void
    {
        $root = new MemoryCollection('');
        $root->add(new MemoryFile('file.txt', 'what is there now'));

        $server = new Server(new Tree($root));
        $server->onMethod('PUT', (new Put($server))(...));

        $response = $server->handle(new Request('PUT', '/missing/file.txt', body: new Body('x')));

        self::assertSame(409, $response->status());
    }

    /**
     * **A lock refusal moved ahead of the conflict too, and that is not an
     * accident of the change but the same reading of §9.7.1.**
     *
     * The seam the access checks hang on is the seam `Plugin\Locks` hangs on,
     * so moving it ahead of the conflict moved the lock guard with it.
     * Measured on 08.12.2026: a `PUT` into a missing parent under a deep lock
     * somebody else holds answered `409` before and answers `423` now, while
     * the same `PUT` into a parent that is there answered `423` both times.
     *
     * **Which is the leak closed a second time.** `409` against `423` told a
     * stranger whether the parent was there, exactly as `409` against `403`
     * did. And §9.7.1 is not displaced: it speaks of a `PUT` that "would
     * result in the creation of a resource", and a `PUT` refused for a lock
     * results in nothing. Its case never arises.
     */
    public function testALockRefusalAlsoComesBeforeTheConflictAndSaysTheSameEitherWay(): void
    {
        $root = new MemoryCollection('');
        $root->add(new MemoryFile('file.txt', 'what is there now'));

        $server = new Server(new Tree($root));
        $server->onMethod('PUT', (new Put($server))(...));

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

        $intoNothing = $server->handle(new Request('PUT', '/missing/file.txt', body: new Body('x')));
        $intoSomething = $server->handle(new Request('PUT', '/other.txt', body: new Body('x')));

        self::assertSame(423, $intoNothing->status());
        self::assertSame(423, $intoSomething->status());
    }

    /**
     * @param array<string, array<string, list<string>>> $granted
     */
    private function server(array $granted, bool $signedIn = false): Server
    {
        $root = new MemoryCollection('');
        $root->add(new MemoryFile('file.txt', 'what is there now'));

        $server = new Server(new Tree($root));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('MKCOL', (new MkCol($server))(...));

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
}
