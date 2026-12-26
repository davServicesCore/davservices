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

namespace DavServices\Tests\Unit\Dav;

use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\Redirect;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Xml\MultiStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §13.2 and §14.9.
 *
 * **"Servers MUST use this new element with redirect responses in
 * Multi-Status."** §13.2 is titled "Handling Redirected Child Resources" and
 * explains why the element had to be invented: "Multi-Status responses contain
 * many resource addresses, but the original definition in [RFC2518] did not
 * have any place for the server to provide the new URI for redirected
 * resources." §14.9 is that place, "a single href element with the same value
 * that would be used in a Location header".
 *
 * This library had neither the element nor anything that could reach it. A
 * node had no way to say that what it stands for lives somewhere else, so no
 * `3xx` ever entered a Multi-Status and the MUST could not be kept or broken
 * — which is what the matrix recorded for §13.2 and §14.9 until today.
 *
 * **Where the duty is kept.** `MultiStatus::addFailure()` is the one place
 * every method reports a path-wise failure through — `DELETE`, `COPY`, `MOVE`,
 * the two multigets and the report that reads a card — so the element goes in
 * there and reaches all of them at once. `PROPFIND` is the listing §13.2 is
 * titled after and had no path-wise reporting at all: one member that would not
 * answer took the whole `207` down with it. It reports a redirected member as
 * its own `DAV:response` now, and still stops at the first failure that is not
 * one, because every other refusal is a decision about the request rather than
 * about where a resource lives.
 *
 * **The resource the request is about is answered, not reported.** §13.1 gives
 * the reason and then the rule: "use of this header creates ambiguity when
 * there are URLs in the body of the response, as with Multi-Status. Thus, use
 * of the Location header with the Multi-Status response is intentionally
 * undefined." So a redirect for the Request-URI cannot be told inside one: it
 * is the plain `3xx` with the `Location` header HTTP already has, which is the
 * field §14.9 names as the element's counterpart. A member is reported, the
 * target is answered, and the recursion is wrapped per member so that the two
 * never swap places.
 *
 * **A collection that moved is not walked into.** Its members are not this
 * server's to list any more, and §13.2 has the client "reissue the request to
 * the individual redirected resource" — against the new URI, where those
 * members are.
 */
#[CoversClass(MultiStatus::class)]
#[CoversClass(PropFind::class)]
#[CoversClass(Server::class)]
final class ARedirectedChildWithNoLocationTest extends TestCase
{
    private const MOVED_TO = 'https://other.example.com/folder/moved.txt';

    public function testAMemberThatMovedIsReportedWithThePlaceItMovedTo(): void
    {
        $body = (string) $this->propFind('/folder')->body();

        self::assertStringContainsString('<d:status>HTTP/1.1 302 Found</d:status>', $body);
        self::assertStringContainsString(
            sprintf('<d:location><d:href>%s</d:href></d:location>', self::MOVED_TO),
            $body,
        );
    }

    /**
     * The listing survives it. Before this, one member that answered nothing
     * made the whole `PROPFIND` fail, and a client lost the collection over a
     * single file.
     */
    public function testTheMembersBesideItAreStillReported(): void
    {
        $response = $this->propFind('/folder');
        $body = (string) $response->body();

        self::assertSame(207, $response->status());
        self::assertStringContainsString('<d:href>/folder/stays.txt</d:href>', $body);
        self::assertSame(3, substr_count($body, '<d:response>'));
    }

    /**
     * A refusal that is not about where the resource lives is the request's
     * answer, not a member's: a member nobody may read is a `403` for the
     * request, as it was before.
     */
    public function testARefusalThatIsNoRedirectStillAnswersTheRequest(): void
    {
        $response = $this->propFind('/folder', new Forbidden('This one answers nothing.'));

        self::assertSame(403, $response->status());
    }

    public function testACollectionThatMovedIsNotWalkedInto(): void
    {
        $moved = (new MemoryCollection('archive'))->add(new MemoryFile('old.txt', 'kept'));
        $moved->refuseListing(new Redirect(301, 'https://other.example.com/archive/'));

        $root = (new MemoryCollection(''))->add($moved);
        $server = $this->server($root, infinite: true);

        $body = (string) $server->handle(new Request('PROPFIND', '/', new Headers(['Depth' => 'infinity'])))->body();

        self::assertStringContainsString('<d:status>HTTP/1.1 301 Moved Permanently</d:status>', $body);
        self::assertStringContainsString('<d:href>https://other.example.com/archive/</d:href>', $body);
        self::assertStringNotContainsString('old.txt', $body);

        // The root and the collection that moved, and the collection once: a
        // resource that answered its properties and then refused to say what it
        // holds would otherwise stand in the document twice, with two fates.
        self::assertSame(2, substr_count($body, '<d:response>'));
    }

    /**
     * §13.1: "use of the Location header with the Multi-Status response is
     * intentionally undefined." So the resource the client asked about is
     * answered with the redirect itself, where the field is defined.
     */
    public function testTheResourceAskedAboutIsAnsweredRatherThanReported(): void
    {
        $response = $this->propFind('/folder/moved.txt');

        self::assertSame(302, $response->status());
        self::assertSame(self::MOVED_TO, $response->headers()->first('Location'));
        self::assertSame('', (string) $response->body());
    }

    /**
     * §14.9 defines the element as the value "that would be used in a Location
     * header", so outside a Multi-Status the header is where it belongs. RFC
     * 9110 §15.4.8 asks it of this status: "The server SHOULD generate a
     * Location header field in the response containing a URI reference for the
     * different URI."
     */
    public function testAGetOfAResourceThatMovedIsSentToThePlaceItMovedTo(): void
    {
        $root = (new MemoryCollection(''))
            ->add((new MemoryFile('moved.txt', 'gone'))->refuseReading(new Redirect(307, self::MOVED_TO)));

        $server = $this->server($root);
        $response = $server->handle(new Request('GET', '/moved.txt'));

        self::assertSame(307, $response->status());
        self::assertSame(self::MOVED_TO, $response->headers()->first('Location'));
    }

    public function testAnOrdinaryRefusalIsSentNowhere(): void
    {
        $root = (new MemoryCollection(''))
            ->add((new MemoryFile('secret.txt', 'hidden'))->refuseReading());

        $response = $this->server($root)->handle(new Request('GET', '/secret.txt'));

        self::assertSame(403, $response->status());
        self::assertFalse($response->headers()->has('Location'));
    }

    /**
     * The element reaches every method that reports per path, because they all
     * report through one place. `DELETE` is the shortest proof of it.
     */
    public function testADeleteNamesThePlaceAMemberMovedTo(): void
    {
        $root = (new MemoryCollection(''))->add(
            (new MemoryCollection('folder'))
                ->add((new MemoryFile('moved.txt', 'gone'))->refuseDeletion(new Redirect(308, self::MOVED_TO))),
        );

        $server = $this->server($root);
        $response = $server->handle(new Request('DELETE', '/folder'));

        self::assertSame(207, $response->status());
        self::assertStringContainsString(
            sprintf('<d:location><d:href>%s</d:href></d:location>', self::MOVED_TO),
            (string) $response->body(),
        );
    }

    /**
     * §14.24 spells the order out:
     *
     *     <!ELEMENT response (href, ((href*, status)|(propstat+)),
     *                         error?, responsedescription? , location?) >
     *
     * So the place comes after the condition and after the description, and a
     * client reading the document in order meets them that way.
     */
    public function testThePlaceComesLastInTheResponse(): void
    {
        $moved = new Redirect(302, self::MOVED_TO, 'It lives in the other folder now.', '{DAV:}lock-token-submitted');
        $body = (string) $this->propFind('/folder', $moved)->body();

        self::assertMatchesRegularExpression(
            '#<d:status>HTTP/1\.1 302 Found</d:status>.*<d:error>.*</d:error>'
            . '.*<d:responsedescription>.*</d:responsedescription>.*<d:location>#s',
            $body,
        );
    }

    public function testAMemberThatWentNowhereIsReportedWithoutAPlace(): void
    {
        $root = (new MemoryCollection(''))->add(
            (new MemoryCollection('folder'))->add((new MemoryFile('stuck.txt', 'here'))->refuseDeletion()),
        );

        $body = (string) $this->server($root)->handle(new Request('DELETE', '/folder'))->body();

        self::assertStringContainsString('HTTP/1.1 403 Forbidden', $body);
        self::assertStringNotContainsString('<d:location>', $body);
    }

    private function propFind(string $target, ?IHttpFailure $whatTheMemberSays = null): Response
    {
        $moved = (new MemoryFile('moved.txt', 'gone'))
            ->refuseProperties($whatTheMemberSays ?? new Redirect(302, self::MOVED_TO));

        $root = (new MemoryCollection(''))->add(
            (new MemoryCollection('folder'))->add($moved)->add(new MemoryFile('stays.txt', 'here')),
        );

        return $this->server($root)->handle(new Request('PROPFIND', $target, new Headers(['Depth' => '1'])));
    }

    private function server(MemoryCollection $root, bool $infinite = false): Server
    {
        $server = new Server(new Tree($root));

        $server->onMethod('GET', (new Get($server))(...));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('PROPFIND', (new PropFind($server, answersInfiniteDepth: $infinite))(...));

        return $server;
    }
}
