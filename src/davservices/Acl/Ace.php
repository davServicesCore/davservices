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

/**
 * One access control entry, as an `ACL` request named it (RFC 3744 §5.5).
 *
 * > Each DAV:ace element specifies the set of privileges to be either granted
 * > or denied to a single principal.
 *
 * **It only ever grants**, and that is not a simplification but what this
 * server has already told every client. `Plugin\Acl`'s
 * `DAV:acl-restrictions` carry `DAV:grant-only`, and §8.1.1 makes the
 * condition apply exactly then: "The ACEs submitted in the ACL request MUST
 * NOT include a deny ACE. This precondition applies only when the ACL
 * restrictions of the resource include the DAV:grant-only constraint". A
 * value that could carry a denial would be able to hold a state the method
 * refuses one line earlier.
 *
 * **The principal is an href or one of four names.** §5.5.1 gives six forms,
 * of which `DAV:all`, `DAV:authenticated`, `DAV:unauthenticated` and
 * `DAV:self` are empty elements and so say all there is to say; the fifth is
 * a URL. The sixth, `DAV:property`, carries a property name inside it and
 * this library can neither store nor report it — see
 * {@see IPrivilegeResolver}, which says the same of the read side, and
 * {@see Method\Acl} for the precondition a request carrying
 * one is answered with.
 *
 * **A URL arrives as an href rather than as a path**, because that is the
 * form the read side deals in: `Plugin\Acl` hands the resolver URLs "because
 * that is what an access control entry names; the tree deals in paths". An
 * entry stored under a path would be one the `DAV:acl` property could never
 * report back.
 *
 * **Two entries may name one principal**, so a list of these is a list and
 * not a map. §8.1 replaces what is there with "exactly" what the body named,
 * and collapsing two entries into one would answer a later `PROPFIND` with a
 * list no client ever sent.
 */
final class Ace
{
    /**
     * @param string $principal An href, or one of §5.5.1's four names as
     *                          `{DAV:}all`, `{DAV:}authenticated`,
     *                          `{DAV:}unauthenticated` or `{DAV:}self`
     * @param PrivilegeSet $privileges What this entry grants. Built from the
     *                                 tree of the resource it is for, so a
     *                                 name in no tree and an abstract name
     *                                 have both been refused before one of
     *                                 these exists (§5.5.2)
     */
    public function __construct(
        private readonly string $principal,
        private readonly PrivilegeSet $privileges,
    ) {
    }

    /**
     * Who this entry is for.
     */
    public function principal(): string
    {
        return $this->principal;
    }

    /**
     * What it grants them.
     */
    public function privileges(): PrivilegeSet
    {
        return $this->privileges;
    }
}
