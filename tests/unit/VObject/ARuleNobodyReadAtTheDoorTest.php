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
use DavServices\VObject\Reader;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a recurrence rule nobody read at the door. P3-42.
 *
 * **A grammar kept everywhere but where it is asked for.** RFC 5545 §3.3.10
 * gives the `RECUR` value a closed grammar: `freq` is seven words, and
 * `recur-rule-part` is fourteen productions and no more. RFC 4791 §5.3.2.1
 * asks a PUT for "valid data for the media type being specified (i.e., MUST
 * contain valid iCalendar data)", and {@see Validator} is what the write path
 * asks since #261.
 *
 * ⚠ **Measured on `f9725f6`, fourteen shapes of a `RECUR` value drew no
 * finding whatever** — a frequency outside the seven, a rule part of no name,
 * the `x-name` rule part §A.3 withdrew, no `FREQ` at all, a `FREQ` twice,
 * `UNTIL` beside `COUNT`, a part twice, a day of the month outside its range,
 * `BYMONTHDAY` in a weekly rule, `BYYEARDAY` in a daily one, `BYWEEKNO` in a
 * monthly one, a lone `BYSETPOS`, a numeric `BYDAY` in a daily rule, and a
 * value holding no part at all. `Limits::mustTake()` took every one of them,
 * so `RRULE:FREQ=NEVER` was valid calendar data to this server.
 *
 * ## The decisions
 *
 * 📌 **Asked through `Recur\Rule::decode()`, not through a second grammar.**
 * That reader already answers every sentence of §3.3.10 — the matrix row says
 * so and {@see \DavServices\Tests\Unit\VObject\Recur\RuleTest} holds it — and
 * a grammar written twice is a grammar that drifts. What this rule adds is the
 * question, asked where the object is written rather than when a set happens
 * to be generated.
 *
 * 📌 **One finding for a property, not one for each sentence it breaks.** The
 * reader stops at the first thing it cannot read, and the finding says which
 * property to look at; what is wrong with it is the reader's own message,
 * which {@see \DavServices\VObject\Finding} does not carry — that one "quotes
 * the memo", as its own prose has it.
 *
 * 📌 **Every rule of a component is asked.** §3.8.5.3 says the property
 * "SHOULD NOT occur more than once", which is advice to whoever writes one and
 * no licence to skip a second — the same reading `Recur\ExpandedSet` already
 * makes of the plural in §3.8.5.1.
 *
 * 📌 **`EXRULE` is asked beside `RRULE`.** §A.3 withdrew the property but
 * R-RRULE-02 reads it where it is found, and a value this library acts on is a
 * value §3.3.10 governs.
 *
 * 📌 **An `x-param` on the property is no breach.** §A.3's fifth deprecation
 * takes the `x-name` rule part away and says in the same breath where it may
 * go instead: "x-param can be used on RECUR value type properties instead".
 * The parameter is not part of the value, so nothing of §3.3.10 is asked of
 * it.
 *
 * 📌 **The ABNF comments are asked with the productions.** §3.3.10 writes
 * "The FREQ rule part is REQUIRED, but MUST NOT occur more than once" and the
 * rules about which `BYxxx` part suits which frequency as comments inside the
 * grammar, and §2 settles what they weigh: "Comments with normative statements
 * should be treated as such."
 */
#[CoversClass(Validator::class)]
final class ARuleNobodyReadAtTheDoorTest extends TestCase
{
    private const OF_NO_RULE_GRAMMAR = 'Every RRULE value matches the RECUR grammar (RFC 5545 §3.3.10).';

    private const OF_NO_EXCEPTION_GRAMMAR =
        'Every EXRULE value matches the RECUR grammar (RFC 5545 §3.3.10).';

    /**
     * **Every shape the grammar does not admit is one finding.** Each of these
     * drew none at all on `f9725f6`, and `Recur\Rule::decode()` names every
     * one of them where a set is generated.
     */
    #[DataProvider('whatTheGrammarDoesNotAdmit')]
    public function testAShapeTheGrammarDoesNotAdmitIsOneFinding(string $value): void
    {
        self::assertSame(
            [self::OF_NO_RULE_GRAMMAR],
            self::findingsIn(self::eventWith('RRULE:' . $value . "\r\n")),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whatTheGrammarDoesNotAdmit(): iterable
    {
        yield 'a frequency outside the seven of `freq`' => ['FREQ=NEVER'];

        yield 'a rule part of no name `recur-rule-part` writes' => ['FREQ=DAILY;FOO=bar'];

        yield 'the `x-name` rule part §A.3 withdrew' => ['FREQ=DAILY;X-FOO=bar'];

        yield 'no FREQ at all, where the comment makes it REQUIRED' => ['COUNT=3'];

        yield 'a FREQ twice' => ['FREQ=DAILY;FREQ=WEEKLY'];

        yield 'UNTIL beside COUNT' => ['FREQ=DAILY;UNTIL=20260201T000000Z;COUNT=3'];

        yield 'another part twice' => ['FREQ=DAILY;INTERVAL=2;INTERVAL=3'];

        yield 'a day of the month outside 1 to 31' => ['FREQ=MONTHLY;BYMONTHDAY=32'];

        yield 'BYMONTHDAY in a weekly rule' => ['FREQ=WEEKLY;BYMONTHDAY=1'];

        yield 'BYYEARDAY in a daily rule' => ['FREQ=DAILY;BYYEARDAY=1'];

        yield 'BYWEEKNO outside a yearly rule' => ['FREQ=MONTHLY;BYWEEKNO=1'];

        yield 'a BYSETPOS with no other BYxxx to select from' => ['FREQ=DAILY;BYSETPOS=1'];

        yield 'a numeric BYDAY in a daily rule' => ['FREQ=DAILY;BYDAY=2MO'];

        yield 'a value holding no rule part at all' => [''];
    }

    /**
     * **And a rule the grammar does admit draws nothing**, without which every
     * case above would hold on a rule that refused all rules.
     */
    public function testARuleTheGrammarAdmitsDrawsNothing(): void
    {
        self::assertSame([], self::findingsIn(self::eventWith("RRULE:FREQ=DAILY;COUNT=3\r\n")));
    }

    /**
     * **A component carrying no rule at all is asked nothing**, which is the
     * other half of the same guard: the rule looks for a property that may not
     * be there.
     */
    public function testAComponentCarryingNoRuleIsAskedNothing(): void
    {
        self::assertSame([], self::findingsIn(self::eventWith('')));
    }

    /**
     * 📌 **Every rule of a component is asked.** §3.8.5.3's "SHOULD NOT occur
     * more than once" is advice to whoever writes one, so a second rule is
     * read like the first — and a sound rule beside a broken one does not
     * excuse it.
     *
     * **The second finding is that same SHOULD NOT**, which this library
     * already answered and answers as a {@see Severity::Warning}: a PUT stores
     * such an object, RFC 4791 §5.3.2.1 asking a resource for validity and not
     * for the memo's advice. It stands here to show that the two are separate
     * answers about one file.
     */
    public function testASoundRuleBesideABrokenOneDoesNotExcuseIt(): void
    {
        self::assertSame(
            [
                'RRULE is specified at most once, and is here 2 times.',
                self::OF_NO_RULE_GRAMMAR,
            ],
            self::findingsIn(self::eventWith("RRULE:FREQ=DAILY;COUNT=3\r\nRRULE:FREQ=NEVER\r\n")),
        );
    }

    /**
     * 📌 **`EXRULE` is asked beside `RRULE`**, §A.3 having withdrawn the
     * property while R-RRULE-02 reads it where it is found — and a value this
     * library acts on is a value §3.3.10 governs.
     */
    public function testAnExceptionRuleIsAskedTheSameGrammar(): void
    {
        self::assertSame(
            [self::OF_NO_EXCEPTION_GRAMMAR],
            self::findingsIn(self::eventWith("EXRULE:FREQ=NEVER\r\n")),
        );
    }

    /**
     * **And an exception rule the grammar admits draws nothing**, so the case
     * above does not read as a refusal of a withdrawn property.
     */
    public function testAnExceptionRuleTheGrammarAdmitsDrawsNothing(): void
    {
        self::assertSame([], self::findingsIn(self::eventWith("EXRULE:FREQ=DAILY;COUNT=3\r\n")));
    }

    /**
     * **Both names are answered where both are broken**, each under its own
     * name, because the finding says which property to look at.
     */
    public function testBothNamesAreAnsweredWhereBothAreBroken(): void
    {
        self::assertSame(
            [self::OF_NO_RULE_GRAMMAR, self::OF_NO_EXCEPTION_GRAMMAR],
            self::findingsIn(self::eventWith("RRULE:FREQ=NEVER\r\nEXRULE:FREQ=ALSO-NEVER\r\n")),
        );
    }

    /**
     * 📌 **An `x-param` on the property is no breach.** §A.3 takes the
     * `x-name` rule part away and says where it may go instead: "x-param can
     * be used on RECUR value type properties instead". A parameter is not part
     * of the value §3.3.10 governs.
     */
    public function testAnExtensionParameterOnThePropertyIsNoBreach(): void
    {
        self::assertSame(
            [],
            self::findingsIn(self::eventWith("RRULE;X-FOO=bar:FREQ=DAILY;COUNT=3\r\n")),
        );
    }

    /**
     * **A rule inside a time zone observance is asked too.** §3.6.5 writes
     * `rrule` into `tzprop`, which is the body both `standardc` and `daylightc`
     * take, and a zone whose onsets cannot be read is a zone no value referring
     * to it can be resolved against.
     */
    public function testARuleInsideATimeZoneObservanceIsAskedToo(): void
    {
        self::assertSame(
            [self::OF_NO_RULE_GRAMMAR],
            self::findingsIn(self::zoneWith("RRULE:FREQ=NEVER\r\n")),
        );
    }

    /**
     * **And a zone whose rule the grammar admits draws nothing**, which is
     * what keeps the case above from reading as a refusal of every observance
     * that carries a rule at all.
     */
    public function testAZoneWhoseRuleTheGrammarAdmitsDrawsNothing(): void
    {
        self::assertSame([], self::findingsIn(self::zoneWith("RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\n")));
    }

    /**
     * **Where the finding stands, under either name**: the component it is in,
     * and the property under the name this rule asked for — which is how every
     * neighbour in the same list is written, and which is why a rule written
     * small is found at all (RFC 5545 §3.1).
     *
     * @param string $name The property, as the memo spells it
     * @param string $message What is said about a value of that property
     */
    #[DataProvider('bothNamesOfTheType')]
    public function testTheFindingNamesThePropertyInTheComponentItIsIn(string $name, string $message): void
    {
        $findings = (new Validator())->check(
            self::objectOf(self::eventWith(strtolower($name) . ":FREQ=NEVER\r\n")),
        );

        self::assertCount(1, $findings);

        $finding = $findings[0] ?? self::fail('A rule in no form at all drew nothing.');

        self::assertSame('VCALENDAR/VEVENT/' . $name, $finding->where());
        self::assertSame($message, $finding->message());
        self::assertSame(Severity::Error, $finding->severity());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bothNamesOfTheType(): iterable
    {
        yield 'a recurrence rule' => ['RRULE', self::OF_NO_RULE_GRAMMAR];

        yield 'an exception rule' => ['EXRULE', self::OF_NO_EXCEPTION_GRAMMAR];
    }

    /**
     * The messages of everything wrong with that object.
     *
     * @return list<string>
     */
    private static function findingsIn(string $text): array
    {
        return array_map(
            static fn (Finding $finding): string => $finding->message(),
            (new Validator())->check(self::objectOf($text)),
        );
    }

    /**
     * The object that text holds.
     */
    private static function objectOf(string $text): Component
    {
        foreach ((new Reader($text))->objects() as $object) {
            return $object;
        }

        self::fail('The case built something that is no object at all.');
    }

    /**
     * A calendar holding one sound event, with those lines added to it.
     */
    private static function eventWith(string $lines): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:one@example.com\r\nDTSTAMP:20251201T000000Z\r\n"
            . "DTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\nSUMMARY:X\r\n"
            . $lines . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * A calendar holding one time zone, with those lines in its daylight
     * observance.
     */
    private static function zoneWith(string $lines): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:Example/Zone\r\n"
            . "BEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\n"
            . "TZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\n" . $lines
            . "END:DAYLIGHT\r\n"
            . "BEGIN:STANDARD\r\nDTSTART:19701025T030000\r\n"
            . "TZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nEND:STANDARD\r\n"
            . "END:VTIMEZONE\r\nEND:VCALENDAR\r\n";
    }
}
