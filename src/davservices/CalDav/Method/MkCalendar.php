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

namespace DavServices\CalDav\Method;

use DavServices\CalDav\Calendar;
use DavServices\CalDav\TimeZone;
use DavServices\Dav\Event\AfterBind;
use DavServices\Dav\Event\AfterCreateCollection;
use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Event\BeforeCreateCollection;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\ICollection;
use DavServices\Dav\IExtendedCollection;
use DavServices\Dav\Property\LivePropertyValues;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\MethodNotAllowed;
use DavServices\Exception\UnsupportedMediaType;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\MultiStatus;

/**
 * Answers `MKCALENDAR`: make me a calendar (RFC 4791 §5.3.1).
 *
 *     <!ELEMENT mkcalendar (DAV:set)>
 *
 * **Support is only RECOMMENDED**, and the memo says why: "some calendar
 * stores only support one calendar per user (or principal), and those are
 * typically pre-created for each account." So this is a method an application
 * hands to the server rather than something a plugin switches on by itself:
 *
 *     $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));
 *
 * A store that cannot make calendars needs no method, and one that can says so
 * by implementing {@see IExtendedCollection}.
 *
 * ## Why the request goes to the store in one call
 *
 * §5.3.1 asks for more than a creation: "Instruction processing MUST occur in
 * the order instructions are received […] Instructions MUST either all be
 * executed or none executed. Thus, if any error occurs during processing, all
 * executed instructions MUST be undone and a proper error result returned."
 * And: "If a MKCALENDAR request fails, the server state preceding the request
 * MUST be restored."
 *
 * A server that created the collection and then set the properties could not
 * promise that. So the kind and the properties travel together, through the
 * same seam RFC 5689's extended `MKCOL` uses — a store either makes the whole
 * thing or makes nothing. Nothing here is created before every precondition
 * has been answered, which is why there is nothing to undo.
 *
 * ## The preconditions
 *
 * §5.3.1 names four. Three are answered here:
 *
 * - **`DAV:resource-must-be-null`** — "A resource MUST NOT exist at the
 *   Request-URI". RFC 4918 §9.3.1 answers the same question for `MKCOL` with
 *   `405`, and this is that question.
 * - **`CALDAV:calendar-collection-location-ok`** — "The Request-URI MUST
 *   identify a location where a calendar collection can be created". Two
 *   things can make it the wrong place: a store that does not make calendars,
 *   which is this method's `403`; and §4.2(b)'s ban on nesting, which is a
 *   question about where a path lies and belongs to
 *   {@see \DavServices\Plugin\CalDav} — it refuses on the event raised below.
 * - **`CALDAV:valid-calendar-data`** — "The time zone specified in the
 *   CALDAV:calendar-timezone property MUST be a valid iCalendar object
 *   containing a single valid VTIMEZONE component". What counts as valid is
 *   {@see TimeZone}'s answer.
 *
 * The fourth, **`DAV:needs-privilege`** for `DAV:bind` on the parent, is
 * {@see \DavServices\Plugin\Acl}'s: it guards every method that binds, through
 * the same `BeforeBind` event this one raises.
 *
 * ## And the one sentence that is easiest to miss
 *
 * §5.3.1: "The response MUST include a Cache-Control:no-cache header." A
 * client behind a cache that never sees it asks for the calendar it has just
 * made and is told there is nothing there.
 *
 * **It says "the response", where the sentence before it says "for a
 * successful request"** — so the duty is the whole method's, and the two
 * answers built here are the two this class can carry it on. Every other
 * answer to a `MKCALENDAR` is built from something raised: by the access
 * control before this method runs, by the tree or the store while it does, or
 * by a server that never wired the method at all. Those pass the seam after
 * the method, where {@see \DavServices\Plugin\CalDav} holds them to the same
 * sentence.
 */
final class MkCalendar
{
    /** What §4.2 has a calendar report, and what the store is asked for. */
    private const KINDS = ['{DAV:}collection', Calendar::CALENDAR];

    private const MKCALENDAR = '{urn:ietf:params:xml:ns:caldav}mkcalendar';

    private const TIMEZONE = '{urn:ietf:params:xml:ns:caldav}calendar-timezone';

    private const MUST_BE_NULL = '{DAV:}resource-must-be-null';

    private const LOCATION_OK = '{urn:ietf:params:xml:ns:caldav}calendar-collection-location-ok';

    private const VALID_CALENDAR_DATA = TimeZone::VALID;

    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Makes the calendar, or says why it did not.
     *
     * @throws MethodNotAllowed If something is at the path already
     * @throws UnsupportedMediaType If the body is no `CALDAV:mkcalendar`
     * @throws Forbidden If the time zone is none, or the store will not make a
     *                   calendar there
     */
    public function __invoke(Request $request): Response
    {
        $path = $this->server->path($request);

        if ($this->server->tree()->exists($path)) {
            // **RFC 4918 §8.1 before `DAV:resource-must-be-null`.** §5.3.1 names
            // the privilege among this method's own preconditions — "The
            // DAV:bind privilege MUST be granted to the current user on the
            // parent collection of the Request-URI" — and §8.1 orders the two:
            // "Servers MUST return authorization errors in preference to other
            // errors." Against that stands no sentence at all: the `405` is
            // this library's answer to a precondition that names no code, and
            // §5.3.1.1's list of codes is introduced as "examples" that are "by
            // no means exhaustive".
            //
            // **The pair was the leak**: `403` where the path is free against
            // `405` where it is taken said which of the two a stranger had
            // found. Asked as {@see PrivilegeNeeded} rather than at the bind
            // seam, because nothing is being bound here — the same reading
            // {@see \DavServices\Dav\Method\MkCol} is written with.
            throw $this->refusalOfBindingInto($path)
                ?? new MethodNotAllowed('There is something at that path already.', self::MUST_BE_NULL);
        }

        [$parentPath, $name] = Path::split($path);

        // **§8.1 again, and before two more answers.** A parent that is not
        // there is §5.3.1.1's `409` — "A collection cannot be made at the
        // Request-URI until one or more intermediate collections have been
        // created" — and the body is §5.3.1's `415` and
        // `CALDAV:valid-calendar-data`. The seam below is where the privilege
        // §5.3.1 requires is asked for, so it comes first: the `409` reads the
        // tree and would say whether the collection above is there, and a
        // malformed body from somebody who may not create anything here is an
        // authorisation error first and a bad request second.
        //
        // Each sentence keeps its own case. Whoever may bind still hears the
        // `409`, still hears the `415`, and still gets the `201`.
        $this->server->events()->emit(new BeforeBind($path));

        $parent = $this->server->tree()->collectionAt($parentPath);

        $properties = $this->propertiesIn($request);

        self::mustBeAValidTimeZone($properties);

        // **RFC 4918 §4.1 reaches this method too.** "A live property has its
        // syntax and semantics enforced by the server [...] All instances of a
        // given live property MUST comply with the definition associated with
        // that property name." §5.3.1 invites a client to send
        // `DAV:displayname` with the request, and measured on 11.12.2026 this
        // method took `yesterday` as a creation date and `en GB` as a
        // language tag, each with a `201`.
        //
        // **After the preconditions §5.3.1 names, and before anything is
        // made.** A time zone that is no calendar is
        // `CALDAV:valid-calendar-data`, one of this method's own four, and
        // RFC 4918 §16 asks for the element in the answer; a `409` in a `207`
        // would hide the name the memo gives that fault. §4.1's rule has no
        // precondition of its own, so it is asked afterwards.
        $refusalOfAValue = $this->refusalOfAValueNoDefinitionAllows($path, $properties);

        if ($refusalOfAValue !== null) {
            return $refusalOfAValue;
        }

        $this->server->events()->emit(new BeforeCreateCollection($path, self::KINDS));

        $this->make($parent, $name, $properties);

        $this->server->tree()->forget($parentPath);
        $this->server->events()->emit(new AfterCreateCollection($path));
        $this->server->events()->emit(new AfterBind($path));

        return (new Response(201))->withHeader('Cache-Control', 'no-cache');
    }

    /**
     * What a listener says about binding a new member into the collection
     * above this path, or nothing if nobody objects.
     *
     * RFC 4791 §5.3.1 puts the privilege "on the parent collection of the
     * Request-URI", which is where RFC 3744 §3.9 puts `DAV:bind` as well, so
     * the two agree and no reading is needed.
     *
     * **The root is asked about nothing**, because it is in no collection:
     * `Uri\Path::split('')` refuses to split it, and there is no parent for
     * the precondition to name. `MKCALENDAR /` therefore keeps its `405`. That
     * the root answers everybody alike gives nothing away — a server's own
     * mount point is no secret it keeps from its clients.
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
     * Hands the whole request to the store.
     *
     * @param array<string, Element> $properties
     *
     * @throws Forbidden If this is no place a calendar can be made
     */
    private function make(ICollection $parent, string $name, array $properties): void
    {
        if (!$parent instanceof IExtendedCollection) {
            throw new Forbidden(
                'No calendar can be made here: RFC 4791 §5.3.1 lets a server "restrict calendar collection creation to particular collections".',
                self::LOCATION_OK,
            );
        }

        $parent->createExtendedCollection($name, self::KINDS, $properties);
    }

    /**
     * The answer where a value the body set is one the property's own
     * definition forbids, or nothing where every value may stand.
     *
     * **§5.3.1.1 names the status for exactly this case**, which is why this
     * method does not copy the extended `MKCOL`'s `403`: "207 (Multi-Status)
     * - The calendar collection resource was not created since one or more
     * DAV:set instructions specified in the request body could not be
     * processed successfully" — and among the codes it expects inside that
     * `207`: "409 (Conflict) - The client has provided a value whose
     * semantics are not appropriate for the property" beside "424 (Failed
     * Dependency) - The DAV:set instruction on the specified resource would
     * have succeeded if it were not for the failure of another DAV:set
     * instruction specified in the request body". RFC 5689 §3.2 sends its own
     * `MKCOL` to RFC 4918 §9.3.1 instead, where no `207` is listed, and
     * §3.5's example answers `403` with a `DAV:mkcol-response`. The same
     * fault, two shapes, each its own memo's.
     *
     * The body is RFC 4918 §13's: "The default Multi-Status response body is
     * a text/xml or application/xml HTTP entity with a 'multistatus' root
     * element." Nothing in it is a `DAV:error`, because none of the
     * conditions these memos define — §16's seven, RFC 5689 §3.3's
     * `DAV:valid-resourcetype`, §5.3.1's four preconditions — is about a
     * value a definition forbids.
     *
     * And it carries the header §5.3.1 asks of the answer without qualifying
     * which one: "The response MUST include a Cache-Control:no-cache header."
     *
     * @param array<string, Element> $properties
     */
    private function refusalOfAValueNoDefinitionAllows(string $path, array $properties): ?Response
    {
        $result = new PropPatchResult($path, $properties);

        LivePropertyValues::refuseWhatDoesNotComplyIn($result);

        if (!$result->hasFailure()) {
            return null;
        }

        $report = new MultiStatus();
        $report->addProperties($this->server->href($path), $result->byStatus());

        return (new Response(207, body: $this->server->writer()->write($report->toElement())))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('Cache-Control', 'no-cache');
    }

    /**
     * What the `DAV:set` of the body asks to be set.
     *
     * **A body that sets nothing asks for what no body asks for.** §5.3.1
     * makes the body itself conditional — "If a request body is included, it
     * MUST be a CALDAV:mkcalendar XML element" — so an empty one is the same
     * request as none. Nothing is passed over, because nothing was asked for.
     *
     *
     * @throws UnsupportedMediaType If the body is not a `CALDAV:mkcalendar`,
     *                              or cannot be read at all
     *
     * @return array<string, Element>
     */
    private function propertiesIn(Request $request): array
    {
        $body = $request->body();

        if ($body->isEmpty()) {
            return [];
        }

        // RFC 4918 §9.3: a body the server does not understand is a `415`, and
        // that covers one it cannot read. A document that is not well formed is
        // a `400` from the reader; for this method it is an entity of a type
        // this server does not take, which is the same reading `MKCOL` makes.
        try {
            $document = $this->server->reader()->parse($body->contents());
        } catch (BadRequest $unreadable) {
            throw new UnsupportedMediaType('This body is not a CALDAV:mkcalendar.', null, $unreadable);
        }

        if ($document->name() !== self::MKCALENDAR) {
            throw new UnsupportedMediaType('This body is not a CALDAV:mkcalendar.');
        }

        return self::propertiesOf($document);
    }

    /**
     * Everything the `DAV:set` blocks ask to be set, in the order they arrive.
     *
     * §5.3.1: "Instruction processing MUST occur in the order instructions are
     * received (i.e., from top to bottom)", which one pass over the document
     * gives — and a property named twice is set once, the later value winning.
     *
     * @return array<string, Element>
     */
    private static function propertiesOf(Element $document): array
    {
        $properties = [];

        foreach ($document->children() as $set) {
            if ($set->name() !== '{DAV:}set') {
                continue;
            }

            foreach ($set->children() as $prop) {
                if ($prop->name() !== '{DAV:}prop') {
                    continue;
                }

                foreach ($prop->children() as $property) {
                    $properties[$property->name()] = $property;
                }
            }
        }

        return $properties;
    }

    /**
     * §5.3.1's `CALDAV:valid-calendar-data`, asked before anything is made.
     *
     * @param array<string, Element> $properties
     *
     * @throws Forbidden If a time zone was given and is not one
     */
    private static function mustBeAValidTimeZone(array $properties): void
    {
        $zone = $properties[self::TIMEZONE] ?? null;

        if ($zone === null) {
            // §5.2.2: "In the absence of this property, the server MAY rely on
            // the time zone of their choice." So not saying is not an error.
            return;
        }

        if (TimeZone::in($zone->text()) === null) {
            throw new Forbidden(
                'A CALDAV:calendar-timezone is an iCalendar object with exactly one valid VTIMEZONE component (RFC 4791 §5.2.2, §5.3.1).',
                self::VALID_CALENDAR_DATA,
            );
        }
    }
}
