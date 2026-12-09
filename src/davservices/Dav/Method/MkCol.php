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

namespace DavServices\Dav\Method;

use DavServices\Dav\Event\AfterBind;
use DavServices\Dav\Event\AfterCreateCollection;
use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Event\BeforeCreateCollection;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\ICollection;
use DavServices\Dav\IExtendedCollection;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Conflict;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\MethodNotAllowed;
use DavServices\Exception\UnsupportedMediaType;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\MkColResponse;

/**
 * Answers `MKCOL`: a collection is created, plain or of a kind the client asks
 * for (R-DAV-08).
 *
 * The plain form of RFC 4918 §9.3 is the whole of it for most clients: no
 * body, `201`, done. Two refusals are what keep a tree from filling up with
 * things nobody asked for. **A path that is taken is a `405`**, never a
 * replacement of what is there. **A missing parent collection is a `409`**,
 * never a quiet creation of the ancestors: that is how one typo becomes a tree
 * of empty collections.
 *
 * The extended form of RFC 5689 is what makes calendars and address books
 * possible: in one request the client says what kind of collection it wants
 * and what properties it is to carry, and the request either succeeds whole or
 * changes nothing. A property that cannot be set is **not** quietly skipped —
 * nothing is created, and the answer names the property, because a client told
 * `201` would go on believing its calendar has the name and the colour it
 * asked for.
 *
 * What a backend can make is the backend's business: a collection that
 * implements {@see IExtendedCollection} is handed the request whole, and one
 * that does not can make plain collections and says so with
 * `DAV:valid-resourcetype` for anything else.
 *
 * Registered like any other method:
 *
 *     $mkCol = new MkCol($server);
 *     $server->onMethod('MKCOL', $mkCol(...));
 */
final class MkCol
{
    /** What `MKCOL` makes where the client asks for nothing in particular. */
    private const PLAIN = ['{DAV:}collection'];

    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Creates the collection the request names.
     *
     * @throws IHttpFailure If whoever is asking may not bind here
     * @throws MethodNotAllowed If something is at that path already
     * @throws Conflict If the collection it would go in is not there
     * @throws UnsupportedMediaType If the body is not an extended `MKCOL`
     * @throws BadRequest If the body is an extended `MKCOL` that sets nothing
     */
    public function __invoke(Request $request): Response
    {
        $path = $this->server->path($request);

        if ($this->server->tree()->exists($path)) {
            // **RFC 4918 §8.1 before §9.3.1.** §9.3 asks for a failure and
            // names no code — "If the Request-URI is already mapped to a
            // resource, then the MKCOL MUST fail" — and a `403` is a failure.
            // The `405` is §9.3.1 describing a status code, not a sentence
            // about which error wins, so the MUST is kept either way.
            //
            // **The pair was the leak.** Where the path is free, whoever may
            // not bind is refused `403` at the seam below; where something is
            // there already it was `405`, and the two together said so.
            //
            // The same question the seam asks, on the same collection: RFC
            // 3744 §3.9 puts `DAV:bind` on the collection the new member
            // would go into. Asked as {@see PrivilegeNeeded} because nothing
            // is being bound here, and a seam says that it is — and asked
            // only where there is a collection to ask about, which is why the
            // root still hears §9.3.1's `405`
            // ({@see self::refusalOfBindingInto()}).
            throw $this->refusalOfBindingInto($path)
                ?? new MethodNotAllowed('There is something at that path already.');
        }

        [$parentPath, $name] = Path::split($path);

        // **RFC 4918 §8.1 before §9.3.1.** "Servers MUST return
        // authorization errors in preference to other errors", and the
        // conflict below is one of those others. The two answers together
        // were the leak: a request into a collection that is there and may
        // not be bound into is refused `403`, and the same request into a
        // collection that is not there was answered `409` — **so comparing
        // them told a stranger which of the two it was.** That is §8.1's own
        // example with a different pair of codes.
        //
        // Each sentence keeps its own case. Whoever may not bind hears `403`
        // either way; whoever may bind and finds nothing there still hears
        // §9.3.1's `409`, which is the honest answer to the request they
        // were allowed to make.
        //
        // It comes before the body is read, too, and that is the same
        // sentence again: a malformed `MKCOL` body from somebody who may not
        // create anything here is an authorisation error first and a bad
        // request second.
        $this->server->events()->emit(new BeforeBind($path));

        $parent = $this->server->tree()->collectionAt($parentPath);

        [$resourceTypes, $properties] = $this->whatWasAskedFor($request);

        $this->server->events()->emit(new BeforeCreateCollection($path, $resourceTypes));

        $refusal = $this->create($parent, $name, $resourceTypes, $properties);

        if ($refusal !== null) {
            return $refusal;
        }

        $this->server->tree()->forget($parentPath);
        $this->server->events()->emit(new AfterCreateCollection($path));
        $this->server->events()->emit(new AfterBind($path));

        return new Response(201);
    }

    /**
     * What a listener says about binding a new member into the collection
     * above this path, or nothing if nobody objects.
     *
     * **The root is asked about nothing**, because it is in no collection:
     * `Uri\Path::split('')` refuses to split it. Asking first and splitting
     * afterwards cost `MKCOL /` its `405` between #195 and #197 — the
     * `MalformedPath` reached the client as a `400`, which §9.3's "the MKCOL
     * MUST fail" allowed and no test watched. That the root answers everybody
     * alike gives nothing away: a server's own mount point is no secret it
     * keeps from its clients.
     */
    private function refusalOfBindingInto(string $path): ?IHttpFailure
    {
        if ($path === '') {
            return null;
        }

        return $this->server->events()->emit(
            new PrivilegeNeeded(Path::split($path)[0], '{DAV:}bind'),
        )->refusal();
    }

    /**
     * The kind of collection and the properties the request asks for.
     *
     * @throws UnsupportedMediaType If the body is not an extended `MKCOL`
     * @throws BadRequest If the body sets nothing, or is not well formed
     *
     * @return array{list<string>, array<string, Element>}
     */
    private function whatWasAskedFor(Request $request): array
    {
        $body = $request->body();

        if ($body->isEmpty()) {
            return [self::PLAIN, []];
        }

        // RFC 4918 §9.3: **a body the server does not understand is a `415`**,
        // and that covers one it cannot read at all. A document that is not
        // well formed, or carries a document type declaration, is refused by
        // the reader as a `400`; for this method it is an entity of a type
        // this server does not take, which is what litmus's `mkcol_with_body`
        // asks about.
        try {
            $document = $this->server->reader()->parse($body->contents());
        } catch (BadRequest $unreadable) {
            throw new UnsupportedMediaType('This body is not an extended MKCOL.', null, $unreadable);
        }

        // RFC 5689 §5.1 reserves every other root element for later use. A
        // server that went ahead and made a plain collection would be
        // answering a request it never read.
        if ($document->name() !== '{DAV:}mkcol') {
            throw new UnsupportedMediaType('This body is not an extended MKCOL.');
        }

        $properties = self::propertiesOf($document);

        if ($properties === []) {
            throw new BadRequest('An extended MKCOL that sets nothing is not a request.');
        }

        $resourceType = $properties['{DAV:}resourcetype'] ?? null;

        unset($properties['{DAV:}resourcetype']);

        return [$resourceType === null ? self::PLAIN : self::namesOf($resourceType), $properties];
    }

    /**
     * Everything the `DAV:set` blocks of the document ask to be set.
     *
     * @return array<string, Element>
     */
    private static function propertiesOf(Element $document): array
    {
        $properties = [];

        foreach (self::childrenNamed($document, '{DAV:}set') as $set) {
            foreach (self::childrenNamed($set, '{DAV:}prop') as $prop) {
                foreach ($prop->children() as $property) {
                    // A property named twice is set once: the later value wins,
                    // which is what a single pass over the document gives.
                    $properties[$property->name()] = $property;
                }
            }
        }

        return $properties;
    }

    /**
     * @return list<Element>
     */
    private static function childrenNamed(Element $element, string $name): array
    {
        $found = [];

        foreach ($element->children() as $child) {
            if ($child->name() === $name) {
                $found[] = $child;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function namesOf(Element $element): array
    {
        return array_map(static fn (Element $child): string => $child->name(), $element->children());
    }

    /**
     * @param list<string> $resourceTypes
     * @param array<string, Element> $properties
     *
     * @throws Conflict If a member of that name appeared in the meantime
     *
     * @return Response|null The refusal, where this collection cannot make
     *                       what was asked for; null where it was made
     */
    private function create(ICollection $parent, string $name, array $resourceTypes, array $properties): ?Response
    {
        if ($resourceTypes === self::PLAIN && $properties === []) {
            $parent->createCollection($name);

            return null;
        }

        // What a backend can make is the backend's business. It is handed the
        // request whole — the kind and the properties in one call — because
        // RFC 5689 asks for one operation that either succeeds or changes
        // nothing, and two calls could not give that.
        if ($parent instanceof IExtendedCollection) {
            $parent->createExtendedCollection($name, $resourceTypes, $properties);

            return null;
        }

        return $this->refuse($resourceTypes, $properties);
    }

    /**
     * Says which property this collection would not have, and creates nothing.
     *
     * @param list<string> $resourceTypes
     * @param array<string, Element> $properties
     */
    private function refuse(array $resourceTypes, array $properties): Response
    {
        $report = new MkColResponse();
        $theKindWasRefused = $resourceTypes !== self::PLAIN;

        if ($theKindWasRefused) {
            $report->add(403, ['{DAV:}resourcetype'], '{DAV:}valid-resourcetype');
        }

        if ($properties !== []) {
            // RFC 4918 §9.2, which RFC 5689 borrows its atomicity from: what
            // was not itself refused failed for another's sake, and `424` says
            // so. Reporting these as `403` would send a client hunting for a
            // second problem it does not have.
            $report->add($theKindWasRefused ? 424 : 403, array_keys($properties));
        }

        return (new Response(403, body: $this->server->writer()->write($report->toElement())))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }
}
