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
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Discovery;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 6764 §5: what a server owes at the two
 * ".well-known" URIs that memo registers.
 *
 * **The duty nobody had answered.** §5 is four sentences about a server, and
 * until this plugin a client that followed the memo's own "bootstrapping"
 * procedure reached a `404`. "The server MUST redirect HTTP requests for that
 * resource to the actual "context path" using one of the available mechanisms
 * provided by HTTP (e.g., using a 301, 303, or 307 response)." The resource is
 * a stub, and the whole of what it exists for is to name the path the service
 * is really mounted at.
 *
 * **Why a `307` of the three the memo names.** §6 says what arrives here: "The
 * client does a "PROPFIND" [RFC4918] request with the request URI set to the
 * initial "context path"", that path being "/.well-known/caldav" where no TXT
 * record named another. A `303` would end that request — RFC 9110 §15.4.4 says
 * the client "can perform a retrieval request targeting that URI (a GET or HEAD
 * request if using HTTP)", so the `PROPFIND` would become a `GET` and the
 * property it asked for would never be returned. A `301` says the URI is
 * permanent and "is heuristically cacheable" (§15.4.2), while §5's own MAY
 * leaves the context path free to "differ from user to user". §15.4.8 is the
 * one that fits: "the user agent MUST NOT change the request method if it
 * performs an automatic redirection to that URI".
 *
 * **And `Cache-Control: no-cache` with it**, because §5 asks for one — "Servers
 * SHOULD set an appropriate Cache-Control header value ... For example, if it
 * is anticipated that the location of the redirect might change over time, then
 * a "no-cache" value would be used." A library that cannot know where an
 * application will mount it next is in exactly that case.
 *
 * **The URI is matched as it is registered and no further.** §9.1.1 registers
 * the suffix `caldav`, §9.1.2 `carddav`, and RFC 5785 §3 — the memo the MUST
 * NOT points at — says a registration "MAY also contain additional information,
 * such as the syntax of additional path components". RFC 6764 contains none, so
 * nothing under the two URIs is theirs, and a path under them is left to the
 * method that would have answered it.
 */
#[CoversClass(Discovery::class)]
final class DiscoveryTest extends TestCase
{
    /**
     * Nothing happens until an application asks for it (R-ARC-02).
     *
     * The ".well-known" prefix is a fact about a **site**, and this library is
     * mounted into one by an application that alone knows whether it owns the
     * root. So the answer a server gives until the line is written is the
     * answer it gave before: there is nothing at that path.
     */
    public function testAServerNobodySwitchedItOnLeavesTheWellKnownUriAlone(): void
    {
        $server = $this->serverMountedAt('/dav/');

        self::assertSame(404, $server->handle(new Request('PROPFIND', '/.well-known/caldav'))->status());
    }

    /**
     * §5, the MUST: a request for the calendar URI is redirected.
     */
    public function testRedirectsTheCalendarWellKnownUriToTheContextPath(): void
    {
        $response = $this->ask('/.well-known/caldav');

        self::assertSame(307, $response->status());
        self::assertSame('/dav/', $response->headers()->first('Location'));
    }

    /**
     * The same of the other URI §9.1 registers. CardDAV's own memo defines no
     * well-known URI of its own — RFC 6764 "Updates: 4791, 6352" and registers
     * both here — so one plugin answers for both services.
     */
    public function testRedirectsTheCardWellKnownUriToTheContextPath(): void
    {
        $response = $this->ask('/.well-known/carddav');

        self::assertSame(307, $response->status());
        self::assertSame('/dav/', $response->headers()->first('Location'));
    }

    /**
     * §5's SHOULD: the answer says whether it may be kept.
     */
    public function testSaysTheRedirectIsNotToBeCached(): void
    {
        self::assertSame('no-cache', $this->ask('/.well-known/caldav')->headers()->first('Cache-Control'));
    }

    /**
     * The `Location` names the context path the way the collection at it is
     * addressed, which is RFC 4918 §5.2: "Wherever a server produces a URL
     * referring to a collection, the server SHOULD include the trailing
     * slash." A client appends to what it is given, and one handed `/dav`
     * would go looking for `/davprincipals/`.
     *
     * A server mounted at the root is already named with one, so nothing is
     * added twice.
     *
     * 📌 **§5.1's example writes its own path without the slash** — "the
     * server would issue an HTTP redirect response with a Location response
     * header using the path "/servlet/caldav"" — and that is the one
     * character this answer adds to it. An example asks nothing of its own,
     * while RFC 4918 §5.2 is a SHOULD addressed to exactly this: a server
     * producing a URL that refers to a collection.
     */
    #[DataProvider('mountPoints')]
    public function testNamesTheContextPathTheServerIsMountedAt(string $mountedAt, string $location): void
    {
        self::assertSame($location, $this->askOf($this->serverMountedAt($mountedAt), '/.well-known/caldav')
            ->headers()
            ->first('Location'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mountPoints(): iterable
    {
        yield 'the root itself' => ['/', '/'];
        yield 'one segment' => ['/dav/', '/dav/'];
        yield 'written without its slash' => ['/dav', '/dav/'];
        yield 'several segments' => ['/some/deep/mount/', '/some/deep/mount/'];
        // §5.1's own example: "A CalDAV server has a "context path" that is
        // "/servlet/caldav"", and the answer names that path.
        yield "the memo's own example" => ['/servlet/caldav', '/servlet/caldav/'];
    }

    /**
     * §5 says "HTTP requests" and names no method, so every one of them is
     * redirected — the `PROPFIND` §6 sends among them.
     */
    #[DataProvider('methods')]
    public function testRedirectsWhateverTheMethodIs(string $method): void
    {
        self::assertSame(307, $this->askWith($method, '/.well-known/caldav')->status());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methods(): iterable
    {
        yield 'the one the bootstrapping sends' => ['PROPFIND'];
        yield 'a read' => ['GET'];
        yield 'a read without a body' => ['HEAD'];
        yield 'a discovery' => ['OPTIONS'];
        yield 'a write' => ['PUT'];
    }

    /**
     * Everything that is not one of the two registered URIs is left to the
     * method, including a path **under** one of them: RFC 6764 registers no
     * "additional path components", and RFC 5785 §1.1 says why — well-known
     * URIs "are not intended for general information retrieval or
     * establishment of large URI namespaces on the Web".
     *
     * The same name **inside** the mount is not it either. RFC 5785 §3 puts
     * the prefix at the start of the path component, so a collection a client
     * happened to call `.well-known` under `/dav/` is an ordinary member and
     * is answered as one.
     */
    #[DataProvider('pathsThatAreNotIt')]
    public function testLeavesEveryOtherPathToTheMethod(string $target): void
    {
        self::assertSame(404, $this->askWith('PROPFIND', $target)->status());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsThatAreNotIt(): iterable
    {
        yield 'an ordinary path' => ['/calendars'];
        yield 'under the calendar URI' => ['/.well-known/caldav/principals'];
        yield 'under the card URI' => ['/.well-known/carddav/principals'];
        yield 'the prefix on its own' => ['/.well-known'];
        yield 'another registration' => ['/.well-known/webfinger'];
        yield 'a name that only begins like it' => ['/.well-known/caldavs'];
        yield 'the same name inside the mount' => ['/dav/.well-known/caldav'];
    }

    /**
     * A URI suffix is read as it is registered.
     *
     * §9.1.1 registers `caldav`, and a path is case-sensitive: RFC 3986
     * §6.2.2.1 makes the scheme and the host the exception — "The other
     * generic syntax components are assumed to be case-sensitive unless
     * specifically defined otherwise by the scheme" — and the schemes in
     * question, `http` and `https`, say nothing of the sort. This is the
     * opposite of what a component name in iCalendar is, and the difference
     * is in the memos rather than in the taste of the reader.
     */
    #[DataProvider('spellingsThatAreNotTheRegisteredOne')]
    public function testReadsTheSuffixExactlyAsItIsRegistered(string $target): void
    {
        self::assertSame(404, $this->askWith('PROPFIND', $target)->status());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function spellingsThatAreNotTheRegisteredOne(): iterable
    {
        yield 'the suffix in capitals' => ['/.well-known/CALDAV'];
        yield 'the suffix in mixed case' => ['/.well-known/CalDAV'];
        yield 'the prefix in capitals' => ['/.WELL-KNOWN/caldav'];
    }

    /**
     * A trailing slash names the same resource, because that is what this
     * library's own path handling says: `Uri\Path::normalise()` leaves
     * `/.well-known/caldav/` and `/.well-known/caldav` as one path, and every
     * other plugin reads a target through it.
     */
    public function testATrailingSlashNamesTheSameResource(): void
    {
        self::assertSame(307, $this->ask('/.well-known/caldav/')->status());
    }

    /**
     * §5's MAY, which this plugin does not take but must not make impossible:
     * "the server MAY require authentication when a client tries to access the
     * ".well-known" URI (i.e., the server would return a 401 status response
     * to the unauthenticated request from the client, then return the redirect
     * response only after a successful authentication by the client)."
     *
     * The `401` comes **first** and the redirect "only after". A listener that
     * has already answered therefore keeps its answer, or an application could
     * not take the offer at all.
     */
    public function testLeavesAnAnswerAnotherListenerAlreadyGave(): void
    {
        $events = new EventEmitter();
        $server = $this->serverMountedAt('/dav/', $events);

        $events->on(BeforeMethod::class, static function (BeforeMethod $event): void {
            $event->answerWith((new Response(401))->withHeader('WWW-Authenticate', 'Basic realm="dav"'));
        });

        (new Discovery($server))->register();

        self::assertSame(401, $server->handle(new Request('PROPFIND', '/.well-known/caldav'))->status());
    }

    /**
     * §5's MUST NOT: "Servers MUST NOT locate the actual CalDAV or CardDAV
     * service endpoint at the ".well-known" URI as per Section 1.1 of
     * [RFC5785]."
     *
     * A server mounted there is exactly that, and the redirect it would send
     * would name itself. The deployment is refused where it is written rather
     * than answered with a loop.
     */
    #[DataProvider('mountPointsTheMemoForbids')]
    public function testRefusesToRedirectToAWellKnownUri(string $mountedAt): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Discovery($this->serverMountedAt($mountedAt));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mountPointsTheMemoForbids(): iterable
    {
        yield 'the calendar URI' => ['/.well-known/caldav/'];
        yield 'the card URI' => ['/.well-known/carddav/'];
        yield 'written without its slash' => ['/.well-known/caldav'];
    }

    /**
     * And a mount point **under** one of them is taken.
     *
     * The MUST NOT is about the endpoint being "at the ".well-known" URI", and
     * a service at `/.well-known/caldav/dav` is not at it: the stub above it
     * still redirects, and there is no loop. RFC 5785 §1.1's "not intended for
     * ... establishment of large URI namespaces" is the wider reading and is
     * not a MUST, so it is not this check's to enforce on a deployment.
     */
    public function testTakesAMountPointUnderAWellKnownUri(): void
    {
        self::assertSame(
            '/.well-known/caldav/dav/',
            $this->askOf($this->serverMountedAt('/.well-known/caldav/dav/'), '/.well-known/caldav')
                ->headers()
                ->first('Location'),
        );
    }

    /**
     * A target this library will not resolve at all is none of its business:
     * the method refuses it, and with the answer the method gives.
     */
    public function testLeavesATargetThatIsNoPathToTheMethod(): void
    {
        self::assertSame(400, $this->askWith('PROPFIND', '/calendars/%2e%2e%2fetc')->status());
    }

    private function ask(string $target): Response
    {
        return $this->askWith('PROPFIND', $target);
    }

    private function askWith(string $method, string $target): Response
    {
        return $this->askOf($this->serverMountedAt('/dav/'), $target, $method);
    }

    private function askOf(Server $server, string $target, string $method = 'PROPFIND'): Response
    {
        (new Discovery($server))->register();

        return $server->handle(new Request($method, $target));
    }

    private function serverMountedAt(string $mountedAt, ?EventEmitter $events = null): Server
    {
        $server = new Server(new Tree(new MemoryCollection('')), $events, null, null, $mountedAt);

        $server->onMethod('PROPFIND', (new PropFind($server))(...));

        return $server;
    }
}
