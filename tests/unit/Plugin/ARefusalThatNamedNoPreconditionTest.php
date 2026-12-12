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
use DavServices\Dav\Precondition\RequestConditions;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Locks;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-LOCK-01 and RFC 4918 §9.10.6 — the refusal #216
 * left standing beside its own new one.
 *
 * **Two refusals of one method now carry one status.** Since #216 a `LOCK`
 * answers `412` for a conditional header field that does not hold, and it has
 * answered `412` since #40 for a refresh naming a lock that is not held at the
 * path. The memo gives a client the means to tell them apart and this library
 * did not use it: §9.10.6 names the second one's precondition code, "412
 * (Precondition Failed), with 'lock-token-matches-request-uri' precondition
 * code - The LOCK request was made with an If header, indicating that the
 * client wishes to refresh the given lock. However, the Request-URI did not
 * fall within the scope of the lock identified by the token."
 *
 * **Where the element goes is a MUST** (§16): "In all other error responses
 * where this specification's 'error' body is used, the
 * precondition/postcondition XML element MUST be returned as the child of a
 * top-level 'error' element in the response body, unless otherwise negotiated
 * by the request, along with an appropriate response status."
 *
 * **And the memo contradicts itself about the status**, so the choice is made
 * at the text. §16's own entry for this element reads "Use with: 409 Conflict"
 * and its purpose speaks of another method: "A request may include a
 * Lock-Token header to identify a lock for the UNLOCK method. However, if the
 * Request-URI does not fall within the scope of the lock identified by the
 * token, the server SHOULD use this error." §9.10.6 pairs the same element
 * with `412` for the refresh.
 *
 * Decided for §9.10.6, and §16's own introduction is why: it calls those codes
 * "The most common response status codes are 403 (Forbidden) if the request
 * should not be repeated because it will always fail, and 409 (Conflict) if it
 * is expected that the user might be able to resolve the conflict and resubmit
 * the request" — the most common, not the only ones — while the MUST above
 * asks for "an appropriate response status" and leaves which one to the
 * section that describes the case. For a refresh that is `412`, because the
 * `If` header is a conditional header of §12.1: "Any request can contain a
 * conditional header defined in HTTP (If-Match, If-Modified-Since, etc.) or
 * the "If" or "Overwrite" conditional headers defined in this specification.
 * If the server evaluates a conditional header, and if that condition fails to
 * hold, then this error code MUST be returned."
 *
 * **The `UNLOCK` keeps its `409`** with the same element (§9.11.1, "409
 * (Conflict), with 'lock-token-matches-request-uri' precondition - The
 * resource was not locked, or the request was made to a Request-URI that was
 * not within the scope of the lock"), which is the case §16's entry was
 * written for. One element, two statuses, each named by the section that
 * describes its case.
 *
 * **And the `412` of a conditional header field names nothing**, which is the
 * "not" this list owes. §16 defines no element for a condition of RFC 9110,
 * and the same introduction says why that is no loss: "This mechanism does not
 * take the place of using a correct numeric status code as defined here or in
 * HTTP, because the client must always be able to take a reasonable course of
 * action based only on the numeric code."
 */
#[CoversClass(Locks::class)]
#[CoversClass(RequestConditions::class)]
final class ARefusalThatNamedNoPreconditionTest extends TestCase
{
    private const NOW = '2026-12-12 09:00:00 GMT';

    private const MATCHES = '<d:lock-token-matches-request-uri/>';

    private const LOCK_REQUEST = '<?xml version="1.0"?><D:lockinfo xmlns:D="DAV:">'
        . '<D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype>'
        . '<D:owner><D:href>/principals/alice</D:href></D:owner></D:lockinfo>';

    /**
     * **§9.10.6, word for word.** The token names no lock this server holds,
     * so the refresh is refused — and the answer says which precondition
     * failed rather than leaving the client to guess which of two `412`s it
     * met.
     */
    public function testARefreshThatNamesNoLockHeldHereSaysWhichPreconditionFailed(): void
    {
        $response = $this->bareServer()->handle(
            $this->refresh('/work.ics', 'opaquelocktoken:11111111-2222-3333-4444-555555555555'),
        );

        self::assertSame(412, $response->status());
        self::assertStringContainsString(self::MATCHES, (string) $response->body());
    }

    /**
     * And the same for a token that names a lock which is real but rooted
     * elsewhere — §9.10.6's own wording, "the Request-URI did not fall within
     * the scope of the lock identified by the token".
     */
    public function testARefreshOutsideTheScopeOfItsLockSaysTheSame(): void
    {
        $server = $this->bareServer();
        $token = self::tokenOf($server->handle($this->lock('/work.ics')));

        $response = $server->handle($this->refresh('/dated.ics', $token));

        self::assertSame(412, $response->status());
        self::assertStringContainsString(self::MATCHES, (string) $response->body());
    }

    /**
     * **The route the method answers itself**, and the same condition. The
     * `If` header here holds — it names the entity tag of the file, which
     * §10.4 allows in place of a state token — so the server's own
     * evaluation lets the request through, and the method then finds that
     * no lock of this path was named at all. The client broke §9.10.2 in
     * doing so ("it MUST specify which lock to refresh by using the 'If'
     * header with a single lock token"), and §9.10.6's condition is still
     * the one that fits: §16 lets it stand for a token that "may be
     * invalid" as much as for one out of scope.
     */
    public function testARefreshThatNamesATagInsteadOfALockSaysTheSame(): void
    {
        $response = $this->bareServer()->handle(new Request(
            'LOCK',
            '/work.ics',
            new Headers(['If' => sprintf('([%s])', self::tagOf('a meeting'))]),
        ));

        self::assertSame(412, $response->status());
        self::assertStringContainsString(self::MATCHES, (string) $response->body());
    }

    /**
     * **§16's MUST about where it goes**: the element is a child of a
     * top-level `DAV:error`, not a sibling of it and not buried in a
     * `DAV:response`.
     */
    public function testThePreconditionIsAChildOfATopLevelError(): void
    {
        $response = $this->bareServer()->handle($this->refresh('/work.ics', 'opaquelocktoken:nothing-holds-this'));

        self::assertMatchesRegularExpression(
            '~<d:error[^>]*>\s*<d:lock-token-matches-request-uri/>~',
            (string) $response->body(),
        );
    }

    /**
     * **The pair this chunk is for.** Both refusals of a `LOCK` carry `412`,
     * and only one of them is about the lock the `If` header names: a client
     * that holds the right lock and a stale entity tag learns that it is the
     * tag, and a client whose token has gone learns that it is the token.
     */
    public function testTheTwoRefusalsOfALockAreToldApart(): void
    {
        $server = $this->bareServer();
        $token = self::tokenOf($server->handle($this->lock('/work.ics')));

        $staleTag = $server->handle($this->refresh('/work.ics', $token, ['If-Match' => '"something else"']));
        $goneLock = $server->handle($this->refresh('/work.ics', 'opaquelocktoken:gone'));

        self::assertSame(412, $staleTag->status());
        self::assertSame(412, $goneLock->status());
        self::assertStringNotContainsString(self::MATCHES, (string) $staleTag->body());
        self::assertStringContainsString(self::MATCHES, (string) $goneLock->body());
    }

    /**
     * **The "not" on its own**: the `412` of a conditional header field names
     * no precondition of §16, because that section defines none for a
     * condition of RFC 9110 — on the form of `LOCK` that takes a lock as much
     * as on the refresh.
     */
    public function testALockRefusedForAConditionNamesNoPrecondition(): void
    {
        $response = $this->bareServer()->handle($this->lock('/work.ics', ['If-Match' => '"something else"']));

        self::assertSame(412, $response->status());
        self::assertStringNotContainsString('lock-token-matches-request-uri', (string) $response->body());
    }

    /**
     * **The "not" for another method**: an `If` header that does not hold
     * is `412` for every request, and only the refresh has a condition of
     * §16 to name. A `PUT` that guarded itself with a token this server
     * does not hold is told the status and nothing more.
     */
    public function testAFailingIfHeaderOnAnotherMethodNamesNoPrecondition(): void
    {
        $response = $this->bareServer()->handle(new Request(
            'PUT',
            '/work.ics',
            new Headers(['If' => '(<opaquelocktoken:nothing-holds-this>)']),
            new Body('a third meeting'),
        ));

        self::assertSame(412, $response->status());
        self::assertStringNotContainsString('lock-token-matches-request-uri', (string) $response->body());
    }

    /**
     * **And the "not" for the other form of this very method.** §9.10.6
     * ties the condition to the `If` header of a request "indicating that
     * the client wishes to refresh the given lock", which a `LOCK` that
     * carries a `DAV:lockinfo` body does not: it asks for a new lock, and
     * its `If` header is an ordinary condition of §10.4.
     */
    public function testAFailingIfHeaderOnALockThatTakesOneNamesNoPrecondition(): void
    {
        $response = $this->bareServer()->handle(
            $this->lock('/work.ics', ['If' => '(<opaquelocktoken:nothing-holds-this>)']),
        );

        self::assertSame(412, $response->status());
        self::assertStringNotContainsString('lock-token-matches-request-uri', (string) $response->body());
    }

    /**
     * **And the `UNLOCK` keeps `409`** with the same element, which is the
     * case §16's entry describes and §9.11.1 lists. The element says what the
     * server found, the status says what the client may do about it.
     */
    public function testAnUnlockOutsideTheScopeOfItsLockKeepsItsConflict(): void
    {
        $response = $this->bareServer()->handle(new Request(
            'UNLOCK',
            '/work.ics',
            new Headers(['Lock-Token' => '<opaquelocktoken:nothing-holds-this>']),
        ));

        self::assertSame(409, $response->status());
        self::assertStringContainsString(self::MATCHES, (string) $response->body());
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

    /** The tag `MemoryFile` works out for its content. */
    private static function tagOf(string $content): string
    {
        return '"' . md5($content) . '"';
    }

    private static function tokenOf(Response $response): string
    {
        return trim($response->headers()->first('Lock-Token') ?? '', '<>');
    }

    private function bareServer(): Server
    {
        $root = (new MemoryCollection(''))
            ->add(new MemoryFile('work.ics', 'a meeting'))
            ->add(new MemoryFile('dated.ics', 'another meeting'));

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
