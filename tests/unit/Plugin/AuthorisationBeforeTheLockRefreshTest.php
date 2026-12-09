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
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Plugin\Locks;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §8.1 against §9.10.2.
 *
 * **The eighth site of §8.1, and the one that the sweep for a ✔ turned up.**
 * Six kinds of the leak were closed between #192 and #198, and the seventh
 * (`MKCALENDAR`) with them; before marking the section met, every registered
 * method was measured. A **refresh** — §9.10.2's "`LOCK` with no body", naming
 * the lock in the `If` header — still told a stranger what is where:
 *
 * | `LOCK` with no body, anonymous, nothing granted | Was |
 * |---|---|
 * | `/work.ics`, something there | `403` |
 * | `/nowhere.ics`, nothing there | **`412`** |
 * | `/missing/deep.ics`, ancestors missing | **`412`** |
 *
 * `Plugin\Acl::guardTakingALock()` asks for `DAV:write-content` **only where
 * the path exists**, which is right for a lock that is being taken: one on an
 * unmapped URL creates a resource (§7.3), and `DAV:bind` is asked for at the
 * bind seam instead. **A refresh creates nothing and so reaches no seam**, so
 * on a path that holds nothing nobody was asked anything at all, and §9.10.2's
 * `412` came out first.
 *
 * ## Nothing stands against the reordering
 *
 * §9.10.2 says what a refresh is and what it may not carry — "This request
 * MUST NOT have a body" — and gives the `412` no sentence of its own at all;
 * it is §10.4's precondition failing, and §8.1 is about which failure a client
 * is told about first. §8.5 puts it beyond doubt for this very case: "The
 * server MUST do authorization checks before checking any HTTP conditional
 * header", and the `If` header is one (#192 closed that for every method at the
 * server; here the condition is evaluated inside the plugin).
 *
 * ## The question has to be the same one
 *
 * It is `DAV:write-content` on the path, which is what the existing path is
 * asked for (RFC 3744 §3.4: a lock on a resource is a claim on the right to
 * change it). Asking anything else would re-open the leak from the other side:
 * were the missing path asked about `DAV:bind` on its parent, a client holding
 * `DAV:bind` but not `DAV:write-content` would hear `412` for the one and `403`
 * for the other, and the pair would say which is which again.
 *
 * And it is asked **only where the refresh finds no lock**, as in #196: a
 * refresh that succeeds is on a path that holds something, and
 * `guardTakingALock()` has asked about it already. Asking twice would be two
 * answers to one question.
 */
#[CoversClass(Locks::class)]
final class AuthorisationBeforeTheLockRefreshTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const LOCK_REQUEST = '<?xml version="1.0"?><D:lockinfo xmlns:D="DAV:">'
        . '<D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype>'
        . '<D:owner><D:href>/principals/alice</D:href></D:owner></D:lockinfo>';

    public function testARefusalWinsOverTheFailedConditionWhereNothingIsThere(): void
    {
        self::assertSame(403, $this->refreshing('/nowhere.ics')->status());
    }

    public function testARefusalComesFirstWhereAncestorsAreMissingToo(): void
    {
        self::assertSame(403, $this->refreshing('/missing/deep.ics')->status());
    }

    /**
     * **The pair that said it.** Both answer about the client's rights now,
     * and neither about what is in the tree.
     */
    public function testTheAnswerNoLongerSaysWhetherAnythingIsThere(): void
    {
        $somethingThere = $this->refreshing('/work.ics')->status();

        self::assertSame($somethingThere, $this->refreshing('/nowhere.ics')->status());
    }

    /**
     * **The "not".** Whoever may write the content still hears §9.10.2's `412`
     * — the condition they put on their request did not hold.
     */
    public function testWhoeverMayWriteStillHearsTheFailedCondition(): void
    {
        $response = $this->refreshing('/nowhere.ics', ['nowhere.ics' => ['{DAV:}write-content']]);

        self::assertSame(412, $response->status());
    }

    /**
     * And so does whoever may write a path that holds something but no lock,
     * which is the same answer: the pair holds on the allowed side as well.
     */
    public function testTheAllowedAnswersAgreeAsWell(): void
    {
        $here = $this->refreshing('/work.ics', ['work.ics' => ['{DAV:}write-content']])->status();
        $notHere = $this->refreshing('/nowhere.ics', ['nowhere.ics' => ['{DAV:}write-content']])->status();

        self::assertSame(412, $here);
        self::assertSame($here, $notHere);
    }

    /**
     * And a refresh that names a lock really held still refreshes it, with
     * §9.10.6's `200` and no `Lock-Token` header, so nothing is asked twice
     * along the way.
     */
    public function testARefreshThatNamesAHeldLockStillWorks(): void
    {
        $server = $this->server(['work.ics' => ['{DAV:}write-content']]);

        $taken = $server->handle(new Request('LOCK', '/work.ics', body: new Body(self::LOCK_REQUEST)));
        $token = trim((string) $taken->headers()->first('Lock-Token'), '<>');

        $refreshed = $server->handle(new Request(
            'LOCK',
            '/work.ics',
            new Headers(['If' => sprintf('(<%s>)', $token)]),
        ));

        self::assertSame(200, $taken->status());
        self::assertSame(200, $refreshed->status());
        self::assertFalse($refreshed->headers()->has('Lock-Token'));
    }

    /**
     * A server with locking but no access control answers §9.10.2's `412` as
     * it always did (R-ARC-02: nobody answering the question means yes).
     */
    public function testWithoutAccessControlTheFailedConditionStands(): void
    {
        $bare = $this->bareServer();

        self::assertSame(412, $this->ask($bare, '/nowhere.ics')->status());
        self::assertSame(412, $this->ask($bare, '/work.ics')->status());
    }

    /**
     * @param array<string, list<string>> $granted
     */
    private function refreshing(string $path, array $granted = []): Response
    {
        return $this->ask($this->server($granted), $path);
    }

    private function ask(Server $server, string $path): Response
    {
        return $server->handle(new Request('LOCK', $path));
    }

    /**
     * @param array<string, list<string>> $granted
     */
    private function server(array $granted): Server
    {
        $server = $this->bareServer();

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/alice'),
        );

        (new Acl($server, new ArrayPrivilegeResolver([self::ALICE => $granted])))->register(new Report($server));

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
