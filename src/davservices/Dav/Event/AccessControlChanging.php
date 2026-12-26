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

use DavServices\Event\Event;

/**
 * Raised for an `ACL` request before the list is written.
 *
 * R-ARC-04 names no seam for this. Its list is a minimum rather than the whole
 * of what a server may raise, and `ACL` is not in it. What the requirement does
 * settle about a new one is that it joins the public compatibility promise,
 * which is why this class is as small as it is.
 *
 * **This is the one seam an `ACL` request has**, and it exists because locking
 * is a plugin rather than part of the server (R-ARC-02): RFC 3744 §7.5 says
 * that "A lock on a resource ensures that only the lock owner can modify ACEs
 * that are not inherited and not protected", and the method that writes the
 * list may not ask about locks for that promise to be kept. A listener refuses
 * by throwing, as it does at the seams of a write.
 *
 * 📌 **It carries the path and nothing else.** The entries were written in
 * first and taken out again, for two reasons. The layer gate is the first:
 * `Acl\Ace` lives a layer above this directory, and an event here may not name
 * it (`bin/check-layers.php`) — carrying them would mean moving the entry
 * class down to where nothing but this event would use it. And nothing could
 * check the field if it were here: §7.5's second sentence is the only thing
 * that would read it — "A lock does not protect inherited or protected ACEs" —
 * and this server reports no such entry, so no test could tell a listener that
 * had the entries from one that had not.
 */
final class AccessControlChanging extends Event
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * The path whose access control list is being written.
     */
    public function path(): string
    {
        return $this->path;
    }
}
