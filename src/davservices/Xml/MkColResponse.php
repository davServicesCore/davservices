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

use DavServices\Http\Response;

/**
 * The `DAV:mkcol-response` of RFC 5689 §5.2: why an extended `MKCOL` failed.
 *
 * It looks like a `207` and is not one. Only a single resource is involved —
 * the collection that was not created — so there is no `href` to put anything
 * beside, and the document carries its `propstat` blocks on its own.
 *
 * What it says is the one thing a bare `403` cannot: which of the properties
 * the client asked for is the one the server would not have. A client that
 * learns only that it was refused can do nothing but give up or guess.
 */
final class MkColResponse
{
    /** @var list<Element> */
    private array $blocks = [];

    /**
     * Adds everything one answer has to say, grouped as §14.22 allows.
     *
     * **One `propstat` per condition**, because RFC 4918 §14.22 gives a
     * `propstat` a single `error?` and §16 has such a condition "appear
     * inside an 'error' element in the appropriate 'propstat" — the memo
     * leaves that closing apostrophe off, so the quotation stops where the
     * memo does.
     *
     * Two properties refused at the same status for different reasons are
     * therefore two blocks, and two refused for the same reason are one,
     * which is what a `propstat` is for. The ones that named no condition are
     * a block like any other.
     *
     * {@see MultiStatus::addProperties()} does the same for the `207` of a
     * `PROPPATCH`, and does it separately: these are two documents of two
     * memos, and the day one of them gains a child element of its own is the
     * day a shared routine would have to be told them apart anyway.
     *
     * @param array<int, array<string, null>> $byStatus As
     *                                                  {@see \DavServices\Dav\PropPatchResult::byStatus()}
     *                                                  gives it
     * @param array<string, Element|string> $errors As
     *                                              {@see \DavServices\Dav\PropPatchResult::errors()}
     *                                              gives it
     */
    public function addProperties(array $byStatus, array $errors = []): void
    {
        foreach ($byStatus as $status => $properties) {
            $names = array_keys($properties);
            $conditions = [];

            foreach ($names as $name) {
                $condition = $errors[$name] ?? null;

                // **Strict, and that is the whole of the rule**: two names are
                // the same condition where they read the same, two elements
                // only where they *are* the same one, and nothing matches
                // nothing. The identity half matters because §16 lets an
                // element carry "child elements with specific error
                // information" — two refusals naming one condition with
                // different detail inside are two fates.
                if (!in_array($condition, $conditions, true)) {
                    $conditions[] = $condition;
                }
            }

            foreach ($conditions as $condition) {
                $this->add($status, self::whatNamed($condition, $names, $errors), $condition);
            }
        }
    }

    /**
     * The properties of this status that named this condition, in the order
     * the request named them.
     *
     * @param list<string> $names
     * @param array<string, Element|string> $errors
     *
     * @return list<string>
     */
    private static function whatNamed(Element|string|null $condition, array $names, array $errors): array
    {
        $found = [];

        foreach ($names as $name) {
            if (($errors[$name] ?? null) === $condition) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /**
     * Adds the properties that all fared the same way.
     *
     * @param list<string> $properties Names as `{namespace}localname`
     * @param Element|string|null $error A precondition of RFC 4918 §16 or
     *                                   RFC 5689 §3.3 where one applies: its
     *                                   name where the element is empty, the
     *                                   element itself where it carries
     *                                   detail of its own
     */
    public function add(int $status, array $properties, Element|string|null $error = null): void
    {
        $block = new Element('{DAV:}propstat');
        $prop = new Element('{DAV:}prop');

        foreach ($properties as $name) {
            // The name alone: this says what could not be set, and repeating
            // the value the client just sent adds nothing it does not have.
            $prop->append(new Element($name));
        }

        $block->append($prop);
        $block->append(self::status($status));

        if ($error !== null) {
            $failed = new Element('{DAV:}error');

            // A name is the empty element it stands for; an element is itself,
            // because RFC 4918 §16 lets a condition carry "child elements with
            // specific error information" and throwing that away would leave
            // the client with the headline and none of the news.
            $failed->append($error instanceof Element ? $error : new Element($error));
            $block->append($failed);
        }

        $this->blocks[] = $block;
    }

    /**
     * The whole document, ready for the writer.
     */
    public function toElement(): Element
    {
        $document = new Element('{DAV:}mkcol-response');

        foreach ($this->blocks as $block) {
            $document->append($block);
        }

        return $document;
    }

    /**
     * `HTTP/1.1 403 Forbidden`. The phrase comes from the response object, so
     * that the library says the same thing in a status line and in a body.
     */
    private static function status(int $status): Element
    {
        $element = new Element('{DAV:}status');

        $element->appendText(rtrim(sprintf('HTTP/1.1 %d %s', $status, (new Response($status))->reason())));

        return $element;
    }
}
