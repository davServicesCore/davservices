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

namespace DavServices\Plugin;

use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Server;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\MalformedPath;
use InvalidArgumentException;

/**
 * Answers the two ".well-known" URIs RFC 6764 registers, so that a client that
 * knows only a host can find where this server is mounted.
 *
 * A service need not sit at the root of the site that hosts it. RFC 6764 §1:
 * "if CalDAV is implemented as a "servlet" in a web server "container", the
 * servlet "context path" might be "/caldav/"" — and an SRV record carries a
 * host and a port and no path at all. So the memo registers a stub at a fixed
 * place and has it point at the real one:
 *
 *     (new Discovery($server))->register();
 *
 * Until that line is written a server answers those two paths as it answers
 * any other it does not hold. That is deliberate, and not the usual "a plugin
 * is optional": the ".well-known" prefix is a fact about a **site**, and only
 * the application that mounted this library knows whether it owns the site's
 * root or shares it with something else.
 *
 * **What §5 asks.** "The server MUST redirect HTTP requests for that resource
 * to the actual "context path" using one of the available mechanisms provided
 * by HTTP (e.g., using a 301, 303, or 307 response). Clients MUST handle HTTP
 * redirects on the ".well-known" URI. Servers MUST NOT locate the actual
 * CalDAV or CardDAV service endpoint at the ".well-known" URI as per
 * Section 1.1 of [RFC5785]." The second sentence is the client's; the other
 * two are kept here, the first by {@see self::__invoke()} and the third by the
 * constructor's guard on the mount point.
 *
 * **Which of the three statuses, and why the choice is not a taste.** §6 says
 * what arrives: "The client does a "PROPFIND" [RFC4918] request with the
 * request URI set to the initial "context path"", and where no TXT record
 * named one, "the initial "context path" is taken to be "/.well-known/caldav"
 * (for CalDAV) or "/.well-known/carddav" (for CardDAV)". RFC 9110 §15.4.4 ends
 * that request — a client met with a `303` "can perform a retrieval request
 * targeting that URI (a GET or HEAD request if using HTTP)", so the body the
 * client asked `DAV:current-user-principal` for would never be written. And
 * §15.4.2's `301` says the context path is permanent and "is heuristically
 * cacheable", while §5's own MAY below leaves it free to "differ from user to
 * user" — a shared cache keyed on the URI alone would then hand one user the
 * path of another. §15.4.8 is the one left, and it is the one that fits: "the
 * user agent MUST NOT change the request method if it performs an automatic
 * redirection to that URI."
 *
 * 📌 **A `308` was considered and refused.** It keeps the method as a `307`
 * does, but RFC 9110 §15.4.9 gives it the permanence of a `301` — "the target
 * resource has been assigned a new permanent URI" — which a library whose
 * mount point is an argument cannot promise on an application's behalf.
 *
 * **The MAY is declined, and must stay open all the same.** §5: "the server
 * MAY require authentication when a client tries to access the ".well-known"
 * URI (i.e., the server would return a 401 status response to the
 * unauthenticated request from the client, then return the redirect response
 * only after a successful authentication by the client)." This answers every
 * caller alike, because what it answers with is one mount point and says
 * nothing about anybody. But the sentence puts the `401` first and the
 * redirect "only after", so a listener that has already answered keeps its
 * answer — otherwise an application that wanted the offer could not take it
 * without rewriting this class.
 */
final class Discovery
{
    /**
     * The URI RFC 6764 §9.1.1 registers, written as the memo writes it.
     *
     * The suffix is `caldav` and the prefix is RFC 5785 §3's: "A well-known
     * URI is a URI [RFC3986] whose path component begins with the characters
     * "/.well-known/"".
     *
     * **A path, and never a prefix.** RFC 5785 §3 lets a registration say more
     * — it "MAY also contain additional information, such as the syntax of
     * additional path components, query strings and/or fragment identifiers to
     * be appended to the well-known URI" — and RFC 6764 says none of it. So
     * nothing below this path belongs to this plugin, which is also what §1.1
     * of that memo asks of the space: well-known URIs "are not intended for
     * general information retrieval or establishment of large URI namespaces
     * on the Web".
     *
     * **Read exactly as registered.** RFC 3986 §6.2.2.1 makes the scheme and
     * the host the exception and nothing else: "The other generic syntax
     * components are assumed to be case-sensitive unless specifically defined
     * otherwise by the scheme". **By the scheme** — so it is `http` and
     * `https` that would have to say so, and a memo registering a path under
     * them could not say it for them even if it tried.
     */
    private const CALENDAR = '/.well-known/caldav';

    /**
     * The URI RFC 6764 §9.1.2 registers, on the same terms.
     *
     * **Two constants rather than a list**, which is the shape this can be
     * probed in: a list is matched with `in_array`, whose third argument no
     * case could ever hold — both sides are strings, so a strict comparison
     * and a loose one cannot disagree, and a mutant that dropped it would
     * stand unanswered. Two comparisons have nothing in them that a case
     * cannot reach.
     */
    private const CARD = '/.well-known/carddav';

    /** Where the service really is, as a `Location` names it. */
    private readonly string $context;

    /**
     * @throws InvalidArgumentException If this server is mounted at one of the
     *                                  two URIs, which §5 forbids outright
     * @throws MalformedPath If the mount point holds a name that may not be
     *                       addressed
     */
    public function __construct(private readonly Server $server)
    {
        $context = $server->href('');

        if ($context === self::CALENDAR || $context === self::CARD) {
            throw new InvalidArgumentException(sprintf(
                'RFC 6764 §5: a server MUST NOT be the endpoint at "%s"; mount it elsewhere and this redirects to it.',
                $context,
            ));
        }

        $this->context = str_ends_with($context, '/') ? $context : $context . '/';
    }

    /**
     * Switches the two URIs on.
     *
     * One seam, and it has to be this one: the stub is no resource in the tree,
     * so there is no node for a method to find and the answer has to come
     * before the method runs.
     */
    public function register(): void
    {
        $this->server->events()->on(BeforeMethod::class, $this(...));
    }

    /**
     * Sends the redirect §5 requires, and leaves every other request alone.
     */
    public function __invoke(BeforeMethod $event): void
    {
        if ($event->response() !== null || !self::isTheStub($event->request())) {
            return;
        }

        $event->answerWith(
            (new Response(307))
                ->withHeader('Location', $this->context)
                // §5: "Servers SHOULD set an appropriate Cache-Control header
                // value (as per Section 14.9 of [RFC2616]) in the redirect
                // response ... For example, if it is anticipated that the
                // location of the redirect might change over time, then a
                // "no-cache" value would be used." A library that is told its
                // mount point at run time is in that case by construction.
                ->withHeader('Cache-Control', 'no-cache'),
        );
    }

    /**
     * Is this request for one of the two stubs?
     *
     * The target is read through the same path handling every other plugin
     * reads one through, which settles two things the memo does not mention.
     * A trailing slash names the same resource, `Uri\Path::normalise()`
     * leaving `/.well-known/caldav/` and `/.well-known/caldav` as one path;
     * and the leading slash it drops is the separator before the first
     * segment rather than part of it, so it is put back to compare against
     * the URIs as {@see self::CALENDAR} and {@see self::CARD} quote them.
     *
     * **A target that is no path at all is not this plugin's to refuse.** It
     * is the method that answers a request this library will not resolve, and
     * an answer here would be a second opinion about a request nobody can
     * read.
     */
    private static function isTheStub(Request $request): bool
    {
        try {
            $uri = '/' . $request->path();
        } catch (MalformedPath) {
            return false;
        }

        return $uri === self::CALENDAR || $uri === self::CARD;
    }
}
