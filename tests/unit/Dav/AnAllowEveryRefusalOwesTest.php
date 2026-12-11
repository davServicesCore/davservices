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

use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Exception\MethodNotAllowed;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from R-HTTP-11 and RFC 9110 §15.5.6.
 *
 * **"The origin server MUST generate an Allow header field in a 405 response
 * containing a list of the target resource's currently supported methods."**
 * The core memo has said it in nearly the same words for three generations:
 * RFC 2616 §10.4.6, "The response MUST include an Allow header containing a
 * list of valid methods for the requested resource"; RFC 7231 §7.4.1, "An
 * origin server MUST generate an Allow field in a 405 (Method Not Allowed)
 * response and MAY do so in any other response" — the word "header" is
 * RFC 9110's addition; and §10.2.1 here, which repeats that sentence and
 * adds what the field is for: "The purpose of this field is strictly to
 * inform the recipient of valid request methods associated with the
 * resource."
 *
 * This library sent it on no `405` at all, while two of its own files said it
 * did — {@see \DavServices\Exception\MethodNotAllowed} promises it in so many
 * words, "The server adds the `Allow` header, because only it knows what the
 * resource does accept", and `src/davservices/Exception/README.md` draws the
 * same boundary. R-HTTP-11 is where the gap was recorded: it asked for
 * `Allow` on `OPTIONS` and named it nowhere else, and `OPTIONS` was the one
 * answer that had it.
 *
 * **Who carries the duty.** "The origin server MUST generate" — not the
 * method, which is why this is asked of {@see Server} rather than of the four
 * handlers that raise the refusal. A plugin may raise it before any method
 * runs ({@see testARefusalRaisedBeforeTheMethodIsGivenTheListToo}), and then
 * there is no method to have done it.
 *
 * **What the list holds: every method this server has a handler for, minus
 * the token that was just refused.** §10.2.1 puts the definition there — "The
 * actual set of allowed methods is defined by the origin server at the time
 * of each request" — and the one thing the server knows as a fact at that
 * moment is the refusal it is sending.
 *
 * Two readings were rejected at the text. **The whole list unchanged**, as
 * `OPTIONS` answers it: refused because §15.5.6 says the method is "known by
 * the origin server but not supported by the target resource", and a message
 * whose status line says `405` while its `Allow` names the method contradicts
 * itself. **A list built from the node** — drop `GET` and `PUT` for a
 * collection, `MKCOL` for anything that exists: refused because the
 * determination §9.1 leaves to the resource ("each resource determines for
 * itself whether those semantics are implemented or allowed") is one no node
 * in this library can be asked, so the server would be answering for code it
 * does not own. {@see \DavServices\Plugin\Browser} is the shipped
 * counter-example: it answers a collection `GET` at the seam before the
 * method, and a list built from the node would advertise against a
 * configuration that does support it — the opposite of informing the
 * recipient of valid request methods.
 *
 * So the list is honest about one method and unchanged about the rest. `HEAD`
 * stays in the `Allow` of a `GET` that was refused for a collection, even
 * though the same handler answers both and would refuse it for the same
 * reason: that is a conclusion about a handler's code, and the server draws
 * none.
 */
#[CoversClass(Server::class)]
final class AnAllowEveryRefusalOwesTest extends TestCase
{
    /**
     * Every `405` this library can send, from the four places that raise one:
     * `GET` and `HEAD` on a collection, `PUT` over one, and `MKCOL` on a path
     * that is taken. `MKCALENDAR`'s is asked of the method's own test, where
     * the CalDAV layer is.
     */
    #[DataProvider('refusalsOfAMethod')]
    public function testEveryRefusalOfAMethodNamesWhatIsAllowed(Request $request): void
    {
        $response = $this->server()->handle($request);

        self::assertSame(405, $response->status());
        self::assertTrue(
            $response->headers()->has('Allow'),
            'RFC 9110 §15.5.6: the origin server MUST generate an Allow header field in a 405 response.',
        );
        self::assertNotContains(
            $request->method(),
            explode(', ', $response->headers()->first('Allow') ?? ''),
            'The status line says this method is not allowed here; the list may not say it is.',
        );
    }

    /**
     * @return iterable<string, array{Request}>
     */
    public static function refusalsOfAMethod(): iterable
    {
        yield 'GET on a collection' => [new Request('GET', '/folder')];
        yield 'HEAD on a collection' => [new Request('HEAD', '/folder')];
        yield 'PUT over a collection' => [new Request('PUT', '/folder', body: new Body('changed'))];
        yield 'MKCOL on a path that is taken' => [new Request('MKCOL', '/file.txt')];
    }

    /**
     * And what is left is the rest of the server, in the order the handlers
     * were registered and separated the way §10.2.1 writes its own example,
     * "Allow: GET, HEAD, PUT".
     */
    public function testWhatIsLeftIsEveryOtherMethodTheServerHas(): void
    {
        $response = $this->server()->handle(new Request('GET', '/folder'));

        self::assertSame('OPTIONS, HEAD, PUT, DELETE, MKCOL, PROPFIND', $response->headers()->first('Allow'));
    }

    /**
     * **"and MAY do so in any other response"** (§10.2.1) — a permission this
     * server does not take. An `Allow` on an answer nobody refused would
     * invite a client to read the field as the resource's inventory, which is
     * the one thing §15.5.6 ties it to a `405` for.
     */
    #[DataProvider('answersThatRefuseNoMethod')]
    public function testNoOtherAnswerNamesThem(Request $request, int $status): void
    {
        $response = $this->server()->handle($request);

        self::assertSame($status, $response->status());
        self::assertFalse($response->headers()->has('Allow'));
    }

    /**
     * @return iterable<string, array{Request, int}>
     */
    public static function answersThatRefuseNoMethod(): iterable
    {
        yield 'a file that was fetched' => [new Request('GET', '/file.txt'), 200];
        yield 'a collection that was made' => [new Request('MKCOL', '/folder/inner'), 201];
        yield 'a path that is not there' => [new Request('GET', '/nowhere'), 404];
        yield 'a method nobody registered' => [new Request('REPORT', '/folder'), 501];
        yield 'properties that were read' => [
            new Request('PROPFIND', '/file.txt', headers: new Headers(['Depth' => '0'])),
            207,
        ];
    }

    /**
     * The one answer that is asked for them still carries them, whole. This
     * is the contrast that gives the rule above its meaning: the field is not
     * being withheld, it is being sent where it is owed.
     */
    public function testTheAnswerThatIsAskedForThemStillHasThem(): void
    {
        $response = $this->server()->handle(new Request('OPTIONS', '/folder'));

        self::assertSame(200, $response->status());
        self::assertSame('OPTIONS, GET, HEAD, PUT, DELETE, MKCOL, PROPFIND', $response->headers()->first('Allow'));
    }

    /**
     * **A refusal a plugin answered with is given the list too.** Nothing in
     * §15.5.6 asks who built the `405`, and a plugin that refuses by
     * answering rather than by raising would otherwise send the one answer
     * this server never corrects.
     */
    public function testARefusalAPluginAnsweredWithIsGivenTheListToo(): void
    {
        $events = new EventEmitter();

        $events->on(BeforeMethod::class, static function (BeforeMethod $event): void {
            $event->answerWith(new Response(405));
        });

        $response = $this->server($events)->handle(new Request('DELETE', '/folder'));

        self::assertSame('OPTIONS, GET, HEAD, PUT, MKCOL, PROPFIND', $response->headers()->first('Allow'));
    }

    /**
     * **And one it raised before the method, where no method ran at all.**
     * This is the path that settles where the duty lives: there is no handler
     * here to have discharged it.
     */
    public function testARefusalRaisedBeforeTheMethodIsGivenTheListToo(): void
    {
        $events = new EventEmitter();

        $events->on(BeforeMethod::class, static function (): void {
            throw new MethodNotAllowed('Not on this resource.');
        });

        $response = $this->server($events)->handle(new Request('PROPFIND', '/folder'));

        self::assertSame(405, $response->status());
        self::assertSame('OPTIONS, GET, HEAD, PUT, DELETE, MKCOL', $response->headers()->first('Allow'));
    }

    /**
     * **A refusal that already names them keeps what it said.** The set is
     * "defined by the origin server at the time of each request" (§10.2.1),
     * and a plugin registered on this server is part of it — one that knows
     * the resource may say something the server cannot. What the server adds
     * is the floor, not the ceiling.
     */
    public function testARefusalThatAlreadyNamesThemIsLeftAlone(): void
    {
        $events = new EventEmitter();

        $events->on(BeforeMethod::class, static function (BeforeMethod $event): void {
            $event->answerWith(new Response(405, new Headers(['Allow' => 'REPORT'])));
        });

        $response = $this->server($events)->handle(new Request('DELETE', '/folder'));

        self::assertSame('REPORT', $response->headers()->first('Allow'));
    }

    /**
     * **"An empty Allow field value indicates that the resource allows no
     * methods, which might occur in a 405 response if the resource has been
     * temporarily disabled by configuration."** §10.2.1 writes the empty
     * value into the field's own definition, so a server whose only handler
     * is the one just refused sends the field empty rather than not at all —
     * the MUST is about generating it, and "no methods" is an answer.
     */
    public function testTheListIsEmptyWhereTheServerHasNothingElse(): void
    {
        $server = new Server(new Tree((new MemoryCollection(''))->add(new MemoryCollection('folder'))));

        $server->onMethod('GET', (new Get($server))(...));

        $response = $server->handle(new Request('GET', '/folder'));

        self::assertSame(405, $response->status());
        self::assertTrue($response->headers()->has('Allow'));
        self::assertSame('', $response->headers()->first('Allow'));
    }

    /**
     * **The token struck off the list is the one that arrived.** "The method
     * token is case-sensitive because it might be used as a gateway to
     * object-based systems with case-sensitive method names" (§9.1), so
     * `propfind` is not `PROPFIND` and a refusal of the one says nothing
     * about the other. The list keeps all seven.
     */
    public function testTheTokenStruckOffIsTheOneThatArrived(): void
    {
        $events = new EventEmitter();

        $events->on(BeforeMethod::class, static function (): void {
            throw new MethodNotAllowed('Not on this resource.');
        });

        $response = $this->server($events)->handle(new Request('propfind', '/folder'));

        self::assertSame('OPTIONS, GET, HEAD, PUT, DELETE, MKCOL, PROPFIND', $response->headers()->first('Allow'));
    }

    /**
     * A plain WebDAV server over a collection holding a file, and a file
     * beside it. The seven handlers are registered in the order `Allow`
     * repeats, and `GET` and `HEAD` share one, as {@see Get} is meant to be
     * registered.
     */
    private function server(?EventEmitter $events = null): Server
    {
        $root = (new MemoryCollection(''))
            ->add(new MemoryCollection('folder'))
            ->add(new MemoryFile('file.txt', 'hello'));

        $server = new Server(new Tree($root), $events);
        $get = new Get($server);

        $server->onMethod('OPTIONS', (new Options($server))(...));
        $server->onMethod('GET', $get(...));
        $server->onMethod('HEAD', $get(...));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('MKCOL', (new MkCol($server))(...));
        $server->onMethod('PROPFIND', (new PropFind($server))(...));

        return $server;
    }
}
