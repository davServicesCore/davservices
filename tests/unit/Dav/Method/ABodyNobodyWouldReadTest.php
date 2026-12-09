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

use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\PropFind;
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
 * Test list, derived from RFC 4918 §8.4 — the fifth of the eight causes #191's
 * sweep left open.
 *
 * > Some of these new methods do not define bodies. Servers MUST examine all
 * > requests for a body, even when a body was not expected. In cases where a
 * > request body is present but would be ignored by a server, the server MUST
 * > reject the request with 415 (Unsupported Media Type). This informs the
 * > client (which may have been attempting to use an extension) that the body
 * > could not be processed as the client intended.
 *
 * Measured anonymously on 09.12.2026 against `3ade9e1`, each request sent
 * twice — once carrying an XML body no memo gives these methods, once without:
 *
 * | Request | with a body | without |
 * |---|---|---|
 * | `DELETE /work.ics` | `204`, **the file gone** | `204` |
 * | `COPY /work.ics` | `201`, **the copy made** | `201` |
 * | `MOVE /work.ics` | `201`, **the move done** | `201` |
 * | `UNLOCK /work.ics` | `409` | `409` |
 * | `OPTIONS /` | `200` | `200` |
 *
 * So a client reaching for an extension was answered as though it had asked
 * for the plain method, and its body was done away with in silence — which is
 * the harm the section's last sentence names.
 *
 * ## Which methods the section binds, and which it does not
 *
 * **Its first sentence is the antecedent**: "Some of **these new methods** do
 * not define bodies." §1 says what "these" are — "These abstractions are
 * manipulated by the WebDAV-specific HTTP methods (Section 9) … General
 * considerations for handling HTTP requests and responses in WebDAV are found
 * in Section 8" — and of the methods §9 **adds**, three define no body:
 * `COPY` (§9.8), `MOVE` (§9.9) and `UNLOCK` (§9.11). `PROPFIND`, `PROPPATCH`
 * and `LOCK` each define one, and `MKCOL` has one through RFC 5689, which
 * {@see \DavServices\Dav\Method\MkCol} already refuses with this very status
 * when it cannot read it.
 *
 * **`DELETE` is not a new method**, so the MUST does not reach it; §9.6 states
 * requirements for a method HTTP already had. It is refused all the same, and
 * on two other grounds: RFC 9110 §9.3.5 permits it — "content received in a
 * DELETE request has no generally defined semantics, cannot alter the meaning
 * or target of the request, and might lead some implementations to reject the
 * request" — and §8.4's purpose applies unchanged, a client reaching for an
 * extension on a `DELETE` being told nothing by a `204`. Refusing one and not
 * the other would also split the two methods that remove: a `MOVE` would say
 * so and a `DELETE` would not.
 *
 * **`GET`, `HEAD`, `OPTIONS`, `PUT` and `POST` are left alone**, and that is a
 * decision rather than an omission. HTTP defines them, none of them is "these
 * new methods", the last three read their body, and for the first two RFC 9110
 * §9.3.1 says the same as for `DELETE` without any WebDAV extension wanting
 * the room. A `415` there would be this library inventing a refusal.
 *
 * ## Where the refusal sits
 *
 * **In front of everything, the path lookup included**, which is further
 * forward than this library's other request-only refusals sit. The §8.1 row of
 * `docs/rfc-compliance.md` licenses the place — "A refusal worked out from the
 * request alone is deliberately left in front of the seams — a `Destination`
 * this server does not serve, a `Depth` or an `Overwrite` this protocol does
 * not have: none of them reads the tree, so none can leak what §8.1's own
 * reason names" — and what puts it ahead of the lookup as well is that the two
 * answers cannot both be given where the path holds nothing: this `415` is a
 * MUST, while **the `404` is asked for by nothing** (§9.6, §9.8.5 and §9.9.4
 * list no such code, and RFC 9110 §15.5.5 leaves a server free to withhold
 * it). A request carrying a body that is answered `404` has not been
 * "reject[ed] … with 415".
 *
 * A body is the request's own, so what answers is the same for every client —
 * `testWhatIsPreferredIsWhateverStandsAheadOfTheMethod` holds that parity, and
 * records the one place where something else answers first: `COPY` is in
 * `Plugin\Acl::READING`, so the central guard refuses it `403` before this
 * refusal is ever reached, which is §8.1's preference working as it should.
 */
#[CoversClass(Copy::class)]
#[CoversClass(Move::class)]
#[CoversClass(Delete::class)]
#[CoversClass(Locks::class)]
final class ABodyNobodyWouldReadTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const REACHING = '<?xml version="1.0"?><x:an-extension xmlns:x="urn:x"/>';

    private const LOCKINFO = '<?xml version="1.0"?><d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope><d:locktype><d:write/></d:locktype></d:lockinfo>';

    /**
     * A `COPY` carrying a body is refused, and nothing is copied.
     */
    public function testACopyCarryingABodyIsRefusedAndCopiesNothing(): void
    {
        [$server, $root] = $this->server();

        $response = $server->handle($this->request('COPY', '/work.ics', self::REACHING, $this->toCopied()));

        self::assertSame(415, $response->status());
        self::assertFalse($root->hasChild('copied.ics'));
    }

    /**
     * A `MOVE` carrying a body is refused, and the source stays where it is.
     */
    public function testAMoveCarryingABodyIsRefusedAndMovesNothing(): void
    {
        [$server, $root] = $this->server();

        $response = $server->handle($this->request('MOVE', '/work.ics', self::REACHING, $this->toCopied()));

        self::assertSame(415, $response->status());
        self::assertTrue($root->hasChild('work.ics'));
        self::assertFalse($root->hasChild('copied.ics'));
    }

    /**
     * A `DELETE` carrying a body is refused, and the file is still there —
     * which is the measured case: it used to answer `204` with the file gone.
     */
    public function testADeleteCarryingABodyIsRefusedAndRemovesNothing(): void
    {
        [$server, $root] = $this->server();

        $response = $server->handle($this->request('DELETE', '/work.ics', self::REACHING));

        self::assertSame(415, $response->status());
        self::assertTrue($root->hasChild('work.ics'));
    }

    /**
     * **An `UNLOCK` carrying a body is refused, and the lock it named is still
     * held.** Refusing after the lock had gone would be the worse half of the
     * same fault: the client would hear that its body was unreadable and find
     * the lock released anyway.
     */
    public function testAnUnlockCarryingABodyIsRefusedAndTheLockSurvives(): void
    {
        [$server] = $this->server();

        $taken = $server->handle(new Request('LOCK', '/work.ics', body: new Body(self::LOCKINFO)));
        $token = $taken->headers()->first('Lock-Token') ?? '';

        $refused = $server->handle($this->request('UNLOCK', '/work.ics', self::REACHING, ['Lock-Token' => $token]));
        $released = $server->handle($this->request('UNLOCK', '/work.ics', '', ['Lock-Token' => $token]));

        self::assertSame(200, $taken->status());
        self::assertSame(415, $refused->status());
        self::assertSame(204, $released->status());
    }

    /**
     * **The "not": without a body each of the four answers as it did.** An
     * empty body is no body — `Http\Body::isEmpty()` is what says so — and a
     * request that carries none must not be charged for one.
     */
    public function testWithoutABodyTheFourAnswerAsTheyDid(): void
    {
        [$copying] = $this->server();
        [$moving] = $this->server();
        [$deleting, $root] = $this->server();
        [$unlocking] = $this->server();

        $copied = $copying->handle($this->request('COPY', '/work.ics', '', $this->toCopied()));
        $moved = $moving->handle($this->request('MOVE', '/work.ics', '', $this->toCopied()));
        $deleted = $deleting->handle($this->request('DELETE', '/work.ics', ''));
        $unlocked = $unlocking->handle($this->request('UNLOCK', '/work.ics', '', ['Lock-Token' => '<urn:x:none>']));

        self::assertSame(201, $copied->status());
        self::assertSame(201, $moved->status());
        self::assertSame(204, $deleted->status());
        self::assertFalse($root->hasChild('work.ics'));
        self::assertSame(409, $unlocked->status());
    }

    /**
     * **A method that defines a body keeps it.** `PROPFIND` reads what it was
     * sent, and this section is about bodies that *would be ignored*.
     */
    public function testAMethodThatDefinesABodyKeepsIt(): void
    {
        [$server] = $this->server();

        $response = $server->handle(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body('<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>'),
        ));

        self::assertSame(207, $response->status());
    }

    /**
     * **And the methods this section does not name keep their answer too.**
     * `GET` and `OPTIONS` are HTTP's own; refusing a body there would be a
     * refusal no memo asks for.
     */
    public function testTheMethodsOutsideThisSectionAreUntouched(): void
    {
        [$reading] = $this->server();
        [$asking] = $this->server();

        $got = $reading->handle($this->request('GET', '/work.ics', self::REACHING));
        $options = $asking->handle($this->request('OPTIONS', '/', self::REACHING));

        self::assertSame(200, $got->status());
        self::assertSame(200, $options->status());
    }

    /**
     * **What is preferred is whatever already stands ahead of the method.**
     * §8.1 asks for "authorization errors in preference to other errors", and
     * `COPY` is in `Plugin\Acl::READING` because it reads its source (RFC 3744
     * §3.1), so the central guard answers `403` before this method runs at
     * all. A `MOVE` has no such question ahead of itself — RFC 3744 §3.10 puts
     * what it needs on the collections, asked at the seam — so what answers is
     * the refusal worked out from the request, the same with access control
     * and without it.
     *
     * **This is the shape the library already had**, measured on 09.12.2026
     * for the refusals it already made: a `COPY` to another server answered
     * `403` under access control against `502` without, and with `Depth: 1`
     * `403` against `400`, while a `MOVE` answered `502` and `400` either way.
     * The body refusal joins that shape rather than inventing a third one.
     */
    public function testWhatIsPreferredIsWhateverStandsAheadOfTheMethod(): void
    {
        [$guardedCopy] = $this->guardedServer();
        [$guardedMove] = $this->guardedServer();
        [$bare] = $this->server();

        $copy = $guardedCopy->handle($this->request('COPY', '/work.ics', self::REACHING, $this->toCopied()));
        $move = $guardedMove->handle($this->request('MOVE', '/work.ics', self::REACHING, $this->toCopied()));
        $same = $bare->handle($this->request('MOVE', '/work.ics', self::REACHING, $this->toCopied()));

        self::assertSame(403, $copy->status());
        self::assertSame(415, $move->status());
        self::assertSame($same->status(), $move->status());
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method, string $path, string $body, array $headers = []): Request
    {
        return new Request($method, $path, new Headers($headers), new Body($body));
    }

    /**
     * @return array<string, string>
     */
    private function toCopied(): array
    {
        return ['Host' => 'dav.example', 'Destination' => 'http://dav.example/copied.ics'];
    }

    /**
     * @return array{Server, MemoryCollection}
     */
    private function server(): array
    {
        $root = new MemoryCollection('');
        $root->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));

        $server = new Server(new Tree($root));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('GET', (new Get($server))(...));
        $server->onMethod('OPTIONS', (new Options($server))(...));
        $server->onMethod('PROPFIND', (new PropFind($server))(...));

        (new Locks($server, new MemoryLockBackend()))->register();

        return [$server, $root];
    }

    /**
     * The same server with access control on and nothing granted to the asker.
     *
     * @return array{Server, MemoryCollection}
     */
    private function guardedServer(): array
    {
        [$server, $root] = $this->server();

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static function (CurrentPrincipalRequested $event): void {
                $event->answerWith(ltrim(self::ALICE, '/'));
            },
        );

        (new Acl($server, new ArrayPrivilegeResolver([])))->register(new Report($server));

        return [$server, $root];
    }
}
