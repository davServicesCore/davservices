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
 * Three things this class is careful about.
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

        $wishes = self::wishesIn($root);

        $this->writeElement($writer, $root, $this->spellingFrom($wishes), array_keys($wishes));

        return $writer->outputMemory();
    }

    /**
     * Every namespace the tree uses, elements and attributes alike, each paired
     * with the prefix that item arrived under, in the order they are met.
     *
     * A namespace turns up once per item that uses it, not once per document:
     * {@see wishesIn()} is what folds them together.
     *
     * @return list<array{string, string}>
     */
    private static function namespacesOf(Element $element): array
    {
        $prefixes = $element->prefixes();
        $met = [];

        foreach ([$element->name(), ...array_keys($element->attributes())] as $name) {
            $namespace = self::namespaceOf($name);

            if ($namespace !== '') {
                $met[] = [$namespace, $prefixes[$namespace] ?? ''];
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
     * Every namespace of the tree, in the order it is met, against the
     * spelling the first item that named one asked for — an empty string
     * where no item named one at all.
     *
     * @return array<string, string>
     */
    private static function wishesIn(Element $root): array
    {
        $wishes = [];

        foreach (self::namespacesOf($root) as [$namespace, $wish]) {
            // **The first item that asks for a spelling keeps it**, and an
            // item that brought none is not asking: an element in a default
            // namespace would otherwise take the spelling away from the next
            // one that did write a prefix.
            if (($wishes[$namespace] ?? '') === '') {
                $wishes[$namespace] = $wish;
            }
        }

        return $wishes;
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
     *
     * @return array<string, string>
     */
    private function spellingFrom(array $wishes): array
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
            if (isset($this->prefixes[$namespace]) || !self::mayBeGranted($wish, $taken)) {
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
     * **An item that brought no spelling asks for nothing**, and needs no test
     * of its own: a name is one character at the least, so the empty string
     * fails the same pattern as `1bad` does.
     *
     * @param array<array-key, string> $taken The spellings already spoken for,
     *                                        whose keys say nothing
     */
    private static function mayBeGranted(string $wish, array $taken): bool
    {
        return !in_array($wish, $taken, true)
            && preg_match('/^[\p{L}_][\p{L}\p{N}_.\-]*$/u', $wish) === 1;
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
                $writer->writeAttribute('xmlns:' . self::prefixOf($namespace, $spelling), $namespace);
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

        return $namespace === '' ? $local : self::prefixOf($namespace, $spelling) . ':' . $local;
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
