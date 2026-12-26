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

/**
 * One element of a document that was read.
 *
 * The name carries its namespace: `{DAV:}propfind`, `{}unqualified`. That is
 * the form the whole library uses to talk about elements and properties
 * (R-XML-03), because a prefix decides nothing — the same element arrives as
 * `D:propfind`, `d:propfind` or `propfind` with a default namespace, and all
 * three are this one name.
 *
 * Deciding nothing is not the same as being nothing, which is why the spelling
 * is kept beside the name: RFC 4918 §4.3 asks a server to preserve "[prefix]"
 * on a dead property's value, because a value may hold an XPath or a schema
 * type where the prefix is content. {@see prefixes()} answers what arrived,
 * and nothing in this library but {@see Writer} reads it.
 *
 * Text is kept as it stands, whitespace and all. A `text-match` of CalDAV
 * searches for exactly what the client wrote, so trimming here would quietly
 * change what a search finds; callers that want a token — an href, a name —
 * trim it themselves.
 */
final class Element
{
    /**
     * Everything inside the element, in the order it arrived.
     *
     * **One list, because the Infoset has one.** RFC 4918 §4.3 names, on
     * every element of a dead property's value, "[children] of type element
     * or character" — character items and element items stand side by side
     * in it, so text kept beside the children rather than among them loses
     * the arrangement §4.3.1's example is there to show.
     *
     * @var list<self|string>
     */
    private array $nodes = [];

    /**
     * The elements of that list, and its characters, kept beside it.
     *
     * **Written where the data enters, read everywhere.** Reading a request
     * body asks for the children and the text over and over, several times
     * per element, while the one caller that needs the arrangement is
     * whoever writes a value out again. Both are therefore carried along as
     * the tree is built rather than picked out of the list on every
     * question.
     *
     * @var list<self>
     */
    private array $children = [];

    private string $text = '';

    /**
     * @param array<string, string> $attributes Namespaced ones keyed as
     *                                          `{namespace}localname`
     * @param array<string, string> $prefixes The spelling each namespace of
     *                                        this element arrived under,
     *                                        keyed by the namespace
     */
    public function __construct(
        private readonly string $name,
        private readonly array $attributes = [],
        private readonly array $prefixes = [],
    ) {
    }

    /**
     * The name, as `{namespace}localname`.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * The elements inside this one, in the order they arrived.
     *
     * @return list<self>
     */
    public function children(): array
    {
        return $this->children;
    }

    /**
     * Everything inside this one, elements and runs of characters alike, in
     * the order it arrived.
     *
     * This is the list RFC 4918 §4.3 preserves — "[children] of type element
     * or character" — and the only answer that holds the arrangement of
     * §4.3.1's "Example - Property with Mixed Content". {@see children()}
     * answers the elements out of it and {@see text()} the characters, which
     * is what a caller reading a request body wants; whoever writes a value
     * back out wants this one.
     *
     * @return list<self|string>
     */
    public function content(): array
    {
        return $this->nodes;
    }

    /**
     * The first child of a name, or null where there is none.
     *
     * **Reading a request body is this question over and over** — which child
     * is the `DAV:prop`, is there a `DAV:allprop` — so it is asked here
     * rather than answered again in every method and every report. A body
     * that names the same element twice is one the DTD does not describe;
     * the first is taken, and taken the same way every time, so that one
     * request cannot be read two ways. Where the element is one alternative
     * of a choice, the second one is refused instead, because there the
     * question is which of them the body asked — {@see theOnlyOneOf()}.
     *
     * @param string $name As `{namespace}localname`
     */
    public function child(string $name): ?self
    {
        foreach ($this->children() as $child) {
            if ($child->name() === $name) {
                return $child;
            }
        }

        return null;
    }

    /**
     * The one child a `( a | b )` of a grammar was answered with, or null
     * where the body named none of them. Asked with a single name, it is the
     * element a production allows at most once.
     *
     * **A production that allows one of several elements allows one.** RFC
     * 4918 A.3, headed "Example - XML Syntax Error", says of a `DAV:propfind`
     * holding both an `allprop` and a `propname`: "The definition of the
     * propfind element only allows for the allprop or the propname element,
     * not both. Thus, the above is an error and must be responded to with a
     * 400 (Bad Request)." A.2 says why a server may not pick one of them
     * instead — "There is no kindness in accepting illegal combinations of
     * XML elements. At best, it will cause an unwanted result and at worst it
     * can cause real damage."
     *
     * So a second one is refused, whether it is the other alternative or the
     * same element over again: two `DAV:prop` groups name two sets of
     * properties, and answering the first leaves a client holding a `207`
     * that says nothing went wrong.
     *
     * **An element the choice does not name is passed over**, which is §17's
     * MUST — "as if unexpected elements and attributes […] were not there" —
     * and the position of the choice among them means nothing, §17 having it
     * that "Element ordering is irrelevant unless otherwise stated". A name
     * that belongs to another branch of the same production is not passed
     * over here: it is not one of the alternatives asked about, so whoever
     * knows the production refuses it, {@see \DavServices\Dav\Method\PropFind}
     * for the `DAV:include` that comes with an `allprop` and with nothing
     * else.
     *
     * @param string ...$names The alternatives, as `{namespace}localname`
     *
     * @throws BadRequest If the body named two of them
     */
    public function theOnlyOneOf(string ...$names): ?self
    {
        $chosen = null;

        foreach ($this->children() as $child) {
            if (!in_array($child->name(), $names, true)) {
                continue;
            }

            if ($chosen !== null) {
                throw new BadRequest(sprintf(
                    'A "%s" carries "%s" and "%s", where its definition allows one: RFC 4918 A.3 makes that a syntax error rather than a choice for the server.',
                    $this->name,
                    $chosen->name(),
                    $child->name(),
                ));
            }

            $chosen = $child;
        }

        return $chosen;
    }

    /**
     * The children of these names, in the order they arrived.
     *
     * **What is not named here is not there**, which is RFC 4918 §17's MUST:
     * "clients and servers MUST process received XML documents as if
     * unexpected elements and attributes (and all children of unrecognized
     * elements) were not there. An unexpected element or attribute includes
     * one that may be used in another context but is not expected here."
     *
     * So a caller names every name its own production knows — **including
     * the branches it is going to refuse** — and judges what comes back.
     * Leaving one out would turn an illegal combination into a legal body,
     * which RFC 2518 Appendix 3 settles the other way: "There is no kindness
     * in accepting illegal combinations of XML elements."
     *
     * The sibling for a choice is {@see theOnlyOneOf()}, which refuses a
     * second one rather than handing both back.
     *
     * @param string ...$names The names this production knows, as
     *                         `{namespace}localname`
     *
     * @return list<self>
     */
    public function everyOneOf(string ...$names): array
    {
        return array_values(array_filter(
            $this->children(),
            static fn (self $child): bool => in_array($child->name(), $names, true),
        ));
    }

    /**
     * What the elements inside this one are called, in the order they came.
     *
     * This is what a `DAV:prop` holds: the properties a client asked for, and
     * the order is the client's — the reports that answer lists keep it.
     *
     * @return list<string>
     */
    public function childNames(): array
    {
        return array_map(static fn (self $child): string => $child->name(), $this->children());
    }

    /**
     * The text inside this one, as it stands.
     */
    public function text(): string
    {
        return $this->text;
    }

    /**
     * Every attribute, without the namespace declarations.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * The spelling each namespace of this element arrived under, keyed by the
     * namespace, for its own name and its attributes alike.
     *
     * **A spelling is carried beside the name, never in it.** RFC 4918 §4.3
     * asks a server to preserve "[prefix]" "for any Information Item in the
     * value", and a prefix is the one Information Item nothing may decide by:
     * every name in this library is read as `{namespace}localname` and
     * compared that way, so what is kept here is what {@see Writer} spells the
     * document with again and nothing else looks at.
     *
     * A namespace an element wrote with no prefix at all — a default
     * namespace — is not in here, because there is no spelling to keep.
     *
     * @return array<string, string>
     */
    public function prefixes(): array
    {
        return $this->prefixes;
    }

    /**
     * One attribute, or null where the element does not carry it.
     */
    public function attribute(string $name): ?string
    {
        return $this->attributes[$name] ?? null;
    }

    /**
     * Adds an element inside this one.
     *
     * @internal Used by the reader while it builds the tree; an element is not
     *           meant to be changed once it has been handed over
     */
    public function append(self $child): void
    {
        $this->nodes[] = $child;
        $this->children[] = $child;
    }

    /**
     * Adds to the text of this element.
     *
     * @internal Used by the reader while it builds the tree
     */
    public function appendText(string $text): void
    {
        // **No characters is no character item.** An element given nothing
        // stays the empty element it was, rather than gaining content with
        // nothing in it.
        if ($text === '') {
            return;
        }

        $this->text .= $text;

        $last = array_key_last($this->nodes);

        // **Runs that meet are one run.** A parser may cut a long run of
        // characters into pieces and hands a CDATA section over as a piece of
        // its own; the Infoset knows none of that, only characters, so what
        // meets is joined and the list comes out the same whatever the parser
        // did with it.
        if ($last !== null && is_string($this->nodes[$last])) {
            $this->nodes[$last] .= $text;

            return;
        }

        $this->nodes[] = $text;
    }
}
