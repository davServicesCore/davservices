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
use DavServices\CalDav\CalendarDataFilter;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Filter\CompFilter;
use DavServices\CalDav\Filter\Filter;
use DavServices\CalDav\Filter\ParamFilter;
use DavServices\CalDav\Filter\PropFilter;
use DavServices\CalDav\Moments;
use DavServices\Exception\BadRequest;
use DavServices\VObject\Component;
use DavServices\VObject\Property;
use DavServices\VObject\Reader as CalendarReader;
use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **A reader that refuses what it does not know breaks a MUST**, and six of
 * this memo's readers did. RFC 4918 §17:
 *
 * > For WebDAV to be both extensible and backwards-compatible, both clients
 * > and servers need to know how to behave when unexpected or unrecognized
 * > command extensions are received. For XML processing, this means that
 * > clients and servers MUST process received XML documents as if unexpected
 * > elements and attributes (and all children of unrecognized elements) were
 * > not there. An unexpected element or attribute includes one that may be
 * > used in another context but is not expected here.
 *
 * **CalDAV binds itself to that rule by name.** RFC 4791 §1.2: "Processing of
 * XML by CalDAV clients and servers MUST follow the rules described in
 * [RFC2518]; in particular, Section 14, and Appendix 3 of that
 * specification." RFC 2518 is the memo RFC 4918 obsoletes, and its Appendix 3
 * is where §17 comes from. It writes the whole procedure out, in the example
 * this library's sibling test is named after:
 *
 * > As the server does not understand the expired-props element, according to
 * > the WebDAV-specific XML processing rules specified in section 14, it must
 * > ignore it. Thus the server sees an empty propfind, which by the
 * > definition of the propfind element is illegal.
 *
 * So: **strike out what the production does not know, and then judge what is
 * left**. A remainder that is illegal is still a `400`; a remainder that is a
 * complete instruction is answered, the extension ignored — "had the
 * extension been additive it would not necessarily have resulted in a 400
 * (Bad Request)".
 *
 * **Measured on 24.12.2026** against `d737191`, each reader handed a body
 * carrying one element from a namespace it does not know:
 *
 * | reader | what it was handed | answer |
 * |---|---|---|
 * | `CALDAV:filter` (§9.7) | a `comp-filter` beside an extension | `400` |
 * | `CALDAV:comp-filter` (§9.7.1) | a nested filter beside an extension | `400` |
 * | `CALDAV:prop-filter` (§9.7.2) | a `text-match` beside an extension | `400` |
 * | `CALDAV:param-filter` (§9.7.3) | a `text-match` beside an extension | `400` |
 * | `CALDAV:calendar-data` (§9.6) | an extension | `400` |
 * | `CALDAV:comp` (§9.6.1) | an `allprop` beside an extension | `400` |
 *
 * **What stays a `400` is an illegal combination of names the production does
 * know**, which is the other half of Appendix 3 and the half this library
 * already kept: "There is no kindness in accepting illegal combinations of
 * XML elements. At best it will cause an unwanted result and at worst it can
 * cause real damage." Two branches of one choice are such a combination. An
 * element belonging to another production is not, and §17 says so in the same
 * breath — "one that may be used in another context but is not expected
 * here".
 *
 * **Three cases of this suite said the opposite until today**, each with the
 * same reason: "a server that quietly dropped a condition would answer a
 * question the client did not ask". The concern is real, and the memo weighed
 * it: Appendix 3's own `leave-out` example is a dropped condition and is
 * ignored all the same, because a recipient that refuses what it does not
 * know makes every extension a breaking change. The three now stand turned
 * round in `FilterTest`, `PropFilterTest` and `ParamFilterTest`.
 *
 * 📌 **Element ordering is not this chunk's question.** §17 also has it that
 * "Element ordering is irrelevant unless otherwise stated", and three of
 * these readers enforce the order their DTD fragment writes. That is another
 * sentence, another measurement and a chunk of its own.
 */
#[CoversClass(Filter::class)]
#[CoversClass(CompFilter::class)]
#[CoversClass(PropFilter::class)]
#[CoversClass(ParamFilter::class)]
#[CoversClass(CalendarData::class)]
#[CoversClass(CalendarDataFilter::class)]
final class AnElementNobodyExpectedTest extends TestCase
{
    private const EXTENSION = '<E:expired-props xmlns:E="http://www.example.com/ns/"/>';

    private const MEETING = "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\nSUMMARY:A Meeting\r\nEND:VEVENT\r\n";

    private const TASK = "BEGIN:VTODO\r\nUID:2@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "SUMMARY:A Task\r\nEND:VTODO\r\n";

    /**
     * §9.7: `<!ELEMENT filter (comp-filter)>`. An extension beside the one
     * child it names changes nothing about that child.
     */
    public function testAFilterIsReadPastAnElementNobodyKnows(): void
    {
        $filter = Filter::of($this->elementOf(
            'filter',
            self::EXTENSION . '<comp-filter xmlns="urn:ietf:params:xml:ns:caldav" name="VCALENDAR"/>',
        ));
        $object = $this->objectOf(self::MEETING);

        self::assertTrue($filter->holds($object, new Moments($object, new DateTimeZone('UTC'))));
    }

    /**
     * **And what is left after the striking still has to be legal**, which is
     * RFC 2518 Appendix 3's example read onto §9.7: a `CALDAV:filter` holding
     * nothing this production knows is an empty one, and its own definition
     * does not allow that.
     */
    public function testAFilterOfNothingButAnExtensionIsRefused(): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('one CALDAV:comp-filter');

        Filter::of($this->elementOf('filter', self::EXTENSION));
    }

    /**
     * §9.7.1, where the extension stands beside the nested filter that does
     * the asking.
     */
    public function testACompFilterIsReadPastAnElementNobodyKnows(): void
    {
        $filter = $this->compFilter(
            self::EXTENSION . '<comp-filter xmlns="urn:ietf:params:xml:ns:caldav" name="VEVENT"/>',
        );

        self::assertTrue($this->holds($filter, self::MEETING));
        self::assertFalse($this->holds($filter, self::TASK));
    }

    /**
     * **The choice is found by name and not by position**, which is the same
     * sentence once more: an extension in front of `CALDAV:is-not-defined` is
     * not there, so the choice is still the only thing the element carries.
     */
    public function testAnIsNotDefinedIsFoundBehindAnExtension(): void
    {
        $filter = $this->compFilter(sprintf(
            '<comp-filter xmlns="urn:ietf:params:xml:ns:caldav" name="VEVENT">%s'
            . '<is-not-defined xmlns="urn:ietf:params:xml:ns:caldav"/></comp-filter>',
            self::EXTENSION,
        ));

        self::assertTrue($this->holds($filter, self::TASK));
        self::assertFalse($this->holds($filter, self::MEETING));
    }

    /**
     * **And to every "read past" belongs a "refused".** Two branches of one
     * choice are both names this production knows, and Appendix 3 settles
     * that case the other way; so is a second `time-range` where the DTD
     * writes one, cardinality being no part of what §17 relaxes.
     *
     * @param string $children What the nested `CALDAV:comp-filter` carries
     */
    #[DataProvider('illegalCombinations')]
    public function testAnIllegalCombinationOfNamesItKnowsIsStillRefused(string $children): void
    {
        $this->expectException(BadRequest::class);

        $this->compFilter(sprintf(
            '<comp-filter xmlns="urn:ietf:params:xml:ns:caldav" name="VEVENT">%s</comp-filter>',
            $children,
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function illegalCombinations(): iterable
    {
        $range = '<time-range xmlns="urn:ietf:params:xml:ns:caldav" start="20260101T000000Z"/>';
        $absent = '<is-not-defined xmlns="urn:ietf:params:xml:ns:caldav"/>';

        yield 'is-not-defined first, a range after it' => [$absent . $range];
        yield 'a range first, is-not-defined after it' => [$range . $absent];
        yield 'two ranges, where the DTD writes one' => [
            $range . '<time-range xmlns="urn:ietf:params:xml:ns:caldav" start="20260201T000000Z"/>',
        ];
    }

    /**
     * §9.7.2: the same striking in the filter about a property.
     */
    public function testAPropFilterIsReadPastAnElementNobodyKnows(): void
    {
        $filter = PropFilter::of($this->elementOf(
            'prop-filter',
            self::EXTENSION . '<text-match xmlns="urn:ietf:params:xml:ns:caldav">A Meeting</text-match>',
            'SUMMARY',
        ));

        self::assertTrue($this->propertyHolds($filter, 'SUMMARY:A Meeting'));
        self::assertFalse($this->propertyHolds($filter, 'SUMMARY:Lunch'));
    }

    /**
     * §9.7.3, where the extension cost more than a refusal of itself: this
     * reader counted the children before it looked at them, so an extension
     * beside the `text-match` was a `400` for a body the memo allows.
     */
    public function testAParamFilterIsReadPastAnElementNobodyKnows(): void
    {
        $filter = ParamFilter::of($this->elementOf(
            'param-filter',
            self::EXTENSION . '<text-match xmlns="urn:ietf:params:xml:ns:caldav">ACCEPTED</text-match>',
            'PARTSTAT',
        ));

        self::assertTrue($filter->holds($this->property('ATTENDEE;PARTSTAT=ACCEPTED:mailto:a@example.com')));
        self::assertFalse($filter->holds($this->property('ATTENDEE;PARTSTAT=DECLINED:mailto:a@example.com')));
    }

    /**
     * §9.6: the element a client asks its data back with. An extension in it
     * leaves the request for the whole object standing.
     */
    public function testCalendarDataIsReadPastAnElementNobodyKnows(): void
    {
        $data = CalendarData::of($this->elementOf('calendar-data', self::EXTENSION));
        $object = $this->objectOf(self::MEETING);
        $answer = $data->elementFor($object, new Moments($object, new DateTimeZone('UTC')));

        self::assertInstanceOf(Element::class, $answer);
        self::assertStringContainsString('SUMMARY:A Meeting', $answer->text());
    }

    /**
     * §9.6.1, where the striking has to leave the two choices standing.
     */
    public function testACompIsReadPastAnElementNobodyKnows(): void
    {
        $filter = CalendarDataFilter::of($this->elementOf(
            'comp',
            self::EXTENSION . '<comp xmlns="urn:ietf:params:xml:ns:caldav" name="VEVENT"/>',
            'VCALENDAR',
        ));
        $kept = $filter->appliedTo($this->objectOf(self::MEETING . self::TASK));

        self::assertNotNull($kept);
        self::assertNotNull($kept->component('VEVENT'));
        self::assertNull($kept->component('VTODO'));
    }

    /**
     * And the choice inside it is still a choice: `(allprop | prop*)` with
     * both branches named is the illegal combination, extension or no
     * extension.
     */
    public function testACompAskingTwoWaysIsStillRefused(): void
    {
        $this->expectException(BadRequest::class);

        CalendarDataFilter::of($this->elementOf(
            'comp',
            self::EXTENSION
            . '<allprop xmlns="urn:ietf:params:xml:ns:caldav"/>'
            . '<prop xmlns="urn:ietf:params:xml:ns:caldav" name="SUMMARY"/>',
            'VCALENDAR',
        ));
    }

    private function compFilter(string $children): CompFilter
    {
        return CompFilter::of($this->elementOf('comp-filter', $children, 'VCALENDAR'));
    }

    private function holds(CompFilter $filter, string $components): bool
    {
        $object = $this->objectOf($components);

        return $filter->holdsTheObject($object, new Moments($object, new DateTimeZone('UTC')));
    }

    private function propertyHolds(PropFilter $filter, string $line): bool
    {
        $object = $this->objectOf(
            "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n" . $line . "\r\nEND:VEVENT\r\n",
        );
        $event = $object->component('VEVENT');

        self::assertNotNull($event);

        return $filter->holds($event, new Moments($object, new DateTimeZone('UTC')));
    }

    /**
     * One element of this memo, built from the text a client would send.
     */
    private function elementOf(string $name, string $children, ?string $named = null): Element
    {
        return (new Reader())->parse(sprintf(
            '<%1$s xmlns="urn:ietf:params:xml:ns:caldav"%2$s>%3$s</%1$s>',
            $name,
            $named === null ? '' : sprintf(' name="%s"', $named),
            $children,
        ));
    }

    private function objectOf(string $components): Component
    {
        $text = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . $components . "END:VCALENDAR\r\n";

        return CalendarObject::in($text) ?? self::fail('The case built something that is no calendar object.');
    }

    /**
     * One property, read the way a client would have written it.
     */
    private function property(string $line): Property
    {
        $text = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//y//EN\r\nBEGIN:VEVENT\r\n"
            . "UID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n" . $line . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        foreach ((new CalendarReader($text))->objects() as $object) {
            foreach ($object->component('VEVENT')?->properties() ?? [] as $property) {
                if (!in_array(strtoupper($property->name()), ['UID', 'DTSTAMP'], true)) {
                    return $property;
                }
            }
        }

        self::fail('The case built no property.');
    }
}
