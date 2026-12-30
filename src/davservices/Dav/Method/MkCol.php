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
use DavServices\Dav\Event\CollectionPropertiesChanging;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\ICollection;
use DavServices\Dav\IExtendedCollection;
use DavServices\Dav\Property\LivePropertyValues;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Conflict;
use DavServices\Exception\Forbidden;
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
 * **One kind is nobody's business but this method's**, and it is the kind that
 * is no collection: RFC 4918 §14.3 makes `DAV:collection` the element a
 * collection's own `DAV:resourcetype` MUST contain, so a body asking for a
 * kind without it is asking `MKCOL` to make the one thing it cannot. That is
 * refused here rather than passed on, with the same condition and before the
 * store is asked at all.
 *
 * Registered like any other method:
 *
 *     $mkCol = new MkCol($server);
 *     $server->onMethod('MKCOL', $mkCol(...));
 */
final class MkCol
{
    /**
     * The one element RFC 4918 §14.3 asks of every collection: "The
     * DAV:resourcetype property of a collection resource MUST contain this
     * element."
     */
    private const COLLECTION = '{DAV:}collection';

    /** What `MKCOL` makes where the client asks for nothing in particular. */
    private const PLAIN = [self::COLLECTION];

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

        [$resourceTypes, $properties, $asked] = $this->whatWasAskedFor($request);

        // **RFC 4918 §14.3 is the one sentence a kind cannot get past.** "The
        // DAV:resourcetype property of a collection resource MUST contain
        // this element." §9.3 says what this method makes — "MKCOL creates a
        // new collection resource at the location specified by the
        // Request-URI" — and bounds a body to "creating collections, members
        // of a collection, bodies of members, and properties on the
        // collections or members", so there is no reading of a `MKCOL` under
        // which the thing it makes is not a collection.
        //
        // **In document order**, which RFC 5689 §3 asks for and both its
        // examples write the kind first in: a kind that can be no collection
        // is answered before the values, and they are the `424` of §3.5's
        // second propstat. Measured on 30.12.2026: a kind of
        // `CALDAV:calendar` alone, and an empty `DAV:resourcetype`, were each
        // answered `201` and handed to the store as they came.
        $refusalOfTheKind = $this->refusalOfAKindThatIsNoCollection($resourceTypes, $properties);

        if ($refusalOfTheKind !== null) {
            return $refusalOfTheKind;
        }

        // **RFC 4918 §4.1 does not care which method carried the value.** "A
        // live property has its syntax and semantics enforced by the server
        // [...] All instances of a given live property MUST comply with the
        // definition associated with that property name." A `PROPPATCH` is
        // held to that; this is the other method that carries a `DAV:set`,
        // and measured on 11.12.2026 it took `yesterday` as a creation date
        // and `en GB` as a language tag, each with a `201`.
        //
        // **Before the store is asked**, which is also why the kind asked for
        // is reported as a dependency rather than weighed against the value:
        // RFC 5689 §3 wants "all executed instructions MUST be undone" on any
        // failure, and the only undo a server can promise without one is to
        // have begun nothing.
        $refusalOfAValue = $this->refusalOfAValueNoDefinitionAllows($path, $asked, $resourceTypes);

        if ($refusalOfAValue !== null) {
            return $refusalOfAValue;
        }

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
     * Three things, because two readings of the body are needed: the kinds,
     * the properties the store is handed, and **everything the body set, the
     * kind among it, in document order**. The last is what a refusal reports
     * — RFC 5689 §3 asks for "the status of each property", and the kind is
     * one of them.
     *
     * @throws UnsupportedMediaType If the body is not an extended `MKCOL`
     * @throws BadRequest If the body sets nothing, or is not well formed
     *
     * @return array{list<string>, array<string, Element>, array<string, Element>}
     */
    private function whatWasAskedFor(Request $request): array
    {
        $body = $request->body();

        if ($body->isEmpty()) {
            return [self::PLAIN, [], []];
        }

        // RFC 4918 §9.3: **a body the server does not understand is a `415`**,
        // and that covers one it cannot read at all. A document that is not
        // well formed, or carries a document type declaration, is refused by
        // the reader as a `400`; for this method it is an entity of a type
        // this server does not take, which is what litmus's `mkcol_with_body`
        // asks about.
        try {
            $document = $this->server->parse($body);
        } catch (BadRequest $unreadable) {
            throw new UnsupportedMediaType('This body is not an extended MKCOL.', null, $unreadable);
        }

        // RFC 5689 §5.1 reserves every other root element for later use. A
        // server that went ahead and made a plain collection would be
        // answering a request it never read.
        if ($document->name() !== '{DAV:}mkcol') {
            throw new UnsupportedMediaType('This body is not an extended MKCOL.');
        }

        $asked = self::propertiesOf($document);

        if ($asked === []) {
            throw new BadRequest('An extended MKCOL that sets nothing is not a request.');
        }

        $properties = $asked;
        $resourceType = $properties['{DAV:}resourcetype'] ?? null;

        unset($properties['{DAV:}resourcetype']);

        return [$resourceType === null ? self::PLAIN : self::namesOf($resourceType), $properties, $asked];
    }

    /**
     * The answer where the kind asked for is one no collection could report,
     * or nothing where `DAV:collection` is among it.
     *
     * **It is `DAV:valid-resourcetype` and nothing else.** RFC 5689 §3.3 adds
     * that precondition for this very question — "The server MUST support the
     * specified resourcetype value for the specified collection", used with
     * "Typically 403 (Forbidden)" — and a value that would leave the new
     * resource reading as a non-collection is one no server may support here.
     * §15.9 is explicit about how such a value reads: "If the element
     * contains no recognized child elements, it should be treated as a
     * non-collection resource."
     *
     * **A body that names no kind is not asked**: it gets {@see self::PLAIN},
     * which is the element itself, so the question answers itself there.
     *
     * 📌 **RFC 5689 §1's "special resource" is not a licence for this.** The
     * introduction writes "alternatively, other properties can be used to
     * create a 'special' resource", and the properties are where that
     * specialness sits — §3's own MUST, two paragraphs later, still has the
     * kind "include the DAV:collection element that needs to be present for
     * any WebDAV collection", and §9.3 still bounds the body to collections
     * and their members. An introduction that disagreed with both would be
     * the loser anyway: it carries no keyword of RFC 2119.
     *
     * @param list<string> $resourceTypes
     * @param array<string, Element> $properties
     */
    private function refusalOfAKindThatIsNoCollection(array $resourceTypes, array $properties): ?Response
    {
        if (in_array(self::COLLECTION, $resourceTypes, true)) {
            return null;
        }

        return $this->refuse($resourceTypes, $properties);
    }

    /**
     * The answer where a value the body set is one the property's own
     * definition forbids, or nothing where every value may stand.
     *
     * **What the answer is, RFC 5689 decides.** §3 makes it the whole
     * request's failure — "Failure to set a property value on the collection
     * MUST result in a failure of the overall MKCOL request -- i.e., the
     * collection is not created" — and asks for "a single DAV:mkcol-response
     * XML element, which MUST contain DAV:propstat XML elements with the
     * status of each property". §3.5's own unsuccessful example answers
     * `403` and gives the property that failed its own status beside the
     * `424` of the one that only depended on it, which is what
     * {@see PropPatchResult::byStatus()} groups.
     *
     * **The property's own status is §9.2.1's `409`** — "The client has
     * provided a value whose semantics are not appropriate for the property"
     * — the same answer the same name gets from a `PROPPATCH`, because §4.1
     * asks for compliance with the definition and not with a method. No
     * `DAV:error` goes with it: RFC 4918 §16 defines seven conditions and
     * RFC 5689 §3.3 adds `DAV:valid-resourcetype`, and not one of the eight
     * is about a value a definition forbids.
     *
     * **And a definition this layer never heard of is asked for too.** RFC
     * 5689 §4 makes this method stand in for another memo's `MKxxx` — "the
     * server MUST support use of the extended MKCOL method to achieve the
     * same result as the MKxxx method of the other extension" — and the same
     * result includes the refusals that method owes. A method of `Dav` knows
     * nothing of calendars, so {@see CollectionPropertiesChanging} is where a
     * plugin that does is asked, and it answers into the same result. That is
     * how a `CALDAV:calendar-timezone` which is no iCalendar object is refused
     * here as `MKCALENDAR` refuses it; measured on 30.12.2026, it was taken
     * with a `201` and handed to the store.
     *
     * @param array<string, Element> $asked
     * @param list<string> $resourceTypes
     */
    private function refusalOfAValueNoDefinitionAllows(string $path, array $asked, array $resourceTypes): ?Response
    {
        $result = new PropPatchResult($path, $asked);

        LivePropertyValues::refuseWhatDoesNotComplyIn($result);
        $this->server->events()->emit(new CollectionPropertiesChanging($result, $resourceTypes));

        if (!$result->hasFailure()) {
            return null;
        }

        $report = new MkColResponse();

        $report->addProperties($result->byStatus(), $result->errors());

        return $this->answer($report);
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
            // **The one refusal that interface documents, read as what it
            // documents.** `IExtendedCollection::createExtendedCollection()`
            // says "@throws Forbidden If the collection will not take one of
            // that kind", which is the very question RFC 5689 §3.3 adds its
            // precondition for — so it is answered with the report rather
            // than as a bare status. Measured on 30.12.2026: a store that
            // threw it left the client a `403` with no body at all, while the
            // same request into a collection that is no extended one was
            // answered with the whole propstat report.
            //
            // A `Conflict` is left alone: the same DocBlock gives it to a
            // name that was taken in the meantime, which is no property's
            // doing.
            try {
                $parent->createExtendedCollection($name, $resourceTypes, $properties);
            } catch (Forbidden $refusal) {
                return $this->refuse($resourceTypes, $properties, $refusal->errorElement());
            }

            return null;
        }

        return $this->refuse($resourceTypes, $properties);
    }

    /**
     * Says which property this collection would not have, and creates nothing.
     *
     * **Three callers, one answer**, because RFC 5689 §3.3 asks one question:
     * whether "the server MUST support the specified resourcetype value for
     * the specified collection". A kind no collection could report is refused
     * by this server ({@see self::refusalOfAKindThatIsNoCollection()}); a kind
     * a store that is no {@see IExtendedCollection} cannot make is refused for
     * want of the means, and a kind an extended store will not make is refused
     * by the store itself — both in {@see self::create()}. The client is told
     * the same thing in all three cases, because in all three the kind is what
     * it cannot have here.
     *
     * 📌 **The third of those used to say nothing.** A store throwing the
     * `Forbidden` its own interface documents reached the client as a bare
     * `403`, and the sentence above was a promise about callers that did not
     * all keep it. What makes the report the memo's answer rather than an
     * invention is §3's own account of how a special collection is made: "to
     * create a collection of a particular type, the DAV:resourcetype XML
     * element MUST be included in a DAV:set XML element" — so the kind **is**
     * one of "the properties specified in the request body", and failing to
     * set it is what §3 conditions its MUST on.
     *
     * **A store with something else to say is believed.** `$condition` is
     * whatever refusal the store named, and it stands in for
     * `DAV:valid-resourcetype` where there is one. The reading this rejects is
     * to overwrite it: a store refusing for a reason of its own would then be
     * made to tell the client the one thing that was not the matter. Where
     * there is no kind to refuse it goes on the properties' own `propstat`
     * instead, which is where RFC 4918 §16 puts a condition — "inside an
     * 'error' element in the appropriate 'propstat".
     *
     * @param list<string> $resourceTypes
     * @param array<string, Element> $properties
     * @param Element|string|null $condition What the store called its refusal,
     *                                       where a store is what refused
     */
    private function refuse(
        array $resourceTypes,
        array $properties,
        Element|string|null $condition = null,
    ): Response {
        $report = new MkColResponse();
        $theKindWasRefused = $resourceTypes !== self::PLAIN;

        if ($theKindWasRefused) {
            $report->add(403, ['{DAV:}resourcetype'], $condition ?? '{DAV:}valid-resourcetype');
        }

        if ($properties !== []) {
            // RFC 4918 §9.2, which RFC 5689 borrows its atomicity from: what
            // was not itself refused failed for another's sake, and `424` says
            // so. Reporting these as `403` would send a client hunting for a
            // second problem it does not have — and a dependency names no
            // condition, because nothing about it is the reason.
            $report->add(
                $theKindWasRefused ? 424 : 403,
                array_keys($properties),
                $theKindWasRefused ? null : $condition,
            );
        }

        return $this->answer($report);
    }

    /**
     * The `403` RFC 5689 §3.5's example answers a failed property with, and
     * the body it carries.
     */
    private function answer(MkColResponse $report): Response
    {
        return (new Response(403, body: $this->server->writer()->write($report->toElement())))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }
}
