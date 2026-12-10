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
use DavServices\Dav\Event\AfterCopy;
use DavServices\Dav\Event\AfterMove;
use DavServices\Dav\Event\AfterUnbind;
use DavServices\Dav\Locks\LockInfo;
use DavServices\Dav\Locks\LockScope;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Locks;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **A lock does not outlive the resource it was taken on** — RFC 4918 §9.6,
 * and §6.1 for every other method that unmaps a URL.
 *
 * §9.6, of a server processing a successful `DELETE`:
 *
 * > MUST destroy locks rooted on the deleted resource
 * >
 * > MUST remove the mapping from the Request-URI to any resource.
 *
 * §6.1 gathers what holds "any method", and its eighth statement is the
 * general form of the same rule:
 *
 * > If a request causes the lock-root of any lock to become an unmapped URL,
 * > then the lock MUST also be deleted by that request.
 *
 * **The before-state, measured on 10.12.2026** with one exclusive lock and
 * its token submitted for the path that holds it:
 *
 * | what was asked                                    | answer | what the store still held |
 * |---|---|---|
 * | `DELETE /calendars/work.ics`                      | `204`  | the lock on `calendars/work.ics` |
 * | then `PUT /calendars/work.ics`, second client      | `423`  | `DAV:lock-token-submitted`, on a path holding nothing |
 * | then `LOCK /calendars/work.ics`, second client     | `423`  | the name denied to everybody |
 * | then `PUT /calendars/work.ics`, the holder         | `201`  | the new file born locked, `DAV:lockdiscovery` naming the old lock |
 * | `MOVE work.ics` to `moved.ics`                     | `201`  | the lock at the emptied path, the new one free |
 * | `MOVE other.ics` onto `work.ics`                   | `204`  | an exclusive lock holding a file its holder never locked |
 * | `COPY other.ics` onto `work.ics`                   | `204`  | the same |
 * | `DELETE /calendars`, one member locked             | `204`  | the lock on the gone member, and `MKCOL /calendars` then `423` |
 * | `DELETE /calendars`, deep lock on it               | `204`  | the lock on the gone collection, covering everything below it |
 *
 * **What this overrules is written in this library's own hand.**
 * {@see \DavServices\Backend\ILockBackend} said a lock "goes on holding a path
 * after what was there has been deleted — which is what keeps a second client
 * from putting something else in its place", and `Plugin\Locks` removed a lock
 * in `UNLOCK` and nowhere else. The sentence describes RFC 2518's lock-null
 * resource, which §7.3 replaced: "A successful lock request to an unmapped URL
 * MUST result in the creation of a locked (non-collection) resource with empty
 * content." A name is reserved by a resource, not by a lock over nothing — and
 * the measurement shows what the old reading bought. The name was not held
 * *for* its holder: it was denied to everybody, the holder included, who had
 * to go on submitting the token of a lock on a resource that had gone.
 *
 * Three further readings were weighed and refused.
 *
 * **"The lock travels with the resource."** §9.9.1 has live properties move
 * along, "not necessarily with the same values" — but it is a SHOULD about
 * properties, and §6.1's eighth statement is a MUST about the lock: it "MUST
 * also be deleted by that request". A lock the request deleted cannot have
 * arrived anywhere, so a client that moves what it holds takes the lock again.
 *
 * **"§9.6 says `DELETE`, so an overwrite is none of its business."** For a
 * `MOVE` the memo closes that gap itself, in §9.9.3: "If a resource exists at
 * the destination and the Overwrite header is 'T', then prior to performing
 * the move, the server MUST perform a DELETE with 'Depth: infinity' on the
 * destination resource." §9.6's requirement is reached *through* that sentence
 * rather than past it. For a `COPY`, §9.8.4 leaves the choice open — the
 * server "could delete the target resource before doing the copy, or could do
 * an in-place overwrite to preserve live properties" — and
 * {@see \DavServices\Dav\Method\Transfer} takes the first: it deletes the
 * node. Having deleted it, what it deleted is a deleted resource, and §6.1(1)
 * ties a lock to a resource rather than to a URL.
 *
 * **"A deep lock above the hole goes too."** §6.1's eighth statement asks
 * about the *lock-root*, and the lock-root of a deep lock on a collection is
 * that collection, which is still mapped. §6.1(4) says exactly what changes:
 * "If a member resource stops being a member of the collection, then the
 * resource MUST no longer be indirectly locked by L." The member stops being
 * held; the lock does not stop being a lock.
 */
#[CoversClass(Locks::class)]
#[CoversClass(LockInfo::class)]
final class ALockWithNothingLeftToHoldTest extends TestCase
{
    private const NOW = '2026-09-21 12:00:00';

    private const TOKEN = 'opaquelocktoken:held';

    /**
     * §9.6's first MUST, on the one method it is written for.
     */
    public function testADeleteDestroysTheLockItHeld(): void
    {
        [$server, $locks] = $this->world($this->held());

        $response = $server->handle(new Request(
            'DELETE',
            '/calendars/work.ics',
            headers: $this->submitting('/calendars/work.ics'),
        ));

        self::assertSame(204, $response->status());
        self::assertSame([], $locks->locksOn('calendars/work.ics', $this->now()));
    }

    /**
     * And what that MUST is for: the name is usable again, by somebody who
     * never heard of the lock.
     */
    public function testASecondClientMayUseTheNameThatWasFreed(): void
    {
        [$server] = $this->world($this->held());

        $server->handle(new Request('DELETE', '/calendars/work.ics', headers: $this->submitting('/calendars/work.ics')));

        $second = $server->handle(new Request('PUT', '/calendars/work.ics', body: new Body('mine now')));

        self::assertSame(201, $second->status());
    }

    /**
     * The other side of the same loss: a file put back at that path is born
     * free, rather than held by a lock nobody took on it.
     */
    public function testTheFileThatComesAfterIsBornFree(): void
    {
        [$server] = $this->world($this->held());

        $server->handle(new Request('DELETE', '/calendars/work.ics', headers: $this->submitting('/calendars/work.ics')));
        $server->handle(new Request('PUT', '/calendars/work.ics', body: new Body('a new file')));

        $discovery = $server->handle(new Request(
            'PROPFIND',
            '/calendars/work.ics',
            headers: new Headers(['Depth' => '0']),
            body: new Body('<D:propfind xmlns:D="DAV:"><D:prop><D:lockdiscovery/></D:prop></D:propfind>'),
        ));

        self::assertSame(207, $discovery->status());
        self::assertStringNotContainsString('<d:activelock>', (string) $discovery->body());
    }

    /**
     * **And the token it was held by is good for nothing afterwards**, which
     * is what tells its holder the lock has gone rather than leaving it to
     * find out by writing. RFC 4918 §10.4.4 has the rule for a path that
     * holds nothing — "Handling unmapped URLs: For both ETags and state
     * tokens, treat as if the URL identified a resource that exists but does
     * not have the specified state" — so the `If` header claims a state the
     * path is not in, and that is a `412` rather than a `423`: the client put
     * the condition on itself.
     */
    public function testTheTokenOfADestroyedLockIsGoodForNothing(): void
    {
        [$server] = $this->world($this->held());

        $server->handle(new Request('DELETE', '/calendars/work.ics', headers: $this->submitting('/calendars/work.ics')));

        $stale = $server->handle(new Request(
            'PUT',
            '/calendars/work.ics',
            headers: $this->submitting('/calendars/work.ics'),
            body: new Body('a new file'),
        ));

        self::assertSame(412, $stale->status());
    }

    /**
     * **And an `UNLOCK` of it is the conflict §9.11.1 names**, which is how
     * the holder is told rather than left to guess: "409 (Conflict), with
     * 'lock-token-matches-request-uri' precondition — The resource was not
     * locked, or the request was made to a Request-URI that was not within the
     * scope of the lock."
     */
    public function testAnUnlockOfADestroyedLockIsTheConflictTheMemoNames(): void
    {
        [$server] = $this->world($this->held());

        $server->handle(new Request('DELETE', '/calendars/work.ics', headers: $this->submitting('/calendars/work.ics')));

        $unlock = $server->handle(new Request(
            'UNLOCK',
            '/calendars/work.ics',
            headers: new Headers(['Lock-Token' => sprintf('<%s>', self::TOKEN)]),
        ));

        self::assertSame(409, $unlock->status());
        self::assertStringContainsString('<d:lock-token-matches-request-uri/>', (string) $unlock->body());
    }

    /**
     * §9.6.1: everything a collection holds is deleted with it, so every one
     * of those resources is a deleted resource.
     */
    public function testADeleteOfACollectionDestroysWhatHeldItsMembers(): void
    {
        [$server, $locks] = $this->world($this->held());

        $response = $server->handle(new Request('DELETE', '/calendars', headers: $this->submitting('/calendars/work.ics')));

        self::assertSame(204, $response->status());
        self::assertSame([], $locks->locksOn('calendars/work.ics', $this->now()));
        self::assertSame(201, $server->handle(new Request('MKCOL', '/calendars'))->status());
    }

    /**
     * A deep lock's own lock-root is the collection, and that is the URL the
     * `DELETE` unmaps.
     */
    public function testADeepLockGoesWithTheCollectionItHeld(): void
    {
        [$server, $locks] = $this->world($this->held('calendars', deep: true));

        $response = $server->handle(new Request('DELETE', '/calendars', headers: $this->submitting('/calendars')));

        self::assertSame(204, $response->status());
        self::assertSame([], $locks->locksOn('calendars', $this->now()));
        self::assertSame(201, $server->handle(new Request('MKCOL', '/calendars'))->status());
    }

    /**
     * §6.1's eighth statement on the other method that unmaps a URL: the
     * source of a `MOVE` goes, and the lock goes with it — to nowhere, not to
     * the destination.
     */
    public function testAMoveLeavesNoLockAtThePathItEmptied(): void
    {
        [$server, $locks] = $this->world($this->held());

        $response = $server->handle(new Request('MOVE', '/calendars/work.ics', headers: $this->transferTo(
            '/calendars/moved.ics',
            '/calendars/work.ics',
        )));

        self::assertSame(201, $response->status());
        self::assertSame([], $locks->locksOn('calendars/work.ics', $this->now()));
        self::assertSame([], $locks->locksOn('calendars/moved.ics', $this->now()));
    }

    /**
     * A collection moves with everything below it, and every one of those
     * URLs is unmapped by the same request.
     */
    public function testAMoveOfACollectionLeavesNoLockBelowThePathItEmptied(): void
    {
        [$server, $locks] = $this->world($this->held());

        $response = $server->handle(new Request('MOVE', '/calendars', headers: $this->transferTo(
            '/archive',
            '/calendars/work.ics',
        )));

        self::assertSame(201, $response->status());
        self::assertSame([], $locks->locksOn('calendars/work.ics', $this->now()));
    }

    /**
     * §9.9.3 for the `MOVE`, and this server's own choice of §9.8.4's two
     * behaviours for the `COPY`: what stood at the destination was deleted,
     * so its lock was a lock on a deleted resource.
     */
    #[DataProvider('transfersOntoAHeldPath')]
    public function testAnOverwriteDestroysTheLockOfWhatItReplaced(string $method): void
    {
        [$server, $locks] = $this->world($this->held());

        $response = $server->handle(new Request($method, '/calendars/other.ics', headers: $this->transferTo(
            '/calendars/work.ics',
            '/calendars/work.ics',
        )));

        self::assertSame(204, $response->status());
        self::assertSame([], $locks->locksOn('calendars/work.ics', $this->now()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transfersOntoAHeldPath(): iterable
    {
        yield 'a MOVE onto it' => ['MOVE'];
        yield 'a COPY onto it' => ['COPY'];
    }

    /**
     * **And the lock above it stays.** Its lock-root is still mapped, so
     * §6.1's eighth statement does not reach it, and §6.1(4) says the member
     * stops being held rather than the lock stopping being a lock.
     */
    public function testALockAboveSurvivesTheRemovalOfWhatItHeld(): void
    {
        [$server, $locks] = $this->world($this->held('calendars', deep: true));

        $response = $server->handle(new Request(
            'DELETE',
            '/calendars/work.ics',
            headers: $this->submitting('/calendars'),
        ));

        self::assertSame(204, $response->status());
        self::assertCount(1, $locks->locksOn('calendars', $this->now()));

        // Which is the whole of what the surviving lock is for: the collection
        // is still held against everybody else.
        $second = $server->handle(new Request('PUT', '/calendars/fresh.ics', body: new Body('mine now')));

        self::assertSame(423, $second->status());
    }

    /**
     * A removal somewhere else is no reason to drop a lock.
     */
    public function testALockOnAnotherPathIsLeftAlone(): void
    {
        [$server, $locks] = $this->world($this->held(), $this->held('spare/note.txt', token: 'opaquelocktoken:elsewhere'));

        $server->handle(new Request('DELETE', '/calendars/work.ics', headers: $this->submitting('/calendars/work.ics')));

        self::assertCount(1, $locks->locksOn('spare/note.txt', $this->now()));
    }

    /**
     * A transfer that overwrites nothing deletes nothing, so there is nothing
     * for it to destroy either.
     */
    public function testATransferThatOverwritesNothingTouchesNoLock(): void
    {
        [$server, $locks] = $this->world($this->held());

        $response = $server->handle(new Request('COPY', '/calendars/other.ics', headers: $this->transferTo(
            '/calendars/fresh.ics',
            '/calendars/work.ics',
        )));

        self::assertSame(201, $response->status());
        self::assertCount(1, $locks->locksOn('calendars/work.ics', $this->now()));
    }

    /**
     * **A `COPY` unmaps nothing**, so the lock on what it read is untouched —
     * which is the other half of the same question, since §9.8 takes nothing
     * away from the source. `Plugin\Locks` says as much where it registers:
     * "Nothing about the source changes, so a lock there is no reason to
     * refuse it", and a server that destroyed the lock instead would be doing
     * worse than refusing.
     */
    public function testACopyLeavesTheLockOnItsSourceAlone(): void
    {
        [$server, $locks] = $this->world($this->held());

        $response = $server->handle(new Request('COPY', '/calendars/work.ics', headers: $this->transferTo(
            '/calendars/fresh.ics',
            '/calendars/work.ics',
        )));

        self::assertSame(201, $response->status());
        self::assertCount(1, $locks->locksOn('calendars/work.ics', $this->now()));
    }

    /**
     * **Both seams asked directly, and the two ends told apart.** A listener
     * reached only through the emitter is one Xdebug collects no branch data
     * for, and the move's `from()` is the one end a copy's is not — see
     * {@see LockEnforcementTest::testEverySeamRefusesAHeldPathWhenAskedDirectly()}
     * for the same measurement on the way in.
     */
    public function testEachSeamDestroysWhatItIsAskedAboutDirectly(): void
    {
        $unbound = new MemoryLockBackend();
        $unbound->set($this->held());
        $this->plugin($unbound)->destroyWhatHeldWhatHasGone(new AfterUnbind('calendars/work.ics'));

        self::assertSame([], $unbound->locksOn('calendars/work.ics', $this->now()));

        $moved = new MemoryLockBackend();
        $moved->set($this->held());
        $this->plugin($moved)->destroyWhatHeldWhatATransferReplaced(
            new AfterMove('calendars/work.ics', 'calendars/moved.ics'),
        );

        self::assertSame([], $moved->locksOn('calendars/work.ics', $this->now()));

        $copied = new MemoryLockBackend();
        $copied->set($this->held());
        $this->plugin($copied)->destroyWhatHeldWhatATransferReplaced(
            new AfterCopy('calendars/work.ics', 'calendars/fresh.ics'),
        );

        self::assertCount(1, $copied->locksOn('calendars/work.ics', $this->now()));
    }

    /**
     * **§9.6's MUST hangs on "a successful DELETE".** A member that would not
     * go keeps its ancestors (§9.6.1), and it keeps its lock as well: the URL
     * is still mapped, and dropping the lock would leave the resource standing
     * and unheld.
     */
    public function testTheLockStaysWhereTheRemovalFailed(): void
    {
        $root = new MemoryCollection('');
        $calendars = new MemoryCollection('calendars');

        $calendars->add((new MemoryFile('work.ics', 'BEGIN:VCALENDAR'))->refuseDeletion(
            new Forbidden('The calendar is read-only.'),
        ));
        $root->add($calendars);

        [$server, $locks] = $this->world($this->held(), root: $root);

        $response = $server->handle(new Request('DELETE', '/calendars', headers: $this->submitting('/calendars/work.ics')));

        self::assertSame(207, $response->status());
        self::assertCount(1, $locks->locksOn('calendars/work.ics', $this->now()));
    }

    private function plugin(MemoryLockBackend $locks): Locks
    {
        return new Locks(new Server(new Tree($this->tree())), $locks, 3600, $this->now(...));
    }

    /**
     * @return array{Server, MemoryLockBackend}
     */
    private function world(LockInfo $first, ?LockInfo $second = null, ?MemoryCollection $root = null): array
    {
        $server = new Server(new Tree($root ?? $this->tree()));
        $locks = new MemoryLockBackend();

        $locks->set($first);

        if ($second !== null) {
            $locks->set($second);
        }

        (new Locks($server, $locks, 3600, $this->now(...)))->register();

        foreach ([
            'PUT' => new Put($server),
            'DELETE' => new Delete($server),
            'MKCOL' => new MkCol($server),
            'MOVE' => new Move($server),
            'COPY' => new Copy($server),
            'PROPFIND' => new PropFind($server),
        ] as $name => $method) {
            $server->onMethod($name, $method(...));
        }

        return [$server, $locks];
    }

    private function tree(): MemoryCollection
    {
        $root = new MemoryCollection('');
        $calendars = new MemoryCollection('calendars');

        $calendars->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));
        $calendars->add(new MemoryFile('other.ics', 'BEGIN:VCALENDAR'));
        $root->add($calendars);

        $spare = new MemoryCollection('spare');

        $spare->add(new MemoryFile('note.txt', 'nothing in particular'));
        $root->add($spare);

        return $root;
    }

    /**
     * A tagged list, so that the token is submitted for the path that holds
     * the lock rather than for the one the request names (RFC 4918 §10.4.2).
     */
    private function submitting(string $heldPath, string $token = self::TOKEN): Headers
    {
        return new Headers(['If' => sprintf('<%s> (<%s>)', $heldPath, $token)]);
    }

    private function transferTo(string $destination, string $heldPath): Headers
    {
        return new Headers([
            'Destination' => $destination,
            'Overwrite' => 'T',
            'If' => sprintf('<%s> (<%s>)', $heldPath, self::TOKEN),
        ]);
    }

    private function held(
        string $root = 'calendars/work.ics',
        string $token = self::TOKEN,
        bool $deep = false,
    ): LockInfo {
        return new LockInfo(
            $root,
            $token,
            LockScope::Exclusive,
            $deep,
            null,
            new DateTimeImmutable('2026-09-21 13:00:00'),
        );
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}
