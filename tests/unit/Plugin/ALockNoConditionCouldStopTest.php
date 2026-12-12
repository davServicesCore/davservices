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
use DavServices\Tests\Unit\Dav\StreamFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-HTTP-06 and RFC 4918 Appendix D.1 — the one case
 * #215 left open and named as open.
 *
 * **The memo tells a client to do this, and this library did not listen.**
 * Appendix D.1: "If the client wishes to avoid accidentally creating either
 * lock-null or empty locked resources, an "If-Match: *" header can be included
 * with LOCK requests to prevent the server from creating a new resource."
 * There is only one way that works, and it is for the server to evaluate the
 * header. Measured before this chunk: the header was read by nobody, the
 * resource was created anyway, and the client was told `201` — the very thing
 * it had asked the server not to do.
 *
 * **Why a `LOCK` weighs them at all**, where a `PROPPATCH` does not. RFC 9110
 * §13.2.1 excludes "a request method that does not involve the selection or
 * modification of a selected representation, such as CONNECT, OPTIONS, or
 * TRACE" — and a `LOCK` on an unmapped URL is the method that creates one:
 * §9.10.4, "A successful LOCK method MUST result in the creation of an empty
 * resource that is locked (and that is not a collection) when a resource did
 * not previously exist at that URL." §7.3 names the other half of the pair
 * itself, and names the field: a `LOCK` on an unmapped URL "is a simple way to
 * avoid the lost-update problem on the creation of a new resource (another way
 * is to use If-None-Match header specified in Section 14.26 of [RFC2616])".
 * The memo that defines the method therefore expects these fields to work on
 * it, and RFC 9110's list is open ("such as").
 *
 * **The refresh is weighed too, and §9.10.2 is why.** That section names
 * exactly one header a refresh must disregard — "A server MUST ignore the
 * Depth header on a LOCK refresh" — and none of the four is it. A refresh
 * that carries none of them costs nothing, because
 * {@see \DavServices\Http\ConditionalRequest::isConditional()} is asked first.
 *
 * **`UNLOCK` is not weighed**, and that is the "not" this list owes: it takes
 * a lock away and touches no representation, so §13.2.1's sentence reaches it
 * the way it reaches `OPTIONS`. RFC 4918 gives no idiom for a conditional
 * `UNLOCK` anywhere.
 *
 * **The order the three memos ask for**, and every step of it has a case
 * below:
 *
 * 1. `403` — RFC 4918 §8.1 ("Servers MUST return authorization errors in
 *    preference to other errors") and §8.5 ("The server MUST do authorization
 *    checks before checking any HTTP conditional header").
 * 2. `409` — §9.10.6's missing ancestor, a failure RFC 9110 §13.2.1 lets go
 *    first: "failures that can be detected before significant processing
 *    occurs take precedence over the evaluation of preconditions".
 * 3. `423` — §9.10.6's conflicting lock, for the same reason.
 * 4. `412` — RFC 4918 §12.1, and only now.
 * 5. The lock is taken, and the empty resource created where there was none.
 */
#[CoversClass(Locks::class)]
final class ALockNoConditionCouldStopTest extends TestCase
{
    private const ALICE = '/principals/alice';

    private const NOW = '2026-12-11 12:00:00 GMT';

    /** What `/dated.ics` says it last changed. */
    private const CHANGED = '2026-12-01 10:00:00 GMT';

    /** Before that, so the file has changed since. */
    private const EARLIER = '2026-11-01 10:00:00 GMT';

    /** After it, so the file has not. */
    private const LATER = '2026-12-05 10:00:00 GMT';

    private const LOCK_REQUEST = '<?xml version="1.0"?><D:lockinfo xmlns:D="DAV:">'
        . '<D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype>'
        . '<D:owner><D:href>/principals/alice</D:href></D:owner></D:lockinfo>';

    /**
     * **Appendix D.1, word for word.** The client says something must be there
     * already, nothing is, and the name stays free.
     */
    public function testALockIsRefusedWhereTheClientSaidSomethingMustBeThereAlready(): void
    {
        $server = $this->bareServer();
        $response = $server->handle($this->lock('/fresh.ics', ['If-Match' => '*']));

        self::assertSame(412, $response->status());
        self::assertFalse($server->tree()->exists('/fresh.ics'), 'The name may not have been reserved.');
    }

    /**
     * And §7.3's other half: that section names `If-None-Match` as the other
     * way to the end this `LOCK` is for — "another way is to use
     * If-None-Match header specified in Section 14.26 of [RFC2616]" — and
     * here the two are sent together. Nothing is there, so the condition
     * holds (§13.1.2), and the empty resource is created (§9.10.4).
     */
    public function testTheNameIsReservedWhereTheClientAskedForExactlyThat(): void
    {
        $server = $this->bareServer();
        $response = $server->handle($this->lock('/fresh.ics', ['If-None-Match' => '*']));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('/fresh.ics'));
    }

    /**
     * **The "not" for the whole list**: a `LOCK` that carries none of the four
     * fields is weighed by nothing and answers as it always did.
     */
    public function testALockThatAttachesNoConditionIsUntouched(): void
    {
        $server = $this->bareServer();

        self::assertSame(201, $server->handle($this->lock('/fresh.ics'))->status());
        self::assertSame(200, $server->handle($this->lock('/work.ics', ['Depth' => '0']))->status());
    }

    /**
     * §13.2.2 step 1 on a path that holds something: the tag the client named
     * is the one that is there, so the lock is taken.
     */
    public function testALockGoesThroughWhereTheTagIsTheOneThereIs(): void
    {
        $server = $this->bareServer();
        $response = $server->handle($this->lock('/work.ics', ['If-Match' => self::tagOf('a meeting')]));

        self::assertSame(200, $response->status());
    }

    /**
     * And where it is not, the lock is refused — **and not taken**, which is
     * what a `412` that came after the lock had been written would have hidden.
     */
    public function testALockIsRefusedWhereTheTagItNamesIsNotTheOneThereIs(): void
    {
        $server = $this->bareServer();
        $refused = $server->handle($this->lock('/work.ics', ['If-Match' => '"something else"']));

        self::assertSame(412, $refused->status());
        self::assertSame(200, $server->handle($this->lock('/work.ics'))->status(), 'Nothing may hold this path.');
    }

    /**
     * `If-None-Match: *` the other way round (§13.1.2): something is there, so
     * the condition is false, and for a method that is not `GET` or `HEAD`
     * §13.2.2's third step says `412` rather than `304`.
     */
    public function testALockIsRefusedWhereTheClientSaidNothingMayBeThere(): void
    {
        $response = $this->bareServer()->handle($this->lock('/work.ics', ['If-None-Match' => '*']));

        self::assertSame(412, $response->status());
    }

    /**
     * §13.2.2 step 2, on a file that says when it changed.
     */
    public function testALockIsRefusedWhereTheFileChangedAfterTheDateGiven(): void
    {
        $response = $this->bareServer()->handle($this->lock('/dated.ics', ['If-Unmodified-Since' => self::EARLIER]));

        self::assertSame(412, $response->status());
    }

    /**
     * And goes through where it did not change since.
     */
    public function testALockGoesThroughWhereTheFileDidNotChangeSince(): void
    {
        $response = $this->bareServer()->handle($this->lock('/dated.ics', ['If-Unmodified-Since' => self::LATER]));

        self::assertSame(200, $response->status());
    }

    /**
     * **A refresh is weighed as well** (§9.10.2 names only the `Depth` header
     * as the one to ignore), so a client that says "hold it longer, if this is
     * still the version I have" is answered.
     */
    public function testARefreshIsRefusedWhereTheTagItNamesIsNotTheOneThereIs(): void
    {
        $server = $this->bareServer();
        $token = self::tokenOf($server->handle($this->lock('/work.ics')));

        $response = $server->handle($this->refresh('/work.ics', $token, ['If-Match' => '"something else"']));

        self::assertSame(412, $response->status());
    }

    /**
     * And the same refresh, naming the version that is really there, is given.
     */
    public function testARefreshGoesThroughWhereTheTagIsTheOneThereIs(): void
    {
        $server = $this->bareServer();
        $token = self::tokenOf($server->handle($this->lock('/work.ics')));

        $response = $server->handle($this->refresh('/work.ics', $token, ['If-Match' => self::tagOf('a meeting')]));

        self::assertSame(200, $response->status());
    }

    /**
     * And a refresh that attaches no condition is untouched.
     */
    public function testARefreshThatAttachesNoConditionIsUntouched(): void
    {
        $server = $this->bareServer();
        $token = self::tokenOf($server->handle($this->lock('/work.ics')));

        self::assertSame(200, $server->handle($this->refresh('/work.ics', $token))->status());
    }

    /**
     * **§9.10.6's `409` comes first**, because RFC 9110 §13.2.1 says the
     * failures a server can see before it does any work take precedence over
     * the conditions — and the `412` would otherwise tell a client that
     * nothing is bound at a path whose collection is not there either.
     */
    public function testTheMissingCollectionComesBeforeTheCondition(): void
    {
        $response = $this->bareServer()->handle($this->lock('/missing/deep.ics', ['If-Match' => '*']));

        self::assertSame(409, $response->status());
    }

    /**
     * **And §9.10.6's `423` comes first too**, for the same sentence: a lock
     * somebody else holds is in the way whatever the client's condition says.
     */
    public function testTheConflictingLockComesBeforeTheCondition(): void
    {
        $server = $this->bareServer();

        self::assertSame(200, $server->handle($this->lock('/work.ics'))->status());

        $response = $server->handle($this->lock('/work.ics', ['If-Match' => '"something else"']));

        self::assertSame(423, $response->status());
    }

    /**
     * **And nothing is reserved on the way to that `423`.** §9.10.4 puts
     * its MUST behind "A successful LOCK method", and §7.3 behind "A
     * successful lock request to an unmapped URL", so a `LOCK` that is
     * refused creates nothing.
     *
     * The client here holds a deep lock on the collection and names its
     * token, so the seam that guards the binding lets it through — and
     * §6.1 still refuses it a second lock inside its own: "An exclusive
     * lock (Section 6.2) conflicts with any other kind of lock on the same
     * resource, whether either lock is direct or indirect. A server MUST
     * NOT create conflicting locks on a resource." Measured on 11.12.2026
     * with the creation ahead of that refusal: the empty resource was
     * bound and stayed bound, so a client that heard `423` had changed the
     * collection all the same.
     */
    public function testNothingIsReservedWhereTheLockIsRefusedForAConflict(): void
    {
        $server = $this->bareServer();
        $token = self::tokenOf($server->handle($this->lock('/')));

        $response = $server->handle($this->lock('/fresh.ics', ['If' => sprintf('(<%s>)', $token)]));

        self::assertSame(423, $response->status());
        self::assertFalse($server->tree()->exists('/fresh.ics'), 'The name was reserved after all.');
    }

    /**
     * **RFC 4918 §8.5 on the path that holds something**: `Plugin\Acl` asks
     * for `DAV:write-content` at the seam before the method (RFC 3744 §3.4),
     * so a client that may not change this file hears that rather than a `412`
     * about an entity tag it was never allowed to learn.
     */
    public function testALockIsRefusedForWantOfAPrivilegeBeforeAnyConditionIsWeighed(): void
    {
        $response = $this
            ->server(granted: [])
            ->handle($this->lock('/work.ics', ['If-Match' => '"something else"']));

        self::assertSame(403, $response->status());
    }

    /**
     * And whoever may change it hears the condition — the pair that proves the
     * refusal above is about the privilege and not about the header being
     * there at all.
     */
    public function testALockThatIsAllowedStillHearsTheCondition(): void
    {
        $response = $this
            ->server(granted: [self::ALICE => ['work.ics' => ['{DAV:}write-content']]], signedIn: true)
            ->handle($this->lock('/work.ics', ['If-Match' => '"something else"']));

        self::assertSame(412, $response->status());
    }

    /**
     * **And §8.5 on the path that holds nothing**, where the privilege is
     * `DAV:bind` on the collection the name would be reserved in (RFC 3744
     * §3.9) and the seam that asks is the bind seam of §9.10.4's creation.
     */
    public function testAReservationIsRefusedForWantOfAPrivilegeBeforeAnyConditionIsWeighed(): void
    {
        $response = $this
            ->server(granted: [])
            ->handle($this->lock('/fresh.ics', ['If-Match' => '*']));

        self::assertSame(403, $response->status());
    }

    /**
     * And whoever may bind there hears the condition instead.
     */
    public function testAReservationThatIsAllowedStillHearsTheCondition(): void
    {
        $server = $this->server(granted: [self::ALICE => ['' => ['{DAV:}bind']]], signedIn: true);
        $response = $server->handle($this->lock('/fresh.ics', ['If-Match' => '*']));

        self::assertSame(412, $response->status());
        self::assertFalse($server->tree()->exists('/fresh.ics'));
    }

    /**
     * **`UNLOCK` ignores them**, because it neither selects nor modifies a
     * representation: it takes a lock away. §13.2.1's sentence reaches it the
     * way it reaches `OPTIONS`, and RFC 4918 names no conditional `UNLOCK`
     * anywhere.
     */
    public function testAnUnlockIsNotWeighedAgainstTheConditions(): void
    {
        $server = $this->bareServer();
        $token = self::tokenOf($server->handle($this->lock('/work.ics')));

        $response = $server->handle(new Request(
            'UNLOCK',
            '/work.ics',
            new Headers(['Lock-Token' => sprintf('<%s>', $token), 'If-Match' => '"something else"']),
        ));

        self::assertSame(204, $response->status());
        self::assertSame(200, $server->handle($this->lock('/work.ics'))->status(), 'The lock may have gone.');
    }

    /**
     * @param array<string, string> $headers
     */
    private function lock(string $path, array $headers = []): Request
    {
        return new Request('LOCK', $path, new Headers($headers), new Body(self::LOCK_REQUEST));
    }

    /**
     * A refresh is a `LOCK` without a body, naming its lock in the `If` header
     * (RFC 4918 §9.10.2).
     *
     * @param array<string, string> $headers
     */
    private function refresh(string $path, string $token, array $headers = []): Request
    {
        return new Request('LOCK', $path, new Headers(['If' => sprintf('(<%s>)', $token)] + $headers));
    }

    private static function tokenOf(Response $response): string
    {
        $header = $response->headers()->first('Lock-Token') ?? '';

        return trim($header, '<>');
    }

    /** The tag `MemoryFile` works out for its content. */
    private static function tagOf(string $content): string
    {
        return '"' . md5($content) . '"';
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
            ->add(new StreamFile('dated.ics', 'a meeting', etag: null, lastModified: new DateTimeImmutable(self::CHANGED)));

        $server = new Server(new Tree($root));

        (new Locks(
            $server,
            new MemoryLockBackend(),
            3600,
            static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW),
        ))->register();

        return $server;
    }
}
