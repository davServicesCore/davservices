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
 * Test list for the cardinality a vCard 4.0 property is given. P3-48.
 *
 * **RFC 6350 §3.3 writes the notation out in a table of four rows**, and two
 * of them say "exactly one":
 *
 *     | Cardinality | Meaning                                          |
 *     |      1      | Exactly one instance per vCard MUST be present.  |
 *     |      *1     | Exactly one instance per vCard MAY be present.   |
 *     |      1*     | One or more instances per vCard MUST be present. |
 *     |      *      | One or more instances per vCard MAY be present.  |
 *
 * `*1` is the one this test is about: the `MAY` governs whether the property
 * is there at all, and `exactly one` governs how many there may be once it
 * is. §5.4 settles any doubt by calling a second instance of such a property
 * **illegal** in so many words, twice — "(Two instances of the N property.)"
 * and "(The last line should probably have ALTID=2. But that would be
 * illegal because N has cardinality *1.)"
 *
 * **Measured on 29.12.2026 and written into the matrix at §6.2.2**: a card
 * carrying two `N` properties went into the store without a word.
 *
 * ## Which properties, and of which card
 *
 * Eight of RFC 6350's properties carry `*1` — `KIND` (§6.1.4), `N` (§6.2.2),
 * `BDAY` (§6.2.5), `ANNIVERSARY` (§6.2.6), `GENDER` (§6.2.7), `PRODID`
 * (§6.7.3), `REV` (§6.7.4) and `UID` (§6.7.6) — and they are counted in a
 * 4.0 card and nowhere else.
 *
 * 📌 **A 3.0 card is not counted, because RFC 2426 does not count.** Its
 * grammar is `vcard = … 1*(contentline) …` with no cardinality notation
 * anywhere in the memo, and the only thing its comment there asks is
 * presence: "A vCard object MUST include the VERSION, FN and N types."
 * Holding a 3.0 card to RFC 6350's table would be holding it to a document
 * it was not written to, which is the same line {@see Validator} already
 * draws over `N` and `VERSION`.
 *
 * ## The one rule that makes counting harder than counting
 *
 * 📌 **§5.4 says what an instance is**: "Property instances having the same
 * ALTID parameter value count as 1 toward cardinality." Two `N` lines
 * tagged `ALTID=1` are one logical property — the memo's own first example —
 * and the same section forbids the reverse reading: "Property instances
 * without the ALTID parameter MUST NOT be considered an alternative
 * representation of any other property instance."
 *
 * 📌 **And the tag is compared without regard to case.** §5.4 calls the
 * value "an opaque string" whose "sole purpose is to be compared for
 * equality", and says nothing about case. §3.3 then decides: "Parameter
 * values that are not explicitly defined as being case-sensitive are
 * case-insensitive." Opaque is not a definition of case-sensitivity, so the
 * default stands.
 */
#[CoversClass(Validator::class)]
final class ACardinalityNobodyCountedTest extends TestCase
{
    /**
     * **Twice is once too often**, for each of the eight.
     */
    #[DataProvider('propertiesAllowedAtMostOnce')]
    public function testAPropertyOfThisCardinalityIsRefusedTwice(string $name): void
    {
        $card = self::card('4.0');

        $card->add(new Property($name, 'a'));
        $card->add(new Property($name, 'b'));

        self::assertContains([Severity::Error, 'VCARD/' . $name], self::findingsIn($card));
    }

    /**
     * **And once is nobody's business**, which is the half of the count that
     * says what it does not reach.
     */
    #[DataProvider('propertiesAllowedAtMostOnce')]
    public function testOneOfThemIsNothingToSay(string $name): void
    {
        $card = self::card('4.0');

        $card->add(new Property($name, 'a'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function propertiesAllowedAtMostOnce(): iterable
    {
        yield 'KIND, §6.1.4' => ['KIND'];
        yield 'N, §6.2.2' => ['N'];
        yield 'BDAY, §6.2.5' => ['BDAY'];
        yield 'ANNIVERSARY, §6.2.6' => ['ANNIVERSARY'];
        yield 'GENDER, §6.2.7' => ['GENDER'];
        yield 'PRODID, §6.7.3' => ['PRODID'];
        yield 'REV, §6.7.4' => ['REV'];
        yield 'UID, §6.7.6' => ['UID'];
    }

    /**
     * **A property the table gives `*` is not counted at all**, whatever a
     * card carries of it: "One or more instances per vCard MAY be present."
     *
     * 📌 **`MEMBER` stood here until 29.12.2026**, and had to go the
     * day §6.6.5's own sentence was held: that property may be present only
     * on a card whose `KIND` is `group`, so three of it on the plain card
     * this case builds is a finding about the kind rather than the count.
     * Its `*` is exercised in {@see AMemberNoKindAllowedTest} instead, on a
     * card that is a group.
     */
    #[DataProvider('propertiesAllowedAnyNumberOfTimes')]
    public function testAPropertyOfTheOtherCardinalityIsNotCounted(string $name): void
    {
        $card = self::card('4.0');

        $card->add(new Property($name, 'a'));
        $card->add(new Property($name, 'b'));
        $card->add(new Property($name, 'c'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function propertiesAllowedAnyNumberOfTimes(): iterable
    {
        yield 'TITLE, §6.6.1' => ['TITLE'];
        yield 'NICKNAME, §6.2.3' => ['NICKNAME'];
        yield 'EMAIL, §6.4.2' => ['EMAIL'];
        yield 'URL, §6.7.8' => ['URL'];
    }

    /**
     * **The memo's own first example.** Two `N` lines tagged with one `ALTID`
     * are two renderings of one name, and §5.4 counts them as 1.
     */
    public function testAlternativeRepresentationsOfOnePropertyCountAsOne(): void
    {
        $card = self::card('4.0');

        $card->add(self::alternative('N', 'Yamada;Taro;;;', '1'));
        $card->add(self::alternative('N', '山田;太郎;;;', '1'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **And the memo's own third example**, the one it calls "legal but
     * questionable": three lines, one `ALTID`, one logical property. Whether
     * the author meant it is not a validator's question.
     */
    public function testThreeOfThemStillCountAsOne(): void
    {
        $card = self::card('4.0');

        $card->add(self::alternative('N', 'Yamada;Taro;;;', '1'));
        $card->add(self::alternative('N', 'Smith;John;;;', '1'));
        $card->add(self::alternative('N', 'Schmidt;Hans;;;', '1'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **Two tags are two properties**, which is the reason §5.4's last
     * example is illegal: giving the third line `ALTID=2` would make the card
     * carry two of a property that may carry one.
     */
    public function testTwoTagsAreTwoProperties(): void
    {
        $card = self::card('4.0');

        $card->add(self::alternative('N', 'Yamada;Taro;;;', '1'));
        $card->add(self::alternative('N', 'Smith;John;;;', '2'));

        self::assertContains([Severity::Error, 'VCARD/N'], self::findingsIn($card));
    }

    /**
     * **An instance with no tag is nobody's alternative**, in §5.4's own
     * words: "Property instances without the ALTID parameter MUST NOT be
     * considered an alternative representation of any other property
     * instance." This is the example the memo marks "while this one would
     * not".
     */
    public function testAnInstanceWithNoTagIsNobodysAlternative(): void
    {
        $card = self::card('4.0');

        $card->add(self::alternative('N', 'Yamada;Taro;;;', '1'));
        $card->add(new Property('N', 'Yamada;Taro;;;'));

        self::assertContains([Severity::Error, 'VCARD/N'], self::findingsIn($card));
    }

    /**
     * **A tag written with no value is no tag.** §5.4's "sole purpose is to
     * be compared for equality against other ALTID parameter values" gives a
     * valueless one nothing to compare, so the two lines stay two.
     */
    public function testATagWithNoValueIsNoTag(): void
    {
        $card = self::card('4.0');

        $card->add(new Property('N', 'a', [new Parameter('ALTID')]));
        $card->add(new Property('N', 'b', [new Parameter('ALTID')]));

        self::assertContains([Severity::Error, 'VCARD/N'], self::findingsIn($card));
    }

    /**
     * **The tag is matched whatever its spelling**, §3.3 deciding where §5.4
     * is silent: "Parameter values that are not explicitly defined as being
     * case-sensitive are case-insensitive."
     */
    public function testTheTagIsMatchedWhateverItsSpelling(): void
    {
        $card = self::card('4.0');

        $card->add(self::alternative('N', 'Yamada;Taro;;;', 'jp'));
        $card->add(self::alternative('N', '山田;太郎;;;', 'JP'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **And the parameter is found whatever its own spelling**, §3.3 again:
     * "Property names and parameter names are case-insensitive."
     */
    public function testTheParameterIsFoundWhateverItsOwnSpelling(): void
    {
        $card = self::card('4.0');

        $card->add(new Property('N', 'a', [new Parameter('altid', ['1'])]));
        $card->add(new Property('N', 'b', [new Parameter('AltId', ['1'])]));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **The message says how many there are**, because somebody repairing a
     * card by hand wants to know whether it is two or twenty, and which
     * section of the memo says so.
     */
    public function testTheMessageSaysHowManyAndWhichSection(): void
    {
        $card = self::card('4.0');

        $card->add(new Property('N', 'a'));
        $card->add(new Property('N', 'b'));
        $card->add(new Property('N', 'c'));

        self::assertSame(
            ['N is allowed at most once per vCard (RFC 6350 §6.2.2), and this card has 3 of it.'],
            array_map(
                static fn (Finding $finding): string => $finding->message(),
                (new Validator())->check($card),
            ),
        );
    }

    /**
     * **A 3.0 card is not counted**, because RFC 2426 has no such table: its
     * grammar is `1*(contentline)` and its only cardinality statement is the
     * comment "A vCard object MUST include the VERSION, FN and N types."
     */
    public function testACardOfThreePointZeroIsNotCounted(): void
    {
        $card = self::card('3.0');

        $card->add(new Property('N', 'Yamada;Taro;;;'));
        $card->add(new Property('N', 'Smith;John;;;'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **Nor is a card of a version this library has not read**, which is the
     * silence {@see Validator} already keeps over everything else such a card
     * holds.
     */
    public function testACardOfAVersionNobodyHereHasReadIsNotCounted(): void
    {
        $card = self::card('2.1');

        $card->add(new Property('N', 'Yamada;Taro;;;'));
        $card->add(new Property('N', 'Smith;John;;;'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **And neither is a card with no `VERSION` at all.** It cannot say which
     * memo it was written to, and the one thing that is certainly wrong with
     * it — the missing `VERSION` — is answered where §6.7.9 is answered.
     */
    public function testACardWithNoVersionIsNotCounted(): void
    {
        $card = new Component('VCARD');

        $card->add(new Property('FN', 'Ada Lovelace'));
        $card->add(new Property('N', 'Lovelace;Ada;;;'));
        $card->add(new Property('N', 'King;Augusta;;;'));

        self::assertSame([[Severity::Warning, 'VCARD/VERSION']], self::findingsIn($card));
    }

    /**
     * **Nothing of this is asked of an iCalendar object**, whose `*1` is RFC
     * 5545's own and already answered: two `UID` properties in a `VEVENT` are
     * counted there, and a `VCALENDAR` carrying two of anything is not this
     * table's business.
     */
    public function testACalendarIsNotAskedTheVcardTable(): void
    {
        $event = new Component('VEVENT');

        $event->add(new Property('UID', 'a'));
        $event->add(new Property('DTSTAMP', '20261229T100000Z'));
        $event->add(new Property('DTSTART', '20261229T120000Z'));

        $calendar = new Component('VCALENDAR');

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(new Property('PRODID', '-//x//y//EN'));
        $calendar->add(new Property('REV', '20261229T100000Z'));
        $calendar->add(new Property('REV', '20261229T110000Z'));
        $calendar->add($event);

        self::assertSame([], self::findingsIn($calendar));
    }

    /**
     * A 4.0 card with everything RFC 6350 asks of it and nothing more.
     */
    private static function card(string $version): Component
    {
        $card = new Component('VCARD');

        $card->add(new Property('VERSION', $version));
        $card->add(new Property('FN', 'Ada Lovelace'));

        return $card;
    }

    /**
     * One rendering of a logical property, tagged as §5.4 tags one.
     */
    private static function alternative(string $name, string $value, string $tag): Property
    {
        return new Property($name, $value, [new Parameter('ALTID', [$tag])]);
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
