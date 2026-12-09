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
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Request;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §9.6.1 and RFC 3744 §3.10.
 *
 * **A `DELETE` emptied a collection and refused it afterwards.** The walk goes
 * deepest first, and the question whether this collection may be taken out of
 * the collection above it was only asked at the seam `Dav\Method\Delete`
 * raises for the node itself — which is after its members have gone. Measured
 * on 09.12.2026 against `d97e9d9`, with `DAV:unbind` granted on `coll` and not
 * on the root:
 *
 * | Request | Answer | The tree afterwards |
 * |---|---|---|
 * | `DELETE /coll` | `403` | **`coll/inside.ics` destroyed**, `coll` still there |
 *
 * One level further down it is the same, and measured the same day: with
 * `DAV:unbind` granted on the root and on `a/b` but not on `a`, a
 * `DELETE /a` answered `207` naming `/a/b` — and `a/b/c.ics` was gone, because
 * the walk had reached it before anything asked about the collection holding
 * it.
 *
 * ## §9.6.1 permits that `403` only for a request that failed completely
 *
 * > The server MAY return a 4xx status response, rather than a 207, if the
 * > request failed completely.
 *
 * **The condition is the whole of it.** A `403` naming the target is a 4xx
 * response, and it is allowed where the request got nowhere. Where the members
 * are gone the request did not fail completely — it half succeeded, and said
 * nothing of the sort. The same section leaves no other form for that: a
 * failure on a member "can be a 207 (Multi-Status) … to indicate which
 * internal resources could NOT be deleted". Neither answer described what had
 * happened.
 *
 * And §9.6.1 asks the end state to hold together — "When the DELETE method has
 * completed processing, it MUST result in a consistent URL namespace" — which
 * is the same reasoning `Dav\Method\Transfer` writes for its own end of the
 * problem: "Asked before anything is removed: what is at the destination goes
 * first, and a request that was never going to work would have taken it with
 * it."
 *
 * ## The question moves, and not the seam
 *
 * {@see \DavServices\Dav\Event\BeforeUnbind} stays deepest first. That order
 * is a decision with a reason of its own — `DeleteTest::testDeletesTheDeepestMembersFirst`
 * holds it, "so that a refusal further down is met while everything above it
 * is still there to keep that member reachable" — and every listener on it
 * sees each node immediately before it goes. What cannot wait for the seam is
 * the **question**, because by then the members are gone.
 *
 * So the privilege is asked ahead of the descent, through the helper #196
 * already added for the `404` that comes before it, and the case stays with
 * the seam. It is asked **only for a collection**: a file has nothing below it
 * to lose, so the seam's own answer is still in time, and asking twice where
 * once is enough would charge a deployment's resolver for nothing.
 */
#[CoversClass(Delete::class)]
final class DeleteRefusesBeforeItEmptiesTest extends TestCase
{
    private const ALICE = '/principals/alice';

    /**
     * May take anything out of `coll` and nothing out of the root, so `coll`
     * itself cannot go — and the members it holds must still be there to say
     * so.
     */
    public function testACollectionThatMayNotGoKeepsItsMembers(): void
    {
        [$server, $root] = $this->server([self::ALICE => ['coll' => ['{DAV:}unbind']]]);

        $response = $server->handle(new Request('DELETE', '/coll'));

        self::assertSame(403, $response->status());
        self::assertTrue($root->hasChild('coll'));
        self::assertTrue($this->collectionAt($root, 'coll')->hasChild('inside.ics'));
    }

    /**
     * The same one level down, where §9.6.1's `207` is the answer. `/a` may
     * go, `/a/b` may not, and what `/a/b` holds **may** — which is exactly
     * the grant that destroyed `a/b/c.ics` before refusing `a/b`. The refusal
     * now comes before the descent, so the file is still there.
     */
    public function testAMemberThatMayNotGoKeepsWhatIsBelowIt(): void
    {
        [$server, $root] = $this->server([self::ALICE => [
            '' => ['{DAV:}unbind'],
            'a/b' => ['{DAV:}unbind'],
        ]]);

        $response = $server->handle(new Request('DELETE', '/a'));

        self::assertSame(207, $response->status());
        self::assertStringContainsString('<d:href>/a/b</d:href>', (string) $response->body());

        $deeper = $this->collectionAt($this->collectionAt($root, 'a'), 'b');

        self::assertTrue($deeper->hasChild('c.ics'));
    }

    /**
     * **The "not".** Whoever may take it out of the root still takes it, with
     * everything in it.
     */
    public function testWhoeverMayRemoveItStillRemovesItWhole(): void
    {
        [$server, $root] = $this->server([self::ALICE => [
            '' => ['{DAV:}unbind'],
            'coll' => ['{DAV:}unbind'],
        ]]);

        $response = $server->handle(new Request('DELETE', '/coll'));

        self::assertSame(204, $response->status());
        self::assertFalse($root->hasChild('coll'));
    }

    /**
     * **A file is asked nothing ahead of the descent**, because there is no
     * descent: the seam raised immediately before it goes is still in time,
     * and a second question would be two answers to one.
     */
    public function testAFileIsNotAskedAheadOfASeamItDoesNotNeed(): void
    {
        self::assertSame(0, $this->questionsAskedBy(new Request('DELETE', '/notes.txt')));
    }

    /**
     * And a collection is asked exactly once ahead of the descent — the one
     * question this change adds.
     */
    public function testACollectionIsAskedOnceAheadOfTheDescent(): void
    {
        self::assertSame(1, $this->questionsAskedBy(new Request('DELETE', '/coll')));
    }

    /**
     * **The root is not this change's to settle.** It is a member of nothing,
     * so there is no collection to ask about and the helper says so by
     * answering `null`. A `DELETE` of it still answers §9.6.1's `207`, naming
     * the member that would not go.
     */
    public function testTheRootAnswersAsItDid(): void
    {
        [$server] = $this->server([]);

        self::assertSame(207, $server->handle(new Request('DELETE', '/'))->status());
    }

    /**
     * A deployment that guards nothing is charged nothing (R-ARC-02): nobody
     * answers the question, and no answer is the same as allowed.
     */
    public function testWithoutAccessControlACollectionGoesAsItDid(): void
    {
        [$server, $root] = $this->bareServer();

        $response = $server->handle(new Request('DELETE', '/coll'));

        self::assertSame(204, $response->status());
        self::assertFalse($root->hasChild('coll'));
    }

    /**
     * How many times the method asked the access control layer before
     * anything was removed, counted at the one event that carries such a
     * question.
     */
    private function questionsAskedBy(Request $request): int
    {
        [$server] = $this->bareServer();

        $asked = 0;
        $server->events()->on(PrivilegeNeeded::class, static function () use (&$asked): void {
            ++$asked;
        });

        $server->handle($request);

        return $asked;
    }

    /**
     * @param array<string, array<string, list<string>>> $granted
     *
     * @return array{Server, MemoryCollection}
     */
    private function server(array $granted): array
    {
        [$server, $root] = $this->bareServer();

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static function (CurrentPrincipalRequested $event): void {
                $event->answerWith('principals/alice');
            },
        );

        (new Acl($server, new ArrayPrivilegeResolver($granted)))->register(new Report($server));

        return [$server, $root];
    }

    /**
     * @return array{Server, MemoryCollection}
     */
    private function bareServer(): array
    {
        $root = (new MemoryCollection(''))
            ->add(new MemoryFile('notes.txt', 'a note'))
            ->add((new MemoryCollection('coll'))->add(new MemoryFile('inside.ics', 'below')))
            ->add(
                (new MemoryCollection('a'))
                    ->add((new MemoryCollection('b'))->add(new MemoryFile('c.ics', 'deepest'))),
            );

        $server = new Server(new Tree($root));
        $server->onMethod('DELETE', (new Delete($server))(...));

        return [$server, $root];
    }

    private function collectionAt(MemoryCollection $collection, string $name): MemoryCollection
    {
        $child = $collection->child($name);

        return $child instanceof MemoryCollection ? $child : self::fail(sprintf('"%s" holds no collection.', $name));
    }
}
