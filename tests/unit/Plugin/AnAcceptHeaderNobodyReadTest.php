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

use DavServices\CardDav\AddressBook;
use DavServices\CardDav\AddressData;
use DavServices\Dav\Event\RepresentationRequested;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Representation;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CardDav;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * **RFC 6352 §5.1.1.1, the precondition nobody could raise.**
 *
 * > (CARDDAV:supported-address-data-conversion): The resource targeted by the
 * > GET request can be converted to the media type specified in the Accept
 * > request header included with the request.
 *
 * `Dav\Method\Get` never read `Accept`. A client capable of vCard 3.0 alone —
 * §5.1.1's own example, "a client merely capable of handling vCard v3.0 would
 * only want to have address object resources returned in v3.0 format" — was
 * handed a 4.0 card without a word, and the precondition could not be raised
 * because nothing ever asked the question.
 *
 * ## What the memo asks for
 *
 * §5.1.1 names the negotiation and the failure in one breath: clients "can use
 * standard HTTP content negotiation behavior (the Accept request header defined
 * in Section 14.1 of [RFC2616])", and "In some cases, it might not be possible
 * for a server to convert from one media type to another. When that happens,
 * the server MUST return the CARDDAV:supported-address-data-conversion
 * precondition ... in the response body (when the failure to convert applies to
 * the entire response)".
 *
 * 📌 **`406` is the status, and RFC 2616 §14.1 is where it comes from** — the
 * section this memo cites for the header: "If an Accept header field is
 * present, and if the server cannot send a response which is acceptable
 * according to the combined Accept field value, then the server SHOULD send a
 * 406 (not acceptable) response." RFC 4918 §16 leaves the status open, naming
 * `403` and `409` as no more than "the most common"; it asks for "an
 * appropriate response status", and for a negotiation that failed, HTTP's own
 * answer is the appropriate one. The report path keeps its `415`, where the
 * asking is an XML element rather than a header and the status rides inside a
 * `207`.
 *
 * 📌 **The conversion is done where it can be done**, rather than every
 * differing `Accept` drawing the precondition. §5.1.1 puts the duty on the
 * failure — "it might not be possible" — and this server advertises both
 * versions in `CARDDAV:supported-address-data`, of which the same section says
 * "servers have to accept all media types that they advertise". A server that
 * can convert and answers that it cannot would be saying something untrue.
 *
 * 📌 **Only what an address book holds is negotiated.** §5.1.1.1 speaks of "the
 * resource targeted by the GET request" in a memo whose subject is address
 * object resources, and `CardDav\AddressObject::standsInACollectionOfThem()`
 * already draws that line for the reports (§8.2, #263). A text file in an
 * ordinary collection is nobody's vCard, and an `Accept` it cannot satisfy is
 * not this plugin's business.
 */
#[CoversClass(CardDav::class)]
final class AnAcceptHeaderNobodyReadTest extends TestCase
{
    private const V4 = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Simon Perreault\r\n"
        . "N:Perreault;Simon;;;\r\nUID:simon@example.com\r\nEND:VCARD\r\n";

    private const V3 = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Simon Perreault\r\n"
        . "N:Perreault;Simon;;;\r\nUID:simon@example.com\r\nEND:VCARD\r\n";

    /** The stored card, kept so that a test can count what read it. */
    private ?MemoryFile $card = null;

    /**
     * **§5.1.1's own example, answered.** A client that can read 3.0 and says
     * so gets 3.0, and the body says which version it is in.
     */
    public function testServesTheVersionTheClientAccepts(): void
    {
        $response = $this->getting('/books/work/simon.vcf', 'text/vcard; version=3.0');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('VERSION:3.0', (string) $response->body());
        self::assertSame('text/vcard; version=3.0', $response->headers()->first('Content-Type'));
    }

    /**
     * **With no `Accept` at all, nothing is negotiated**: RFC 2616 §14.1, "If
     * no Accept header field is present, then it is assumed that the client
     * accepts all media types."
     */
    public function testServesTheCardAsStoredWhereNothingWasAsked(): void
    {
        self::assertStringContainsString(
            'VERSION:4.0',
            (string) $this->getting('/books/work/simon.vcf', null)->body(),
        );
    }

    /**
     * **And `*&#47;*` asks for nothing in particular either**, which is the
     * range RFC 2616 §14.1 gives for "all media types".
     */
    public function testServesTheCardAsStoredWhereAnythingIsAcceptable(): void
    {
        self::assertStringContainsString(
            'VERSION:4.0',
            (string) $this->getting('/books/work/simon.vcf', '*/*')->body(),
        );
    }

    /**
     * **A type accepted without a version is accepted as it stands.** The
     * `version` parameter is what §6.2.2 makes part of the media type, and a
     * client that names none has said nothing about it.
     */
    public function testServesTheCardAsStoredWhereTheVersionIsNotNamed(): void
    {
        self::assertStringContainsString(
            'VERSION:4.0',
            (string) $this->getting('/books/work/simon.vcf', 'text/vcard')->body(),
        );
    }

    /**
     * **A media type this server cannot make is the precondition**, body and
     * status together.
     */
    public function testRefusesAMediaTypeItCannotMake(): void
    {
        $response = $this->getting('/books/work/simon.vcf', 'application/json');

        self::assertSame(406, $response->status());
        self::assertStringContainsString('supported-address-data-conversion', (string) $response->body());
    }

    /**
     * **And so is a version it does not keep**, `CARDDAV:supported-address-data`
     * being where §6.2.2 says which ones those are.
     */
    public function testRefusesAVersionItDoesNotKeep(): void
    {
        $response = $this->getting('/books/work/simon.vcf', 'text/vcard; version=5.0');

        self::assertSame(406, $response->status());
        self::assertStringContainsString('supported-address-data-conversion', (string) $response->body());
    }

    /**
     * **The most acceptable one it can actually send wins**, which is RFC 2616
     * §14.1's whole point: "I prefer audio/basic, but send me any audio type if
     * it is the best available". JSON is preferred here and cannot be had, so
     * the 3.0 behind it is what goes out — and it is a refusal that would be
     * wrong, not a mere matter of taste.
     */
    public function testSendsTheBestItCanOfSeveral(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'application/json;q=0.9, text/vcard;version=3.0;q=0.8',
        );

        self::assertSame(200, $response->status());
        self::assertStringContainsString('VERSION:3.0', (string) $response->body());
    }

    /**
     * **A file no address book holds is served untouched**, whatever a client
     * accepts: it is no address object resource (§8.2, §4), so §5.1.1.1 has
     * nothing to say about it.
     */
    public function testLeavesAFileOutsideABookAlone(): void
    {
        $response = $this->getting('/books/notes.txt', 'text/vcard; version=3.0');

        self::assertSame(200, $response->status());
        self::assertSame('Not a card at all.', (string) $response->body());
    }

    /**
     * **A converted body carries no entity tag.** RFC 9110 §8.8.3 makes the
     * field "the current entity tag for the selected representation", and the
     * stored tag describes the octets on disc rather than these;
     * `Dav\Method\Get` says the same of itself, leaving out what the node
     * cannot say rather than inventing it.
     */
    public function testTheConvertedAnswerCarriesNoEntityTag(): void
    {
        $converted = $this->getting('/books/work/simon.vcf', 'text/vcard; version=3.0');
        $asStored = $this->getting('/books/work/simon.vcf', 'text/vcard');

        self::assertNull($converted->headers()->first('ETag'));
        self::assertNotNull($asStored->headers()->first('ETag'));
    }

    /**
     * **A `HEAD` is negotiated like the `GET` it answers for** (RFC 9110
     * §9.3.2: "identical to GET except that the server MUST NOT send content in
     * the response"), so the headers describe what a `GET` would have sent.
     */
    public function testHeadIsNegotiatedLikeTheGetItStandsFor(): void
    {
        $response = $this->getting('/books/work/simon.vcf', 'text/vcard; version=3.0', 'HEAD');

        self::assertSame('text/vcard; version=3.0', $response->headers()->first('Content-Type'));
        self::assertNull($response->body());
    }

    /**
     * **A client that rules nothing out costs nothing.** The card is not read
     * to answer a question its content cannot change: with every version this
     * server could send equally welcome, what is stored wins whatever it is,
     * and the one read that happens is the one that sends it.
     */
    public function testDoesNotReadTheCardWhereNothingNarrowsTheChoice(): void
    {
        $this->getting('/books/work/simon.vcf', '*/*');

        self::assertSame(1, $this->card->readsAsked);
    }

    /**
     * **What is stored is not converted into itself.** A 3.0 card asked for as
     * 3.0 goes out as it stands, entity tag and all — and the tag is the proof,
     * since a representation that was made carries none.
     */
    public function testLeavesACardThatIsAlreadyWhatWasAskedFor(): void
    {
        $response = $this->getting('/books/work/simon.vcf', 'text/vcard; version=3.0', stored: self::V3);

        self::assertStringContainsString('VERSION:3.0', (string) $response->body());
        self::assertNotNull($response->headers()->first('ETag'));
    }

    /**
     * **The conversion goes the other way just as readily**, and this is the
     * case where the version asked for is the **second** of those the server
     * advertises rather than the first: a 3.0 card asked for as 4.0.
     */
    public function testServesAFourPointZeroMadeOfAThreePointZeroCard(): void
    {
        $response = $this->getting('/books/work/simon.vcf', 'text/vcard; version=4.0', stored: self::V3);

        self::assertSame(200, $response->status());
        self::assertStringContainsString('VERSION:4.0', (string) $response->body());
        self::assertSame('text/vcard; version=4.0', $response->headers()->first('Content-Type'));
    }

    /**
     * **A card that says no version cannot be converted either.** RFC 6350
     * §6.7.9 makes `VERSION` mandatory, and the conversion walks from the
     * version a card says it is: one that says none says nowhere to start.
     */
    public function testRefusesACardThatSaysNoVersion(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'text/vcard; version=3.0',
            stored: "BEGIN:VCARD\r\nFN:Simon Perreault\r\nEND:VCARD\r\n",
        );

        self::assertSame(406, $response->status());
        self::assertStringContainsString('supported-address-data-conversion', (string) $response->body());
    }

    /**
     * **An advertised media type is read without regard to case** (RFC 2616
     * §3.7), so an application that publishes `TEXT/VCARD` is understood rather
     * than quietly left with nothing it could send.
     */
    public function testReadsAnAdvertisedMediaTypeWhateverItsCase(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'text/vcard; version=3.0',
            kept: [['TEXT/VCARD', '3.0'], ['TEXT/VCARD', '4.0']],
        );

        self::assertSame(200, $response->status());
        self::assertStringContainsString('VERSION:3.0', (string) $response->body());
    }

    /**
     * **Of two it likes equally, the one advertised first goes out.** §14.1
     * ranks ranges by precedence and says nothing of a tie, so what decides is
     * the order the application published its media types in — a server that
     * reshuffled equals would answer the same request differently from one run
     * to the next.
     */
    public function testTheFirstOfTwoEquallyWelcomeVersionsGoesOut(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'text/vcard;version=3.0, text/vcard;version=2.1',
            kept: [['text/vcard', '3.0'], ['text/vcard', '4.0'], ['text/vcard', '2.1']],
        );

        self::assertSame(200, $response->status());
        self::assertStringContainsString('VERSION:3.0', (string) $response->body());
    }

    /**
     * **Asked as a listener rather than through a request**, which is how a
     * plugin is asked: the seam hands it the stored file and it hands back the
     * representation that is to go out.
     */
    public function testAskedAsAListenerItOffersTheConvertedCard(): void
    {
        $card = new MemoryFile('simon.vcf', self::V4);
        $work = new MemoryCollection('work');

        $work->add($card);

        $books = new MemoryCollection('books');

        $books->add(AddressBook::of($work));

        $server = new Server(new Tree((new MemoryCollection(''))->add($books)));
        $event = new RepresentationRequested(
            new Request('GET', '/books/work/simon.vcf', new Headers(['Accept' => 'text/vcard; version=3.0'])),
            $card,
            'books/work/simon.vcf',
        );

        (new CardDav($server, addressBooksAt: 'books'))->negotiateTheCard($event);

        $representation = $event->representation();

        self::assertInstanceOf(Representation::class, $representation);
        self::assertStringContainsString('VERSION:3.0', $representation->get());
        self::assertSame('text/vcard; version=3.0', $representation->contentType());
    }

    /**
     * **A server that advertises nothing negotiates nothing.** §6.2.2 lets an
     * application say which media types it keeps, and one that names none has
     * left this plugin nothing to choose between — the stored octets go out
     * rather than a refusal nobody could act on.
     */
    public function testNegotiatesNothingWhereItKeepsNothing(): void
    {
        $response = $this->getting('/books/work/simon.vcf', 'application/json', kept: []);

        self::assertSame(200, $response->status());
        self::assertStringContainsString('VERSION:4.0', (string) $response->body());
    }

    /**
     * **A media type it advertises but cannot make is not a candidate**, and a
     * client that asks for that and nothing else is told so. §5.1.1 puts the
     * duty to "accept all media types that they advertise" on the application
     * that advertised it; what is still owed the client is the truth about
     * what can be sent.
     */
    public function testRefusesAMediaTypeItAdvertisesButCannotMake(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'text/directory; version=3.0',
            kept: [['text/directory', '3.0'], ['text/vcard', '4.0']],
        );

        self::assertSame(406, $response->status());
        self::assertStringContainsString('supported-address-data-conversion', (string) $response->body());
    }

    /**
     * **And neither is a version it has no writer for**, which is the other
     * half of the same question: `text/vcard` is the type this library writes,
     * `5.0` is no version it writes.
     */
    public function testRefusesAVersionItAdvertisesButCannotWrite(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'text/vcard; version=5.0',
            kept: [['text/vcard', '5.0'], ['text/vcard', '4.0']],
        );

        self::assertSame(406, $response->status());
        self::assertStringContainsString('supported-address-data-conversion', (string) $response->body());
    }

    /**
     * **Octets that are no vCard cannot be converted into one**, and §5.1.1's
     * "it might not be possible for a server to convert from one media type to
     * another" is then the plain truth. Nothing this server wrote can be in
     * that state since P3-19, and a backend may still hold one.
     */
    public function testRefusesWhatIsNoCardAtAll(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'text/vcard; version=3.0',
            stored: 'Not a card at all.',
        );

        self::assertSame(406, $response->status());
        self::assertStringContainsString('supported-address-data-conversion', (string) $response->body());
    }

    /**
     * **Nor can a card written to a version this library cannot read**: the
     * conversion walks from the version the card says it is, and `9.9` is
     * nowhere on that road.
     */
    public function testRefusesACardWrittenToAVersionItCannotRead(): void
    {
        $response = $this->getting(
            '/books/work/simon.vcf',
            'text/vcard; version=3.0',
            stored: "BEGIN:VCARD\r\nVERSION:9.9\r\nFN:Simon Perreault\r\nEND:VCARD\r\n",
        );

        self::assertSame(406, $response->status());
        self::assertStringContainsString('supported-address-data-conversion', (string) $response->body());
    }

    /**
     * @param list<array{string, string}> $kept What the server advertises in
     *                                          `CARDDAV:supported-address-data` (§6.2.2)
     */
    private function getting(
        string $path,
        ?string $accept,
        string $method = 'GET',
        string $stored = self::V4,
        array $kept = AddressData::KEPT,
    ): Response {
        $this->card = new MemoryFile('simon.vcf', $stored);

        $work = new MemoryCollection('work');

        $work->add($this->card);

        $books = new MemoryCollection('books');

        $books->add(AddressBook::of($work));
        $books->add(new MemoryFile('notes.txt', 'Not a card at all.'));

        $server = new Server(new Tree((new MemoryCollection(''))->add($books)));

        (new CardDav($server, addressBooksAt: 'books', supportedAddressData: $kept))
            ->register(new Report($server));

        $server->onMethod('GET', (new Get($server))(...));
        $server->onMethod('HEAD', (new Get($server))(...));

        return $server->handle(new Request(
            $method,
            $path,
            headers: new Headers($accept === null ? [] : ['Accept' => $accept]),
        ));
    }
}
