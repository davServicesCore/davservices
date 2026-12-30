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

use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryExtendedCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-DAV-08 and R-PROP-01.
 *
 * **`MKCOL` makes collections, and a collection says so.** RFC 4918 §14.3
 * gives `DAV:collection` one sentence and makes it a MUST on the server's
 * side of the wire: "The DAV:resourcetype property of a collection resource
 * MUST contain this element." §9.3 says what the method makes — "MKCOL
 * creates a new collection resource at the location specified by the
 * Request-URI" — and bounds what a body may do with it: "The precise
 * behavior of a MKCOL request when the body is present is undefined, but
 * limited to creating collections, members of a collection, bodies of
 * members, and properties on the collections or members."
 *
 * RFC 5689 §3 writes the same duty on the request that carries the kind: the
 * `DAV:resourcetype` element "MUST specify the expected resource type elements
 * for the new resource, which MUST include the DAV:collection element that
 * needs to be present for any WebDAV collection."
 *
 * **Measured on `1f486d6` against a store that implements
 * `Dav\IExtendedCollection`**: `<D:resourcetype><C:calendar/></D:resourcetype>`
 * was answered `201` and the store was asked for
 * `[{urn:ietf:params:xml:ns:caldav}calendar]`, and an empty
 * `<D:resourcetype/>` was answered `201` with the store asked for `[]`. Either
 * way a resource was made at a collection's URL that §15.9 reads as the
 * opposite of one: "If the element contains no recognized child elements, it
 * should be treated as a non-collection resource."
 *
 * **The answer is RFC 5689's own.** §3.3 adds the precondition for exactly
 * this: "Name: valid-resourcetype [...] Use with: Typically 403 (Forbidden)
 * [...] The server MUST support the specified resourcetype value for the
 * specified collection." §3 makes the failure the whole request's — "Failure
 * to set a property value on the collection MUST result in a failure of the
 * overall MKCOL request -- i.e., the collection is not created" — and asks
 * for "a single DAV:mkcol-response XML element, which MUST contain
 * DAV:propstat XML elements with the status of each property". §3.5's own
 * unsuccessful example is that answer with that condition in it.
 *
 * **And it is answered in document order**, which §3 asks for in so many
 * words: "servers MUST process any DAV:set instructions in document order (an
 * exception to the normal rule that ordering is irrelevant)". §3.4's and
 * §3.5's examples both write `DAV:resourcetype` first, so a kind that can be
 * no collection is answered before a value no definition allows, and the
 * values are the `424` of §3.5's second propstat.
 *
 * @see \DavServices\Tests\Unit\Dav\Method\AValueTheMkColNeverCheckedTest for
 *      the values themselves, which this test's order is measured against
 */
#[CoversClass(MkCol::class)]
final class ACollectionNobodyNamedTest extends TestCase
{
    /**
     * Kinds that name no `DAV:collection`, one per way of getting there.
     *
     * @return iterable<string, array{string}>
     */
    public static function kindsThatAreNoCollection(): iterable
    {
        yield 'a calendar that is no collection' => ['<D:resourcetype><C:calendar/></D:resourcetype>'];
        yield 'an empty resource type' => ['<D:resourcetype/>'];
        yield 'an address book that is no collection' => ['<D:resourcetype><C:addressbook/></D:resourcetype>'];
        yield 'a collection of somebody else\'s namespace' => [
            '<D:resourcetype><E:collection xmlns:E="http://example.com/ns/"/></D:resourcetype>',
        ];
    }

    /**
     * Kinds that do name it, because a guard that refuses every kind would
     * leave `MKCOL` with nothing to make.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function kindsThatAreOne(): iterable
    {
        yield 'a plain collection, written out' => [
            '<D:resourcetype><D:collection/></D:resourcetype>',
            ['{DAV:}collection'],
        ];

        yield 'a calendar, as RFC 4791 §4.2 reports one' => [
            '<D:resourcetype><D:collection/><C:calendar/></D:resourcetype>',
            ['{DAV:}collection', '{urn:ietf:params:xml:ns:caldav}calendar'],
        ];

        yield 'the kind named after the collection' => [
            '<D:resourcetype><C:calendar/><D:collection/></D:resourcetype>',
            ['{urn:ietf:params:xml:ns:caldav}calendar', '{DAV:}collection'],
        ];

        yield 'a collection with a name no server here knows' => [
            '<D:resourcetype><D:collection/><E:search-results xmlns:E="http://example.com/ns/"/></D:resourcetype>',
            ['{DAV:}collection', '{http://example.com/ns/}search-results'],
        ];
    }

    /**
     * **§14.3's MUST, asked of the request that carries the kind.** Each of
     * these was answered `201` before this chunk.
     */
    #[DataProvider('kindsThatAreNoCollection')]
    public function testAKindThatIsNoCollectionIsRefused(string $kind): void
    {
        $response = $this->mkCol($this->bodyAsking($kind));

        self::assertSame(403, $response->status());
    }

    /**
     * **§3: "the collection is not created."** A client told `201` would go on
     * believing there is something at that URL.
     */
    #[DataProvider('kindsThatAreNoCollection')]
    public function testNothingIsCreated(string $kind): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $server = $this->serverFor($store);

        $server->handle($this->request($this->bodyAsking($kind)));

        self::assertFalse($server->tree()->exists('calendars/work'));
        self::assertSame([], $store->resourceTypesAsked);
        self::assertSame([], $store->propertiesAsked);
    }

    /**
     * **§3.3's precondition, in §3.5's shape**: the `DAV:mkcol-response` names
     * the property that failed and the condition it broke.
     */
    public function testTheAnswerNamesTheConditionInAMkColResponse(): void
    {
        $response = $this->mkCol($this->bodyAsking('<D:resourcetype><C:calendar/></D:resourcetype>'));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:mkcol-response', $body);
        self::assertStringContainsString('<d:resourcetype/>', $body);
        self::assertStringContainsString('valid-resourcetype', $body);
        self::assertStringContainsString('HTTP/1.1 403 Forbidden', $body);
        self::assertStringContainsString('application/xml', (string) $response->headers()->first('Content-Type'));
    }

    /**
     * **§9.2's atomicity, as §3 borrows it**: everything else in the body
     * failed for the kind's sake, and `424` says so rather than sending a
     * client hunting for a second fault.
     */
    public function testEveryOtherPropertyIsAFailedDependency(): void
    {
        $response = $this->mkCol($this->bodyAsking(
            '<D:resourcetype><C:calendar/></D:resourcetype><D:displayname>Work</D:displayname>',
        ));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:displayname/>', $body);
        self::assertStringContainsString('HTTP/1.1 424 Failed Dependency', $body);
    }

    /**
     * **Document order, which §3 makes an exception for.** A body whose kind
     * can be no collection and whose value no definition allows is answered
     * on the kind, because §3.4's and §3.5's examples write the kind first.
     */
    public function testTheKindIsAnsweredBeforeAValueNoDefinitionAllows(): void
    {
        $response = $this->mkCol($this->bodyAsking(
            '<D:resourcetype><C:calendar/></D:resourcetype><D:creationdate>yesterday</D:creationdate>',
        ));
        $body = (string) $response->body();

        self::assertStringContainsString('valid-resourcetype', $body);
        self::assertStringNotContainsString('HTTP/1.1 409 Conflict', $body);
    }

    /**
     * **RFC 4918 §8.1 still comes first**: "Servers MUST return authorization
     * errors in preference to other errors." Whoever may not bind here hears
     * the seam's refusal, and learns nothing about the body they sent.
     */
    public function testWhoeverMayNotBindHearsThatAndNotTheKind(): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $server = $this->serverFor($store);

        $server->events()->on(BeforeBind::class, static function (): never {
            throw new Forbidden('Not here.');
        });

        $response = $server->handle($this->request(
            $this->bodyAsking('<D:resourcetype><C:calendar/></D:resourcetype>'),
        ));

        self::assertSame(403, $response->status());
        self::assertStringNotContainsString('mkcol-response', (string) $response->body());
    }

    /**
     * **And to every refusal belongs a "not".** A kind that names the element
     * reaches the store as it came, in the order the body wrote it: §15.9
     * leaves the rest open — "If the element contains the 'collection' child
     * element plus additional unrecognized elements, it should generally be
     * treated as a collection."
     *
     * @param list<string> $expected
     */
    #[DataProvider('kindsThatAreOne')]
    public function testAKindThatNamesTheElementReachesTheStore(string $kind, array $expected): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $server = $this->serverFor($store);
        $response = $server->handle($this->request($this->bodyAsking(
            $kind . '<D:displayname>Work</D:displayname>',
        )));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
        self::assertSame($expected, $store->resourceTypesAsked);
    }

    /**
     * A body that names no kind at all asks for the plain collection of
     * §9.3, and that is a collection: nothing here may refuse it.
     */
    public function testABodyThatNamesNoKindIsUntouched(): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $server = $this->serverFor($store);
        $response = $server->handle($this->request(
            $this->bodyAsking('<D:displayname>Work</D:displayname>'),
        ));

        self::assertSame(201, $response->status());
        self::assertSame(['{DAV:}collection'], $store->resourceTypesAsked);
    }

    /**
     * And a `MKCOL` with no body at all is the one §9.3 describes: it names
     * no kind because it says nothing.
     */
    public function testAPlainRequestIsUntouched(): void
    {
        $server = $this->serverFor(new MemoryExtendedCollection('calendars'));
        $response = $server->handle(new Request('MKCOL', '/calendars/work'));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    /**
     * A store that cannot make the kind still answers for itself, so the new
     * refusal has not swallowed the one that was there: the kind names
     * `DAV:collection` and the store says no.
     */
    public function testAStoreThatWillNotMakeTheKindStillSaysSo(): void
    {
        $root = (new MemoryCollection(''))->add(new MemoryCollection('calendars'));
        $server = new Server(new Tree($root));

        $server->onMethod('MKCOL', (new MkCol($server))(...));

        $response = $server->handle($this->request($this->bodyAsking(
            '<D:resourcetype><D:collection/><C:calendar/></D:resourcetype>',
        )));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-resourcetype', (string) $response->body());
    }

    private function serverFor(MemoryExtendedCollection $store): Server
    {
        $server = new Server(new Tree((new MemoryCollection(''))->add($store)));

        $server->onMethod('MKCOL', (new MkCol($server))(...));

        return $server;
    }

    private function mkCol(Body $body): Response
    {
        return $this->serverFor(new MemoryExtendedCollection('calendars'))->handle($this->request($body));
    }

    private function request(Body $body): Request
    {
        return new Request('MKCOL', '/calendars/work', body: $body);
    }

    /**
     * What a client sends that asks for a kind, written as §3.4's example
     * writes it.
     */
    private function bodyAsking(string $properties): Body
    {
        return new Body(
            '<D:mkcol xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">'
            . '<D:set><D:prop>' . $properties . '</D:prop></D:set>'
            . '</D:mkcol>',
        );
    }
}
