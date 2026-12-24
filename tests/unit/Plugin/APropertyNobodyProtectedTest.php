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

use DavServices\Acl\PrincipalCollection;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\DeadProperties;
use DavServices\Plugin\Principals;
use DavServices\Tests\Unit\Backend\MemoryPrincipalBackend;
use DavServices\Tests\Unit\Backend\MemoryPropertyStorage;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 5397 §3 and RFC 4918 §8.3 and §15.
 *
 * **A property this server computes, and anybody could write.** RFC 5397 §3
 * says of `DAV:current-user-principal`:
 *
 * > Protected: This property is computed on a per-request basis, and
 * > therefore is protected.
 *
 * Nothing held that, and what follows was measured rather than assumed. A
 * `PROPPATCH` setting the property was answered `207` with `200 OK`, so the
 * client was told its write had been taken; the node kept an `Xml\Element`
 * under the name; and the next `PROPFIND` handed back `DAV:unauthenticated`
 * all the same, because {@see Principals} answers the property before any
 * store or node is asked. **The forged value was read by nobody and believed
 * by everybody**, which is the sentence the sibling refusal in that plugin was
 * already written under.
 *
 * 📌 It is the **node** that kept it, not the dead-property store:
 * {@see \DavServices\Plugin\DeadProperties::keep()} steps aside for a node
 * that keeps its own (`$event->node() instanceof IProperties`). So a server
 * without that plugin at all has the same hole, which is why the refusal
 * belongs to the plugin that computes the answer rather than to a store.
 *
 * RFC 4918 §15 is what settles what a client is owed instead: "A protected
 * property is one that cannot be changed with a PROPPATCH request." RFC 3744
 * §5.1.2 shows the marshalling for a property of that kind — a `207` whose
 * `propstat` for the name carries `403` and
 * `DAV:cannot-modify-protected-property`.
 *
 * **The refusal is the method's and not the instruction's**, so a `DAV:remove`
 * is refused on the same footing as a `DAV:set`: §15's sentence names the
 * request and not what it asks for, and a guard that read only writes would
 * let a client empty the property instead.
 *
 * ## And the two MUSTs about the value itself
 *
 * §3: "That URL MUST be one of the URLs in the DAV:principal-URL or
 * DAV:alternate-URI-set properties defined on the principal resource and MUST
 * be an http(s) scheme URL." The first half is kept by construction — the
 * value and `DAV:principal-URL` are both the server's own href for the same
 * path, so they are the same URL or the application named a principal that is
 * not there.
 *
 * 📌 **The second half is kept by a relative reference, and that is not a
 * shortfall.** This server answers `/principals/alice`, an absolute path, and
 * RFC 4918 §8.3 — whose element `DAV:href` is, which §2 of this memo says in
 * as many words ("Some of the declarations refer to XML elements defined by
 * WebDAV [RFC4918]") — gives the sender exactly that choice: "The sender has a
 * choice between two approaches: using a relative reference, which is resolved
 * against the Request-URI, or a full URI." A reference resolved against a
 * request that arrived over http or https **is** an http(s) scheme URL, by
 * RFC 3986 §5. What §3's half-sentence rules out is the other kind of URL a
 * principal has: §1 says this specification "only allows for a single http(s)
 * URL in the DAV:current-user-principal property", and `DAV:alternate-URI-set`
 * is where a `mailto:` one lives (RFC 3744 §4.1). So the rule picks which of a
 * principal's URLs goes in, not how it is written down.
 */
#[CoversClass(Principals::class)]
final class APropertyNobodyProtectedTest extends TestCase
{
    private const FORGED = '<D:href>/principals/mallory</D:href>';

    /**
     * RFC 5397 §3's "Protected", kept where the property is computed.
     */
    public function testRefusesAWriteToTheIdentityItComputes(): void
    {
        $body = (string) $this->change(sprintf(
            '<D:set><D:prop><D:current-user-principal>%s</D:current-user-principal></D:prop></D:set>',
            self::FORGED,
        ))->body();

        self::assertSame(403, self::statusOf($body));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
    }

    /**
     * **And refuses an attempt to take it away**, because RFC 4918 §15 makes
     * the protection a property of the method rather than of the instruction:
     * "A protected property is one that cannot be changed with a PROPPATCH
     * request."
     */
    public function testRefusesAnAttemptToTakeItAway(): void
    {
        $body = (string) $this->change(
            '<D:remove><D:prop><D:current-user-principal/></D:prop></D:remove>',
        )->body();

        self::assertSame(403, self::statusOf($body));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
    }

    /**
     * **Nothing a forged write sent is ever read back**, which is the whole
     * point of refusing it: the store is where such a value would have been
     * kept, and the plugin answers before the store is asked, so a client
     * whose write was taken would have been told it was somebody and then
     * handed `DAV:unauthenticated` on the next request.
     */
    public function testNothingAForgedWriteSentIsEverKept(): void
    {
        $work = new MemoryFile('work.ics', 'BEGIN:VCALENDAR');
        $server = $this->server(new MemoryPropertyStorage(), work: $work);

        $server->handle($this->propPatch(sprintf(
            '<D:set><D:prop><D:current-user-principal>%s</D:current-user-principal></D:prop></D:set>',
            self::FORGED,
        )));

        self::assertSame([], $work->propertyNames());

        $body = (string) $server->handle($this->propFind('current-user-principal'))->body();

        self::assertStringContainsString(
            '<d:current-user-principal><d:unauthenticated/></d:current-user-principal>',
            $body,
        );
        self::assertStringNotContainsString('mallory', $body);
    }

    /**
     * **And the refusal wins over a store that had already claimed the
     * name.** `DeadProperties` steps aside only for a node that keeps its own
     * properties; on anything else it reaches
     * {@see \DavServices\Dav\PropPatchResult::willWrite()} first, and a name
     * with a writer against it is no longer **open**. So this guard reads
     * every mutation rather than the open ones — reading the open ones would
     * have let the forged value through to the store on exactly the resources
     * where there is a store to let it through to.
     */
    public function testRefusesItEvenWhereAStoreHadAlreadyClaimedTheName(): void
    {
        $storage = new MemoryPropertyStorage();
        $server = $this->server($storage);

        $body = (string) $server->handle(new Request(
            'PROPPATCH',
            '/calendars',
            body: new Body(sprintf(
                '<D:propertyupdate xmlns:D="DAV:"><D:set><D:prop>'
                . '<D:current-user-principal>%s</D:current-user-principal>'
                . '</D:prop></D:set></D:propertyupdate>',
                self::FORGED,
            )),
        ))->body();

        self::assertSame(403, self::statusOf($body));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
        self::assertSame([], $storage->propertyNames('calendars'));
    }

    /**
     * **And a property that is none of its own is written as before.** A guard
     * that refused everything would be no guard at all.
     */
    public function testAPropertyThatIsNoneOfItsIsWrittenAsBefore(): void
    {
        $body = (string) $this->change(
            '<D:set><D:prop><X:note xmlns:X="http://example.com/ns">mine</X:note></D:prop></D:set>',
        )->body();

        self::assertSame(200, self::statusOf($body));
        self::assertStringNotContainsString('cannot-modify-protected-property', $body);
    }

    /**
     * §3's first MUST about the value: the URL "MUST be one of the URLs in the
     * DAV:principal-URL or DAV:alternate-URI-set properties defined on the
     * principal resource". Both are the server's own href for the same path,
     * so the two agree wherever the application named a principal that is
     * really there.
     */
    public function testTheIdentityIsThePrincipalsOwnUrl(): void
    {
        $server = $this->server(new MemoryPropertyStorage(), static fn (): string => 'principals/alice');

        $here = (string) $server->handle($this->propFind('current-user-principal'))->body();
        $there = (string) $server->handle(
            $this->propFind('principal-URL', '/principals/alice'),
        )->body();

        self::assertStringContainsString(
            '<d:current-user-principal><d:href>/principals/alice</d:href></d:current-user-principal>',
            $here,
        );
        self::assertStringContainsString(
            '<d:principal-URL><d:href>/principals/alice</d:href></d:principal-URL>',
            $there,
        );
    }

    /**
     * §3's second MUST, kept the way RFC 4918 §8.3 allows it to be: an
     * absolute path, resolved against the request — and **the same format as
     * every other href in the answer**, which is that section's own MUST ("A
     * server MUST ensure that every 'href' value within a Multi-Status
     * response uses the same format").
     */
    public function testTheUrlIsWrittenInTheOneFormatTheAnswerUses(): void
    {
        $server = $this->server(new MemoryPropertyStorage(), static fn (): string => 'principals/alice');

        $body = (string) $server->handle(
            $this->propFind('current-user-principal', '/work.ics', 'principal-collection-set'),
        )->body();

        self::assertStringContainsString('<d:href>/principals/alice</d:href>', $body);
        self::assertStringContainsString('<d:href>/principals</d:href>', $body);
        self::assertStringNotContainsString('http://', $body);
        self::assertStringNotContainsString('https://', $body);
    }

    /**
     * The status of the one `propstat` the answer carries.
     */
    private static function statusOf(string $body): int
    {
        preg_match('~<d:status>HTTP/1\.1 (\d+)~', $body, $found);

        return (int) ($found[1] ?? 0);
    }

    /**
     * One `PROPPATCH`, against a server that could keep what it is sent.
     */
    private function change(string $instructions): Response
    {
        return $this->server(new MemoryPropertyStorage())->handle($this->propPatch($instructions));
    }

    private function propPatch(string $instructions): Request
    {
        return new Request(
            'PROPPATCH',
            '/work.ics',
            body: new Body(sprintf('<D:propertyupdate xmlns:D="DAV:">%s</D:propertyupdate>', $instructions)),
        );
    }

    /**
     * One `PROPFIND`, naming one property or several.
     */
    private function propFind(string $property, string $target = '/work.ics', string ...$more): Request
    {
        $named = '';

        foreach ([$property, ...$more] as $name) {
            $named .= sprintf('<D:%s/>', $name);
        }

        return new Request(
            'PROPFIND',
            $target,
            headers: new Headers(['Depth' => '0']),
            body: new Body(sprintf('<D:propfind xmlns:D="DAV:"><D:prop>%s</D:prop></D:propfind>', $named)),
        );
    }

    /**
     * A server that answers the principal properties **and** keeps dead ones,
     * because a refusal only means something where the value would otherwise
     * have been kept.
     */
    private function server(
        MemoryPropertyStorage $storage,
        ?callable $whoIsThere = null,
        ?MemoryFile $work = null,
    ): Server {
        $root = new MemoryCollection('');

        $root->add($work ?? new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));

        // A collection keeps no properties of its own, so a `PROPPATCH` here
        // reaches the dead-property store rather than the node.
        $root->add(new MemoryCollection('calendars'));
        $root->add(new PrincipalCollection('principals', new MemoryPrincipalBackend(
            new PrincipalInfo('alice', 'Alice Ashton', ['mailto:alice@example.test']),
        )));

        $server = new Server(new Tree($root));

        (new DeadProperties($storage))->registerOn($server->events());
        (new Principals($server, 'principals', $whoIsThere))->register();

        $server->onMethod('PROPFIND', (new PropFind($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));

        return $server;
    }
}
