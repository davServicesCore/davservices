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

namespace DavServices\Tests\Unit\Plugin;

use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Plugin\Locks;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Acl\RecordingAclWriter;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test list, derived from RFC 3744 §3.1, §7.2 and Appendix B, and from
 * RFC 4918 §10.1 and §18.2.
 *
 * **One question was left for anybody to ask.** {@see Acl::READING} holds the
 * methods that may not run unless the asker may read the target — `GET`,
 * `HEAD`, `PROPFIND`, `REPORT`, `COPY` — and `OPTIONS` was never among them,
 * so a stranger could ask any resource of this server what it supports. §3.1
 * does not leave that open:
 *
 * > Additionally, the read privilege MUST control the OPTIONS method.
 *
 * **And Appendix B, which is normative, says what controlling it comes to.**
 * Its table pairs `OPTIONS` with `<D:read>`, under a lead-in that reads "Note
 * that the privileges listed, if denied, MUST cause access to be denied" —
 * so the answer to whoever holds no `DAV:read` is a refusal, and §3 says
 * which: "Servers MUST report a 403 'Forbidden' error if access is denied".
 * §7.1.1 makes that one carry its reason, "for ALL HTTP methods": "the
 * response body to the "403 Forbidden" error MUST contain the <DAV:error>
 * element, which in turn contains the <DAV:need-privileges> element".
 *
 * **The refusal still says what the server supports, and that is not a
 * leniency.** Three memos put the `DAV` header on the answer to an `OPTIONS`
 * request without once qualifying it by success. RFC 3744 §7.2: "it MUST
 * return "access-control" as a field in the DAV response header from an
 * OPTIONS request on any resource implemented by that server". RFC 4918
 * §10.1: "All DAV-compliant resources MUST return the DAV header with
 * compliance-class "1" on all OPTIONS responses." §18.2, for a server that
 * takes locks: "Class 2 compliant resources MUST return, at minimum, the
 * values "1" and "2" in the DAV header on all responses to the OPTIONS
 * method." A `403` is a response to the OPTIONS method, and §1 names the
 * reason the field is there at all — "Client discovery of access control
 * capability using OPTIONS is described in Section 7.2".
 *
 * **What it does not say is what the resource allows.** RFC 9110 §10.2.1 has
 * `Allow` listing "the set of methods advertised as supported by the target
 * resource", which is information about the state of the resource and so the
 * very thing §3.1's first sentence hands to the read privilege. Withholding
 * it is allowed where sending it is not required: §10.2.1 makes it a `MUST`
 * in a `405` and a `MAY` "in any other response", and §9.3.7's "A server
 * generating a successful response to OPTIONS SHOULD send any header that
 * might indicate optional features implemented by the server and applicable
 * to the target resource (e.g., Allow)" is about a successful response.
 *
 * **`OPTIONS *` is not guarded, because there is nothing to hold a privilege
 * on.** RFC 9110 §9.3.7: "An OPTIONS request with an asterisk ("*") as the
 * request target (Section 7.1) applies to the server in general rather than
 * to a specific resource" — and Appendix B's privileges "refer to the
 * current resource being processed unless otherwise specified", of which
 * there is none. A server that asked for `DAV:read` on its root instead
 * would put §7.2's discovery behind a privilege on a resource the client
 * never named.
 *
 * **Which puts the header where every answer passes.** The duty is over "all
 * OPTIONS responses", and the method builds only the one it answers itself;
 * the refusal above it is built by {@see Server}, which is where the same
 * reading already keeps RFC 9110 §15.5.6's `Allow` on a `405` nobody's
 * method raised.
 */
#[CoversClass(Acl::class)]
#[CoversClass(Options::class)]
#[CoversClass(Server::class)]
final class AQuestionAnybodyCouldAskTest extends TestCase
{
    private const ALICE = 'principals/alice';

    private const BOB = '/principals/bob';

    private const WORK = 'calendars/work';

    private const READ = '{DAV:}read';

    /**
     * **§3.1's last sentence.** Alice may read nothing here, so what the
     * resource supports is not hers to be told.
     */
    public function testWhatAResourceSupportsIsRefusedToWhoeverMayNotReadIt(): void
    {
        self::assertSame(403, $this->ask($this->answering([]))->status());
    }

    /**
     * **And names the one privilege it wanted** (§7.1.1), which is what tells
     * a client to sign in rather than to give up on the server.
     */
    public function testAndTheRefusalNamesThePrivilegeItWanted(): void
    {
        $body = (string) $this->ask($this->answering([]))->body();

        self::assertStringContainsString('<d:need-privileges>', $body);
        self::assertStringContainsString('<d:href>/calendars/work/</d:href>', $body);
        self::assertStringContainsString('<d:read/>', $body);
    }

    /**
     * Where the privilege is held the answer is the one it always was, down
     * to RFC 9110 §9.3.7's `Allow` — which names `ACL` here because the
     * plugin was given somewhere to put a list, and §8.1's method is then
     * registered along with §7.2's value.
     */
    public function testItIsAnsweredWhereTheReadPrivilegeIsHeld(): void
    {
        $response = $this->ask($this->answering([self::WORK => [self::READ]]));

        self::assertSame(200, $response->status());
        self::assertSame('OPTIONS, ACL', $response->headers()->first('Allow'));
    }

    /**
     * **RFC 4918 §10.1 over RFC 3744 §7.2.** The refusal carries the header a
     * client discovers the protocol with, because both memos put it on every
     * answer to the method and neither on a successful one.
     */
    public function testTheRefusalStillSaysWhatTheServerSupports(): void
    {
        $response = $this->ask($this->answering([]));

        self::assertSame(403, $response->status());
        self::assertSame('1, 3, access-control', $response->headers()->first('DAV'));
    }

    /**
     * **Word for word what the answer would have said.** A header that said
     * less to whoever may not read the resource would make the server's own
     * capabilities depend on the asker's rights, which is a question §7.2
     * asks about resources and not about principals.
     */
    public function testWhichIsWordForWordWhatTheAnswerSays(): void
    {
        $answered = $this->ask($this->answering([self::WORK => [self::READ]]))->headers()->first('DAV');
        $refused = $this->ask($this->answering([]));

        self::assertNotNull($answered);
        self::assertSame(403, $refused->status());
        self::assertSame($answered, $refused->headers()->first('DAV'));
    }

    /**
     * **But not what the resource allows** (RFC 9110 §10.2.1), which is the
     * half of the answer §3.1 hands to the read privilege.
     */
    public function testButNotWhatTheResourceAllows(): void
    {
        self::assertFalse($this->ask($this->answering([]))->headers()->has('Allow'));
    }

    /**
     * **RFC 4918 §18.2, which is about another plugin's class.** A server
     * that takes locks owes "1" and "2" "on all responses to the OPTIONS
     * method", so the refusal is built from what every plugin claims rather
     * than from what this one does.
     *
     * The lock plugin is registered second and its class comes out second all
     * the same, the numbered classes being ordered before the named ones here
     * — which §10.1 leaves to the server either way: "Identifiers can appear
     * in any order."
     */
    public function testTheClassAnotherPluginNamesSurvivesTheRefusal(): void
    {
        $server = $this->answering([]);

        (new Locks($server, new MemoryLockBackend()))->register();

        $response = $this->ask($server);

        self::assertSame(403, $response->status());
        self::assertSame('1, 2, 3, access-control', $response->headers()->first('DAV'));
    }

    /**
     * **And so does the token the method itself owns.** RFC 5689 §3.1 wants
     * "extended-mkcol" "from an OPTIONS request on any URI that supports use
     * of the extended MKCOL method", which is as unqualified as the rest —
     * and what makes it true is that a handler is registered.
     */
    public function testAndSoDoesTheTokenForTheExtendedMethod(): void
    {
        $server = $this->answering([]);

        $server->onMethod('MKCOL', static fn (): Response => new Response(201));

        $response = $this->ask($server);

        self::assertSame(403, $response->status());
        self::assertSame('1, 3, extended-mkcol, access-control', $response->headers()->first('DAV'));
    }

    /**
     * **RFC 9110 §9.3.7's asterisk asks about the server**, and a privilege
     * is held on a resource — so there is nothing here to withhold.
     */
    public function testTheServerItselfMayBeAskedByAnybody(): void
    {
        self::assertSame(200, $this->ask($this->answering([]), '*')->status());
    }

    /**
     * **The root is a resource like any other**, and asking about it is not
     * asking about the server: the carve-out is the request target, not the
     * path it would resolve to.
     */
    public function testTheRootIsNotTheServer(): void
    {
        self::assertSame(403, $this->ask($this->answering([]), '/')->status());
    }

    /**
     * R-ACL-06: a deployment where the existence of a resource is itself a
     * secret answers `404`, which §3 allows "in the case where the privilege
     * restricts the ability to know the resource exists".
     */
    public function testConcealmentHidesTheRefusalAltogether(): void
    {
        self::assertSame(404, $this->ask($this->answering([], true))->status());
    }

    /**
     * And that one says what the server supports as well, because §10.1 is
     * about the method's responses and not about their status — and because
     * a `404` that said less would be the one answer that told a stranger
     * this path is being concealed.
     */
    public function testAThingHiddenThatWaySaysItToo(): void
    {
        $response = $this->ask($this->answering([], true));

        self::assertSame(404, $response->status());
        self::assertSame('1, 3, access-control', $response->headers()->first('DAV'));
    }

    /**
     * **A server that does not answer the method promises nothing**, where
     * a `DAV: 1` on its `501` would be a promise it has no way to keep.
     */
    public function testAServerThatDoesNotAnswerTheMethodPromisesNothing(): void
    {
        $response = $this->ask($this->server([self::WORK => [self::READ]]));

        self::assertSame(501, $response->status());
        self::assertFalse($response->headers()->has('DAV'));
    }

    /**
     * And no other method is told any of it: the three memos put the header
     * on the answers to `OPTIONS`, and a server that volunteered it
     * elsewhere would be answering a question nobody asked.
     */
    public function testAnotherMethodIsToldNothingOfTheKind(): void
    {
        $server = $this->answering([self::WORK => [self::READ]]);

        $server->onMethod('MKCOL', static fn (): Response => new Response(201));

        $response = $server->handle(new Request('MKCOL', '/calendars/work/new'));

        self::assertSame(201, $response->status());
        self::assertFalse($response->headers()->has('DAV'));
    }

    /**
     * **The plugins are asked once for one request**, whichever answer it
     * gets. The method builds the field from the same event, so a server
     * that rebuilt it afterwards anyway would raise the question twice —
     * which a plugin keeping any sort of count would see, and which would
     * cost a resolver call on every `OPTIONS` for a value already in hand.
     */
    public function testThePluginsAreAskedOnceForOneRequest(): void
    {
        $server = $this->answering([self::WORK => [self::READ]]);
        $asked = 0;

        $server->events()->on(OptionsRequested::class, static function () use (&$asked): void {
            ++$asked;
        });

        self::assertSame(200, $this->ask($server)->status());
        self::assertSame(1, $asked);
    }

    /**
     * **And a plugin that fails while naming what it keeps takes the header
     * with it and nothing else**, because `Dav\Server::handle()` promises
     * that "Nothing thrown below this line reaches the caller" and this is
     * the one duty discharged on the path that answers a failure.
     */
    public function testAPluginThatFailsOverItTakesTheHeaderAndNoMore(): void
    {
        $server = $this->answering([self::WORK => [self::READ]]);

        $server->events()->on(
            OptionsRequested::class,
            static fn (): never => throw new RuntimeException('The directory is down.'),
        );

        $response = $this->ask($server);

        self::assertSame(500, $response->status());
        self::assertFalse($response->headers()->has('DAV'));
    }

    /**
     * The guard asked directly, both ways round, because a decision taken
     * only through the server is one the gate reports as untaken: the
     * asterisk passes without the resolver being asked at all.
     */
    public function testTheGuardItselfLetsTheAsteriskThrough(): void
    {
        $this->plugin()->guardTheRequest(new BeforeMethod(new Request('OPTIONS', '*')));

        self::expectNotToPerformAssertions();
    }

    /**
     * And refuses the same method on a resource, which is the half of the
     * decision that does the work.
     */
    public function testAndRefusesTheSameMethodOnAResource(): void
    {
        $this->expectException(Forbidden::class);

        $this->plugin()->guardTheRequest(new BeforeMethod(new Request('OPTIONS', '/calendars/work')));
    }

    /**
     * One `OPTIONS`, as a client would send it.
     */
    private function ask(Server $server, string $target = '/calendars/work'): Response
    {
        return $server->handle(new Request('OPTIONS', $target));
    }

    /**
     * A server with the plugin and alice signed in, and **without the
     * method**, for the one case that is about not having it.
     *
     * @param array<string, list<string>> $granted What alice holds, by path
     */
    private function server(array $granted, bool $concealing = false): Server
    {
        $server = new Server(new Tree($this->tree()));

        $this->pluginOn($server, $granted, $concealing);

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith(self::ALICE),
        );

        return $server;
    }

    /**
     * The same with `OPTIONS` registered, which is every other case.
     *
     * @param array<string, list<string>> $granted What alice holds, by path
     */
    private function answering(array $granted, bool $concealing = false): Server
    {
        $server = $this->server($granted, $concealing);
        $options = new Options($server);

        $server->onMethod('OPTIONS', $options(...));

        return $server;
    }

    /**
     * The plugin alone, holding nothing anywhere and with nobody signed in,
     * for the cases that ask the guard directly.
     */
    private function plugin(): Acl
    {
        return $this->pluginOn(new Server(new Tree($this->tree())), [], false);
    }

    /**
     * **With a writer**, because since 24.12.2026 that is what RFC 3744 §7.2's
     * value depends on: a server that cannot be asked to change a list does
     * not announce `access-control`, and these cases are about the header
     * rather than about the writer.
     *
     * @param array<string, list<string>> $granted What alice holds, by path
     */
    private function pluginOn(Server $server, array $granted, bool $concealing): Acl
    {
        $plugin = new Acl(
            $server,
            new ArrayPrivilegeResolver($this->rules($granted)),
            null,
            $concealing,
            aclWriter: new RecordingAclWriter(),
        );

        $plugin->register(new Report($server));

        return $plugin;
    }

    /**
     * What alice holds, with bob holding a read she does not.
     *
     * @param array<string, list<string>> $granted Alice's holding, by path
     *
     * @return array<string, array<string, list<string>>>
     */
    private function rules(array $granted): array
    {
        return [
            '/' . self::ALICE => $granted,
            self::BOB => [self::WORK => [self::READ]],
        ];
    }

    private function tree(): MemoryCollection
    {
        $root = new MemoryCollection('');
        $calendars = new MemoryCollection('calendars');

        $calendars->add(new MemoryCollection('work'));
        $root->add($calendars);

        return $root;
    }
}
