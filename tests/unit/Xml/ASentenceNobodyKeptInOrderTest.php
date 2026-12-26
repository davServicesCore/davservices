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
 * **"[children] of type element or character" is one list, not two.**
 *
 * RFC 4918 §4.3 says what a dead property keeps: "Servers MUST preserve the
 * following XML Information Items (using the terminology from
 * [REC-XML-INFOSET]) in storage and transmission of dead properties", and on
 * every element of the value it names "[children] of type element or
 * character". In the Infoset that is **one ordered list**: a character
 * information item and an element information item stand side by side in it,
 * so the order of text against elements is part of what is preserved. §4.3
 * names the character items again on their own — "On Character Information
 * Items in the property value: [character code]" — and §4.3.1, headed
 * "Example - Property with Mixed Content", shows the arrangement it means.
 *
 * `Xml\Element` held an element's text as a single string **beside** its
 * children, and `Xml\Writer` wrote the attributes, then that string, then the
 * children. Every part came back and the sentence did not.
 *
 * **Measured on 25.12.2026** against `437e424`:
 *
 * | what was written | what came out |
 * |---|---|
 * | `<D:owner>before<D:href>/p/a</D:href>after</D:owner>` | `beforeafter<d:href>/p/a</d:href>` |
 * | `<D:owner><D:href>a</D:href>after</D:owner>` | `after<d:href>a</d:href>` |
 * | `one<D:href>a</D:href>two<D:href>b</D:href>three` | `onetwothree`, then both `href` |
 * | §4.3.1's own `x:notes` | "Jane has been working way  long on the long-awaited revision of …", then `<h:em>too</h:em>` |
 * | a `DAV:prop` with a newline and two spaces before its child | the whitespace of both lines, then the child |
 *
 * 📌 **Rejected: keeping a second list of positions beside the text.** The
 * text would still be one string with gaps recorded against it, and every
 * reader of it would have to know about the gaps. The Infoset has one list,
 * so this has one list.
 *
 * 📌 **Rejected: one node per run as the reader delivers it.** A parser may
 * cut a long run of characters into several pieces, and a CDATA section is a
 * piece of its own; none of that is in the Infoset, which knows only
 * characters. Runs that meet are therefore joined, so the list is the same
 * whatever the parser did with it.
 *
 * 📌 **Not kept: a comment.** §4.3.1's example carries one, and §4.3's list
 * names children "of type element or character" — a comment information item
 * is neither, so it is not among the items a server MUST preserve.
 */
#[CoversClass(Element::class)]
#[CoversClass(Writer::class)]
final class ASentenceNobodyKeptInOrderTest extends TestCase
{
    private const NOTES = '<x:notes xmlns:x="http://example.com/ns" xmlns:h="http://www.w3.org/1999/xhtml">Jane has been working way <h:em>too</h:em> long on the long-awaited revision of <![CDATA[<RFC2518>]]>.</x:notes>';

    private string $directory = '';

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/davservices-order-' . bin2hex(random_bytes(8));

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

    /**
     * The example of §4.3.1, read and written again. Its two namespaces are
     * named here so the prefixes are the memo's own and the line can be read
     * against the memo.
     */
    public function testTheExampleOfMixedContentComesBackAsItWentIn(): void
    {
        $written = $this->writtenWithTheMemosPrefixes((new Reader())->parse(self::NOTES));

        self::assertSame(
            '<x:notes xmlns:x="http://example.com/ns" xmlns:h="http://www.w3.org/1999/xhtml">'
            . 'Jane has been working way <h:em>too</h:em> long on the long-awaited revision of '
            . '&lt;RFC2518&gt;.</x:notes>',
            $written,
        );
    }

    /**
     * @param string $body What a client sent
     * @param string $expected What leaves inside the `DAV:owner`
     */
    #[DataProvider('everyArrangementOfTextAndElements')]
    public function testEveryRunOfTextKeepsItsPlaceAmongTheElements(string $body, string $expected): void
    {
        self::assertSame(
            '<d:owner xmlns:d="DAV:">' . $expected . '</d:owner>',
            $this->written((new Reader())->parse($body)),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function everyArrangementOfTextAndElements(): iterable
    {
        yield 'text, element, text' => [
            '<D:owner xmlns:D="DAV:">before<D:href>/principals/alice</D:href>after</D:owner>',
            'before<d:href>/principals/alice</d:href>after',
        ];

        yield 'element, text' => [
            '<D:owner xmlns:D="DAV:"><D:href>/principals/alice</D:href>after</D:owner>',
            '<d:href>/principals/alice</d:href>after',
        ];

        yield 'text, element' => [
            '<D:owner xmlns:D="DAV:">before<D:href>/principals/alice</D:href></D:owner>',
            'before<d:href>/principals/alice</d:href>',
        ];

        yield 'three runs around two elements' => [
            '<D:owner xmlns:D="DAV:">one<D:href>a</D:href>two<D:href>b</D:href>three</D:owner>',
            'one<d:href>a</d:href>two<d:href>b</d:href>three',
        ];
    }

    /**
     * The whitespace a client indented its body with is character content
     * like any other — §4.3 closes with "Whitespace in property values is
     * significant" — so it keeps its place as well.
     */
    public function testWhitespaceBetweenChildrenKeepsItsPlace(): void
    {
        $read = (new Reader())->parse("<D:owner xmlns:D=\"DAV:\">\n  <D:href>/principals/alice</D:href>\n</D:owner>");

        self::assertSame(
            "<d:owner xmlns:d=\"DAV:\">\n  <d:href>/principals/alice</d:href>\n</d:owner>",
            $this->written($read),
        );
    }

    /**
     * What the element is made of, in one list: the elements inside it and
     * the runs of characters between them.
     */
    public function testTheContentIsTheElementsAndTheRunsInOneList(): void
    {
        $notes = (new Reader())->parse(self::NOTES);

        self::assertSame(
            [
                'Jane has been working way ',
                '{http://www.w3.org/1999/xhtml}em',
                ' long on the long-awaited revision of <RFC2518>.',
            ],
            array_map(
                static fn (Element|string $part): string => $part instanceof Element ? $part->name() : $part,
                $notes->content(),
            ),
        );
    }

    /**
     * **Two runs that meet are one run.** The text of the example ends with a
     * CDATA section and a full stop, which a parser hands over as two pieces
     * and the Infoset knows as one run of characters.
     */
    public function testRunsThatMeetAreJoined(): void
    {
        $owner = new Element('{DAV:}owner');
        $owner->appendText('one');
        $owner->appendText('two');

        self::assertSame(['onetwo'], $owner->content());
    }

    /**
     * **And the "not":** a run after an element is a run of its own.
     */
    public function testARunAfterAnElementIsARunOfItsOwn(): void
    {
        $owner = new Element('{DAV:}owner');
        $owner->appendText('one');
        $owner->append(new Element('{DAV:}href'));
        $owner->appendText('two');

        self::assertSame(['one', '{DAV:}href', 'two'], array_map(
            static fn (Element|string $part): string => $part instanceof Element ? $part->name() : $part,
            $owner->content(),
        ));
    }

    /**
     * **A run of no characters is no run.** The Infoset counts character
     * items, and there are none; an element given nothing stays the empty
     * element it was, rather than gaining text content with nothing in it.
     */
    public function testTextOfNoCharactersAddsNothing(): void
    {
        $owner = new Element('{DAV:}owner');
        $owner->appendText('');

        self::assertSame('<d:owner xmlns:d="DAV:"/>', $this->written($owner));
    }

    /**
     * **And the "not":** one space is a character.
     */
    public function testARunOfOneSpaceIsKept(): void
    {
        $owner = new Element('{DAV:}owner');
        $owner->appendText(' ');

        self::assertSame('<d:owner xmlns:d="DAV:"> </d:owner>', $this->written($owner));
    }

    /**
     * **And what is not kept:** a comment. §4.3's list names children "of
     * type element or character", and a comment information item is neither,
     * so the runs it stood between are one run once it is gone.
     */
    public function testACommentIsNoChildOfEitherKind(): void
    {
        $owner = (new Reader())->parse('<D:owner xmlns:D="DAV:">before<!-- who, exactly -->after</D:owner>');

        self::assertSame(['beforeafter'], $owner->content());
    }

    /**
     * The two older questions are answered as before: the text of an element
     * is every run of it together, and its children are the elements alone.
     */
    public function testTheOlderQuestionsAreAnsweredAsBefore(): void
    {
        $notes = (new Reader())->parse(self::NOTES);

        self::assertSame(
            'Jane has been working way  long on the long-awaited revision of <RFC2518>.',
            $notes->text(),
        );
        self::assertSame(['{http://www.w3.org/1999/xhtml}em'], $notes->childNames());
    }

    /**
     * And the way a client takes: a dead property of mixed content, kept in
     * the store and read back. This is the door §4.3 is written about —
     * "in storage and transmission of dead properties".
     */
    public function testADeadPropertyOfMixedContentIsKeptInOrder(): void
    {
        $storage = new PropertyStorage($this->directory);
        $storage->patchProperties('/notes.txt', ['{http://example.com/ns}notes' => (new Reader())->parse(self::NOTES)]);

        $kept = $storage->properties('/notes.txt', ['{http://example.com/ns}notes'])['{http://example.com/ns}notes'] ?? null;

        self::assertInstanceOf(Element::class, $kept);
        self::assertSame(
            '<x:notes xmlns:x="http://example.com/ns" xmlns:h="http://www.w3.org/1999/xhtml">'
            . 'Jane has been working way <h:em>too</h:em> long on the long-awaited revision of '
            . '&lt;RFC2518&gt;.</x:notes>',
            $this->writtenWithTheMemosPrefixes($kept),
        );
    }

    private function written(Element $element): string
    {
        return self::withoutTheDeclaration((new Writer())->write($element));
    }

    private function writtenWithTheMemosPrefixes(Element $element): string
    {
        $writer = new Writer([
            'http://example.com/ns' => 'x',
            'http://www.w3.org/1999/xhtml' => 'h',
        ] + Writer::DEFAULT_PREFIXES);

        return self::withoutTheDeclaration($writer->write($element));
    }

    private static function withoutTheDeclaration(string $document): string
    {
        return trim(substr($document, (int) strpos($document, '?>') + 2));
    }
}
