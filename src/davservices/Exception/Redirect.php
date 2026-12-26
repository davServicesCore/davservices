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

namespace DavServices\Exception;

use DavServices\Xml\Element;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The resource is somewhere else, and this is where.
 *
 * Thrown by a node or a backend that knows a resource has moved. The server
 * answers it like any other failure — with the status it carries — and adds the
 * place: a `Location` header on a plain answer, RFC 4918 §14.9's
 * `DAV:location` inside a Multi-Status, where §13.2 makes it a MUST.
 *
 *     throw new Redirect(301, 'https://other.example.com/books/work/');
 *
 * **The only refusal here whose status is not its class.** Every other one
 * fixes a single status in a constant, because a `403` is a `403` whoever
 * throws it. A redirect is a family of six in §13.2's own words — "Redirect
 * responses (300-303, 305, and 307) defined in HTTP 1.1" — and which of them
 * is meant is the resource's to say: 301 and 302 differ in permanence alone,
 * and nothing in a library can know which a deployment meant. So the status is
 * an argument, and {@see IHttpFailure} is implemented rather than
 * {@see DavException} extended, that class fixing `status()` for good reason.
 *
 * RFC 9110 §15.4.9's 308 stands beside §13.2's six. That memo's §15.4 sorts
 * redirects into four kinds and puts it in the first of them: "Redirects that
 * indicate this resource might be available at a different URI, as provided by
 * the Location header field, as in the status codes 301 (Moved Permanently),
 * 302 (Found), 307 (Temporary Redirect), and 308 (Permanent Redirect)."
 * §13.2's list is from 2007 and cannot have excluded a status defined in 2014.
 *
 * Which leaves two of the 3xx class out, each for its own reason. A `304` is
 * §15.4's fourth kind, "Redirection to a previously stored result": §15.4.5 has
 * the server "redirecting the client to make use of that stored
 * representation", so there is no other URI to name, and the answer belongs to
 * the conditional machinery rather than to a node. A `306` "is no longer used,
 * and the code is reserved" (§15.4.7).
 */
final class Redirect extends RuntimeException implements IPointsElsewhere
{
    /**
     * The statuses that come with a place: §13.2's six and §15.4.9's one.
     *
     * @var list<int>
     */
    private const WITH_A_NEW_URI = [300, 301, 302, 303, 305, 307, 308];

    /**
     * @param int $status One of the redirect statuses RFC 4918 §13.2 and RFC
     *                    9110 §15.4 give a new URI to
     * @param string $location Where the resource is, written as a `Location`
     *                         header would write it
     * @param string $message For the log and for `DAV:responsedescription`
     * @param Element|string|null $errorElement Condition of RFC 4918 §16 where
     *                                          one applies: its name where it
     *                                          is empty, the element itself
     *                                          where it carries detail
     * @param Throwable|null $previous The cause, which a log needs to stay useful
     *
     * @throws InvalidArgumentException If the status carries no new URI, or the
     *                                  place is empty — both of which would
     *                                  make the answer contradict itself
     */
    public function __construct(
        private readonly int $status,
        private readonly string $location,
        string $message = '',
        private readonly Element|string|null $errorElement = null,
        ?Throwable $previous = null,
    ) {
        if (!in_array($status, self::WITH_A_NEW_URI, true)) {
            throw new InvalidArgumentException(sprintf(
                'HTTP gives %d no other URI to go to: a redirect is 300 to 303, 305 or 307 (RFC 4918 §13.2) or 308 (RFC 9110 §15.4.9).',
                $status,
            ));
        }

        if ($location === '') {
            throw new InvalidArgumentException(
                'A redirect to nowhere tells a client less than no redirect at all: RFC 4918 §14.9 carries "a single href element with the same value that would be used in a Location header".',
            );
        }

        parent::__construct($message, $status, $previous);
    }

    /**
     * The redirect status this resource named.
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * The precondition to name in a `DAV:error` body, or null.
     */
    public function errorElement(): Element|string|null
    {
        return $this->errorElement;
    }

    /**
     * Where the resource is, as a `Location` header would write it.
     */
    public function location(): string
    {
        return $this->location;
    }
}
