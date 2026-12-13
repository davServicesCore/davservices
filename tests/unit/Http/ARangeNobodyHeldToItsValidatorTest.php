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

use DateTimeImmutable;
use DateTimeZone;
use DavServices\Dav\INode;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Precondition\HttpConditions;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\ConditionalRequest;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Tests\Unit\Dav\StreamFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for R-HTTP-06's fifth step: `If-Range`.
 *
 * R-HTTP-06 asks for the five conditional fields of RFC 9110 §13.2.2 in that
 * section's order, and names `If-Range` (§13.1.5) among them. The field occurs
 * nowhere in `src/`. Measured on `f9b036b` against a file of 24 bytes whose
 * entity tag is `"fresh"` and whose `Last-Modified` is
 * `Tue, 01 Dec 2026 10:00:00 GMT`:
 *
 * | Request | status | `Content-Range` |
 * |---|---|---|
 * | `Range: bytes=0-4` | `206` | `bytes 0-4/24` |
 * | `Range` + `If-Range: "fresh"` | `206` | `bytes 0-4/24` |
 * | `Range` + `If-Range: "stale"` | **`206`** | **`bytes 0-4/24`** |
 * | `Range` + `If-Range: W/"fresh"` | **`206`** | **`bytes 0-4/24`** |
 * | `Range` + `If-Range:` the exact date | **`206`** | **`bytes 0-4/24`** |
 * | `Range` + `If-Range:` a day earlier | **`206`** | **`bytes 0-4/24`** |
 * | `HEAD`, `Range` + `If-Range: "stale"` | **`206`** | **`bytes 0-4/24`** |
 * | `If-Range: "stale"` without a `Range` | `200` | — |
 * | `Range` + `If-Range: "stale"`, no length | `200` | — |
 *
 * Five of the nine are wrong, and the two that look right are right by
 * accident: the field was never read, so the answer would have been the same
 * whatever it said. **The harm is a silent one.** §13.1.5 exists for the
 * client that holds a partial copy: "if the representation is unchanged, send
 * me the part(s) that I am requesting in Range; otherwise, send me the entire
 * representation." A server that serves part of a changed file to such a
 * client has it splice fresh bytes into a stale copy and call the result a
 * file.
 *
 * **What the condition comes to**, §13.1.5 again: "A recipient of an If-Range
 * header field MUST ignore the Range header field if the If-Range condition
 * evaluates to false. Otherwise, the recipient SHOULD process the Range header
 * field as requested." §13.2.2's fifth step says what ignoring it looks like
 * on the wire: "if true and the Range is applicable to the selected
 * representation, respond 206 (Partial Content) * otherwise, ignore the Range
 * header field and respond 200 (OK)".
 *
 * **A tag is compared strongly** (§13.1.5): "If the entity-tag validator
 * provided exactly matches the ETag field value for the selected
 * representation using the strong comparison function (Section 8.8.3.2), the
 * condition is true." A weak tag therefore never matches, which is the server
 * side of the same section's "A client MUST NOT generate an If-Range header
 * field containing an entity tag that is marked as weak."
 *
 * **A date is never strong enough here**, and that is this chunk's one real
 * decision. §13.1.5's first step for a date: "If the HTTP-date validator
 * provided is not a strong validator in the sense defined by Section 8.8.2.2,
 * the condition is false." §8.8.2.2 gives an origin server exactly one way to
 * deduce strength: "The validator is being compared by an origin server to the
 * actual current validator for the representation and, * That origin server
 * reliably knows that the associated representation did not change twice
 * during the second covered by the presented validator". A library over a
 * backend that reports a modification time to the second cannot know it: two
 * changes within one second leave one timestamp, and the copy the client holds
 * may be the first of them.
 *
 * 📌 Rejected is the reading that calls a date strong once it is a second or
 * more old, as some servers do. §8.8.2.2 allows that deduction to "a client"
 * and to "an intermediate cache", each with a cache entry whose `Date` is at
 * least one second after the `Last-Modified`; an origin server is given the
 * first pair of bullets and no other. The price of being wrong is the one harm
 * the section exists to prevent.
 *
 * 📌 Rejected is the reading that keeps the fifth step to `GET`, which is the
 * method §13.2.2 names there. §13.1.5's MUST is addressed to "A recipient of
 * an If-Range header field" and names no method; §13.2.1 keeps `HEAD` in
 * "to keep HEAD's semantics consistent with those of GET"; and this library
 * answers both with one handler for that reason (R-HTTP-10). A `HEAD` that
 * announced `bytes 0-4/24` for a file that has changed would have the client
 * ask for exactly those bytes next.
 *
 * Refused: a part against a stale tag, a weak tag, or any date. Not refused: a
 * part against the tag it names, every request that attached no `If-Range`,
 * and the four steps before this one, which still answer first.
 */
#[CoversClass(ConditionalRequest::class)]
#[CoversClass(HttpConditions::class)]
#[CoversClass(Get::class)]
final class ARangeNobodyHeldToItsValidatorTest extends TestCase
{
    private const CONTENT = 'a meeting that runs long';

    private const TAG = '"fresh"';

    private const MODIFIED = 'Tue, 01 Dec 2026 10:00:00 GMT';

    /**
     * Every validator that is not the one the file carries, strongly compared.
     *
     * @return iterable<string, array{string}>
     */
    public static function validatorsThatDoNotHold(): iterable
    {
        yield 'another tag' => ['"stale"'];

        yield 'the same tag, marked weak' => ['W/"fresh"'];

        yield 'a tag that cannot be read' => ['"unterminated'];

        yield 'the exact modification date' => [self::MODIFIED];

        yield 'an earlier date' => ['Mon, 30 Nov 2026 10:00:00 GMT'];

        yield 'a later date' => ['Wed, 02 Dec 2026 10:00:00 GMT'];
    }

    #[DataProvider('validatorsThatDoNotHold')]
    public function testAValidatorThatDoesNotHoldTurnsTheRangeIntoTheWhole(string $validator): void
    {
        $response = $this->answer('GET', ['Range' => 'bytes=0-4', 'If-Range' => $validator]);

        self::assertSame(200, $response->status());
        self::assertNull($response->headers()->first('Content-Range'));
        self::assertSame(self::CONTENT, $this->bodyOf($response));
    }

    #[DataProvider('validatorsThatDoNotHold')]
    public function testHeadIsHeldToTheSameCondition(string $validator): void
    {
        $response = $this->answer('HEAD', ['Range' => 'bytes=0-4', 'If-Range' => $validator]);

        self::assertSame(200, $response->status());
        self::assertNull($response->headers()->first('Content-Range'));
        self::assertNull($response->body(), 'A HEAD answered with a body.');
    }

    public function testTheTagItNamesStillGetsThePart(): void
    {
        $response = $this->answer('GET', ['Range' => 'bytes=0-4', 'If-Range' => self::TAG]);

        self::assertSame(206, $response->status());
        self::assertSame('bytes 0-4/24', $response->headers()->first('Content-Range'));
        self::assertSame('a mee', $this->bodyOf($response));
    }

    public function testWithoutTheFieldARangeIsStillARange(): void
    {
        $response = $this->answer('GET', ['Range' => 'bytes=0-4']);

        self::assertSame(206, $response->status());
        self::assertSame('bytes 0-4/24', $response->headers()->first('Content-Range'));
    }

    /**
     * §13.1.5: "A server MUST ignore an If-Range header field received in a
     * request that does not contain a Range header field." Ignored means
     * ignored — not a `412`, which the field never yields.
     */
    public function testWithoutARangeTheFieldIsIgnored(): void
    {
        $response = $this->answer('GET', ['If-Range' => '"stale"']);

        self::assertSame(200, $response->status());
        self::assertSame(self::CONTENT, $this->bodyOf($response));
    }

    /**
     * §13.1.5: "An origin server MUST ignore an If-Range header field received
     * in a request for a target resource that does not support Range
     * requests." A file that cannot say how long it is serves no ranges here,
     * and the whole of it goes out either way.
     */
    public function testAResourceThatServesNoRangesIgnoresTheFieldToo(): void
    {
        $response = $this->answer(
            'GET',
            ['Range' => 'bytes=0-4', 'If-Range' => self::TAG],
            $this->server(knowsItsLength: false),
        );

        self::assertSame(200, $response->status());
        self::assertNull($response->headers()->first('Content-Range'));
        self::assertSame(self::CONTENT, $this->bodyOf($response));
    }

    /**
     * A range nobody can satisfy is a `416` — but only once the field it was
     * conditioned on has let it through. Where the condition is false the
     * range is ignored before anything is measured against it, which is what
     * §13.2.2's fifth step says in so many words.
     */
    public function testAnUnsatisfiableRangeIsRefusedWhereTheValidatorHolds(): void
    {
        $response = $this->answer('GET', ['Range' => 'bytes=99-', 'If-Range' => self::TAG]);

        self::assertSame(416, $response->status());
        self::assertSame('bytes */24', $response->headers()->first('Content-Range'));
    }

    public function testAnUnsatisfiableRangeIsNotRefusedWhereTheValidatorDoesNot(): void
    {
        $response = $this->answer('GET', ['Range' => 'bytes=99-', 'If-Range' => '"stale"']);

        self::assertSame(200, $response->status());
        self::assertSame(self::CONTENT, $this->bodyOf($response));
    }

    /**
     * The order of §13.2.2 is normative, and the fifth step is the fifth: a
     * matching `If-None-Match` answers `304` before the range is looked at,
     * however stale the validator of the range may be.
     */
    public function testTheThirdStepStillAnswersBeforeTheFifth(): void
    {
        $response = $this->answer('GET', [
            'Range' => 'bytes=0-4',
            'If-Range' => '"stale"',
            'If-None-Match' => self::TAG,
        ]);

        self::assertSame(304, $response->status());
    }

    /**
     * And the first step before both: a failing `If-Match` is a `412` even
     * where the range would have been served whole.
     */
    public function testTheFirstStepStillAnswersBeforeTheFifth(): void
    {
        $response = $this->answer('GET', [
            'Range' => 'bytes=0-4',
            'If-Range' => self::TAG,
            'If-Match' => '"stale"',
        ]);

        self::assertSame(412, $response->status());
    }

    /**
     * The seam itself, asked directly: a server with no entity tag for what it
     * holds cannot meet a tag the client names, and a condition this server
     * cannot check is not one it may call true.
     */
    public function testWithoutATagOfItsOwnNothingMatches(): void
    {
        $request = new Request('GET', '/work.ics', new Headers(['Range' => 'bytes=0-4', 'If-Range' => self::TAG]));

        self::assertFalse((new ConditionalRequest($request))->rangeStillApplies(null));
        self::assertTrue((new ConditionalRequest($request))->rangeStillApplies(self::TAG));
    }

    /**
     * And without the field there is nothing to hold the range to, whatever
     * the file has to say about itself.
     */
    public function testWithoutTheFieldTheSeamSaysYes(): void
    {
        $request = new Request('GET', '/work.ics', new Headers(['Range' => 'bytes=0-4']));

        self::assertTrue((new ConditionalRequest($request))->rangeStillApplies(null));
    }

    /**
     * What the field costs the backend, which is the other half of "only where
     * a `Range` was really sent".
     *
     * A backend that works its entity tag out by hashing what it holds would
     * hash every file twice for every plain `GET` if the condition were
     * weighed for requests that asked for no part at all. The answer itself
     * names the tag once (RFC 9110 §8.8.3), so one is the whole of what an
     * ordinary read may cost.
     */
    public function testOnlyARangeCostsTheBackendASecondTag(): void
    {
        $plain = new MemoryFile('work.ics', self::CONTENT);
        $asked = new MemoryFile('work.ics', self::CONTENT);

        $this->serverFor($plain)->handle(new Request('GET', '/work.ics'));
        $this->serverFor($asked)->handle(new Request('GET', '/work.ics', new Headers(['Range' => 'bytes=0-4'])));

        self::assertSame(1, $plain->entityTagsGiven, 'A read that asked for no part was charged for a condition.');
        self::assertSame(2, $asked->entityTagsGiven, 'A read that asked for a part was held to nothing.');
    }

    /**
     * @param array<string, string> $headers
     */
    private function answer(string $method, array $headers, ?Server $server = null): Response
    {
        return ($server ?? $this->server())->handle(new Request($method, '/work.ics', new Headers($headers)));
    }

    private function bodyOf(Response $response): string
    {
        $body = $response->body();

        if (is_string($body)) {
            return $body;
        }

        self::assertIsResource($body, 'This answer carries no content at all.');

        // A part is sent as the stream wound to where the part begins, with its
        // length announced rather than cut, so the reader takes it from there.
        $length = $response->bodyLength();

        return (string) ($length === null
            ? stream_get_contents($body)
            : stream_get_contents($body, $length));
    }

    private function server(bool $knowsItsLength = true): Server
    {
        return $this->serverFor(new StreamFile(
            'work.ics',
            self::CONTENT,
            'text/calendar',
            self::TAG,
            new DateTimeImmutable(self::MODIFIED, new DateTimeZone('UTC')),
            $knowsItsLength,
        ));
    }

    private function serverFor(INode $file): Server
    {
        $server = new Server(new Tree((new MemoryCollection(''))->add($file)));
        $get = new Get($server);

        $server->onMethod('GET', $get(...));
        $server->onMethod('HEAD', $get(...));

        return $server;
    }
}
