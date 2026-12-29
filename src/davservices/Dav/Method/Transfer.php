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

namespace DavServices\Dav\Method;

use DavServices\Dav\Event\AfterBind;
use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\Precondition\HttpConditions;
use DavServices\Dav\Server;
use DavServices\Event\IEvent;
use DavServices\Exception\BadGateway;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\NotFound;
use DavServices\Exception\PreconditionFailed;
use DavServices\Exception\UnsupportedMediaType;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\Path;
use DavServices\Xml\MultiStatus;

/**
 * What `COPY` and `MOVE` have in common, which is nearly all of it.
 *
 * Both are about **two** paths, and most of what can go wrong is about the
 * second one: it may be on another server, may already hold something the
 * client does not want replaced, may lie inside what is being carried over.
 * Each of those is a different answer, and getting them right once is worth
 * more than getting them right twice.
 *
 * Three of the answers are worth reading closely.
 *
 * **A destination this server does not serve is a `502`**, whether it names
 * another host or a path outside what this server is mounted at (RFC 4918
 * §9.8.5). It is not a `403`: nothing about it is a matter of permission, and
 * a client told so would go looking for a way to ask nicely.
 *
 * **A destination inside the source is a `403`.** A client that asks to copy
 * `/calendars` into `/calendars/backup` is asking for a copy that contains
 * itself, and a server that starts on one does not stop until something runs
 * out.
 *
 * **What is already there goes first** (§9.8.4). `Overwrite: T` is the
 * default, and the destination is removed as though by a `DELETE` before
 * anything is written. That is the specification's own order, and it is worth
 * knowing that a copy which fails after it has left the client with neither
 * the old resource nor a new one.
 */
abstract class Transfer
{
    /**
     * What this method needs at a destination that is already there, beyond
     * the `bind` and `unbind` every carry needs at the collection.
     *
     * **RFC 3744's Appendix B is marked "(Normative)" in its own title**, and
     * its table gives the two methods different answers. A `COPY` onto a
     * resource that exists needs "`<D:read>`, `<D:write-content>` and
     * `<D:write-properties>` on target resource"; a `MOVE` onto one needs
     * what a `MOVE` onto nothing needs — "`<D:unbind>` on source collection
     * and `<D:bind>` on target collection" — and nothing but one more
     * `unbind`. 📌 **The asymmetry is the appendix's own** and is kept as
     * written: at a contradiction the memo decides, including against what
     * would read more evenly.
     *
     * 📌 **`read` is not here**, because the appendix's trailing phrase "on
     * target resource" governs the two writing privileges. §3.1 says what
     * `read` governs — "methods that return information about the state of
     * the resource" — and the resource a `COPY` returns information about is
     * its request-URI, which is where {@see \DavServices\Plugin\Acl} has
     * always asked it.
     *
     * 📌 **Asking more than the row is allowed; asking less is not.** The
     * appendix's own preamble: "having all of the indicated privileges does
     * not mean that access will be granted", and "a particular
     * implementation may use a sub-privilege aggregated under the indicated
     * privilege to control access". So the `bind` and `unbind` this server
     * asks for stay. 📌 **Appendix B's row reads an overwrite as a write
     * in place, and this server does not do one.** RFC 4918 §9.8.4 leaves the
     * choice open — "the server could delete the target resource before doing
     * the copy, or could do an in-place overwrite to preserve live
     * properties" — and {@see self::makeRoom()} takes the first, which the
     * appendix pairs with `unbind` on the collection and `bind` for what
     * replaces it. So both pairs are asked, which is the union of the two
     * readings rather than a choice between them.
     *
     * @var list<string>
     */
    protected const ALSO_AT_A_DESTINATION_THAT_EXISTS = [];

    public function __construct(protected readonly Server $server)
    {
    }

    /**
     * Carries the resource over, and says what became of it.
     *
     * @throws NotFound If there is nothing at the source path
     * @throws BadRequest If the `Destination`, `Overwrite` or `Depth` is not
     *                    one this protocol has
     * @throws BadGateway If the destination is not served here
     * @throws Forbidden If the destination lies inside the source
     * @throws PreconditionFailed If something is there and may not be replaced
     * @throws UnsupportedMediaType If anything was sent as a body
     * @throws IHttpFailure Whatever the source itself was refused with
     */
    public function __invoke(Request $request): Response
    {
        $this->refuseABodyThisMethodWouldIgnore($request);

        $from = $this->server->path($request);

        // Asked for before every header, so that a request naming nothing is
        // answered with a `404` rather than with a complaint about one.
        try {
            $source = $this->server->tree()->node($from);
        } catch (NotFound $nothingThere) {
            // **RFC 4918 §8.1 before HTTP's `404`.** "Servers MUST
            // return authorization errors in preference to other
            // errors. This avoids leaking information about protected
            // resources." **Nothing asks for that `404`**: the status
            // codes of this method list none, and RFC 9110 §15.5.5
            // words the general case so as to permit the opposite
            // outright — a `404` "indicates that the origin server did
            // not find a current representation for the target resource
            // **or is not willing to disclose that one exists**". So
            // there is no sentence to weigh §8.1 against, not even a
            // MAY.
            //
            // **The pair was the leak.** The same anonymous request
            // against a path that holds nothing answered `404` and
            // against one it may not touch `403`, so comparing the two
            // said whether anything is there. Asked only here, where
            // the path holds nothing: everywhere else the seam below
            // asks, and asking twice would be two answers to one
            // question.
            //
            // Which question that is differs between the two methods, so each
            // answers it for itself — {@see self::refusalForASourceThatIsNotThere()}.
            throw $this->refusalForASourceThatIsNotThere($from) ?? $nothingThere;
        }

        $to = $this->destination($request);

        $this->refuseAnImpossibleDestination($from, $to);

        $this->refuseADepthThisMethodDoesNotTake($request);

        // Read before it is needed, because a header this server cannot make
        // sense of is a client error whether or not anything is in the way.
        // Answering `201` to a request that was not understood is the one
        // thing worse than refusing it.
        $mayOverwrite = self::mayOverwrite($request);
        $wasThereAlready = $this->server->tree()->exists($to);

        // **RFC 4918 §10.6 settles its own order**, in the paragraph that asks
        // for the `412`: "If a COPY or MOVE is not performed due to the value
        // of the Overwrite header, the method MUST fail with a 412
        // (Precondition Failed) status code. **The server MUST do
        // authorization checks before checking this or any conditional
        // header.**" It counts `Overwrite` among the conditional headers,
        // which is §8.5's sentence about the `If` header a second time.
        //
        // **And the pair was the leak** §8.1 names: a client that may not
        // write here heard `412` where the destination was taken and `403`
        // where it was free, so the two together said what is there.
        //
        // Everything above this point is refused out of the request alone —
        // a destination this server does not serve, one that lies inside the
        // source, a `Depth` or an `Overwrite` this protocol does not have.
        // None of those can leak what §8.1's own reason names, "information
        // about protected resources", because none of them reads the tree;
        // and the seams could not be reached without the destination the
        // first of them works out.
        $this->server->events()->emit($this->before($from, $to));
        $this->server->events()->emit(new BeforeBind($to));

        // **And what RFC 3744's normative Appendix B asks of this method at a
        // destination that is already there**, which for a `COPY` is more
        // than the `bind` above — see
        // {@see self::ALSO_AT_A_DESTINATION_THAT_EXISTS} for which, and why a
        // `MOVE` is asked nothing more.
        //
        // Asked as {@see PrivilegeNeeded} rather than at the write seam, for
        // the reason {@see Put} gives at its own: the seam is where content
        // is written, and a listener there validates a body or delivers a
        // scheduling message. Nothing is written here, so nothing is told
        // that it will be.
        //
        // 📌 **Before the conditional headers below**, which is where §8.1
        // and §10.6 put every authorisation check — and so before the two
        // `412`s, whichever of them would have answered.
        if ($wasThereAlready) {
            $this->mustBeAllowedTo(static::ALSO_AT_A_DESTINATION_THAT_EXISTS, $to);
        }

        // **The conditional headers of HTTP ask about the source**, and RFC
        // 4918 §10.6 is the sentence that says which resource that is: "While
        // the Overwrite header appears to duplicate the functionality of using
        // an "If-Match: *" header (see [RFC2616]), If-Match applies only to
        // the Request-URI, and not to the Destination of a COPY or MOVE."
        //
        // Both of them are weighed behind the two seams above, which is the
        // order §10.6 sets for its own `412` and §8.5 for every other
        // conditional header — so nothing is passed here for §8.5's sake. The
        // two `412`s stand in no order to each other, and none is given: they
        // carry the same status and no body, so a client cannot tell which of
        // them answered.
        HttpConditions::answerWhereTheyDecide($request, $source);

        if ($wasThereAlready && !$mayOverwrite) {
            throw new PreconditionFailed('Something is there already, and this request said not to replace it.');
        }

        if ($wasThereAlready) {
            $this->makeRoom($to);
        }

        $failures = $this->carryOut($request, $from, $to);

        if ($failures === []) {
            $this->server->events()->emit($this->after($from, $to));
            $this->server->events()->emit(new AfterBind($to));
        }

        return $this->answer($from, $wasThereAlready, $failures);
    }

    /**
     * Refuses a `Depth` this method does not have.
     *
     * Asked before anything is removed: what is at the destination goes first,
     * and a request that was never going to work would have taken it with it.
     *
     * @throws BadRequest If the `Depth` is not one this method has
     */
    abstract protected function refuseADepthThisMethodDoesNotTake(Request $request): void;

    /**
     * Whatever the access control layer refuses this method's use of a source
     * that is not there with, or null where nothing refuses it.
     *
     * **Only asked where the source holds nothing**, because that is the one
     * case the seams cannot answer: they are given the node. What each method
     * needs there is different — a `MOVE` takes the resource out of the
     * collection it is in, a `COPY` only reads it — and a base class that
     * guessed for both would be guessing about privileges.
     */
    abstract protected function refusalForASourceThatIsNotThere(string $from): ?IHttpFailure;

    /**
     * Raised before anything is carried over; a listener refuses by throwing.
     */
    abstract protected function before(string $from, string $to): IEvent;

    /**
     * Raised once it has been carried over whole.
     */
    abstract protected function after(string $from, string $to): IEvent;

    /**
     * Does the carrying.
     *
     * @return array<string, IHttpFailure> What would not go, by source path
     */
    abstract protected function carryOut(Request $request, string $from, string $to): array;

    /**
     * The `Depth` of the request, in the one spelling the rest may compare
     * against.
     *
     * RFC 5234 §2.3: what a grammar spells out in letters is matched without
     * regard to case. A missing header is `infinity` for both methods (RFC
     * 4918 §9.8.3 and §9.9.2).
     */
    protected static function depthOf(Request $request): string
    {
        return strtolower($request->headers()->first('Depth') ?? 'infinity');
    }

    /**
     * Refuses a body neither of these methods defines.
     *
     * **RFC 4918 §8.4 asks for the examination and names the status.** "Some
     * of these new methods do not define bodies. Servers MUST examine all
     * requests for a body, even when a body was not expected. In cases where a
     * request body is present but would be ignored by a server, the server
     * MUST reject the request with 415 (Unsupported Media Type). This informs
     * the client (which may have been attempting to use an extension) that the
     * body could not be processed as the client intended." §9.8 and §9.9 give
     * `COPY` and `MOVE` no body, so a body sent to either would be ignored —
     * and until 09.12.2026 it was, in silence: a `COPY` carrying an extension
     * nobody here reads answered `201` and made the plain copy.
     *
     * **Asked before the source is looked up**, which is the one place this
     * method's own order gives way. Where the source holds nothing the two
     * answers cannot both be given, and only one of them is asked for by
     * anything: this section's `415` is a MUST, while the `404` is permitted by
     * nothing — §9.8.5 and §9.9.4 do not list it, and RFC 9110 §15.5.5 leaves
     * the server free to withhold it. A request carrying a body that is
     * answered `404` has not been "reject[ed] … with 415".
     *
     * **And it leaks nothing**, which is what keeps §8.1 content: the answer is
     * worked out from the request alone, so every client hears it alike. The
     * §8.1 row of `docs/rfc-compliance.md` states the reading this follows: "A
     * refusal worked out from the request alone is deliberately left in front
     * of the seams … none of them reads the tree, so none can leak what §8.1's
     * own reason names."
     *
     * @throws UnsupportedMediaType If anything was sent as a body
     */
    private function refuseABodyThisMethodWouldIgnore(Request $request): void
    {
        if ($request->body()->isEmpty()) {
            return;
        }

        throw new UnsupportedMediaType(
            sprintf('A %s takes no body, and this one would have been ignored.', $request->method()),
        );
    }

    /**
     * Where the request says the resource is to end up.
     *
     * @throws BadRequest If there is no `Destination`, or it cannot be read
     * @throws BadGateway If it names something this server does not serve
     */
    private function destination(Request $request): string
    {
        $destination = $request->headers()->first('Destination');

        if ($destination === null) {
            throw new BadRequest(sprintf('A %s needs a Destination.', $request->method()));
        }

        try {
            return $this->server->pathOfUrl($destination, $request);
        } catch (NotFound $elsewhere) {
            // Another host, or this one but not this server's tree: either
            // way somebody else lives there and this cannot write into it.
            throw new BadGateway('That destination is not served here.', null, $elsewhere);
        }
    }

    /**
     * RFC 4918 §9.8.4: `T` is the default, and `F` is a client saying it does
     * not know what is there and would rather be told.
     *
     * @throws BadRequest If the header says something else
     */
    private static function mayOverwrite(Request $request): bool
    {
        $overwrite = strtoupper($request->headers()->first('Overwrite') ?? 'T');

        if ($overwrite !== 'T' && $overwrite !== 'F') {
            throw new BadRequest('An Overwrite is T or F.');
        }

        return $overwrite === 'T';
    }

    /**
     * @throws Forbidden If the destination is the root, or lies inside the
     *                   source
     */
    private function refuseAnImpossibleDestination(string $from, string $to): void
    {
        // The root is a member of no collection, so nothing can be put in its
        // place. Refused here rather than later, because what is at the
        // destination is removed before the copy is made — and a request that
        // was never going to work would have emptied the server first.
        if ($to === '') {
            throw new Forbidden('The root of this server is a member of nothing, and cannot be replaced.');
        }

        // Everything lies below the root, so a copy of it can only ever be a
        // copy of something into itself.
        if ($from === '' || $to === $from || str_starts_with($to, $from . '/')) {
            throw new Forbidden('A resource cannot be carried into itself.');
        }
    }

    /**
     * Every one of these privileges on that path, or the refusal for the
     * first one that is missing.
     *
     * **One finding is enough to refuse with**, and which of them is named is
     * no choice worth making: RFC 3744 §7.1.1's `DAV:need-privileges` carries
     * the privilege the asker lacked, and a client told about the first of
     * two will ask again and be told about the second.
     *
     * @param list<string> $privileges
     *
     * @throws IHttpFailure If the asker holds any one of them not at all
     */
    private function mustBeAllowedTo(array $privileges, string $path): void
    {
        foreach ($privileges as $privilege) {
            $refusal = $this->server->events()->emit(new PrivilegeNeeded($path, $privilege))->refusal();

            if ($refusal !== null) {
                throw $refusal;
            }
        }
    }

    /**
     * What is at the destination is deleted before the transfer: RFC 4918
     * §9.9.3 requires it of a `MOVE`, and §9.8.4 offers it to a `COPY` as one
     * of two behaviours, of which this is the one taken here.
     *
     * @throws IHttpFailure If whoever is asking may not take it away, or it
     *                      will not go
     */
    private function makeRoom(string $to): void
    {
        // **The memo says `DELETE` for one of the two methods and leaves the
        // other its choice.** §9.9.3, of a `MOVE`: "If a resource exists at
        // the destination and the Overwrite header is 'T', then prior to
        // performing the move, the server MUST perform a DELETE with 'Depth:
        // infinity' on the destination resource" — and §9.9 says it again in
        // passing, "the destination resource will be deleted as a side-effect
        // of the MOVE operation, subject to the restrictions of the Overwrite
        // header". §9.8.4 hands a `COPY` no such sentence. There "the exact
        // behavior MAY depend on many factors", and the example it gives is
        // the choice itself: "when an ordinary resource is overwritten, the
        // server could delete the target resource before doing the copy, or
        // could do an in-place overwrite to preserve live properties". This
        // method takes the first of the two, one line below.
        //
        // **Which is why both ask for `DAV:unbind`.** A `DELETE` asks RFC 3744
        // §3.10's privilege of the collection the member is taken out of, so a
        // `MOVE` asking for less would not be performing the `DELETE` §9.9.3
        // requires of it, and a `COPY` asking for less would be doing what a
        // `DELETE` does without being one — having chosen, of the two
        // behaviours, the one that destroys what was there. Measured
        // anonymously on 09.12.2026, one resource and two ways to destroy it —
        // `DELETE /coll/taken.ics` answered `403`, and a `COPY` naming that
        // path in its `Destination` answered `204` (R-ACL-05).
        //
        // **The question and not the seam.** {@see
        // \DavServices\Dav\Event\BeforeUnbind} is where `Plugin\Acl` asks it,
        // and raising that here would promise more than this keeps: a
        // transfer names its destination once at each seam, never a member
        // below it, because {@see \DavServices\Dav\Tree::copy()} does the
        // walking — while a `DELETE` raises one for every member, deepest
        // first. It would also be half a seam, as `Plugin\Scheduling` listens
        // on it to remember the cancellations {@see
        // \DavServices\Dav\Event\AfterUnbind} is to send.
        //
        // **And what an overwrite means to RFC 6638 is answered where that
        // specification asks it**, which is the two tables of its §3.2.3.3 and
        // §3.2.3.4 rather than this method. Both say `None` for a transfer
        // from one calendar collection to another, however much this deletion
        // destroys at the destination, and only their note (1) reaches
        // §3.2.3.1 — where what was overwritten is that table's own first
        // column, read at the {@see \DavServices\Dav\Event\BeforeCopy} and
        // {@see \DavServices\Dav\Event\BeforeMove} seam precisely because
        // this deletion is about to take it away.
        //
        // **The lock question is asked at the bind seam and answered after the
        // fact.** An overwrite raises that seam, so a lock anywhere below the
        // destination answers `423` there unless its token was submitted; and
        // what this deletion leaves behind is settled where it has happened,
        // `Plugin\Locks` listening on {@see
        // \DavServices\Dav\Event\AfterCopy} and {@see
        // \DavServices\Dav\Event\AfterMove} to destroy every lock rooted in
        // the destination. That is RFC 4918 §9.6, reached through §9.9.3 for a
        // `MOVE` and through the choice above for a `COPY`.
        //
        // The destination is never the root — {@see
        // self::refuseAnImpossibleDestination()} has refused that already —
        // so there is always a collection above it to ask about.
        $refusal = $this->server->events()->emit(
            new PrivilegeNeeded(Path::split($to)[0], '{DAV:}unbind'),
        )->refusal();

        if ($refusal !== null) {
            throw $refusal;
        }

        // What the tree kept about it is forgotten by the copy that follows:
        // it forgets the collection the destination lies in, and everything
        // below that with it.
        $this->server->tree()->node($to)->delete();
    }

    /**
     * @param array<string, IHttpFailure> $failures
     *
     * @throws IHttpFailure Where the source itself was refused
     */
    private function answer(string $from, bool $wasThereAlready, array $failures): Response
    {
        if ($failures === []) {
            return new Response($wasThereAlready ? 204 : 201);
        }

        // A refusal of the resource the client named is a plain status: a
        // `207` is there to say something about a second resource.
        $refusalOfTheSource = $failures[$from] ?? null;

        if ($refusalOfTheSource !== null) {
            throw $refusalOfTheSource;
        }

        $report = new MultiStatus();

        foreach ($failures as $path => $refusal) {
            $report->addFailure($this->server->href($path), $refusal);
        }

        return (new Response(207, body: $this->server->writer()->write($report->toElement())))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }
}
