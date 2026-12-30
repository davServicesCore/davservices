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

namespace DavServices\Dav\Event;

use DavServices\Dav\PropPatchResult;
use DavServices\Event\Event;
use DavServices\Xml\Element;

/**
 * Raised for an extended `MKCOL` before anything at all is created — what the
 * body asks to set on a collection that does not exist yet.
 *
 * **It is {@see PropertiesChanging} with no node**, and that is the whole
 * difference. There is nothing to hand a listener, because the thing the
 * properties belong to is what the request is asking for; a listener that
 * needs to know what is being made reads {@see self::resourceTypes()}, which
 * is the only description of it there is.
 *
 * A listener **refuses** a value it will not have stored, with
 * {@see PropPatchResult::set()} and the condition its memo names for it.
 * Nobody takes a property on here: RFC 5689 §3 has the whole request succeed
 * or change nothing — "If any one instruction fails to execute successfully,
 * all instructions MUST fail (i.e., either all succeed or all fail)" — and
 * the store is handed the kind and every property in one call so that it can
 * keep that promise. A listener that wrote something of its own would be the
 * one thing nobody could undo.
 *
 * **This is where RFC 5689 §4's MUST is kept**: "If a server supports this
 * extension and the other extension listed, then the server MUST support use
 * of the extended MKCOL method to achieve the same result as the MKxxx method
 * of the other extension." A `MKxxx` method of another memo refuses what its
 * own memo forbids; the extended `MKCOL` that stands in for it can only do
 * the same if the plugin that speaks for that memo is asked — and the layer
 * direction says it cannot be asked any other way, a method of `Dav` knowing
 * nothing of calendars or address books.
 *
 * {@see \DavServices\Dav\Method\MkCol} raises it, and answers in RFC 5689
 * §3.5's shape: a `DAV:mkcol-response` whose `propstat` carries the property,
 * its status and the condition.
 */
final class CollectionPropertiesChanging extends Event
{
    /**
     * @param list<string> $resourceTypes The `DAV:resourcetype` children the
     *                                    body asked for, as
     *                                    `{namespace}localname`; a plain
     *                                    collection is `{DAV:}collection`
     *                                    alone
     */
    public function __construct(
        private readonly PropPatchResult $result,
        private readonly array $resourceTypes,
    ) {
    }

    /**
     * What is to be set, and what has been said about it so far.
     *
     * The values are {@see Element}s as the body carried them, which is what
     * {@see PropPatchResult::mutations()} hands over.
     */
    public function result(): PropPatchResult
    {
        return $this->result;
    }

    /**
     * The kind of collection the body asked for.
     *
     * @return list<string>
     */
    public function resourceTypes(): array
    {
        return $this->resourceTypes;
    }
}
