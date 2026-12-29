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

namespace DavServices\Tests\Unit\CalDav;

use DateTimeZone;
use DavServices\CalDav\CalendarData;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Expander;
use DavServices\CalDav\Moments;
use DavServices\VObject\Component;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a recurrence property that came back from an expansion. P3-41.
 *
 * **The other half of one sentence.** RFC 4791 §9.6.5 says it in a breath:
 *
 * > The returned calendar components MUST NOT use recurrence properties
 * > (i.e., EXDATE, EXRULE, RDATE, and RRULE) and MUST NOT have reference to or
 * > include VTIMEZONE components.
 *
 * #184 answered the second half: a component that still carries a `TZID` after
 * the expansion is reported under a status of its own rather than answered in
 * a shape the section forbids. The first half was left as a recorded deviation
 * (R-CAL-14), because `Expander::keepAsItStands()` answers a series it cannot
 * write out with the component as it is — `RRULE` and all.
 *
 * ## What the deviation rested on, and why it falls
 *
 * The argument was that such a resource cannot have got in through this
 * library — `Limits` measures every object against §5.2.8's
 * `CALDAV:max-instances` when it is written — and that the alternative was to
 * say nothing at all about an object a client can see.
 *
 * **The second half is no longer true.** Since #184 there is a third answer:
 * the property gets a status of its own in the `DAV:propstat`, the response
 * for the `DAV:href` stands, and every other property comes back as usual.
 * Saying "this resource cannot be returned in the shape you asked for" is not
 * saying nothing — and §9.6.5 does not admit the shape whatever the reason
 * the expansion failed.
 *
 * **And the first half is beside the point, the sentence being about what a
 * server returns rather than about what it keeps.** It is also narrower than
 * it was taken for. Measured on `59199bf` with the ceiling a server uses and
 * no configuration of any kind: a rule that spins without yielding
 * (`FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30`) is indeed refused at the door,
 * `Limits::mustTake()` answering §5.3.2.1's `CALDAV:max-instances` — but a
 * rule in no form at all (`FREQ=NEVER`) is taken and stored, because
 * {@see \DavServices\VObject\Validator::check()} never reads a `RECUR` value
 * at all, which the matrix records at RFC 5545 §3.3.10. So a component this
 * expansion cannot write out does get in, and a `CALDAV:expand` of it hands
 * the `RRULE` straight back.
 *
 * ## The decisions
 *
 * 📌 **Read off the answer, as its twin is.** The section states it as a
 * property of "the returned calendar components", and the same expansion
 * serves `CALDAV:free-busy-query` (§7.10), where §9.6.5 says nothing at all —
 * a refusal raised inside the walk would refuse a report this sentence was
 * never about. So {@see Expander::keepAsItStands()} stays as it is and
 * {@see CalendarData::elementFor()} is where the answer is judged.
 *
 * 📌 **The four names the section writes, and nothing else.** "(i.e., EXDATE,
 * EXRULE, RDATE, and RRULE)" is a closed list, and RFC 5545 §3.1 has property
 * names read whatever their case.
 *
 * 📌 **Where the client asked for neither property there is nothing to object
 * to.** A `CALDAV:comp` naming only a `SUMMARY` leaves an answer that uses no
 * recurrence property, whatever the expansion made of the series.
 *
 * 📌 **And where no expansion was asked for, the sentence is not engaged.** A
 * plain `CALDAV:calendar-data`, or one carrying `CALDAV:limit-recurrence-set`
 * (§9.6.6), answers the object as it stands — recurrence properties and all —
 * because that is what those ask for.
 */
#[CoversClass(CalendarData::class)]
#[CoversClass(Expander::class)]
final class ARuleThatCameBackTest extends TestCase
{
    /** A rule that names a day which never comes, so the walk never ends. */
    private const SPINNING = "BEGIN:VEVENT\r\nUID:one@example.com\r\nDTSTAMP:20251201T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\nSUMMARY:Never comes\r\n"
        . "RRULE:FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30\r\nEND:VEVENT\r\n";

    /** The year the cases ask about. */
    private const THE_YEAR = 'start="20260101T000000Z" end="20270101T000000Z"';

    /**
     * **Each of the four names the section writes is one it forbids**, and it
     * writes them out itself: "(i.e., EXDATE, EXRULE, RDATE, and RRULE)".
     */
    #[DataProvider('theFourNames')]
    public function testEachOfTheFourNamesIsOneTheSectionForbids(string $property): void
    {
        self::assertTrue(Expander::usesRecurrenceProperties(self::anObjectCarrying($property)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function theFourNames(): iterable
    {
        yield 'a rule' => ["RRULE:FREQ=DAILY;COUNT=3\r\n"];

        yield 'a date' => ["RDATE:20260106T120000Z\r\n"];

        yield 'an exception date' => ["EXDATE:20260106T120000Z\r\n"];

        yield 'an exception rule, which RFC 5545 §A.3 deprecated' => ["EXRULE:FREQ=DAILY\r\n"];
    }

    /**
     * **A name written small is the same name**, RFC 5545 §3.1: "All names of
     * properties, property parameters, enumerated property values and property
     * parameter values are case-insensitive."
     */
    public function testANameWrittenSmallIsTheSameName(): void
    {
        self::assertTrue(Expander::usesRecurrenceProperties(self::anObjectCarrying("rrule:FREQ=DAILY\r\n")));
    }

    /**
     * **And a component carrying none of them is no objection**, without
     * which the cases above would hold on a predicate that said yes to
     * everything.
     */
    public function testAComponentCarryingNoneOfThemIsNoObjection(): void
    {
        self::assertFalse(Expander::usesRecurrenceProperties(self::anObjectCarrying('')));
    }

    /**
     * **A name that merely begins like one is another name.** The list is
     * closed, and RFC 5545 §3.8.8.2 has every `X-` name belong to whoever
     * wrote it.
     */
    public function testANameThatMerelyBeginsLikeOneIsAnotherName(): void
    {
        self::assertFalse(Expander::usesRecurrenceProperties(self::anObjectCarrying("X-RRULE:FREQ=DAILY\r\n")));
    }

    /**
     * **A series the expansion cannot finish is not answered.** This is the
     * deviation this chunk closes: a rule that spins without yielding reaches
     * R-CAL-08's hard limit, the component comes back as it stands, and the
     * only shape this object could be answered in is one §9.6.5 forbids.
     */
    public function testASeriesTheExpansionCannotFinishIsNotAnswered(): void
    {
        self::assertNull($this->answerFor(self::THE_YEAR, self::SPINNING));
    }

    /**
     * **And a series in no form at all is not answered either**, the component
     * coming back as it stands for the same reason: nothing can be written out
     * of a rule nobody can read.
     */
    public function testASeriesInNoFormAtAllIsNotAnswered(): void
    {
        self::assertNull($this->answerFor(self::THE_YEAR, str_replace(
            'FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30',
            'FREQ=NEVER',
            self::SPINNING,
        )));
    }

    /**
     * **A component with no `UID` keeping a rule is not answered.** RFC 4791
     * §4.1 makes the `UID` what gathers a recurrence set, so a component
     * without one cannot be expanded at all — and what it carries is then a
     * recurrence property in the answer like any other.
     */
    public function testAComponentWithNoUidKeepingARuleIsNotAnswered(): void
    {
        self::assertNull($this->answerFor(self::THE_YEAR, str_replace(
            "UID:one@example.com\r\n",
            '',
            self::SPINNING,
        )));
    }

    /**
     * **And one that carries no rule is answered as it stands**, which is what
     * keeps the case above from reading as a refusal of every nameless
     * component: there is nothing in that answer the section forbids.
     */
    public function testAComponentWithNoUidAndNoRuleIsAnswered(): void
    {
        $nameless = "BEGIN:VEVENT\r\nDTSTAMP:20251201T000000Z\r\nDTSTART:20260105T120000Z\r\n"
            . "DTEND:20260105T130000Z\r\nSUMMARY:Nameless\r\nEND:VEVENT\r\n";

        self::assertStringContainsString('SUMMARY:Nameless', $this->answerFor(self::THE_YEAR, $nameless) ?? '');
    }

    /**
     * **A series the expansion does finish comes back as instances**, with no
     * recurrence property among them — the ordinary answer, and the one the
     * cases above would be meaningless without.
     */
    public function testASeriesTheExpansionFinishesComesBackAsInstances(): void
    {
        $written = $this->answerFor(self::THE_YEAR, str_replace(
            'FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30',
            'FREQ=DAILY;COUNT=3',
            self::SPINNING,
        )) ?? '';

        self::assertStringContainsString('RECURRENCE-ID:20260107T120000Z', $written);
        self::assertStringNotContainsString('RRULE', $written);
    }

    /**
     * 📌 **Where the client asked for neither property there is nothing to
     * object to.** The sentence is about "the returned calendar components",
     * and a `CALDAV:comp` naming only a `SUMMARY` returns one that uses no
     * recurrence property whatever the expansion made of the series.
     */
    public function testWhereNeitherPropertyWasAskedForThereIsNothingToObjectTo(): void
    {
        $written = $this->answerFor(
            self::THE_YEAR,
            self::SPINNING,
            '<comp xmlns="urn:ietf:params:xml:ns:caldav" name="VCALENDAR">'
            . '<comp name="VEVENT"><prop name="SUMMARY"/></comp></comp>',
        ) ?? '';

        self::assertStringContainsString('SUMMARY:Never comes', $written);
        self::assertStringNotContainsString('RRULE', $written);
    }

    /**
     * 📌 **And where no expansion was asked for, the sentence is not
     * engaged.** A plain `CALDAV:calendar-data` answers the object as the
     * store holds it, rule and all: §9.6.5 is about what a `CALDAV:expand`
     * returns, and there was none.
     */
    public function testWhereNoExpansionWasAskedForTheRuleComesBackAsItIs(): void
    {
        $data = CalendarData::of((new Reader())->parse(
            '<calendar-data xmlns="urn:ietf:params:xml:ns:caldav"/>',
        ));

        self::assertStringContainsString(
            'RRULE:FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30',
            $data->elementFor(...self::object(self::SPINNING))?->text() ?? '',
        );
    }

    /**
     * **A limit on the recurrence set is no expansion.** §9.6.6 has the server
     * "return, in addition to the 'master component', only the 'overridden
     * components' that impact a specified time range" — a choice among the
     * components an object holds rather than a writing out of instances, so
     * the master keeps its rule by design.
     */
    public function testALimitOnTheRecurrenceSetIsNoExpansion(): void
    {
        $data = CalendarData::of((new Reader())->parse(
            '<calendar-data xmlns="urn:ietf:params:xml:ns:caldav">'
            . '<limit-recurrence-set start="20260101T000000Z" end="20270101T000000Z"/>'
            . '</calendar-data>',
        ));

        self::assertStringContainsString(
            'RRULE:FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30',
            $data->elementFor(...self::object(self::SPINNING))?->text() ?? '',
        );
    }

    /**
     * The data an expansion of that range answers about an object, or null
     * where §9.6.5 admits no shape of it.
     *
     * @param string $range What the `CALDAV:expand` element's attributes say
     * @param string $components What the object holds
     * @param string $beside What else the `CALDAV:calendar-data` carries
     */
    private function answerFor(string $range, string $components, string $beside = ''): ?string
    {
        $data = CalendarData::of((new Reader())->parse(sprintf(
            '<calendar-data xmlns="urn:ietf:params:xml:ns:caldav"><expand %s/>%s</calendar-data>',
            $range,
            $beside,
        )));

        return $data->elementFor(...self::object($components))?->text();
    }

    /**
     * An object carrying one event with that property, to ask the predicate
     * about.
     *
     * @param string $property The line to put in the event, or nothing
     */
    private static function anObjectCarrying(string $property): Component
    {
        return self::object(
            "BEGIN:VEVENT\r\nUID:one@example.com\r\nDTSTAMP:20251201T000000Z\r\n"
            . "DTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\n" . $property . "END:VEVENT\r\n",
        )[0];
    }

    /**
     * The two arguments {@see CalendarData::elementFor()} takes, for one
     * object.
     *
     * @return array{Component, Moments}
     */
    private static function object(string $components): array
    {
        $text = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . $components . "END:VCALENDAR\r\n";
        $object = CalendarObject::in($text) ?? self::fail('The case built something that is no calendar object.');

        return [$object, new Moments($object, new DateTimeZone('UTC'))];
    }
}
