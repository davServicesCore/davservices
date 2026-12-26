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

namespace DavServices\Xml;

use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\Exception\PayloadTooLarge;
use XMLReader;

/**
 * Reads the XML a client sent, and nothing else.
 *
 * This is the most exposed class in the library: it is handed whatever an
 * unauthenticated stranger cared to send. Three rules follow from that.
 *
 * **Nothing is fetched.** Every document type declaration is refused, entities
 * and all (R-XML-04). A DAV request has no use for one, and telling a harmless
 * declaration from a dangerous one is exactly the judgement a parser should
 * not have to make: it is how `file:///etc/passwd` ends up in a response, and
 * how ten nested entities turn one line into three gigabytes.
 *
 * **Which refusal it is, though, is said out loud.** No judgement decides
 * whether a declaration is read — none is — only what the refusal is called:
 * one that names something outside the document is a `403` carrying RFC 4918
 * §16's `DAV:no-external-entities`, which §20.6 asks for of this very policy,
 * and one that names nothing keeps the plain `400`.
 *
 * **Nothing runs away.** Size, depth and the number of elements are capped —
 * never a memory error, never a server still chewing (R-XML-05). Two of the
 * three caps measure an amount of content, and past them the answer is the
 * `413` of RFC 9110 §15.5.14, which is for content "larger than the server is
 * willing or able to process". The depth is not an amount but a shape, and
 * keeps the `400` that RFC 4918 §20.2 allows a server refusing to be worn
 * down (R-HTTP-12).
 *
 * **Prefixes mean nothing.** An element is named by its namespace URI and its
 * local name (R-XML-03); whether a client writes `D:`, `d:` or a default
 * namespace is its own business.
 *
 * It is built on `XMLReader` rather than on `simplexml`, as R-XML-01 requires:
 * a pull parser can stop when a document goes past a cap, while a tree parser
 * has already built the whole thing by the time anyone could ask.
 */
final class Reader
{
    /** Generous for DAV: a multiget of five thousand hrefs is a fifth of it. */
    public const DEFAULT_MAXIMUM_BYTES = 1_048_576;

    /** DAV documents are shallow; ten would do, and a hundred leaves room. */
    public const DEFAULT_MAXIMUM_DEPTH = 100;

    /** Twice what the largest report R-CAL-08 allows would need. */
    public const DEFAULT_MAXIMUM_ELEMENTS = 10_000;

    /** The nodes that carry text; everything else in a body is markup. */
    private const TEXT_NODES = [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE];

    /** The namespace a namespace declaration is itself in. */
    private const XMLNS = 'http://www.w3.org/2000/xmlns/';

    public function __construct(
        private readonly int $maximumBytes = self::DEFAULT_MAXIMUM_BYTES,
        private readonly int $maximumDepth = self::DEFAULT_MAXIMUM_DEPTH,
        private readonly int $maximumElements = self::DEFAULT_MAXIMUM_ELEMENTS,
    ) {
    }

    /**
     * The ceiling on a body's size, for whoever reads the body before this.
     *
     * A caller that hands over a string has already spent the memory the cap
     * was there to save. {@see \DavServices\Http\Body} can stop one byte past
     * the ceiling instead — but only if it is told where the ceiling is, and
     * a second copy of the figure would be a second place to keep right.
     */
    public function maximumBytes(): int
    {
        return $this->maximumBytes;
    }

    /**
     * Reads a document and hands back its root element.
     *
     * @throws BadRequest If the document is nested too deeply, is not well
     *                    formed, or carries a document type declaration that
     *                    names nothing outside it
     * @throws Forbidden If it carries one that does
     * @throws PayloadTooLarge If it is longer, or holds more elements, than
     *                         this reader takes
     */
    public function parse(string $document): Element
    {
        if (strlen($document) > $this->maximumBytes) {
            throw new PayloadTooLarge(
                sprintf('The XML body is longer than the %d bytes allowed.', $this->maximumBytes),
            );
        }

        // PHP refuses an empty document with a ValueError of its own, which
        // would reach a client as a 500. What a body of nothing means is for
        // the method to decide — a PROPFIND without one asks for allprop —
        // and by the time it reaches here the request makes no sense.
        if ($document === '') {
            throw new BadRequest('The XML body is empty.');
        }

        $errors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            return $this->read($document);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws PayloadTooLarge
     */
    private function read(string $document): Element
    {
        // LIBXML_NONET is belt and braces: the document type declaration that
        // could name a URL is refused below in any case.
        $reader = XMLReader::XML($document, null, LIBXML_NONET);

        // @codeCoverageIgnoreStart
        // PHP declares a false here — and a true, from the object form this
        // does not use. libxml produces neither for a document that is not
        // empty, and an empty one is refused above. Caught all the same: a
        // fatal error would be a worse answer than a 400, and no test can
        // bring the library into this state.
        if (!$reader instanceof XMLReader) {
            throw new BadRequest('The XML body could not be opened for reading.');
        }
        // @codeCoverageIgnoreEnd

        return $this->readInto($reader, $document);
    }

    /**
     * Reads every node of the document into a tree.
     *
     * Elements are hung under whatever was last seen one level up, which is
     * all a well-formed document needs: libxml has already made sure the tags
     * match, so there is nothing here to keep a stack for.
     *
     * @throws BadRequest
     * @throws Forbidden
     * @throws PayloadTooLarge
     */
    private function readInto(XMLReader $reader, string $body): Element
    {
        $document = new Element('{}');
        $byDepth = [];
        $elements = 0;

        while ($this->step($reader)) {
            // Whether there is a declaration at all is libxml's to say, and
            // this is where it says it. What the declaration names is read
            // from the body instead, because `readOuterXml()` hands back
            // nothing for this node on libxml 2.12 and later.
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                self::refuseTheDeclaration($body);
            }

            $this->handle($reader, $document, $byDepth, $elements);
        }

        $root = $document->children()[0] ?? null;

        // @codeCoverageIgnoreStart
        // A document without a root element is not well formed, and libxml has
        // refused it above before ever getting here. The contract of this
        // method says it hands back an element, and this is what holds it.
        if ($root === null) {
            throw new BadRequest('The XML body holds no element.');
        }
        // @codeCoverageIgnoreEnd

        return $root;
    }

    /**
     * Deals with one node of the document.
     *
     * @param array<int, Element> $byDepth The element last opened at each depth
     * @param int $elements How many have been seen, for the cap
     *
     * @throws BadRequest
     * @throws PayloadTooLarge
     */
    private function handle(XMLReader $reader, Element $document, array &$byDepth, int &$elements): void
    {
        if (in_array($reader->nodeType, self::TEXT_NODES, true)) {
            self::parentOf($byDepth, $reader->depth, $document)->appendText($reader->value);

            return;
        }

        if ($reader->nodeType === XMLReader::ELEMENT) {
            $this->openElement($reader, $document, $byDepth, $elements);
        }
    }

    /**
     * Refuses a document type declaration, naming the condition it failed
     * where this specification has one for it.
     *
     * **A declaration that reaches outside has its own condition**, and RFC
     * 4918 §16 says so in its entry for it: "If the server rejects a client
     * request because the request body contains an external entity, the
     * server SHOULD use this error." §20.6 asks for it of exactly the policy
     * above: "If a server chooses not to handle external XML entities, it
     * SHOULD respond to requests containing external entities with the
     * 'no-external-entities' condition code." The status is the entry's own,
     * "Use with: 403 Forbidden", and it meets the test §16's introduction
     * gives for that code, "if the request should not be repeated because it
     * will always fail" — nothing here will ever fetch one.
     *
     * **Every other declaration keeps the plain `400`.** Both of those
     * sentences hang on a body that contains an external entity, and one that
     * holds nothing to fetch is refused by the stricter rule of this class
     * rather than by the case the memo describes. A condition that is not
     * true of what a client sent would be worse than none, because §16's
     * introduction has the client deciding on it: "the client must always be
     * able to take a reasonable course of action based only on the numeric
     * code."
     *
     * @param string $body The document as the client sent it, because this is
     *                     read from the text and not from the parser: libxml
     *                     hands back nothing for a `DOC_TYPE` node from
     *                     version 2.12 on, and a `403` that depends on the
     *                     build of a library is no answer at all
     *
     * @throws Forbidden Where the declaration names something to fetch
     * @throws BadRequest Where it names nothing
     */
    private static function refuseTheDeclaration(string $body): never
    {
        if (self::reachesOutsideTheDocument($body)) {
            throw new Forbidden(
                'The XML body names an external entity, which is not fetched here.',
                '{DAV:}no-external-entities',
            );
        }

        throw new BadRequest('The XML body carries a document type declaration, which is not read here.');
    }

    /**
     * Whether the declaration in this body names anything outside it.
     *
     * **Two shapes count, and RFC 4918 §20.6 is what names them**: "An
     * external XML entity can be used to append or modify the document type
     * declaration (DTD) associated with an XML document. An external XML
     * entity can also be used to include XML within the content of an XML
     * document." So an identifier on the declaration itself counts, not only
     * one on an entity declared inside it.
     *
     * **This reads the body rather than the parser**, which is what makes it
     * the same answer on every build: `XMLReader::readOuterXml()` gives the
     * declaration back on libxml 2.10 and nothing on 2.12, so a server's
     * answer would have depended on which one it was linked against. The
     * caller only ever asks once libxml has reported the declaration, so
     * there is one in here.
     *
     * **What cannot be markup is passed over first**, and XML makes each of
     * the three unambiguous: a comment ends at the first `-->`, a processing
     * instruction at the first `?>`, a CDATA section at the first `]]>`. Then
     * the quoted literals go, because a value is not markup either — an
     * entity whose value merely spells the keyword names nothing, and XML
     * gives a literal one delimiter and forbids that delimiter inside it,
     * which makes the delimited runs exactly the literals. What is left can
     * only be the declaration: character data may not hold a `<` at all.
     *
     * **Where the keyword stands says what it is.** In `<!ENTITY xxe SYSTEM`
     * it introduces an identifier; in `<!ENTITY SYSTEM` it is the entity's own
     * name and names nothing, so what tells them apart is the name in
     * between. A notation is left out on purpose: it names a format rather
     * than XML to include, nothing fetches it, and §20.6 speaks of entities.
     *
     * **The keyword needs no word boundary after it.** Only a literal or the
     * keyword may stand where this looks, the literals are gone by then, and
     * anything else there is a declaration libxml has already refused: a
     * probe of `<!ENTITY x SYSTEMATIC "y">` never reaches this method, because
     * libxml answers "entity x not terminated" first.
     *
     * **Where a pass fails, nothing is claimed**: an empty string is looked
     * at instead, and the refusal keeps the plain status. A condition is only
     * ever named off text that was really read.
     */
    private static function reachesOutsideTheDocument(string $body): bool
    {
        $markup = preg_replace('~<!--.*?-->|<\?.*?\?>|<!\[CDATA\[.*?]]>~s', '', $body);
        $markup = preg_replace('~"[^"]*"|\'[^\']*\'~', '', $markup ?? '');

        return preg_match('~<!(?:DOCTYPE|ENTITY)\s+(?:%\s+)?[^\s>]+\s+(?:SYSTEM|PUBLIC)~', $markup ?? '') === 1;
    }

    /**
     * @param array<int, Element> $byDepth
     *
     * @throws BadRequest If the element sits deeper than this reader walks
     * @throws PayloadTooLarge If it is one element more than this reader takes
     */
    private function openElement(XMLReader $reader, Element $document, array &$byDepth, int &$elements): void
    {
        // Ten thousand elements are more content than this server is willing to
        // process, however few bytes they take, and that is RFC 9110 §15.5.14's
        // own description of a `413`. The levels below are not more content but
        // another shape, which is why the two caps answer differently.
        if (++$elements > $this->maximumElements) {
            throw new PayloadTooLarge(
                sprintf('The XML body holds more than the %d elements allowed.', $this->maximumElements),
            );
        }

        if ($reader->depth >= $this->maximumDepth) {
            throw new BadRequest(
                sprintf('The XML body is nested deeper than the %d levels allowed.', $this->maximumDepth),
            );
        }

        $element = new Element(
            self::nameOf($reader),
            self::attributesOf($reader),
            self::prefixesOf($reader),
        );

        self::parentOf($byDepth, $reader->depth, $document)->append($element);
        $byDepth[$reader->depth] = $element;
    }

    /**
     * What a node at this depth belongs to: the element last opened one level
     * up, or the document holder where there is none — which is the root.
     *
     * @param array<int, Element> $byDepth
     */
    private static function parentOf(array $byDepth, int $depth, Element $document): Element
    {
        return $byDepth[$depth - 1] ?? $document;
    }

    /**
     * One step through the document, turning whatever libxml collected on the
     * way into a refusal of our own.
     *
     * @throws BadRequest
     */
    private function step(XMLReader $reader): bool
    {
        $more = $reader->read();
        $error = libxml_get_last_error();

        if ($error !== false) {
            throw new BadRequest(sprintf(
                'The XML body could not be read: %s (line %d).',
                trim($error->message),
                $error->line,
            ));
        }

        return $more;
    }

    /**
     * `{namespace}localname`, with an empty namespace where the element has none.
     */
    private static function nameOf(XMLReader $reader): string
    {
        return '{' . $reader->namespaceURI . '}' . $reader->localName;
    }

    /**
     * Every attribute except the namespace declarations, which are not data:
     * they are what gives the names around them their meaning, and handing
     * them out would have every reader filtering them back out.
     *
     * @return array<string, string>
     */
    private static function attributesOf(XMLReader $reader): array
    {
        if (!$reader->hasAttributes) {
            return [];
        }

        $attributes = [];

        $reader->moveToFirstAttribute();

        do {
            if ($reader->namespaceURI !== self::XMLNS) {
                $attributes[self::attributeNameOf($reader)] = $reader->value;
            }
        } while ($reader->moveToNextAttribute());

        $reader->moveToElement();

        return $attributes;
    }

    /**
     * The spelling the element's own name and each of its attributes arrived
     * under, keyed by namespace.
     *
     * **This is the one place a prefix is read.** RFC 4918 §4.3 asks a server
     * to preserve "[prefix]" "for any Information Item in the value", so it is
     * taken off the document here and handed to the element beside its name,
     * where {@see Writer} can spell the namespace the same way again and
     * nothing that decides anything can reach it (R-XML-03).
     *
     * A name in no namespace has no spelling to keep. A name in a **default**
     * namespace has one, and it is the empty string: the Information Set says
     * of such a name that its `[prefix]` "has no value", and that no value is
     * "distinct from each other and from all other values", so a server that
     * puts a prefix in front of it has changed the item rather than kept it.
     * A namespace declaration is not an item of the value either — it is what
     * gives the names around it their meaning — so it is passed over as it is
     * in {@see attributesOf()}.
     *
     * @return array<string, string>
     */
    private static function prefixesOf(XMLReader $reader): array
    {
        $prefixes = self::spellingOf($reader, []);
        $onAnAttribute = $reader->moveToFirstAttribute();

        // **The element is asked first and the attributes after it**, which is
        // the order the document has them in — so an element and an attribute
        // that write one namespace two ways leave the element's spelling
        // standing. An element with no attributes walks none of this, which is
        // why the walk asks the reader rather than `hasAttributes`: a guard
        // for that case would say nothing a probe could tell apart.
        while ($onAnAttribute) {
            if ($reader->namespaceURI !== self::XMLNS) {
                $prefixes = self::spellingOf($reader, $prefixes);
            }

            $onAnAttribute = $reader->moveToNextAttribute();
        }

        $reader->moveToElement();

        return $prefixes;
    }

    /**
     * The spelling of whatever the reader stands on, added to the ones found
     * already — the first item to name a namespace is the one recorded.
     *
     * @param array<string, string> $prefixes
     *
     * @return array<string, string>
     */
    private static function spellingOf(XMLReader $reader, array $prefixes): array
    {
        if ($reader->namespaceURI === '') {
            return $prefixes;
        }

        // **A spelling beats none, and the first spelling beats a second.** An
        // attribute is in a namespace only through a prefix — "The namespace
        // name for an unprefixed attribute name always has no value" — so
        // where one item of an element writes a namespace bare and another
        // writes it with a prefix, the prefix is the only spelling of the two
        // that can carry both names.
        if (($prefixes[$reader->namespaceURI] ?? '') === '') {
            $prefixes[$reader->namespaceURI] = $reader->prefix;
        }

        return $prefixes;
    }

    /**
     * An attribute without a prefix is in no namespace at all — unlike an
     * element it is not taken into the default one (Namespaces in XML §6.2),
     * so it keeps its plain name.
     */
    private static function attributeNameOf(XMLReader $reader): string
    {
        return $reader->namespaceURI === ''
            ? $reader->localName
            : '{' . $reader->namespaceURI . '}' . $reader->localName;
    }
}
