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

use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §3 and §3.10 against R-ACL-05.
 *
 * **The last of the three fail-closed debts, and the only one where the
 * plugin could not answer at all.** `Plugin\Acl::guardUnbinding()` asks about
 * the collection a member is taken out of, worked out with `Uri\Path::split()`
 * — which refuses to split the root, because the root has no parent. The
 * `MalformedPath` that comes of trying reaches the client as a `400`. Measured
 * on 09.12.2026 against `d97e9d9`:
 *
 * | `DELETE /` | granted | Was |
 * |---|---|---|
 * | empty root | nothing | **`400`**, empty body |
 * | empty root | `DAV:unbind` on the root | **`400`** |
 * | empty root | `DAV:all` on the root | **`400`** |
 * | root holding a file | `DAV:all` on the root | **`400`**, and the file gone |
 * | root holding a file | nothing | `207` |
 * | any of them | *no access control plugin* | `204` |
 *
 * So with this plugin installed the operation was impossible for **every**
 * principal, and the answer said the request had been malformed. It had not.
 *
 * ## §3's first sentence decides it, and against leaving the question unasked
 *
 * > Ability to perform a given method on a resource MUST be controlled by one
 * > or more privileges.
 *
 * My first reading was that the plugin should simply step aside for the root:
 * §3.10 gives `DAV:unbind` to "the specified collection" a member is removed
 * *from*, the root is a member of nothing, so there is nothing to ask — and
 * whoever reaches the root's own removal has had to remove every member first,
 * each of which needed `DAV:unbind` on the root. **That reading is shut out by
 * an unqualified MUST**: an ability controlled by no privilege at all is
 * exactly what this sentence forbids. The same paragraph says what denial looks
 * like, twice over — and each sentence has a clause that has to come with it:
 * "A principal with no privileges to a resource MUST be denied any HTTP access
 * to that resource, unless the principal matches an ACE constructed using the
 * DAV:all, DAV:authenticated, or DAV:unauthenticated pseudo-principals", and
 * "Servers MUST report a 403 'Forbidden' error if access is denied, except in
 * the case where the privilege restricts the ability to know the resource
 * exists, in which case 404 'Not Found' may be returned". The first widens who
 * may be allowed, which is the resolver's answer and not this plugin's; the
 * second puts a `404` in the `403`'s place where existence itself is the
 * secret, which is R-ACL-06's question. **Neither of them is a `400`.**
 *
 * ## So the root is asked about itself
 *
 * §3.10 is about a collection's membership — "allows a method to remove a
 * member URL from the specified collection (for example via DELETE or MOVE)",
 * and "It is ignored for resources that are not collections". A `DELETE` of
 * the root takes every member URL out of it and the collection with them, and
 * the root **is** a collection, so `DAV:unbind` on the root is the privilege
 * in this memo that comes nearest to naming that ability — and, unlike a
 * privilege on a parent that does not exist, it is one a deployment can grant.
 *
 * Which leaves the backend where this library already put it. `DeleteTest`
 * holds that decision: "Nothing makes the root of the tree a special case. A
 * backend that will not have it removed refuses like any other node would, and
 * the library does not decide on its behalf that the request is absurd." The
 * plugin decides whether the client may ask; the backend decides whether it
 * can be done.
 */
#[CoversClass(Acl::class)]
final class AuthorisationForTheRootItselfTest extends TestCase
{
    private const ALICE = '/principals/alice';

    /**
     * §3: denied, and denied with a `403` — naming a privilege a deployment
     * can actually grant, which is what the `400` could never do.
     */
    public function testTheRootIsRefusedWithAPrivilegeADeploymentCanGrant(): void
    {
        [$server] = $this->server(granted: [], empty: true);

        $response = $server->handle(new Request('DELETE', '/'));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('<d:unbind/>', (string) $response->body());
    }

    /**
     * **The "not".** Granted on the root, it goes.
     */
    public function testWhoeverMayUnbindTheRootRemovesIt(): void
    {
        [$server] = $this->server(granted: [self::ALICE => ['' => ['{DAV:}unbind']]], empty: true);

        $response = $server->handle(new Request('DELETE', '/'));

        self::assertSame(204, $response->status());
    }

    /**
     * §3.11: "The DAV:all privilege contains the entire set of privileges that
     * apply to the resource", so a deployment that granted everything on the
     * root granted this too — which is the case the `400` contradicted most
     * plainly.
     */
    public function testDavAllOnTheRootCoversItAsWell(): void
    {
        [$server] = $this->server(granted: [self::ALICE => ['' => ['{DAV:}all']]], empty: true);

        $response = $server->handle(new Request('DELETE', '/'));

        self::assertSame(204, $response->status());
    }

    /**
     * And with something in it: every member is taken out of the root, which
     * is `DAV:unbind` on the root as well, and then the root itself. The grant
     * has to name `coll` too — this resolver answers for the path it was asked
     * about and inherits nothing, so `DAV:all` on the root says nothing about
     * what may be taken out of a collection inside it.
     *
     * **What went is read off the tree and not off a second request.** A `GET`
     * for a member afterwards answers `403` rather than `404`, because this
     * principal may not read that path and an authorisation refusal comes
     * first (§8.1, closed between #192 and #199) — so the obvious check would
     * have measured the wrong thing.
     */
    public function testARootHoldingSomethingGoesWhenEveryMemberMay(): void
    {
        [$server, $root] = $this->server(
            granted: [self::ALICE => ['' => ['{DAV:}all'], 'coll' => ['{DAV:}all']]],
            empty: false,
        );

        $response = $server->handle(new Request('DELETE', '/'));

        self::assertSame(204, $response->status());
        self::assertFalse($root->hasChild('notes.txt'));
        self::assertFalse($root->hasChild('coll'));
    }

    /**
     * A member that may not go still ends the walk before the root is reached,
     * and §9.6.1's `207` names it. Unchanged, and the reason this leak was
     * only ever measured with a grant wide enough to empty the root.
     */
    public function testAMemberThatMayNotGoStillEndsTheWalk(): void
    {
        [$server] = $this->server(granted: [], empty: false);

        $response = $server->handle(new Request('DELETE', '/'));

        self::assertSame(207, $response->status());
    }

    /**
     * **The "not" for the other side of the branch.** A path that does have a
     * collection above it is still asked about that collection and not about
     * itself: granted on `coll`, the file inside it goes.
     */
    public function testAPathBelowTheRootIsStillAskedAboutTheCollectionAboveIt(): void
    {
        $granted = [self::ALICE => ['coll' => ['{DAV:}unbind']]];

        [$mayUnbindInside] = $this->server($granted, empty: false);
        [$mayNot] = $this->server(granted: [], empty: false);

        $allowed = $mayUnbindInside->handle(new Request('DELETE', '/coll/inside.ics'));
        $refused = $mayNot->handle(new Request('DELETE', '/coll/inside.ics'));

        self::assertSame(204, $allowed->status());
        self::assertSame(403, $refused->status());
    }

    /**
     * **The other two guards never see the root, and that is the method's
     * doing rather than this plugin's.** {@see Acl::guardMoving()} splits
     * `BeforeMove`'s source and {@see Acl::guardBinding()} splits
     * `BeforeBind`'s path, both still unguarded against a root that cannot be
     * split — so what keeps them from the `400` this case is about is that
     * every request which would reach them with the root is refused before any
     * seam is raised.
     *
     * Asserted as a parity rather than as a status, because a `403` from
     * `Dav\Method\Transfer` and a `403` from this plugin look the same from
     * outside: the same request answers the same way with access control
     * switched off, so the refusal is not this plugin's.
     */
    public function testTheRootNeverReachesTheGuardsThatCannotSplitIt(): void
    {
        $granted = [self::ALICE => ['' => ['{DAV:}all'], 'notes.txt' => ['{DAV:}all']]];

        foreach ([
            ['MOVE', '/', ['Host' => 'dav.example', 'Destination' => 'http://dav.example/moved']],
            ['MOVE', '/notes.txt', ['Host' => 'dav.example', 'Destination' => 'http://dav.example/']],
            ['MKCOL', '/', []],
            ['PUT', '/', []],
        ] as [$method, $path, $headers]) {
            [$guarded] = $this->server($granted, empty: false);
            [$bare] = $this->bareServer(empty: false);

            $withAcl = $guarded->handle(new Request($method, $path, new Headers($headers)));
            $without = $bare->handle(new Request($method, $path, new Headers($headers)));

            self::assertSame(
                $without->status(),
                $withAcl->status(),
                sprintf('%s %s is answered by the method, not by the plugin', $method, $path),
            );
            self::assertNotSame(400, $withAcl->status());
        }
    }

    /**
     * A deployment that guards nothing is charged nothing (R-ARC-02).
     */
    public function testWithoutAccessControlTheRootGoesAsItDid(): void
    {
        [$server] = $this->bareServer(empty: true);

        $response = $server->handle(new Request('DELETE', '/'));

        self::assertSame(204, $response->status());
    }

    /**
     * @param array<string, array<string, list<string>>> $granted
     *
     * @return array{Server, MemoryCollection}
     */
    private function server(array $granted, bool $empty): array
    {
        [$server, $root] = $this->bareServer($empty);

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
    private function bareServer(bool $empty): array
    {
        $root = new MemoryCollection('');

        if (!$empty) {
            $root
                ->add(new MemoryFile('notes.txt', 'a note'))
                ->add((new MemoryCollection('coll'))->add(new MemoryFile('inside.ics', 'below')));
        }

        $server = new Server(new Tree($root));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('MKCOL', (new MkCol($server))(...));
        $server->onMethod('PUT', (new Put($server))(...));

        return [$server, $root];
    }
}
