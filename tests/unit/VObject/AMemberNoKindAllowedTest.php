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
use DavServices\VObject\Property;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for `MEMBER` against the `KIND` of the card. P3-49.
 *
 * **RFC 6350 §6.6.5 says it in one sentence**: "This property MUST NOT be
 * present unless the value of the KIND property is 'group'." §6.1.4 says the
 * same thing from the other side, and says it twice over — "An organization
 * vCard will not (in fact, MUST NOT) contain MEMBER properties".
 *
 * **Measured on 29.12.2026 and written into the matrix at §6.1.4**: a card
 * saying `KIND:org` and carrying a `MEMBER` went into the store, and so did
 * one carrying a `MEMBER` with no `KIND` at all.
 *
 * ## An absent `KIND` is not an open question
 *
 * §6.1.4: "If this property is absent, 'individual' MUST be assumed as the
 * default." So a card with a `MEMBER` and no `KIND` is an individual with
 * members, which is what §6.6.5 forbids. The MUST settles it; nothing here
 * has to guess.
 *
 * ## 📌 Where the two sections pull against each other, and who wins
 *
 * §6.1.4 provides for kinds this memo does not define — an `x-name` or an
 * `iana-token` registered later — and says what to do with one: the
 * implementation "SHOULD act in a neutral way, which usually means treating
 * the vCard as though its kind were 'individual'". Read alone, that would
 * make `KIND:X-TEAM` plus a `MEMBER` an individual with members, and §6.6.5
 * would refuse the card.
 *
 * **The next sentence of §6.1.4 is what decides it**: "The presence of MEMBER
 * properties MAY, however, be taken as an indication that the unknown kind is
 * an extension of 'group'." That `MAY` is written for exactly this
 * situation, and it is the stronger word here — a `SHOULD` describing what
 * "usually" happens, against an explicit permission for the one case in
 * hand. So a kind this memo does not define carries its members.
 *
 * 📌 **The reading this rejects** is to refuse such a card, which would be
 * the safer-looking choice and the wrong one: §10.3.4 exists to register new
 * kinds, and a store that refused every group-like kind until it had read
 * the registration would make the registry useless. The MUST NOT is about
 * the four values the memo defines.
 *
 * ## 📌 And the four values are matched whatever their spelling
 *
 * §6.1.4 writes them as ABNF literals — `KIND-value = "individual" /
 * "group" / "org" / "location"` — and §3.3 says what notation that is: "The
 * following ABNF uses the notation of [RFC5234]". RFC 5234 §2.3 then says
 * what a literal means: "ABNF strings are case insensitive and the character
 * set for these strings is US-ASCII." So `KIND:GROUP` is `KIND:group`, which
 * is also why §6.1.1 saying "The value is case-insensitive" of `BEGIN` is a
 * restatement rather than news.
 */
#[CoversClass(Validator::class)]
final class AMemberNoKindAllowedTest extends TestCase
{
    private const MEMBER = 'urn:uuid:03a0e51f-d1aa-4385-8a53-e29025acd8af';

    /**
     * **A group carries its members**, which is the whole purpose of the
     * property, and carries any number of them: §6.6.5 gives it cardinality
     * `*`.
     */
    public function testAGroupCarriesItsMembers(): void
    {
        $card = self::card('4.0', 'group');

        $card->add(new Property('MEMBER', self::MEMBER));
        $card->add(new Property('MEMBER', 'mailto:board@example.com'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **And no other kind this memo defines may carry one.**
     *
     * @param string|null $kind The `KIND` the card says, or null for a card
     *                          that says none
     */
    #[DataProvider('kindsThatCarryNoMembers')]
    public function testAKindThatIsNoGroupCarriesNoMember(?string $kind): void
    {
        $card = self::card('4.0', $kind);

        $card->add(new Property('MEMBER', self::MEMBER));

        self::assertContains([Severity::Error, 'VCARD/MEMBER'], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function kindsThatCarryNoMembers(): iterable
    {
        yield 'an organization, which §6.1.4 forbids in so many words' => ['org'];
        yield 'an individual' => ['individual'];
        yield 'a location' => ['location'];
        yield 'no KIND at all, which §6.1.4 reads as an individual' => [null];
    }

    /**
     * **The four values are matched whatever their spelling**, RFC 5234 §2.3
     * saying what an ABNF literal means.
     */
    #[DataProvider('groupHoweverItIsSpelled')]
    public function testTheKindIsMatchedWhateverItsSpelling(string $spelling): void
    {
        $card = self::card('4.0', $spelling);

        $card->add(new Property('MEMBER', self::MEMBER));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function groupHoweverItIsSpelled(): iterable
    {
        yield 'shouted' => ['GROUP'];
        yield 'as the memo writes it' => ['group'];
        yield 'mixed' => ['Group'];
    }

    /**
     * **And a kind this memo does not define carries its members**, on
     * §6.1.4's own permission: "The presence of MEMBER properties MAY,
     * however, be taken as an indication that the unknown kind is an
     * extension of 'group'."
     */
    #[DataProvider('kindsThisMemoDoesNotDefine')]
    public function testAKindNobodyHereKnowsCarriesItsMembers(string $kind): void
    {
        $card = self::card('4.0', $kind);

        $card->add(new Property('MEMBER', self::MEMBER));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function kindsThisMemoDoesNotDefine(): iterable
    {
        yield 'an x-name, which §6.1.4 provides for' => ['X-TEAM'];
        yield 'an iana-token registered after this memo' => ['application'];
        yield 'a value that merely begins like one it defines' => ['grouping'];
    }

    /**
     * **A card with no `MEMBER` is asked nothing**, whatever its kind — the
     * half of the rule that says what it does not reach.
     *
     * @param string|null $kind The `KIND` the card says, or null for none
     */
    #[DataProvider('kindsWithNoMemberOnThem')]
    public function testACardWithNoMemberIsAskedNothing(?string $kind): void
    {
        self::assertSame([], self::findingsIn(self::card('4.0', $kind)));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function kindsWithNoMemberOnThem(): iterable
    {
        yield 'an organization' => ['org'];
        yield 'a group with no members, which §6.1.4 calls an abstract grouping' => ['group'];
        yield 'no KIND at all' => [null];
    }

    /**
     * **Several members are one finding, not one each.** The card breaks the
     * rule once, by being the kind it is; saying so per line would bury the
     * one thing that has to change.
     */
    public function testSeveralMembersAreOneFinding(): void
    {
        $card = self::card('4.0', 'org');

        $card->add(new Property('MEMBER', self::MEMBER));
        $card->add(new Property('MEMBER', 'mailto:board@example.com'));
        $card->add(new Property('MEMBER', 'https://example.com/jane'));

        self::assertSame([[Severity::Error, 'VCARD/MEMBER']], self::findingsIn($card));
    }

    /**
     * **The message names the kind the card actually says**, because that is
     * the line somebody has to change, and the value may be one this memo
     * never defined.
     */
    public function testTheMessageNamesTheKindTheCardSays(): void
    {
        $card = self::card('4.0', 'org');

        $card->add(new Property('MEMBER', self::MEMBER));

        self::assertSame(
            ['MEMBER is present only on a card whose KIND is "group" (RFC 6350 §6.6.5), and this one is "org".'],
            array_map(
                static fn (Finding $finding): string => $finding->message(),
                (new Validator())->check($card),
            ),
        );
    }

    /**
     * **And the message says `individual` where the card says nothing**,
     * because that is what §6.1.4 makes the card mean: "If this property is
     * absent, 'individual' MUST be assumed as the default."
     */
    public function testTheMessageNamesTheDefaultWhereTheCardSaysNothing(): void
    {
        $card = self::card('4.0', null);

        $card->add(new Property('MEMBER', self::MEMBER));

        self::assertSame(
            ['MEMBER is present only on a card whose KIND is "group" (RFC 6350 §6.6.5), '
                . 'and this one is "individual", which is what a card saying no KIND is.'],
            array_map(
                static fn (Finding $finding): string => $finding->message(),
                (new Validator())->check($card),
            ),
        );
    }

    /**
     * **A 3.0 card is asked nothing of this**, because RFC 2426 has no
     * `MEMBER` property and no `KIND` property to hold one against. Holding
     * such a card to RFC 6350's sentence would hold it to a document it was
     * not written to, which is the line {@see Validator} already draws over
     * `N`, `VERSION` and the cardinalities.
     */
    #[DataProvider('cardsOfAnotherMemo')]
    public function testACardOfAnotherMemoIsAskedNothing(?string $version): void
    {
        $card = new Component('VCARD');

        if ($version !== null) {
            $card->add(new Property('VERSION', $version));
        }

        $card->add(new Property('FN', 'The Doe family'));
        $card->add(new Property('KIND', 'org'));
        $card->add(new Property('MEMBER', self::MEMBER));

        self::assertNotContains([Severity::Error, 'VCARD/MEMBER'], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function cardsOfAnotherMemo(): iterable
    {
        yield 'vCard 3.0, whose memo has neither property' => ['3.0'];
        yield 'a version this library has not read' => ['2.1'];
        yield 'a card that says no version' => [null];
    }

    /**
     * A 4.0 card with everything RFC 6350 asks of it, and the kind it says.
     */
    private static function card(string $version, ?string $kind): Component
    {
        $card = new Component('VCARD');

        $card->add(new Property('VERSION', $version));
        $card->add(new Property('FN', 'The Doe family'));

        if ($kind !== null) {
            $card->add(new Property('KIND', $kind));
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
