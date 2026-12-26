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

namespace DavServices\Tests\Unit\Dav\Locks;

use DateTimeImmutable;
use DavServices\Dav\Locks\LockDiscovery;
use DavServices\Dav\Locks\LockInfo;
use DavServices\Dav\Locks\LockRequest;
use DavServices\Dav\Locks\LockScope;
use DavServices\Http\Headers;
use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What a client wrote into a `DAV:owner` comes back whole, not the first part
 * of it.
 *
 * ## The sentence
 *
 * RFC 4918 §14.17:
 *
 * > The value provided MUST be treated as a dead property in terms of XML
 * > Information Item preservation.  The server MUST NOT alter the value unless
 * > the owner value provided by the client is empty.
 *
 * And the Extensibility line of the same section says what a client may put
 * there: "MAY be extended with child elements, mixed content, text content or
 * attributes." A value of several parts is therefore the case this section
 * expects rather than an odd one.
 *
 * ## Measured on 25.12.2026 against `7ac125e`
 *
 * | what the client wrote into the `DAV:owner` | what came back |
 * |---|---|
 * | two `DAV:href` children | the first of them |
 * | text in front of a `DAV:href` | the `DAV:href` alone |
 * | text after a `DAV:href` | the `DAV:href` alone |
 * | an `xml:lang` on the `DAV:owner` itself | nothing of it |
 *
 * `LockRequest::ownerIn()` answered `children()[0] ?? text()`, which is one
 * child or none — so everything a client wrote beside the first part of its
 * value was read as if it had not been sent, which is the alteration this
 * section forbids.
 *
 * ## What the value is now
 *
 * The `DAV:owner` element itself, whatever it holds: no child of it is picked
 * out, and a value of plain text is that element carrying text. One shape
 * rather than two, and the thing §14.17 calls "the value" is the thing kept.
 *
 * ## Two things this does not settle, both measured the same day
 *
 * 📌 **Text and elements come back in two groups rather than interleaved.**
 * §4.3 lists what preservation means, and on every element of a value it
 * names "[children] of type element or character" — one ordered list in the
 * Infoset, text items and element items together. `Xml\Element` holds the text
 * of an element as a single string beside its children, so
 * `<owner><href>/principals/alice</href> away until Friday</owner>` comes back
 * as `<owner> away until Friday<href>/principals/alice</href></owner>`: every
 * part is there and their order is not. Every dead property has that limit
 * (R-PROP-03) and §4.3.1's example is such a property, so it wants a shape
 * `Xml\Element` does not have — a chunk of its own.
 *
 * 📌 **An `xml:lang` is kept and then written under a prefix nobody may
 * use.** The attribute survives this reader as
 * `{http://www.w3.org/XML/1998/namespace}lang`, and `Xml\Writer` gives that
 * namespace a prefix of its own making, so a discovery goes out carrying
 * `xmlns:x0b4fc0="http://www.w3.org/XML/1998/namespace" x0b4fc0:lang="de"`.
 * "Namespaces in XML 1.0" §3, under "Reserved Prefixes and Namespace Names",
 * has it that "Other prefixes MUST NOT be bound to this namespace name", and
 * RFC 4918 §8.2 makes that this server's business: "All XML used in either
 * requests or responses MUST be, at minimum, well formed and use namespaces
 * correctly." That is the writer's doing rather than this section's, it is
 * every element in that namespace and not only this one, and it is a chunk of
 * its own as well.
 *
 * What this one answers for is that nothing a client sent is dropped.
 */
#[CoversClass(LockRequest::class)]
#[CoversClass(LockDiscovery::class)]
final class AnOwnerNobodyKeptWholeTest extends TestCase
{
    public function testAnOwnerKeepsEveryChildTheClientWroteIntoIt(): void
    {
        $owner = $this->ownerOf(
            '<D:owner><D:href>/principals/alice</D:href><D:href>mailto:alice@example.com</D:href></D:owner>',
        );

        self::assertInstanceOf(Element::class, $owner);
        self::assertSame('{DAV:}owner', $owner->name());
        self::assertSame(['{DAV:}href', '{DAV:}href'], $owner->childNames());
        self::assertSame(
            ['/principals/alice', 'mailto:alice@example.com'],
            array_map(static fn (Element $href): string => $href->text(), $owner->everyOneOf('{DAV:}href')),
        );
    }

    public function testAnOwnerKeepsTheTextItCarriesBesideAnElement(): void
    {
        $owner = $this->ownerOf('<D:owner>Alice, <D:href>mailto:alice@example.com</D:href></D:owner>');

        self::assertInstanceOf(Element::class, $owner);
        self::assertStringContainsString('Alice,', $owner->text());
        self::assertSame(['{DAV:}href'], $owner->childNames());
    }

    public function testAnOwnerKeepsTheTextThatFollowsAnElement(): void
    {
        $owner = $this->ownerOf('<D:owner><D:href>/principals/alice</D:href> away until Friday</D:owner>');

        self::assertInstanceOf(Element::class, $owner);
        self::assertStringContainsString('away until Friday', $owner->text());
        self::assertSame(['{DAV:}href'], $owner->childNames());
    }

    /**
     * §14.17's Extensibility line names attributes, and `xml:lang` is the one
     * RFC 4918 §4.3 gives a property value anyway: "an xml:lang attribute on
     * any element containing a property name element applies to the property
     * value".
     */
    public function testAnOwnerKeepsTheAttributesItCarries(): void
    {
        $owner = $this->ownerOf('<D:owner xml:lang="en">Alice</D:owner>');

        self::assertInstanceOf(Element::class, $owner);
        self::assertSame('en', $owner->attribute('{http://www.w3.org/XML/1998/namespace}lang'));
    }

    /**
     * And the answer carries what arrived: a client tells its own lock from
     * somebody else's by reading its writing back, so a value that came back
     * halved would be worse than none.
     */
    public function testTheDiscoveryGivesBackEveryPartOfTheOwner(): void
    {
        $written = $this->discoveryOf(
            '<D:owner><D:href>/principals/alice</D:href><D:href>mailto:alice@example.com</D:href></D:owner>',
        );

        self::assertStringContainsString(
            '<d:owner><d:href>/principals/alice</d:href><d:href>mailto:alice@example.com</d:href></d:owner>',
            $written,
        );
    }

    /**
     * The other half of the sentence: "unless the owner value provided by the
     * client is empty". A lock nobody claimed carries no `DAV:owner` at all,
     * and an empty one would say that somebody sent nothing.
     */
    public function testALockNobodyClaimedStillCarriesNoOwner(): void
    {
        self::assertNull($this->ownerOf(''));
        self::assertStringNotContainsString('owner', $this->discoveryOf(''));
    }

    /**
     * What a `LOCK` body said about its owner, read.
     */
    private function ownerOf(string $owner): ?Element
    {
        return LockRequest::read(
            (new Reader())->parse(sprintf(
                '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope>'
                . '<D:locktype><D:write/></D:locktype>%s</D:lockinfo>',
                $owner,
            )),
            new Headers(['Depth' => '0']),
        )->owner();
    }

    /**
     * And what the lock taken from it answers with.
     */
    private function discoveryOf(string $owner): string
    {
        $lock = new LockInfo(
            'calendars/work.ics',
            'opaquelocktoken:abc',
            LockScope::Exclusive,
            false,
            $this->ownerOf($owner),
            new DateTimeImmutable('2026-12-25 13:00:00'),
        );

        return (new Writer())->write(LockDiscovery::element(
            [$lock],
            static fn (string $path): string => '/dav/' . $path,
            new DateTimeImmutable('2026-12-25 12:00:00'),
        ));
    }
}
