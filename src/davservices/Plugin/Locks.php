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

use Closure;
use DateTimeImmutable;
use DavServices\Backend\ILockBackend;
use DavServices\Dav\Event\AccessControlChanging;
use DavServices\Dav\Event\AfterBind;
use DavServices\Dav\Event\AfterCopy;
use DavServices\Dav\Event\AfterCreateFile;
use DavServices\Dav\Event\AfterMove;
use DavServices\Dav\Event\AfterUnbind;
use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\BeforeMove;
use DavServices\Dav\Event\BeforeUnbind;
use DavServices\Dav\Event\BeforeWriteContent;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Event\StateTokensRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\INode;
use DavServices\Dav\Locks\LockDiscovery;
use DavServices\Dav\Locks\LockInfo;
use DavServices\Dav\Locks\LockRequest;
use DavServices\Dav\Locks\LockScope;
use DavServices\Dav\Locks\LockToken;
use DavServices\Dav\Precondition\HttpConditions;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Conflict;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\Locked;
use DavServices\Exception\PreconditionFailed;
use DavServices\Exception\UnsupportedMediaType;
use DavServices\Http\IfHeader;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use InvalidArgumentException;

/**
 * `LOCK` and `UNLOCK`, and everything a client is told about them (R-LOCK-01,
 * R-LOCK-03).
 *
 * Switched on in one place, because a server without it is a plain WebDAV
 * server rather than a broken one (R-LOCK-06):
 *
 *     $locks = new Locks($server, new LockBackend('/var/lib/davservices/locks'));
 *     $locks->register();
 *
 * Five things are decided here, and each can be got wrong in a way nobody
 * notices until a client loses work.
 *
 * **Who may take a lock.** Two locks conflict when at least one of them is
 * exclusive; two shared ones never do (RFC 4918 §6.1). A deep lock has to
 * clear everything below it as well, because a collection cannot be held whole
 * while somebody holds a piece of it.
 *
 * **How long it lasts.** The client asks, this decides, and the maximum
 * belongs to the server (R-LOCK-03). `Infinite` is answered with the maximum
 * rather than with forever: a lock that never ends is one nobody can clear
 * after a client has crashed.
 *
 * **What a refresh is.** RFC 4918 §9.10.2: a `LOCK` with no body, naming the
 * lock in the `If` header. It is the same lock held until later — handing out
 * a new one would leave the old standing, held by nobody, until it ran out.
 *
 * **Where a lock is released.** `UNLOCK` names a token, and it has to be one
 * held at that path, or a client could release somebody else's resource by
 * accident.
 *
 * **When a lock ends without being released.** RFC 4918 §9.6 and §6.1's
 * eighth statement: a lock whose root has been unmapped is destroyed by the
 * request that unmapped it, which is why the three seams that say something
 * has gone are listened on as well as the five that ask whether it may
 * (R-LOCK-03). A lock left standing over nothing denies the name to every
 * client, its holder included.
 *
 * **What this does not decide is whether an `If` header holds.** The `423` of
 * R-LOCK-04 hangs on the seams below, where a write to a held path that
 * submitted no token for it is refused; the evaluation of the header itself is
 * core WebDAV and lives in {@see \DavServices\Dav\Precondition\RequestConditions},
 * because a condition of entity tags alone needs no locking at all.
 */
final class Locks
{
    private const LOCK_DISCOVERY = '{DAV:}lockdiscovery';

    private const SUPPORTED_LOCK = '{DAV:}supportedlock';

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /**
     * The request being answered, kept from `BeforeMethod` so that the guards
     * on the write seams can read its `If` header. The seams carry paths
     * rather than requests, because a write is a write whoever asked for it.
     */
    private ?Request $request = null;

    /**
     * @param int $maximumSeconds The longest a lock is handed out for,
     *                            whatever the client asks (R-LOCK-03)
     * @param (callable(): DateTimeImmutable)|null $now The clock, handed in so
     *                                                  that a test can say
     *                                                  what time it is and so
     *                                                  that one request reads
     *                                                  it once (R-ARC-05)
     *
     * @throws InvalidArgumentException If the maximum is no stretch of time
     */
    public function __construct(
        private readonly Server $server,
        private readonly ILockBackend $locks,
        private readonly int $maximumSeconds = 3600,
        ?callable $now = null,
    ) {
        if ($maximumSeconds < 1) {
            throw new InvalidArgumentException('A lock has to last at least a second to be worth taking.');
        }

        $this->now = $now === null
            ? static fn (): DateTimeImmutable => new DateTimeImmutable()
            : $now(...);
    }

    /**
     * Switches locking on: the two methods, the compliance class `OPTIONS`
     * answers with, the two properties a `PROPFIND` may ask for, and the
     * guard on every seam a write passes through.
     *
     * **Nothing here reaches into a method class.** Every refusal hangs on a
     * seam that was already there, which is what R-ARC-02 is for: if a write
     * could not be caught, the answer would be a missing seam rather than a
     * special case inside the method.
     */
    public function register(): void
    {
        $events = $this->server->events();

        $this->server->onMethod('LOCK', $this->lock(...));
        $this->server->onMethod('UNLOCK', $this->unlock(...));

        $events->on(OptionsRequested::class, $this->announce(...));
        $events->on(PropertiesRequested::class, $this->describe(...));

        $events->on(BeforeMethod::class, $this->rememberTheRequest(...));
        $events->on(StateTokensRequested::class, $this->nameTheTokensHeldOn(...));

        // A `COPY` needs no seam of its own: it reads its source and binds
        // its destination, and binding is one of these three. Nothing about
        // the source changes, so a lock there is no reason to refuse it.
        foreach ([BeforeWriteContent::class, BeforeBind::class, BeforeUnbind::class] as $seam) {
            $events->on($seam, $this->refuseAWriteToAHeldPath(...));
        }

        $events->on(BeforeMove::class, $this->refuseAMoveThatIsHeld(...));
        $events->on(PropertiesChanging::class, $this->refuseAPropertyChangeOnAHeldPath(...));
        $events->on(AccessControlChanging::class, $this->refuseAnAclRequestOnAHeldPath(...));

        // **And the seams that say something has gone.** RFC 4918 §9.6 and
        // §6.1's eighth statement: a lock whose root has been unmapped is
        // destroyed by the request that unmapped it. The three are the three
        // ways this library unmaps a URL — a removal, the source of a `MOVE`,
        // and a destination a transfer deleted to make room for itself.
        $events->on(AfterUnbind::class, $this->destroyWhatHeldWhatHasGone(...));
        $events->on(AfterCopy::class, $this->destroyWhatHeldWhatATransferReplaced(...));
        $events->on(AfterMove::class, $this->destroyWhatHeldWhatATransferReplaced(...));
    }

    /**
     * Which state tokens a path is in the state of (RFC 4918 §10.4).
     *
     * **This is the whole of what locking contributes to a precondition.**
     * The evaluation itself is core WebDAV and lives in the server, because
     * an `If` header of entity tags alone needs no locking at all — see
     * {@see \DavServices\Dav\Precondition\RequestConditions}.
     */
    public function nameTheTokensHeldOn(StateTokensRequested $event): void
    {
        foreach ($this->locks->locksOn($event->path(), ($this->now)()) as $lock) {
            $event->add($lock->token());
        }
    }

    /**
     * Keeps the request being answered, so that the guards below can read the
     * tokens it submitted.
     *
     * The seams they hang on carry paths rather than requests, because a
     * write is a write whoever asked for it — but whether it may go through
     * depends on what this particular client sent.
     */
    public function rememberTheRequest(BeforeMethod $event): void
    {
        $this->request = $event->request();
    }

    /**
     * Takes a lock, or holds an existing one for longer.
     *
     * @throws Conflict If the collection a new resource would go in is missing
     * @throws Locked If somebody else holds what was asked for
     * @throws PreconditionFailed If a condition the request attached does not hold,
     *                            or a refresh names no lock held at the path
     * @throws BadRequest If the request cannot be read
     */
    public function lock(Request $request): Response
    {
        $path = $this->server->path($request);
        $now = ($this->now)();

        // RFC 4918 §9.10.2: no body at all is a refresh of a lock the `If`
        // header names, not a request for a new one.
        if ($request->body()->isEmpty()) {
            return $this->answer($this->refreshed($path, $request, $now), 200, $now);
        }

        $asked = LockRequest::read($this->server->parse($request->body()), $request->headers());

        // **Where nothing is bound, this method creates** (RFC 4918
        // §9.10.4), and that half is asked about before anything is
        // written: the bind seam first and the collection above it after,
        // which is §8.1's order. What comes back is the collection the name
        // would go in, or null where something is bound already.
        $room = $this->roomWhereNothingIsYet($path);

        $this->refuseWhereItWouldConflict($path, $asked->scope(), $asked->isDeep(), $now);

        // **RFC 9110 §13.2.1**, after this method's own checks and "just
        // before it would … perform the action associated with the request
        // method". The `403`, the `409` and the `423` above therefore come
        // first, which is what the same section asks of them: "failures
        // that can be detected before significant processing occurs take
        // precedence over the evaluation of preconditions".
        //
        // **And they are weighed before the empty resource is created**,
        // because that creation is what RFC 4918 Appendix D.1 has a client
        // use them to prevent: "If the client wishes to avoid accidentally
        // creating either lock-null or empty locked resources, an
        // "If-Match: *" header can be included with LOCK requests to
        // prevent the server from creating a new resource." Weighed after,
        // the wildcard would hold against the resource this method had
        // just made, and the client would be told `201` for the one thing
        // it had asked the server not to do.
        //
        // **Nothing is passed here for RFC 4918 §8.5's sake**, because
        // whoever guards this path has been asked already: a path that
        // holds something at `BeforeMethod`, where
        // {@see Acl::guardTakingALock()} asks for `DAV:write-content`, and
        // one that holds nothing at the bind seam above.
        HttpConditions::answerWhereTheyDecide($request, $this->whatIsThere($path));

        if ($room !== null) {
            $this->bindAnEmptyResource($path, $room);
        }

        $lock = new LockInfo(
            $path,
            LockToken::fresh(),
            $asked->scope(),
            $asked->isDeep(),
            $asked->owner(),
            $this->endOf($now, $asked->seconds()),
            // **Written down here or nowhere** (RFC 4918 §6.4). The identity
            // of whoever is asking is a property of *this* request, and by the
            // time the lock is used again that request is over — so the
            // comparison the section's MUST asks for is only possible if the
            // lock carries it. What the client wrote about itself goes in
            // `DAV:owner` one line above and decides nothing.
            $this->whoIsAsking(),
        );

        $this->locks->set($lock);

        return $this->answer($lock, $room === null ? 200 : 201, $now)
            ->withHeader('Lock-Token', sprintf('<%s>', $lock->token()));
    }

    /**
     * Releases the lock the `Lock-Token` header names.
     *
     * **A body is refused before the token is read** (RFC 4918 §8.4). "Servers
     * MUST examine all requests for a body, even when a body was not expected.
     * In cases where a request body is present but would be ignored by a
     * server, the server MUST reject the request with 415 (Unsupported Media
     * Type)." `UNLOCK` is one of the methods §9 adds and §9.11 gives it no
     * body, so this MUST reaches it in so many words — and the `400` below is
     * this library's own reading of a header §9.11 asks for without naming a
     * code for its absence. Where one status is named by a MUST and the other
     * by nobody, the named one answers first. Nothing is leaked by it either:
     * the lock is still held, which is what
     * {@see \DavServices\Tests\Unit\Dav\Method\ABodyNobodyWouldReadTest} holds
     * as the measured case — refusing after the lock had gone would be the
     * worse half of the same fault.
     *
     * @throws UnsupportedMediaType If anything was sent as a body
     * @throws BadRequest If the request names no token
     * @throws Conflict If the token names no lock held at this path
     */
    public function unlock(Request $request): Response
    {
        if (!$request->body()->isEmpty()) {
            throw new UnsupportedMediaType('An UNLOCK takes no body, and this one would have been ignored.');
        }

        $token = $request->headers()->first('Lock-Token');

        if ($token === null) {
            throw new BadRequest('An UNLOCK says which lock it releases in a Lock-Token header.');
        }

        $path = $this->server->path($request);
        $wanted = trim($token, '<> ');

        foreach ($this->locks->locksOn($path, ($this->now)()) as $lock) {
            // The root, not merely something the lock holds: a deep lock is
            // released where it was taken, because that is the resource the
            // client was told it holds.
            if ($lock->token() === $wanted && $lock->root() === $path) {
                $this->refuseBreakingSomebodyElsesLock($lock, $path);

                $this->locks->remove($lock);

                return new Response(204);
            }
        }

        throw new Conflict(sprintf('No lock of "%s" is held here.', $wanted), '{DAV:}lock-token-matches-request-uri');
    }

    /**
     * **RFC 3744 §3.5 decides this one in so many words**, and it is the
     * sentence this library used to read the other way round.
     *
     * > The DAV:unlock privilege controls the use of the UNLOCK method by a
     * > principal other than the lock owner (the principal that created a lock
     * > can always perform an UNLOCK). … A lock owner can always remove a lock
     * > by issuing an UNLOCK with the correct lock token and authentication
     * > credentials. That is, even if a principal does not have DAV:unlock
     * > privilege, they can still remove locks they own. Principals other than
     * > the lock owner can remove a lock **only if** they have DAV:unlock
     * > privilege **and** they issue an UNLOCK with the correct lock token.
     *
     * **Both, not either.** `LockingUnderAclTest` recorded the opposite —
     * "this server only ever removes a lock whose token was submitted, so the
     * token is the proof and the privilege has nothing left to guard" — and
     * the measurement of 09.12.2026 is that sentence from the other side: a
     * second principal holding no privilege at all removed the first one's
     * lock with nothing but its token, and heard `204`. RFC 4918 §6.4's second
     * paragraph permits breaking a lock only as a privileged act, "for example,
     * the resource owner or an administrator", and names this same privilege
     * for it.
     *
     * So the question goes through the seam every other privilege question
     * here goes through, which is also what makes the refusal a `403` carrying
     * RFC 3744 §7.1.1's `DAV:need-privileges`: a client learns that it lacked
     * `DAV:unlock` rather than that something is or is not there.
     *
     * **The creator is asked nothing**, because §3.5 says it may always
     * remove its own lock — asking would refuse exactly the principal the
     * sentence exempts. And a lock that names no creator is removed by
     * whoever holds its token, for the reason {@see LockInfo::createdBy()}
     * gives.
     *
     * @throws IHttpFailure Whatever the access control layer refuses breaking
     *                      somebody else's lock with
     */
    private function refuseBreakingSomebodyElsesLock(LockInfo $lock, string $path): void
    {
        $creator = $lock->createdBy();

        if ($creator === null || $creator === $this->whoIsAsking()) {
            return;
        }

        $refusal = $this->server->events()->emit(new PrivilegeNeeded($path, '{DAV:}unlock'))->refusal();

        if ($refusal !== null) {
            throw $refusal;
        }
    }

    /**
     * RFC 4918 §18.2: a server that takes write locks is of compliance class
     * 2, and `OPTIONS` is where a client finds that out.
     */
    public function announce(OptionsRequested $event): void
    {
        $event->addCompliance('2');
    }

    /**
     * Answers the two properties RFC 4918 §15.8 and §15.10 ask of a locking
     * server: what holds this resource, and what kinds of lock may be asked
     * for at all.
     */
    public function describe(PropertiesRequested $event): void
    {
        $result = $event->result();

        if ($result->wants(self::LOCK_DISCOVERY)) {
            $result->set(self::LOCK_DISCOVERY, $this->discoveryOf($result->path()));
        }

        if ($result->wants(self::SUPPORTED_LOCK)) {
            $result->set(self::SUPPORTED_LOCK, self::supported());
        }
    }

    /**
     * The three seams that carry one path: content being written, something
     * being bound at a path, something being removed from one.
     *
     * @throws Locked If something holds it that this request did not name
     */
    public function refuseAWriteToAHeldPath(BeforeWriteContent|BeforeBind|BeforeUnbind $event): void
    {
        $this->refuseUnlessFree($event->path());
    }

    /**
     * A `MOVE` changes both ends, so both are asked about. The source goes
     * away and the destination is replaced, and each takes what is inside it
     * along — which is why neither question stops at the path itself.
     *
     * @throws Locked If either end is held by a lock this request did not name
     */
    public function refuseAMoveThatIsHeld(BeforeMove $event): void
    {
        $this->refuseUnlessFree($event->from());
        $this->refuseUnlessFree($event->to());
    }

    /**
     * RFC 4918 §7.5: a write lock holds the dead properties as well as the
     * content, and `PROPPATCH` passes through none of the seams above — its
     * own is the one where it asks who will write what.
     *
     * @throws Locked If something holds it that this request did not name
     */
    public function refuseAPropertyChangeOnAHeldPath(PropertiesChanging $event): void
    {
        $this->refuseUnlessFree($event->result()->path());
    }

    /**
     * **RFC 3744 §7.5: a lock holds the access control list as well.**
     *
     * > A lock on a resource ensures that only the lock owner can modify ACEs
     * > that are not inherited and not protected (these are the only ACEs that
     * > a client can modify with an ACL request).
     *
     * An `ACL` request passes through none of the seams above — it writes
     * neither content nor properties and binds nothing — so
     * {@see AccessControlChanging} is the one it raises, and this is what
     * hears it.
     *
     * 📌 **Only what holds the path, not what is held below it**, which is
     * where this parts company with every write seam above. §8.1 says an
     * `ACL` invocation "modifies all non-inherited and non-protected ACEs in
     * a resource's access control list" — one resource, the one the
     * Request-URI names — so a lock on a member is not in the way. The
     * section's second sentence settles the one case that looks like it
     * might be: a list written on a collection reaches its members through
     * the entries they inherit, and "A lock does not protect inherited or
     * protected ACEs, since a client cannot modify them with an ACL request
     * on that resource."
     *
     * @throws Locked If something holds it that this request did not name
     */
    public function refuseAnAclRequestOnAHeldPath(AccessControlChanging $event): void
    {
        $this->refuseUnlessSubmitted($this->locks->locksOn($event->path(), ($this->now)()));
    }

    /**
     * **RFC 4918 §9.6: a lock does not outlive the resource it was taken on.**
     *
     * > A server processing a successful DELETE request: MUST destroy locks
     * > rooted on the deleted resource[, ] MUST remove the mapping from the
     * > Request-URI to any resource.
     *
     * The second of those was always done here and the first never, and §6.1's
     * eighth statement — which is where the memo gathers "normative statements
     * that cover any method" — says why the pair is one thing: "If a request
     * causes the lock-root of any lock to become an unmapped URL, then the lock
     * MUST also be deleted by that request."
     *
     * This seam carries one path and is raised for each node a `DELETE`
     * actually removed, deepest first, so a member that would not go keeps its
     * lock exactly as §9.6.1 keeps its ancestors.
     */
    public function destroyWhatHeldWhatHasGone(AfterUnbind $event): void
    {
        $this->destroyEveryLockRootedIn($event->path());
    }

    /**
     * The same rule where a transfer is what unmapped the URL.
     *
     * **The source of a `MOVE`**, because §6.1's eighth statement is about any
     * request that unmaps a lock-root and a `MOVE` unmaps its source. The lock
     * does not travel: §9.9.1's SHOULD moves live properties "not necessarily
     * with the same values", while the statement above is a MUST that the lock
     * "MUST also be deleted by that request" — so a client that moves what it
     * holds takes the lock again at the new name.
     *
     * **And the destination either transfer deleted to make room.** §9.9.3
     * leaves a `MOVE` no choice: "If a resource exists at the destination and
     * the Overwrite header is 'T', then prior to performing the move, the
     * server MUST perform a DELETE with 'Depth: infinity' on the destination
     * resource" — which is §9.6's case, reached through that sentence rather
     * than past it. §9.8.4 gives a `COPY` the choice, "the server could delete
     * the target resource before doing the copy, or could do an in-place
     * overwrite to preserve live properties", and
     * {@see \DavServices\Dav\Method\Transfer::makeRoom()} takes the first of
     * the two. What this server has deleted is a deleted resource, and §6.1(1)
     * puts a lock on a resource rather than on a URL.
     *
     * **A transfer that overwrote nothing destroys nothing**, and needs no
     * flag saying so: a lock-root is always mapped (§6.1(2)), so a destination
     * that held nothing had no lock rooted in it to find.
     */
    public function destroyWhatHeldWhatATransferReplaced(AfterCopy|AfterMove $event): void
    {
        if ($event instanceof AfterMove) {
            $this->destroyEveryLockRootedIn($event->from());
        }

        $this->destroyEveryLockRootedIn($event->to());
    }

    /**
     * Every lock whose root is this path or lies below it.
     *
     * **The root, and not merely what a lock holds.** `locksOn()` answers with
     * the deep locks taken above the path as well, and those are not touched:
     * §6.1's eighth statement asks whether the *lock-root* has become
     * unmapped, and the root of a deep lock on a collection is that
     * collection, which is still there. §6.1(4) says what does change —  "If a
     * member resource stops being a member of the collection, then the resource
     * MUST no longer be indirectly locked by L" — and that needs no store
     * written to: the lock covers paths below its root, and the path has gone.
     *
     * **Both questions, as on the way in.** An unmapped collection leaves
     * nothing below it mapped either, so a lock rooted in the subtree is a lock
     * on something that has gone. {@see self::refuseUnlessFree()} pays the same
     * price for the same reason, and `Tree::move()` is why it cannot be left to
     * the walk: a transfer names each end once, where a `DELETE` raises a seam
     * for every member.
     */
    private function destroyEveryLockRootedIn(string $path): void
    {
        $now = ($this->now)();

        foreach ($this->locks->locksOn($path, $now) as $lock) {
            if ($lock->root() === $path) {
                $this->locks->remove($lock);
            }
        }

        foreach ($this->locks->locksBelow($path, $now) as $lock) {
            $this->locks->remove($lock);
        }
    }

    /**
     * R-LOCK-04: a write to a held resource by somebody who submitted no
     * token for it is `423`.
     *
     * **The request submitted it, not the client**, because without
     * authentication there is nobody to ask who the client is. RFC 4918 §7.5
     * is honest about that: submitting the token is what a server can check,
     * and a token nobody else knows is what keeps it worth checking — which
     * is why {@see LockToken} draws it from `random_bytes()`.
     *
     * @throws Locked If something holds it that this request did not name
     */
    private function refuseUnlessFree(string $path): void
    {
        $now = ($this->now)();

        // **Both questions, every time.** What holds the path itself, and
        // what is held inside it — because a write at a path takes what is
        // below it with it: a `MOVE` carries a whole collection away, and an
        // overwrite deletes what was there first (RFC 4918 §9.8.4). Asking
        // only about the path would let a `COPY` wipe out a resource somebody
        // was told was held. For a file the second question costs a query and
        // finds nothing, which is a cheaper price than the rule it keeps.
        $this->refuseUnlessSubmitted([
            ...$this->locks->locksOn($path, $now),
            ...$this->locks->locksBelow($path, $now),
        ]);
    }

    /**
     * The same refusal for a caller that has asked its own question about
     * which locks are in the way.
     *
     * @param list<LockInfo> $held
     *
     * @throws Locked If one of them was not named by this request
     */
    private function refuseUnlessSubmitted(array $held): void
    {
        $submitted = self::tokensIn($this->request?->headers()->first('If'));

        foreach ($held as $lock) {
            if (!in_array($lock->token(), $submitted, true)) {
                throw new Locked(
                    sprintf('"%s" is held, and this request submitted no token for it.', $lock->root()),
                    '{DAV:}lock-token-submitted',
                );
            }

            $this->refuseUnlessTakenByWhoeverIsAsking($lock);
        }
    }

    /**
     * **RFC 4918 §6.4: the token is not the proof.**
     *
     * > The creator of a lock has special privileges to use the lock to modify
     * > the resource. When a locked resource is modified, a server MUST check
     * > that the authenticated principal matches the lock creator (in addition
     * > to checking for valid lock token submission).
     *
     * "In addition to" is why this stands beside the token check rather than
     * instead of it, and the section's last paragraph says what a server that
     * only checked the token would be relying on: "Write access and other
     * privileges MUST be enforced through normal privilege or authentication
     * mechanisms, **not based on the possible obscurity of lock token
     * values**". Measured on 09.12.2026 before this guard, with two principals
     * both holding `DAV:all`: a `PUT` carrying the other one's token answered
     * `204` and wrote the file.
     *
     * **A lock that names no creator is used by whoever holds its token**,
     * which is the same rule rather than an exception to it — see
     * {@see LockInfo::createdBy()} for why a server that guessed would be
     * refusing its own clients.
     *
     * **The refusal names no precondition.** RFC 4918 §16 defines
     * `DAV:lock-token-submitted` for a request where "a lock token should have
     * been submitted", and this one submitted one: naming it would tell the
     * client to do the thing it had just done. Nor is this a `403` — RFC 3744
     * §3 ties that code to privileges, "Ability to perform a given method on a
     * resource MUST be controlled by one or more privileges", and §3's list
     * has none for being a lock's creator, so a `403` would send a client
     * looking for a grant that cannot be given. What is true is that the
     * resource is locked against this principal, which is what `423` says.
     *
     * @throws Locked If somebody else took the lock whose token was submitted
     */
    private function refuseUnlessTakenByWhoeverIsAsking(LockInfo $lock): void
    {
        $creator = $lock->createdBy();

        if ($creator === null || $creator === $this->whoIsAsking()) {
            return;
        }

        throw new Locked(sprintf('"%s" is held by somebody else, and a lock is not transferable.', $lock->root()));
    }

    /**
     * Whoever the server says is asking, or null where it says nobody.
     *
     * The same question `Plugin\Acl` asks, through the same event, so that the
     * identity a lock is compared against is the identity every other check
     * uses — {@see \DavServices\Dav\Event\CurrentPrincipalRequested} says why
     * there is one question and one place to answer it.
     */
    private function whoIsAsking(): ?string
    {
        if ($this->request === null) {
            return null;
        }

        return $this->server->events()->emit(new CurrentPrincipalRequested($this->request))->principal();
    }

    /**
     * RFC 4918 §9.10.2: the lock named in the `If` header, held until later.
     *
     * @throws IHttpFailure If whoever is asking may not write this path
     * @throws PreconditionFailed If no lock held here is named
     */
    private function refreshed(string $path, Request $request, DateTimeImmutable $now): LockInfo
    {
        $tokens = self::tokensIn($request->headers()->first('If'));

        foreach ($this->locks->locksOn($path, $now) as $held) {
            if (in_array($held->token(), $tokens, true)) {
                // **A refresh is using the lock, and §6.4's first sentence is
                // about using it**: "The creator of a lock has special
                // privileges to use the lock to modify the resource."
                // §9.10.2 says who may refresh one nothing at all, so the
                // sentence that does speak to it decides, rather than a second
                // rule invented for the same lock. Measured on 09.12.2026
                // before this guard: a second principal refreshed the first
                // one's lock and heard `200` — which would have let it hold a
                // resource locked for as long as it liked against the very
                // principal that took the lock.
                $this->refuseUnlessTakenByWhoeverIsAsking($held);

                // **RFC 9110 §13.2.1 for a refresh as well**, after this
                // method's own checks — the token §9.10.2 asks for and
                // the creator §6.4 keeps the lock to — and just before it
                // acts. §9.10.2 names exactly one header a refresh is to
                // disregard, "A server MUST ignore the Depth header on a
                // LOCK refresh", and none of the four is it.
                HttpConditions::answerWhereTheyDecide($request, $this->whatIsThere($path));

                $refreshed = $held->until($this->endOf($now, LockRequest::secondsAsked($request->headers())));

                $this->locks->set($refreshed);

                return $refreshed;
            }
        }

        // **RFC 4918 §8.1 before §9.10.2's `412`**, and §8.5 for the same case
        // in so many words: "The server MUST do authorization checks before
        // checking any HTTP conditional header." The `If` header is one, and
        // this is the one place where this library evaluates it inside a
        // plugin rather than at the server (#192).
        //
        // **The pair was the leak.** `Plugin\Acl::guardTakingALock()` asks for
        // `DAV:write-content` only where the path exists — right for a lock
        // being taken, since one on an unmapped URL creates a resource (§7.3)
        // and the bind seam asks about that instead. A refresh creates
        // nothing and so reaches no seam, so a path holding nothing was asked
        // nothing at all and heard `412`, against `403` for a path holding
        // something it may not write.
        //
        // The same privilege the existing path is asked for (RFC 3744 §3.4),
        // because anything else re-opens the pair from the other side: asked
        // about `DAV:bind` instead, a client holding that and not
        // `DAV:write-content` would hear `412` here and `403` there. And
        // asked only where no lock was found, because a refresh that
        // succeeds is on a path that holds something, which
        // `guardTakingALock()` has asked about already.
        $refusal = $this->server->events()->emit(
            new PrivilegeNeeded($path, '{DAV:}write-content'),
        )->refusal();

        // **The refusal says which precondition failed** (RFC 4918
        // §9.10.6, which names this element for the `412` of a refresh and
        // no other), and the whole argument for the element and for its
        // status is where the same case is usually answered:
        // {@see \DavServices\Dav\Precondition\RequestConditions}. This
        // route is the one left over, where the `If` header holds for the
        // resource it tagged and names no lock of this path.
        throw $refusal ?? new PreconditionFailed(
            'A refresh names the lock it refreshes, and no lock of that name is held here.',
            '{DAV:}lock-token-matches-request-uri',
        );
    }

    /**
     * RFC 4918 §9.10.4: a `LOCK` on a path that holds nothing creates an
     * empty resource, which is how a client reserves a name before it
     * uploads to it.
     *
     * **This is the half that asks whether it may**, and finds the
     * collection the name would go in; {@see self::bindAnEmptyResource()}
     * is the half that writes. They are two because the conditions of RFC
     * 9110 §13.2.1 are weighed between them, and because a `LOCK` refused
     * for a conflicting lock then leaves no empty resource behind: §9.10.4
     * puts its MUST behind "A successful LOCK method", and §7.3 behind "A
     * successful lock request to an unmapped URL".
     *
     * @throws Conflict If the collection it would go in is not there
     *
     * @return ICollection|null The collection the name would go in, or null
     *                          where something is bound at the path already
     */
    private function roomWhereNothingIsYet(string $path): ?ICollection
    {
        if ($this->server->tree()->exists($path)) {
            return null;
        }

        [$parentPath] = Path::split($path);

        // **RFC 4918 §8.1 before §9.10.6.** Asking the tree for the collection
        // first answered `409` for a client that may not bind here at all, and
        // said in doing so that the collection is missing: §8.1's own pair, in
        // the plugin that reserves a name rather than in a method.
        //
        // Nothing is displaced. §9.10.6 only *lists* the `409`, and the one
        // MUST in that entry — "The server MUST NOT create those intermediate
        // collections automatically" — is untouched, because no ancestor is
        // created here either way. §9.10.4 and §7.3 both put their MUST behind
        // a successful LOCK — "A successful LOCK method" in the one, "A
        // successful lock request to an unmapped URL" in the other — and a
        // request refused for want of `DAV:bind` (RFC 3744 §3.9) is not that:
        // the reading #194 gave §9.7.1's "would result in the creation of a
        // resource".
        $this->server->events()->emit(new BeforeBind($path));

        return $this->server->tree()->collectionAt($parentPath);
    }

    /**
     * The empty resource §9.10.4 asks for, written once every refusal
     * ahead of it has had its turn.
     */
    private function bindAnEmptyResource(string $path, ICollection $parent): void
    {
        [$parentPath, $name] = Path::split($path);

        $parent->createFile($name);

        $this->server->tree()->forget($parentPath);
        $this->server->events()->emit(new AfterCreateFile($path));
        $this->server->events()->emit(new AfterBind($path));
    }

    /** What is bound at a path, or null where nothing is. */
    private function whatIsThere(string $path): ?INode
    {
        return $this->server->tree()->exists($path) ? $this->server->tree()->node($path) : null;
    }

    /**
     * **Two locks conflict when at least one of them is exclusive** (RFC 4918
     * §6.1), and a deep lock has to clear what lies below it as well.
     *
     * @throws Locked If one of them stands in the way
     */
    private function refuseWhereItWouldConflict(string $path, LockScope $scope, bool $deep, DateTimeImmutable $now): void
    {
        $held = $this->locks->locksOn($path, $now);

        if ($deep) {
            $held = [...$held, ...$this->locks->locksBelow($path, $now)];
        }

        foreach ($held as $lock) {
            if ($scope === LockScope::Exclusive || $lock->scope() === LockScope::Exclusive) {
                throw new Locked(
                    sprintf('"%s" is held already.', $lock->root()),
                    '{DAV:}no-conflicting-lock',
                );
            }
        }
    }

    /**
     * When the lock ends: R-LOCK-03's maximum, or what the client asked for
     * where that is less. A client that named nothing gets the maximum.
     *
     * Counted in seconds rather than said in words, because a moment worked
     * out by parsing a sentence is a moment that can fail to be one.
     */
    private function endOf(DateTimeImmutable $now, ?int $asked): DateTimeImmutable
    {
        $seconds = $asked === null ? $this->maximumSeconds : min($asked, $this->maximumSeconds);

        return $now->setTimestamp($now->getTimestamp() + $seconds);
    }

    private function answer(LockInfo $lock, int $status, DateTimeImmutable $now): Response
    {
        $body = LockDiscovery::asProperty([$lock], $this->server->href(...), $now);

        return (new Response($status, body: $this->server->writer()->write($body)))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }

    private function discoveryOf(string $path): Element
    {
        $now = ($this->now)();

        return LockDiscovery::element($this->locks->locksOn($path, $now), $this->server->href(...), $now);
    }

    /**
     * RFC 4918 §15.10: the kinds of lock that may be asked for, which are the
     * two this server takes.
     */
    private static function supported(): Element
    {
        $supported = new Element(self::SUPPORTED_LOCK);

        foreach (['{DAV:}exclusive', '{DAV:}shared'] as $scope) {
            $entry = new Element('{DAV:}lockentry');

            $entry->append(self::holding('{DAV:}lockscope', $scope));
            $entry->append(self::holding('{DAV:}locktype', '{DAV:}write'));
            $supported->append($entry);
        }

        return $supported;
    }

    private static function holding(string $name, string $child): Element
    {
        $element = new Element($name);

        $element->append(new Element($child));

        return $element;
    }

    /**
     * The state tokens of an `If` header, of which a refresh needs one.
     *
     * Whether the conditions of that header *hold* is R-LOCK-04's question,
     * and this is not it: a refresh asks only which lock is meant.
     *
     * @return list<string>
     */
    private static function tokensIn(?string $header): array
    {
        if ($header === null) {
            return [];
        }

        $tokens = [];

        foreach (IfHeader::parse($header)->lists() as $list) {
            foreach ($list->conditions() as $condition) {
                $token = $condition->stateToken();

                if ($token !== null) {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }
}
