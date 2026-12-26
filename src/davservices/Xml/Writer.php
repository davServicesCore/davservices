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

use InvalidArgumentException;
use XMLWriter;

/**
 * Writes an element tree out as the XML a client receives.
 *
 * Four things this class is careful about.
 *
 * **Everything is escaped.** A display name a user chose, a path with an
 * ampersand in it, a message from a backend — all of it goes out inside XML
 * that clients parse, and a value that could close its own element would be a
 * defect in every response at once. `XMLWriter` escapes text and attribute
 * values, and nothing is written any other way.
 *
 * **Every namespace is declared at the root.** Declaring one where it is first
 * used is legal, but a `PROPFIND` answer would then repeat its declarations on
 * every one of two hundred responses, and more than one client in the wild
 * reads only what the root declares. The tree is walked once to collect the
 * namespaces before a byte is written.
 *
 * **A spelling a client wrote is written back.** RFC 4918 §4.3 asks a server
 * to preserve "[prefix]" on a dead property's value, because a value may hold
 * an XPath or a schema type where a prefix is content rather than spelling, so
 * that walk collects what each namespace arrived under as well. A wish is
 * granted where granting it keeps the document correct, which §8.2 asks for
 * with a MUST — so what a deployment named, what another namespace of the
 * document already has, and the two names of {@see self::RESERVED} are not a
 * wish's to take.
 *
 * **And no prefix at all is a spelling too.** It is the one a document can
 * hold only once — a default namespace declaration at the root is in force
 * everywhere under it — so the first namespace to ask for it that nobody
 * wrote a prefix for is written that way and the rest are not. A namespace
 * with an attribute in it never asks, and a document with an element in no
 * namespace has none to give: see {@see self::bareIn()} and
 * {@see self::everyElementIsNamespaced()} for why each of those is a MUST
 * rather than a nicety.
 */
final class Writer
{
    /** The one namespace every DAV document uses, with the prefix everybody knows. */
    public const DEFAULT_PREFIXES = ['DAV:' => 'd'];

    /**
     * The two namespaces that are nobody's to name.
     *
     * "Namespaces in XML 1.0" §3, under "Reserved Prefixes and Namespace
     * Names": `xml` is bound to the first of them by definition and "MUST NOT
     * be bound to any other namespace name", while "Other prefixes MUST NOT be
     * bound to this namespace name"; `xmlns` is bound to the second, which
     * "MUST NOT be declared" at all. RFC 4918 §8.2 makes both this server's
     * business, because "All XML used in either requests or responses MUST be,
     * at minimum, well formed and use namespaces correctly".
     */
    private const RESERVED = [
        'http://www.w3.org/XML/1998/namespace' => 'xml',
        self::XMLNS => 'xmlns',
    ];

    /** The second of them, named on its own because an element may not be in it. */
    private const XMLNS = 'http://www.w3.org/2000/xmlns/';

    /** @var array<string, string> */
    private readonly array $prefixes;

    /**
     * @param array<string, string> $prefixes Namespace URI => the prefix to
     *                                        write it with, which nothing a
     *                                        client wrote can take away. A
     *                                        namespace that is not named here
     *                                        is written as it arrived where
     *                                        that is free and with a derived
     *                                        prefix otherwise, and the two in
     *                                        {@see self::RESERVED} keep theirs
     *                                        whatever is named
     *
     * @throws InvalidArgumentException If the map would bind a reserved prefix
     *                                  to another namespace, or a reserved
     *                                  namespace to another prefix
     */
    public function __construct(array $prefixes = self::DEFAULT_PREFIXES)
    {
        foreach ($prefixes as $namespace => $prefix) {
            // **Said here rather than ignored later.** A writer that took the
            // map and then quietly wrote something else would hide the one
            // thing the deployment wanted to know.
            $spokenFor = array_search($prefix, self::RESERVED, true);

            if ($spokenFor !== false && $spokenFor !== $namespace) {
                throw new InvalidArgumentException(sprintf(
                    '"%s" is the prefix of "%s" and may be bound to nothing else.',
                    $prefix,
                    $spokenFor,
                ));
            }

            $written = self::RESERVED[$namespace] ?? $prefix;

            if ($written !== $prefix) {
                throw new InvalidArgumentException(sprintf(
                    '"%s" is written with "%s" and with no other prefix.',
                    $namespace,
                    $written,
                ));
            }
        }

        // **The reservation belongs in the map**, not in a second lookup
        // beside it: the two namespaces are then written like any other, and
        // what the map says about them has just been held to the memo.
        $this->prefixes = $prefixes + self::RESERVED;
    }

    /**
     * The document, as a string ready to be sent.
     */
    public function write(Element $root): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');

        $met = self::namespacesOf($root);
        $wishes = self::wishesIn($met);
        $bare = self::everyElementIsNamespaced($root) ? self::bareIn($met) : [];

        $this->writeElement($writer, $root, $this->spellingFrom($wishes, $bare), array_keys($wishes));

        return $writer->outputMemory();
    }

    /**
     * Every namespace the tree uses, elements and attributes alike, each paired
     * with the spelling that item arrived under, in the order they are met.
     *
     * The spelling is a prefix, or the empty string where the item was written
     * with no prefix at all, or **null** where the item carries no spelling —
     * which is every element this library built rather than read.
     *
     * A namespace turns up once per item that uses it, not once per document:
     * {@see wishesIn()} and {@see bareIn()} are what fold them together.
     *
     * Each pair says last whether it came off an attribute rather than off the
     * element's own name, which {@see bareIn()} is what asks.
     *
     * @return list<array{string, ?string, bool}>
     */
    private static function namespacesOf(Element $element): array
    {
        $prefixes = $element->prefixes();
        $met = [];

        // **The element's own name is the first of these**, which is what the
        // position is asked about: everything after it is an attribute.
        foreach ([$element->name(), ...array_keys($element->attributes())] as $position => $name) {
            $namespace = self::namespaceOf($name);

            if ($namespace !== '') {
                $met[] = [$namespace, $prefixes[$namespace] ?? null, $position > 0];
            }
        }

        foreach ($element->children() as $child) {
            foreach (self::namespacesOf($child) as $pair) {
                $met[] = $pair;
            }
        }

        return $met;
    }

    /**
     * Every namespace of the tree, in the order it is met, against the prefix
     * the first item that wrote one asked for — an empty string where no item
     * wrote a prefix at all.
     *
     * That empty string says two things at once, and {@see bareIn()} is what
     * tells them apart: a namespace a client wrote with no prefix, and one
     * that only elements this library built ever used.
     *
     * @param list<array{string, ?string, bool}> $met
     *
     * @return array<string, string>
     */
    private static function wishesIn(array $met): array
    {
        $wishes = [];

        foreach ($met as [$namespace, $wish]) {
            // **The first item that writes a prefix keeps it**, and an item
            // that wrote none is not asking for one: an element in a default
            // namespace would otherwise take the spelling away from the next
            // one that did write a prefix — and that next one may be an
            // attribute, which has no other way to be in the namespace at all.
            if (($wishes[$namespace] ?? '') === '') {
                $wishes[$namespace] = $wish ?? '';
            }
        }

        return $wishes;
    }

    /**
     * The namespaces some item of the tree was written in with no prefix at
     * all, and that no attribute of it is in.
     *
     * **This is what tells a value a client wrote from an answer this library
     * built.** A built element carries no spelling, so nothing of it lands
     * here, and a namespace only such elements use is written with a derived
     * prefix exactly as before: RFC 4918 §4.3 asks a server to keep what a
     * client wrote and says nothing about what the server writes itself.
     *
     * **And an attribute takes the namespace back out again.** "Default
     * namespace declarations do not apply directly to attribute names"
     * ("Namespaces in XML 1.0" §6.2), and "The namespace name for an
     * unprefixed attribute name always has no value" — so an attribute is in a
     * namespace only through a prefix, and writing that namespace bare would
     * put the attribute in none. §8.2 wants namespaces used "correctly" with a
     * MUST, which outranks §4.3's SHOULD, so the prefix is what it keeps.
     *
     * **Two lists rather than two sets**, because only the namespaces
     * themselves are ever read: writing `true` beside each of them would say
     * something about those values that nothing here asks, and a probe that
     * wrote `false` instead could not be told apart.
     *
     * @param list<array{string, ?string, bool}> $met
     *
     * @return array<int, string>
     */
    private static function bareIn(array $met): array
    {
        $bare = [];
        $onAttributes = [];

        foreach ($met as [$namespace, $wish, $onAnAttribute]) {
            if ($onAnAttribute) {
                $onAttributes[] = $namespace;
            }

            if ($wish === '') {
                $bare[] = $namespace;
            }
        }

        return array_diff($bare, $onAttributes);
    }

    /**
     * Whether every element of the tree is in a namespace.
     *
     * **A document with an element in no namespace has no default namespace to
     * give.** A default declaration is in force on every unprefixed element
     * name under it, so such an element would have to undeclare it again with
     * `xmlns=""`, and anything below that which is in the default namespace
     * would have to declare it a third time — scope-chasing this writer does
     * not do, because every declaration it writes sits on the root.
     *
     * RFC 4918 §4.3 is what settles it rather than taste: it keeps
     * "[namespace name]" on every element with a MUST and "[prefix]" with a
     * SHOULD, so where the two cannot both be had the prefix is what gives
     * way.
     *
     * Attributes are not asked, because that same declaration never reaches
     * one: "Default namespace declarations do not apply directly to attribute
     * names" ("Namespaces in XML 1.0" §6.2).
     */
    private static function everyElementIsNamespaced(Element $element): bool
    {
        if (self::namespaceOf($element->name()) === '') {
            return false;
        }

        foreach ($element->children() as $child) {
            if (!self::everyElementIsNamespaced($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The prefixes this document is written with that are not the derived one
     * — the deployment's own, and the wishes that could be granted.
     *
     * **A spelling is kept where keeping it is allowed.** RFC 4918 §4.3 asks
     * for "[prefix]" with a SHOULD, and §8.2 asks for namespaces used
     * "correctly" with a MUST; where the two meet, the MUST decides. So a
     * namespace a deployment named keeps the prefix it was given, two
     * namespaces never share one spelling, and whatever is left over is
     * written with a prefix derived from the namespace itself, which belongs
     * to that namespace alone and is therefore always free.
     *
     * @param array<string, string> $wishes
     * @param array<int, string> $bare The namespaces that may be written
     *                                 with no prefix at all
     *
     * @return array<string, string>
     */
    private function spellingFrom(array $wishes, array $bare): array
    {
        // **Only the values of this map are read**, by `in_array`, so it goes
        // in as it stands: taking `array_values` of it first would say
        // something about the keys that nothing here asks.
        $taken = self::RESERVED;

        foreach (array_keys($wishes) as $namespace) {
            $taken[] = $this->prefixes[$namespace] ?? self::derivedFrom($namespace);
        }

        $spelling = $this->prefixes;

        foreach ($wishes as $namespace => $wish) {
            // **What the deployment named is not a wish's to take**, and a
            // namespace it named is written its way whatever a client wrote.
            if (isset($this->prefixes[$namespace])) {
                continue;
            }

            // **An item that brought no spelling asks for nothing.** The empty
            // wish of a namespace nobody wrote bare is that one, and not a
            // wish for the document's default.
            if ($wish === '' && !in_array($namespace, $bare, true)) {
                continue;
            }

            if (!self::mayBeGranted($wish, $taken)) {
                continue;
            }

            $spelling[$namespace] = $wish;
            $taken[] = $wish;
        }

        return $spelling;
    }

    /**
     * Whether a value may be written as the client wrote it.
     *
     * Nobody may have a spelling that is spoken for, and nobody may have one
     * that is no XML name: §8.2 wants what this server sends to be "well
     * formed", and a prefix is part of a name. Nothing a client sends can fail
     * that test — a parser would not have read the document — so what this
     * guards against is a caller of this library inventing one.
     *
     * **No prefix at all is the one spelling that is no name and is granted
     * anyway.** It is written as `xmlns="…"` rather than as part of a name, so
     * the pattern has nothing to say about it, and {@see spellingFrom()} has
     * already made sure that only a namespace a client wrote that way gets
     * this far. What `$taken` then does is keep the second asker off it: a
     * document has one default namespace, not one per namespace.
     *
     * @param array<array-key, string> $taken The spellings already spoken for,
     *                                        whose keys say nothing
     */
    private static function mayBeGranted(string $wish, array $taken): bool
    {
        return !in_array($wish, $taken, true)
            && ($wish === '' || preg_match('/^[\p{L}_][\p{L}\p{N}_.\-]*$/u', $wish) === 1);
    }

    /**
     * The spelling a namespace nobody named is written with.
     *
     * It is derived from the namespace itself rather than counted out while
     * walking the tree: it is the same prefix wherever that namespace turns
     * up, the document always comes out the same way, and no two namespaces
     * can ever ask for it.
     */
    private static function derivedFrom(string $namespace): string
    {
        return 'x' . substr(md5($namespace), 0, 6);
    }

    /**
     * @param array<string, string> $spelling The prefixes of this document
     *                                        that are not the derived one
     * @param list<string> $declare The namespaces to declare here,
     *                              which is the whole document's
     *                              worth at the root and nothing at
     *                              all anywhere else
     */
    private function writeElement(XMLWriter $writer, Element $element, array $spelling, array $declare): void
    {
        // **"Element names MUST NOT have the prefix xmlns"** (§3 again), and
        // that namespace has no other prefix to offer — so there is nothing
        // legal to write. No client can ask for this: a namespace declaration
        // is not an element and {@see Reader} never hands one back.
        if (self::namespaceOf($element->name()) === self::XMLNS) {
            throw new InvalidArgumentException(sprintf('"%s" is no name an element may have.', $element->name()));
        }

        $writer->startElement(self::qualified($element->name(), $spelling));

        foreach ($declare as $namespace) {
            // **A reserved namespace is not declared.** `xml` need not be
            // — "MAY, but need not, be declared" — and `xmlns` must not be,
            // so neither is: one rule, and the only one right for both.
            if (!isset(self::RESERVED[$namespace])) {
                $prefix = self::prefixOf($namespace, $spelling);

                $writer->writeAttribute($prefix === '' ? 'xmlns' : 'xmlns:' . $prefix, $namespace);
            }
        }

        foreach ($element->attributes() as $name => $value) {
            $writer->writeAttribute(self::qualified($name, $spelling), $value);
        }

        // **One list, in the order it arrived.** RFC 4918 §4.3 preserves
        // "[children] of type element or character" on every element of a
        // value, and in the Infoset those stand side by side: writing the
        // characters first and the elements after would hand back every part
        // of §4.3.1's example and none of its sentence.
        foreach ($element->content() as $part) {
            if ($part instanceof Element) {
                $this->writeElement($writer, $part, $spelling, []);

                continue;
            }

            $writer->text($part);
        }

        $writer->endElement();
    }

    /**
     * `{DAV:}response` becomes `d:response`, `{}plain` stays `plain`.
     *
     * @param array<string, string> $spelling The prefixes of this document
     *                                        that are not the derived one
     */
    private static function qualified(string $name, array $spelling): string
    {
        $end = strpos($name, '}');

        // An attribute may carry a plain name with no braces at all, and it
        // keeps it: unlike an element it is in no namespace unless a prefix
        // puts it in one (Namespaces in XML §6.2).
        if ($end === false) {
            return $name;
        }

        $namespace = substr($name, 1, $end - 1);
        $local = substr($name, $end + 1);

        if ($namespace === '') {
            return $local;
        }

        // **A namespace written as the document's default puts nothing in
        // front of the name**, which is the whole of what §4.3 asks be kept
        // here: of such a name the Information Set says its `[prefix]` "has no
        // value".
        $prefix = self::prefixOf($namespace, $spelling);

        return $prefix === '' ? $local : $prefix . ':' . $local;
    }

    /**
     * The prefix a namespace is written with: the one chosen for it where
     * anybody chose, and the derived one everywhere else.
     *
     * @param array<string, string> $spelling The prefixes of this document
     *                                        that are not the derived one
     */
    private static function prefixOf(string $namespace, array $spelling): string
    {
        return $spelling[$namespace] ?? self::derivedFrom($namespace);
    }

    /**
     * The namespace out of a `{namespace}localname`.
     */
    private static function namespaceOf(string $name): string
    {
        $end = strpos($name, '}');

        return $end === false ? '' : substr($name, 1, $end - 1);
    }
}
