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

use DavServices\Dav\Event\StateTokensRequested;
use DavServices\Dav\IFile;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\DavException;
use DavServices\Exception\PreconditionFailed;
use DavServices\Http\ETag;
use DavServices\Http\IfHeader;
use DavServices\Http\Request;
use DavServices\Uri\MalformedPath;

/**
 * Holds a request to the conditions it set itself (RFC 4918 §10.4,
 * R-HTTP-07).
 *
 * **This is core WebDAV and not part of locking**, which is why it is here
 * rather than in the lock plugin. An `If` header may name entity tags alone,
 * and those need no lock storage to check; a server assembled without the
 * lock plugin that ignored such a header would be dropping a guard a client
 * took pains to set. {@see \DavServices\Http\IfHeader} answers `400` to a
 * header it cannot read for exactly that reason, and silently ignoring one it
 * can read would be the same failure by another route.
 *
 * The difference from a method is worth stating, because it is what decides
 * where this lives. A method nobody registers is one the server refuses
 * honestly with `501`. A condition nobody evaluates is one the server
 * silently pretends to have honoured. The first may be a plugin; the second
 * may not.
 *
 * State tokens arrive through {@see StateTokensRequested}, so nothing here
 * knows what a lock is (R-ARC-02). With no listener there are no tokens, and
 * a condition naming one is false — which is the right answer rather than a
 * lenient one: a client that submitted a lock token to a server holding no
 * locks has claimed something untrue.
 *
 * **Fail closed throughout.** A resource tag naming another server, or a path
 * that cannot be resolved, yields a state that satisfies nothing: a condition
 * this server cannot check is not one it may call true.
 */
final class RequestConditions
{
    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Refuses a request whose `If` header does not hold.
     *
     * @throws PreconditionFailed If no list of the header holds
     * @throws BadRequest If the header cannot be read
     */
    public function refuseWhatDoesNotHold(Request $request): void
    {
        $header = $request->headers()->first('If');

        if ($header === null) {
            return;
        }

        $stateOf = fn (?string $resource): ResourceState => $this->stateOf($resource, $request);

        if (!IfEvaluator::holds(IfHeader::parse($header), $stateOf)) {
            throw new PreconditionFailed(
                'The If header of this request names a state this server is not in.',
                self::preconditionOf($request),
            );
        }
    }

    /**
     * The condition of RFC 4918 §16 a failing `If` header owes, or null
     * where the memo names none.
     *
     * **One case is named, and it is the refresh** (§9.10.6): "412
     * (Precondition Failed), with 'lock-token-matches-request-uri'
     * precondition code - The LOCK request was made with an If header,
     * indicating that the client wishes to refresh the given lock.
     * However, the Request-URI did not fall within the scope of the lock
     * identified by the token." A `LOCK` with no body is that refresh
     * (§9.10.2), its `If` header names the lock it would hold for longer,
     * and a header that does not hold says the path is not in the scope of
     * what it named — or that the lock has gone, which the same entry in
     * §16 allows for in so many words.
     *
     * **Nothing else gets one**, because §16 defines no condition for a
     * failing `If` header as such: a `PUT` that guarded itself with
     * somebody else's token, or a `LOCK` that carries a body and so asks
     * for a new lock rather than a refresh, is answered `412` and nothing
     * more. §16's own introduction says that is no loss: "This mechanism
     * does not take the place of using a correct numeric status code as
     * defined here or in HTTP, because the client must always be able to
     * take a reasonable course of action based only on the numeric code."
     *
     * **§16 pairs this element with another status, and §9.10.6 decides
     * against it.** The entry reads "Use with: 409 Conflict" and its
     * purpose describes another method — "A request may include a
     * Lock-Token header to identify a lock for the UNLOCK method" — which
     * is the case {@see \DavServices\Plugin\Locks::unlock()} answers, and
     * that one keeps its `409` (§9.11.1). Two things settle it for the
     * refresh. The MUST that carries this mechanism asks for the element
     * "as the child of a top-level 'error' element in the response body,
     * unless otherwise negotiated by the request, along with an
     * appropriate response status" — the status is the case's to choose —
     * and the same introduction calls the codes it then lists "The most
     * common response status codes", as the entry for
     * `DAV:no-conflicting-lock` says of its own ("Typically 423 Locked").
     * For a refresh the appropriate status is `412`, because §12.1 makes
     * it one: "Any request can contain a conditional header defined in
     * HTTP (If-Match, If-Modified-Since, etc.) or the "If" or "Overwrite"
     * conditional headers defined in this specification. If the server
     * evaluates a conditional header, and if that condition fails to hold,
     * then this error code MUST be returned."
     *
     * **Naming it here costs this class none of its independence.** The
     * element is a name in an answer, not a state to look up: no lock
     * storage is asked anything, the tokens still arrive through
     * {@see StateTokensRequested} alone, and a server assembled without
     * the lock plugin answers the same `412` it answered before — now
     * saying, truthfully, that the token names no lock of this path.
     */
    private static function preconditionOf(Request $request): ?string
    {
        if ($request->method() !== 'LOCK' || !$request->body()->isEmpty()) {
            return null;
        }

        return '{DAV:}lock-token-matches-request-uri';
    }

    /**
     * What a client could have known about one resource: the state tokens
     * anything has named for it, and its entity tag.
     */
    private function stateOf(?string $resource, Request $request): ResourceState
    {
        try {
            $path = $resource === null
                ? $this->server->path($request)
                : $this->server->pathOfUrl($resource, $request);
        } catch (DavException | MalformedPath $elsewhere) {
            return new ResourceState([], null);
        }

        return new ResourceState($this->tokensOn($path), $this->etagOf($path));
    }

    /**
     * @return list<string>
     */
    private function tokensOn(string $path): array
    {
        return $this->server->events()->emit(new StateTokensRequested($path))->tokens();
    }

    /**
     * The entity tag of what is at the path, where there is something there
     * and it has one.
     */
    private function etagOf(string $path): ?ETag
    {
        try {
            $node = $this->server->tree()->node($path);
        } catch (DavException $nothingThere) {
            // The path came through `pathOf()` already, so it cannot be a
            // malformed one here: what is caught is "there is nothing there".
            return null;
        }

        $etag = $node instanceof IFile ? $node->etag() : null;

        return $etag === null ? null : ETag::parse($etag);
    }
}
