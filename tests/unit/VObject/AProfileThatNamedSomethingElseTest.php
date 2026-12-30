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

use DavServices\CardDav\AddressObject;
use DavServices\Exception\Forbidden;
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
 * Test list for the value of `PROFILE`. P3-55.
 *
 * **RFC 2426 §2.1.3 is one sentence**: "If the PROFILE type is present, then
 * its value MUST be "VCARD"."
 *
 * **Measured on 30.12.2026 and written into the matrix at §2.1.3**: a 3.0 card
 * carrying `PROFILE:FOO` was read and the validator said nothing at all, so
 * `CardDav\AddressObject::mustHoldValidData()` stored it — where RFC 6352
 * §6.3.2.1 makes what a server stores answer to `CARDDAV:valid-address-data`.
 * Eight shapes were put through it and all eight came back silent, the empty
 * value among them.
 *
 * ## The comparison ignores case, and three sentences say so
 *
 * §2.1.3 writes the value as a quoted literal and does not say how to match
 * it. Three places do, and they agree:
 *
 * 1. **§4's own grammar**, under `;For name="PROFILE"`: "; Value MUST be the
 *    case insensitive value "VCARD" — quoted here with the memo's own missing
 *    closing quote and all, because that is where the sentence stops.
 * 2. **RFC 2425 §6.3 says what kind of value it is** — "Type valuetype: A
 *    profile name" — and **§5.4 says how a profile name is matched**:
 *    "Profile names are case insensitive (i.e., the profile name "vCard" is
 *    the same as "VCARD" and "vcard" and "vcArD")." Those four spellings are
 *    {@see self::spellingsTheMemoItselfPrints()}, taken from that sentence
 *    rather than invented.
 * 3. **RFC 2425 §6.3's own example prints one of those four**:
 *    `PROFILE:vCard`. A memo that spelled its example in a way its rule
 *    forbade would be a memo at odds with itself.
 *
 * 📌 **Whitespace is not spelling.** ` VCARD` is refused, because §5.4 writes
 * a profile name as `x-name / iana-token` and neither production admits a
 * `WSP`, while §4's `value = *VALUE-CHAR` with `VALUE-CHAR = WSP / VCHAR /
 * NON-ASCII` means the space really is part of the value rather than
 * something a reader may drop. Case insensitivity is about which letters, not
 * about what is around them.
 *
 * ## 📌 The rule is 3.0's alone, and the reading this rejects
 *
 * RFC 6350 A.2 lists what 4.0 removed — "The NAME, MAILER, LABEL, and CLASS
 * properties are no more" — and **`PROFILE` is not in that list**. Read alone,
 * that would make the property survive into 4.0 with §2.1.3's duty attached,
 * and this test would hold a 4.0 card to it.
 *
 * **A.1 is what decides it**: "[RFC2425] and [RFC2426] have been merged", and
 * what came out of the merge defines its properties in §6 and registers new
 * ones through IANA — A.1 again, "New vCard elements can be registered from
 * IANA". `PROFILE` is defined in neither place, so on a 4.0 card it is an
 * extension that RFC 6350 gives this library no sentence to judge. Holding it
 * to RFC 2426's sentence would hold a 4.0 card to a document it was not
 * written to, which is the line {@see Validator::CARDS} already draws over
 * `N`, the placement of `VERSION` and the cardinalities.
 *
 * 📌 **And a parameter on it is not this rule's business.** §4 writes `param =
 * ""` with "No parameters allowed" under `;For name="PROFILE"`, but §4 says of
 * itself that it "is provided to assist developers in building parsers", and
 * the matrix row for that section records where it loses to §3 — a reader
 * taking the grammar literally would refuse examples the memo prints beside
 * its own definitions. `PROFILE;LANGUAGE=en:VCARD` is judged by its value and
 * by nothing else here.
 */
#[CoversClass(Validator::class)]
#[CoversClass(AddressObject::class)]
final class AProfileThatNamedSomethingElseTest extends TestCase
{
    /**
     * **A card naming the format is taken as it stands**, which is the whole
     * of what §2.1.3 permits.
     */
    public function testAProfileNamingTheFormatIsTakenAsItStands(): void
    {
        self::assertSame([], self::findingsIn(self::card('3.0', 'VCARD')));
    }

    /**
     * **And it is matched whatever its spelling**, on the three sentences
     * above.
     */
    #[DataProvider('spellingsTheMemoItselfPrints')]
    public function testTheProfileIsMatchedWhateverItsSpelling(string $spelling): void
    {
        self::assertSame([], self::findingsIn(self::card('3.0', $spelling)));
    }

    /**
     * The four spellings of RFC 2425 §5.4's own sentence, and the fifth its
     * §6.3 example prints.
     *
     * @return iterable<string, array{string}>
     */
    public static function spellingsTheMemoItselfPrints(): iterable
    {
        yield 'as §2.1.3 writes it' => ['VCARD'];
        yield 'as §5.4 writes it first, which is also §6.3\'s example' => ['vCard'];
        yield 'all lower, which §5.4 calls the same' => ['vcard'];
        yield 'the mixture §5.4 prints to make the point' => ['vcArD'];
    }

    /**
     * **Anything else is refused**, the MUST being a MUST.
     */
    #[DataProvider('valuesThatNameNoVcard')]
    public function testAProfileNamingAnythingElseIsRefused(string $value): void
    {
        self::assertSame([[Severity::Error, 'VCARD/PROFILE']], self::findingsIn(self::card('3.0', $value)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatNameNoVcard(): iterable
    {
        yield 'another profile name altogether' => ['FOO'];
        yield 'nothing at all, which is still a value and still not "VCARD"' => [''];
        yield 'a name that begins like it' => ['VCARDS'];
        yield 'a name that ends like it' => ['X-VCARD'];
        yield 'the name with room around it, which §5.4 gives no production for' => [' VCARD'];
    }

    /**
     * **The message names the value the card actually says**, because that is
     * the line somebody has to change.
     */
    public function testTheMessageNamesTheValueTheCardSays(): void
    {
        self::assertSame(
            ['A PROFILE on a vCard names "VCARD" (RFC 2426 §2.1.3), and this one names "FOO".'],
            array_map(
                static fn (Finding $finding): string => $finding->message(),
                (new Validator())->check(self::card('3.0', 'FOO')),
            ),
        );
    }

    /**
     * **And the property is found whatever its name is spelled like**, which
     * {@see Component::properties()} answers for: RFC 2425 §5.8.2 has "Type names
     * and parameter names are case insensitive (e.g., the type name "fn" is
     * the same as "FN" and "Fn")". The path still spells the rule's own name,
     * because that is what somebody reading the finding has to look up.
     */
    public function testTheRuleFindsTheProfileWhateverItsNameIsSpelledLike(): void
    {
        $card = self::card('3.0', null);

        $card->add(new Property('profile', 'FOO'));

        self::assertSame([[Severity::Error, 'VCARD/PROFILE']], self::findingsIn($card));
    }

    /**
     * **A card with no `PROFILE` is asked nothing**, the sentence opening with
     * "If the PROFILE type is present".
     */
    public function testACardWithNoProfileIsAskedNothing(): void
    {
        self::assertSame([], self::findingsIn(self::card('3.0', null)));
    }

    /**
     * **Each line is judged on its own**, §2.1.3 being a rule about a value
     * rather than about the card: the one that names the format stays, and
     * the one that does not is the only thing said.
     */
    public function testTwoProfilesAreJudgedOneByOne(): void
    {
        $card = self::card('3.0', 'VCARD');

        $card->add(new Property('PROFILE', 'FOO'));

        self::assertSame(
            ['A PROFILE on a vCard names "VCARD" (RFC 2426 §2.1.3), and this one names "FOO".'],
            array_map(
                static fn (Finding $finding): string => $finding->message(),
                (new Validator())->check($card),
            ),
        );
    }

    /**
     * **And two wrong ones are two findings**, each naming its own value,
     * because two lines have to change. §2.1.3 says nothing about how many
     * there may be, and RFC 2426 writes no cardinality notation anywhere —
     * its one statement about how many is §4's ";A vCard object MUST include
     * the VERSION, FN and N types."
     */
    public function testTwoWrongProfilesAreTwoFindings(): void
    {
        $card = self::card('3.0', 'FOO');

        $card->add(new Property('PROFILE', 'BAR'));

        self::assertSame(
            [
                'A PROFILE on a vCard names "VCARD" (RFC 2426 §2.1.3), and this one names "FOO".',
                'A PROFILE on a vCard names "VCARD" (RFC 2426 §2.1.3), and this one names "BAR".',
            ],
            array_map(
                static fn (Finding $finding): string => $finding->message(),
                (new Validator())->check($card),
            ),
        );
    }

    /**
     * **A parameter on it is not refused for being there**, on §4's own
     * account of itself.
     */
    public function testAParameterOnTheProfileIsNotRefusedForIt(): void
    {
        $card = self::card('3.0', null);

        $card->add(new Property('PROFILE', 'VCARD', [new Parameter('LANGUAGE', ['en'])]));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **A card of another memo is asked nothing of this**, on the 📌 above.
     *
     * @param string|null $version The `VERSION` the card says, or null for a
     *                             card that says none
     */
    #[DataProvider('cardsOfAnotherMemo')]
    public function testACardOfAnotherMemoIsAskedNothing(?string $version): void
    {
        self::assertNotContains(
            [Severity::Error, 'VCARD/PROFILE'],
            self::findingsIn(self::card($version, 'FOO')),
        );
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function cardsOfAnotherMemo(): iterable
    {
        yield 'vCard 4.0, whose memo defines no PROFILE to judge' => ['4.0'];
        yield 'a version this library has not read' => ['2.1'];
        yield 'a card that says no version' => [null];
    }

    /**
     * **And the finding is an `Error`, so the store refuses the card** — which
     * is the promise `AddressObject::mustHoldValidData()`'s own DocBlock makes
     * and is therefore measured here rather than asserted in prose. RFC 6352
     * §6.3.2.1 is what it answers to.
     */
    public function testTheStoreRefusesACardWhoseProfileNamesSomethingElse(): void
    {
        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('A PROFILE on a vCard names "VCARD" (RFC 2426 §2.1.3), and this one names "FOO".');

        AddressObject::mustHoldValidData(self::card('3.0', 'FOO'));
    }

    /**
     * **And takes the one that names the format**, which is the other half of
     * that promise.
     */
    public function testTheStoreTakesACardWhoseProfileNamesTheFormat(): void
    {
        AddressObject::mustHoldValidData(self::card('3.0', 'vCard'));

        self::assertSame([], self::findingsIn(self::card('3.0', 'vCard')));
    }

    /**
     * A card with everything its version asks of it, and the `PROFILE` it
     * says — or none, where that is null.
     */
    private static function card(?string $version, ?string $profile): Component
    {
        $card = new Component('VCARD');

        if ($version !== null) {
            $card->add(new Property('VERSION', $version));
        }

        $card->add(new Property('FN', 'Jane Doe'));
        $card->add(new Property('N', 'Doe;Jane;;;'));

        if ($profile !== null) {
            $card->add(new Property('PROFILE', $profile));
        }

        return $card;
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
}
