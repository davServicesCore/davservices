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

namespace DavServices\Dav\Precondition;

use Closure;
use DateTimeInterface;
use DavServices\Dav\IFile;
use DavServices\Dav\INode;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\PreconditionFailed;
use DavServices\Http\ConditionalRequest;
use DavServices\Http\HttpDate;
use DavServices\Http\Precondition;
use DavServices\Http\Request;
use DavServices\Http\Response;

/**
 * Holds a request to the conditional header fields of HTTP (RFC 9110 §13,
 * R-HTTP-06).
 *
 * The other half of {@see RequestConditions}, which holds it to the WebDAV
 * `If` header of RFC 4918 §10.4 and states the reason both exist: "A
 * condition nobody evaluates is one the server silently pretends to have
 * honoured."
 *
 * **Why this half sits at the methods and not at the server.** §13.2.1 says
 * when, not only whether: "a recipient cache or origin server MUST evaluate
 * received request preconditions **after it has successfully performed its
 * normal request checks and just before** it would process the request
 * content (if any) or perform the action associated with the request method."
 * The next sentence makes the position binding rather than advisory: "A
 * server MUST ignore all received preconditions if its response to the same
 * request without those conditions, prior to processing the request content,
 * would have been a status code other than a 2xx (Successful) or 412
 * (Precondition Failed). In other words, redirects and failures that can be
 * detected before significant processing occurs take precedence over the
 * evaluation of preconditions." A `GET` on a collection is a `405` and a
 * `PUT` into a collection that is not there a `409` — neither is known before
 * the method has looked, so a check in front of the method would answer `412`
 * where the memo asks for the other status. Each method therefore calls this
 * at the point its own checks are done.
 *
 * **What the order is** stands in {@see ConditionalRequest}, which this hands
 * the facts to: §13.2.2's five steps, in which a date is weighed only where
 * no tag was sent, because "entity tags are presumed to be more accurate
 * than date validators". The first four can refuse the request and are asked
 * through {@see answerWhereTheyDecide()}; the fifth refuses nothing and is
 * asked through {@see rangeStillApplies()}.
 *
 * **What a failure is** comes from RFC 4918 §12.1, which covers both
 * families in one sentence: "Any request can contain a conditional header
 * defined in HTTP (If-Match, If-Modified-Since, etc.) or the "If" or
 * "Overwrite" conditional headers defined in this specification. If the
 * server evaluates a conditional header, and if that condition fails to hold,
 * then this error code MUST be returned. On the other hand, if the client did
 * not include a conditional header in the request, then the server MUST NOT
 * use this status code." The second half is kept before anything is
 * weighed: {@see ConditionalRequest::isConditional()} answers for the
 * request that carries none of the four fields, and such a request is
 * never evaluated.
 *
 * **Which methods ask.** §13.2.1 excludes the ones these fields are not
 * about: "a server MUST ignore the conditional request header fields defined
 * by this specification when received with a request method that does not
 * involve the selection or modification of a selected representation, such as
 * CONNECT, OPTIONS, or TRACE."
 *
 * - `GET` and `HEAD` select one, `PUT` and `DELETE` modify it.
 * - `COPY` and `MOVE` read or remove the one at the Request-URI, and RFC 4918
 *   §10.6 settles which resource is meant: "While the Overwrite header
 *   appears to duplicate the functionality of using an "If-Match: *" header
 *   (see [RFC2616]), If-Match applies only to the Request-URI, and not to the
 *   Destination of a COPY or MOVE." The destination has `Overwrite`, and this
 *   has nothing to say about it.
 * - **The property methods are excluded, and RFC 4918 §8.6 is what excludes
 *   them**: "The ETag represents the state of the body or contents of the
 *   resource. There is no similar way to tell if properties have changed." An
 *   entity tag says nothing about what a `PROPFIND` reads or a `PROPPATCH`
 *   writes, so a `412` worked out from one would refuse a request about
 *   something the tag never covered.
 * - `MKCOL` and `MKCALENDAR` make a collection, which has no selected
 *   representation for a tag to match, and `OPTIONS` is named by §13.2.1
 *   itself.
 * - **`LOCK` is the one open case**, and it is open rather than decided: RFC
 *   4918 Appendix D.1 tells a client that "an "If-Match: *" header can be
 *   included with LOCK requests to prevent the server from creating a new
 *   resource", which only works if the server evaluates it. That `LOCK`
 *   creates a representation rather than selecting one (§7.3), and it lives
 *   in {@see \DavServices\Plugin\Locks}.
 */
final class HttpConditions
{
    /**
     * What the conditions of this request come to for the node that is there.
     *
     * **`$authorisationFirst` is RFC 4918 §8.5**: "The server MUST do
     * authorization checks before checking any HTTP conditional header." Where
     * a method's own authorisation hangs on a seam it emits later than this —
     * `BeforeWriteContent` for a `PUT` that replaces, `BeforeUnbind` for a
     * `DELETE` — the method passes the question here, and it is asked only
     * where a condition was really attached, so an ordinary request costs
     * nothing extra. Where the guard has already run, nothing is passed:
     * `GET` and `HEAD` are refused at `BeforeMethod`, a `PUT` that creates
     * has emitted `BeforeBind`, and `COPY` and `MOVE` have emitted both of
     * their seams.
     *
     * **RFC 4918 Appendix E names what the order is worth.** It tells a client
     * how to force an authentication challenge: "the client could add a
     * conditional header to ensure that even if the request passes permissions
     * checks, it's not actually handled by the server. An example of following
     * this approach would be to use a PUT request with an "If-Match" header
     * with a made-up ETag value. This approach might fail to result in an
     * authentication challenge **if the server does not test authorization
     * before testing conditionals as is required (see Section 8.5)**." A `412`
     * answered in front of the `403` would also tell a stranger that something
     * is there whose entity tag is not the one named, which is the leak §8.1
     * is about.
     *
     * @param INode|null $node What is bound at the Request-URI, or null where
     *                         nothing is — which is the whole of what the
     *                         wildcard `*` asks about (§13.1.1, §13.1.2)
     * @param (Closure(): ?IHttpFailure)|null $authorisationFirst The guard of §8.5
     *
     * @throws PreconditionFailed If a condition the client attached does not
     *                            hold
     * @throws IHttpFailure Whatever the access control refuses this request
     *                      with
     *
     * @return Response|null A `304` where the client already holds what it
     *                       asked for, or null where nothing stands in the
     *                       way. It is null for every method but `GET` and
     *                       `HEAD`, because §13.2.2's third step keeps the
     *                       `304` to those two: "if false for other methods,
     *                       respond 412 (Precondition Failed)"
     */
    public static function answerWhereTheyDecide(
        Request $request,
        ?INode $node,
        ?Closure $authorisationFirst = null,
    ): ?Response {
        $conditions = new ConditionalRequest($request);

        if (!$conditions->isConditional()) {
            return null;
        }

        $refusal = $authorisationFirst === null ? null : $authorisationFirst();

        if ($refusal !== null) {
            throw $refusal;
        }

        $etag = $node instanceof IFile ? $node->etag() : null;
        $modified = $node?->lastModified();

        $verdict = $conditions->evaluate($etag, $modified, $node !== null);

        if ($verdict === Precondition::Failed) {
            throw new PreconditionFailed('A condition this request attached does not hold for what is there.');
        }

        return $verdict === Precondition::NotModified ? self::unchanged($etag, $modified) : null;
    }

    /**
     * Whether a `Range` this request carries survives the validator it was
     * conditioned on — §13.2.2's fifth step, worked out by
     * {@see ConditionalRequest::rangeStillApplies()}.
     *
     * It is a question of its own rather than part of the four above because
     * it decides something else: not whether the request is refused, but
     * whether part of the resource is sent or the whole of it. §13.1.5: "A
     * recipient of an If-Range header field MUST ignore the Range header field
     * if the If-Range condition evaluates to false. Otherwise, the recipient
     * SHOULD process the Range header field as requested."
     *
     * **Which methods ask**: the two that serve a representation in parts, and
     * {@see \DavServices\Dav\Method\Get} answers both with one handler. §13.2.2
     * names only `GET` in the step itself, but the MUST of §13.1.5 is
     * addressed to "A recipient of an If-Range header field" and names no
     * method, and §13.2.1 keeps `HEAD` alongside `GET` throughout "to keep
     * HEAD's semantics consistent with those of GET". A `HEAD` that announced
     * a part of a representation the client no longer holds would have it ask
     * for exactly those bytes next.
     *
     * @param string|null $etag The current entity tag of the selected
     *                          representation, if it has one
     */
    public static function rangeStillApplies(Request $request, ?string $etag): bool
    {
        return (new ConditionalRequest($request))->rangeStillApplies($etag);
    }

    /**
     * The `304` the client is owed, and nothing more than it is owed.
     *
     * **RFC 9110 §15.4.5 names the fields**: "The server generating a 304
     * response MUST generate any of the following header fields that would
     * have been sent in a 200 (OK) response to the same request: *
     * Content-Location, Date, ETag, and Vary * Cache-Control and Expires".
     * Of those, the `200` this library builds carries the entity tag; `Date`
     * belongs to the SAPI that writes the answer out, and the other four are
     * an application's to add — so the entity tag is what is repeated here.
     *
     * The date is the one thing beyond that list which the same section
     * allows, and only on the condition it names: "a sender SHOULD NOT
     * generate representation metadata other than the above listed fields
     * unless said metadata exists for the purpose of guiding cache updates
     * (e.g., **Last-Modified might be useful if the response does not have an
     * ETag field**)". So it is sent where there is no tag and left out where
     * there is one. Where the backend can say neither, the answer says
     * neither — a `200` would have said nothing about them either.
     *
     * Nothing else of the `200` comes along, for the same sentence's sake:
     * no `Content-Type`, no `Content-Length`, no `Accept-Ranges`. And no
     * body, because §15.4.5 ends with the sentence that says so: "A 304
     * response is terminated by the end of the header section; it cannot
     * contain content or trailers."
     */
    private static function unchanged(?string $etag, ?DateTimeInterface $modified): Response
    {
        $response = new Response(304);

        if ($etag !== null) {
            return $response->withHeader('ETag', $etag);
        }

        return $modified === null ? $response : $response->withHeader('Last-Modified', HttpDate::format($modified));
    }
}
