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
use DavServices\Dav\Locks\LockInfo;
use DavServices\Dav\Locks\LockScope;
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
 * Test list, derived from RFC 4918 §6.4 and RFC 3744 §3.5 — the first of the
 * ten causes #191's sweep left open.
 *
 * > The creator of a lock has special privileges to use the lock to modify the
 * > resource. When a locked resource is modified, a server MUST check that the
 * > authenticated principal matches the lock creator (in addition to checking
 * > for valid lock token submission).
 * >
 * > The server MAY allow privileged users other than the lock creator to
 * > destroy a lock (for example, the resource owner or an administrator). The
 * > 'unlock' privilege in [RFC3744] was defined to provide that permission.
 * >
 * > There is no requirement for servers to accept LOCK requests from all users
 * > or from anonymous users.
 *
 * ## The word this library already uses for something else
 *
 * **§6.4's "lock creator" is not `LockInfo::owner()`.** RFC 4918 §14.17 makes
 * `DAV:owner` "a description of the principal taking out a lock" that "the
 * client" provides, and this library keeps it exactly as it arrived — a string
 * or an element, written by whoever asked. It is a hint, not an identity, and
 * a client may write anything in it. What §6.4 asks about is the
 * **authenticated** principal, which only the server can know, so the lock has
 * to record it for itself.
 *
 * RFC 3744 §3.5 calls that same thing the "lock owner", and says so in its
 * first parenthesis: "a principal other than the lock owner (**the principal
 * that created a lock** can always perform an UNLOCK)". Two memos, two words,
 * one thing — and neither of them is `DAV:owner`.
 *
 * ## Measured on `03a3256`, with Alice and Bob both holding `DAV:all`
 *
 * | Request | Answer |
 * |---|---|
 * | `LOCK /work.ics` as Alice | `200`, token issued |
 * | `PUT /work.ics` as **Bob**, with Alice's token | **`204`, and Bob's content written** |
 * | `PUT /work.ics` as Bob, without a token | `423` |
 * | `LOCK /work.ics` as Bob, refreshing with Alice's token | **`200`** |
 * | `UNLOCK /work.ics` as Bob, with Alice's token | **`204`, Alice's lock destroyed** |
 *
 * So a token that got out — in a log, in a proxy, in a shared client — is the
 * whole of the protection, which is what §6.4's last paragraph forbids relying
 * on: "Write access and other privileges MUST be enforced through normal
 * privilege or authentication mechanisms, not based on the possible obscurity
 * of lock token values."
 *
 * ## What this overrules, and where that was written down
 *
 * `LockingUnderAclTest` records the opposite reading in so many words: "This
 * server has no way to break one: `UNLOCK` only ever removes a lock whose
 * token was submitted, so holding the token is the proof of ownership, and the
 * privilege has nothing left to guard." **RFC 3744 §3.5 says the token is not
 * the proof**, and says it twice:
 *
 * > A lock owner can always remove a lock by issuing an UNLOCK with the
 * > correct lock token and authentication credentials. That is, even if a
 * > principal does not have DAV:unlock privilege, they can still remove locks
 * > they own. Principals other than the lock owner can remove a lock **only
 * > if** they have DAV:unlock privilege **and** they issue an UNLOCK with the
 * > correct lock token.
 *
 * Both, not either. The measurement above is the same sentence from the other
 * side: Bob removed Alice's lock holding nothing but her token.
 *
 * ## Which status each refusal is, argued rather than picked
 *
 * **A write with somebody else's token is `423`, and names no precondition.**
 * The status is the one §16 keeps for a lock standing in the way, and the
 * resource really is locked against this principal. What it must **not** say
 * is `DAV:lock-token-submitted`, whose purpose §16 defines as "The request
 * could not succeed because a lock token **should have been submitted**" — a
 * client that submitted one would be told to do the thing it had just done.
 *
 * **It is not `403`.** RFC 3744 §3 ties that code to privileges — "Ability to
 * perform a given method on a resource MUST be controlled by one or more
 * privileges" — and §3's list has none for being a lock's creator. A `403`
 * would send a client looking for a grant that cannot be given.
 *
 * **An `UNLOCK` by somebody else is `403`, and for the opposite reason**: that
 * refusal *is* a privilege denial, of the one privilege RFC 3744 §3.5 names
 * for exactly this, so it goes through the seam every other privilege question
 * here goes through and arrives carrying §7.1.1's `DAV:need-privileges`.
 *
 * ## A lock whose creator the server never knew
 *
 * **It is not checked, and that is the same rule rather than an exception
 * to it.** A server with no authentication answers no principal at all, and
 * §6.4's third paragraph leaves that case to the deployment: "There is no
 * requirement for servers to accept LOCK requests from all users or from
 * anonymous users." A check against an identity the server never had would
 * refuse every plain WebDAV deployment's own client (R-ARC-02 keeps locking
 * working without the access control plugin), so a lock that records no
 * creator is used by whoever holds its token — exactly as before this chunk.
 * That also covers a lock stored before this chunk: it is a record without the
 * field, it says nothing about who took it, and it runs out by itself.
 */
#[CoversClass(Locks::class)]
#[CoversClass(LockInfo::class)]
final class ALockOnlyItsCreatorMayUseTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const BOB = '/principals/bob';

    private const LOCK_INFO = '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype><D:owner>Alice</D:owner></D:lockinfo>';

    /** Who the next request comes from; the helper reads it as it is asked. */
    private string $asking = self::ALICE;

    /**
     * **The hole this chunk closes.** A token Bob learned was the whole of the
     * protection: he wrote the file Alice held.
     */
    public function testAnotherPrincipalMayNotWriteWithTheTokenItLearned(): void
    {
        [$server, $root] = $this->server();
        $token = $this->lockAs(self::ALICE, $server);

        $this->asking = self::BOB;
        $response = $server->handle($this->put('/work.ics', 'BEGIN:VCALENDAR;BOB', $token));

        self::assertSame(423, $response->status());
        self::assertSame('BEGIN:VCALENDAR', $this->contentOf($root));
    }

    /**
     * **The "not": the creator writes with its own token, as it always
     * could.** A check that refused everybody would keep §6.4's letter and
     * lose what a lock is for.
     */
    public function testTheCreatorMayWriteWithItsOwnToken(): void
    {
        [$server, $root] = $this->server();
        $token = $this->lockAs(self::ALICE, $server);

        $response = $server->handle($this->put('/work.ics', 'BEGIN:VCALENDAR;ALICE', $token));

        self::assertSame(204, $response->status());
        self::assertSame('BEGIN:VCALENDAR;ALICE', $this->contentOf($root));
    }

    /**
     * **The refusal does not tell the client to do what it has already done.**
     * §16 keeps `DAV:lock-token-submitted` for a request that submitted none.
     */
    public function testTheRefusalDoesNotAskForATokenThatWasSubmitted(): void
    {
        [$server] = $this->server();
        $token = $this->lockAs(self::ALICE, $server);

        $this->asking = self::BOB;
        $response = $server->handle($this->put('/work.ics', 'BEGIN:VCALENDAR;BOB', $token));

        self::assertSame(423, $response->status());
        self::assertStringNotContainsString('lock-token-submitted', (string) $response->body());
    }

    /**
     * **And a request that really submitted none still hears it**, which is
     * the other half of the same sentence.
     */
    public function testARequestWithoutATokenStillHearsThatPrecondition(): void
    {
        [$server] = $this->server();
        $this->lockAs(self::ALICE, $server);

        $this->asking = self::BOB;
        $response = $server->handle($this->put('/work.ics', 'BEGIN:VCALENDAR;BOB', null));

        self::assertSame(423, $response->status());
        self::assertStringContainsString('lock-token-submitted', (string) $response->body());
    }

    /**
     * **A refresh is using the lock, and §6.4's first sentence is about using
     * it**: "The creator of a lock has special privileges to use the lock to
     * modify the resource." §9.10.2 says who may refresh nothing at all, so
     * this follows the sentence that does speak to it rather than inventing a
     * second rule for the same lock.
     */
    public function testAnotherPrincipalMayNotRefreshWhatItDidNotTake(): void
    {
        [$server] = $this->server();
        $token = $this->lockAs(self::ALICE, $server);

        $this->asking = self::BOB;
        $response = $server->handle(new Request('LOCK', '/work.ics', new Headers($this->ifHeader($token))));

        self::assertSame(423, $response->status());
    }

    /**
     * And the creator's own refresh goes on working (§9.10.2).
     */
    public function testTheCreatorMayRefreshItsOwnLock(): void
    {
        [$server] = $this->server();
        $token = $this->lockAs(self::ALICE, $server);

        $response = $server->handle(new Request('LOCK', '/work.ics', new Headers($this->ifHeader($token))));

        self::assertSame(200, $response->status());
    }

    /**
     * **RFC 3744 §3.5, the sentence that decides this one**: "Principals other
     * than the lock owner can remove a lock only if they have DAV:unlock
     * privilege and they issue an UNLOCK with the correct lock token."
     */
    public function testAnotherPrincipalNeedsTheUnlockPrivilegeToDestroyIt(): void
    {
        [$server] = $this->server();
        $token = $this->lockAs(self::ALICE, $server);

        $this->asking = self::BOB;
        $refused = $server->handle($this->unlock('/work.ics', $token));

        self::assertSame(403, $refused->status());
        self::assertStringContainsString('unlock', (string) $refused->body());
    }

    /**
     * **And with it, Bob may break the lock** — the MAY of §6.4's second
     * paragraph, which is what §3.5's privilege is for: "servers may allow
     * various kinds of administrators to unlock resources locked by others."
     */
    public function testTheUnlockPrivilegeIsWhatLetsSomebodyElseBreakIt(): void
    {
        [$server] = $this->server([self::BOB => ['work.ics' => ['{DAV:}read', '{DAV:}write', '{DAV:}unlock']]]);
        $token = $this->lockAs(self::ALICE, $server);

        $this->asking = self::BOB;
        $released = $server->handle($this->unlock('/work.ics', $token));

        self::assertSame(204, $released->status());
    }

    /**
     * **The creator needs no privilege for it**, and §3.5 says so outright:
     * "even if a principal does not have DAV:unlock privilege, they can still
     * remove locks they own."
     */
    public function testTheCreatorMayUnlockWithoutTheUnlockPrivilege(): void
    {
        [$server] = $this->server();
        $token = $this->lockAs(self::ALICE, $server);

        $released = $server->handle($this->unlock('/work.ics', $token));

        self::assertSame(204, $released->status());
    }

    /**
     * **Without the access control plugin nothing of this happens** (R-ARC-02):
     * a plain WebDAV server has no principals to compare, and §6.4's third
     * paragraph leaves that to the deployment.
     */
    public function testAServerWithoutAccessControlLetsAnybodyUseTheLock(): void
    {
        $root = $this->tree();
        $server = new Server(new Tree($root));

        $server->onMethod('PUT', (new Put($server))(...));
        (new Locks($server, new MemoryLockBackend(), 3600, static fn (): DateTimeImmutable => new DateTimeImmutable()))
            ->register();

        $taken = $server->handle(new Request('LOCK', '/work.ics', body: new Body(self::LOCK_INFO)));
        $token = $taken->headers()->first('Lock-Token') ?? '';
        $written = $server->handle($this->put('/work.ics', 'BEGIN:VCALENDAR;ANYBODY', $token));

        self::assertSame(200, $taken->status());
        self::assertSame(204, $written->status());
        self::assertSame('BEGIN:VCALENDAR;ANYBODY', $this->contentOf($root));
    }

    /**
     * **A lock that records no creator is used by whoever holds its token**,
     * which is what a record written before this chunk looks like. It says
     * nothing about who took it, and a server that guessed would be refusing
     * its own clients over a field it never wrote.
     */
    public function testALockThatNamesNoCreatorIsNotChecked(): void
    {
        $backend = new MemoryLockBackend();
        [$server, $root] = $this->server(backend: $backend);

        $backend->set(new LockInfo(
            'work.ics',
            'opaquelocktoken:from-an-older-release',
            LockScope::Exclusive,
            false,
            (new Reader())->parse('<D:owner xmlns:D="DAV:">Somebody</D:owner>'),
            null,
        ));

        $this->asking = self::BOB;
        $response = $server->handle(
            $this->put('/work.ics', 'BEGIN:VCALENDAR;BOB', '<opaquelocktoken:from-an-older-release>'),
        );

        self::assertSame(204, $response->status());
        self::assertSame('BEGIN:VCALENDAR;BOB', $this->contentOf($root));
    }

    /**
     * Takes the lock as the named principal and hands back its token, with the
     * `<>` the `Lock-Token` header carries.
     */
    private function lockAs(string $principal, Server $server): string
    {
        $was = $this->asking;
        $this->asking = $principal;

        $taken = $server->handle(new Request('LOCK', '/work.ics', body: new Body(self::LOCK_INFO)));

        self::assertSame(200, $taken->status(), 'The lock this case is about has to be taken first.');

        $this->asking = $was;

        return $taken->headers()->first('Lock-Token') ?? '';
    }

    /**
     * What the file holds, with the one assertion that makes it a file: a
     * collection has no content, and a case that read one would be measuring
     * the tree rather than the lock.
     */
    private function contentOf(MemoryCollection $root): string
    {
        $file = $root->child('work.ics');

        self::assertInstanceOf(MemoryFile::class, $file);

        return $file->get();
    }

    private function put(string $path, string $content, ?string $token): Request
    {
        return new Request(
            'PUT',
            $path,
            new Headers($token === null ? [] : $this->ifHeader($token)),
            new Body($content),
        );
    }

    private function unlock(string $path, string $token): Request
    {
        return new Request('UNLOCK', $path, new Headers(['Lock-Token' => $token]));
    }

    /**
     * @return array<string, string>
     */
    private function ifHeader(string $token): array
    {
        return ['If' => sprintf('(%s)', $token)];
    }

    private function tree(): MemoryCollection
    {
        $root = new MemoryCollection('');
        $root->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));

        return $root;
    }

    /**
     * A server with access control on and whoever `$this->asking` names
     * answering as the current principal.
     *
     * **Alice holds `DAV:all`; Bob holds `DAV:read` and `DAV:write`** — which
     * is everything a write to this file needs and *not* `DAV:unlock`, because
     * RFC 3744 §3.12 aggregates that one under `DAV:all` and not under
     * `DAV:write`. So a refusal Bob hears about the content is never about a
     * privilege he lacks, and the one refusal that *is* about a privilege says
     * which one.
     *
     * @param array<string, array<string, list<string>>> $extraRules
     *
     * @return array{Server, MemoryCollection}
     */
    private function server(array $extraRules = [], ?MemoryLockBackend $backend = null): array
    {
        $root = $this->tree();
        $server = new Server(new Tree($root));

        $server->onMethod('PUT', (new Put($server))(...));

        $server->events()->on(
            CurrentPrincipalRequested::class,
            function (CurrentPrincipalRequested $event): void {
                $event->answerWith(ltrim($this->asking, '/'));
            },
        );

        (new Locks($server, $backend ?? new MemoryLockBackend(), 3600, static fn (): DateTimeImmutable => new DateTimeImmutable()))
            ->register();

        $rules = [
            self::ALICE => ['work.ics' => ['{DAV:}all']],
            self::BOB => ['work.ics' => ['{DAV:}read', '{DAV:}write']],
        ];

        (new Acl($server, new ArrayPrivilegeResolver($extraRules + $rules)))->register(new Report($server));

        return [$server, $root];
    }
}
