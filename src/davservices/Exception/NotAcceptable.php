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
 * Nothing the request said it would take can be sent.
 *
 * RFC 2616 §14.1: "If an Accept header field is present, and if the server
 * cannot send a response which is acceptable according to the combined Accept
 * field value, then the server SHOULD send a 406 (not acceptable) response."
 *
 * A vCard 4.0 asked for as JSON, for instance.
 */
final class NotAcceptable extends DavException
{
    protected const STATUS = 406;
}
