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
 * Two things this class is careful about.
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
     *                                        write it with. A namespace that
     *                                        is not named here is given one,
     *                                        and the two in {@see self::RESERVED}
     *                                        keep theirs whatever is named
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

        $this->writeElement($writer, $root, self::namespacesOf($root));

        return $writer->outputMemory();
    }

    /**
     * Every namespace the tree uses, elements and attributes alike, each once
     * and in the order it is met.
     *
     * @return list<string>
     */
    private static function namespacesOf(Element $element): array
    {
        $namespaces = [self::namespaceOf($element->name())];

        foreach (array_keys($element->attributes()) as $attribute) {
            $namespaces[] = self::namespaceOf($attribute);
        }

        foreach ($element->children() as $child) {
            foreach (self::namespacesOf($child) as $namespace) {
                $namespaces[] = $namespace;
            }
        }

        return array_values(array_unique(array_filter(
            $namespaces,
            static fn (string $namespace): bool => $namespace !== '',
        )));
    }

    /**
     * @param list<string> $declare The namespaces to declare here, which is
     *                              the whole document's worth at the root and
     *                              nothing at all anywhere else
     */
    private function writeElement(XMLWriter $writer, Element $element, array $declare): void
    {
        // **"Element names MUST NOT have the prefix xmlns"** (§3 again), and
        // that namespace has no other prefix to offer — so there is nothing
        // legal to write. No client can ask for this: a namespace declaration
        // is not an element and {@see Reader} never hands one back.
        if (self::namespaceOf($element->name()) === self::XMLNS) {
            throw new InvalidArgumentException(sprintf('"%s" is no name an element may have.', $element->name()));
        }

        $writer->startElement($this->qualified($element->name()));

        foreach ($declare as $namespace) {
            // **A reserved namespace is not declared.** `xml` need not be
            // — "MAY, but need not, be declared" — and `xmlns` must not be,
            // so neither is: one rule, and the only one right for both.
            if (!isset(self::RESERVED[$namespace])) {
                $writer->writeAttribute('xmlns:' . $this->prefixOf($namespace), $namespace);
            }
        }

        foreach ($element->attributes() as $name => $value) {
            $writer->writeAttribute($this->qualified($name), $value);
        }

        // **One list, in the order it arrived.** RFC 4918 §4.3 preserves
        // "[children] of type element or character" on every element of a
        // value, and in the Infoset those stand side by side: writing the
        // characters first and the elements after would hand back every part
        // of §4.3.1's example and none of its sentence.
        foreach ($element->content() as $part) {
            if ($part instanceof Element) {
                $this->writeElement($writer, $part, []);

                continue;
            }

            $writer->text($part);
        }

        $writer->endElement();
    }

    /**
     * `{DAV:}response` becomes `d:response`, `{}plain` stays `plain`.
     */
    private function qualified(string $name): string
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

        return $namespace === '' ? $local : $this->prefixOf($namespace) . ':' . $local;
    }

    /**
     * The prefix a namespace is written with.
     *
     * One nobody named is given a prefix derived from the namespace itself,
     * rather than a number counted out while walking the tree. It is the same
     * prefix wherever that namespace turns up, the document always comes out
     * the same way, and the writer has nothing to remember between elements.
     */
    private function prefixOf(string $namespace): string
    {
        return $this->prefixes[$namespace] ?? 'x' . substr(md5($namespace), 0, 6);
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
