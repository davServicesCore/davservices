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

use DavServices\Backend\File\PropertyStorage;
use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The prefix a value arrived under is kept, where keeping it is allowed.
 *
 * ## The sentence
 *
 * RFC 4918 §4.3 ends its list of what a dead property keeps with a duty this
 * library had never asked about:
 *
 * > Since prefixes are used in some XML vocabularies (XPath and XML Schema,
 * > for example), servers SHOULD preserve, for any Information Item in the
 * > value:
 * >
 * > [prefix]
 *
 * "For any Information Item in the value" is wider than the elements: an
 * attribute information item has a [prefix] of its own, so an attribute a
 * client wrote as `x:type` is covered by the same sentence.
 *
 * **The reason the memo gives is the reason it matters.** A prefix is
 * ordinarily nothing but a spelling — two documents that bind `x` and `y` to
 * one namespace say the same thing — which is why this library reads a name as
 * `{namespace}localname` and decides nothing by the prefix (R-XML-03). But a
 * value may itself contain an XPath or a schema type, and there a prefix is
 * content: `select="x:name"` inside a value means nothing once `x` is written
 * as something else. §4.3 names those two vocabularies outright.
 *
 * **Measured on 25.12.2026** against `a71bd25`:
 *
 * | what a client wrote | what came back |
 * |---|---|
 * | `<x:author xmlns:x="http://example.com/ns">` | `<x090a50:author xmlns:x090a50="http://example.com/ns">` |
 * | `<h:em>` inside it | `<x46ea01:em>` |
 * | `x:type="email"` | `x090a50:type="email"` |
 * | `<d:thing xmlns:d="http://example.com/ns"/>` | `<x090a50:thing/>` |
 *
 * ## Where the duty stops
 *
 * It is a SHOULD, and §8.2 has a MUST on the same page — "All XML used in
 * either requests or responses MUST be, at minimum, well formed and use
 * namespaces correctly." Where the two meet, the MUST decides and the wish is
 * dropped for a prefix derived from the namespace, which is always free:
 *
 * - **A prefix a deployment named is not given away where its namespace is
 *   there.** `DAV:` is written with the prefix the deployment chose, and a
 *   value that wants that spelling for a namespace of its own does not get it.
 *   **Where that namespace is not in the document at all, the spelling is
 *   free**, and the wish is granted: nothing in the document then binds it
 *   twice, and §8.2 has already told the client how to read it — "All
 *   DAV-compliant clients and resources MUST use XML parsers that are
 *   compliant with [REC-XML] and [REC-XML-NAMES]", which is to say a client
 *   reads the declaration rather than the spelling. A reservation that held
 *   across documents would refuse a SHOULD for no sentence's sake.
 * - **Two namespaces cannot share one prefix**, because this writer declares a
 *   document's namespaces once, at its root. The first value to ask keeps the
 *   spelling; the second is written with a derived one. A derived prefix is
 *   not a wish's to take either, so the namespace it belongs to still has it.
 * - **The two reserved prefixes are never given away** ("Namespaces in XML
 *   1.0" §3), which #253 settled for a deployment's map and this settles for a
 *   client's wish: the map is a programmer's statement and is refused out
 *   loud, a wish is a client's and is quietly not granted.
 * - **A wish that is no XML name is not written.** Nothing a client sends can
 *   be one — a parser would not have read the document — so this guards the
 *   library against itself. No prefix at all is the one spelling that is no
 *   name and is granted anyway, which {@see ANameWithNoPrefixTest} settled a
 *   day later.
 *
 * 📌 **Rejected: declaring a namespace at the element that uses it**, so that
 * two items could keep two different prefixes for one namespace. It would meet
 * the SHOULD further, and it is deliberately not done: the writer declares at
 * the root, every reader of a `207` expects that shape, and tracking which
 * prefix is in scope where would put a second kind of state into a writer that
 * has none. What this costs is named in the row for §4.3 and measured below.
 *
 * 📌 **Rejected: refusing a wish nobody may have.** A prefix arrives with a
 * client's value, and no sentence of either memo lets a server refuse a
 * request over the spelling of a namespace it is told to preserve "for any
 * Information Item" — least of all a SHOULD. The wish is dropped, the value is
 * kept.
 *
 * **Kept since 25.12.2026: the absence of a prefix.** An element a client
 * wrote in a default namespace has no [prefix] at all, and preserving that
 * means writing it with none. This file measured the gap —
 * `<author xmlns="http://example.com/ns">` came back as `<x090a50:author>` —
 * and {@see ANameWithNoPrefixTest} is where it was closed: one namespace of a
 * document at a time, never one an attribute is in, and never where an element
 * of the value is in no namespace at all. Two cases of this file went with it,
 * the one that asserted a default namespace brings no spelling and the empty
 * spelling of {@see self::everySpellingNobodyMayHave()}.
 */
#[CoversClass(Element::class)]
#[CoversClass(Reader::class)]
#[CoversClass(Writer::class)]
final class APrefixTheClientWroteTest extends TestCase
{
    private const NS = 'http://example.com/ns';

    private string $directory = '';

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/davservices-prefix-' . bin2hex(random_bytes(8));

        if (!mkdir($directory) && !is_dir($directory)) {
            self::fail(sprintf('The test could not make "%s".', $directory));
        }

        $this->directory = $directory;
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory . '/*');

        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testTheMemosOwnValueComesBackUnderItsOwnPrefixes(): void
    {
        $body = '<x:notes xmlns:x="http://example.com/ns" xmlns:h="http://www.w3.org/1999/xhtml">'
            . 'Jane has been working way <h:em>too</h:em> long.</x:notes>';

        self::assertSame($body, $this->written((new Reader())->parse($body)));
    }

    public function testAnAttributeKeepsThePrefixItArrivedUnder(): void
    {
        $body = '<x:uri xmlns:x="http://example.com/ns" x:type="email">mailto:jane.doe@example.com</x:uri>';

        self::assertSame($body, $this->written((new Reader())->parse($body)));
    }

    public function testThePrefixOfAnAttributeAloneIsKeptToo(): void
    {
        $body = '<thing xmlns:h="http://www.w3.org/1999/xhtml" h:class="note"/>';

        self::assertSame($body, $this->written((new Reader())->parse($body)));
    }

    public function testAnAttributeWithNoPrefixCostsTheOthersNothing(): void
    {
        $body = '<x:thing xmlns:x="http://example.com/ns" xmlns:h="http://www.w3.org/1999/xhtml"'
            . ' h:class="note" plain="p"/>';

        self::assertSame($body, $this->written((new Reader())->parse($body)));
    }

    public function testAPrefixOfLettersBeyondAsciiIsKeptAsWell(): void
    {
        // XML's own name production reaches past ASCII, so the pattern that
        // weighs a wish has to as well.
        $body = '<ä:notes xmlns:ä="http://example.com/ns">Jane</ä:notes>';

        self::assertSame($body, $this->written((new Reader())->parse($body)));
    }

    public function testWhereAnElementAndItsAttributeDisagreeTheElementIsFirst(): void
    {
        $body = '<x:uri xmlns:x="http://example.com/ns" xmlns:y="http://example.com/ns" y:type="email"/>';

        self::assertSame(
            '<x:uri xmlns:x="http://example.com/ns" x:type="email"/>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testAPrefixTheDeploymentNamedIsNotGivenAway(): void
    {
        $body = '<D:prop xmlns:D="DAV:"><d:thing xmlns:d="http://example.com/ns"/></D:prop>';

        self::assertSame(
            '<d:prop xmlns:d="DAV:" xmlns:x090a50="http://example.com/ns"><x090a50:thing/></d:prop>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testAPrefixTheDeploymentNamedIsFreeWhereItsNamespaceIsAbsent(): void
    {
        $body = '<d:thing xmlns:d="http://example.com/ns"/>';

        self::assertSame($body, $this->written((new Reader())->parse($body)));
    }

    public function testADerivedPrefixIsNotAWishsToTakeEither(): void
    {
        $body = '<x090a50:a xmlns:x090a50="http://example.org/props">'
            . '<y:b xmlns:y="http://example.com/ns"/></x090a50:a>';

        // The wish `x090a50` belongs to `http://example.com/ns`, which is in
        // this document too, so the element that asked for it is written with
        // its own derived prefix instead — while `y`, which nobody else wants,
        // is granted.
        self::assertSame(
            '<xa8fb81:a xmlns:xa8fb81="http://example.org/props" xmlns:y="http://example.com/ns">'
            . '<y:b/></xa8fb81:a>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testTheFirstValueToAskForAPrefixKeepsIt(): void
    {
        $body = '<x:a xmlns:x="http://example.com/ns"><y:b xmlns:y="http://example.com/ns"/></x:a>';

        self::assertSame(
            '<x:a xmlns:x="http://example.com/ns"><x:b/></x:a>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testTwoNamespacesThatWantOnePrefixDoNotBothGetIt(): void
    {
        $body = '<x:a xmlns:x="http://example.com/ns"><x:b xmlns:x="http://example.org/props"/></x:a>';

        self::assertSame(
            '<x:a xmlns:x="http://example.com/ns" xmlns:xa8fb81="http://example.org/props">'
            . '<xa8fb81:b/></x:a>',
            $this->written((new Reader())->parse($body)),
        );
    }

    /**
     * @param string $prefix A spelling that belongs to nobody
     */
    #[DataProvider('everySpellingNobodyMayHave')]
    public function testASpellingNobodyMayHaveIsNotGranted(string $prefix): void
    {
        $thing = new Element('{http://example.com/ns}thing', [], [self::NS => $prefix]);

        self::assertSame(
            '<x090a50:thing xmlns:x090a50="http://example.com/ns"/>',
            $this->written($thing),
        );
    }

    /**
     * No prefix at all was once on this list and is not on it any more: it is a
     * spelling a client can write, and one this writer grants.
     *
     * @return iterable<string, array{string}>
     */
    public static function everySpellingNobodyMayHave(): iterable
    {
        yield 'the prefix of the XML namespace' => ['xml'];

        yield 'the prefix of the namespace declarations' => ['xmlns'];

        yield 'a spelling that is no XML name' => ['1bad'];

        yield 'a spelling with a colon in it' => ['a:b'];
    }

    public function testANamespaceNobodyNamedKeepsItsDerivedPrefix(): void
    {
        $thing = new Element('{http://example.com/ns}thing');

        self::assertSame(
            '<x090a50:thing xmlns:x090a50="http://example.com/ns"/>',
            $this->written($thing),
        );
    }

    public function testTheElementAnswersThePrefixesItArrivedUnder(): void
    {
        $notes = (new Reader())->parse(
            '<x:notes xmlns:x="http://example.com/ns" xmlns:h="http://www.w3.org/1999/xhtml" h:class="note"/>',
        );

        self::assertSame(
            [
                'http://example.com/ns' => 'x',
                'http://www.w3.org/1999/xhtml' => 'h',
            ],
            $notes->prefixes(),
        );
    }

    public function testADeadPropertyKeepsItsPrefixThroughStorage(): void
    {
        $storage = new PropertyStorage($this->directory);
        $value = (new Reader())->parse(
            '<x:notes xmlns:x="http://example.com/ns">see <x:name>Jane Doe</x:name></x:notes>',
        );

        $storage->patchProperties('/notes.txt', ['{http://example.com/ns}notes' => $value]);

        $kept = $storage->properties('/notes.txt', ['{http://example.com/ns}notes'])['{http://example.com/ns}notes']
            ?? null;

        self::assertInstanceOf(Element::class, $kept);
        self::assertSame(
            '<x:notes xmlns:x="http://example.com/ns">see <x:name>Jane Doe</x:name></x:notes>',
            $this->written($kept),
        );
    }

    public function testTheOlderAnswersAreUnchanged(): void
    {
        $prop = new Element('{DAV:}prop');
        $prop->append(new Element('{DAV:}displayname'));

        self::assertSame(
            '<d:prop xmlns:d="DAV:"><d:displayname/></d:prop>',
            $this->written($prop),
        );
    }

    /**
     * The document a writer with no deployment prefixes makes of an element,
     * without the declaration the writer puts in front of it.
     */
    private function written(Element $element): string
    {
        $document = (new Writer())->write($element);
        $end = strpos($document, '?>');

        return trim(substr($document, $end === false ? 0 : $end + 2));
    }
}
