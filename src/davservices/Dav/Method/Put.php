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
use DavServices\Dav\Event\AfterCreateFile;
use DavServices\Dav\Event\AfterWriteContent;
use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Event\BeforeCreateFile;
use DavServices\Dav\Event\BeforeWriteContent;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\IFile;
use DavServices\Dav\Precondition\HttpConditions;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Conflict;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\MethodNotAllowed;
use DavServices\Exception\PayloadTooLarge;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\Path;

/**
 * Answers `PUT`: the content a client sends becomes the content of a file.
 *
 * The status says which of two things happened, and clients act on the
 * difference: `201` where the file was created, `204` where one that was
 * already there was replaced. A client told the wrong one writes the wrong
 * thing into its own cache.
 *
 * Two refusals are worth more than they cost.
 *
 * **A `PUT` carrying `Content-Range` is refused** (R-DAV-09). A server that
 * ignores that header writes the *part* as though it were the whole file, and
 * nothing in the exchange tells the client that the rest is gone. There is no
 * safe way to guess what was meant, so nothing is guessed.
 *
 * **A `PUT` into a collection that is not there is a `409`** (RFC 4918
 * §9.7.1), never a quiet creation of the ancestors: that is how one typo
 * becomes a tree of empty folders.
 *
 * Everything that can refuse the request is decided **before the body is
 * touched**. The interim `100 Continue` of R-HTTP-09 is the web server's to
 * send, but its whole purpose is that a client need not upload a gigabyte to
 * be told the write was never going to be allowed.
 *
 * Registered like any other method:
 *
 *     $put = new Put($server);
 *     $server->onMethod('PUT', $put(...));
 */
final class Put
{
    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Writes the body to the path, creating the file where there is none.
     *
     * @throws BadRequest If the request claims to carry part of a file
     * @throws MethodNotAllowed If the path names a collection
     * @throws Conflict If the collection it would go in is not there
     * @throws PayloadTooLarge If the body weighs more than this server takes
     */
    public function __invoke(Request $request): Response
    {
        // R-DAV-09: refused before anything else, because the alternative is
        // to write a part of a file over the whole of one.
        if ($request->headers()->has('Content-Range')) {
            throw new BadRequest('A PUT carrying Content-Range is not answered here.');
        }

        $path = $this->server->path($request);
        $existing = $this->existing($path);

        return $existing === null
            ? $this->create($path, $request)
            : $this->replace($path, $existing, $request);
    }

    /**
     * The file that is already at the path, or null where there is none.
     *
     * @throws IHttpFailure If whoever is asking may not write that content
     * @throws MethodNotAllowed If something is there that is no file
     */
    private function existing(string $path): ?IFile
    {
        if (!$this->server->tree()->exists($path)) {
            return null;
        }

        $node = $this->server->tree()->node($path);

        if ($node instanceof IFile) {
            return $node;
        }

        // **RFC 4918 §8.1 before §9.7.2.** "Servers MUST return authorization
        // errors in preference to other errors", and this `405` is one of
        // those others — a weaker one than most, because §9.7.2 only permits
        // it: "A PUT request to an existing collection MAY be treated as an
        // error (405 Method Not Allowed)." A permission does not outrank a
        // MUST, so what §8.1 settles is when the choice may be shown.
        //
        // **The pair was the leak.** A `PUT` to a path holding a file the
        // asker may not write is refused `403` at the write seam below; the
        // same `PUT` to a path holding a collection answered `405`, and
        // comparing the two told a stranger which kind of thing is there.
        //
        // Asked as {@see PrivilegeNeeded} rather than at the write seam,
        // because the seam is where content is written: a listener there
        // validates the body, and one of them delivers scheduling messages.
        // Nothing is written here, so nothing is told that it will be.
        $refusal = $this->server->events()->emit(
            new PrivilegeNeeded($path, '{DAV:}write-content'),
        )->refusal();

        throw $refusal ?? new MethodNotAllowed('A collection cannot be written over.');
    }

    /**
     * @throws Conflict If the collection it would go in is not there
     * @throws PayloadTooLarge If the body weighs more than this server takes
     */
    private function create(string $path, Request $request): Response
    {
        [$parentPath, $name] = Path::split($path);

        // **RFC 4918 §8.1 before §9.7.1.** "Servers MUST return
        // authorization errors in preference to other errors", and the
        // conflict below is one of those others. The two answers together
        // were the leak: a request into a collection that is there and may
        // not be bound into is refused `403`, and the same request into a
        // collection that is not there was answered `409` — **so comparing
        // them told a stranger which of the two it was.** That is §8.1's own
        // example with a different pair of codes.
        //
        // Each sentence keeps its own case. Whoever may not bind hears `403`
        // either way; whoever may bind and finds nothing there still hears
        // §9.7.1's `409`, which is the honest answer to the request they
        // were allowed to make.
        $this->server->events()->emit(new BeforeBind($path));

        $parent = $this->server->tree()->collectionAt($parentPath);

        // **The ceiling of R-HTTP-12 goes in front of the conditions below.** A
        // body past it is a failure this server can see without processing the
        // content, and RFC 9110 §13.2.1 does not leave that order open: a
        // server "MUST ignore all received preconditions if its response to the
        // same request without those conditions, prior to processing the request
        // content, would have been a status code other than a 2xx (Successful)
        // or 412 (Precondition Failed)". A `413` is neither of those. Reading
        // the stream is what weighs it, because {@see \DavServices\Http\Body}
        // takes one byte more than the ceiling allows and no more.
        $content = $request->body()->stream($this->server->maximumUploadBytes());

        // **RFC 9110 §13.2.1**, after the checks of this method and before it
        // acts. The `409` above goes first, as that section asks — "failures
        // that can be detected before significant processing occurs take
        // precedence over the evaluation of preconditions" — and nothing is
        // bound here yet, which is what makes `If-None-Match: *` the
        // create-only request §13.1.2 describes: it "can also be used with a
        // value of "*" to prevent an unsafe request method (e.g., PUT) from
        // inadvertently modifying an existing representation of the target
        // resource when the client believes that the resource does not have a
        // current representation". **Nothing is passed for RFC
        // 4918 §8.5's sake**, because the bind seam above has already asked
        // whoever guards this path.
        HttpConditions::answerWhereTheyDecide($request, null);

        $event = $this->server->events()->emit(new BeforeCreateFile($path, $content));
        $etag = $parent->createFile($name, $event->content());

        $this->server->tree()->forget($parentPath);
        $this->server->events()->emit(new AfterCreateFile($path));
        $this->server->events()->emit(new AfterBind($path));

        return $this->answer(201, $etag);
    }

    private function replace(string $path, IFile $file, Request $request): Response
    {
        // The ceiling first, for the reason {@see self::create()} gives: §13.2.1
        // puts a refusal that needs no processing in front of a precondition.
        $content = $request->body()->stream($this->server->maximumUploadBytes());

        // **RFC 9110 §13.2.1 again, and RFC 4918 §8.5 with it.** The write
        // seam below is where the content is processed — a listener validates
        // the object, and {@see \DavServices\Plugin\Scheduling} delivers
        // what a write puts out — so the conditions are weighed in front of
        // it, "just before it would process the request content". That seam
        // is also where the authorisation for this write hangs, and §8.5 has
        // it the other way round: "The server MUST do authorization checks
        // before checking any HTTP conditional header." So the same question
        // {@see self::existing()} asks for the collection case is asked here,
        // and only where a condition was really attached.
        HttpConditions::answerWhereTheyDecide(
            $request,
            $file,
            fn (): ?IHttpFailure => $this->server->events()->emit(
                new PrivilegeNeeded($path, '{DAV:}write-content'),
            )->refusal(),
        );

        $event = $this->server->events()->emit(new BeforeWriteContent($path, $content));
        $etag = $file->put($event->content());

        $this->server->tree()->forget($path);
        $this->server->events()->emit(new AfterWriteContent($path));

        return $this->answer(204, $etag);
    }

    /**
     * A backend that cannot say what it stored is the ordinary case. Inventing
     * an entity tag would be worse than sending none: a client believes it,
     * and then never notices the file changing underneath.
     */
    private function answer(int $status, ?string $etag): Response
    {
        $response = new Response($status);

        return $etag === null ? $response : $response->withHeader('ETag', $etag);
    }
}
