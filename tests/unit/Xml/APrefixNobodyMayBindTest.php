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

namespace DavServices\Tests\Unit\Xml;

use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use DavServices\Xml\Writer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two namespaces are not this writer's to name.
 *
 * ## The sentence
 *
 * RFC 4918 §8.2 makes correctness here the server's business, not only the
 * client's:
 *
 * > All XML used in either requests or responses MUST be, at minimum, well
 * > formed and use namespaces correctly.
 *
 * What "correctly" means is "Namespaces in XML 1.0", which the sentence
 * before that one binds every DAV-compliant resource to: "All DAV-compliant
 * clients and resources MUST use XML parsers that are compliant with [REC-XML]
 * and [REC-XML-NAMES]." Its §3, under "Reserved
 * Prefixes and Namespace Names", takes two names out of everybody's hands: the
 * prefix `xml` is bound to `http://www.w3.org/XML/1998/namespace` by
 * definition, "MAY, but need not, be declared", and "Other prefixes MUST NOT
 * be bound to this namespace name"; the prefix `xmlns` is bound to
 * `http://www.w3.org/2000/xmlns/`, and that one "MUST NOT be declared" at all.
 *
 * ## Measured on 25.12.2026 against `50341c3`
 *
 * `Xml\Writer::prefixOf()` answers `'x' . substr(md5($namespace), 0, 6)` for
 * every namespace nobody named, and it made no exception for these two:
 *
 * | what was written | what came out |
 * |---|---|
 * | `xml:lang="de"` on a `DAV:prop` | `xmlns:x0b4fc0="http://www.w3.org/XML/1998/namespace" x0b4fc0:lang="de"` |
 * | `xml:base`, `xml:space` | the same prefix, the same declaration |
 * | an attribute in the `xmlns` namespace | `xmlns:x4ff6b6="http://www.w3.org/2000/xmlns/" x4ff6b6:x="…"` |
 *
 * RFC 4918 §4.3 gives a dead property an `xml:lang` in the first place and
 * §4.3.1's example hands one back on the property name element, so this is
 * reached through the front door rather than by a client doing something odd.
 *
 * ## What is kept
 *
 * **A reserved namespace is written with the prefix the Recommendation gave
 * it, and it is not declared.** `xml` need not be declared, `xmlns` must not be, so neither
 * is — one rule, and it is the only one that is right for both. A prefix map
 * handed to the writer cannot reach either of them: a map that tries is
 * refused where it is given, because a writer that quietly ignored half of
 * what it was told would be worse than one that says so.
 */
#[CoversClass(Writer::class)]
final class APrefixNobodyMayBindTest extends TestCase
{
    private const XML = 'http://www.w3.org/XML/1998/namespace';

    private const XMLNS = 'http://www.w3.org/2000/xmlns/';

    /**
     * @param string $local The name in the XML namespace, as a client sends it
     */
    #[DataProvider('everyAttributeThatNamespaceIsFor')]
    public function testAnXmlAttributeIsWrittenUnderTheOnlyPrefixItMayHave(string $local, string $value): void
    {
        $written = $this->written(new Element('{DAV:}prop', ['{' . self::XML . '}' . $local => $value]));

        self::assertStringContainsString(sprintf('xml:%s="%s"', $local, $value), $written);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function everyAttributeThatNamespaceIsFor(): iterable
    {
        yield 'the language of a value' => ['lang', 'de'];

        yield 'the base a relative reference is read against' => ['base', '/dav/'];

        yield 'whether the whitespace matters' => ['space', 'preserve'];
    }

    /**
     * Not declared, because it need not be: the binding holds without a
     * declaration, and a document that declares what everybody already knows
     * says nothing more.
     */
    public function testTheXmlNamespaceIsNotDeclaredBecauseItNeedNotBe(): void
    {
        $written = $this->written(new Element('{DAV:}prop', ['{' . self::XML . '}lang' => 'de']));

        self::assertStringNotContainsString('xmlns:xml=', $written);
        self::assertStringNotContainsString(self::XML, $written);
    }

    /**
     * An element of that namespace is the same case as an attribute of it. It
     * is not a shape this server has a use for, but what a client sent comes
     * back, and it comes back legal.
     */
    public function testAnElementInTheXmlNamespaceIsWrittenTheSameWay(): void
    {
        $written = $this->written(new Element('{' . self::XML . '}lang'));

        self::assertStringContainsString('<xml:lang/>', $written);
        self::assertStringNotContainsString(self::XML, $written);
    }

    /**
     * The `xmlns` namespace is what a declaration is written in, so an
     * attribute in it **is** a declaration and is written as one. Declaring
     * the namespace itself is the thing §3 forbids outright.
     */
    public function testTheXmlnsNamespaceBecomesTheDeclarationItIs(): void
    {
        $written = $this->written(new Element('{DAV:}prop', ['{' . self::XMLNS . '}x' => 'http://example.com/ns']));

        self::assertStringContainsString('xmlns:x="http://example.com/ns"', $written);
        self::assertStringNotContainsString(self::XMLNS, $written);
    }

    /**
     * **The refusal.** `xml` "MUST NOT be bound to any other namespace name",
     * and a deployment that asked for it is asking for a document no parser
     * should accept.
     *
     * @param string $namespace The namespace the map tries to name
     * @param string $prefix The prefix it tries to name it with
     */
    #[DataProvider('everyBindingNobodyMayAskFor')]
    public function testAPrefixMapMayNotReachAReservedName(string $namespace, string $prefix): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Writer([$namespace => $prefix]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function everyBindingNobodyMayAskFor(): iterable
    {
        yield 'the reserved prefix for another namespace' => ['DAV:', 'xml'];

        yield 'the other reserved prefix for another namespace' => ['DAV:', 'xmlns'];

        yield 'another prefix for the reserved namespace' => [self::XML, 'x'];

        yield 'another prefix for the other reserved namespace' => [self::XMLNS, 'ns'];
    }

    /**
     * **And the case where it does not fire.** A map that names a reserved
     * binding as it already is says nothing wrong, and an ordinary one is
     * taken as it always was.
     */
    public function testAMapThatBreaksNoReservationIsTaken(): void
    {
        $written = (new Writer([self::XML => 'xml', self::XMLNS => 'xmlns', 'DAV:' => 'D']))
            ->write(new Element('{DAV:}prop', ['{' . self::XML . '}lang' => 'de']));

        self::assertStringContainsString('<D:prop xmlns:D="DAV:" xml:lang="de"/>', $written);
    }

    /**
     * **The other refusal.** The same paragraph of §3 ends with "Element names
     * MUST NOT have the prefix xmlns", and an element of that namespace could
     * be written with no other prefix — so it is refused rather than written.
     * No client can ask for one: a namespace declaration is no element, and
     * `Xml\Reader` never hands one back. This answers for the library's own
     * callers.
     */
    public function testAnElementMayNotBeInTheXmlnsNamespaceAtAll(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->written(new Element('{' . self::XMLNS . '}x'));
    }

    /**
     * **And the "not":** the refusal is about that one namespace, not about
     * elements whose name holds the word.
     */
    public function testAnElementOfAnotherNamespaceIsWrittenEvenWhereItsNameSaysXmlns(): void
    {
        self::assertStringContainsString(
            '<d:xmlns xmlns:d="DAV:"/>',
            $this->written(new Element('{DAV:}xmlns')),
        );
    }

    /**
     * And the way in a client takes: a body carrying `xml:lang` comes back
     * carrying `xml:lang`, which is what RFC 4918 §4.3 asks of a dead
     * property's value.
     */
    public function testWhatArrivesUnderThatPrefixLeavesUnderIt(): void
    {
        $read = (new Reader())->parse('<D:prop xmlns:D="DAV:" xml:lang="de"><D:displayname>Hallo</D:displayname></D:prop>');

        self::assertStringContainsString('xml:lang="de"', $this->written($read));
    }

    /**
     * **Three namespaces are three prefixes.** Once the reserved two are out
     * of the way, what is left of "use namespaces correctly" for a namespace
     * nobody named is that it gets a prefix of its own: "Namespaces in XML
     * 1.0" §6.3, "Uniqueness of Attributes", says "no tag may contain two
     * attributes which" "have identical names", and two declarations sharing
     * a prefix would be that very tag.
     *
     * The two namespaces here are picked so that a prefix cut shorter would
     * run them together, which is the mistake this case is here to see.
     */
    public function testEveryNamespaceNobodyNamedGetsAPrefixOfItsOwn(): void
    {
        $prop = new Element('{DAV:}prop');
        $prop->append(new Element('{http://example.com/notes}notes'));
        $prop->append(new Element('{http://example.org/props}marks'));

        preg_match_all('/xmlns:([^=]+)="([^"]*)"/', $this->written($prop), $found, PREG_SET_ORDER);

        $declared = [];

        foreach ($found as [, $prefix, $namespace]) {
            $declared[$prefix] = $namespace;
        }

        self::assertSame(
            ['DAV:', 'http://example.com/notes', 'http://example.org/props'],
            array_values($declared),
        );
    }

    private function written(Element $element): string
    {
        return (new Writer())->write($element);
    }
}
