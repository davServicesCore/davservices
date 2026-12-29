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
 * Test list for where a `PID` may stand, and what it may say. P3-51.
 *
 * **RFC 6350 §5.5 gives the parameter two rules and one permission.** The
 * permission is "It MAY appear more than once in a given property", which
 * asks nothing of anybody. The rules are these:
 *
 * > It MUST NOT appear on properties that may have only one instance per
 * > vCard.
 *
 * > Its value is either a single small positive integer or a pair of small
 * > positive integers separated by a dot.
 *
 * and the second is written again as grammar: `pid-param = "PID=" pid-value
 * *("," pid-value)` with `pid-value = 1*DIGIT ["." 1*DIGIT]`.
 *
 * **Measured on 29.12.2026** at the seam every `PUT` of a card goes through,
 * {@see \DavServices\CardDav\AddressObject::mustHoldValidData()}: a
 * `BDAY;PID=1`, a `TEL;PID=0`, a `TEL;PID` written with no value at all and
 * a `VERSION;PID=1` were every one of them taken without a word. With these
 * rules each is refused under `CARDDAV:valid-address-data` (RFC 6352
 * §6.3.2.1), while a `TEL;PID=1` and a 3.0 card carrying `N;PID=0` are taken
 * as before.
 *
 * ## 📌 Which properties may have only one instance
 *
 * §5.5 names none of them; it names a cardinality, and §3.3's table says
 * which cardinalities mean one — `1` for "Exactly one instance per vCard MUST
 * be present" and `*1` for "Exactly one instance per vCard MAY be present".
 * `Validator::ONCE_AT_MOST` has held the eight `*1` properties since
 * 29.12.2026, and `VERSION` (§6.7.9) is the one of cardinality `1` a
 * validator ever sees: `BEGIN` and `END` are structure before anything here
 * could look.
 *
 * 📌 **`FN` is not among them.** §6.2.1 gives it `1*`, which §3.3 reads as
 * "One or more instances per vCard MUST be present" — a floor, not a
 * ceiling — so a card may carry several and a `PID` may tell them apart.
 *
 * 📌 **And `CLIENTPIDMAP` is not among them either**, its cardinality being
 * `*`. What keeps a `PID` off that property is §6.7.7's own special
 * exception, held since 29.12.2026 and asked in
 * {@see Validator::pidSourcesAreMapped()}, so this rule leaves it alone
 * rather than saying the same thing twice.
 *
 * ## 📌 "Small" is not refused at any number
 *
 * §5.5 asks for "a single small positive integer" and §6.7.7 calls its own
 * first field "a small integer", and neither names a bound: the grammar both
 * of them write is `1*DIGIT`, with no length in it. A refusal needs a number
 * to refuse at, and a number nobody wrote down would refuse cards this memo
 * admits — so an integer of twenty-one digits is read as the identifier it
 * is, and the word reads as advice to whoever writes a `PID`.
 *
 * ## 📌 Where this rule stops and §6.7.7 begins
 *
 * A `pid-value` has two fields and the sections divide them. The second —
 * the source identifier — is §6.7.7's: "the source identifier is the second
 * field in a PID parameter instance", which must be strictly positive and
 * must have a `CLIENTPIDMAP`. That is asked already. **So what is asked here
 * is the first field**, and the shape of the value as a whole. Asking both
 * halves in both places would report one fault twice, and a list of findings
 * that says a thing twice is worth less than one that says it once.
 */
#[CoversClass(Validator::class)]
final class AnIdentifierNobodyPlacedTest extends TestCase
{
    private const URI = 'urn:uuid:3df403f4-5924-4bb7-b077-3c711d9eb34b';

    /**
     * **A property that may have only one instance carries no `PID`.**
     */
    #[DataProvider('propertiesWithOneInstanceOnly')]
    public function testAPropertyWithOneInstanceOnlyCarriesNoIdentifier(string $name): void
    {
        $card = self::card();

        $card->add(new Property($name, 'a', [new Parameter('PID', ['1'])]));

        self::assertContains([Severity::Error, 'VCARD/' . $name . ';PID'], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function propertiesWithOneInstanceOnly(): iterable
    {
        yield 'KIND, cardinality *1' => ['KIND'];
        yield 'N, cardinality *1' => ['N'];
        yield 'BDAY, cardinality *1' => ['BDAY'];
        yield 'ANNIVERSARY, cardinality *1' => ['ANNIVERSARY'];
        yield 'GENDER, cardinality *1' => ['GENDER'];
        yield 'PRODID, cardinality *1' => ['PRODID'];
        yield 'REV, cardinality *1' => ['REV'];
        yield 'UID, cardinality *1' => ['UID'];
    }

    /**
     * **And `VERSION` carries none either**, §6.7.9 giving it cardinality
     * `1`: "Exactly one instance per vCard MUST be present."
     */
    public function testTheVersionCarriesNoIdentifier(): void
    {
        $card = new Component('VCARD');

        $card->add(new Property('VERSION', '4.0', [new Parameter('PID', ['1'])]));
        $card->add(new Property('FN', 'Jane Doe'));

        self::assertSame([self::saidOf('VERSION', '6.7.9')], self::messagesIn($card));
    }

    /**
     * **The refusal names the property and the section that counts it**, so
     * whoever wrote the card can see which of the two cardinalities meaning
     * one instance it ran into.
     */
    #[DataProvider('propertiesAndTheSectionsThatCountThem')]
    public function testTheRefusalNamesThePropertyAndItsSection(string $name, string $section): void
    {
        $card = self::card();

        $card->add(new Property($name, 'a', [new Parameter('PID', ['1'])]));

        self::assertSame([self::saidOf($name, $section)], self::messagesIn($card));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function propertiesAndTheSectionsThatCountThem(): iterable
    {
        yield 'BDAY, which §6.2.5 gives *1' => ['BDAY', '6.2.5'];
        yield 'UID, which §6.7.6 gives *1' => ['UID', '6.7.6'];
    }

    /**
     * **A property that may have several carries one freely**, which is the
     * half of the rule that says what it does not reach.
     */
    #[DataProvider('propertiesWithSeveralInstances')]
    public function testAPropertyWithSeveralInstancesCarriesOneFreely(string $name): void
    {
        $card = self::card();

        $card->add(new Property($name, 'a', [new Parameter('PID', ['1'])]));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function propertiesWithSeveralInstances(): iterable
    {
        yield 'TEL, cardinality *' => ['TEL'];
        yield 'EMAIL, cardinality *' => ['EMAIL'];
        yield 'NICKNAME, cardinality *' => ['NICKNAME'];
        yield 'FN, cardinality 1*, which is a floor' => ['FN'];
        yield 'an extension nobody here has read' => ['X-SOMETHING'];
    }

    /**
     * **The name is matched whatever its spelling**, §3.3: "Property names
     * and parameter names are case-insensitive (e.g., the property name 'fn'
     * is the same as 'FN' and 'Fn')."
     */
    public function testTheNameIsMatchedWhateverItsSpelling(): void
    {
        $card = self::card();

        $card->add(new Property('bday', 'a', [new Parameter('pid', ['1'])]));

        self::assertContains([Severity::Error, 'VCARD/bday;PID'], self::findingsIn($card));
    }

    /**
     * **A value that is no `pid-value` is refused**, the first field being
     * what this section answers for.
     */
    #[DataProvider('valuesThatAreNoIdentifier')]
    public function testAValueThatIsNoIdentifierIsRefused(string $value): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', [$value])]));

        self::assertContains([Severity::Error, 'VCARD/TEL;PID'], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatAreNoIdentifier(): iterable
    {
        yield 'zero, which is no positive integer' => ['0'];
        yield 'zero however it is written' => ['00'];
        yield 'nothing at all' => [''];
        yield 'a word' => ['x'];
        yield 'a number with a letter after it' => ['1x'];
        yield 'a number with a letter before it' => ['x1'];
        yield 'a signed number, which 1*DIGIT does not admit' => ['+1'];
        yield 'a number with a space in front of it' => [' 1'];
        yield 'a dot and nothing before it' => ['.1'];
    }

    /**
     * **And one that is a `pid-value` is read as it stands.**
     */
    #[DataProvider('valuesThatAreIdentifiers')]
    public function testAValueThatIsAnIdentifierIsRead(string $value): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', [$value])]));
        $card->add(new Property('CLIENTPIDMAP', '1;' . self::URI));
        $card->add(new Property('CLIENTPIDMAP', '2;urn:uuid:d89c9c7a-2e1b-4832-82de-7e992d95faa5'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatAreIdentifiers(): iterable
    {
        yield 'a single integer, which needs no map' => ['7'];
        yield 'a pair' => ['3.1'];
        yield 'a pair naming the other map' => ['3.2'];
        yield 'an integer of several digits' => ['42'];
        yield 'an integer written with a leading zero' => ['07'];
        yield 'an integer far larger than small' => ['999999999999999999999'];
    }

    /**
     * **A `PID` written with no value at all is no `PID`.** §5.5's grammar
     * is `pid-param = "PID=" pid-value *("," pid-value)` — one value at
     * least — and a parameter with none says nothing about which instance it
     * means.
     */
    public function testAnIdentifierWithNoValueIsRefused(): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID')]));

        self::assertSame(
            ['A PID carries at least one value (RFC 6350 §5.5), and this one carries none.'],
            self::messagesIn($card),
        );
    }

    /**
     * **Every value of the parameter is read, not the first.** §5.5 admits
     * several — `*("," pid-value)` — and a card that is wrong in the second
     * is wrong.
     */
    public function testEveryValueIsRead(): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', ['1', '0'])]));

        self::assertSame(
            ['A PID value is a strictly positive integer, with a source identifier after a dot '
                . 'where there is one (RFC 6350 §5.5), and this one is "0".'],
            self::messagesIn($card),
        );
    }

    /**
     * **Every value that is wrong is said, not the first of them.** §5.5
     * admits a list — "Multiple values may be encoded in a single PID
     * parameter by separating the values with a comma ','." — and a reader
     * told about one of two faults would mend the card and be refused again.
     */
    public function testEveryValueThatIsWrongIsSaid(): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', ['0', 'x'])]));

        self::assertSame(
            [
                'A PID value is a strictly positive integer, with a source identifier after a dot '
                    . 'where there is one (RFC 6350 §5.5), and this one is "0".',
                'A PID value is a strictly positive integer, with a source identifier after a dot '
                    . 'where there is one (RFC 6350 §5.5), and this one is "x".',
            ],
            self::messagesIn($card),
        );
    }

    /**
     * **And both of §5.5's rules are said where one `PID` breaks both.** A
     * `BDAY;PID=0` stands where no `PID` may stand *and* says what no
     * `pid-value` may say, and mending either one alone leaves the card
     * refused.
     */
    public function testBothRulesAreSaidWhereOnePidBreaksBoth(): void
    {
        $card = self::card();

        $card->add(new Property('BDAY', '19700101', [new Parameter('PID', ['0'])]));

        self::assertSame(
            [
                self::saidOf('BDAY', '6.2.5'),
                'A PID value is a strictly positive integer, with a source identifier after a dot '
                    . 'where there is one (RFC 6350 §5.5), and this one is "0".',
            ],
            self::messagesIn($card),
        );
    }

    /**
     * **And several values that are all right are all right**, the
     * permission "It MAY appear more than once in a given property" asking
     * nothing of anybody.
     */
    public function testSeveralValuesAreNothingToSay(): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', ['3.1', '4.1'])]));
        $card->add(new Property('CLIENTPIDMAP', '1;' . self::URI));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **The refusal quotes the value whole, not the field it read.** A
     * reader looking for `0.1` in the card would not find a bare `0`
     * anywhere in it.
     */
    public function testTheRefusalQuotesTheValueWhole(): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', ['0.1'])]));
        $card->add(new Property('CLIENTPIDMAP', '1;' . self::URI));

        self::assertSame(
            ['A PID value is a strictly positive integer, with a source identifier after a dot '
                . 'where there is one (RFC 6350 §5.5), and this one is "0.1".'],
            self::messagesIn($card),
        );
    }

    /**
     * **The first field ends at the first dot.** `1.2.3` names the instance
     * `1`, which is a `pid-value`'s first field as §5.5 writes it, and
     * leaves the rest to §6.7.7 — which finds it is no source identifier.
     * One value, one fault.
     */
    public function testTheFirstFieldEndsAtTheFirstDot(): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', ['1.2.3'])]));

        self::assertSame(
            ['A PID source identifier is a strictly positive integer (RFC 6350 §6.7.7), '
                . 'and this one is "2.3".'],
            self::messagesIn($card),
        );
    }

    /**
     * **The second field stays §6.7.7's**, so a value whose source
     * identifier is wrong is reported once and under that section.
     */
    public function testASourceIdentifierIsNotReportedTwice(): void
    {
        $card = self::card();

        $card->add(new Property('TEL', 'tel:+1-555-555-5555', [new Parameter('PID', ['1.0'])]));

        self::assertSame(
            ['A PID source identifier is a strictly positive integer (RFC 6350 §6.7.7), '
                . 'and this one is "0".'],
            self::messagesIn($card),
        );
    }

    /**
     * **And a `PID` on a `CLIENTPIDMAP` stays §6.7.7's too**, that property
     * having cardinality `*` and its own special exception.
     */
    public function testAnIdentifierOnAMapIsNotReportedTwice(): void
    {
        $card = self::card();

        $card->add(new Property('CLIENTPIDMAP', '1;' . self::URI, [new Parameter('PID', ['1'])]));

        self::assertSame(
            ['A PID is not applied to CLIENTPIDMAP (RFC 6350 §6.7.7), '
                . 'which calls that out as a special exception.'],
            self::messagesIn($card),
        );
    }

    /**
     * **A card with no `PID` anywhere is asked nothing.**
     */
    public function testACardWithNoIdentifierIsAskedNothing(): void
    {
        $card = self::card();

        $card->add(new Property('BDAY', '19700101'));
        $card->add(new Property('TEL', 'tel:+1-555-555-5555'));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * **And a card of another memo is asked nothing either**, RFC 2426
     * having no `PID` parameter at all.
     */
    #[DataProvider('cardsOfAnotherMemo')]
    public function testACardOfAnotherMemoIsAskedNothing(string $version): void
    {
        $card = new Component('VCARD');

        $card->add(new Property('VERSION', $version));
        $card->add(new Property('FN', 'Jane Doe'));
        $card->add(new Property('N', 'Doe;Jane;;;', [new Parameter('PID', ['0'])]));

        self::assertSame([], self::findingsIn($card));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cardsOfAnotherMemo(): iterable
    {
        yield 'vCard 3.0, whose memo has no PID' => ['3.0'];
        yield 'a version this library has not read' => ['2.1'];
    }

    /**
     * What the refusal says of a property a vCard may have one instance of.
     */
    private static function saidOf(string $name, string $section): string
    {
        return sprintf(
            'A PID tells one instance of a property from another (RFC 6350 §5.5), '
                . 'and a vCard may have only one %s (§%s).',
            $name,
            $section,
        );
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
