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

use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\INode;
use DavServices\Dav\IProperties;
use DavServices\Dav\Property\LivePropertyValues;
use DavServices\Dav\Property\ProtectedProperties;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\NotFound;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Xml\Element;
use DavServices\Xml\MultiStatus;

/**
 * Answers `PROPPATCH`: the properties of one resource are changed, all of them
 * or none (R-DAV-05).
 *
 * The way that promise is kept is by **deciding before writing**. The
 * listeners of {@see PropertiesChanging} and then the node itself say what
 * they will and will not have; only once nothing has been refused does
 * anything get written. A server that wrote as it went and tried to wind back
 * afterwards would be relying on every storage having something to wind back
 * with, and most have nothing of the kind.
 *
 * The node is asked first of those that write, because it holds most of what
 * there is: a refusal from it stops the listeners' writers before they run.
 * Two storages cannot share a transaction, and the order is what decides which
 * way the remaining crack falls.
 *
 * A property that was refused keeps its own status; every other one in the
 * request gets `424 Failed Dependency`, which tells a client the thing it
 * needs — that there is nothing wrong with *those*, and no point in retrying
 * them on their own.
 *
 * Registered like any other method:
 *
 *     $propPatch = new PropPatch($server);
 *     $server->onMethod('PROPPATCH', $propPatch(...));
 */
final class PropPatch
{
    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Changes what the request asks for, or nothing at all.
     *
     * @throws NotFound If there is nothing at the path
     * @throws BadRequest If the body is not a `DAV:propertyupdate`, or changes
     *                    nothing
     */
    public function __invoke(Request $request): Response
    {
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
            // RFC 3744 §3.3 puts `DAV:write-properties` on the resource whose
            // properties are written, which is the path itself — the same
            // question {@see \DavServices\Plugin\Acl} asks at the seam below.
            $refusal = $this->server->events()->emit(
                new PrivilegeNeeded($path, '{DAV:}write-properties'),
            )->refusal();

            throw $refusal ?? $nothingThere;
        }

        $result = new PropPatchResult($path, $this->whatWasAskedFor($request));

        // **RFC 4918 §15 before anybody is asked**: "A protected property is
        // one that cannot be changed with a PROPPATCH request." The names are
        // the memo's rather than any one plugin's, so the refusal cannot hang
        // on a listener a deployment may not have registered — see
        // {@see ProtectedProperties} for the sentence behind each name, and for
        // what a server that let one through hands to the next `PROPFIND`.
        //
        // **The node comes with it for the sake of §15's own note**: "a given
        // property could be protected on one type of resource, but not
        // protected on another type of resource". What it is asked is its
        // `DAV:resourcetype` and nothing besides, which is how a memo says
        // what a resource is — and the names that answer brings are as much
        // the memo's as the flat ones.
        ProtectedProperties::refuseWhatIsProtectedIn($result, $node);

        // **And §4.1 for what that line left open.** "A live property has
        // its syntax and semantics enforced by the server [...] All instances
        // of a given live property MUST comply with the definition associated
        // with that property name." The definitions are the memo's, not a
        // deployment's, so the check is the method's: a server that registers
        // no plugin at all must still not record `yesterday` as a creation
        // date. Measured on 10.12.2026, it did — `200`, and a `PROPFIND`
        // handed the word straight back.
        //
        // **Second rather than first**, and asked only about what is still
        // open: §9.2.1 answers a name a client may not write at all with the
        // `403` above, not with a `409` about the value it sent.
        LivePropertyValues::refuseWhatDoesNotComplyIn($result);

        $this->server->events()->emit(new PropertiesChanging($result, $node));

        $this->settleWhatIsLeft($result, $node);

        if (!$result->hasFailure()) {
            $this->write($result);
            $this->server->tree()->forget($path);
        }

        $report = new MultiStatus();
        $report->addProperties($this->server->href($path), $result->byStatus(), errors: $result->errors());

        return (new Response(207, body: $this->server->writer()->write($report->toElement())))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }

    /**
     * What the body asks to be changed, in the order it asks for it.
     *
     * RFC 4918 §9.2 has the instructions carried out in the order they were
     * sent: a client that removes a property and then sets it means to end up
     * with the value, and one that does it the other way round means to end up
     * with nothing.
     *
     * @throws BadRequest If the body is not a `DAV:propertyupdate`, or asks
     *                    for no change at all
     *
     * @return array<string, Element|string|null> Null removes the property
     */
    private function whatWasAskedFor(Request $request): array
    {
        $body = $request->body();

        if ($body->isEmpty()) {
            throw new BadRequest('A PROPPATCH that changes nothing is not a request.');
        }

        $document = $this->server->parse($body);

        if ($document->name() !== '{DAV:}propertyupdate') {
            throw new BadRequest('The body of a PROPPATCH is a DAV:propertyupdate.');
        }

        $mutations = [];

        foreach ($document->children() as $instruction) {
            $removing = $instruction->name() === '{DAV:}remove';

            if (!$removing && $instruction->name() !== '{DAV:}set') {
                continue;
            }

            foreach ($instruction->children() as $prop) {
                if ($prop->name() !== '{DAV:}prop') {
                    continue;
                }

                foreach ($prop->children() as $property) {
                    $mutations[$property->name()] = $removing ? null : $property;
                }
            }
        }

        if ($mutations === []) {
            throw new BadRequest('This PROPPATCH asks for no change at all.');
        }

        return $mutations;
    }

    /**
     * Asks the node about everything nobody else has taken on.
     *
     * In one call, so that the storage holding most of the properties makes
     * its changes together or not at all. A node that keeps no properties can
     * take none, and says so for each rather than letting the request look as
     * though it had worked.
     *
     * **And it is not asked at all once something has been refused**, which is
     * RFC 4918 §9.2: "Instructions MUST either all be executed or none
     * executed. Thus, if any error occurs during processing, all executed
     * instructions MUST be undone and a proper error result returned." For a
     * node, being asked *is* the execution — {@see IProperties::patchProperties()}
     * answers with what it changed — so a request that has already failed must
     * not reach it. Measured on 10.12.2026, before this line: a `PROPPATCH`
     * setting `DAV:displayname` beside `DAV:getetag` answered `403` for the
     * one and `424` for the other, **and the display name was written** — and
     * so did the same request beside a `DAV:creationdate` of `yesterday`, with
     * §9.2.1's `409` in place of the `403`. The remaining names then carry no
     * status of their own, which {@see PropPatchResult::byStatus()} already
     * reports as the `424` §9.2.1 asks for.
     *
     * Nothing is undone here, and nothing needs to be: this is the one order
     * in which "none executed" costs no wind-back, which is what the class's
     * own note about two storages not sharing a transaction is about.
     */
    private function settleWhatIsLeft(PropPatchResult $result, INode $node): void
    {
        $open = $result->open();

        if ($open === [] || $result->hasFailure()) {
            return;
        }

        if (!$node instanceof IProperties) {
            foreach (array_keys($open) as $name) {
                $result->set($name, 403);
            }

            return;
        }

        foreach ($node->patchProperties($open) as $name => $status) {
            $result->set($name, $status);
        }

        // A backend that says nothing about a property has not changed it.
        // Reporting `200` for a change nobody confirmed is the one answer that
        // cannot be taken back.
        foreach (array_keys($open) as $name) {
            $result->set($name, 403);
        }
    }

    /**
     * Runs the writers of the listeners that took a property on.
     *
     * Only once nothing has been refused, so that a listener never writes into
     * a request that is going to fail.
     */
    private function write(PropPatchResult $result): void
    {
        $mutations = $result->mutations();

        foreach ($result->writers() as $name => $writer) {
            $writer($mutations[$name] ?? null);
            $result->set($name, 200);
        }
    }
}
