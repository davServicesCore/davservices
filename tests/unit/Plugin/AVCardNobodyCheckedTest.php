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
use DavServices\CardDav\AddressObject;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CardDav;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * **RFC 6352 §6.3.2.1's second precondition, the CardDAV half of what #261
 * asked of calendars.**
 *
 * > (CARDDAV:valid-address-data): The resource submitted in the PUT request,
 * > or targeted by a COPY or MOVE request, MUST be valid data for the media
 * > type being specified (i.e., MUST contain valid vCard data).
 *
 * `Plugin\CardDav::mustTake()` answered four questions of its own — one vCard,
 * a `VERSION`, a `UID` (§5.1 asks for that where vCard does not), and a
 * version this server keeps — and then stopped. `VObject\Validator` has
 * answered the rest from the start and nothing on this path asked it.
 *
 * ## What went unasked
 *
 * - **`FN`**, which RFC 6350 §6.2.1 makes mandatory in as many words: "The
 *   property MUST be present in the vCard object." Its cardinality is `1*`.
 * - **A `VERSION` that stands anywhere but first**, where the version in
 *   question is one whose memo says where it stands.
 * - **A component inside a card**, which §3.3's grammar has no room for: a
 *   `vcard` is `1*contentline` between the delimiters.
 * - **The charset**, and here the memo leaves no room at all (§3.1): "The
 *   charset (see [RFC3536] for internationalization terminology) for vCard is
 *   UTF-8 as defined in [RFC3629]. There is no way to override this."
 *
 * ## Why the validator could not simply be switched on
 *
 * **This server keeps vCard 3.0 as well as 4.0** —
 * {@see \DavServices\CardDav\AddressData::KEPT} — and
 * `Validator::cardRules()` held every card to RFC 6350, which is 4.0's memo
 * alone. Measured on `aff690c`: a **3.0** card whose `VERSION` comes after its
 * `FN` drew a `Severity::Repair` citing RFC 6350 §6.7.9, and a 3.0 card with
 * no `N` at all drew nothing.
 *
 * Both are the wrong way round. RFC 2426 writes 3.0's grammar with no
 * placement in it —
 *
 * > vcard        = [group "."] "BEGIN" ":" "VCARD" 1*CRLF
 * >                1*(contentline)
 * >      ;A vCard object MUST include the VERSION, FN and N types.
 * >                [group "."] "END" ":" "VCARD" 1*CRLF
 *
 * — and says the same in its registration: "The vCard object MUST contain the
 * FN, N and VERSION types." So 3.0 asks for an `N` that 4.0 dropped, and 4.0
 * asks for a placement that 3.0 never had:
 *
 * > vcard = "BEGIN:VCARD" CRLF
 * >         "VERSION:4.0" CRLF
 * >         1*contentline
 * >         "END:VCARD" CRLF
 * >   ; A vCard object MUST include the VERSION and FN properties.
 * >   ; VERSION MUST come immediately after BEGIN:VCARD.
 *
 * A third rule was in the same position: §6.7.9 gives `VERSION` a cardinality
 * of `1`, and RFC 2426 gives it none, so a 3.0 card naming its version twice
 * was refused for breaking a rule neither RFC 2426 nor the RFC 2425 it
 * profiles ever made. `Validator::CARDS` carries both halves of §6.7.9 — the
 * count and the place — under one `versionIsPinned`, because that section
 * states them in one breath.
 *
 * Switching the validator on unchanged would have **refused legal vCard 3.0**
 * under a precondition about validity, which is the opposite of keeping it. So
 * the rules are asked per version first, and the question is put to the write
 * path second.
 *
 * 📌 **Holding a 3.0 card to 4.0's rules is rejected**, and the reason is not
 * leniency: a server that keeps a version has said which memo that version
 * answers to. `CARDDAV:supported-address-data` is where it says so (§6.2.2),
 * and `Plugin\CardDav::mustBeAVersionItKeeps()` already refuses a version this
 * server does not keep — so a card that got past it is a card whose own memo
 * this server has undertaken to read.
 *
 * ## Which findings make data invalid
 *
 * The same line #261 drew for calendars, for the same reason: `Error` and
 * `Repair` both name a broken MUST and no sentence of RFC 6352 lets a server
 * put a client's submission right instead of refusing it, while a `Warning`
 * says nothing is broken.
 */
#[CoversClass(CardDav::class)]
#[CoversClass(AddressObject::class)]
final class AVCardNobodyCheckedTest extends TestCase
{
    private const V4 = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane Doe\r\nUID:jane@example.com\r\nEND:VCARD\r\n";

    private const V3 = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Jane Doe\r\nN:Doe;Jane;;;\r\n"
        . "UID:jane@example.com\r\nEND:VCARD\r\n";

    /**
     * **The `FN` RFC 6350 §6.2.1 makes mandatory**, which this server took
     * without a word: "The property MUST be present in the vCard object."
     */
    public function testRefusesAFourPointZeroCardWithNoFormattedName(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:jane@example.com\r\nEND:VCARD\r\n";

        $response = $this->putting($this->serverTaking(), '/books/work/no-fn.vcf', $card);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-address-data', (string) $response->body());
    }

    /**
     * **And 3.0 asks for it too**, from both of the places RFC 2426 says what
     * a card must hold — its registration and its grammar comment.
     */
    public function testRefusesAThreePointZeroCardWithNoFormattedName(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nN:Doe;Jane;;;\r\nUID:jane@example.com\r\nEND:VCARD\r\n";

        $response = $this->putting($this->serverTaking(), '/books/work/no-fn-3.vcf', $card);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-address-data', (string) $response->body());
    }

    /**
     * **The `N` that only 3.0 asks for.** RFC 2426: "The vCard object MUST
     * contain the FN, N and VERSION types." RFC 6350 dropped it, so this is a
     * rule that belongs to one version and not the other.
     */
    public function testRefusesAThreePointZeroCardWithNoName(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Jane Doe\r\nUID:jane@example.com\r\nEND:VCARD\r\n";

        $response = $this->putting($this->serverTaking(), '/books/work/no-n.vcf', $card);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-address-data', (string) $response->body());
    }

    /**
     * **And 4.0 does not**, which is the other half of the same list: taking a
     * rule off the version that never had it is not taking it off the version
     * that does.
     */
    public function testStoresAFourPointZeroCardWithNoName(): void
    {
        self::assertSame(
            201,
            $this->putting($this->serverTaking(), '/books/work/jane.vcf', self::V4)->status(),
        );
    }

    /**
     * **And a well-formed 3.0 card is stored**, which is the plainest thing
     * the version-aware rules have to get right: it carries what RFC 2426
     * asks for and nothing 4.0 would add.
     */
    public function testStoresAWellFormedThreePointZeroCard(): void
    {
        self::assertSame(
            201,
            $this->putting($this->serverTaking(), '/books/work/jane-3.vcf', self::V3)->status(),
        );
    }

    /**
     * **A 4.0 card whose `VERSION` is not first**, which its own grammar
     * forbids in a comment line of its own: "; VERSION MUST come immediately
     * after BEGIN:VCARD."
     */
    public function testRefusesAFourPointZeroCardWhoseVersionIsNotFirst(): void
    {
        $card = "BEGIN:VCARD\r\nFN:Jane Doe\r\nVERSION:4.0\r\nUID:jane@example.com\r\nEND:VCARD\r\n";

        $response = $this->putting($this->serverTaking(), '/books/work/late-version.vcf', $card);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-address-data', (string) $response->body());
    }

    /**
     * **And a 3.0 card whose `VERSION` is not first is stored**, because RFC
     * 2426's grammar puts `1*(contentline)` after the `BEGIN` and says nothing
     * about which content line comes first. This is the case the version-blind
     * rules got wrong, and refusing it would have been this server inventing a
     * restriction and calling it RFC 6350 §6.7.9.
     */
    public function testStoresAThreePointZeroCardWhoseVersionIsNotFirst(): void
    {
        $card = "BEGIN:VCARD\r\nFN:Jane Doe\r\nN:Doe;Jane;;;\r\nVERSION:3.0\r\n"
            . "UID:jane@example.com\r\nEND:VCARD\r\n";

        self::assertSame(
            201,
            $this->putting($this->serverTaking(), '/books/work/late-3.vcf', $card)->status(),
        );
    }

    /**
     * **A version this server does not keep is answered before validity**, and
     * the card here breaks both: `2.1` is no part of
     * {@see \DavServices\CardDav\AddressData::KEPT} and it has no `FN`
     * either. RFC 4918 §16 fixes no order among preconditions — "A
     * "precondition" of a method describes the state of the server that must
     * be true for that method to be performed." is all it says — so the
     * choice is this server's to argue: the version is part of the media type
     * (RFC 6352 §6.2.2 carries `content-type` **and** `version`, §5.1.1 calls
     * the pair a media type), and holding a card to a memo this server never
     * undertook to read would be answering for RFC 2426 what vCard 2.1 may
     * never have asked.
     *
     * 📌 **And the validator agrees rather than overriding it**: a version
     * neither memo names is asked for nothing but its `FN` (see
     * `Validator`'s `ANY_CARD`), so even reversed the two answers differ only
     * in which sentence they name — which is exactly why the order is tested
     * rather than left to chance.
     */
    public function testAnswersAnUnkeptVersionWithTheEarlierPrecondition(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:2.1\r\nUID:jane@example.com\r\nEND:VCARD\r\n";

        $response = $this->putting($this->serverTaking(), '/books/work/old.vcf', $card);

        self::assertSame(415, $response->status());
        self::assertStringContainsString('supported-address-data', (string) $response->body());
    }

    /**
     * **A card holding a component**, which neither grammar has room for: both
     * write the body of a `vcard` as content lines and nothing else.
     */
    public function testRefusesACardHoldingAComponent(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane Doe\r\nUID:jane@example.com\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nEND:VEVENT\r\nEND:VCARD\r\n";

        $response = $this->putting($this->serverTaking(), '/books/work/nested.vcf', $card);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-address-data', (string) $response->body());
    }

    /**
     * **A warning is not the end of the list.** A card with no `VERSION` draws
     * a `Severity::Warning` — §6.7.9 excuses it, "Note that earlier versions
     * of vCard allowed this property to be placed anywhere in the vCard
     * object, or even to be absent." — and this one holds a component behind
     * that warning, which is an `Error`. Stopping at the first finding that
     * says nothing is broken would store it.
     *
     * The guard is called here rather than reached through a `PUT`, because
     * {@see \DavServices\Plugin\CardDav::mustTake()} answers a card with no
     * `VERSION` one question earlier: the order of the findings is what this
     * case is about, and there is no body that reaches the validator with a
     * warning in front of an error.
     */
    public function testLooksPastAWarningToTheErrorBehindIt(): void
    {
        $card = AddressObject::in(
            "BEGIN:VCARD\r\nFN:Jane Doe\r\nBEGIN:VEVENT\r\nUID:party\r\nEND:VEVENT\r\nEND:VCARD\r\n",
        );

        self::assertNotNull($card);

        $this->expectException(Forbidden::class);

        // The whole frame, across the seam between the two halves of the
        // message: where the fault is, what it is, and which precondition the
        // refusal rests on. Each of the three answers a different question a
        // client would otherwise have to guess at.
        $this->expectExceptionMessage(
            'An address object holds valid vCard data, and this does not at VCARD/VEVENT: '
                . 'A vCard holds content lines and no components (RFC 6350 §3.3). '
                . '(the CARDDAV:valid-address-data precondition of RFC 6352 §6.3.2.1).',
        );

        AddressObject::mustHoldValidData($card);
    }

    /**
     * **Octets no UTF-8 decoder can read**, and §3.1 leaves no room to argue
     * about them: "There is no way to override this." The body is otherwise
     * beyond reproach, so nothing else can be what refuses it.
     */
    public function testRefusesOctetsThatAreNoUtf8(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane Doe\r\nNICKNAME:caf\xFF\r\n"
            . "UID:jane@example.com\r\nEND:VCARD\r\n";

        $response = $this->putting($this->serverTaking(), '/books/work/bad-octets.vcf', $card);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-address-data', (string) $response->body());
    }

    /**
     * **And the same card in UTF-8 is stored**, one octet apart and nothing
     * else different between the two.
     */
    public function testStoresTheSameCardWrittenInUtf8(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane Doe\r\nNICKNAME:caf\u{00E9}\r\n"
            . "UID:jane@example.com\r\nEND:VCARD\r\n";

        $server = $this->serverTaking();

        self::assertSame(201, $this->putting($server, '/books/work/good-octets.vcf', $card)->status());
        self::assertStringContainsString(
            "NICKNAME:caf\u{00E9}",
            (string) $server->handle(new Request('GET', '/books/work/good-octets.vcf'))->body(),
        );
    }

    /**
     * **§6.3.2.2 is not touched by any of this**, and a case says so: "Servers
     * MUST support the use of non-standard properties and parameters in
     * address object resources stored via the PUT method." A validator that
     * refused what it did not recognise would break that sentence on the way
     * to keeping §6.3.2.1.
     */
    public function testStoresTheNonStandardPropertiesAndParametersOfACard(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Jane Doe\r\nUID:jane@example.com\r\n"
            . "X-ABC-PRIVATE:kept\r\nX-ABC-OTHER;X-ABC-P=1:also kept\r\nEND:VCARD\r\n";

        $server = $this->serverTaking();

        self::assertSame(201, $this->putting($server, '/books/work/x.vcf', $card)->status());

        $stored = (string) $server->handle(new Request('GET', '/books/work/x.vcf'))->body();

        self::assertStringContainsString('X-ABC-PRIVATE:kept', $stored);
        self::assertStringContainsString('X-ABC-OTHER;X-ABC-P=1:also kept', $stored);
    }

    /**
     * **The same question on the way in by `COPY`**, which §6.3.2.1 names
     * beside the `PUT`. The source lies outside any address book, where no
     * precondition of this section reaches it.
     */
    public function testRefusesAnInvalidCardOnItsWayInByCopy(): void
    {
        $server = $this->serverTaking();
        $loose = "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:jane@example.com\r\nEND:VCARD\r\n";

        self::assertSame(201, $this->putting($server, '/loose.vcf', $loose)->status());

        $response = $server->handle(new Request('COPY', '/loose.vcf', new Headers([
            'Host' => 'dav.example',
            'Destination' => 'http://dav.example/books/work/copied.vcf',
        ])));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-address-data', (string) $response->body());
    }

    /**
     * **And the refusal says which sentence it rests on**, which no request can
     * show: RFC 4918 §16 puts the precondition's element in the body and the
     * prose nowhere.
     */
    public function testSaysWhichSentenceTheCharsetRefusalRestsOn(): void
    {
        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage(
            'An address object is written in UTF-8 (RFC 6350 §3.1): '
                . 'the CARDDAV:valid-address-data precondition of RFC 6352 §6.3.2.1.',
        );

        AddressObject::mustBeWrittenInUtf8("BEGIN:VCARD\r\nX-A:caf\xFF\r\nEND:VCARD\r\n");
    }

    private function serverTaking(): Server
    {
        $books = new MemoryCollection('books');

        $books->add(AddressBook::of(new MemoryCollection('work')));

        $server = new Server(new Tree((new MemoryCollection(''))->add($books)));

        (new CardDav($server, addressBooksAt: 'books'))->register(new Report($server));

        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('GET', (new Get($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));

        return $server;
    }

    private function putting(Server $server, string $path, string $body): Response
    {
        return $server->handle(new Request('PUT', $path, body: new Body($body)));
    }
}
