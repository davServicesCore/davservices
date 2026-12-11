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

use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryExtendedCollection;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-PROP-01 and R-DAV-08.
 *
 * **RFC 4918 §4.1 does not care which method carried the value.** "A live
 * property has its syntax and semantics enforced by the server. Live
 * properties include cases where [...] b) the value of the property is
 * maintained by the client, but the server performs syntax checking on
 * submitted values. All instances of a given live property MUST comply with
 * the definition associated with that property name." A `PROPPATCH` is held
 * to that since #210 and #211; an extended `MKCOL` carries the same `DAV:set`
 * and was held to nothing. Measured on `bbac2ec` against a store that
 * implements `Dav\IExtendedCollection`: `yesterday`, a thirteenth month, an
 * element where `DAV:displayname` wants text, `en GB` and `de_DE` were each
 * answered `201`, and each was handed to the store as it came.
 *
 * **What the answer is, RFC 5689 decides, not this library's habits.** §3
 * says a failure to set a property is a failure of the whole request —
 * "Failure to set a property value on the collection MUST result in a failure
 * of the overall MKCOL request -- i.e., the collection is not created" — and
 * the response "MUST be an XML document containing a single
 * DAV:mkcol-response XML element, which MUST contain DAV:propstat XML
 * elements with the status of each property". §3.5's own unsuccessful example
 * answers `403` and reports the property that failed beside the one that only
 * depended on it. The property's own status is §9.2.1's `409` — "The client
 * has provided a value whose semantics are not appropriate for the property"
 * — which is the same answer the same name gets from a `PROPPATCH`, because
 * §4.1 asks for compliance with the definition, not with a method.
 *
 * **It is judged before the store is asked**, which is where `424` comes
 * from: §3 wants the whole request undone if anything fails, and the only way
 * to promise an undo is to have touched nothing. A kind the store cannot make
 * is therefore not weighed against a value no server may take — the value is
 * answered, and `DAV:resourcetype` is reported as having failed for its sake.
 *
 * @see \DavServices\Tests\Unit\Dav\Property\AValueTheDefinitionDoesNotAllowTest
 *      for the three definitions themselves, and
 *      {@see \DavServices\Tests\Unit\CalDav\Method\AValueTheMkCalendarNeverCheckedTest}
 *      for the same sentence under `MKCALENDAR`, which answers in another
 *      shape because RFC 4791 §5.3.1.1 names one.
 */
#[CoversClass(MkCol::class)]
final class AValueTheMkColNeverCheckedTest extends TestCase
{
    /**
     * Values RFC 3339 §5.6, §15.2 and RFC 5646 §2.1 each refuse, one per
     * definition and one past each definition's edge.
     *
     * @return iterable<string, array{string}>
     */
    public static function valuesNoDefinitionAllows(): iterable
    {
        yield 'a creation date that is a word' => ['<D:creationdate>yesterday</D:creationdate>'];
        yield 'a creation date in a thirteenth month' => ['<D:creationdate>1990-13-01T00:00:00Z</D:creationdate>'];
        yield 'a creation date without its offset' => ['<D:creationdate>1990-01-01T00:00:00</D:creationdate>'];
        yield 'a display name that is an element' => ['<D:displayname><D:collection/></D:displayname>'];
        yield 'a language tag with a space in it' => ['<D:getcontentlanguage>en GB</D:getcontentlanguage>'];
        yield 'a language tag joined with an underscore' => ['<D:getcontentlanguage>de_DE</D:getcontentlanguage>'];
        yield 'a language tag of nine letters' => ['<D:getcontentlanguage>abcdefghi</D:getcontentlanguage>'];
    }

    /**
     * Values the same three definitions do allow, because a guard that
     * refuses everything is no guard.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function valuesTheDefinitionsAllow(): iterable
    {
        yield 'a creation date in RFC 3339 §5.6' => [
            '<D:creationdate>1990-01-01T00:00:00Z</D:creationdate>',
            '{DAV:}creationdate',
            '1990-01-01T00:00:00Z',
        ];

        yield 'any text at all, which §15.2 asks for' => [
            '<D:displayname>Work, and a comma</D:displayname>',
            '{DAV:}displayname',
            'Work, and a comma',
        ];

        yield 'a language tag RFC 5646 §2.1 calls well-formed' => [
            '<D:getcontentlanguage>en-GB</D:getcontentlanguage>',
            '{DAV:}getcontentlanguage',
            'en-GB',
        ];
    }

    /**
     * **§4.1's MUST, reached through the other method that carries a
     * `DAV:set`.** Each of these was answered `201` before this chunk.
     */
    #[DataProvider('valuesNoDefinitionAllows')]
    public function testAValueNoDefinitionAllowsIsRefused(string $property): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $root = $this->treeWith($store);
        $response = $this->mkCol($root, $this->bodySetting($property));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('HTTP/1.1 409 Conflict', (string) $response->body());
        self::assertSame([], $store->propertiesAsked);
    }

    /**
     * **§3: "the collection is not created."** A client told `201` would go on
     * believing it has a calendar, and the next request would find nothing.
     */
    #[DataProvider('valuesNoDefinitionAllows')]
    public function testNothingIsCreated(string $property): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $root = $this->treeWith($store);
        $server = $this->serverFor($root);

        $server->handle($this->request($this->bodySetting($property)));

        self::assertFalse($server->tree()->exists('calendars/work'));
        self::assertSame([], $store->resourceTypesAsked);
    }

    /**
     * **§3's response sentence**: a `DAV:mkcol-response` with the status of
     * each property, and the property named rather than its value repeated.
     */
    public function testTheAnswerNamesThePropertyInAMkColResponse(): void
    {
        $root = $this->treeWith(new MemoryExtendedCollection('calendars'));
        $response = $this->mkCol($root, $this->bodySetting('<D:creationdate>yesterday</D:creationdate>'));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:mkcol-response', $body);
        self::assertStringContainsString('<d:creationdate/>', $body);
        self::assertStringNotContainsString('yesterday', $body);
        self::assertStringContainsString('application/xml', (string) $response->headers()->first('Content-Type'));
    }

    /**
     * **§9.2's atomicity, as §3 borrows it**: "If any one instruction fails to
     * execute successfully, all instructions MUST fail." The kind asked for is
     * not refused on its own account, so it is the `424` of §3.5's example.
     */
    public function testTheKindAskedForIsAFailedDependency(): void
    {
        $root = $this->treeWith(new MemoryExtendedCollection('calendars'));
        $response = $this->mkCol($root, $this->bodySetting('<D:creationdate>yesterday</D:creationdate>'));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:resourcetype/>', $body);
        self::assertStringContainsString('HTTP/1.1 424 Failed Dependency', $body);
    }

    /**
     * **No precondition is named for it**, because none exists: RFC 4918 §16
     * defines seven conditions and RFC 5689 §3.3 adds `DAV:valid-resourcetype`,
     * and not one of the eight is about a value a definition forbids. A
     * `DAV:error` invented here would send a client looking it up.
     */
    public function testNoConditionElementIsGiven(): void
    {
        $root = $this->treeWith(new MemoryExtendedCollection('calendars'));
        $response = $this->mkCol($root, $this->bodySetting('<D:getcontentlanguage>en GB</D:getcontentlanguage>'));

        self::assertSame(403, $response->status(), 'An answer that took the value proves nothing here.');
        self::assertStringNotContainsString('<d:error', (string) $response->body());
        self::assertStringNotContainsString('valid-resourcetype', (string) $response->body());
    }

    /**
     * Two names wrong is two names refused: each failed on its own account,
     * and neither is the other's dependency.
     */
    public function testEveryValueThatIsWrongIsRefusedOnItsOwnAccount(): void
    {
        $root = $this->treeWith(new MemoryExtendedCollection('calendars'));
        $response = $this->mkCol($root, $this->bodySetting(
            '<D:creationdate>yesterday</D:creationdate><D:getcontentlanguage>en GB</D:getcontentlanguage>',
        ));
        $body = (string) $response->body();

        self::assertStringContainsString('<d:creationdate/>', $body);
        self::assertStringContainsString('<d:getcontentlanguage/>', $body);
        self::assertSame(1, substr_count($body, 'HTTP/1.1 409 Conflict'), 'Both belong in one propstat.');
    }

    /**
     * **The value is judged before the store is asked**, so a kind this
     * collection could never make is not what the client hears about: §3 asks
     * for an undo of everything on any failure, and nothing was begun.
     */
    public function testAValueIsAnsweredBeforeTheStoreCouldRefuseTheKind(): void
    {
        $root = (new MemoryCollection(''))->add(new MemoryCollection('calendars'));
        $response = $this->mkCol($root, $this->bodySetting('<D:creationdate>yesterday</D:creationdate>'));
        $body = (string) $response->body();

        self::assertSame(403, $response->status());
        self::assertStringContainsString('HTTP/1.1 409 Conflict', $body);
        self::assertStringNotContainsString('valid-resourcetype', $body);
    }

    /**
     * **And to every refusal belongs a "not".** A value each definition allows
     * reaches the store as it came, because §4.1's clause (b) leaves the value
     * to the client.
     */
    #[DataProvider('valuesTheDefinitionsAllow')]
    public function testAValueTheDefinitionsAllowReachesTheStore(string $property, string $name, string $text): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $root = $this->treeWith($store);
        $server = $this->serverFor($root);
        $response = $server->handle($this->request($this->bodySetting($property)));

        $stored = $store->propertiesAsked[$name] ?? null;

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
        self::assertInstanceOf(Element::class, $stored);
        self::assertSame($text, $stored->text());
    }

    /**
     * **A name no definition here covers is not this server's to judge.**
     * §4.1 puts the duty on "a given live property", and a dead property has
     * no definition the server enforces — it is kept as it was sent.
     */
    public function testANameOfTheClientsOwnIsLeftAlone(): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $root = $this->treeWith($store);
        $server = $this->serverFor($root);
        $response = $server->handle($this->request($this->bodySetting(
            '<E:colour xmlns:E="http://example.com/ns/">a word no definition reads</E:colour>',
        )));

        $stored = $store->propertiesAsked['{http://example.com/ns/}colour'] ?? null;

        self::assertSame(201, $response->status());
        self::assertInstanceOf(Element::class, $stored);
        self::assertSame('a word no definition reads', $stored->text());
    }

    /**
     * A plain `MKCOL` sets nothing, so there is nothing to check and no new
     * way for it to fail.
     */
    public function testAPlainRequestIsUntouched(): void
    {
        $root = $this->treeWith(new MemoryExtendedCollection('calendars'));
        $server = $this->serverFor($root);
        $response = $server->handle(new Request('MKCOL', '/calendars/work'));

        self::assertSame(201, $response->status());
        self::assertTrue($server->tree()->exists('calendars/work'));
    }

    /** A tree whose `calendars` collection can make members of another kind. */
    private function treeWith(MemoryCollection $store): MemoryCollection
    {
        return (new MemoryCollection(''))->add($store);
    }

    private function serverFor(MemoryCollection $root): Server
    {
        $server = new Server(new Tree($root));

        $server->onMethod('MKCOL', (new MkCol($server))(...));

        return $server;
    }

    private function mkCol(MemoryCollection $root, Body $body): Response
    {
        return $this->serverFor($root)->handle($this->request($body));
    }

    private function request(Body $body): Request
    {
        return new Request('MKCOL', '/calendars/work', body: $body);
    }

    /**
     * What a client sends that wants a calendar with properties on it: the
     * kind first, as RFC 5689 §3.4's example writes it, and the properties
     * after.
     */
    private function bodySetting(string $properties): Body
    {
        return new Body(trim('
            <D:mkcol xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
                <D:set>
                    <D:prop>
                        <D:resourcetype><D:collection/><C:calendar/></D:resourcetype>
                        ' . $properties . '
                    </D:prop>
                </D:set>
            </D:mkcol>
        '));
    }
}
