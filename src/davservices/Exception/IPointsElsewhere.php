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

/**
 * A failure that names where the resource is instead.
 *
 * RFC 4918 §13.2 obliges the server to say so inside a Multi-Status: "Servers
 * MUST use this new element with redirect responses in Multi-Status", the
 * element being §14.9's `DAV:location`. Outside one, the same value is what the
 * `Location` header carries — §14.9 defines the element as "a single href
 * element with the same value that would be used in a Location header", so the
 * two are one fact told in the two places a message has for it.
 *
 * It is an interface rather than the class alone because a backend brings its
 * own refusals, as {@see IHttpFailure} already expects: a store that knows a
 * member has moved should be able to say it with its own exception type and
 * still be answered right. {@see Redirect} is what this library throws.
 */
interface IPointsElsewhere extends IHttpFailure
{
    /**
     * The URI of the resource, as it would be written in a `Location` header.
     */
    public function location(): string;
}
