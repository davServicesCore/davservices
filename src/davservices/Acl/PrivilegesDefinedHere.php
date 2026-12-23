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

use DavServices\Dav\INode;

/**
 * Which privilege tree governs one resource (RFC 3744 §5.3).
 *
 * > This is a protected property that identifies the privileges defined for
 * > the resource.
 *
 * **For the resource, not for the server**, and two answers of this library
 * hang on it: what `DAV:supported-privilege-set` reports, and what an `ACL`
 * request may name — §5.5.2 asking for "non-abstract elements specified in
 * the DAV:supported-privilege-set of that resource". Asked in one place
 * because two places that disagreed would offer a client a privilege in the
 * report and refuse it in the method.
 *
 * Almost every resource has nothing of its own. A node that says otherwise is
 * asked, which is how RFC 6638 §6's scheduling privileges reach the Inbox and
 * Outbox "on which they are defined" without this layer knowing what either
 * is — see {@see IPrivileges}.
 */
final class PrivilegesDefinedHere
{
    /**
     * The tree of that resource: its own where it has one, the server's
     * otherwise.
     *
     * @param Privilege $everywhere What this server grants everywhere, which
     *                              a node of its own is given so that it can
     *                              add to it rather than replace it
     */
    public static function of(INode $node, Privilege $everywhere): Privilege
    {
        return $node instanceof IPrivileges ? $node->privilegesDefinedHere($everywhere) : $everywhere;
    }
}
