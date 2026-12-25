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

use Closure;
use DateTimeImmutable;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Locks\LockInfo;
use DavServices\Dav\Locks\LockScope;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Locked;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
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
 * Test list, derived from RFC 4918 §8.1 and R-ACL-05.
 *
 * **§8.1 is about the answer, not about the order of the checks.** "Servers
 * MUST return authorization errors in preference to other errors. This avoids
 * leaking information about protected resources (e.g., a client that finds
 * that a hidden resource exists by seeing a 423 Locked response to an
 * anonymous request to the resource)." The example is this library's own
 * arrangement: `Plugin\Acl` and `Plugin\Locks` listen to the same write
 * seams, so a `PUT` to a held path reaches both.
 *
 * Measured before this chunk, on an anonymous `PUT` to a path somebody else
 * holds: with `Locks` registered first the answer was `423`, with `Acl` first
 * it was `403`. **Both plugins took the emitter's default priority**, so the
 * answer to a question RFC 4918 settles was decided by the order two lines
 * happened to be written in — and the order that leaks is the one this
 * repository writes down itself, in `LockingUnderAclTest::server()`.
 *
 * What the fix may not do is swallow the lock. A `423` to somebody who may
 * write is the right answer and the whole point of locking, so the case for
 * the refusal and the case for the non-refusal are both here: **to every
 * "refused" belongs a "not".**
 *
 * The same question arises one seam earlier. A listener on `BeforeMethod` may
 * answer the request outright — `Plugin\Browser` lists a collection that way
 * — and an answer is not an error, but it is still something a client learns
 * about a resource it may not read.
 *
 * ## What this does not reach, measured
 *
 * A failure raised **inside** a method before it reaches its authorisation
 * seam still arrives first, because no priority can order what never reaches
 * the emitter. Measured on 08.12.2026: an anonymous `PUT` to
 * `/missing/file.txt` answers `409`, telling a stranger that the parent
 * collection is not there.
 *
 * That one is left alone here on purpose, because it is **two MUSTs against
 * each other** and deserves its own argument. §9.7.1: a `PUT` "that would
 * result in the creation of a resource without an appropriately scoped parent
 * collection MUST fail with a 409 (Conflict)." §8.1: the authorisation error
 * comes first. Deciding that here, in a chunk about the order of two
 * listeners, would be deciding it in passing.
 */
#[CoversClass(Acl::class)]
final class AuthorisationBeforeOtherGuardsTest extends TestCase
{
    private const ALICE = '/principals/alice';

    /**
     * **The leak §8.1 names, in the order this repository itself registers.**
     */
    public function testAnAuthorisationRefusalWinsOverALockWhereTheLockPluginCameFirst(): void
    {
        $response = $this->put(granted: [], locksFirst: true);

        self::assertSame(403, $response->status());
    }

    /**
     * And the same answer the other way round, which is the point: §8.1
     * settles this, not the order two `register()` calls happen to run in.
     */
    public function testAnAuthorisationRefusalWinsOverALockWhereTheAccessPluginCameFirst(): void
    {
        $response = $this->put(granted: [], locksFirst: false);

        self::assertSame(403, $response->status());
    }

    /**
     * **The "not".** Somebody who may write and does not hold the lock gets
     * `423`, and that is locking doing its job. A preference for
     * authorisation errors is a preference among *errors* — it is not licence
     * to answer `403` where the asker's rights are not the problem.
     */
    public function testALockStillRefusesSomebodyWhoMayWrite(): void
    {
        $response = $this->put(
            granted: [self::ALICE => ['file.txt' => ['{DAV:}write-content']]],
            locksFirst: true,
            signedIn: true,
        );

        self::assertSame(423, $response->status());
    }

    /**
     * And with nothing held at all, somebody who may write writes.
     */
    public function testNeitherGuardRefusesAWriteNobodyHolds(): void
    {
        $response = $this->put(
            granted: [self::ALICE => ['file.txt' => ['{DAV:}write-content']]],
            locksFirst: true,
            signedIn: true,
            held: false,
        );

        self::assertSame(204, $response->status());
    }

    /**
     * One seam earlier, the same question — **and there it already holds**,
     * for a reason worth writing down rather than rediscovering.
     *
     * `BeforeMethod::answerWith()` only keeps the answer; it does not stop
     * the event, and `Plugin\Browser` does not stop it either. So every
     * later listener still runs, and `Plugin\Acl` refuses by **raising**.
     * A raised refusal leaves the emitter altogether, which is why it beats
     * an answer that was merely recorded — even where the answering listener
     * was registered first, as it is here.
     *
     * The `403` carries RFC 3744 §7.1.1's `DAV:need-privileges` body, which
     * is the other half of §8.1: the client is told what it lacked, not what
     * is there.
     */
    public function testAnAuthorisationRefusalWinsOverAListenerThatWouldHaveAnswered(): void
    {
        $server = $this->server(
            granted: [],
            locksFirst: true,
            signedIn: false,
            held: false,
            answeringFirst: static function (BeforeMethod $event): void {
                $event->answerWith(new Response(200, body: 'a listing of what is there'));
            },
        );

        $response = $server->handle(new Request('GET', '/file.txt'));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('need-privileges', (string) $response->body());
    }

    /**
     * And the "not" for that one too: a listener answering a request the
     * asker **may** read is left alone. The preference is for authorisation
     * errors, and where there is no error there is nothing to prefer.
     */
    public function testAListenerStillAnswersForSomebodyWhoMayRead(): void
    {
        $server = $this->server(
            granted: [self::ALICE => ['file.txt' => ['{DAV:}read']]],
            locksFirst: true,
            signedIn: true,
            held: false,
            answeringFirst: static function (BeforeMethod $event): void {
                $event->answerWith(new Response(200, body: 'a listing of what is there'));
            },
        );

        $response = $server->handle(new Request('GET', '/file.txt'));

        self::assertSame(200, $response->status());
        self::assertSame('a listing of what is there', $response->body());
    }

    /**
     * **A listener that *raises* is the other half, and there the order does
     * decide.** An answer is only recorded, so a later refusal still wins;
     * a raised failure leaves the emitter at once, so a listener registered
     * ahead of the access check takes the answer with it. §8.1 does not care
     * which of the two a plugin chose.
     */
    public function testAnAuthorisationRefusalWinsOverAListenerThatRaisedFirst(): void
    {
        $server = $this->server(
            granted: [],
            locksFirst: true,
            signedIn: false,
            held: false,
            answeringFirst: static function (): void {
                throw new Locked('Somebody else holds this.');
            },
        );

        $response = $server->handle(new Request('GET', '/file.txt'));

        self::assertSame(403, $response->status());
    }

    /**
     * @param array<string, array<string, list<string>>> $granted
     */
    private function put(
        array $granted,
        bool $locksFirst,
        bool $signedIn = false,
        bool $held = true,
    ): Response {
        return $this
            ->server($granted, $locksFirst, $signedIn, $held)
            ->handle(new Request('PUT', '/file.txt', body: new Body('mine now')));
    }

    /**
     * @param array<string, array<string, list<string>>> $granted
     * @param Closure(BeforeMethod): void|null $answeringFirst A listener hung
     *                                                         on before
     *                                                         either plugin
     */
    private function server(
        array $granted,
        bool $locksFirst,
        bool $signedIn,
        bool $held,
        ?Closure $answeringFirst = null,
    ): Server {
        $root = new MemoryCollection('');
        $root->add(new MemoryFile('file.txt', 'what is there now'));

        $server = new Server(new Tree($root));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('GET', (new Get($server))(...));

        if ($signedIn) {
            $server->events()->on(
                CurrentPrincipalRequested::class,
                static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/alice'),
            );
        }

        $locks = new MemoryLockBackend();

        if ($held) {
            $locks->set(new LockInfo(
                'file.txt',
                'opaquelocktoken:somebody-else',
                LockScope::Exclusive,
                false,
                (new Reader())->parse('<D:owner xmlns:D="DAV:"><D:href>/principals/bob</D:href></D:owner>'),
                new DateTimeImmutable('+1 hour'),
            ));
        }

        $lockPlugin = new Locks($server, $locks, 3600, static fn (): DateTimeImmutable => new DateTimeImmutable());
        $accessPlugin = new Acl($server, new ArrayPrivilegeResolver($granted));

        // **Registered before either plugin**, which is the whole point: a
        // test that hangs this listener on afterwards proves only that the
        // access check was registered first.
        if ($answeringFirst !== null) {
            $server->events()->on(BeforeMethod::class, $answeringFirst);
        }

        // The order under test. Whichever way round it is written, the answer
        // RFC 4918 §8.1 asks for is the same one.
        if ($locksFirst) {
            $lockPlugin->register();
            $accessPlugin->register(new Report($server));
        } else {
            $accessPlugin->register(new Report($server));
            $lockPlugin->register();
        }

        return $server;
    }
}
