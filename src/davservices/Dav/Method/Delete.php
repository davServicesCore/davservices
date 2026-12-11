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

use DavServices\Dav\Event\AfterUnbind;
use DavServices\Dav\Event\BeforeUnbind;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\ICollection;
use DavServices\Dav\INode;
use DavServices\Dav\Precondition\HttpConditions;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\NotFound;
use DavServices\Exception\UnsupportedMediaType;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\Path;
use DavServices\Xml\MultiStatus;

/**
 * Answers `DELETE`: a node goes, and a collection goes with everything below
 * it (R-DAV-06).
 *
 * One rule shapes the whole method, and it is RFC 4918 §9.6.1: **a member that
 * cannot be deleted keeps all of its ancestors.** A server that removed the
 * collection anyway would leave that member in the backend with no address to
 * reach it by — data that is still stored, still charged for, and can never be
 * got at again. So the removal works from the deepest member upwards, and a
 * collection is removed only once everything in it has gone.
 *
 * That rule is also why the walk happens here rather than in the backend. A
 * backend asked to delete a whole collection can say *that* something went
 * wrong, but never *which* member it was — and the answer has to name it. What
 * stayed is reported as a `207` with one `DAV:response` per path; what went is
 * deliberately left out of it, because a removal that worked needs no
 * explanation and listing every one would make the answer as long as the tree.
 *
 * A refusal of the request target itself is a plain status instead: a `207`
 * exists to say something about a *second* resource, and where the client
 * asked about one resource and was refused, the status alone says it.
 *
 * Registered like any other method:
 *
 *     $delete = new Delete($server);
 *     $server->onMethod('DELETE', $delete(...));
 */
final class Delete
{
    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Removes what the request names, and reports what would not go.
     *
     * @throws NotFound If there is nothing at the path
     * @throws BadRequest If a collection is asked for at any depth but infinity
     * @throws UnsupportedMediaType If anything was sent as a body
     * @throws IHttpFailure Whatever the target itself was refused with
     */
    public function __invoke(Request $request): Response
    {
        $this->refuseABodyThisMethodWouldIgnore($request);

        $path = $this->server->path($request);

        try {
            $node = $this->server->tree()->node($path);
        } catch (NotFound $nothingThere) {
            // **RFC 4918 §8.1 before HTTP's `404`.** "Servers MUST
            // return authorization errors in preference to other
            // errors. This avoids leaking information about protected
            // resources." **Nothing asks for that `404`**: the status
            // codes of this method list none, and RFC 9110 §15.5.5
            // words the general case so as to permit the opposite
            // outright — a `404` "indicates that the origin server did
            // not find a current representation for the target resource
            // **or is not willing to disclose that one exists**". So
            // there is no sentence to weigh §8.1 against, not even a
            // MAY.
            //
            // **The pair was the leak.** The same anonymous request
            // against a path that holds nothing answered `404` and
            // against one it may not touch `403`, so comparing the two
            // said whether anything is there. Asked only here, where
            // the path holds nothing: everywhere else the seam below
            // asks, and asking twice would be two answers to one
            // question.
            //
            throw $this->refusalOfRemovingFrom($path) ?? $nothingThere;
        }

        $this->refuseAnyDepthButInfinity($request, $path, $node);

        // **RFC 9110 §13.2.1**: the conditions are weighed after this method's
        // own checks and "just before it would … perform the action associated
        // with the request method". The `404` and the `400` above therefore
        // come first, which is what the same section asks of them.
        //
        // **RFC 4918 §8.5 decides what is asked before them**: "The server
        // MUST do authorization checks before checking any HTTP conditional
        // header." The guard for a removal hangs on the unbind seam, which
        // `remove()` emits below, so the same question is asked here — and
        // only where a condition was really attached.
        HttpConditions::answerWhereTheyDecide(
            $request,
            $node,
            fn (): ?IHttpFailure => $this->refusalOfRemovingFrom($path),
        );

        $failures = $this->remove($path, $node);

        // Forgetting the collection this hung in drops the node and everything
        // that was below it as well, because a path is forgotten with its
        // subtree. The root has no collection above it: forgetting it is
        // forgetting all.
        $this->server->tree()->forget($path === '' ? '' : Path::split($path)[0]);

        return $this->answer($path, $failures);
    }

    /**
     * Refuses a body this method does not define.
     *
     * **RFC 4918 §8.4 is not the ground here, but its purpose is.** Its MUST
     * reaches "these new methods" — the ones §9 adds — and `DELETE` is not one
     * of them; §9.6 states requirements for a method HTTP already had. What
     * does permit the refusal is RFC 9110 §9.3.5: "content received in a DELETE
     * request has no generally defined semantics, cannot alter the meaning or
     * target of the request, and **might lead some implementations to reject
     * the request**". And §8.4's last sentence applies unchanged — it "informs
     * the client (which may have been attempting to use an extension) that the
     * body could not be processed as the client intended" — which a `204`
     * tells nobody. Measured on 09.12.2026: a `DELETE` carrying an extension
     * nobody here reads answered `204` and destroyed the file.
     *
     * **Refusing one and not the other would also split the two methods that
     * remove**: a `MOVE` would say so and a `DELETE` would not, though both
     * take the resource out of the collection it is in.
     *
     * **Asked before the path is looked up**, as in
     * {@see Transfer::refuseABodyThisMethodWouldIgnore()} and for the same
     * reason: nothing asks for the `404` — §9.6 lists no such code and RFC 9110
     * §15.5.5 leaves the server free to withhold it — and the answer is worked
     * out from the request alone, so every client hears it alike and §8.1 is
     * left with nothing to prefer.
     *
     * @throws UnsupportedMediaType If anything was sent as a body
     */
    private function refuseABodyThisMethodWouldIgnore(Request $request): void
    {
        if ($request->body()->isEmpty()) {
            return;
        }

        throw new UnsupportedMediaType('A DELETE takes no body, and this one would have been ignored.');
    }

    /**
     * RFC 4918 §9.6.1: `DELETE` on a collection acts as though `Depth:
     * infinity` had been sent, and a client may not ask for anything else. One
     * that sends `0` believes it is removing the collection on its own, and
     * has to be told that no such operation exists rather than have its
     * members removed behind its back.
     *
     * A file has nothing below it, so `0` and `infinity` say the same thing
     * about one. Refusing a header that cannot mean anything else would break
     * clients for nothing.
     *
     * @throws IHttpFailure If whoever is asking may not remove a member
     *                      from the collection this one is in
     * @throws BadRequest If a collection is asked for at any other depth
     */
    private function refuseAnyDepthButInfinity(Request $request, string $path, INode $node): void
    {
        $depth = $request->headers()->first('Depth');

        if (!$node instanceof ICollection || $depth === null) {
            return;
        }

        // RFC 5234 §2.3: what a grammar spells out in letters is matched
        // without regard to case.
        if (strtolower($depth) !== 'infinity') {
            // **§8.1 again, and the same pair.** This is the one refusal in
            // this method worked out from the **node** rather than from the
            // request: it is only ever answered where the path holds a
            // collection. Measured anonymously with `Depth: 0` before this
            // chunk — a collection answered `400`, a file and a path holding
            // nothing answered `403` — so the odd one out said what is there.
            throw $this->refusalOfRemovingFrom($path)
                ?? new BadRequest('A collection is only ever deleted whole.');
        }
    }

    /**
     * Whatever the access control layer refuses a removal from this path's
     * collection with, or null where nothing refuses it.
     *
     * RFC 3744 §3.10 gives `DAV:unbind` to the collection a member is removed
     * from, which is the question {@see \DavServices\Plugin\Acl} asks at the
     * unbind seam — and one that can be answered for a path holding nothing,
     * because it is about the collection above it.
     *
     * **The root is removed from nothing**, so there is no collection to ask
     * about and {@see Path::split()} says so by refusing to split it. Nothing
     * leaks by answering the root the same way to everybody: a server's own
     * mount point is not a secret it keeps from its clients.
     */
    private function refusalOfRemovingFrom(string $path): ?IHttpFailure
    {
        if ($path === '') {
            return null;
        }

        return $this->server->events()->emit(
            new PrivilegeNeeded(Path::split($path)[0], '{DAV:}unbind'),
        )->refusal();
    }

    /**
     * Removes the node and everything below it, deepest first.
     *
     * @return array<string, IHttpFailure> What would not go, by path
     */
    private function remove(string $path, INode $node): array
    {
        try {
            // **The question cannot wait for the seam, and only a collection
            // has anything to lose by waiting.** The walk goes deepest first,
            // so by the time {@see BeforeUnbind} is raised for this
            // collection — where `Plugin\Acl` asks whether it may be taken
            // out of the collection above it — its members have gone. A
            // request answered `403` had emptied it first: measured on
            // 09.12.2026 with `DAV:unbind` granted on `coll` and not on the
            // root, `DELETE /coll` answered `403` and `coll/inside.ics` was
            // destroyed.
            //
            // **§9.6.1 permits that `403` only for a request that got
            // nowhere**: "The server MAY return a 4xx status response, rather
            // than a 207, if the request failed completely." Where the
            // members are gone the request did not fail completely, and the
            // `403` said nothing of the sort — while the section's own form
            // for a partial failure, a `207` naming "which internal resources
            // could NOT be deleted", was not what came back either. It also
            // asks the end state to hold together: "When the DELETE method
            // has completed processing, it MUST result in a consistent URL
            // namespace."
            //
            // `Dav\Method\Transfer` writes the same argument for its own end
            // of the problem: "Asked before anything is removed … a request
            // that was never going to work would have taken it with it."
            //
            // **The seam itself does not move.** Deepest first is its own
            // decision, with its own reason — a refusal further down is met
            // while everything above it is still there to keep that member
            // reachable — and every listener on it sees each node immediately
            // before it goes. What moves ahead of the descent is the
            // question, asked through the helper #196 added for the `404`,
            // which answers `null` for the root because the root is a member
            // of nothing.
            //
            // A file is asked nothing here: it has no members to lose, so the
            // seam's own answer is still in time, and asking twice where once
            // is enough would charge a deployment's resolver for nothing.
            if ($node instanceof ICollection) {
                $refusal = $this->refusalOfRemovingFrom($path);

                if ($refusal !== null) {
                    throw $refusal;
                }
            }

            $failures = $this->removeMembersOf($path, $node);

            if ($failures !== []) {
                // RFC 4918 §9.6.1: what stays keeps its ancestors, or it is
                // left in the tree with nothing addressing it any more.
                return $failures;
            }

            $this->removeOne($path, $node);

            return [];
        } catch (IHttpFailure $refusal) {
            // Either the collection would not say what it holds, or the node
            // itself would not go. Both leave this path where it was.
            return [$path => $refusal];
        }
    }

    /**
     * @throws IHttpFailure If the collection will not say what it holds
     *
     * @return array<string, IHttpFailure> What would not go, by path
     */
    private function removeMembersOf(string $path, INode $node): array
    {
        if (!$node instanceof ICollection) {
            return [];
        }

        $failures = [];

        foreach ($node->children() as $child) {
            $failures += $this->remove(Path::join($path, $child->name()), $child);
        }

        return $failures;
    }

    /**
     * @throws IHttpFailure If a listener or the backend will not have it
     */
    private function removeOne(string $path, INode $node): void
    {
        $this->server->events()->emit(new BeforeUnbind($path));

        $node->delete();

        $this->server->events()->emit(new AfterUnbind($path));
    }

    /**
     * @param array<string, IHttpFailure> $failures
     *
     * @throws IHttpFailure Where the request target itself was refused
     */
    private function answer(string $path, array $failures): Response
    {
        if ($failures === []) {
            return new Response(204);
        }

        // The target is in this list only where it was refused itself, and
        // then it is the only thing in it: a member that stayed keeps its
        // ancestors, so the target is never even attempted.
        $refusalOfTheTarget = $failures[$path] ?? null;

        if ($refusalOfTheTarget !== null) {
            throw $refusalOfTheTarget;
        }

        $report = new MultiStatus();

        foreach ($failures as $failed => $refusal) {
            $report->addFailure($this->server->href($failed), $refusal);
        }

        return (new Response(207, body: $this->server->writer()->write($report->toElement())))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }

}
