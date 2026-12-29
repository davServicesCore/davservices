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
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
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
 * Test list, derived from R-ACL-05 against RFC 4918 §9.8.4 and §9.9.3.
 *
 * **Not §8.1 this time: fail-closed.** An overwriting `COPY` or `MOVE`
 * destroys whatever is at the destination, and this library destroyed it
 * through the node itself — {@see \DavServices\Dav\Method\Transfer} called
 * `delete()` on it and no access check stood anywhere in the way. Measured on
 * 09.12.2026 for a principal who may read the source, may bind into `/coll`
 * and may **not** unbind from it:
 *
 * | Request | Was |
 * |---|---|
 * | `DELETE /coll/taken.ics` | `403` |
 * | `COPY /work.ics` → `/coll/taken.ics` | **`204`** |
 * | `MOVE /work.ics` → `/coll/taken.ics` | **`204`** |
 * | `COPY /work.ics` → `/coll/deep`, a collection | **`204`** |
 *
 * One resource and two ways to destroy it, and the way that named it in a
 * header is the one nothing was asked about.
 *
 * ## §9.8.4 does not say "removed", it says `DELETE`
 *
 * > If a resource exists at the destination and the Overwrite header is "T",
 * > then prior to performing the copy, the server MUST perform a DELETE with
 * > "Depth: infinity" on the destination resource.
 *
 * §9.9.3 hands a `MOVE` the same sentence: "If a resource exists at the
 * destination, the destination resource will be DELETEd as a side-effect of
 * the MOVE operation". A `DELETE` in this library asks RFC 3744 §3.10's
 * `DAV:unbind` of the collection the member is taken out of, so an overwrite
 * that asks for less is not performing a `DELETE` — it is doing what a
 * `DELETE` does without being one.
 *
 * ## The question, and not the seam
 *
 * `Plugin\Acl` hangs that question on {@see
 * \DavServices\Dav\Event\BeforeUnbind}, and raising that event here would
 * promise more than this change keeps. A transfer names its destination once
 * at each seam — {@see \DavServices\Dav\Event\BeforeBind} is raised for the
 * destination and never for a member below it, because `Dav\Tree::copy()`
 * does the walking — while a `DELETE` raises one for every member, deepest
 * first. A `BeforeUnbind` for the destination alone would look like a
 * `DELETE`'s and not be one.
 *
 * And it would be half a seam: `Plugin\Scheduling` listens on `BeforeUnbind`
 * to remember the cancellations that the matching {@see
 * \DavServices\Dav\Event\AfterUnbind} is to send, so raising the one without
 * the other would leave them remembered and unsent. What an overwrite ought
 * to mean to RFC 6638 §3.2.1.3 — a `CANCEL` for an event that is replaced
 * rather than withdrawn — is a question of its own, and it is not one to
 * settle by accident here.
 *
 * So the privilege is asked where the removal happens, exactly as {@see
 * \DavServices\Dav\Method\Move::refusalForASourceThatIsNotThere()} asks the
 * same one about the other end of the same request.
 *
 * ## The lock question was never the missing one
 *
 * `Plugin\Locks` hangs its guard on the bind seam as well, and that seam an
 * overwrite does raise. Measured the same day, against an exclusive lock
 * somebody else holds: `423` for a lock on what is in the way, and `423`
 * again for a lock on a member below a collection that is in the way. The
 * access check was the only one missing.
 */
#[CoversClass(Copy::class)]
#[CoversClass(Move::class)]
final class AuthorisationBeforeTheRoomIsMadeTest extends TestCase
{
    private const ALICE = '/principals/alice';

    /**
     * May read the source and may bind into the collection the destination
     * lies in, which is everything a free destination needs — and what is
     * there is destroyed all the same.
     */
    public function testACopyOverSomethingNeedsTheRightToRemoveIt(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => [
                'work.ics' => ['{DAV:}read'],
                'coll' => ['{DAV:}bind'],
            ]])
            ->handle($this->carry('COPY', '/work.ics', '/coll/taken.ics'));

        self::assertSame(403, $response->status());
    }

    /**
     * A `MOVE` already needs `DAV:unbind` where the resource is: the grant
     * here is on the root, where `/work.ics` lives, and it says nothing about
     * the collection the move writes into.
     */
    public function testAMoveOverSomethingNeedsTheRightToRemoveItToo(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => [
                '' => ['{DAV:}unbind'],
                'coll' => ['{DAV:}bind'],
            ]])
            ->handle($this->carry('MOVE', '/work.ics', '/coll/taken.ics'));

        self::assertSame(403, $response->status());
    }

    /**
     * **The pair the measurement was made of.** One resource, two requests
     * that destroy it, one answer.
     */
    public function testTheOverwriteAndTheOutrightDeletionNowAgree(): void
    {
        $granted = [self::ALICE => ['work.ics' => ['{DAV:}read'], 'coll' => ['{DAV:}bind']]];

        $throughTheDestination = $this
            ->server($granted)
            ->handle($this->carry('COPY', '/work.ics', '/coll/taken.ics'));

        $outright = $this->server($granted)->handle(new Request('DELETE', '/coll/taken.ics'));

        self::assertSame($outright->status(), $throughTheDestination->status());
        self::assertSame(403, $outright->status());
    }

    /**
     * **The "not".** Whoever may take it out of that collection overwrites it
     * as before, and §9.8.4's `204` is what comes back.
     *
     * 📌 **The grant grew on 29.12.2026**, and what it gained is why: RFC
     * 3744's normative Appendix B asks `DAV:write-content` and
     * `DAV:write-properties` on a destination a `COPY` lands on where one is
     * already there, and until that day this server asked for neither. So
     * this case was green on the strength of the gap
     * ({@see ACopyNoPrivilegeStoppedTest}) rather than on the rule it is
     * about, which is the `unbind` the room is made with.
     */
    public function testWhoeverMayRemoveItOverwritesItAsBefore(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => [
                'work.ics' => ['{DAV:}read'],
                'coll' => ['{DAV:}bind', '{DAV:}unbind'],
                'coll/taken.ics' => ['{DAV:}write-content', '{DAV:}write-properties'],
            ]])
            ->handle($this->carry('COPY', '/work.ics', '/coll/taken.ics'));

        self::assertSame(204, $response->status());
    }

    /**
     * And a destination that is free removes nothing, so nothing is asked
     * about removing: the same grant that was refused above answers `201`
     * here.
     */
    public function testADestinationThatIsFreeIsAskedForNoRightToRemoveAnything(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => [
                'work.ics' => ['{DAV:}read'],
                'coll' => ['{DAV:}bind'],
            ]])
            ->handle($this->carry('COPY', '/work.ics', '/coll/fresh.ics'));

        self::assertSame(201, $response->status());
    }

    /**
     * **`Overwrite: F` keeps its `412`, and §10.6 is not displaced.** Its
     * sentence — "The server MUST do authorization checks before checking
     * this or any conditional header" — is about the checks the request
     * needs, and a request that says it would rather be told than replace
     * anything removes nothing: there is no removal to authorise, and the
     * one authorisation it does need, `DAV:bind` at the destination, was
     * asked a line earlier.
     *
     * This library already draws that line between **reading** a header and
     * **checking** it: `Overwrite` is read before the seams, so that a value
     * this server cannot make sense of is a `400` whatever is in the way, and
     * checked after them.
     */
    public function testAnOverwriteThatRefusesToReplaceStillFailsItsPrecondition(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => [
                'work.ics' => ['{DAV:}read'],
                'coll' => ['{DAV:}bind'],
                // And the two RFC 3744's normative Appendix B asks at a
                // destination that is already there, held since 29.12.2026
                // and asked **before** this precondition — see
                // {@see ACopyNoPrivilegeStoppedTest}. Without them the answer
                // here would be the `403` this case exists to tell apart
                // from.
                'coll/taken.ics' => ['{DAV:}write-content', '{DAV:}write-properties'],
            ]])
            ->handle($this->carry('COPY', '/work.ics', '/coll/taken.ics', 'F'));

        self::assertSame(412, $response->status());
    }

    /**
     * A collection at the destination is one member of the collection above
     * it, and that is the one the question is about — not the members it
     * holds, which a `DELETE` would ask about one at a time.
     */
    public function testACollectionAtTheDestinationIsAskedAboutAsOneMember(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => [
                'work.ics' => ['{DAV:}read'],
                'coll' => ['{DAV:}bind'],
            ]])
            ->handle($this->carry('COPY', '/work.ics', '/coll/deep'));

        self::assertSame(403, $response->status());
    }

    /**
     * **What was already asked, and still is.** The lock guard hangs on the
     * bind seam, which an overwrite has always raised — so this answer is not
     * the change's to make, and a later change that moved the new question
     * above the seams would be caught here.
     */
    public function testALockOnWhatIsInTheWayStillRefusesTheOverwrite(): void
    {
        $server = $this->bareServer();

        $locks = new MemoryLockBackend();
        $locks->set(new LockInfo(
            'coll/taken.ics',
            'opaquelocktoken:somebody-else',
            LockScope::Exclusive,
            false,
            (new Reader())->parse('<D:owner xmlns:D="DAV:"><D:href>/principals/bob</D:href></D:owner>'),
            new DateTimeImmutable('+1 hour'),
        ));

        (new Locks($server, $locks, 3600, static fn (): DateTimeImmutable => new DateTimeImmutable()))
            ->register();

        $response = $server->handle($this->carry('COPY', '/work.ics', '/coll/taken.ics'));

        self::assertSame(423, $response->status());
    }

    /**
     * A deployment that guards nothing is charged nothing (R-ARC-02): with no
     * plugin to answer, {@see \DavServices\Dav\Event\PrivilegeNeeded} hands
     * back no refusal, and no refusal is the same as allowed.
     */
    public function testWithoutAccessControlAnOverwriteIsWhatItWas(): void
    {
        $response = $this->bareServer()->handle($this->carry('COPY', '/work.ics', '/coll/taken.ics'));

        self::assertSame(204, $response->status());
    }

    /**
     * **The destination is never the root**, so the collection the question
     * is about always exists: `Uri\Path::split('')` is never reached, and the
     * `403` that comes back is §9.8.4's refusal to replace the root and not a
     * malformed path. The same guard the `MKCOL` regression of 09.12.2026
     * asked for, in the one place a destination could have been empty.
     */
    public function testTheRootIsRefusedAsADestinationBeforeAnythingIsAskedAboutIt(): void
    {
        $response = $this->bareServer()->handle($this->carry('COPY', '/work.ics', '/'));

        self::assertSame(403, $response->status());
    }

    private function carry(string $method, string $from, string $to, string $overwrite = 'T'): Request
    {
        return new Request($method, $from, new Headers(['Destination' => $to, 'Overwrite' => $overwrite]));
    }

    /**
     * @param array<string, array<string, list<string>>> $granted
     */
    private function server(array $granted): Server
    {
        $server = $this->bareServer();

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static function (CurrentPrincipalRequested $event): void {
                $event->answerWith('principals/alice');
            },
        );

        (new Acl($server, new ArrayPrivilegeResolver($granted)))->register(new Report($server));

        return $server;
    }

    private function bareServer(): Server
    {
        $root = (new MemoryCollection(''))
            ->add(new MemoryFile('work.ics', 'a meeting'))
            ->add(
                (new MemoryCollection('coll'))
                    ->add(new MemoryFile('taken.ics', 'the old one'))
                    ->add((new MemoryCollection('deep'))->add(new MemoryFile('inside.ics', 'below'))),
            );

        $server = new Server(new Tree($root));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('DELETE', (new Delete($server))(...));

        return $server;
    }
}
