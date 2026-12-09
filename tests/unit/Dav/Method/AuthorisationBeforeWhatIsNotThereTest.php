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
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §8.1 against RFC 9110 §15.5.5.
 *
 * **The last kind of leak §8.1 names, and the one that says a resource is
 * *not* there.** §8.1: "Servers MUST return authorization errors in preference
 * to other errors. This avoids leaking information about protected resources."
 *
 * Three methods looked the path up before anybody was asked whether the client
 * may touch it, so the answer told a stranger whether anything is there.
 * Measured on 09.12.2026, anonymously, with nothing granted:
 *
 * | Method | Path holds nothing | Path holds something it may not touch |
 * |---|---|---|
 * | `DELETE` | **`404`** | `403` |
 * | `MOVE` (its source) | **`404`** | `403` |
 * | `PROPPATCH` | **`404`** | `403` |
 * | `LOCK` | `403` | `403` |
 * | `GET` | `403` | `403` |
 * | `OPTIONS` | `200` | `200` |
 *
 * ## Nothing asks for that `404`
 *
 * §9.6, §9.9.4 and §9.2 list the status codes of these three methods, and a
 * `404` is in none of them. It comes from HTTP's general semantics, and RFC
 * 9110 §15.5.5 words those so as to **permit the opposite** outright:
 *
 * > The 404 (Not Found) status code indicates that the origin server did not
 * > find a current representation for the target resource **or is not willing
 * > to disclose that one exists**.
 *
 * So there is no sentence to weigh §8.1 against here — not even a MAY, as
 * §9.7.2 had. §8.1 governs, and the question comes first.
 *
 * ## The library already answered this way on its other half
 *
 * `GET` and `LOCK` on a path that holds nothing already answer `403`: the
 * first because `Plugin\Acl::READING` asks `DAV:read` on the path before the
 * method runs at all, the second because taking a lock on an unmapped URL
 * binds a lock-null resource (§7.3) and the bind seam asks. **The three write
 * methods were the inconsistency**, not the standard this sets.
 *
 * ## What this does not decide: R-ACL-06
 *
 * R-ACL-06 wants `403` against `404` configurable where a client may not read
 * — which is RFC 9110's second clause, concealment. This chunk does not
 * implement that and does not foreclose it. **It is what makes it
 * implementable**: until the question is put before the lookup, no setting
 * could make the two answers alike, because one of them was decided before
 * anybody asked. Whichever code a deployment then prefers, it is one code in
 * both cases.
 *
 * ## The root is in no collection
 *
 * RFC 3744 §3.10 gives `DAV:unbind` to the collection a member is removed
 * from. The root is removed from nothing, so there is no such collection to
 * ask about and nothing is asked — {@see \DavServices\Uri\Path::split()}
 * refuses to split it, and rightly.
 */
#[CoversClass(Delete::class)]
#[CoversClass(Move::class)]
#[CoversClass(Copy::class)]
#[CoversClass(PropPatch::class)]
final class AuthorisationBeforeWhatIsNotThereTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const PROPERTY_UPDATE = '<?xml version="1.0"?><D:propertyupdate xmlns:D="DAV:">'
        . '<D:set><D:prop><D:displayname>new</D:displayname></D:prop></D:set></D:propertyupdate>';

    public function testAnAuthorisationRefusalWinsOverTheNotFoundOfARemoval(): void
    {
        $response = $this->server(granted: [])->handle(new Request('DELETE', '/nowhere.ics'));

        self::assertSame(403, $response->status());
    }

    /**
     * **The "not".** Whoever may empty that collection is told what is
     * actually the matter.
     */
    public function testWhoeverMayUnbindIsStillToldThereIsNothingThere(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['' => ['{DAV:}unbind']]], signedIn: true)
            ->handle(new Request('DELETE', '/nowhere.ics'));

        self::assertSame(404, $response->status());
    }

    public function testAnAuthorisationRefusalWinsOverTheNotFoundOfAMovesSource(): void
    {
        $response = $this->server(granted: [])->handle($this->move('/nowhere.ics'));

        self::assertSame(403, $response->status());
    }

    public function testWhoeverMayMoveIsStillToldThereIsNothingThere(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['' => ['{DAV:}unbind', '{DAV:}bind']]], signedIn: true)
            ->handle($this->move('/nowhere.ics'));

        self::assertSame(404, $response->status());
    }

    public function testAnAuthorisationRefusalWinsOverTheNotFoundOfAPropertyChange(): void
    {
        $response = $this->server(granted: [])->handle($this->propertyChange('/nowhere.ics'));

        self::assertSame(403, $response->status());
    }

    public function testWhoeverMayWritePropertiesIsStillToldThereIsNothingThere(): void
    {
        $response = $this
            ->server(
                granted: [self::ALICE => ['nowhere.ics' => ['{DAV:}write-properties']]],
                signedIn: true,
            )
            ->handle($this->propertyChange('/nowhere.ics'));

        self::assertSame(404, $response->status());
    }

    /**
     * **What the pair said, and no longer says.** The same anonymous request
     * against a path that holds nothing and against one that holds something
     * it may not touch now answers alike, for all three methods.
     */
    public function testThePairNoLongerSaysWhetherAnythingIsThere(): void
    {
        foreach (
            [
                'DELETE' => [new Request('DELETE', '/nowhere.ics'), new Request('DELETE', '/work.ics')],
                'MOVE' => [$this->move('/nowhere.ics'), $this->move('/work.ics')],
                'PROPPATCH' => [$this->propertyChange('/nowhere.ics'), $this->propertyChange('/work.ics')],
            ] as $method => [$atNothing, $atSomething]
        ) {
            $server = $this->server(granted: []);

            self::assertSame(
                $server->handle($atSomething)->status(),
                $server->handle($atNothing)->status(),
                $method . ' still answers differently for a path that holds nothing.',
            );
        }
    }

    /**
     * And the half of the library that already answered this way still does —
     * which is the standard the three were brought to, not a new one.
     */
    public function testAReadingMethodAnsweredThisWayAllAlong(): void
    {
        $server = $this->server(granted: []);

        $atNothing = $server->handle(new Request('GET', '/nowhere.ics'));
        $atSomething = $server->handle(new Request('GET', '/work.ics'));

        self::assertSame(403, $atNothing->status());
        self::assertSame(403, $atSomething->status());
    }

    /**
     * **A `COPY` needed nothing**, and this time the reason holds: its request
     * target is its source, `Plugin\Acl::READING` asks `DAV:read` on it before
     * the method runs, and that is the privilege a copy needs there. #195
     * corrected the opposite claim about its **destination**, which that table
     * does not cover.
     */
    public function testACopyOfASourceThatIsNotThereWasAlreadyRefused(): void
    {
        $response = $this
            ->server(granted: [])
            ->handle(new Request('COPY', '/nowhere.ics', new Headers(['Destination' => '/fresh.ics'])));

        self::assertSame(403, $response->status());
    }

    /**
     * And whoever may read a source that is not there is told so — the `null`
     * side of the question `Copy` answers for itself.
     */
    public function testWhoeverMayReadAMissingSourceIsStillToldItIsNotThere(): void
    {
        $response = $this
            ->server(
                granted: [self::ALICE => ['nowhere.ics' => ['{DAV:}read'], '' => ['{DAV:}bind']]],
                signedIn: true,
            )
            ->handle(new Request('COPY', '/nowhere.ics', new Headers(['Destination' => '/fresh.ics'])));

        self::assertSame(404, $response->status());
    }

    /**
     * The root is a member of no collection, so nothing is asked about one.
     * A `DELETE` of it answers as it did: a `207` naming the members that
     * would not go (RFC 4918 §9.6.1).
     */
    public function testRemovingTheRootAsksAboutNoCollectionAboveIt(): void
    {
        $response = $this->server(granted: [])->handle(new Request('DELETE', '/'));

        self::assertSame(207, $response->status());
    }

    /**
     * And a server assembled without access control answers all three
     * `404` as it always did (R-ARC-02): nothing answers the question, and no
     * answer is the same as "allowed".
     */
    public function testWithoutAccessControlTheNotFoundIsStillTheAnswer(): void
    {
        $server = $this->bareServer();

        self::assertSame(404, $server->handle(new Request('DELETE', '/nowhere.ics'))->status());
        self::assertSame(404, $server->handle($this->move('/nowhere.ics'))->status());
        self::assertSame(404, $server->handle($this->propertyChange('/nowhere.ics'))->status());
    }

    /**
     * And what the three do when they are allowed to is untouched.
     */
    public function testWhatIsAllowedStillHappens(): void
    {
        $granted = [self::ALICE => [
            '' => ['{DAV:}bind', '{DAV:}unbind'],
            'work.ics' => ['{DAV:}write-properties'],
        ]];

        self::assertSame(
            204,
            $this->server($granted, signedIn: true)->handle(new Request('DELETE', '/work.ics'))->status(),
        );

        self::assertSame(
            201,
            $this->server($granted, signedIn: true)->handle($this->move('/work.ics'))->status(),
        );

        self::assertSame(
            207,
            $this->server($granted, signedIn: true)->handle($this->propertyChange('/work.ics'))->status(),
        );
    }

    /**
     * **The same leak in a `400`, and the reason it is one.** RFC 4918
     * §9.6.1 lets a client send no `Depth` but `infinity` on a collection,
     * and this server refuses anything else — but that refusal is only ever
     * answered where the path **holds a collection**. Measured on 09.12.2026,
     * anonymously with `Depth: 0`: `/coll` answered `400`, `/work.ics` and
     * `/nowhere.ics` answered `403`. So the odd one out said what is there.
     *
     * It is the one refusal in this method that is **not** worked out from the
     * request alone: it asks the node what kind of thing it is.
     */
    public function testAnAuthorisationRefusalWinsOverTheComplaintAboutADepth(): void
    {
        $response = $this->server(granted: [])->handle($this->removeAtDepth('/coll', '0'));

        self::assertSame(403, $response->status());
    }

    /**
     * **The "not".** Whoever may empty that collection is told that a
     * collection goes whole or not at all.
     */
    public function testWhoeverMayUnbindIsStillToldACollectionGoesWhole(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['' => ['{DAV:}unbind']]], signedIn: true)
            ->handle($this->removeAtDepth('/coll', '0'));

        self::assertSame(400, $response->status());
    }

    /**
     * And the pair that said it says nothing now.
     */
    public function testTheDepthNoLongerSaysWhichKindOfThingIsThere(): void
    {
        $server = $this->server(granted: []);

        $atACollection = $server->handle($this->removeAtDepth('/coll', '0'));
        $atAFile = $server->handle($this->removeAtDepth('/work.ics', '0'));

        self::assertSame($atAFile->status(), $atACollection->status());
    }

    /**
     * **The root, which is in no collection.** RFC 3744 §3.10 gives
     * `DAV:unbind` to the collection a member is removed from, and the root is
     * removed from nothing — {@see \DavServices\Uri\Path::split()} refuses
     * to split it. So nothing is asked, and the complaint about the `Depth` is
     * the answer. Nothing leaks: the root answers this way to everybody, and a
     * server's own mount point is not a secret it keeps from its clients.
     */
    public function testNothingIsAskedAboutACollectionAboveTheRoot(): void
    {
        $response = $this->server(granted: [])->handle($this->removeAtDepth('/', '0'));

        self::assertSame(400, $response->status());
    }

    private function removeAtDepth(string $path, string $depth): Request
    {
        return new Request('DELETE', $path, new Headers(['Depth' => $depth]));
    }

    private function move(string $from): Request
    {
        return new Request('MOVE', $from, new Headers(['Destination' => '/fresh.ics']));
    }

    private function propertyChange(string $path): Request
    {
        return new Request('PROPPATCH', $path, body: new Body(self::PROPERTY_UPDATE));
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
            ->add(new MemoryFile('work.ics', 'a meeting'))
            ->add(new MemoryCollection('coll'));

        $server = new Server(new Tree($root));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));
        $server->onMethod('GET', (new Get($server))(...));

        return $server;
    }
}
