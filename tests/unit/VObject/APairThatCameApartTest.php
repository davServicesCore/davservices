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

namespace DavServices\Tests\Unit\VObject;

use DavServices\VObject\Component;
use DavServices\VObject\Finding;
use DavServices\VObject\Parameter;
use DavServices\VObject\Property;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for `CLIENTPIDMAP` and the identifiers it maps. P3-50.
 *
 * **RFC 6350 §6.7.7 gives the property a shape and three rules.** The shape
 * is its ABNF — `CLIENTPIDMAP-value = 1*DIGIT ";" URI` — a pair, and the
 * section says so again in words: "A semicolon-separated pair of values. The
 * first field is a small integer corresponding to the second field of a PID
 * parameter instance. The second field is a URI."
 *
 * The three rules are each a MUST of its own:
 *
 * 1. "Each distinct source identifier present in a vCard MUST have an
 *    associated CLIENTPIDMAP."
 * 2. "PID source identifiers MUST be strictly positive. Zero is not
 *    allowed."
 * 3. "As a special exception, the PID parameter MUST NOT be applied to this
 *    property."
 *
 * **Measured on 29.12.2026 and written into the matrix at §6.7.7**:
 * `CLIENTPIDMAP:1`, which has no second field at all, was stored without a
 * word; so was a `CLIENTPIDMAP` carrying a `PID`; and so was a `TEL;PID=3.1`
 * on a card whose only `CLIENTPIDMAP` mapped the identifier `2`.
 *
 * ## What a source identifier is
 *
 * §6.7.7 says it in a parenthesis: "the source identifier is the second field
 * in a PID parameter instance". §5.5's grammar is
 * `pid-value = 1*DIGIT ["." 1*DIGIT]`, so the second field is optional — a
 * `PID=3` names no source at all and asks for no map. Only what stands after
 * the dot has to be mapped.
 *
 * 📌 **A source identifier is read as the number it is.** §6.7.7 calls the
 * first field of the map "a small integer corresponding to the second field
 * of a PID parameter instance", and `1*DIGIT` admits `01` as readily as `1`.
 * Two spellings of one integer are one identifier, so `CLIENTPIDMAP:01;…`
 * maps `PID=3.1`.
 *
 * 📌 **And a URI may carry semicolons of its own**, so only the first one
 * divides the pair: `tel:+1-555-555-5555;ext=3` is one URI, and RFC 3986
 * §3.3 puts `;` among the characters a path may hold. The grammar names one
 * separator, not a list of fields.
 *
 * 📌 **Whether the second field is a well-formed URI is not asked**, here or
 * anywhere else in this library: §4.2's `URI` value type carries a reference
 * through as written, and RFC 5545 §3.3.13's matching MUST is a standing
 * silence rather than this section's business. What is asked is that the
 * field is there at all — an empty string is no URI under any reading, and
 * that much needs no parser.
 *
 * ## What this test does not ask
 *
 * 📌 **§5.5's own rules are not here.** That section says where a `PID` may
 * appear at all — "It MUST NOT appear on properties that may have only one
 * instance per vCard" — and what its whole value may look like. Those are a
 * chunk of their own (P3-51); what is asked here is only what §6.7.7 says
 * about the identifier it maps.
 */
#[CoversClass(Validator::class)]
final class APairThatCameApartTest extends TestCase
{
    private const URI = 'urn:uuid:3df403f4-5924-4bb7-b077-3c711d9eb34b';

    /**
     * **The memo's own example reads without a word**, which is the half of
     * every rule here that says what it does not reach.
     */
    public function testTheExampleOfTheMemoReadsWithoutAWord(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.1', '4.2']));
        $card->add(self::withPid('EMAIL', 'jdoe@example.com', ['4.1', '5.2']));
        $card->add(new Property('CLIENTPIDMAP', '1;' . self::URI));
        $card->add(new Property('CLIENTPIDMAP', '2;urn:uuid:d89c9c7a-2e1b-4832-82de-7e992d95faa5'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **A value that is no pair is no map.**
     */
    #[DataProvider('valuesThatAreNoPair')]
    public function testAValueThatIsNoPairIsRefused(string $value): void
    {
        $card = self::card();

        $card->add(new Property('CLIENTPIDMAP', $value));

        self::assertContains([Severity::Error, 'VCARD/CLIENTPIDMAP'], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatAreNoPair(): iterable
    {
        yield 'half a pair, which is what was measured' => ['1'];
        yield 'nothing at all' => [''];
        yield 'a separator and no URI' => ['1;'];
        yield 'a URI and no identifier' => [';' . self::URI];
        yield 'an identifier that is no number' => ['a;' . self::URI];
        yield 'an identifier with a number in it' => ['1a;' . self::URI];
        yield 'a signed identifier, which 1*DIGIT does not admit' => ['+1;' . self::URI];
        yield 'zero, which this section forbids in so many words' => ['0;' . self::URI];
        yield 'zero however it is written' => ['00;' . self::URI];
    }

    /**
     * **And a pair is a pair however the URI is written**, the first
     * semicolon being the only separator the grammar names.
     */
    #[DataProvider('valuesThatArePairs')]
    public function testAPairIsReadWhateverTheUriHolds(string $value): void
    {
        $card = self::card();

        $card->add(new Property('CLIENTPIDMAP', $value));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatArePairs(): iterable
    {
        yield 'the URN the memo recommends' => ['1;' . self::URI];
        yield 'a URI carrying a semicolon of its own' => ['1;tel:+1-555-555-5555;ext=3'];
        yield 'another scheme, which this section allows' => ['1;https://example.com/jane'];
        yield 'an identifier written with a leading zero' => ['01;' . self::URI];
        yield 'an identifier larger than one digit' => ['42;' . self::URI];
        yield 'a second field that is no URI, which nothing here asks' => ['1;;x'];
        yield 'a second field that is plain text' => ['1;not a URI at all'];
    }

    /**
     * **A source identifier with no map is a missing map**, which is what the
     * MUST names: "Each distinct source identifier present in a vCard MUST
     * have an associated CLIENTPIDMAP."
     */
    #[DataProvider('cardsWhoseIdentifiersAreNotMapped')]
    public function testASourceIdentifierWithNoMapIsRefused(?string $maps): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.1']));

        if ($maps !== null) {
            $card->add(new Property('CLIENTPIDMAP', $maps));
        }

        self::assertContains([Severity::Error, 'VCARD/CLIENTPIDMAP'], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function cardsWhoseIdentifiersAreNotMapped(): iterable
    {
        yield 'no CLIENTPIDMAP at all' => [null];
        yield 'one that maps another identifier' => ['2;' . self::URI];
    }

    /**
     * **Two spellings of one integer are one identifier.** §6.7.7 calls the
     * first field "a small integer", and `1*DIGIT` admits `01` as readily as
     * `1`.
     */
    public function testAnIdentifierIsReadAsTheNumberItIs(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.01']));
        $card->add(new Property('CLIENTPIDMAP', '1;' . self::URI));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **A `PID` with no second field asks for no map**, §5.5's grammar
     * making that field optional: `pid-value = 1*DIGIT ["." 1*DIGIT]`.
     */
    public function testAPidWithNoSourceAsksForNoMap(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3']));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **A source identifier that is no strictly positive integer is refused
     * where it stands**, which is on the property rather than on the map:
     * "PID source identifiers MUST be strictly positive. Zero is not
     * allowed."
     */
    #[DataProvider('sourcesThatAreNoIdentifier')]
    public function testASourceThatIsNoIdentifierIsRefusedOnTheProperty(string $pid): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', [$pid]));

        self::assertContains([Severity::Error, 'VCARD/TEL;PID'], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sourcesThatAreNoIdentifier(): iterable
    {
        yield 'zero, which the section forbids by name' => ['3.0'];
        yield 'zero with a leading zero' => ['3.00'];
        yield 'nothing after the dot' => ['3.'];
        yield 'something that is no number' => ['3.x'];
        yield 'a second dot' => ['3.1.2'];
    }

    /**
     * **The `PID` parameter is not applied to this property**, which §6.7.7
     * calls out as a special exception in those words.
     */
    public function testAMapCarriesNoPidOfItsOwn(): void
    {
        $card = self::card();

        $card->add(self::withPid('CLIENTPIDMAP', '1;' . self::URI, ['9']));

        self::assertContains([Severity::Error, 'VCARD/CLIENTPIDMAP;PID'], self::findingsIn($card));
        self::assertSame(
            ['A PID is not applied to CLIENTPIDMAP (RFC 6350 §6.7.7), '
                . 'which calls that out as a special exception.'],
            self::messagesIn($card),
        );
    }

    /**
     * **A map that is no pair does not stop the maps after it.** Everything
     * wrong is reported, not the first thing, and a map further down still
     * maps what it says it maps — otherwise one misshapen line would turn
     * every identifier in the card into a missing one.
     */
    public function testAMisshapenMapDoesNotHideTheMapsAfterIt(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.1']));
        $card->add(new Property('CLIENTPIDMAP', '2'));
        $card->add(new Property('CLIENTPIDMAP', '1;' . self::URI));

        self::assertSame(
            ['CLIENTPIDMAP is a strictly positive integer, a semicolon and a URI '
                . '(RFC 6350 §6.7.7), and this one is "2".'],
            self::messagesIn($card),
        );
    }

    /**
     * **A `PID` naming no source does not hide the values beside it.** The
     * parameter may carry several — §5.5:
     * `pid-param = "PID=" pid-value *("," pid-value)` — and each is read.
     */
    public function testAValueWithNoSourceDoesNotHideTheOnesBesideIt(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3', '4.1']));

        self::assertSame(
            ['A PID source identifier has a CLIENTPIDMAP of its own (RFC 6350 §6.7.7), and "1" has none.'],
            self::messagesIn($card),
        );
    }

    /**
     * **Nor does a value whose source is no identifier.** Both faults are
     * reported, each where it belongs.
     */
    public function testABadSourceDoesNotHideTheValuesBesideIt(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.0', '4.1']));

        self::assertSame(
            [
                'A PID source identifier is a strictly positive integer (RFC 6350 §6.7.7), and this one is "0".',
                'A PID source identifier has a CLIENTPIDMAP of its own (RFC 6350 §6.7.7), and "1" has none.',
            ],
            self::messagesIn($card),
        );
    }

    /**
     * **One finding per distinct identifier**, which is the word the MUST
     * uses: three properties sharing one unmapped source are one missing map,
     * and two unmapped sources are two.
     */
    public function testTheFindingsAreOnePerDistinctIdentifier(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.7']));
        $card->add(self::withPid('EMAIL', 'jdoe@example.com', ['4.7']));
        $card->add(self::withPid('URL', 'https://example.com/jane', ['5.7', '6.8']));

        self::assertSame(
            [
                'A PID source identifier has a CLIENTPIDMAP of its own (RFC 6350 §6.7.7), and "7" has none.',
                'A PID source identifier has a CLIENTPIDMAP of its own (RFC 6350 §6.7.7), and "8" has none.',
            ],
            self::messagesIn($card),
        );
    }

    /**
     * **The message says what the value was**, because somebody repairing a
     * card by hand has to find the line.
     */
    public function testTheMessageOfAMisshapenPairSaysWhatItHeld(): void
    {
        $card = self::card();

        $card->add(new Property('CLIENTPIDMAP', '1'));

        self::assertSame(
            ['CLIENTPIDMAP is a strictly positive integer, a semicolon and a URI '
                . '(RFC 6350 §6.7.7), and this one is "1".'],
            self::messagesIn($card),
        );
    }

    /**
     * **And so does the message about a source that is no identifier.**
     */
    public function testTheMessageOfABadSourceSaysWhatItHeld(): void
    {
        $card = self::card();

        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.0']));

        self::assertSame(
            ['A PID source identifier is a strictly positive integer (RFC 6350 §6.7.7), '
                . 'and this one is "0".'],
            self::messagesIn($card),
        );
    }

    /**
     * **A card with neither property nor parameter is asked nothing.**
     */
    public function testACardWithNeitherIsAskedNothing(): void
    {
        self::assertSame([], self::findingsIn(self::card()));
    }

    /**
     * **And a card of another memo is asked nothing either**, RFC 2426
     * defining neither `CLIENTPIDMAP` nor `PID` — the line
     * {@see Validator} already draws over `N`, `VERSION`, the cardinalities
     * and `MEMBER`.
     */
    #[DataProvider('cardsOfAnotherMemo')]
    public function testACardOfAnotherMemoIsAskedNothing(?string $version): void
    {
        $card = new Component('VCARD');

        if ($version !== null) {
            $card->add(new Property('VERSION', $version));
        }

        $card->add(new Property('FN', 'Jane Doe'));
        $card->add(new Property('N', 'Doe;Jane;;;'));
        $card->add(self::withPid('TEL', 'tel:+1-555-555-5555', ['3.0']));
        $card->add(new Property('CLIENTPIDMAP', '1'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function cardsOfAnotherMemo(): iterable
    {
        yield 'vCard 3.0, whose memo has neither' => ['3.0'];
        yield 'a version this library has not read' => ['2.1'];
    }

    /**
     * A 4.0 card with everything RFC 6350 asks of it and nothing more.
     */
    private static function card(): Component
    {
        $card = new Component('VCARD');

        $card->add(new Property('VERSION', '4.0'));
        $card->add(new Property('FN', 'Jane Doe'));

        return $card;
    }

    /**
     * A property carrying a `PID`, as §5.5 writes one.
     *
     * @param list<string> $pid
     */
    private static function withPid(string $name, string $value, array $pid): Property
    {
        return new Property($name, $value, [new Parameter('PID', $pid)]);
    }

    /**
     * @return list<array{Severity, string}>
     */
    private static function findingsIn(Component $object): array
    {
        return array_map(
            static fn (Finding $finding): array => [$finding->severity(), $finding->where()],
            (new Validator())->check($object),
        );
    }

    /**
     * @return list<string>
     */
    private static function messagesIn(Component $object): array
    {
        return array_map(
            static fn (Finding $finding): string => $finding->message(),
            (new Validator())->check($object),
        );
    }
}
