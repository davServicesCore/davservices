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
use DavServices\Exception\Conflict;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryExtendedCollection;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the refusal a store used to swallow. P3-59.
 *
 * **RFC 5689 §3 makes the report conditional on one thing, and this is that
 * thing**:
 *
 * > The response to an extended MKCOL request MUST be an XML document
 * > containing a single DAV:mkcol-response XML element, which MUST contain
 * > DAV:propstat XML elements with the status of each property when the
 * > request fails due to a failure to set one or more of the properties
 * > specified in the request body.
 *
 * **Measured on 30.12.2026**: a store that is an `Dav\IExtendedCollection` and
 * will not make the kind asked for threw the `Forbidden` its own interface
 * documents, and the client got a bare `403` — no `DAV:mkcol-response`, no
 * `DAV:valid-resourcetype`, no `Content-Type`, no body at all. The same
 * request into a collection that is **not** extended was answered with the
 * whole report. Two stores, two different answers to one question.
 *
 * ## 📌 This overturns a reading the house had written down
 *
 * `MkColTest::testABackendThatRefusesIsAnsweredWithItsOwnStatus` asserted the
 * empty body on purpose, and said why: "It knows why it will not have the
 * collection, and inventing a property-by-property report for a refusal it
 * never broke down that way would be making an answer up."
 *
 * **The memo decides against it, and `MkCol::refuse()`'s own DocBlock had
 * already said so**: "The client is told the same thing either way — the kind
 * is the property that failed — because either way the kind is what it cannot
 * have here." That was a promise about two callers and it was true of only
 * one.
 *
 * The report is not invented, either. §3 says what makes a special collection:
 * "to create a collection of a particular type, the DAV:resourcetype XML
 * element MUST be included in a DAV:set XML element" — so the kind **is** a
 * property of the request body, and a store that will not make it is a server
 * that failed to set that property. §3.3 then names the condition for this
 * exact question — "The server MUST support the specified resourcetype value
 * for the specified collection", used with "Typically 403 (Forbidden)" — and
 * RFC 4918 §16 says where it goes: "the XML element MUST appear inside an
 * 'error' element in the appropriate 'propstat or 'response' element". A bare
 * `403` names none of the several reasons it might have.
 *
 * ## 📌 Which refusal this reads, and which it leaves alone
 *
 * Only `Forbidden`, because that is the one
 * {@see \DavServices\Dav\IExtendedCollection::createExtendedCollection()}
 * documents for this: "@throws Forbidden If the collection will not take one
 * of that kind". A `Conflict` means the name was taken in the meantime and
 * goes out as itself.
 *
 * 📌 **A store that has something else to say says it**, and is believed: a
 * refusal carrying its own condition of RFC 4918 §16 is reported with that
 * condition rather than with `DAV:valid-resourcetype`. The rejected reading is
 * to overwrite it — a store refusing for a reason of its own would then be
 * made to tell the client the one thing that was not the matter.
 */
#[CoversClass(MkCol::class)]
final class ARefusalTheStoreSwallowedTest extends TestCase
{
    /**
     * **The whole report, from a store that threw.** The property that failed,
     * the condition §3.3 defines for it, and the media type §3 asks the
     * document to be sent as.
     */
    public function testAStoreThatRefusesAKindIsAnsweredWithTheReport(): void
    {
        $response = $this->mkColInto((new MemoryExtendedCollection('calendars'))->refuseCreation());
        $body = (string) $response->body();

        self::assertSame(403, $response->status());
        self::assertStringContainsString('<d:mkcol-response', $body);
        self::assertStringContainsString('<d:resourcetype/>', $body);
        self::assertStringContainsString('valid-resourcetype', $body);
        self::assertStringContainsString('HTTP/1.1 403 Forbidden', $body);
        self::assertStringContainsString('application/xml', (string) $response->headers()->first('Content-Type'));
    }

    /**
     * **And the same answer as a store that is no extended collection at all**,
     * which is the promise `MkCol::refuse()` makes of its two callers.
     */
    public function testTheTwoStoresAnswerAlike(): void
    {
        $swallowed = (string) $this->mkColInto((new MemoryExtendedCollection('calendars'))->refuseCreation())->body();
        $reported = (string) $this->mkColInto(new MemoryCollection('calendars'))->body();

        self::assertSame($reported, $swallowed);
    }

    /**
     * **Nothing is created**, which §3 asks of any failure: "all executed
     * instructions MUST be undone and a proper error result returned".
     */
    public function testNothingIsCreated(): void
    {
        $store = (new MemoryExtendedCollection('calendars'))->refuseCreation();

        $this->mkColInto($store);

        self::assertFalse($store->hasChild('work'));
    }

    /**
     * **Everything else in the body is a failed dependency**, RFC 4918 §9.2's
     * `424` as RFC 5689 §3 borrows it — the client is sent after one problem
     * and not two.
     */
    public function testEverythingElseIsAFailedDependency(): void
    {
        $body = (string) $this->mkColInto((new MemoryExtendedCollection('calendars'))->refuseCreation())->body();

        self::assertStringContainsString('<d:displayname/>', $body);
        self::assertSame(1, substr_count($body, 'HTTP/1.1 424 Failed Dependency'));
    }

    /**
     * **A store with its own condition is believed.**
     *
     * 📌 **The shape is asserted and not only the name.** A `Forbidden`
     * carrying a condition already got a body before this chunk —
     * `Dav\Server::answerForRefusal()` writes a bare `DAV:error` document for
     * one — so a case that looked only for the condition's name would have
     * been green in both worlds and proved nothing. The `DAV:mkcol-response`
     * and the second property are what only the report can carry.
     *
     * 📌 **And it is said once.** A dependency names no condition, because
     * nothing about it is the reason — RFC 4918 §16 puts the element in "the
     * appropriate 'propstat", and the appropriate one is the block that
     * failed. A hand probe that gave the `424` the condition as well survived
     * until this count was here.
     */
    public function testAStoreThatNamesItsOwnConditionKeepsIt(): void
    {
        $store = (new MemoryExtendedCollection('calendars'))->refuseCreation(
            new Forbidden('No calendars below a calendar.', '{urn:ietf:params:xml:ns:caldav}calendar-collection-location-ok'),
        );

        $body = (string) $this->mkColInto($store)->body();

        self::assertStringContainsString('<d:mkcol-response', $body);
        self::assertStringContainsString('<d:resourcetype/>', $body);
        self::assertStringContainsString('calendar-collection-location-ok', $body);
        self::assertStringContainsString('<d:displayname/>', $body);
        self::assertStringContainsString('HTTP/1.1 424 Failed Dependency', $body);
        self::assertSame(1, substr_count($body, 'calendar-collection-location-ok'));
        self::assertStringNotContainsString('valid-resourcetype', $body);
    }

    /**
     * **And a condition carrying detail of its own is kept whole**, which is
     * what RFC 4918 §16 leaves room for: a condition "MAY contain child
     * elements with specific error information".
     */
    public function testAConditionWithDetailIsKeptWhole(): void
    {
        $condition = new Element('{urn:ietf:params:xml:ns:caldav}calendar-collection-location-ok');

        $href = new Element('{DAV:}href');

        $href->appendText('https://example.com/calendars/');
        $condition->append($href);

        $store = (new MemoryExtendedCollection('calendars'))->refuseCreation(
            new Forbidden('Not there.', $condition),
        );

        $body = (string) $this->mkColInto($store)->body();

        self::assertStringContainsString('<d:mkcol-response', $body);
        self::assertStringContainsString('https://example.com/calendars/', $body);
        self::assertStringContainsString('<d:displayname/>', $body);

        // Twice, and that is the open tag and the close tag of one element: a
        // condition with a child of its own cannot be written empty. The
        // dependency still names none, which is what this count holds.
        self::assertSame(2, substr_count($body, 'calendar-collection-location-ok'));
    }

    /**
     * **A `Conflict` is not read as a refusal of the kind**, because the
     * interface documents it for something else entirely: "@throws Conflict If
     * a member of that name is already there".
     */
    public function testAConflictGoesOutAsItself(): void
    {
        $store = (new MemoryExtendedCollection('calendars'))->refuseCreation(
            new Conflict('Somebody got there first.'),
        );

        $response = $this->mkColInto($store);

        self::assertSame(409, $response->status());
        self::assertNull($response->body());
    }

    /**
     * **A store that makes it is still answered `201` with nothing in the
     * body**, which §3 allows in so many words: "When an empty response body
     * is returned with a success request status code, the client can assume
     * that all properties were set."
     */
    public function testAStoreThatMakesItIsAnsweredWithNothing(): void
    {
        $store = new MemoryExtendedCollection('calendars');
        $response = $this->mkColInto($store);

        self::assertSame(201, $response->status());
        self::assertNull($response->body());
        self::assertSame(
            ['{DAV:}collection', '{urn:ietf:params:xml:ns:caldav}calendar'],
            $store->resourceTypesAsked,
        );
    }

    /**
     * **A plain `MKCOL` that only sets properties hears no word about the
     * kind**, because there was none to refuse: `DAV:collection` on its own is
     * what any collection has. This is the "not" half of the condition — the
     * same throwing store, a body that asks for no kind.
     */
    public function testABodyThatAsksForNoKindHearsNothingAboutOne(): void
    {
        $store = (new MemoryExtendedCollection('calendars'))->refuseCreation();
        $response = $this->mkCol($store, $this->body(
            '<D:mkcol xmlns:D="DAV:"><D:set><D:prop><D:displayname>Work</D:displayname></D:prop></D:set></D:mkcol>',
        ));
        $body = (string) $response->body();

        self::assertSame(403, $response->status());
        self::assertStringContainsString('<d:displayname/>', $body);
        self::assertStringContainsString('HTTP/1.1 403 Forbidden', $body);
        self::assertStringNotContainsString('valid-resourcetype', $body);
        self::assertStringNotContainsString('424', $body);
    }

    /**
     * **And where there was no kind to refuse, the store's condition goes on
     * the properties' own block** — RFC 4918 §16 putting it "inside an 'error'
     * element in the appropriate 'propstat", and the appropriate one being
     * the block that failed.
     */
    public function testWithNoKindTheConditionGoesOnTheProperties(): void
    {
        $store = (new MemoryExtendedCollection('calendars'))->refuseCreation(
            new Forbidden('Not here.', '{urn:ietf:params:xml:ns:caldav}calendar-collection-location-ok'),
        );

        $body = (string) $this->mkCol($store, $this->body(
            '<D:mkcol xmlns:D="DAV:"><D:set><D:prop><D:displayname>Work</D:displayname></D:prop></D:set></D:mkcol>',
        ))->body();

        self::assertStringContainsString('<d:mkcol-response', $body);
        self::assertStringContainsString('<d:displayname/>', $body);
        self::assertStringContainsString('calendar-collection-location-ok', $body);
        self::assertStringNotContainsString('<d:resourcetype/>', $body);
    }

    /**
     * The calendar body of RFC 5689 §4.1, sent into the store handed in.
     */
    private function mkColInto(MemoryCollection $store): Response
    {
        return $this->mkCol($store, $this->body('
            <D:mkcol xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav">
                <D:set>
                    <D:prop>
                        <D:resourcetype><D:collection/><C:calendar/></D:resourcetype>
                        <D:displayname>Work</D:displayname>
                    </D:prop>
                </D:set>
            </D:mkcol>
        '));
    }

    private function mkCol(MemoryCollection $store, Body $body): Response
    {
        $server = new Server(new Tree((new MemoryCollection(''))->add($store)));
        $mkCol = new MkCol($server);

        $server->onMethod('MKCOL', $mkCol(...));

        return $server->handle(new Request('MKCOL', '/calendars/work', body: $body));
    }

    private function body(string $xml): Body
    {
        return new Body(trim($xml));
    }
}
