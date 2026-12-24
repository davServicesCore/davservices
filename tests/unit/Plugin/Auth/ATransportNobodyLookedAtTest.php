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

namespace DavServices\Tests\Unit\Plugin\Auth;

use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\ExceptionRaised;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Auth\Basic;
use DavServices\Tests\Unit\Backend\MemoryAuthBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §13.
 *
 * **The one MUST of RFC 3744 this server did not keep**, and the reason it
 * did not is that nothing here ever looked at the connection: "Implementation
 * of the ACL spec requires that Basic authentication, if used, MUST only be
 * supported over secure transport such as TLS." {@see Basic}'s own comment
 * said as much — that the library "cannot enforce that — it never sees the
 * transport" — which was a description of this library rather than of what a
 * library can do. A request knows what it arrived over as soon as somebody
 * tells it, and `Http\Sapi` is where that is known.
 *
 * ## Whose duty, and which way it points
 *
 * **The implementation's**, in so many words, and it is an upper bound: not
 * that Basic must be offered, but that it may be offered **only** over a
 * secured connection. "If used" leaves a server free to offer no Basic at
 * all; nothing leaves one free to offer it in the clear.
 *
 * ## What "supported" covers
 *
 * Both halves of the exchange, because RFC 9110 §17.16.1 puts the line before
 * either of them: services that depend on individual user authentication
 * "require a secured connection prior to exchanging credentials". So over a
 * connection nobody secured
 *
 *  - no challenge goes out, which is this server offering the scheme, and
 *  - no password that arrived all the same is verified, which is this server
 *    accepting it.
 *
 * The second half is the one easily argued away — the password has already
 * crossed the wire in the clear, and refusing to look at it does not call it
 * back. What it does is keep the connection from being an oracle: a guessed
 * password cannot be confirmed over it, and nothing that arrived there is
 * ever compared against what the backend keeps.
 *
 * ## What the client is told
 *
 * The refusal the resource raised, unchanged. 📌 **Not a `401`**: RFC 9110
 * §15.5.2 has it that "The server generating a 401 response MUST send a
 * WWW-Authenticate header field … containing at least one challenge
 * applicable to the target resource", and the whole point here is that there
 * is no applicable challenge. 📌 **And not a `426`**: §15.5.22 would fit the
 * sentence — the server "refuses to perform the request using the current
 * protocol but might be willing to do so after the client upgrades" — but it
 * also demands an `Upgrade` field naming the required protocol, §7.8 means by
 * that a transition "on the same connection", and neither this library nor a
 * SAPI beneath it can turn a connection into a secured one. RFC 9110's own
 * upgrade token registry (§18.10) names one token, `HTTP`.
 *
 * So the `403` stands, with whatever element RFC 3744 §7.1.1 asked for still
 * under its `DAV:error` — which is one element more than the `401` of a
 * secured connection carries.
 */
#[CoversClass(Basic::class)]
final class ATransportNobodyLookedAtTest extends TestCase
{
    private const REALM = 'davServices test';

    /**
     * §13: the scheme is not on offer here, so the credentials name nobody —
     * the same answer an anonymous request gets, because that is what this
     * request is once the header this server may not read is left unread.
     */
    public function testCredentialsThatArrivedInTheClearNameNobody(): void
    {
        self::assertNull($this->whoIsThere($this->credentials('alice', 'open sesame'), secured: false));
    }

    /**
     * And the password never reaches whoever keeps the passwords. RFC 9110
     * §17.16.1 again: a secured connection is wanted "prior to exchanging
     * credentials", and comparing one is the other half of that exchange.
     */
    public function testThePasswordThatArrivedInTheClearNeverReachesTheBackend(): void
    {
        $backend = $this->backend();

        $this->whoIsThere($this->credentials('alice', 'open sesame'), secured: false, backend: $backend);

        self::assertSame(0, $backend->asked);
    }

    /**
     * The same credentials over a connection that was secured. Without this
     * the two above would be satisfied by a plugin that names nobody ever.
     */
    public function testOverASecuredConnectionTheSameCredentialsNameTheirPrincipal(): void
    {
        $backend = $this->backend();

        $principal = $this->whoIsThere($this->credentials('alice', 'open sesame'), secured: true, backend: $backend);

        self::assertSame('principals/alice', $principal);
        self::assertSame(1, $backend->asked);
    }

    /**
     * A stranger refused over a connection nobody secured is not invited to
     * sign in: the challenge is this server saying "send me a password in the
     * clear", and §13 is exactly the sentence that forbids it.
     */
    public function testAStrangerIsNotInvitedToSignInOverAnUnsecuredConnection(): void
    {
        $answer = $this->refused(secured: false);

        self::assertSame(403, $answer->status());
        self::assertNull($answer->headers()->first('WWW-Authenticate'));
    }

    /**
     * And over a secured connection the same stranger is invited, which is
     * what RFC 9110 §11.4 asks of a server that has a challenge to make.
     */
    public function testOverASecuredConnectionTheSameStrangerIsInvited(): void
    {
        $answer = $this->refused(secured: true);

        self::assertSame(401, $answer->status());
        self::assertSame(
            sprintf('Basic realm="%s", charset="UTF-8"', self::REALM),
            $answer->headers()->first('WWW-Authenticate'),
        );
    }

    /**
     * What the refusal keeps by staying one: the precondition element it was
     * raised with. A `401` carries a challenge and no `DAV:error`, so a
     * client on an unsecured connection is told more about why it may not
     * have the resource, not less.
     */
    public function testTheRefusalKeepsTheElementItWasRaisedWith(): void
    {
        $answer = $this->refused(secured: false);

        self::assertStringContainsString('<d:need-privileges/>', (string) $answer->body());
    }

    /**
     * Asked as a listener rather than through a server, because a guard that
     * only holds where a particular tree refuses is a guard on that tree.
     */
    public function testAskedDirectlyNobodyIsNamedOverAnUnsecuredConnection(): void
    {
        $event = new CurrentPrincipalRequested($this->asking($this->credentials('alice', 'open sesame'), false));

        $this->plugin()->nameWhoIsThere($event);

        self::assertNull($event->principal());
    }

    /**
     * The same for the other half: no response of its own, so whatever was
     * raised goes out as it was.
     */
    public function testAskedDirectlyNoChallengeIsOfferedOverAnUnsecuredConnection(): void
    {
        $event = new ExceptionRaised($this->asking(null, false), new Forbidden('Not for anybody.'));

        $this->plugin()->challengeAStranger($event);

        self::assertNull($event->response());
    }

    private function plugin(): Basic
    {
        $root = new MemoryCollection('');

        $root->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));

        return new Basic(new Server(new Tree($root)), $this->backend(), self::REALM);
    }

    private function asking(?string $header, bool $secured): Request
    {
        return new Request(
            'GET',
            '/work.ics',
            headers: $header === null ? new Headers() : new Headers(['Authorization' => $header]),
            secured: $secured,
        );
    }

    private function credentials(string $userId, string $password): string
    {
        return 'Basic ' . base64_encode($userId . ':' . $password);
    }

    private function whoIsThere(?string $header, bool $secured, ?MemoryAuthBackend $backend = null): ?string
    {
        $root = new MemoryCollection('');

        $root->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));

        $server = new Server(new Tree($root));

        (new Basic($server, $backend ?? $this->backend(), self::REALM))->register();

        return $server->events()
            ->emit(new CurrentPrincipalRequested($this->asking($header, $secured)))
            ->principal();
    }

    /**
     * A request the tree refuses with the element RFC 3744 §7.1.1 owes, so
     * that what the plugin does with a refusal can be seen on both sides of
     * §13's line.
     */
    private function refused(bool $secured): Response
    {
        $root = new MemoryCollection('');
        $file = new MemoryFile('work.ics', 'BEGIN:VCALENDAR');

        $file->refuseReading(new Forbidden('"work.ics" is not to be read.', '{DAV:}need-privileges'));
        $root->add($file);

        $server = new Server(new Tree($root));
        $get = new Get($server);

        $server->onMethod('GET', $get(...));

        (new Basic($server, $this->backend(), self::REALM))->register();

        return $server->handle($this->asking(null, $secured));
    }

    private function backend(): MemoryAuthBackend
    {
        return new MemoryAuthBackend(['alice' => ['open sesame', 'alice']]);
    }
}
