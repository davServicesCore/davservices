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

namespace DavServices\Acl;

use DavServices\Exception\IHttpFailure;

/**
 * Where an `ACL` request ends up (RFC 3744 §8.1, R-ACL-09).
 *
 * **The other direction of {@see IPrivilegeResolver}**, and a seam of its own
 * rather than two more methods on that one. A deployment may perfectly well
 * answer who holds what and have nowhere to put a change — rights kept in a
 * directory it does not administer, say — and a resolver that had to carry a
 * writer would make every such deployment implement a refusal.
 *
 * **Whether this exists decides whether the method does.** `Plugin\Acl`
 * registers `ACL` only where it was given one, which is what keeps §7.2's
 * promise from being made twice over: the `access-control` field "MUST
 * indicate that the server supports all MUST level requirements and REQUIRED
 * features specified in this document", and §8.1's method is among them.
 *
 * **One call carries the whole list.** §8.1: an invocation "modifies all
 * non-inherited and non-protected ACEs in a resource's access control list to
 * exactly match the ACEs contained within in the DAV:acl XML element
 * (specified in Section 5.5) of the request body". So this is a replacement
 * and never an addition, and an empty list is a proper one — §5.5: "If the
 * DAV:acl property is empty, no principal is granted any privilege."
 *
 * **Nothing here is ever asked to half-do it.** §8.1: "Unless the
 * non-inherited and non-protected ACEs of the DAV:acl property of the
 * resource can be updated to be exactly the value specified in the ACL
 * request, the ACL request MUST fail." An implementation that cannot store
 * the list whole raises rather than storing part of it.
 *
 * **What this library has already refused before calling.** A body that is
 * not well formed, a denial, an inverted principal, an abstract privilege, a
 * privilege the resource's tree has not, and a `DAV:property` principal are
 * all answered by {@see Method\Acl}; so is the want of
 * `DAV:write-acl` (§3.8), at the seam before the method runs. What is left is
 * what only a deployment knows, and §8.1.1 gives it a name:
 * `DAV:no-ace-conflict`, "a catchall error code indicating that an
 * implementation-specific ACL restriction has been violated".
 *
 * **Visibility does not arise here.** §8.1 allows that "the ACEs visible to
 * the current user in the DAV:acl property may only be a portion of the
 * complete set", in which case "an ACL request only modifies the set of ACEs
 * visible to the current user". `IPrivilegeResolver::principalsForPath()`
 * reports every holder without regard to who is asking, so the visible set
 * and the complete set are one here, and this seam replaces all of it.
 */
interface IAclWriter
{
    /**
     * Makes the access control list of one resource exactly this.
     *
     * @param string $path Normalised and decoded, without a leading slash —
     *                     the same form {@see IPrivilegeResolver::forPath()}
     *                     is given
     * @param list<Ace> $aces In the order the body named them, which is the
     *                        order `DAV:acl` is to report them in; empty
     *                        grants nobody anything
     *
     * @throws IHttpFailure Where the list cannot be stored exactly as it
     *                      stands. §8.1.1's shape for a restriction of the
     *                      deployment's own is a `403` carrying
     *                      `{DAV:}no-ace-conflict`, and
     *                      {@see \DavServices\Exception\Forbidden} takes that
     *                      element — a refusal raised here reaches the client
     *                      as the memo asks, and nothing has been written
     */
    public function setAcl(string $path, array $aces): void;
}
