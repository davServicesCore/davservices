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

use DateTimeInterface;
use DavServices\Dav\Event\RepresentationRequested;
use DavServices\Dav\IFile;
use DavServices\Dav\Precondition\HttpConditions;
use DavServices\Dav\Server;
use DavServices\Exception\MethodNotAllowed;
use DavServices\Exception\RangeNotSatisfiable;
use DavServices\Http\ByteRange;
use DavServices\Http\HttpDate;
use DavServices\Http\Request;
use DavServices\Http\Response;

/**
 * Answers `GET` and `HEAD`: the content of a file, or part of it.
 *
 * Two things this method is careful not to do.
 *
 * **It never reads a file to send it.** What the node hands over is what goes
 * out, stream and all (R-TREE-02), and a range is served from that same stream
 * by telling the answer where its part ends. A server that read files into
 * strings would fall over on the first large one rather than the tenth.
 *
 * **`HEAD` answers exactly as `GET` does, minus the body** (R-HTTP-10).
 * Clients use it to check a length or an entity tag before committing to a
 * transfer, and one that got different headers from the two would either
 * transfer needlessly or refuse to transfer at all. The same code answers
 * both, and the body is dropped at the end.
 *
 * Registered like any other method:
 *
 *     $get = new Get($server);
 *     $server->onMethod('GET', $get(...));
 *     $server->onMethod('HEAD', $get(...));
 */
final class Get
{
    public function __construct(private readonly Server $server)
    {
    }

    /**
     * Answers the request, whole or in part, with or without a body.
     *
     * @throws MethodNotAllowed If the path names a collection rather than a file
     */
    public function __invoke(Request $request): Response
    {
        $path = $this->server->path($request);
        $node = $this->server->tree()->node($path);

        if (!$node instanceof IFile) {
            // It is there, so this is no `404`; `GET` simply does not apply to
            // it while nothing is registered to make a page out of it.
            throw new MethodNotAllowed('A collection cannot be fetched.');
        }

        $node = $this->chosenRepresentation($request, $node, $path);

        // **RFC 9110 §13.2.1 puts the conditions here**, after the checks of
        // the method and before it acts: "a recipient cache or origin server
        // MUST evaluate received request preconditions after it has
        // successfully performed its normal request checks and just before it
        // would process the request content (if any) or perform the action
        // associated with the request method." The `405` above is one of the
        // failures the same section lets go first — "failures that can be
        // detected before significant processing occurs take precedence over
        // the evaluation of preconditions" — and the range below is §13.2.2's
        // fifth step, after the four weighed here.
        $held = HttpConditions::answerWhereTheyDecide($request, $node);

        if ($held !== null) {
            return $held;
        }

        $response = $this->describe($node, new Response(200))
            ->withHeader('Accept-Ranges', 'bytes');

        $response = $this->send($node, $request, $response);

        return $request->method() === 'HEAD' ? $response->withBody(null) : $response;
    }

    /**
     * **Which representation of the file goes out** (RFC 9110 §12).
     *
     * Content negotiation is not this method's business and cannot be: what a
     * `text/vcard` of one version converts into is CardDAV's knowledge, and
     * what an image scales down to is somebody else's. So the question is
     * asked, and whatever is offered is described, conditioned and ranged
     * below as if the tree had held it — which is the whole reason the seam is
     * a file rather than an answer.
     *
     * **It is asked before the preconditions are weighed**, because RFC 9110
     * §8.8.3 makes an entity tag "the current entity tag for the selected
     * representation" — one way of having several being "content negotiation
     * resulting in multiple representations being valid at the same time". A
     * `304` owed to the stored octets would be the wrong answer to a client
     * holding a converted body.
     */
    private function chosenRepresentation(Request $request, IFile $file, string $path): IFile
    {
        $asked = new RepresentationRequested($request, $file, $path);

        return $this->server->events()->emit($asked)->representation() ?? $file;
    }

    /**
     * What the node can say about itself, and nothing it cannot.
     *
     * A backend that does not know the length, the type or the entity tag of
     * what it holds is the ordinary case rather than the odd one. What it
     * cannot say is left out rather than invented: a wrong entity tag is worse
     * than none at all, because a client will believe it.
     */
    private function describe(IFile $file, Response $response): Response
    {
        $response = self::withField($response, 'Content-Type', $file->contentType());
        $response = self::withField($response, 'ETag', $file->etag());

        return self::withField($response, 'Last-Modified', self::httpDate($file->lastModified()));
    }

    /**
     * The field, where there is anything to say.
     */
    private static function withField(Response $response, string $field, ?string $value): Response
    {
        return $value === null ? $response : $response->withHeader($field, $value);
    }

    /**
     * The content, whole or in part.
     *
     * @throws RangeNotSatisfiable If the range asks for bytes the file has not
     */
    private function send(IFile $file, Request $request, Response $response): Response
    {
        $size = $file->contentLength();

        // Without a length there is nothing to measure a range against, and
        // nothing to promise either: the whole file goes out, and the client
        // is told neither how long it is nor that part of it was possible.
        if ($size === null) {
            return $response->withBody($file->get());
        }

        $header = self::rangeAskedFor($request, $file);

        if (!self::isSatisfiable($header, $size)) {
            // RFC 9110 §15.5.17: say how long the file really is, so that the
            // client can ask again for something that is there. Only this
            // method knows the size, which is why the refusal becomes an
            // answer here rather than at the server.
            return $response
                ->withStatus(416)
                ->withHeader('Content-Range', sprintf('bytes */%d', $size));
        }

        $range = ByteRange::parse($header, $size);

        if ($range === null) {
            return $response
                ->withBody($file->get())
                ->withHeader('Content-Length', (string) $size);
        }

        return $response
            ->withStatus(206)
            ->withBody(self::from($file, $range->start(), $range->length()), $range->length())
            ->withHeader('Content-Length', (string) $range->length())
            ->withHeader('Content-Range', $range->contentRange());
    }

    /**
     * The range this request asks for, where it asks for one that still holds.
     *
     * **RFC 9110 §13.2.2's fifth step**: "When the method is GET and both
     * Range and If-Range are present, evaluate the If-Range precondition: * if
     * true and the Range is applicable to the selected representation, respond
     * 206 (Partial Content) * otherwise, ignore the Range header field and
     * respond 200 (OK)". Ignoring it is taken at its word here: a range that
     * did not survive its validator is dropped before anything is measured
     * against it, so what the lines below build is the whole representation —
     * neither a `416` for a range nobody was going to be served, nor the `412`
     * that §13.1.5 exists to spare the client.
     *
     * **The field is read only where a `Range` was really sent.** That is what
     * §13.1.5 asks for — "A server MUST ignore an If-Range header field
     * received in a request that does not contain a Range header field" — and
     * it is also what keeps an ordinary read from costing the backend a second
     * entity tag nobody asked it for. The length is settled before this is
     * reached, which is the other half of the same paragraph: "An origin
     * server MUST ignore an If-Range header field received in a request for a
     * target resource that does not support Range requests."
     */
    private static function rangeAskedFor(Request $request, IFile $file): ?string
    {
        $header = $request->headers()->first('Range');

        if ($header === null) {
            return null;
        }

        return HttpConditions::rangeStillApplies($request, $file->etag()) ? $header : null;
    }

    /**
     * Is there anything to send for this range?
     *
     * The refusal of an unsatisfiable range is a status this method has to
     * dress with the length of the file, so it is asked as a question here
     * rather than caught as a failure in the middle of building an answer.
     */
    private static function isSatisfiable(?string $header, int $size): bool
    {
        try {
            ByteRange::parse($header, $size);
        } catch (RangeNotSatisfiable) {
            return false;
        }

        return true;
    }

    /**
     * The part of the file a range names.
     *
     * A stream is wound forward and left as it is — where it ends is on the
     * answer, so that serving part of a recording costs no more than serving
     * part of a note. A string is cut to size here, because there is nothing
     * to be saved by carrying the rest of it around.
     *
     * @return resource|string
     */
    private static function from(IFile $file, int $start, int $length): mixed
    {
        $content = $file->get();

        if (is_string($content)) {
            return substr($content, $start, $length);
        }

        fseek($content, $start);

        return $content;
    }

    /**
     * The date of RFC 9110 §5.6.7, or nothing where the backend cannot say
     * when the file last changed.
     */
    private static function httpDate(?DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : HttpDate::format($moment);
    }
}
