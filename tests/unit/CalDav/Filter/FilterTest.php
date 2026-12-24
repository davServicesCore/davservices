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

namespace DavServices\Tests\Unit\CalDav\Filter;

use DateTimeZone;
use DavServices\CalDav\CalendarObject;
use DavServices\CalDav\Filter\CompFilter;
use DavServices\CalDav\Filter\Filter;
use DavServices\CalDav\Moments;
use DavServices\Exception\BadRequest;
use DavServices\VObject\Component;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The whole of a search filter (RFC 4791 §9.7).
 *
 *     <!ELEMENT filter (comp-filter)>
 *
 * One child, and the DTD says so without a `?` or a `*`: a filter is the
 * question, and a question with none or two of them is not one.
 */
#[CoversClass(Filter::class)]
final class FilterTest extends TestCase
{
    private const MEETING = "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\nSUMMARY:A Meeting\r\nEND:VEVENT\r\n";

    /**
     * **It hands the question to the one filter inside it**, which §9.7.1
     * scopes to the calendar object.
     */
    public function testItAsksTheOneFilterInsideIt(): void
    {
        self::assertTrue($this->holds($this->filter($this->comp('VCALENDAR'))));
        self::assertFalse($this->holds($this->filter($this->comp('VTODO'))));
    }

    /**
     * And what that filter says of the object's components is the answer.
     */
    public function testWhatTheFilterSaysIsTheAnswer(): void
    {
        $event = $this->comp('VCALENDAR', $this->comp('VEVENT'));
        $todo = $this->comp('VCALENDAR', $this->comp('VTODO'));

        self::assertTrue($this->holds($this->filter($event)));
        self::assertFalse($this->holds($this->filter($todo)));
    }

    /**
     * §9.7's DTD is `(comp-filter)` — one, named, and not optional.
     */
    public function testAFilterWithNoCompFilterIsRefused(): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('one CALDAV:comp-filter');

        Filter::of(new Element(Filter::NAME));
    }

    public function testAFilterWithTwoCompFiltersIsRefused(): void
    {
        $element = new Element(Filter::NAME);

        $element->append($this->comp('VCALENDAR'));
        $element->append($this->comp('VCALENDAR'));

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('one CALDAV:comp-filter');

        Filter::of($element);
    }

    /**
     * **And a child of another name is struck out before the counting**, so
     * what this body is refused for is the `comp-filter` it does not carry
     * rather than the `prop-filter` it does. RFC 4918 §17 asks for the
     * striking — a document is read "as if unexpected elements and attributes
     * (and all children of unrecognized elements) were not there", which
     * covers "one that may be used in another context but is not expected
     * here" — and RFC 2518 Appendix 3, the appendix RFC 4791 §1.2 binds this
     * library to, walks exactly this body through on a `DAV:propfind`: "As
     * the server does not understand the expired-props element […] it must
     * ignore it. Thus the server sees an empty propfind, which by the
     * definition of the propfind element is illegal."
     *
     * **This case named the other refusal until 24.12.2026**, on the
     * reasoning that a server quietly dropping a condition answers a question
     * the client did not ask; the argument that settles it is in
     * {@see \DavServices\Tests\Unit\CalDav\AnElementNobodyExpectedTest}.
     */
    public function testAChildOfAnotherNameIsStruckOutAndTheRestRefused(): void
    {
        $element = new Element(Filter::NAME);

        $element->append(new Element('{urn:ietf:params:xml:ns:caldav}prop-filter', ['name' => 'SUMMARY']));

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('one CALDAV:comp-filter');

        Filter::of($element);
    }

    /**
     * **RFC 6638 §2.3's rule is handed down by the filter that reads the
     * body**, so that the `comp-filter` inside it can apply it. Asked here
     * because `Filter` is what a report builds, and a flag that stopped at
     * this class would be a rule nobody applied.
     */
    public function testItHandsTheInboxRuleDownToTheComponentFilter(): void
    {
        self::assertTrue($this->holdsAnUndatedEvent(true));
    }

    /**
     * **And told nothing it hands nothing down**, which is what makes the
     * rule a property of the collection a report targets rather than of every
     * query.
     */
    public function testToldNothingItHandsNothingDown(): void
    {
        self::assertFalse($this->holdsAnUndatedEvent(false));
    }

    /**
     * **And the default is to hand nothing down**, which every caller but a
     * report on an Inbox relies on.
     */
    public function testTheDefaultHandsNothingDown(): void
    {
        self::assertFalse($this->holdsAnUndatedEvent(null));
    }

    /**
     * **R-CAL-08's iteration ceiling is handed down the same way**, and for
     * the same reason: the number is a property of the deployment rather than
     * of the body, {@see \DavServices\CalDav\Report\CalendarQuery} reads it
     * off the {@see \DavServices\CalDav\Limits} it was built with, and a
     * ceiling that stopped at this class would be a figure nobody spent.
     *
     * One iteration is not enough to walk as far as the third instance of a
     * five-day series, so the `comp-filter` inside falls back to the master —
     * which the range does not reach.
     */
    public function testItHandsTheCeilingDownToTheComponentFilter(): void
    {
        self::assertFalse($this->findsTheThirdInstance(1));
    }

    /**
     * **And told no number it hands the whole allowance down**, which is what
     * keeps the two cases apart: a filter that answered no to every series
     * would pass the one above on its own.
     */
    public function testTheDefaultCeilingIsHandedDownInstead(): void
    {
        self::assertTrue($this->findsTheThirdInstance(null));
    }

    /**
     * Whether a filter over a year lets a `VEVENT` with no `DTSTART` through.
     *
     * @param bool|null $inAnInbox Null leaves the parameter off, which is what
     *                             asks after the default
     */
    private function holdsAnUndatedEvent(?bool $inAnInbox): bool
    {
        $element = new Element(Filter::NAME);

        $element->append($this->comp(
            'VCALENDAR',
            $this->comp('VEVENT', new Element(
                '{urn:ietf:params:xml:ns:caldav}time-range',
                ['start' => '20260101T000000Z', 'end' => '20270101T000000Z'],
            )),
        ));

        $filter = $inAnInbox === null ? Filter::of($element) : Filter::of($element, $inAnInbox);
        $object = $this->objectOf(
            "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:An iTIP reply\r\nEND:VEVENT\r\n",
        );

        return $filter->holds($object, new Moments($object, new DateTimeZone('UTC')));
    }

    /**
     * Whether a filter over the third instance of a five-day series finds it,
     * given that many iterations to spend on the walk.
     *
     * The master starts two days before the range, so the answer is yes only
     * where the walk reached the instance the range covers.
     *
     * @param int|null $iterations Null leaves the parameter off, which is what
     *                             asks after the default
     */
    private function findsTheThirdInstance(?int $iterations): bool
    {
        $element = new Element(Filter::NAME);

        $element->append($this->comp(
            'VCALENDAR',
            $this->comp('VEVENT', new Element(
                '{urn:ietf:params:xml:ns:caldav}time-range',
                ['start' => '20260103T120000Z', 'end' => '20260103T130000Z'],
            )),
        ));

        $filter = $iterations === null ? Filter::of($element) : Filter::of($element, false, $iterations);
        $object = $this->objectOf(
            "BEGIN:VEVENT\r\nUID:7@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260101T120000Z\r\nDTEND:20260101T130000Z\r\nRRULE:FREQ=DAILY;COUNT=5\r\n"
            . "SUMMARY:A Daily Meeting\r\nEND:VEVENT\r\n",
        );

        return $filter->holds($object, new Moments($object, new DateTimeZone('UTC')));
    }

    private function filter(Element $comp): Filter
    {
        $element = new Element(Filter::NAME);

        $element->append($comp);

        return Filter::of($element);
    }

    private function comp(string $name, Element ...$children): Element
    {
        $element = new Element(CompFilter::NAME, ['name' => $name]);

        foreach ($children as $child) {
            $element->append($child);
        }

        return $element;
    }

    private function holds(Filter $filter): bool
    {
        $object = $this->objectOf(self::MEETING);

        return $filter->holds($object, new Moments($object, new DateTimeZone('UTC')));
    }

    private function objectOf(string $components): Component
    {
        $text = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . $components . "END:VCALENDAR\r\n";

        return CalendarObject::in($text) ?? self::fail('The case built something that is no calendar object.');
    }
}
