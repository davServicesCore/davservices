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

use DavServices\CalDav\Method\MkCalendar;
use DavServices\CalDav\Schedule\Outbox;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\MkCol;
use DavServices\Dav\Method\Post;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\PayloadTooLarge;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Locks;
use DavServices\Plugin\Scheduling;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for R-HTTP-12: the ceiling that bit after the body was kept.
 *
 * #219 gave every refusal its number and left the storage where it was.
 * Measured on `85a501c` with the XML ceiling at 1 048 576 bytes and a body of
 * roughly five megabytes, the source's own position after each request — what
 * was read out of it is what this server had taken:
 *
 * | Request | status | read out of the source |
 * |---|---|---|
 * | `PROPFIND /work.ics` | `413` | 5 000 080 |
 * | `PROPPATCH /work.ics` | `413` | 5 000 095 |
 * | `REPORT /work.ics` | `413` | 5 000 065 |
 * | `MKCOL /made` | `413` | 5 000 077 |
 * | `MKCALENDAR /mine` | `413` | 5 000 147 |
 * | `LOCK /work.ics` | `413` | 5 000 146 |
 * | `POST /work.ics` | `413` | 5 000 026 |
 * | `POST /calendars/cyrus/outbox` (`text/calendar`) | `400` | 5 000 168 |
 * | `DELETE /work.ics` | `415` | 5 000 080 |
 * | `COPY /work.ics` | `415` | 5 000 080 |
 * | `UNLOCK /work.ics` | `415` | 5 000 080 |
 * | `Body::contents($ceiling)` called directly | `PayloadTooLarge` | 1 048 577 |
 * | `Body::isEmpty()` alone | — | 5 000 080 |
 *
 * Eleven requests, every one of them refused, and every one of them holding
 * the whole body when it refused. The last two lines are the shape of it: the
 * mechanism stops one byte past a ceiling it is given, and the question
 * "is there anything at all" spent five million bytes to answer yes.
 *
 * **The storage is the harm, not the status.** RFC 4918 §20.2 names it as the
 * first of the three: "The underlying storage can be attacked by PUTting
 * extremely large files", and the section does not stop at that method —
 * "WebDAV plus HTTP enables denial-of-service attacks on every part of a
 * system's resources", and "WebDAV servers need to be aware of the possibility
 * of a denial-of-service attack at all levels." A refusal that first spends
 * the memory and the disk it is refusing to spend has refused nothing.
 * {@see \DavServices\Http\Body} keeps a body in `php://temp`, which is memory
 * to two mebibytes and the file system after that.
 *
 * **No refusal changes its number.** Where a method reads a document, the
 * `413` of RFC 9110 §15.5.14 is already the right one, and this chunk only
 * moves where it is decided. Where a method defines no body, RFC 4918 §8.4
 * leaves nothing open: "Servers MUST examine all requests for a body, even
 * when a body was not expected. In cases where a request body is present but
 * would be ignored by a server, the server MUST reject the request with 415
 * (Unsupported Media Type)." A body is present whatever it weighs, so these
 * three keep the `415` — and the sentence asks the server to *examine* the
 * request for a body, which one byte settles.
 *
 * 📌 Rejected is the reading that gives the emptiness question a ceiling of
 * its own: it would answer `413` where §8.4 says MUST and `415`, and it would
 * read a megabyte to learn what a byte already said.
 *
 * 📌 Rejected is the reading that holds the busy time request of RFC 6638 §5
 * to the upload ceiling: nothing of it is stored as a resource, and ten
 * mebibytes is the figure `CalDav\Limits` advertises for one that is
 * (RFC 4791 §5.2.5). It is a request document like the others, and the
 * document ceiling is the only figure R-HTTP-12 gives for one.
 *
 * Refused: a document past the ceiling, through each of the seven methods that
 * read one, and the busy time request that is no XML at all. Not refused:
 * everything that fits, which is still read whole; the three methods that only
 * examine the request for a body, which still answer `415` and now pay one byte
 * for the answer; and a body whose source has been closed behind it, because
 * keeping the source until it is spent is not holding on to it afterwards.
 */
#[CoversClass(Body::class)]
#[CoversClass(Server::class)]
final class ABodyKeptBeforeItWasRefusedTest extends TestCase
{
    /** Small enough to be read in a test, and the only figure these cases use. */
    private const CEILING = 256;

    private const DOCUMENT = '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop><d:x>%s</d:x></d:propfind>';

    private const BUSY_TIME = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example//EN\r\nMETHOD:REQUEST\r\n"
        . "BEGIN:VFREEBUSY\r\nUID:free-busy\r\nDTSTAMP:20090601T000000Z\r\nX-FILLER:%s\r\n"
        . "END:VFREEBUSY\r\nEND:VCALENDAR\r\n";

    /**
     * @return iterable<string, array{string, string, array<string, string>, string}>
     */
    public static function documents(): iterable
    {
        yield 'PROPFIND' => ['PROPFIND', '/work.ics', ['Depth' => '0'], self::DOCUMENT];

        yield 'PROPPATCH' => [
            'PROPPATCH',
            '/work.ics',
            [],
            '<d:propertyupdate xmlns:d="DAV:"><d:set><d:prop><d:x>%s</d:x></d:prop></d:set></d:propertyupdate>',
        ];

        yield 'REPORT' => [
            'REPORT',
            '/work.ics',
            ['Depth' => '0'],
            '<d:expand-property xmlns:d="DAV:"><d:x>%s</d:x></d:expand-property>',
        ];

        yield 'MKCOL' => [
            'MKCOL',
            '/made',
            [],
            '<d:mkcol xmlns:d="DAV:"><d:set><d:prop><d:x>%s</d:x></d:prop></d:set></d:mkcol>',
        ];

        yield 'MKCALENDAR' => [
            'MKCALENDAR',
            '/mine',
            [],
            '<C:mkcalendar xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:d="DAV:">'
                . '<d:set><d:prop><d:displayname>%s</d:displayname></d:prop></d:set></C:mkcalendar>',
        ];

        yield 'LOCK' => [
            'LOCK',
            '/work.ics',
            ['Timeout' => 'Second-600'],
            '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
                . '<d:locktype><d:write/></d:locktype><d:owner><d:x>%s</d:x></d:owner></d:lockinfo>',
        ];

        yield 'POST' => ['POST', '/work.ics', [], '<d:x xmlns:d="DAV:">%s</d:x>'];
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function methodsThatDefineNoBody(): iterable
    {
        yield 'DELETE' => ['DELETE', []];

        yield 'COPY' => ['COPY', ['Destination' => 'http://localhost/copy.ics']];

        yield 'UNLOCK' => ['UNLOCK', ['Lock-Token' => '<urn:uuid:nothing-like-it>']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('documents')]
    public function testADocumentPastTheCeilingIsNotKeptWhole(
        string $method,
        string $target,
        array $headers,
        string $template,
    ): void {
        $source = $this->sourceOf($this->tooMuchOf($template));

        $response = $this->server()->handle(new Request($method, $target, new Headers($headers), new Body($source)));

        self::assertSame(413, $response->status());
        self::assertSame(self::CEILING + 1, $this->readOutOf($source));
    }

    /**
     * The other half of the same guard: what fits is read whole, and a reader
     * that stopped short would hand the parser a document cut in two.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('documents')]
    public function testADocumentThatFitsIsStillReadWhole(
        string $method,
        string $target,
        array $headers,
        string $template,
    ): void {
        $document = sprintf($template, 'x');
        $source = $this->sourceOf($document);

        $response = $this->server()->handle(new Request($method, $target, new Headers($headers), new Body($source)));

        self::assertNotSame(413, $response->status());
        self::assertSame(strlen($document), $this->readOutOf($source));
    }

    /**
     * RFC 4918 §8.4 asks the server to examine the request for a body, and
     * one byte is the whole of that question.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('methodsThatDefineNoBody')]
    public function testABodyThatIsOnlyExaminedForCostsOneByte(string $method, array $headers): void
    {
        $source = $this->sourceOf($this->tooMuchOf(self::DOCUMENT));

        $response = $this->server()->handle(new Request($method, '/work.ics', new Headers($headers), new Body($source)));

        self::assertSame(415, $response->status(), 'The MUST of RFC 4918 §8.4 turned into another number.');
        self::assertSame(1, $this->readOutOf($source));
    }

    /**
     * The busy time request of RFC 6638 §5 is a request document that is no
     * XML, and R-HTTP-12 gives a document one ceiling.
     */
    public function testTheBusyTimeRequestIsHeldToTheDocumentCeiling(): void
    {
        $source = $this->sourceOf($this->tooMuchOf(self::BUSY_TIME));

        $response = $this->server()->handle(new Request(
            'POST',
            '/calendars/cyrus/outbox',
            new Headers(['Content-Type' => 'text/calendar']),
            new Body($source),
        ));

        self::assertSame(413, $response->status());
        self::assertSame(self::CEILING + 1, $this->readOutOf($source));
    }

    public function testABusyTimeRequestThatFitsIsStillReadWhole(): void
    {
        $document = sprintf(self::BUSY_TIME, 'x');
        $source = $this->sourceOf($document);

        $response = $this->server()->handle(new Request(
            'POST',
            '/calendars/cyrus/outbox',
            new Headers(['Content-Type' => 'text/calendar']),
            new Body($source),
        ));

        self::assertNotSame(413, $response->status());
        self::assertSame(strlen($document), $this->readOutOf($source));
    }

    /**
     * R-HTTP-12 keeps the two ceilings apart, and an upload is weighed
     * against its own — which {@see \DavServices\Dav\Method\Put} has carried
     * since #219.
     */
    public function testAnUploadIsStillWeighedAgainstItsOwnCeiling(): void
    {
        $source = $this->sourceOf(str_repeat('y', 4096));

        $response = $this->server(maximumUploadBytes: 1024)->handle(
            new Request('PUT', '/huge.txt', body: new Body($source)),
        );

        self::assertSame(413, $response->status());
        self::assertSame(1025, $this->readOutOf($source));
    }

    public function testAskingWhetherAnythingWasSentCostsOneByte(): void
    {
        $source = $this->sourceOf($this->tooMuchOf(self::DOCUMENT));
        $body = new Body($source);

        self::assertFalse($body->isEmpty());
        self::assertSame(1, $this->readOutOf($source));
    }

    /** To every "there is something" belongs the request that sent nothing. */
    public function testAskingAboutNothingReadsNothing(): void
    {
        $source = $this->sourceOf('');
        $body = new Body($source);

        self::assertTrue($body->isEmpty());
        self::assertSame(0, $this->readOutOf($source));
    }

    /**
     * Five of the seven methods ask before they read, so the byte the
     * question took has to be part of what the document is afterwards.
     */
    public function testAfterTheQuestionTheDocumentIsStillWhole(): void
    {
        $document = sprintf(self::DOCUMENT, 'x');
        $body = new Body($this->sourceOf($document));

        self::assertFalse($body->isEmpty());
        self::assertSame($document, $body->contents());
    }

    public function testAfterTheQuestionAStringBodyIsStillWhole(): void
    {
        $document = sprintf(self::DOCUMENT, 'x');
        $body = new Body($document);

        self::assertFalse($body->isEmpty());
        self::assertSame($document, $body->contents());
    }

    /**
     * Keeping the source is not holding on to it: once it has nothing more to
     * give it is let go, and the body is still readable as often as it is
     * needed — which is the whole purpose of the copy.
     */
    public function testTheSourceIsLetGoOnceItIsSpent(): void
    {
        $document = sprintf(self::DOCUMENT, 'x');
        $source = $this->sourceOf($document);
        $body = new Body($source);

        self::assertSame($document, $body->contents());

        fclose($source);

        self::assertSame($document, $body->contents(), 'The body went back to a source it had finished with.');
    }

    /**
     * And the byte counts towards the ceiling as well: a body asked about
     * first is not allowed one byte more than one that was not.
     */
    public function testAfterTheQuestionTheCeilingStillStopsWhereItDid(): void
    {
        $source = $this->sourceOf($this->tooMuchOf(self::DOCUMENT));
        $body = new Body($source);
        $body->isEmpty();

        $this->expectException(PayloadTooLarge::class);

        try {
            $body->contents(self::CEILING);
        } finally {
            self::assertSame(self::CEILING + 1, $this->readOutOf($source));
        }
    }

    /**
     * The seam the seven methods read through. A ceiling that each of them
     * passed for itself would be seven places to keep right, and the eighth
     * reader — the one that takes no XML — would have nothing to pass.
     */
    public function testTheServerReadsADocumentNoFurtherThanTheCeiling(): void
    {
        $source = $this->sourceOf($this->tooMuchOf(self::DOCUMENT));

        try {
            $this->server()->documentIn(new Body($source));
            self::fail('A document past the ceiling was read without a word.');
        } catch (PayloadTooLarge $refusal) {
            self::assertSame(413, $refusal->status());
        }

        self::assertSame(self::CEILING + 1, $this->readOutOf($source));
    }

    public function testTheServerReadsADocumentThatFitsWhole(): void
    {
        $document = sprintf(self::DOCUMENT, 'x');

        self::assertSame($document, $this->server()->documentIn(new Body($document)));
    }

    public function testTheServerParsesADocumentNoFurtherThanTheCeiling(): void
    {
        $source = $this->sourceOf($this->tooMuchOf(self::DOCUMENT));

        $this->expectException(PayloadTooLarge::class);

        try {
            $this->server()->parse(new Body($source));
        } finally {
            self::assertSame(self::CEILING + 1, $this->readOutOf($source));
        }
    }

    public function testTheServerParsesADocumentThatFits(): void
    {
        $element = $this->server()->parse(new Body(sprintf(self::DOCUMENT, 'x')));

        self::assertSame('{DAV:}propfind', $element->name());
    }

    private function tooMuchOf(string $template): string
    {
        return sprintf($template, str_repeat('x', self::CEILING * 4));
    }

    /**
     * @return resource
     */
    private function sourceOf(string $payload): mixed
    {
        /** @var resource $stream */
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $payload);
        rewind($stream);

        return $stream;
    }

    /**
     * What the server took, measured where it took it from.
     *
     * @param resource $source
     */
    private function readOutOf(mixed $source): int
    {
        return (int) ftell($source);
    }

    private function server(?int $maximumUploadBytes = Server::DEFAULT_MAXIMUM_UPLOAD_BYTES): Server
    {
        $root = (new MemoryCollection(''))
            ->add(new MemoryFile('work.ics', 'a meeting'))
            ->add((new MemoryCollection('calendars'))
                ->add((new MemoryCollection('cyrus'))
                    ->add(Outbox::of(new MemoryCollection('outbox')))));

        $server = new Server(
            new Tree($root),
            reader: new Reader(maximumBytes: self::CEILING),
            maximumUploadBytes: $maximumUploadBytes,
        );

        $post = new Post($server);

        $server->onMethod('PROPFIND', (new PropFind($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));
        $server->onMethod('REPORT', (new Report($server))(...));
        $server->onMethod('MKCOL', (new MkCol($server))(...));
        $server->onMethod('MKCALENDAR', (new MkCalendar($server))(...));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('POST', $post(...));

        (new Locks($server, new MemoryLockBackend()))->register();
        (new Scheduling($server, null))->register($post);

        return $server;
    }
}
