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

namespace DavServices\Tests\Unit\Dav\Method;

use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Post;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §8.1 against R-ACL-05.
 *
 * **The third of R-ACL-05's fail-closed debts, and it was written down
 * wrongly.** The debt said no privilege is asked for a `POST` anywhere. The
 * one `POST` body this library answers is guarded: RFC 6638 §6.2.4's
 * `CALDAV:schedule-send-freebusy` is asked in `Plugin\Scheduling::busyTime()`,
 * which is the privilege that memo names for it. What was unguarded is
 * {@see Post} itself, and what it gave away is not an operation but an
 * **answer**: measured anonymously on 09.12.2026, with access control on and
 * nothing granted to the asker —
 *
 * | `POST` with a body nobody answers | was |
 * |---|---|
 * | at `/work.ics`, which holds a file | `415` |
 * | at `/coll`, which holds a collection | `415` |
 * | at `/nowhere.ics`, which holds nothing | **`404`** |
 * | at `/work.ics` with `DAV:read` granted | `415` |
 * | at `/work.ics` with `DAV:all` granted | `415` |
 * | at `/work.ics` with no access control at all | `415` |
 *
 * Nothing was asked in any of those, and **the answer never changed with a
 * grant** — so the pair `404`/`415` is a namespace probe for a client holding
 * nothing: send a body this server does not answer, and the status says
 * whether the path holds something.
 *
 * ## The sentence that decides is RFC 3744 §3's, and not §8.1's
 *
 * §8.1 is where this library has collected its leaks, and here it is the
 * reason rather than the command:
 *
 * > Servers MUST return authorization errors in preference to other errors.
 * > This avoids leaking information about protected resources (e.g., a client
 * > that finds that a hidden resource exists by seeing a 423 Locked response
 * > to an anonymous request to the resource).
 *
 * **That MUST orders authorisation errors against other errors, and here
 * there is no authorisation error to prefer.** Which is what the matrix row
 * for §8.1 already said of this pair, and that reading stands: the row
 * marked the sentence met while recording the pair as outside it. The
 * parenthesis describes this case with a different status, so the change
 * serves §8.1's purpose — but the duty comes from the access control
 * memo.
 *
 * **RFC 3744 §3 is the duty**, in the same sentence that decided #202:
 *
 * > A principal with no privileges to a resource MUST be denied any HTTP
 * > access to that resource, unless the principal matches an ACE constructed
 * > using the DAV:all, DAV:authenticated, or DAV:unauthenticated
 * > pseudo-principals …
 *
 * A server that looks a resource up and reports back whether it is there has
 * given HTTP access to that resource. **And it did not have to.** A `415` is
 * a statement about the body — RFC 9110 §15.5.16 has it for content "in
 * a format not supported by this method on the target resource" — and a
 * `400` is one about a body nobody could read. Neither performs anything on
 * the resource, so neither needs the resource: the argument
 * {@see \DavServices\Dav\Method\Transfer} makes of RFC 4918 §10.6 for an
 * `Overwrite: F` that removes nothing. Where no privilege is needed and no
 * grant would help, the only way to deny access is not to look.
 *
 * ## What stays, and why it is not ordered away
 *
 * A body a handler answers still needs its target, so a principal holding
 * nothing still learns from a `404` that the path holds nothing — and from
 * `Plugin\Scheduling` whether what it holds is an Outbox, because §5's
 * `403` for a target that is none comes before §6.2.4's privilege. **That
 * order is the memo's own**: §6.2 ends "The privileges defined in this
 * section are ignored if applied to a resource other than a scheduling Outbox
 * collection", so off an Outbox there is no privilege to refuse with and a
 * grant could not have helped — the reading `Plugin\Scheduling` already
 * makes of §6.1's Inbox. RFC 6638 §5.1 lists both answers for this
 * method: "403 (Forbidden) - The client cannot submit a scheduling message to
 * the specified Request-URI" and "404 (Not Found) - The URL in the Request-URI
 * was not present". Closing that pair would mean requiring a privilege no memo
 * requires, which is R-ACL-06's question about hiding rather than this one.
 *
 * ## Why not a privilege for the method, which was my first design
 *
 * `{DAV:}read` on the target in `Plugin\Acl`'s central guard, beside `GET`
 * and `PROPFIND`, would have closed every mouth of this at once. RFC 6638
 * §6.2 forbids it:
 *
 * > These privileges determine which calendar users are allowed to send
 * > scheduling messages on behalf of the calendar user who "owns" the
 * > scheduling Outbox collection. This allows calendar users to choose other
 * > calendar users who can act on their behalf (e.g., assistants working on
 * > behalf of their boss).
 *
 * That assistant holds `CALDAV:schedule-send-freebusy` on their boss's
 * Outbox, and §6.2.4 says that privilege "controls **the use of the POST
 * method** to submit scheduling messages that specify the scheduling method
 * 'REQUEST' with a 'VFREEBUSY' calendar component". A server that also
 * demanded `DAV:read` there would make that sentence false and the delegation
 * §6.2 exists for impossible. RFC 3744 §3.1 does not help either: it has
 * `DAV:read` control "methods that return information about the state of the
 * resource", naming `GET`, `PROPFIND` and `OPTIONS`, and a `POST` that is
 * answered returns nothing of the sort. And RFC 3744 §7.1.1 makes the cost
 * plain — a `403` for insufficient privileges MUST name "what the lacking
 * privileges were", so a server that refuses a `POST` has to name a privilege
 * it really requires, which rules out asking for "any privilege at all" as
 * well.
 *
 * **So the question stays with whoever defines what the `POST` does**, where
 * RFC 9110 §9.3.3 puts it ("the resource's own specific semantics") and where
 * RFC 3744 §3 asks for it: "Authors of protocol extensions that define new
 * HTTP methods SHOULD specify which privileges … are required to perform the
 * method."
 *
 * ## What does not move
 *
 * A body a handler **does** answer still needs its target, and the handler
 * still does not run without one — `PostTest::testAPostAtNothingIsNeverHandled`
 * holds that and keeps holding it, because a handler that ran for a resource
 * nobody has would change something on nothing. The lookup moves behind the
 * dispatch, not away.
 */
#[CoversClass(Post::class)]
final class PostSaysNothingOfWhatIsThereTest extends TestCase
{
    private const SOMETHING = '{https://dav.services/test}something';

    private const CALENDAR = 'text/calendar';

    private const HERE = '/calendars/work';

    private const NOWHERE = '/calendars/missing';

    /**
     * **A body nobody answers is `415` wherever it was sent.** The status is
     * about the body, and RFC 9110 §15.5.16 has it for content "in a format
     * not supported by this method on the target resource" — which this
     * server can say without having looked.
     */
    public function testABodyNobodyAnswersSaysNothingOfTheTarget(): void
    {
        $here = $this->post(self::HERE, '<t:unanswered xmlns:t="https://dav.services/test"/>');
        $nowhere = $this->post(self::NOWHERE, '<t:unanswered xmlns:t="https://dav.services/test"/>');

        self::assertSame(415, $here->status());
        self::assertSame(415, $nowhere->status());
    }

    /**
     * **And a body nobody can read is `400` wherever it was sent.** Until
     * 09.12.2026 this pair was `400` against `404`, and the case that held it
     * argued that "being told the body was unreadable would send it looking in
     * the wrong place". §8.1's MUST is the other way round, and a client that
     * sent a body no server could read has that wrong with its request
     * wherever it sent it.
     */
    public function testABodyNobodyCanReadSaysNothingOfTheTarget(): void
    {
        $here = $this->post(self::HERE, 'this is no XML');
        $nowhere = $this->post(self::NOWHERE, 'this is no XML');

        self::assertSame(400, $here->status());
        self::assertSame(400, $nowhere->status());
    }

    /**
     * An empty body names nothing, and says nothing of where it was sent.
     */
    public function testAPostCarryingNoBodySaysNothingOfTheTarget(): void
    {
        $here = $this->post(self::HERE, '');
        $nowhere = $this->post(self::NOWHERE, '');

        self::assertSame(400, $here->status());
        self::assertSame(400, $nowhere->status());
    }

    /**
     * **The "not": a body this server answers still needs a target.** RFC 6638
     * §5.1 keeps that status for this method — "404 (Not Found) - The URL in
     * the Request-URI was not present" — and whoever holds a privilege in that
     * namespace is who hears it, which is §8.1 satisfied rather than dodged.
     */
    public function testABodyAHandlerAnswersStillNeedsATarget(): void
    {
        $ran = 0;
        $server = $this->serverThatCounts($ran);

        $here = $server->handle($this->request(self::HERE));
        $nowhere = $server->handle($this->request(self::NOWHERE));

        self::assertSame(207, $here->status());
        self::assertSame(404, $nowhere->status());
        self::assertSame(1, $ran);
    }

    /**
     * **The same for the other level of the dispatch.** A body claimed by the
     * media type the client stated needs its target too, and its handler does
     * not run without one — otherwise the free/busy request of RFC 6638 §5
     * would be answered for an Outbox nobody has.
     */
    public function testABodyClaimedByItsMediaTypeStillNeedsATarget(): void
    {
        $ran = 0;
        $server = $this->serverThatCounts($ran);

        $here = $server->handle($this->request(self::HERE, 'BEGIN:VCALENDAR', self::CALENDAR));
        $nowhere = $server->handle($this->request(self::NOWHERE, 'BEGIN:VCALENDAR', self::CALENDAR));

        self::assertSame(200, $here->status());
        self::assertSame(404, $nowhere->status());
        self::assertSame(1, $ran);
    }

    /**
     * **The leak, in the shape it was measured.** With access control on and
     * nothing granted, the two paths answer alike — and `Plugin\Acl` is asked
     * nothing, because there is nothing here to authorise.
     */
    public function testWithAccessControlOnTheProbeAnswersAlike(): void
    {
        $server = $this->guardedServer();

        $here = $server->handle($this->request(self::HERE, '<t:unanswered xmlns:t="https://dav.services/test"/>'));
        $nowhere = $server->handle(
            $this->request(self::NOWHERE, '<t:unanswered xmlns:t="https://dav.services/test"/>'),
        );

        self::assertSame($here->status(), $nowhere->status());
        self::assertSame(415, $here->status());
    }

    private function post(string $target, string $body): Response
    {
        $ran = 0;

        return $this->serverThatCounts($ran)->handle($this->request($target, $body));
    }

    private function serverThatCounts(int &$ran): Server
    {
        $server = new Server(new Tree($this->tree()));
        $post = new Post($server);

        $post->on(self::SOMETHING, static function () use (&$ran): Response {
            ++$ran;

            return new Response(207);
        });

        $post->forBodyOfType(self::CALENDAR, static function () use (&$ran): Response {
            ++$ran;

            return new Response(200);
        });

        $server->onMethod('POST', $post(...));

        return $server;
    }

    private function guardedServer(): Server
    {
        $ran = 0;
        $server = $this->serverThatCounts($ran);

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static function (CurrentPrincipalRequested $event): void {
                $event->answerWith('principals/alice');
            },
        );

        (new Acl($server, new ArrayPrivilegeResolver([])))->register(new Report($server));

        return $server;
    }

    private function tree(): MemoryCollection
    {
        $calendars = new MemoryCollection('calendars');

        $calendars->add((new MemoryCollection('work'))->add(new MemoryFile('one.ics', 'BEGIN:VCALENDAR')));

        return (new MemoryCollection(''))->add($calendars);
    }

    private function request(
        string $target,
        ?string $body = null,
        ?string $type = null,
    ): Request {
        return new Request(
            'POST',
            $target,
            headers: new Headers($type === null ? [] : ['Content-Type' => $type]),
            body: new Body($body ?? '<t:something xmlns:t="https://dav.services/test"/>'),
        );
    }
}
