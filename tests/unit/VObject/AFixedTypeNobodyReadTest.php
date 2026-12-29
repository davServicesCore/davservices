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

use DavServices\VObject\Reader;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the form of a value whose type is **fixed** rather than
 * chosen. RFC 5545 §3.8.1.6, §3.8.1.11, §3.8.2.5, §3.8.2.7 and §3.8.6.3.
 *
 * Six properties may be written in more than one value type, and since
 * 29.12.2026 each of those is held to the type it declares (§3.8.2.2, see
 * {@see AValueThatMatchedNoTypeTest}). **Where a section gives one type only
 * there is nothing to match** — and that was read as nothing to ask, which
 * these five sections answer otherwise:
 *
 * > The value MUST be two SEMICOLON-separated FLOAT values. (§3.8.1.6)
 *
 * > duration = "DURATION" durparam ":" dur-value CRLF
 * >              ;consisting of a positive duration of time. (§3.8.2.5)
 *
 * > transvalue = "OPAQUE" … / "TRANSPARENT" (§3.8.2.7)
 *
 * > statvalue-event = "TENTATIVE" … / "CONFIRMED" … / "CANCELLED" …
 * >              ;Status values for a "VEVENT" (§3.8.1.11)
 *
 * > The default value type is DURATION. (§3.8.6.3)
 *
 * **An ABNF comment counts**, because §2 says so of this memo's own notation:
 * "Comments with normative statements should be treated as such." That is what
 * makes a negative `DURATION` wrong and a negative `TRIGGER` right — §3.8.6.3
 * writes "Either a positive or negative duration may be specified for the
 * 'TRIGGER' property" in so many words.
 *
 * **Measured on `941588a`, none of the five was asked.** `GEO:here;there`,
 * `STATUS:PERHAPS`, `DURATION:garbage`, `TRANSP:MAYBE` and `TRIGGER:garbage`
 * each drew **no finding at all**, and so did a `DURATION:-PT1H`, a `GEO`
 * with one half or three, and a to-do's status inside an event.
 *
 * 📌 **Case is no defect in an enumerated value.** §2 and §3.1 write the same
 * sentence twice: "All names of properties, property parameters, enumerated
 * property values, and property parameter values are case-insensitive." So
 * `STATUS:tentative` and `TRANSP:opaque` are the values they spell, while a
 * duration stays case-sensitive — it is no enumerated value, and its grammar
 * writes its letters in capitals.
 *
 * 📌 **The degrees are described rather than policed.** §3.8.1.6 says whole
 * degrees of latitude "shall be represented by a two-digit decimal number
 * ranging from 0 through 90", in lower case, while the same section writes
 * MUST twice in capitals — and §2 lists the key words of this memo in
 * capitals. The one exception the section names is about a sign and not a
 * bound: "One exception to this last convention is permitted", the convention
 * being that "A point on the 180th meridian shall be assigned to the Western
 * Hemisphere". So `GEO:91.0;181.0` draws nothing here.
 */
#[CoversClass(Validator::class)]
final class AFixedTypeNobodyReadTest extends TestCase
{
    private const A_POSITION = [
        Severity::Error,
        'VCALENDAR/VEVENT/GEO',
        'A GEO value is two semicolon-separated FLOAT values (RFC 5545 §3.8.1.6).',
    ];

    private const A_LENGTH = [
        Severity::Error,
        'VCALENDAR/VEVENT/DURATION',
        'A DURATION value is a positive duration of time (RFC 5545 §3.8.2.5).',
    ];

    private const A_TRANSPARENCY = [
        Severity::Error,
        'VCALENDAR/VEVENT/TRANSP',
        'A TRANSP value is OPAQUE or TRANSPARENT (RFC 5545 §3.8.2.7).',
    ];

    private const A_TRIGGER = [
        Severity::Error,
        'VCALENDAR/VEVENT/VALARM/TRIGGER',
        'A TRIGGER value under the default type is a duration of time (RFC 5545 §3.8.6.3).',
    ];

    public function testAPositionThatIsNoPairOfFloatsIsRefused(): void
    {
        self::assertContains(self::A_POSITION, $this->findingsAbout(['GEO:here;there']));
    }

    public function testAPositionOfOneHalfIsRefused(): void
    {
        self::assertContains(self::A_POSITION, $this->findingsAbout(['GEO:48.85']));
    }

    public function testAPositionOfThreeHalvesIsRefused(): void
    {
        self::assertContains(self::A_POSITION, $this->findingsAbout(['GEO:48.85;2.35;7']));
    }

    /**
     * §3.3.7's `float` separates the whole number from its fraction with a
     * decimal point, and §3.8.1.6 says it again in prose: "When a decimal
     * fraction of a degree is specified, it shall be separated from the whole
     * number of degrees by a decimal point."
     */
    public function testACommaIsNoDecimalPoint(): void
    {
        self::assertContains(self::A_POSITION, $this->findingsAbout(['GEO:48,85;2,35']));
    }

    public function testAPositionWithNothingAfterTheSemicolonIsRefused(): void
    {
        self::assertContains(self::A_POSITION, $this->findingsAbout(['GEO:48.85;']));
    }

    /**
     * `float = (["+"] / "-") 1*DIGIT ["." 1*DIGIT]`, so a sign on either half
     * is part of the grammar and a whole number needs no fraction.
     *
     * @param non-empty-string $written
     */
    #[DataProvider('whatIsAPosition')]
    public function testAPositionTheGrammarGivesIsNotRefused(string $written): void
    {
        self::assertNotContains(self::A_POSITION, $this->findingsAbout(['GEO:' . $written]));
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function whatIsAPosition(): iterable
    {
        yield 'signed both ways' => ['+48.85;-2.35'];
        yield 'whole degrees' => ['48;2'];
        yield 'six decimal places, which this section asks to be accepted' => ['48.856614;2.352222'];
        yield 'past the degrees the lower-case sentences describe' => ['91.0;181.0'];
    }

    public function testAStatusOutsideEveryListIsRefused(): void
    {
        self::assertContains(
            $this->aStatus('VEVENT'),
            $this->findingsAbout(['STATUS:PERHAPS']),
        );
    }

    /**
     * §3.8.1.11 writes three lists and says whose each is: ";Status values for
     * a 'VEVENT'", ";Status values for 'VTODO'." and ";Status values for
     * 'VJOURNAL'.". A value out of a neighbour's list is a value this
     * component has no sentence for.
     */
    public function testAStatusOfAnotherComponentIsRefused(): void
    {
        self::assertContains(
            $this->aStatus('VEVENT'),
            $this->findingsAbout(['STATUS:NEEDS-ACTION']),
        );
        self::assertContains(
            $this->aStatus('VTODO'),
            $this->findingsAbout(['STATUS:TENTATIVE'], 'VTODO'),
        );
        self::assertContains(
            $this->aStatus('VJOURNAL'),
            $this->findingsAbout(['STATUS:IN-PROCESS'], 'VJOURNAL'),
        );
    }

    /**
     * @param non-empty-string $kind
     * @param non-empty-string $written
     */
    #[DataProvider('whatIsAStatus')]
    public function testEachComponentKeepsItsOwnList(string $kind, string $written): void
    {
        self::assertNotContains(
            $this->aStatus($kind),
            $this->findingsAbout(['STATUS:' . $written], $kind),
        );
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-string}>
     */
    public static function whatIsAStatus(): iterable
    {
        yield 'an event is tentative' => ['VEVENT', 'TENTATIVE'];
        yield 'an event is confirmed' => ['VEVENT', 'CONFIRMED'];
        yield 'an event was cancelled' => ['VEVENT', 'CANCELLED'];
        yield 'a to-do needs action' => ['VTODO', 'NEEDS-ACTION'];
        yield 'a to-do is completed' => ['VTODO', 'COMPLETED'];
        yield 'a to-do is in process' => ['VTODO', 'IN-PROCESS'];
        yield 'a to-do was cancelled' => ['VTODO', 'CANCELLED'];
        yield 'a journal is draft' => ['VJOURNAL', 'DRAFT'];
        yield 'a journal is final' => ['VJOURNAL', 'FINAL'];
        yield 'a journal was removed' => ['VJOURNAL', 'CANCELLED'];
    }

    public function testAStatusInLowerCaseIsTheSameStatus(): void
    {
        self::assertNotContains(
            $this->aStatus('VEVENT'),
            $this->findingsAbout(['STATUS:tentative']),
        );
    }

    public function testATransparencyOutsideItsTwoValuesIsRefused(): void
    {
        self::assertContains(self::A_TRANSPARENCY, $this->findingsAbout(['TRANSP:MAYBE']));
    }

    public function testATransparencyInLowerCaseIsTheSameValue(): void
    {
        self::assertNotContains(self::A_TRANSPARENCY, $this->findingsAbout(['TRANSP:opaque']));
    }

    public function testALengthThatIsNoDurationIsRefused(): void
    {
        self::assertContains(self::A_LENGTH, $this->findingsAbout(['DURATION:garbage']));
    }

    /**
     * The ABNF comment says "consisting of a positive duration of time", and
     * the purpose sentence above it says the same: "This property specifies a
     * positive duration of time."
     */
    public function testALengthThatRunsBackwardsIsNoDuration(): void
    {
        self::assertContains(self::A_LENGTH, $this->findingsAbout(['DURATION:-PT1H']));
    }

    public function testALengthInLowerCaseIsNoDuration(): void
    {
        self::assertContains(self::A_LENGTH, $this->findingsAbout(['DURATION:pt1h']));
    }

    public function testASoundLengthIsNotRefused(): void
    {
        self::assertNotContains(self::A_LENGTH, $this->findingsAbout(['DURATION:PT1H']));
    }

    public function testATriggerThatIsNoDurationIsRefused(): void
    {
        self::assertContains(self::A_TRIGGER, $this->findingsAbout([$this->alarm('TRIGGER:garbage')]));
    }

    public function testADateAndTimeUnderTheDefaultTypeIsNoTrigger(): void
    {
        self::assertContains(
            self::A_TRIGGER,
            $this->findingsAbout([$this->alarm('TRIGGER:20261215T110000Z')]),
        );
    }

    /**
     * "Either a positive or negative duration may be specified for the
     * 'TRIGGER' property" — so the sentence that makes a `DURATION` positive
     * does not reach here.
     */
    public function testATriggerThatRunsBackwardsIsASoundTrigger(): void
    {
        self::assertNotContains(
            self::A_TRIGGER,
            $this->findingsAbout([$this->alarm('TRIGGER:-PT15M')]),
        );
    }

    /**
     * A trigger that declares `DATE-TIME` is asked for the UTC form instead —
     * "in which case the value MUST specify a UTC-formatted DATE-TIME value",
     * §3.3.5's second form, kept since 26.12.2026 — and not for a duration.
     */
    public function testATriggerThatDeclaresADateAndTimeIsNotAskedForADuration(): void
    {
        self::assertNotContains(
            self::A_TRIGGER,
            $this->findingsAbout([$this->alarm('TRIGGER;VALUE=DATE-TIME:20261215T110000Z')]),
        );
    }

    /**
     * **Every trigger is asked for itself**, as every value of an `EXDATE` is
     * (§3.8.5.1, kept since 29.12.2026). §3.6.6 lets an alarm carry one
     * `TRIGGER`, so two of them draw a finding of their own as well — but the
     * sentence about the form is a sentence about a **value**, and the one that
     * declares `DATE-TIME` does not answer for the one beside it.
     */
    public function testASecondTriggerIsAskedAsWell(): void
    {
        self::assertContains(
            self::A_TRIGGER,
            $this->findingsAbout([
                $this->alarm(
                    "TRIGGER;VALUE=DATE-TIME:20261215T110000Z\r\nTRIGGER:garbage",
                ),
            ]),
        );
    }

    /**
     * **A kind with no list of its own is not asked.** §3.8.2.7 gives
     * `transvalue` for an event and names no other component, so a journal
     * carrying a `TRANSP` is §3.6's question about where a property may stand
     * and not this one — one finding, not two.
     */
    public function testAKindWithNoListOfItsOwnIsNotAsked(): void
    {
        self::assertNotContains(
            [
                Severity::Error,
                'VCALENDAR/VJOURNAL/TRANSP',
                'A TRANSP value is OPAQUE or TRANSPARENT (RFC 5545 §3.8.2.7).',
            ],
            $this->findingsAbout(['TRANSP:MAYBE'], 'VJOURNAL'),
        );
    }

    /**
     * A component carrying none of the five draws none of their findings.
     */
    public function testAComponentWithoutThemIsNotAsked(): void
    {
        $said = $this->findingsAbout(['DTSTART:20261215T120000Z', 'SUMMARY:nothing of the five']);

        self::assertNotContains(self::A_POSITION, $said);
        self::assertNotContains(self::A_LENGTH, $said);
        self::assertNotContains(self::A_TRANSPARENCY, $said);
        self::assertNotContains($this->aStatus('VEVENT'), $said);
        self::assertNotContains(self::A_TRIGGER, $said);
    }

    /**
     * The finding this sentence draws about the status of one kind.
     *
     * @param non-empty-string $kind
     *
     * @return array{Severity, string, string}
     */
    private function aStatus(string $kind): array
    {
        return [
            Severity::Error,
            'VCALENDAR/' . $kind . '/STATUS',
            'A STATUS value is one this kind of component names (RFC 5545 §3.8.1.11).',
        ];
    }

    /**
     * An alarm that carries this trigger, as the lines of one component.
     */
    private function alarm(string $trigger): string
    {
        return "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:x\r\n" . $trigger . "\r\nEND:VALARM";
    }

    /**
     * What the validator said about a calendar holding one component with
     * these lines.
     *
     * @param list<string> $lines
     * @param non-empty-string $kind
     *
     * @return list<array{Severity, string, string}>
     */
    private function findingsAbout(array $lines, string $kind = 'VEVENT'): array
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . 'BEGIN:' . $kind . "\r\nUID:one@example.com\r\nDTSTAMP:20261201T000000Z\r\n"
            . implode("\r\n", $lines) . "\r\n"
            . 'END:' . $kind . "\r\nEND:VCALENDAR\r\n";

        $objects = iterator_to_array((new Reader($body))->objects(), false);
        $said = [];

        foreach ((new Validator())->check($objects[0] ?? self::fail('The fixture is no object.')) as $finding) {
            $said[] = [$finding->severity(), $finding->where(), $finding->message()];
        }

        return $said;
    }
}
