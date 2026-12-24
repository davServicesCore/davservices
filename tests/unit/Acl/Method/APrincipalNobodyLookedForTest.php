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

namespace DavServices\Tests\Unit\Acl\Method;

use DavServices\Acl\Method\Acl as AclMethod;
use DavServices\Acl\PrincipalCollection;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\APrincipalOfItsOwn;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Acl\RecordingAclWriter;
use DavServices\Tests\Unit\Backend\MemoryPrincipalBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §8.1.1, §4, §5.5.1 and §6.
 *
 * **The `ACL` method took any URL at all and wrote it down.** §8.1.1 names the
 * condition in one sentence:
 *
 * > (DAV:recognized-principal): Every principal URL in the ACL request MUST
 * > identify a principal resource.
 *
 * Measured on 24.12.2026 against `4cc86f2`, with `/principals` holding real
 * principals and `/container` the resource being changed:
 *
 * | the href asked with | answered |
 * |---|---|
 * | `/principals/esedlar`, a principal | `200`, written |
 * | `/principals/nobody`, nothing there | `200`, **written** |
 * | `/container`, a collection | `200`, **written** |
 * | `/container/index.html`, a file | `200`, **written** |
 * | `/`, the root | `200`, **written** |
 * | `<D:href></D:href>`, empty | `200`, **written as `/`** |
 * | `http://other.example.com/principals/esedlar` | `404`, no body |
 *
 * Six ways to name no principal and have it stored, and the one refusal that
 * did happen was a `404` with no `DAV:error` in it — not the `403` with the
 * element that §8.1.1 requires.
 *
 * ## What makes a resource a principal, and who says so
 *
 * §4 decides it, and it decides it about what the resource **reports** rather
 * than about what it is: "Principals are manifested to clients as a WebDAV
 * resource, identified by a URL. … Additionally, a principal MUST report the
 * DAV:principal XML element in the value of the DAV:resourcetype property."
 *
 * 📌 **So the test is the resource type and not the class.** Asking whether a
 * node is this library's own `Acl\Principal` would refuse every principal a
 * deployment brings along, and §4 gives no warrant for that — it names a
 * property every principal reports, which is a question any node can be
 * asked. {@see \DavServices\Tests\Unit\Acl\APrincipalOfItsOwn} is in the
 * suite to hold that open.
 *
 * ## Which refusal, for which href
 *
 * 📌 **A URL on another server is `DAV:allowed-principal`, not
 * `DAV:recognized-principal`.** The wording decides it. `DAV:recognized-
 * principal` asks whether the URL "identify a principal resource" — and a URL
 * on another server may very well identify one there; §4 has a principal
 * "identified by a URL" and says nothing about whose server it is on. This
 * server simply cannot look, so it cannot assert that condition is broken.
 * What it can assert is the other one: "The principals specified in the ACEs
 * submitted in the ACL request MUST be allowed as principals for the
 * resource" — a principal this server has no way to hold is not one it
 * allows. §6 confirms that this is the shape such a refusal takes, and that
 * it cannot be declared in advance: "Note that the client can still get
 * errors from a UNIX server in spite of obeying the <acl-restrictions>,
 * including <D:allowed-principal> (adding an ACE specifying a principal other
 * than the ones in the ACL above)".
 *
 * 📌 **And `403`, not `409`.** RFC 4918 §16 settles which: `403` is for a
 * request that "should not be repeated because it will always fail". A body
 * naming a resource that is not a principal fails every time it is sent; what
 * a client has to do is send a different body, which is not the same as
 * resolving a conflict and resubmitting this one.
 *
 * 📌 **The four names are not looked up at all**, because the condition
 * reaches only "principal URL" and §5.5.1's `DAV:all`, `DAV:authenticated`,
 * `DAV:unauthenticated` and `DAV:self` carry none. `DAV:self` is accepted
 * even on a resource that is no principal, where §5.5.1 has it match nobody
 * ("only if that resource is a principal"): the memo gives no precondition
 * for that, and an entry that matches nobody is not an entry a server is told
 * to refuse.
 *
 * ## What this tells a client about the tree
 *
 * 📌 **The refusal says that a URL is not a principal, and that is a thing a
 * client learns.** §3 lets a deployment hide existence behind `404` and
 * R-ACL-06 makes that configurable, but §8.1.1 requires this error of an
 * implementation, so the memo has already weighed the two. A deployment that
 * must say nothing about its principals refuses at the write seam instead,
 * where `DAV:no-ace-conflict` is the catchall for exactly that.
 */
#[CoversClass(AclMethod::class)]
final class APrincipalNobodyLookedForTest extends TestCase
{
    private const ALICE = '/principals/alice';

    /**
     * Every href that names no principal of this server, and so names no
     * principal resource §4 would recognise.
     *
     * @return iterable<string, array{string}>
     */
    public static function hrefsThatNameNoPrincipal(): iterable
    {
        yield 'nothing is there' => ['/principals/nobody'];

        yield 'a collection' => ['/container'];

        yield 'a file' => ['/container/index.html'];

        yield 'the root' => ['/'];

        yield 'the principal collection itself' => ['/principals'];

        // `<!ELEMENT href (#PCDATA)>` lets the text be empty, and an empty
        // URL identifies nothing at all.
        yield 'empty' => [''];
    }

    /**
     * The four of §5.5.1 that carry no URL, which the condition cannot reach.
     *
     * @return iterable<string, array{string}>
     */
    public static function theFourThatCarryNoUrl(): iterable
    {
        yield 'all' => ['all'];

        yield 'authenticated' => ['authenticated'];

        yield 'unauthenticated' => ['unauthenticated'];

        yield 'self' => ['self'];
    }

    #[DataProvider('hrefsThatNameNoPrincipal')]
    public function testAnHrefThatNamesNoPrincipalIsRefusedWithTheElement(string $href): void
    {
        $answer = $this->ask('<D:href>' . $href . '</D:href>');

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:recognized-principal/>', (string) $answer->body());
    }

    public function testAnHrefOnAnotherServerIsNoPrincipalThisResourceAllows(): void
    {
        $answer = $this->ask('<D:href>http://other.example.com/principals/esedlar</D:href>');

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:allowed-principal/>', (string) $answer->body());
    }

    public function testAPrincipalIsWrittenAsTheHrefTheReadSideReports(): void
    {
        $writer = new RecordingAclWriter();

        $answer = $this->ask('<D:href>/principals/esedlar</D:href>', $writer);

        self::assertSame(200, $answer->status());
        self::assertSame([['/principals/esedlar', ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * §5.5.1 has the current user match an href "only if that user is
     * authenticated as being (or being a member of) the principal identified
     * by the URL", so a group is a principal like any other.
     */
    public function testAGroupIsAPrincipalToo(): void
    {
        $writer = new RecordingAclWriter();

        self::assertSame(200, $this->ask('<D:href>/principals/staff</D:href>', $writer)->status());
        self::assertSame([['/principals/staff', ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * An absolute URL on this server and the path name the same principal,
     * and both are written the way `DAV:acl` reports it.
     */
    public function testAnAbsoluteUrlOnThisServerNamesTheSamePrincipal(): void
    {
        $writer = new RecordingAclWriter();

        self::assertSame(200, $this->ask('<D:href>http://localhost/principals/esedlar</D:href>', $writer)->status());
        self::assertSame([['/principals/esedlar', ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * §4's test is the reported resource type, so a node a deployment wrote
     * itself is a principal if it says it is.
     */
    public function testAPrincipalADeploymentBroughtAlongIsRecognised(): void
    {
        $writer = new RecordingAclWriter();

        self::assertSame(200, $this->ask('<D:href>/outsiders/mallory</D:href>', $writer)->status());
        self::assertSame([['/outsiders/mallory', ['{DAV:}read']]], $writer->asPairs());
    }

    #[DataProvider('theFourThatCarryNoUrl')]
    public function testANameCarriesNoUrlAndIsNotLookedUp(string $name): void
    {
        $writer = new RecordingAclWriter();

        self::assertSame(200, $this->ask('<D:' . $name . '/>', $writer)->status());
        self::assertSame([['{DAV:}' . $name, ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * §8.1.1's `DAV:limited-number-of-aces` in the words it is written in:
     * "ACL-compliant servers MUST support at least one ACE granting
     * privileges to a single principal, and one ACE granting privileges to a
     * group." Both in one request, which is what the sentence asks of a
     * server — a **lower** bound, so a library that imposes no ceiling meets
     * it, and a deployment that wants one reports it from the write seam.
     */
    public function testOneEntryForAPersonAndOneForAGroupAreBothSupported(): void
    {
        $writer = new RecordingAclWriter();

        $answer = $this->askWithEntries(
            '<D:ace><D:principal><D:href>/principals/esedlar</D:href></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>'
            . '<D:ace><D:principal><D:href>/principals/staff</D:href></D:principal>'
            . '<D:grant><D:privilege><D:write/></D:privilege></D:grant></D:ace>',
            $writer,
        );

        self::assertSame(200, $answer->status());
        self::assertSame(
            [['/principals/esedlar', ['{DAV:}read']], ['/principals/staff', ['{DAV:}write']]],
            $writer->asPairs(),
        );
    }

    /**
     * §8.1 has the list updated "to exactly match" the body or the request
     * fail, so one href that names no principal leaves the whole list alone.
     */
    public function testNothingIsWrittenWhenOneHrefNamesNoPrincipal(): void
    {
        $writer = new RecordingAclWriter();

        $this->askWithEntries(
            '<D:ace><D:principal><D:href>/principals/esedlar</D:href></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>'
            . '<D:ace><D:principal><D:href>/principals/nobody</D:href></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
            $writer,
        );

        self::assertSame([], $writer->written);
    }

    private function ask(string $principal, ?RecordingAclWriter $writer = null): Response
    {
        return $this->askWithEntries(
            '<D:ace><D:principal>' . $principal . '</D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
            $writer,
        );
    }

    private function askWithEntries(string $entries, ?RecordingAclWriter $writer = null): Response
    {
        return $this->server($writer ?? new RecordingAclWriter())->handle(new Request(
            'ACL',
            '/container',
            headers: new Headers(['Host' => 'localhost']),
            body: new Body('<?xml version="1.0" encoding="utf-8" ?><D:acl xmlns:D="DAV:">' . $entries . '</D:acl>'),
        ));
    }

    /**
     * A tree with principals of two kinds, a collection to be changed, and
     * `DAV:all` held over it by the asker.
     */
    private function server(RecordingAclWriter $writer): Server
    {
        $root = new MemoryCollection('');
        $container = new MemoryCollection('container');
        $outsiders = new MemoryCollection('outsiders');

        $container->add(new MemoryFile('index.html', 'nothing'));
        $outsiders->add(new APrincipalOfItsOwn('mallory'));
        $root->add($container);
        $root->add($outsiders);
        $root->add(new PrincipalCollection('principals', new MemoryPrincipalBackend(
            new PrincipalInfo('alice', 'Alice Ashton'),
            new PrincipalInfo('esedlar', 'Eric Sedlar'),
            new PrincipalInfo('staff', 'The staff', [], [], ['alice', 'esedlar']),
        )));

        $server = new Server(new Tree($root));
        $propFind = new PropFind($server);
        $options = new Options($server);

        $server->onMethod('PROPFIND', $propFind(...));
        $server->onMethod('OPTIONS', $options(...));
        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/alice'),
        );

        (new Acl(
            $server,
            new ArrayPrivilegeResolver([self::ALICE => ['container' => ['{DAV:}all']]]),
            null,
            false,
            null,
            $writer,
        ))->register(new Report($server));

        return $server;
    }
}
