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

namespace DavServices\Tests\Unit\VObject\TimeZone;

use DavServices\VObject\Component;
use DavServices\VObject\Reader;
use DavServices\VObject\Recur\Zone;
use DavServices\VObject\TimeZone\Carried;
use DavServices\VObject\TimeZone\Named;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the zones one calendar object carries, each read once.
 * RFC 5545 §3.2.19. R-CAL-09, R-TZ-02.
 *
 * ## Why reading one twice is worth a class
 *
 * §3.2.19 requires a definition per name — "An individual 'VTIMEZONE'
 * calendar component MUST be specified for each unique 'TZID' parameter value
 * specified in the iCalendar object" — and says nothing about how often a
 * reader may read it. Reading it per **property** is what the wording allows
 * and what costs: §3.6.5 bounds neither an observance's frequency nor how far
 * its rule runs, so one definition's onsets can be expanded up to the whole
 * iteration ceiling of R-CAL-08, and a report asks about the same name once
 * per property and once per instance.
 *
 * Measured on 06.12.2026, one `calendar-multiget` with `expand` over **one**
 * resource whose `DTEND` names a minutely observance since 1970: a ceiling of
 * 2 000 cost 27,6 s and one of 4 000 cost 137,5 s — four to five times per
 * doubling, because the instances grow with the ceiling and a doubling
 * therefore pays twice. RFC 6638 §11.1 asks a server to "ensure that clients
 * cannot consume excessive server resources", and two minutes for one request
 * on one resource at under half the default ceiling is the opposite.
 *
 * ## What this class does and deliberately does not change
 *
 * **No answer changes, by construction.** A definition's expansion always
 * starts at its first onset, so a reading kept open and a reading begun again
 * reach the same moment having spent the same onsets, and R-CAL-08's ceiling
 * is "die harte Iterationsgrenze der RRULE-Expansion" — one expansion's, not
 * one request's. Keeping the zone therefore spends **one** ceiling where
 * before it spent one per question, and the largest single walk is unchanged.
 * That also means a cost cannot be witnessed through an answer, and identity
 * is what this file asserts instead: the same name yields the same zone.
 *
 * It is the same identity that makes #183's kept refusal worth anything. A
 * `Definition` that has passed its ceiling remembers the refusal
 * ({@see \DavServices\VObject\TimeZone\Observance}); a fresh one per question
 * remembers nothing, so the thing #183 built was thrown away between two
 * properties of one component.
 */
#[CoversClass(Carried::class)]
final class CarriedTest extends TestCase
{
    /**
     * **A zone whose offset comes round again every year, for ever**, which
     * RFC 5545 §3.6.5 allows: it constrains neither an observance's frequency
     * nor how far its rule runs. Thirty-seven minutes is an offset nothing in
     * the database uses, so the catalogue cannot match it and the observances
     * are what answer.
     */
    private const YEARLY = "BEGIN:VTIMEZONE\r\nTZID:Mars/Yearly\r\nBEGIN:STANDARD\r\n"
        . "DTSTART:19700101T000000\r\nRRULE:FREQ=YEARLY\r\n"
        . "TZOFFSETFROM:+0000\r\nTZOFFSETTO:+0037\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";

    /** The same, under a second name, so that two names can be told apart. */
    private const OTHER = "BEGIN:VTIMEZONE\r\nTZID:Mars/Other\r\nBEGIN:STANDARD\r\n"
        . "DTSTART:19700101T000000\r\nRRULE:FREQ=YEARLY\r\n"
        . "TZOFFSETFROM:+0000\r\nTZOFFSETTO:+0041\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";

    /**
     * A definition the catalogue does match, because its offsets are New
     * York's: R-TZ-01 puts the name first, so this one comes back as a
     * {@see Named} and no observance is expanded for it.
     */
    private const NEW_YORK = "BEGIN:VTIMEZONE\r\nTZID:America/New_York\r\nBEGIN:STANDARD\r\n"
        . "DTSTART:19671029T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=11;BYDAY=1SU\r\n"
        . "TZOFFSETFROM:-0400\r\nTZOFFSETTO:-0500\r\nTZNAME:EST\r\nEND:STANDARD\r\n"
        . "BEGIN:DAYLIGHT\r\nDTSTART:19870405T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=2SU\r\n"
        . "TZOFFSETFROM:-0500\r\nTZOFFSETTO:-0400\r\nTZNAME:EDT\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n";

    /**
     * **The whole point: one name, one zone.** Not an equal zone — the same
     * one, because what is worth keeping is the reading it has already done.
     * A `Definition` reads its onsets lazily and keeps what it read, so the
     * second question about a later moment continues where the first stopped
     * instead of walking from 1970 again; and a `Definition` that has passed
     * the iteration ceiling keeps the refusal it gave, which only means
     * anything if the next question reaches the same object.
     */
    public function testTheSameNameYieldsTheSameZone(): void
    {
        $carried = Carried::in($this->object(self::YEARLY));

        self::assertSame($carried->named('Mars/Yearly'), $carried->named('Mars/Yearly'));
    }

    /**
     * **And two names are told apart**, without which the case above would
     * hold on a class that answered its first question for ever after.
     *
     * Both answers are claimed to be zones, not merely to differ: the second
     * definition sits **after** the first, so a reader that stopped at the
     * first mismatch instead of walking past it would answer null here — and
     * a null differs from a zone, which would have let that pass.
     */
    public function testTwoNamesYieldTwoZones(): void
    {
        $carried = Carried::in($this->object(self::YEARLY . self::OTHER));
        $yearly = $carried->named('Mars/Yearly');
        $other = $carried->named('Mars/Other');

        self::assertInstanceOf(Zone::class, $yearly);
        self::assertInstanceOf(Zone::class, $other);
        self::assertNotSame($yearly, $other);
    }

    /**
     * **A definition with no name at all is walked past**, not tripped over.
     * §3.2.19 requires the name — "An individual 'VTIMEZONE' calendar
     * component MUST be specified for each unique 'TZID' parameter value" —
     * but RFC 5545 §3.6.5 makes `TZID` a property of the `VTIMEZONE` like any
     * other, and this library's reader hands over what it was given rather
     * than refusing a component for a missing property. So an object may
     * carry one, and a reader that assumed the property is there would fail on
     * the whole object over a definition nobody asked about.
     */
    public function testADefinitionWithoutANameIsWalkedPast(): void
    {
        $nameless = "BEGIN:VTIMEZONE\r\nBEGIN:STANDARD\r\nDTSTART:19700101T000000\r\n"
            . "TZOFFSETFROM:+0000\r\nTZOFFSETTO:+0037\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n";

        $carried = Carried::in($this->object($nameless . self::YEARLY));

        self::assertInstanceOf(Zone::class, $carried->named('Mars/Yearly'));
    }

    /**
     * **A name the object does not carry is null**, never UTC — the other half
     * of R-TZ-02. §3.2.19 requires the definition to be there, so an object
     * without it is one this reader cannot read, and saying UTC would invent
     * an offset.
     */
    public function testANameTheObjectDoesNotCarryIsNull(): void
    {
        self::assertNull(Carried::in($this->object(self::YEARLY))->named('Mars/Absent'));
    }

    /**
     * **The name is matched exactly**, as §3.2.19 asks: "The value of the
     * 'TZID' property parameter will be equal to the value of the 'TZID'
     * property for the matching time zone definition" — and §3.1 makes
     * property values case-sensitive, so a definition written in another case
     * defines something else.
     */
    public function testANameInAnotherCaseIsAnotherName(): void
    {
        self::assertNull(Carried::in($this->object(self::YEARLY))->named('mars/yearly'));
    }

    /**
     * **A definition the catalogue knows comes back as a named zone**
     * (R-TZ-01), and then nothing of this library's is expanded for it: a zone
     * the database has carries every rule it has ever had, while the
     * definition in the object only describes the span its writer wrote about.
     * §3.6.5 argues that order itself with an example "suitable for a
     * recurring event that starts on or later than March 11, 2007 … and ends
     * no later than March 9, 2008".
     */
    public function testADefinitionTheCatalogueKnowsComesBackNamed(): void
    {
        self::assertInstanceOf(
            Named::class,
            Carried::in($this->object(self::NEW_YORK))->named('America/New_York'),
        );
    }

    /**
     * **And one it does not know comes back as the definition's own
     * observances** (R-TZ-02: "Ohne Zuordnung MUSS die `VTIMEZONE` selbst
     * ausgewertet werden"), without which the case above would hold on a class
     * that named everything.
     */
    public function testADefinitionTheCatalogueDoesNotKnowIsNotNamed(): void
    {
        $zone = Carried::in($this->object(self::YEARLY))->named('Mars/Yearly');

        self::assertNotInstanceOf(Named::class, $zone);
        self::assertNotNull($zone);
    }

    /**
     * One calendar object carrying those definitions and nothing else.
     */
    private function object(string $zones): Component
    {
        $text = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . $zones . "END:VCALENDAR\r\n";
        $objects = iterator_to_array((new Reader($text))->objects(), false);
        $object = $objects[0] ?? null;

        self::assertInstanceOf(Component::class, $object);

        return $object;
    }
}
