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

use DateTimeImmutable;
use DavServices\Dav\Event\CurrentPrincipalRequested;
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §8.1 against §9.10.6, §9.10.4 and §7.3.
 *
 * **The last site of §8.1, and it is #194's leak in a plugin instead of a
 * method.** §8.1: "Servers MUST return authorization errors in preference to
 * other errors. This avoids leaking information about protected resources."
 *
 * A `LOCK` on an unmapped URL reserves the name (§7.3) by creating an empty
 * resource, so it binds a new member into a collection — and
 * `Plugin\Locks::createWhereNothingIsYet()` asked the tree for that collection
 * before it emitted the bind seam. Measured anonymously on 09.12.2026:
 *
 * | `LOCK` | Was |
 * |---|---|
 * | `/missing/deep.ics`, ancestors missing | **`409`** |
 * | `/nowhere.ics`, beside a collection that is there | `403` |
 * | `/work.ics`, something there already | `403` |
 *
 * The odd one out said that `/missing` does not exist, which is the pair §8.1
 * is written against. #192, #193, #194, #195 and #196 closed the same leak in
 * the server and in five methods; this one lived where nobody had looked,
 * because the plugin that reserves a name is doing a method's work.
 *
 * ## Nothing is displaced by asking first
 *
 * §9.10.6 lists the `409` — "A resource cannot be created at the destination
 * until one or more intermediate collections have been created. The server
 * MUST NOT create those intermediate collections automatically" — and **the
 * only MUST in it is the second sentence**, which this change does not touch:
 * no ancestor is created here either.
 *
 * §9.10.4 and §7.3 both put their MUST behind the same antecedent: "A
 * **successful** LOCK method MUST result in the creation of an empty resource
 * that is locked", and "A **successful** lock request to an unmapped URL MUST
 * result in the creation of a locked (non-collection) resource with empty
 * content". A request refused for want of a privilege is not successful, so
 * neither sentence has a case here — the reading #194 gave §9.7.1's "would
 * result in the creation of a resource".
 *
 * ## Each sentence keeps its own case
 *
 * Whoever may bind into the collection that is missing still hears the `409`.
 * RFC 3744 §3.9 puts `DAV:bind` on the collection the new member goes into, so
 * that is where the grant has to be — on `missing`, not on the root.
 */
#[CoversClass(Locks::class)]
final class AuthorisationBeforeTheLockConflictTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const LOCK_REQUEST = '<?xml version="1.0"?><D:lockinfo xmlns:D="DAV:">'
        . '<D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype>'
        . '<D:owner><D:href>/principals/alice</D:href></D:owner></D:lockinfo>';

    public function testAnAuthorisationRefusalWinsOverTheConflictForAMissingAncestor(): void
    {
        $response = $this->server(granted: [])->handle($this->lock('/missing/deep.ics'));

        self::assertSame(403, $response->status());
    }

    /**
     * **The "not".** §9.10.6's own case, kept: whoever may bind there is told
     * what is actually the matter.
     *
     * RFC 3744 §3.9 puts the privilege on the collection the new member goes
     * into, so the grant is on `missing` — which does not exist, and that is
     * the deployment's business rather than this library's (`IPrivilegeResolver`
     * is asked, and §5.5 lets an answer be inherited from an ancestor).
     */
    public function testWhoeverMayBindStillGetsTheConflictForAMissingAncestor(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['missing' => ['{DAV:}bind']]], signedIn: true)
            ->handle($this->lock('/missing/deep.ics'));

        self::assertSame(409, $response->status());
    }

    /**
     * **The pair that said it.** Both now answer about the client's rights,
     * and neither about what is in the tree.
     */
    public function testTheAnswerNoLongerSaysWhetherTheAncestorIsThere(): void
    {
        $server = $this->server(granted: []);

        $ancestorsMissing = $server->handle($this->lock('/missing/deep.ics'));
        $besideACollection = $server->handle($this->lock('/nowhere.ics'));

        self::assertSame($besideACollection->status(), $ancestorsMissing->status());
    }

    /**
     * And a `LOCK` on a path that holds something is refused the same way, as
     * it was before: taking a lock on an existing resource wants
     * `DAV:write-content` on it, which nothing here grants.
     */
    public function testALockOnSomethingThatIsThereIsRefusedTheSameWay(): void
    {
        $response = $this->server(granted: [])->handle($this->lock('/work.ics'));

        self::assertSame(403, $response->status());
    }

    /**
     * **The other "not".** A `LOCK` that is allowed still reserves the name
     * and still answers `201` (§9.10.6), with the empty resource §7.3 asks
     * for.
     */
    public function testALockThatIsAllowedStillReservesTheName(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['' => ['{DAV:}bind']]], signedIn: true)
            ->handle($this->lock('/fresh.ics'));

        self::assertSame(201, $response->status());
    }

    /**
     * And a server with locking but no access control answers §9.10.6's `409`
     * as it always did (R-ARC-02): nothing answers the question, and no answer
     * is the same as "allowed".
     */
    public function testWithoutAccessControlTheConflictIsStillTheAnswer(): void
    {
        $response = $this->bareServer()->handle($this->lock('/missing/deep.ics'));

        self::assertSame(409, $response->status());
    }

    /**
     * **The side effect, measured both ways and kept.** A deep lock held over
     * the whole tree answered `423` for `/nowhere.ics` and `409` for
     * `/missing/deep.ics` before this; now both answer `423`.
     *
     * That is the same pairing as the test above, not a second leak. The seam
     * that answers `423` sits behind the one that answers `403`
     * (`Acl::BEFORE_EVERY_OTHER_GUARD`), so only a client that may bind here
     * hears about the lock at all — which is why the grant below has to reach
     * both collections, and why `403` comes first when it reaches only one.
     * §9.10.6 lists both codes and orders neither, so no reading is owed.
     */
    public function testSomebodyElsesDeepLockNowAnswersTheSameForBothPaths(): void
    {
        $server = $this->server(
            granted: [self::ALICE => [
                // `DAV:write-content` for the lock on the root itself, which
                // holds something (RFC 3744 §3.4); `DAV:bind` on each
                // collection a name would be reserved in (§3.9).
                '' => ['{DAV:}bind', '{DAV:}write-content'],
                'missing' => ['{DAV:}bind'],
            ]],
            signedIn: true,
        );

        $held = $server->handle(new Request(
            'LOCK',
            '/',
            new Headers(['Depth' => 'infinity']),
            new Body(self::LOCK_REQUEST),
        ));

        self::assertSame(200, $held->status(), 'the deep lock has to be held for this to measure anything');

        $ancestorsMissing = $server->handle($this->lock('/missing/deep.ics'));
        $besideACollection = $server->handle($this->lock('/nowhere.ics'));

        self::assertSame(423, $besideACollection->status());
        self::assertSame(423, $ancestorsMissing->status());
    }

    private function lock(string $path): Request
    {
        return new Request('LOCK', $path, body: new Body(self::LOCK_REQUEST));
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
        $root = (new MemoryCollection(''))->add(new MemoryFile('work.ics', 'a meeting'));

        $server = new Server(new Tree($root));

        (new Locks(
            $server,
            new MemoryLockBackend(),
            3600,
            static fn (): DateTimeImmutable => new DateTimeImmutable(),
        ))->register();

        return $server;
    }
}
