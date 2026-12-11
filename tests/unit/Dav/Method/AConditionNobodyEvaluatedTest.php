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

use DateTimeImmutable;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Precondition\HttpConditions;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\HttpDate;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Tests\Unit\Dav\StreamFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-HTTP-06 and RFC 9110 §13.
 *
 * **`Dav\Precondition\RequestConditions` says it itself: "A condition nobody
 * evaluates is one the server silently pretends to have honoured."** It says
 * it of the WebDAV `If` header of RFC 4918 §10.4, which it does evaluate.
 * The four conditional header fields of HTTP — `If-Match`,
 * `If-Unmodified-Since`, `If-None-Match` and `If-Modified-Since` — had a
 * class of their own, {@see \DavServices\Http\ConditionalRequest}, with its
 * own tests and §13.2.2's order written out in its DocBlock, and **nothing in
 * `src/` ever called it**. Every one of those fields was dropped in silence.
 *
 * **The MUST is §13.2.1's**, and it says when as well as whether: "Except
 * when excluded below, a recipient cache or origin server MUST evaluate
 * received request preconditions after it has successfully performed its
 * normal request checks and just before it would process the request content
 * (if any) or perform the action associated with the request method."
 *
 * That sentence is why the evaluation sits in the methods rather than at the
 * server, where the WebDAV `If` header is evaluated. The next sentence makes
 * the position binding: "A server MUST ignore all received preconditions if
 * its response to the same request without those conditions, prior to
 * processing the request content, would have been a status code other than a
 * 2xx (Successful) or 412 (Precondition Failed). In other words, redirects
 * and failures that can be detected before significant processing occurs take
 * precedence over the evaluation of preconditions." A server-level check
 * could not keep it: `GET` on a collection is a `405` and `PUT` into a
 * collection that is not there a `409`, and neither of those is known before
 * the method has looked.
 *
 * **RFC 4918 §12.1 gives the status, and the ban that goes with it:** "Any
 * request can contain a conditional header defined in HTTP (If-Match,
 * If-Modified-Since, etc.) or the "If" or "Overwrite" conditional headers
 * defined in this specification. If the server evaluates a conditional
 * header, and if that condition fails to hold, then this error code MUST be
 * returned. On the other hand, if the client did not include a conditional
 * header in the request, then the server MUST NOT use this status code."
 *
 * **Which methods.** §13.2.1 excludes those where the fields do not belong:
 * "a server MUST ignore the conditional request header fields defined by this
 * specification when received with a request method that does not involve the
 * selection or modification of a selected representation, such as CONNECT,
 * OPTIONS, or TRACE." `GET` and `HEAD` select one, `PUT` and `DELETE` modify
 * it, and `COPY` and `MOVE` read or remove the one at the Request-URI — RFC
 * 4918 §10.6 settles which resource that is: "While the Overwrite header
 * appears to duplicate the functionality of using an "If-Match: *" header
 * (see [RFC2616]), If-Match applies only to the Request-URI, and not to the
 * Destination of a COPY or MOVE."
 *
 * The property methods are excluded, and RFC 4918 §8.6 is the sentence that
 * excludes them: "The ETag represents the state of the body or contents of
 * the resource. There is no similar way to tell if properties have changed."
 * An entity tag therefore says nothing about what a `PROPFIND` reads or a
 * `PROPPATCH` writes, and a `412` worked out from one would refuse a request
 * about something the tag never covered. `MKCOL` makes a collection, which
 * has no selected representation to match, and `OPTIONS` is named by §13.2.1
 * itself.
 *
 * **One case is deliberately left open and is named here rather than
 * quietly:** RFC 4918 Appendix D.1 tells a client that "an "If-Match: *"
 * header can be included with LOCK requests to prevent the server from
 * creating a new resource". A `LOCK` on an unmapped URL creates one (§7.3),
 * so that is a representation being made rather than selected, and it happens
 * inside `Plugin\Locks`. It gets its own chunk.
 */
#[CoversClass(HttpConditions::class)]
#[CoversClass(Get::class)]
#[CoversClass(Put::class)]
#[CoversClass(Delete::class)]
#[CoversClass(Copy::class)]
#[CoversClass(Move::class)]
final class AConditionNobodyEvaluatedTest extends TestCase
{
    /** What `/dated.txt` and `/both.txt` say they last changed. */
    private const CHANGED = '2026-12-01 10:00:00 GMT';

    /** Before that, so the file has changed since. */
    private const EARLIER = '2026-11-01 10:00:00 GMT';

    /** After it, so the file has not. */
    private const LATER = '2026-12-05 10:00:00 GMT';

    /**
     * §13.2.2 step 3: "if false for GET/HEAD, respond 304 (Not Modified)" —
     * the client named the version it holds, and it is the one that is there.
     */
    public function testAReadOfWhatTheClientHoldsAlreadyIsNotModified(): void
    {
        $response = $this->handle(new Request('GET', '/work.txt', new Headers(['If-None-Match' => self::tagOf('first')])));

        self::assertSame(304, $response->status());
        self::assertNull($response->body(), 'RFC 9110 §15.4.5: a 304 "cannot contain content or trailers".');
    }

    /**
     * **§15.4.5 says what a `304` carries**: "The server generating a 304
     * response MUST generate any of the following header fields that would
     * have been sent in a 200 (OK) response to the same request: *
     * Content-Location, Date, ETag, and Vary * Cache-Control and Expires".
     * Of those this library would send one, so one is what the answer
     * carries — and nothing else, because the same section asks for nothing
     * else: "a sender SHOULD NOT generate representation metadata other than
     * the above listed fields".
     */
    public function testTheNotModifiedCarriesTheEntityTagAndNoOtherDescription(): void
    {
        $response = $this->handle(new Request('GET', '/work.txt', new Headers(['If-None-Match' => self::tagOf('first')])));

        self::assertSame(self::tagOf('first'), $response->headers()->first('ETag'));
        self::assertFalse($response->headers()->has('Content-Type'));
        self::assertFalse($response->headers()->has('Content-Length'));
        self::assertFalse($response->headers()->has('Accept-Ranges'));
    }

    /**
     * And where the backend cannot say what the entity tag is, the date takes
     * its place — the one piece of metadata §15.4.5 lets through beyond its
     * list, and in so many words: "Last-Modified might be useful if the
     * response does not have an ETag field".
     */
    public function testTheNotModifiedCarriesTheDateWhereThereIsNoEntityTag(): void
    {
        $response = $this->handle(new Request('GET', '/dated.txt', new Headers(['If-Modified-Since' => self::LATER])));

        self::assertSame(304, $response->status());
        self::assertFalse($response->headers()->has('ETag'));
        self::assertSame(self::httpDate(self::CHANGED), $response->headers()->first('Last-Modified'));
    }

    /**
     * §13.1.2: "If the field value is "*", the condition is false if the
     * origin server has a current representation for the target resource." A
     * client that says "whatever you have, I have it" is told so.
     */
    public function testAReadIsNotModifiedWhereTheClientWillTakeAnything(): void
    {
        self::assertSame(304, $this->handle(new Request('GET', '/work.txt', new Headers(['If-None-Match' => '*'])))->status());
    }

    /**
     * And where the backend knows neither the tag nor the date, the `304`
     * says neither: §15.4.5 asks for the fields "that would have been sent in
     * a 200 (OK) response to the same request", and a `200` from a backend
     * that cannot say would have said nothing about them either.
     */
    public function testTheNotModifiedSaysNothingWhereTheBackendKnowsNothing(): void
    {
        $response = $this->handle(new Request('GET', '/bare.txt', new Headers(['If-None-Match' => '*'])));

        self::assertSame(304, $response->status());
        self::assertFalse($response->headers()->has('ETag'));
        self::assertFalse($response->headers()->has('Last-Modified'));
    }

    /**
     * The other half of step 3: a tag that is not the one that is there means
     * the client holds something else, and gets the whole file.
     */
    public function testAReadWithAnotherTagIsAnsweredWhole(): void
    {
        $response = $this->handle(new Request('GET', '/work.txt', new Headers(['If-None-Match' => '"something else"'])));

        self::assertSame(200, $response->status());
        self::assertSame('first', $response->body());
    }

    /**
     * §13.2.2 step 4: "When the method is GET or HEAD, If-None-Match is not
     * present, and If-Modified-Since is present … if false, respond 304".
     */
    #[DataProvider('datesThatSayItHasNotChanged')]
    public function testAReadIsNotModifiedWhereTheDateSaysSo(string $since): void
    {
        self::assertSame(304, $this->handle(new Request('GET', '/dated.txt', new Headers(['If-Modified-Since' => $since])))->status());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function datesThatSayItHasNotChanged(): iterable
    {
        yield 'after the change' => [self::LATER];
        yield 'the moment of the change itself' => [self::CHANGED];
    }

    /**
     * And where it did change since, the file goes out.
     */
    public function testAReadIsAnsweredWholeWhereItChangedSince(): void
    {
        $response = $this->handle(new Request('GET', '/dated.txt', new Headers(['If-Modified-Since' => self::EARLIER])));

        self::assertSame(200, $response->status());
    }

    /**
     * **The part of §13.2.2 that gets lost is a condition on step 4.** It is
     * reached only "When the method is GET or HEAD, If-None-Match is not
     * present, and If-Modified-Since is present", so a request carrying both
     * is decided by the tag alone. Here the tag says the client
     * holds this version while the date says the file changed since: the
     * answer is `304`, because the tag is the more accurate validator —
     * "entity tags are presumed to be more accurate than date validators".
     */
    public function testTheTagAloneDecidesWhereATagAndADateDisagree(): void
    {
        $response = $this->handle(new Request('GET', '/both.txt', new Headers([
            'If-None-Match' => '"abc"',
            'If-Modified-Since' => self::EARLIER,
        ])));

        self::assertSame(304, $response->status());
    }

    /**
     * A `HEAD` is decided like the `GET` it shadows — §13.2.1 notes that the
     * fields are "defined as being usable with the HEAD method (to keep
     * HEAD's semantics consistent with those of GET)".
     */
    public function testAHeadIsDecidedLikeTheReadItShadows(): void
    {
        $response = $this->handle(new Request('HEAD', '/work.txt', new Headers(['If-None-Match' => self::tagOf('first')])));

        self::assertSame(304, $response->status());
        self::assertNull($response->body());
    }

    /**
     * §13.2.2 step 1: "if false, respond 412 (Precondition Failed)". A read
     * is refused as surely as a write, because the client asked about a
     * version this resource is not at.
     */
    public function testAReadIsRefusedWhereTheTagItNamesIsNotTheOneThereIs(): void
    {
        self::assertSame(412, $this->handle(new Request('GET', '/work.txt', new Headers(['If-Match' => '"something else"'])))->status());
    }

    /**
     * And where it is the one that is there, nothing stands in the way.
     */
    public function testAReadGoesThroughWhereTheTagIsTheOneThereIs(): void
    {
        $response = $this->handle(new Request('GET', '/work.txt', new Headers(['If-Match' => self::tagOf('first')])));

        self::assertSame(200, $response->status());
        self::assertSame('first', $response->body());
    }

    /**
     * **This is the lost-update problem RFC 4918 §8.6 is about**: "ETags are
     * necessary along with locks to avoid the lost-update problem … Because
     * clients may be forced to prompt users or throw away changed content if
     * the ETag changes". Until this chunk the header was read by nothing, so
     * a client that took that trouble overwrote somebody else's work anyway.
     */
    public function testAWriteOverAVersionTheClientNeverSawIsRefused(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request(
            'PUT',
            '/work.txt',
            new Headers(['If-Match' => '"something else"']),
            new Body('changed'),
        ));

        self::assertSame(412, $response->status());
        self::assertSame('first', $server->handle(new Request('GET', '/work.txt'))->body(), 'The write may not have happened.');
    }

    /**
     * And the same write, naming the version that is really there, goes
     * through.
     */
    public function testAWriteOverTheVersionTheClientHoldsGoesThrough(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request(
            'PUT',
            '/work.txt',
            new Headers(['If-Match' => self::tagOf('first')]),
            new Body('changed'),
        ));

        self::assertSame(204, $response->status());
        self::assertSame('changed', $server->handle(new Request('GET', '/work.txt'))->body());
    }

    /**
     * §13.2.2 step 3 again, for everything that is not a read: "if false for
     * other methods, respond 412 (Precondition Failed)". `If-None-Match: *`
     * on a path that holds something is §13.1.2's own example of the idiom —
     * it "can also be used with a value of "*" to prevent an unsafe request
     * method (e.g., PUT) from inadvertently modifying an existing
     * representation of the target resource when the client believes that the
     * resource does not have a current representation".
     */
    public function testAWriteThatMayNotReplaceAnythingIsRefusedWhereSomethingIsThere(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('PUT', '/work.txt', new Headers(['If-None-Match' => '*']), new Body('changed')));

        self::assertSame(412, $response->status());
        self::assertSame('first', $server->handle(new Request('GET', '/work.txt'))->body());
    }

    /**
     * The same header on a free path is the create-only request it was meant
     * to be, and it creates.
     */
    public function testAWriteThatMayOnlyCreateCreates(): void
    {
        $response = $this->handle(new Request('PUT', '/fresh.txt', new Headers(['If-None-Match' => '*']), new Body('new')));

        self::assertSame(201, $response->status());
    }

    /**
     * And `If-Match: *` the other way round. §13.1.1: "If the field value is
     * "*", the condition is true if the origin server has a current
     * representation for the target resource." Nothing is bound here, so the
     * condition is false and a write that insists on replacing something is
     * refused where there is nothing to replace.
     */
    public function testAWriteThatInsistsOnReplacingSomethingIsRefusedWhereNothingIs(): void
    {
        self::assertSame(412, $this->handle(new Request('PUT', '/fresh.txt', new Headers(['If-Match' => '*']), new Body('new')))->status());
    }

    /**
     * §13.2.2 step 2: "When recipient is the origin server, If-Match is not
     * present, and If-Unmodified-Since is present … if false, respond 412".
     */
    public function testAWriteIsRefusedWhereTheFileChangedAfterTheDateGiven(): void
    {
        self::assertSame(412, $this->handle(new Request('PUT', '/dated.txt', new Headers(['If-Unmodified-Since' => self::EARLIER]), new Body('changed')))->status());
    }

    /**
     * And goes through where it did not change since.
     */
    public function testAWriteGoesThroughWhereTheFileDidNotChangeSince(): void
    {
        self::assertSame(204, $this->handle(new Request('PUT', '/dated.txt', new Headers(['If-Unmodified-Since' => self::LATER]), new Body('changed')))->status());
    }

    /**
     * A `DELETE` modifies the selected representation as surely as a `PUT`
     * does — it takes it away — so the same guard holds, and what is there
     * stays there.
     */
    public function testARemovalOfAVersionTheClientNeverSawIsRefused(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('DELETE', '/work.txt', new Headers(['If-Match' => '"something else"'])));

        self::assertSame(412, $response->status());
        self::assertSame(200, $server->handle(new Request('GET', '/work.txt'))->status(), 'The file may not have gone.');
    }

    /**
     * And naming the version that is there removes it.
     */
    public function testARemovalOfTheVersionTheClientHoldsGoesThrough(): void
    {
        $server = $this->server();

        self::assertSame(204, $server->handle(new Request('DELETE', '/work.txt', new Headers(['If-Match' => self::tagOf('first')])))->status());
        self::assertSame(404, $server->handle(new Request('GET', '/work.txt'))->status());
    }

    /**
     * **RFC 4918 §10.6 names the resource a conditional header asks about**:
     * "If-Match applies only to the Request-URI, and not to the Destination
     * of a COPY or MOVE." So a `COPY` is refused for the source's tag…
     */
    public function testACopyIsRefusedWhereTheSourceIsNotTheVersionNamed(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('COPY', '/work.txt', new Headers([
            'Destination' => '/copy.txt',
            'If-Match' => '"something else"',
        ])));

        self::assertSame(412, $response->status());
        self::assertSame(404, $server->handle(new Request('GET', '/copy.txt'))->status(), 'Nothing may have been copied.');
    }

    /**
     * …and goes through where the source is the version named, whatever is at
     * the destination. **The destination has its own conditional header**, and
     * §10.6 is the section that says so: `Overwrite`.
     */
    public function testACopyIsNotRefusedForWhatIsAtTheDestination(): void
    {
        $response = $this->handle(new Request('COPY', '/work.txt', new Headers([
            'Destination' => '/both.txt',
            'If-Match' => self::tagOf('first'),
        ])));

        self::assertSame(204, $response->status(), 'The destination held a file with another tag, and that is not what was asked about.');
    }

    /**
     * A `MOVE` takes the source away, so it is held to the same condition.
     */
    public function testAMoveIsRefusedWhereTheSourceIsNotTheVersionNamed(): void
    {
        $server = $this->server();
        $response = $server->handle(new Request('MOVE', '/work.txt', new Headers([
            'Destination' => '/moved.txt',
            'If-Match' => '"something else"',
        ])));

        self::assertSame(412, $response->status());
        self::assertSame(200, $server->handle(new Request('GET', '/work.txt'))->status(), 'The source may not have moved.');
    }

    /**
     * And the move the client was entitled to makes it.
     */
    public function testAMoveOfTheVersionTheClientHoldsGoesThrough(): void
    {
        $response = $this->handle(new Request('MOVE', '/work.txt', new Headers([
            'Destination' => '/moved.txt',
            'If-Match' => self::tagOf('first'),
        ])));

        self::assertSame(201, $response->status());
    }

    /**
     * **§13.2.1's second sentence, case by case**: "A server MUST ignore all
     * received preconditions if its response to the same request without
     * those conditions, prior to processing the request content, would have
     * been a status code other than a 2xx (Successful) or 412 (Precondition
     * Failed)." Each of these would have failed for its own reason, and that
     * reason is what the client hears — not a `412` about a tag.
     */
    #[DataProvider('failuresThatComeFirst')]
    public function testAFailureTheMethodWouldHaveAnsweredAnywayComesFirst(Request $request, int $status): void
    {
        self::assertSame($status, $this->handle($request)->status());
    }

    /**
     * @return iterable<string, array{Request, int}>
     */
    public static function failuresThatComeFirst(): iterable
    {
        $tag = new Headers(['If-Match' => '"something else"']);

        yield 'a read of a collection' => [new Request('GET', '/folder', $tag), 405];
        yield 'a read of nothing' => [new Request('GET', '/nowhere', $tag), 404];
        yield 'a write over a collection' => [new Request('PUT', '/folder', $tag, new Body('changed')), 405];
        yield 'a write where the collection above is missing' => [
            new Request('PUT', '/nowhere/deep.txt', $tag, new Body('new')),
            409,
        ];
        yield 'a removal of nothing' => [new Request('DELETE', '/nowhere', $tag), 404];
        yield 'a removal with a Depth this method does not have' => [
            new Request('DELETE', '/folder', new Headers(['If-Match' => '"something else"', 'Depth' => '0'])),
            400,
        ];
        yield 'a copy of nothing' => [
            new Request('COPY', '/nowhere', new Headers(['If-Match' => '"something else"', 'Destination' => '/copy.txt'])),
            404,
        ];
    }

    /**
     * **And the methods the fields do not belong to ignore them.** §13.2.1:
     * "a server MUST ignore the conditional request header fields defined by
     * this specification when received with a request method that does not
     * involve the selection or modification of a selected representation,
     * such as CONNECT, OPTIONS, or TRACE." Every request here carries a
     * condition that could not hold, and none of them is a `412`.
     */
    #[DataProvider('methodsThatDoNotTouchTheRepresentation')]
    public function testAMethodThatTouchesNoRepresentationIgnoresTheConditions(Request $request, int $status): void
    {
        self::assertSame($status, $this->handle($request)->status());
    }

    /**
     * @return iterable<string, array{Request, int}>
     */
    public static function methodsThatDoNotTouchTheRepresentation(): iterable
    {
        yield 'reading properties' => [
            new Request('PROPFIND', '/work.txt', new Headers(['If-Match' => '"something else"', 'Depth' => '0'])),
            207,
        ];
        yield 'writing properties' => [
            new Request(
                'PROPPATCH',
                '/work.txt',
                new Headers(['If-Match' => '"something else"']),
                new Body('<D:propertyupdate xmlns:D="DAV:"><D:set><D:prop><D:displayname>a name</D:displayname></D:prop></D:set></D:propertyupdate>'),
            ),
            207,
        ];
        yield 'making a collection' => [new Request('MKCOL', '/fresh', new Headers(['If-Match' => '*'])), 201];
        yield 'asking what is possible' => [new Request('OPTIONS', '/work.txt', new Headers(['If-Match' => '"something else"'])), 200];
    }

    /**
     * **RFC 4918 §8.5: "The server MUST do authorization checks before
     * checking any HTTP conditional header."** The guard for a write hangs on
     * the seam that also processes the content, so the method asks the same
     * question in front of the conditions — and a client that may not write
     * here hears that, not a `412` about an entity tag it was never allowed
     * to learn.
     *
     * **RFC 4918 Appendix E says what the order is worth.** It tells a client
     * to force an authentication challenge with "a PUT request with an
     * "If-Match" header with a made-up ETag value", and warns that this "might
     * fail to result in an authentication challenge if the server does not
     * test authorization before testing conditionals as is required (see
     * Section 8.5)". The request below is that one, word for word.
     */
    public function testAWriteIsRefusedForWantOfAPrivilegeBeforeAnyConditionIsWeighed(): void
    {
        $response = $this->guarded([])->handle(new Request(
            'PUT',
            '/work.txt',
            new Headers(['If-Match' => '"xxx"']),
            new Body('changed'),
        ));

        self::assertSame(403, $response->status());
    }

    /**
     * And whoever may write there is told about the condition, which is what
     * proves the refusal above is about the privilege rather than about the
     * header being there at all.
     */
    public function testAWriteThatIsAllowedStillHearsTheCondition(): void
    {
        $response = $this->guarded(['work.txt' => ['{DAV:}write-content']])->handle(new Request(
            'PUT',
            '/work.txt',
            new Headers(['If-Match' => '"xxx"']),
            new Body('changed'),
        ));

        self::assertSame(412, $response->status());
    }

    /**
     * The same for a removal, whose guard hangs on the unbind seam — and RFC
     * 3744 §3.10 puts `DAV:unbind` on the collection a member is removed
     * from, which is the question the method asks here.
     */
    public function testARemovalIsRefusedForWantOfAPrivilegeBeforeAnyConditionIsWeighed(): void
    {
        $response = $this->guarded([])->handle(new Request('DELETE', '/work.txt', new Headers(['If-Match' => '"xxx"'])));

        self::assertSame(403, $response->status());
    }

    /**
     * And whoever may remove it hears the condition.
     */
    public function testARemovalThatIsAllowedStillHearsTheCondition(): void
    {
        $response = $this->guarded(['' => ['{DAV:}unbind']])->handle(new Request('DELETE', '/work.txt', new Headers(['If-Match' => '"xxx"'])));

        self::assertSame(412, $response->status());
    }

    /**
     * The same server with access control over it, and Alice signed in.
     *
     * @param array<string, list<string>> $granted What she may do, by path
     */
    private function guarded(array $granted): Server
    {
        $server = $this->server();

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static function (CurrentPrincipalRequested $event): void {
                $event->answerWith('principals/alice');
            },
        );

        (new Acl($server, new ArrayPrivilegeResolver(['/principals/alice' => $granted])))->register(new Report($server));

        return $server;
    }

    /**
     * The tag `MemoryFile` works out for its content, which is how a test
     * names the version that is really there.
     */
    private static function tagOf(string $content): string
    {
        return '"' . md5($content) . '"';
    }

    private static function httpDate(string $moment): string
    {
        return HttpDate::format(new DateTimeImmutable($moment));
    }

    private function handle(Request $request): Response
    {
        return $this->server()->handle($request);
    }

    /**
     * A plain WebDAV server over a collection and four files: one that works
     * its own tag out of its content, one that knows when it changed but has
     * no tag, one that has both, and one that knows neither.
     */
    private function server(): Server
    {
        $changed = new DateTimeImmutable(self::CHANGED);

        $root = (new MemoryCollection(''))
            ->add((new MemoryCollection('folder'))->add(new MemoryFile('inner.txt', 'inner')))
            ->add(new MemoryFile('work.txt', 'first'))
            ->add(new StreamFile('dated.txt', 'body', etag: null, lastModified: $changed))
            ->add(new StreamFile('both.txt', 'body', etag: '"abc"', lastModified: $changed))
            ->add(new StreamFile('bare.txt', 'body', etag: null, lastModified: null));

        $server = new Server(new Tree($root));
        $get = new Get($server);

        $server->onMethod('OPTIONS', (new Options($server))(...));
        $server->onMethod('GET', $get(...));
        $server->onMethod('HEAD', $get(...));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('MKCOL', (new MkCol($server))(...));
        $server->onMethod('PROPFIND', (new PropFind($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));

        return $server;
    }
}
