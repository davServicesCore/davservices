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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * No prefix at all is a prefix a server keeps.
 *
 * ## The sentence
 *
 * RFC 4918 §4.3 asks a server to preserve, with a SHOULD, "for any Information
 * Item in the value" its "[prefix]". #255 kept every prefix a client wrote and
 * left one case open: the one where a client wrote none.
 *
 * It looked like nothing to keep, and it is not. The Information Set says of
 * `[prefix]`, in §2.2 for an element and §2.3 for an attribute:
 *
 * > If the name is unprefixed, this property has no value.
 *
 * and of that kind of value, in its introduction, that **no value** and
 * **unknown** are "distinct from each other and from all other values". A
 * property with no value is therefore not a property nobody set; it carries a
 * value of its own, and writing `x090a50:author` where a client wrote `author`
 * changes it exactly as writing `y:author` where a client wrote `x:author`
 * would.
 *
 * **Measured on 25.12.2026** against `5e7d259`:
 *
 * | what a client wrote | what came back |
 * |---|---|
 * | `<author xmlns="http://example.com/ns">` | `<x090a50:author xmlns:x090a50="…">` |
 * | `<name>` inside it | `<x090a50:name>` |
 * | `<a xmlns="N1"><b xmlns="N2"/></a>` | both prefixed, neither bare |
 *
 * ## Where the duty stops
 *
 * A document has **one** default namespace at a time, and this writer declares
 * at its root, so exactly one namespace of a document can be written bare. The
 * first to ask keeps it, as with every other spelling; the rest are written
 * with a prefix.
 *
 * **And a namespace that anybody prefixed is never written bare**, which is
 * what keeps the attributes right: "Namespaces in XML 1.0" §6.2 says "The
 * namespace name for an unprefixed attribute name always has no value", so an
 * attribute can only be in a namespace through a prefix. A namespace with an
 * attribute in it therefore always has a prefix somebody wrote, and a
 * namespace nobody prefixed can hold no attribute at all. The rule needs no
 * second guard: it falls out of the one the memo states.
 *
 * **A document with an element in no namespace has none to give either.** A
 * default declaration is in force on every unprefixed element name under it,
 * so such an element would have to undeclare it again with `xmlns=""`, and
 * anything below that which is in the default namespace would have to declare
 * it a third time. §4.3 settles which way that falls: it keeps
 * "[namespace name]" on every element with a MUST and "[prefix]" with a
 * SHOULD, so the prefix is what gives way.
 *
 * 📌 **Rejected: declaring a namespace bare and prefixed at once**, so that a
 * value could keep both an unprefixed element and a prefixed attribute in one
 * namespace. It is legal XML and it is not done: the first item to name a
 * spelling decides, as everywhere else here, and a second declaration of one
 * namespace would make the document say a thing twice to save a spelling the
 * memo asks for with a SHOULD.
 *
 * 📌 **Rejected: giving the bare spelling away before a prefixed wish.** Where
 * one item of an element writes a namespace bare and another writes it with a
 * prefix — `<uri xmlns="N" xmlns:x="N" x:type="email"/>` — the prefix wins,
 * because it is the only spelling that can carry both: the attribute cannot be
 * written without one.
 *
 * 📌 **Not taken: `DAV:`.** A deployment names its prefix, and what it named is
 * not a wish's to take (#255), so a value that writes `DAV:` bare still comes
 * back under the deployment's prefix. Nothing of §4.3 is lost by it: a dead
 * property's value is the client's, and this library's own answers are built
 * from names rather than read from a document.
 */
#[CoversClass(Element::class)]
#[CoversClass(Reader::class)]
#[CoversClass(Writer::class)]
final class ANameWithNoPrefixTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/davservices-bare-' . bin2hex(random_bytes(8));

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

    #[TestWith(['<author xmlns="http://example.com/ns"><name>Jane Doe</name></author>'])]
    #[TestWith(['<author xmlns="http://example.com/ns">Jane <em>Doe</em></author>'])]
    #[TestWith(['<author xmlns="http://example.com/ns" lang="en"/>'])]
    public function testAValueWrittenBareComesBackBare(string $body): void
    {
        self::assertSame($body, $this->written((new Reader())->parse($body)));
    }

    public function testABareNamespaceStandsBesideAPrefixedOne(): void
    {
        $body = '<D:prop xmlns:D="DAV:"><author xmlns="http://example.com/ns"/></D:prop>';

        self::assertSame(
            '<d:prop xmlns:d="DAV:" xmlns="http://example.com/ns"><author/></d:prop>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testOnlyOneNamespaceOfADocumentIsWrittenBare(): void
    {
        $body = '<a xmlns="http://example.com/ns"><b xmlns="http://example.org/props"/></a>';

        self::assertSame(
            '<a xmlns="http://example.com/ns" xmlns:xa8fb81="http://example.org/props">'
            . '<xa8fb81:b/></a>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testANamespaceAnybodyPrefixedIsNotWrittenBare(): void
    {
        $body = '<a xmlns="http://example.com/ns"><x:b xmlns:x="http://example.com/ns"/></a>';

        self::assertSame(
            '<x:a xmlns:x="http://example.com/ns"><x:b/></x:a>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testAnAttributeKeepsItsNamespaceAgainstABareElement(): void
    {
        $body = '<uri xmlns="http://example.com/ns" xmlns:x="http://example.com/ns" x:type="email"/>';

        self::assertSame(
            '<x:uri xmlns:x="http://example.com/ns" x:type="email"/>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testWhatTheDeploymentNamedIsNotWrittenBare(): void
    {
        $body = '<prop xmlns="DAV:"><displayname/></prop>';

        self::assertSame(
            '<d:prop xmlns:d="DAV:"><d:displayname/></d:prop>',
            $this->written((new Reader())->parse($body)),
        );
    }

    public function testAnElementNobodyReadIsStillWrittenWithAPrefix(): void
    {
        $thing = new Element('{http://example.com/ns}thing');

        self::assertSame(
            '<x090a50:thing xmlns:x090a50="http://example.com/ns"/>',
            $this->written($thing),
        );
    }

    public function testTheElementAnswersThatItCameBare(): void
    {
        $author = (new Reader())->parse('<author xmlns="http://example.com/ns"/>');

        self::assertSame(['http://example.com/ns' => ''], $author->prefixes());
    }

    /**
     * **An attribute takes the bare spelling back off its namespace.** Nothing
     * a client writes can reach this — an attribute arrives with a prefix or
     * in no namespace at all, so a namespace with an attribute in it always
     * carries a prefix somebody wrote — but a caller of this library can hand
     * in both at once, and writing that namespace bare would put the attribute
     * in none of them.
     */
    public function testAnAttributeTakesTheBareSpellingOffItsNamespace(): void
    {
        $thing = new Element(
            '{http://example.com/ns}thing',
            ['{http://example.com/ns}kind' => 'note'],
            ['http://example.com/ns' => ''],
        );

        self::assertSame(
            '<x090a50:thing xmlns:x090a50="http://example.com/ns" x090a50:kind="note"/>',
            $this->written($thing),
        );
    }

    /**
     * **A namespace nobody wrote at all does not stop the next one.** An
     * element this library built brings no spelling, so it asks for nothing
     * and is passed over — and the wish behind it is still granted. A probe
     * that left the loop instead of going on to the next namespace went
     * unnoticed until this case, which is the one shape that reaches it: a
     * value a client wrote always brings either a prefix or the bare
     * spelling, so the namespace that asks for nothing has to be built.
     */
    public function testANamespaceNobodyWroteAtAllDoesNotStopTheNextOne(): void
    {
        $built = new Element('{http://example.com/ns}a');
        $built->append((new Reader())->parse('<x:b xmlns:x="http://example.org/props"/>'));

        self::assertSame(
            '<x090a50:a xmlns:x090a50="http://example.com/ns" xmlns:x="http://example.org/props">'
            . '<x:b/></x090a50:a>',
            $this->written($built),
        );
    }

    public function testARootInNoNamespaceLeavesNoDefaultToGive(): void
    {
        $body = '<plain><a xmlns="http://example.com/ns"/></plain>';

        self::assertSame(
            '<plain xmlns:x090a50="http://example.com/ns"><x090a50:a/></plain>',
            $this->written((new Reader())->parse($body)),
        );
    }

    #[TestWith(['<a xmlns="http://example.com/ns"><plain xmlns=""/></a>', '<plain/>'])]
    #[TestWith(['<a xmlns="http://example.com/ns"><b><plain xmlns=""/></b></a>', '<x090a50:b><plain/></x090a50:b>'])]
    public function testAnElementInNoNamespaceLeavesNoDefaultToGive(string $body, string $inside): void
    {
        self::assertSame(
            '<x090a50:a xmlns:x090a50="http://example.com/ns">' . $inside . '</x090a50:a>',
            $this->written((new Reader())->parse($body)),
        );
    }

    /**
     * A name in no namespace has no spelling to keep, and the empty namespace
     * is not a key of anything: the element answers nothing at all for it.
     *
     * @param array<string, string> $kept The spellings the element is to answer
     */
    #[TestWith(['<plain/>', []])]
    #[TestWith(['<plain other="o"/>', []])]
    #[TestWith(['<x:a xmlns:x="http://example.com/ns" plain="p"/>', ['http://example.com/ns' => 'x']])]
    public function testANameInNoNamespaceBringsNoSpellingAtAll(string $body, array $kept): void
    {
        self::assertSame($kept, (new Reader())->parse($body)->prefixes());
    }

    public function testADeadPropertyKeepsItsBareNameThroughStorage(): void
    {
        $storage = new PropertyStorage($this->directory);
        $body = '<notes xmlns="http://example.com/ns">see <name>Jane Doe</name></notes>';

        $storage->patchProperties('/notes.txt', [
            '{http://example.com/ns}notes' => (new Reader())->parse($body),
        ]);

        $kept = $storage->properties('/notes.txt', ['{http://example.com/ns}notes'])
            ['{http://example.com/ns}notes'] ?? null;

        self::assertInstanceOf(Element::class, $kept);
        self::assertSame($body, $this->written($kept));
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
