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

use DavServices\Dav\Server;
use DavServices\Http\Request;
use DavServices\Http\Response;

/**
 * Answers `OPTIONS`: what this server is, and what it will do.
 *
 * A client decides everything else from this answer. Windows will not mount a
 * share whose answer lacks `MS-Author-Via`, and no client offers to lock a
 * resource on a server whose `DAV` header does not say `2`.
 *
 * Which makes every line of it a promise, and a promise the server cannot keep
 * worse than one it never made. So nothing here is written down in advance:
 * the methods are the ones registered with the server, and the compliance
 * classes are named by the plugins that provide them (R-HTTP-11). A server
 * built without the lock plugin says nothing about class 2, and a client then
 * never asks it for something it cannot do.
 *
 * **What the header says is asked of {@see Server::whatIsSupported()} rather
 * than worked out here**, because RFC 4918 §10.1 owes it "on all OPTIONS
 * responses" and this method builds only the one it answers itself: since
 * RFC 3744 §3.1 made the read privilege control the method, a refusal above
 * it is an answer to it too, and that one the server finishes.
 *
 * Registered like any other method:
 *
 *     $options = new Options($server);
 *     $server->onMethod('OPTIONS', $options(...));
 */
final class Options
{
    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Answers the request.
     *
     * RFC 9110 §7.1 lets a client ask about the server itself with
     * `OPTIONS *` rather than about a resource. Nothing here looks at the
     * path, so both are answered the same way.
     */
    public function __invoke(Request $request): Response
    {
        $answered = $this->server->whatIsSupported($request);

        return (new Response(200))
            ->withHeader('DAV', implode(', ', $answered->compliance()))
            ->withHeader('Allow', implode(', ', $answered->methods()))
            ->withHeader('MS-Author-Via', 'DAV')
            ->withHeader('Content-Length', '0');
    }
}
