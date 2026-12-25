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

namespace DavServices\Dav\Locks;

use DateTimeImmutable;
use DavServices\Uri\Path;
use DavServices\Xml\Element;

/**
 * One write lock (R-LOCK-01, RFC 4918 §6).
 *
 * A lock is held against a path rather than against a node, because it
 * outlives the objects of one request: two requests to one server are two
 * processes as often as not, and the node that answered the first is gone by
 * the time the second arrives.
 *
 * **It does not outlive the resource.** RFC 4918 §9.6 has a successful
 * `DELETE` "destroy locks rooted on the deleted resource", and §6.1's eighth
 * statement says the same of any request that unmaps a lock-root. This class
 * used to say the opposite here — that a lock "goes on holding a path after
 * what was there has been deleted — which is what keeps a second client from
 * putting something else in its place" — and §7.3 is where that reading comes
 * apart: a name is reserved by a resource, since "a successful lock request to
 * an unmapped URL MUST result in the creation of a locked (non-collection)
 * resource with empty content", never by a lock over nothing. What enforces
 * the memo's rule is {@see \DavServices\Plugin\Locks}, at the seams where
 * something has gone.
 *
 * Two questions everything else asks it.
 *
 * **What does it reach?** One taken at `Depth: 0` holds its own resource; one
 * taken at `infinity` holds everything below its root as well, which is how a
 * client stops a whole calendar from moving under it. The slash matters here
 * as everywhere: `alice2` does not lie below `alice`.
 *
 * **Is it still there?** A lock ends (R-LOCK-03), and one that has ended is
 * not a lock. The moment is handed in rather than read from the clock, so that
 * two parts of one request cannot disagree about what time it is — and so that
 * the question has an answer a test can check.
 */
final class LockInfo
{
    /**
     * @param string $root The path it was taken on, which is its
     *                     `DAV:lockroot`
     * @param string $token The name it is held by; see {@see LockToken}
     * @param bool $deep Whether it reaches below its root, which is the
     *                   `Depth: infinity` of RFC 4918 §9.10.3
     * @param Element|null $owner The whole `DAV:owner` the client wrote
     *                            about itself, kept as it arrived
     * @param DateTimeImmutable|null $expiresAt When it ends; null for one
     *                                          taken with `Timeout: Infinite`
     * @param string|null $createdBy The principal that took it, as the server
     *                               authenticated it; null where the server
     *                               knew of none. **Not `$owner`** — see
     *                               {@see self::createdBy()}
     */
    public function __construct(
        private readonly string $root,
        private readonly string $token,
        private readonly LockScope $scope,
        private readonly bool $deep,
        private readonly ?Element $owner,
        private readonly ?DateTimeImmutable $expiresAt,
        private readonly ?string $createdBy = null,
    ) {
    }

    /**
     * The path it was taken on.
     */
    public function root(): string
    {
        return $this->root;
    }

    /**
     * The name it is held by.
     */
    public function token(): string
    {
        return $this->token;
    }

    /**
     * Whether anybody else may hold one here at the same time.
     */
    public function scope(): LockScope
    {
        return $this->scope;
    }

    /**
     * Whether it reaches below its root.
     */
    public function isDeep(): bool
    {
        return $this->deep;
    }

    /**
     * Whatever the client wrote about itself, as it wrote it: the whole
     * `DAV:owner` element (RFC 4918 §14.17), or nothing where it sent none.
     */
    public function owner(): ?Element
    {
        return $this->owner;
    }

    /**
     * When it ends, or null for one that does not.
     */
    public function expiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /**
     * **Who took it, as the server authenticated them** (RFC 4918 §6.4).
     *
     * Not {@see self::owner()}, and the difference is the whole reason this
     * exists. `DAV:owner` is "a description of the principal taking out a
     * lock" that the **client** supplies (§14.17), kept here as it arrived: a
     * client may write anything in it, so nothing may be decided by it. This
     * is the identity the server established for the request the lock was
     * taken in, which is what §6.4's MUST compares against — "a server MUST
     * check that the authenticated principal matches the lock creator".
     *
     * **Null means the server knew of none**, and then nothing is compared:
     * a deployment without authentication answers no principal at all
     * (R-ARC-02 keeps locking working there), and §6.4's third paragraph
     * leaves that case to the deployment — "There is no requirement for
     * servers to accept LOCK requests from all users or from anonymous
     * users". A record kept before this field existed reads the same way, and
     * says as much as it knows: nothing.
     */
    public function createdBy(): ?string
    {
        return $this->createdBy;
    }

    /**
     * The same lock, held until later (RFC 4918 §9.10.2).
     *
     * What a refresh is: the same token, the same reach, the same owner, and
     * **the same creator** — a refresh does not change who took it, and one
     * that forgot would hand a lock to whoever refreshed it. A server that
     * handed out a **new** lock would leave the old one standing, held by
     * nobody, and the client would find its own resource locked against it
     * until that one ran out.
     */
    public function until(?DateTimeImmutable $expiresAt): self
    {
        return new self($this->root, $this->token, $this->scope, $this->deep, $this->owner, $expiresAt, $this->createdBy);
    }

    /**
     * Does this lock hold that path?
     *
     * The slash is the whole of it: `alice2` does not lie below `alice`, and a
     * lock that thought otherwise would refuse writes to somebody else's
     * account. The root of the tree is spelt as nothing at all, and a deep
     * lock there reaches everything.
     */
    public function covers(string $path): bool
    {
        if ($path === $this->root) {
            return true;
        }

        return $this->deep && Path::isBelow($path, $this->root);
    }

    /**
     * Has it run out by then?
     *
     * The moment it ends is the first moment it is gone: a lock good for ten
     * seconds is not still good at the tenth.
     */
    public function hasExpired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt !== null && $now >= $this->expiresAt;
    }
}
