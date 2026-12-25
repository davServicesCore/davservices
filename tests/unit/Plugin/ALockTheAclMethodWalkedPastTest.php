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
use DavServices\Acl\Method\Acl as AclMethod;
use DavServices\Acl\PrincipalCollection;
use DavServices\Acl\Privilege;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\AccessControlChanging;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Locks\LockInfo;
use DavServices\Dav\Locks\LockScope;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Locked;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Plugin\Locks;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Acl\RecordingAclWriter;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use DavServices\Tests\Unit\Backend\MemoryPrincipalBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A lock holds the access control list as well.
 *
 * ## The sentence
 *
 * RFC 3744 §7.5, entire:
 *
 * > A lock on a resource ensures that only the lock owner can modify ACEs
 * > that are not inherited and not protected (these are the only ACEs that a
 * > client can modify with an ACL request). A lock does not protect inherited
 * > or protected ACEs, since a client cannot modify them with an ACL request
 * > on that resource.
 *
 * **Measured on 25.12.2026** against `fd0ed90`: `/container` held by an
 * exclusive `DAV:write` lock, an `ACL` request that submitted no token
 * answered `200` and the whole list was written. `Plugin\Locks` hangs on the
 * seams of a write — `BeforeWriteContent`, `BeforeBind`, `BeforeUnbind`,
 * `BeforeMove`, `PropertiesChanging` — and an `ACL` request raises none of
 * them.
 *
 * ## Who carries the duty, and how the two halves divide
 *
 * The server carries it, and the sentence is written as a statement of what a
 * lock does rather than as a MUST — but what it describes is a refusal, and
 * RFC 4918 §6.4 is where the refusal itself is a MUST: a write by somebody who
 * submitted no token is refused. §7.5 is what says the list is a thing a lock
 * holds.
 *
 * 📌 **The second half decides how far the refusal reaches.** §8.1 says an
 * `ACL` invocation modifies the ACEs "in a resource's access control list" —
 * the one the Request-URI names — so only a lock that holds *that* resource is
 * in the way: the deep ones above it and the one taken on it, and not a lock
 * somebody holds on a member. A list written on a collection does reach its
 * members, through the entries they inherit, and that is the case the second
 * sentence answers: "A lock does not protect inherited or protected ACEs,
 * since a client cannot modify them with an ACL request on that resource."
 *
 * This is the one place the seam parts company with every write seam in
 * `Plugin\Locks`, each of which asks about what is held below a path as well,
 * because a write at a path takes what is below it with it. An `ACL` request
 * takes nothing with it.
 *
 * ## The seam
 *
 * R-ARC-02 makes locking an optional plugin, so the method may not ask about
 * locks and the lock plugin may not know the method. What there was to add is
 * a seam: `Acl\Method\Acl` raises {@see AccessControlChanging} before it
 * writes, and `Plugin\Locks` listens on it exactly as it listens on
 * `PropertiesChanging`. R-ARC-04 counts the extension points as part of the
 * public compatibility promise — its own list is a minimum and names no seam
 * for `ACL` — so the new one is named where this layer lists what it raises,
 * in `src/davservices/Dav/README.md`.
 *
 * 📌 **Rejected: raising it before the body is read.** A malformed body then
 * answers `423` where every other method answers `400`, and `PROPPATCH` —
 * whose seam carries the parsed result — is the precedent this follows. What
 * the seam carries is therefore what is about to be written, which is also
 * what a listener would need to tell an inherited entry from one a client may
 * modify, should this server ever report one.
 */
#[CoversClass(AclMethod::class)]
#[CoversClass(Locks::class)]
#[CoversClass(AccessControlChanging::class)]
final class ALockTheAclMethodWalkedPastTest extends TestCase
{
    private const NOW = '2026-09-21 12:00:00';

    private const TOKEN = 'opaquelocktoken:held';

    private const FIELDING = '/principals/fielding';

    private const BODY = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<D:acl xmlns:D="DAV:"><D:ace>'
        . '<D:principal><D:href>/principals/fielding</D:href></D:principal>'
        . '<D:grant><D:privilege><D:read/></D:privilege></D:grant>'
        . '</D:ace></D:acl>';

    /**
     * R-LOCK-04 and §7.5 together: the list is held, and nothing of it is
     * written on the way to the refusal.
     */
    public function testRefusesAnAclRequestOnAHeldResource(): void
    {
        $writer = new RecordingAclWriter();
        $response = $this->handle($this->asking(), $this->holding($this->held()), $writer);

        self::assertSame(423, $response->status());
        self::assertStringContainsString('<d:lock-token-submitted/>', (string) $response->body());
        self::assertSame([], $writer->written, 'and the list was left alone');
    }

    /**
     * The holder keeps working, which is the whole of what a token is for.
     */
    public function testLetsTheHolderWriteTheList(): void
    {
        $writer = new RecordingAclWriter();
        $response = $this->handle(
            $this->asking($this->submitting(self::TOKEN)),
            $this->holding($this->held()),
            $writer,
        );

        self::assertSame(200, $response->status());
        self::assertCount(1, $writer->written);
    }

    /**
     * A lock on a member holds nothing on the collection: §8.1's "a
     * resource's access control list" is the one the Request-URI names, and
     * the entries a member inherits are not entries §7.5 has a lock protect.
     */
    public function testLeavesAnAclRequestOnACollectionWhoseMemberIsHeldAlone(): void
    {
        $writer = new RecordingAclWriter();
        $response = $this->handle(
            $this->asking(),
            $this->holding($this->held('container/index.html')),
            $writer,
        );

        self::assertSame(200, $response->status());
        self::assertCount(1, $writer->written);
    }

    /**
     * A lock that has run out holds nothing, here as anywhere (R-LOCK-03).
     */
    public function testALockThatHasRunOutRefusesNothing(): void
    {
        $response = $this->handle(
            $this->asking(),
            $this->holding($this->held(until: '2026-09-21 11:00:00')),
            new RecordingAclWriter(),
        );

        self::assertSame(200, $response->status());
    }

    /**
     * And a deep lock reaches the member, the same way a write to it is
     * reached: §7.5 says the list of "a resource", and a lock with
     * `Depth: infinity` holds every resource under its root.
     */
    public function testRefusesAnAclRequestOnAMemberOfADeeplyHeldCollection(): void
    {
        $response = $this->handle(
            $this->asking(target: '/container/index.html'),
            $this->holding($this->held(deep: true)),
            new RecordingAclWriter(),
        );

        self::assertSame(423, $response->status());
    }

    /**
     * 📌 **And the seam sits behind the body**, which is what this holds.
     * A body this method will not read is `400` here as it is everywhere else,
     * even where somebody holds the path and submitted no token: a `423` is
     * for a request that would otherwise have written something, and
     * `PROPPATCH` — whose seam carries the parsed result — settles it the same
     * way round. Measured as a hand probe: with the seam raised before the
     * parse instead, this request answers `423` and the whole suite stays
     * green without this case.
     */
    public function testAnswersAMalformedBodyOnAHeldPathTheWayItAnswersItAnywhere(): void
    {
        $writer = new RecordingAclWriter();
        $request = new Request(
            'ACL',
            '/container',
            headers: new Headers(),
            body: new Body('this is no XML at all'),
        );

        $response = $this->handle($request, $this->holding($this->held()), $writer);

        self::assertSame(400, $response->status());
        self::assertSame([], $writer->written);
    }

    /**
     * **RFC 4918 §8.1: the authorisation error comes first** — that memo's
     * §8.1, not this one's, which is the `ACL` method. "Servers MUST return
     * authorization errors in preference to other errors. This avoids leaking
     * information about protected resources (e.g., a client that finds that a
     * hidden resource exists by seeing a 423 Locked response to an anonymous
     * request to the resource)" — the example is this seam exactly. The new
     * seam is
     * raised inside the method, and `Plugin\Acl` asks for `DAV:write-acl` at
     * `BeforeMethod` with `BEFORE_EVERY_OTHER_GUARD`, so a client that may not
     * write the list hears `403` whether or not somebody holds the path —
     * which is what keeps a `423` from saying that a protected resource is
     * there. Green when it was written: the order is structural, and this is
     * what would catch anybody moving the seam in front of the guard.
     */
    public function testRefusesWhoeverMayNotWriteTheListBeforeSayingItIsHeld(): void
    {
        $writer = new RecordingAclWriter();
        $response = $this->handle(
            $this->asking(),
            $this->holding($this->held()),
            $writer,
            granted: [],
        );

        self::assertSame(403, $response->status());
        self::assertSame([], $writer->written);
    }

    /**
     * **The seam asked directly**, which is what `public` is for and what
     * every other listener of `Plugin\Locks` is held to
     * (`LockEnforcementTest::testEverySeamRefusesAHeldPathWhenAskedDirectly()`,
     * for the reason given there: a listener reached only through the emitter
     * is one Xdebug collects no branch data for). R-ARC-04 counts an extension
     * point as part of the compatibility promise, so a deployment may wire the
     * listener itself rather than through `register()`. **Measured as a
     * mutant**: with the method `protected` instead, nothing in the suite
     * noticed.
     */
    public function testRefusesAHeldPathWhenTheSeamIsAskedDirectly(): void
    {
        $plugin = new Locks(
            new Server(new Tree(new MemoryCollection(''))),
            $this->holding($this->held()),
            3600,
            static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW),
        );

        $this->expectException(Locked::class);

        $plugin->refuseAnAclRequestOnAHeldPath(new AccessControlChanging('container'));
    }

    private function asking(?Headers $headers = null, string $target = '/container'): Request
    {
        return new Request('ACL', $target, headers: $headers ?? new Headers(), body: new Body(self::BODY));
    }

    private function submitting(string $token): Headers
    {
        return new Headers(['If' => sprintf('(<%s>)', $token)]);
    }

    private function held(
        string $root = 'container',
        LockScope $scope = LockScope::Exclusive,
        bool $deep = false,
        ?string $until = '2026-09-21 13:00:00',
    ): LockInfo {
        return new LockInfo(
            $root,
            self::TOKEN,
            $scope,
            $deep,
            null,
            $until === null ? null : new DateTimeImmutable($until),
        );
    }

    private function holding(LockInfo $lock): MemoryLockBackend
    {
        $backend = new MemoryLockBackend();

        $backend->set($lock);

        return $backend;
    }

    /**
     * @param list<string> $granted What `fielding` holds on both paths
     */
    private function handle(
        Request $request,
        MemoryLockBackend $locks,
        RecordingAclWriter $writer,
        array $granted = ['{DAV:}all'],
    ): Response {
        $root = new MemoryCollection('');
        $container = new MemoryCollection('container');

        $container->add(new MemoryFile('index.html', 'nothing'));
        $root->add($container);
        $root->add(new PrincipalCollection('principals', new MemoryPrincipalBackend(
            new PrincipalInfo('fielding', 'Roy Fielding'),
        )));

        $server = new Server(new Tree($root));
        $propFind = new PropFind($server);
        $options = new Options($server);

        $server->onMethod('PROPFIND', $propFind(...));
        $server->onMethod('OPTIONS', $options(...));
        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/fielding'),
        );

        (new Locks($server, $locks, 3600, static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW)))
            ->register();

        (new Acl(
            $server,
            new ArrayPrivilegeResolver(
                [self::FIELDING => [
                    'container' => $granted,
                    'container/index.html' => $granted,
                ]],
                Privilege::standard(),
            ),
            null,
            false,
            null,
            $writer,
        ))->register(new Report($server));

        return $server->handle($request);
    }
}
