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

namespace DavServices\Tests\Unit\Http;

use DavServices\CalDav\Limits;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\BadRequest;
use DavServices\Exception\PayloadTooLarge;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Test list for R-HTTP-12: the two ceilings, and the number past them.
 *
 * R-HTTP-12 asks for configurable ceilings on request bodies, "getrennt nach
 * XML und Ressourcen-Upload", and gives both the `413`. Measured on `da0fa2c`:
 * a `PROPFIND` of 1 048 692 bytes against a ceiling of 1 048 576 answered
 * `400`, and a `PUT` of five mebibytes answered `201` — there was no upload
 * ceiling to pass.
 *
 * **Which number a ceiling owes is RFC 9110 §15.5.14's to say**, and it says
 * it of this exact fact: 413 "indicates that the server is refusing to process
 * a request because the request content is larger than the server is willing
 * or able to process". That is what a ceiling is for, and R-HTTP-12 names the
 * same code.
 *
 * **The depth cap keeps the `400`**, because that sentence is about content
 * that is *larger*, and a document of two kilobytes nested a hundred and
 * twenty deep is not larger — it is shaped in a way this server will not walk.
 * RFC 4918 §20.2 covers it instead, where a server facing a denial-of-service
 * "MAY use a 400-level status request such as 400 (Bad Request) and indicate
 * why the request was refused". The element cap goes the other way: ten
 * thousand elements *are* more content than this server is willing to process,
 * however few bytes they take.
 *
 * **The ceiling is weighed before a precondition**, which RFC 9110 §13.2.1
 * requires rather than suggests: "A server MUST ignore all received
 * preconditions if its response to the same request without those conditions,
 * prior to processing the request content, would have been a status code other
 * than a 2xx (Successful) or 412 (Precondition Failed)." A `413` is neither, so
 * an `If-Match` that would fail does not get to answer first.
 *
 * Refused: an XML body past the ceiling, one past the element cap, an upload
 * past its own, and an `MKCOL` body too large to be a media-type question.
 * Not refused: everything under a ceiling, an upload where a deployment lifted
 * the ceiling, and a document that is merely deep.
 */
#[CoversClass(Reader::class)]
#[CoversClass(Body::class)]
#[CoversClass(Server::class)]
#[CoversClass(Put::class)]
final class APayloadNobodyCalledTooLargeTest extends TestCase
{
    private const DOCUMENT = '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>';

    public function testAnXmlBodyPastItsCeilingIsTooLargeRatherThanBad(): void
    {
        $response = $this->serverWithAnXmlCeilingOf(32)->handle(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body(self::DOCUMENT),
        ));

        self::assertSame(413, $response->status());
    }

    public function testUnderTheCeilingTheBodyIsStillRead(): void
    {
        $response = $this->serverWithAnXmlCeilingOf(strlen(self::DOCUMENT))->handle(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body(self::DOCUMENT),
        ));

        self::assertSame(207, $response->status());
    }

    public function testPastTheByteCeilingTheReaderSaysTooLarge(): void
    {
        $refusal = $this->refusalOfParsing(new Reader(maximumBytes: 32), self::DOCUMENT);

        self::assertInstanceOf(PayloadTooLarge::class, $refusal);
        self::assertSame(413, $refusal->status());
    }

    public function testPastTheElementCeilingTheReaderSaysTooLarge(): void
    {
        $refusal = $this->refusalOfParsing(new Reader(maximumElements: 3), '<a><b/><c/><d/></a>');

        self::assertInstanceOf(PayloadTooLarge::class, $refusal);
        self::assertSame(413, $refusal->status());
    }

    /**
     * The ceiling belongs to the read (R-HTTP-12), so whoever reads a body
     * before the reader does has to be able to ask where it is. A second copy
     * of the figure would be a second figure to keep right, and a reader built
     * with a ceiling of its own would be read against the wrong one.
     */
    public function testTheReaderSaysWhichCeilingItWasGiven(): void
    {
        self::assertSame(64, (new Reader(maximumBytes: 64))->maximumBytes());
        self::assertSame(Reader::DEFAULT_MAXIMUM_BYTES, (new Reader())->maximumBytes());
    }

    /**
     * The one cap that is not about an amount of content, and the one that
     * keeps the number it had.
     */
    public function testPastTheDepthCeilingTheReaderStillSaysBadRequest(): void
    {
        $refusal = $this->refusalOfParsing(new Reader(maximumDepth: 3), '<a><b><c><d/></c></b></a>');

        self::assertInstanceOf(BadRequest::class, $refusal);
        self::assertSame(400, $refusal->status());
    }

    public function testAnUploadPastTheCeilingIsTooLarge(): void
    {
        $response = $this->serverWithAnUploadCeilingOf(16)->handle(
            new Request('PUT', '/huge.txt', body: new Body(str_repeat('y', 64))),
        );

        self::assertSame(413, $response->status());
    }

    public function testNothingIsWrittenPastTheUploadCeiling(): void
    {
        $root = $this->root();

        $this->serverFor($root, maximumUploadBytes: 16)->handle(
            new Request('PUT', '/huge.txt', body: new Body(str_repeat('y', 64))),
        );

        self::assertFalse($root->hasChild('huge.txt'), 'The file was created from a body nobody accepted.');
    }

    public function testAReplacementPastTheCeilingLeavesTheFileAsItWas(): void
    {
        $root = $this->root();
        $file = new MemoryFile('work.ics', 'a meeting');
        $root->add($file);

        $response = $this->serverFor($root, maximumUploadBytes: 16)->handle(
            new Request('PUT', '/work.ics', body: new Body(str_repeat('y', 64))),
        );

        self::assertSame(413, $response->status());
        self::assertSame('a meeting', $file->get());
    }

    public function testAnUploadUnderTheCeilingIsWritten(): void
    {
        $root = $this->root();

        $response = $this->serverFor($root, maximumUploadBytes: 64)->handle(
            new Request('PUT', '/small.txt', body: new Body('a note')),
        );

        self::assertSame(201, $response->status());
        self::assertTrue($root->hasChild('small.txt'));
    }

    /**
     * A deployment that serves films has to be able to lift the ceiling, and
     * `null` is how it says so.
     */
    public function testWithoutACeilingAnUploadOfAnySizeIsWritten(): void
    {
        $root = $this->root();

        $response = $this->serverFor($root, maximumUploadBytes: null)->handle(
            new Request('PUT', '/film.bin', body: new Body(str_repeat('y', 2048))),
        );

        self::assertSame(201, $response->status());
        self::assertTrue($root->hasChild('film.bin'));
    }

    /**
     * RFC 9110 §13.2.1: a failure detectable before the content is processed
     * takes precedence over the evaluation of preconditions. Without the
     * oversized body this request would have answered `412`.
     */
    public function testTheCeilingAnswersBeforeAConditionThatWouldFail(): void
    {
        $root = $this->root()->add(new MemoryFile('work.ics', 'a meeting'));

        $response = $this->serverFor($root, maximumUploadBytes: 16)->handle(new Request(
            'PUT',
            '/work.ics',
            new Headers(['If-Match' => '"nothing like it"']),
            new Body(str_repeat('y', 64)),
        ));

        self::assertSame(413, $response->status());
    }

    /**
     * The same order on the other path of the method: nothing is there yet, so
     * an `If-Match` fails as RFC 9110 §13.1.1 says it must — and the ceiling
     * still answers first.
     */
    public function testTheCeilingAnswersBeforeAConditionOnAPathWithNothingThere(): void
    {
        $response = $this->serverWithAnUploadCeilingOf(16)->handle(new Request(
            'PUT',
            '/nothing-yet.txt',
            new Headers(['If-Match' => '"nothing like it"']),
            new Body(str_repeat('y', 64)),
        ));

        self::assertSame(413, $response->status());
    }

    public function testTheSameConditionStillAnswersWhereTheBodyFits(): void
    {
        $root = $this->root()->add(new MemoryFile('work.ics', 'a meeting'));

        $response = $this->serverFor($root, maximumUploadBytes: 64)->handle(new Request(
            'PUT',
            '/work.ics',
            new Headers(['If-Match' => '"nothing like it"']),
            new Body('a shorter meeting'),
        ));

        self::assertSame(412, $response->status());
    }

    /**
     * R-HTTP-12 asks for the two ceilings separately, and a deployment that
     * takes small uploads may still take a large report.
     */
    public function testTheXmlCeilingAndTheUploadCeilingAreTwoCeilings(): void
    {
        $root = $this->root()->add(new MemoryFile('work.ics', 'a meeting'));
        $server = $this->serverFor($root, maximumUploadBytes: 16, maximumXmlBytes: 1024);

        $read = $server->handle(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body(self::DOCUMENT),
        ));

        $written = $server->handle(new Request('PUT', '/other.txt', body: new Body(str_repeat('y', 64))));

        self::assertSame(207, $read->status(), 'The upload ceiling was applied to an XML body.');
        self::assertSame(413, $written->status());
    }

    /**
     * The figure has to come from somewhere, and this library already calls
     * ten mebibytes a resource: `CalDav\Limits` advertises it as
     * `CALDAV:max-resource-size` under RFC 4791 §5.2.5. Two ceilings on the
     * same upload that disagree would refuse with one number what the other
     * promised to take.
     */
    public function testTheDefaultUploadCeilingIsWhatTheHouseCallsAResource(): void
    {
        self::assertSame(Limits::SIZE, Server::DEFAULT_MAXIMUM_UPLOAD_BYTES);
    }

    /**
     * A deployment that says nothing is the one the default is for, and the
     * figure alone proves nothing about the server that was never told it.
     */
    public function testAServerNobodyConfiguredCarriesTheCeilingAnyway(): void
    {
        self::assertSame(
            Server::DEFAULT_MAXIMUM_UPLOAD_BYTES,
            (new Server(new Tree($this->root())))->maximumUploadBytes(),
        );
    }

    /**
     * `MKCOL` turns what the reader refuses into a `415`, because RFC 4918
     * §9.3 makes a body the server does not understand a media-type question.
     * A body it understands and will not store is not that question.
     */
    public function testAnOversizedMkcolBodyIsNotAMediaTypeProblem(): void
    {
        $root = $this->root();
        $server = $this->serverFor($root, maximumXmlBytes: 32);
        $server->onMethod('MKCOL', (new MkCol($server))(...));

        $response = $server->handle(new Request(
            'MKCOL',
            '/made',
            body: new Body('<d:mkcol xmlns:d="DAV:"><d:set><d:prop/></d:set></d:mkcol>'),
        ));

        self::assertSame(413, $response->status());
    }

    private function root(): MemoryCollection
    {
        return new MemoryCollection('');
    }

    private function serverWithAnXmlCeilingOf(int $bytes): Server
    {
        return $this->serverFor($this->root()->add(new MemoryFile('work.ics', 'a meeting')), maximumXmlBytes: $bytes);
    }

    private function serverWithAnUploadCeilingOf(int $bytes): Server
    {
        return $this->serverFor($this->root(), maximumUploadBytes: $bytes);
    }

    private function serverFor(
        MemoryCollection $root,
        ?int $maximumUploadBytes = Server::DEFAULT_MAXIMUM_UPLOAD_BYTES,
        int $maximumXmlBytes = Reader::DEFAULT_MAXIMUM_BYTES,
    ): Server {
        $server = new Server(
            new Tree($root),
            reader: new Reader(maximumBytes: $maximumXmlBytes),
            maximumUploadBytes: $maximumUploadBytes,
        );

        $server->onMethod('PROPFIND', (new PropFind($server))(...));
        $server->onMethod('PUT', (new Put($server))(...));

        return $server;
    }

    private function refusalOfParsing(Reader $reader, string $document): ?Throwable
    {
        try {
            $reader->parse($document);
        } catch (Throwable $refusal) {
            return $refusal;
        }

        return null;
    }
}
