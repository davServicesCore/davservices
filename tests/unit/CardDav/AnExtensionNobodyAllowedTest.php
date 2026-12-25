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

namespace DavServices\Tests\Unit\CardDav;

use DavServices\CardDav\AddressData;
use DavServices\CardDav\Filter\Filter;
use DavServices\CardDav\Filter\ParamFilter;
use DavServices\CardDav\Filter\PropFilter;
use DavServices\Exception\BadRequest;
use DavServices\VObject\Component;
use DavServices\VObject\Parameter;
use DavServices\VObject\Property;
use DavServices\VObject\Reader as CardReader;
use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **This memo lets a client put an element anywhere, and four readers here
 * refused it.** RFC 6352 §2 writes its grammar out as DTD fragments and then
 * says what they are worth:
 *
 * > This document uses XML DTD fragments ([W3C.REC-xml-20081126], Section
 * > 3.2) as a purely notational convention. WebDAV request and response
 * > bodies cannot be validated by a DTD due to the specific extensibility
 * > rules defined in Section 17 of [RFC4918] […] In particular:
 * >
 * > 3. Extension elements (elements not already defined as valid child
 * > elements) may be added anywhere, except when explicitly stated otherwise.
 *
 * **The permission is the client's and the duty is the server's.** §2 grants
 * the one, and RFC 4918 §17 — which §2 names as the reason the DTD cannot be
 * validated — carries the other: "clients and servers MUST process received
 * XML documents as if unexpected elements and attributes (and all children of
 * unrecognized elements) were not there. An unexpected element or attribute
 * includes one that may be used in another context but is not expected here."
 *
 * None of §10.4, §10.5, §10.5.1 and §10.5.2 states otherwise, so the exception
 * in item 3 does not arise for any of them.
 *
 * **Measured on 24.12.2026** against `6747872`, each reader handed a body
 * carrying one element from a namespace it does not know:
 *
 * | reader | what it was handed | answer |
 * |---|---|---|
 * | `CARDDAV:filter` (§10.5) | a `prop-filter` beside an extension | `400` |
 * | `CARDDAV:prop-filter` (§10.5.1) | a `text-match` beside an extension | `400` |
 * | `CARDDAV:param-filter` (§10.5.2) | a `text-match` beside an extension | `400` |
 * | `CARDDAV:address-data` (§10.4) | a `prop` beside an extension | `400` |
 *
 * **The procedure is the sibling chunk's**, and the argument for it is in
 * {@see \DavServices\Tests\Unit\CalDav\AnElementNobodyExpectedTest}: strike
 * out what the production does not name, then judge what is left. RFC 2518
 * Appendix 3 writes it out, and what is left is judged as strictly as before —
 * "There is no kindness in accepting illegal combinations of XML elements."
 * Two branches of one choice are such a combination; an element belonging to
 * another production of the same memo is not.
 *
 * **An empty remainder is not an error here**, which is where CardDAV reads
 * differently from CalDAV: §10.5's `(prop-filter*)` admits a filter with no
 * condition in it and §10.4's `(allprop | prop*)` admits a `CARDDAV:address-data`
 * with none, so a body of nothing but an extension is answered rather than
 * refused — by the rule each element already has for being empty.
 *
 * 📌 **Element ordering is not this chunk's question**, as it was not the
 * sibling's. §2's item 2 — "Element ordering is irrelevant unless explicitly
 * stated" — is a sentence of its own, and no reader here enforces an order
 * anyway: all four take their children in any order already.
 */
#[CoversClass(Filter::class)]
#[CoversClass(PropFilter::class)]
#[CoversClass(ParamFilter::class)]
#[CoversClass(AddressData::class)]
final class AnExtensionNobodyAllowedTest extends TestCase
{
    private const CARDDAV = 'xmlns="urn:ietf:params:xml:ns:carddav"';

    private const EXTENSION = '<E:expired-props xmlns:E="http://www.example.com/ns/"/>';

    private const SUPPORTED = [['text/vcard', '3.0'], ['text/vcard', '4.0']];

    private const SIMON = "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:simon\r\nFN:Simon Perreault\r\n"
        . "NICKNAME:Si\r\nTEL;TYPE=work:+1 418 656 9254\r\nEND:VCARD\r\n";

    /**
     * §10.5: `<!ELEMENT filter (prop-filter*)>`, and an extension beside the
     * one condition changes nothing about that condition.
     */
    public function testAFilterIsReadPastAnElementNobodyKnows(): void
    {
        $filter = $this->filterOf(
            self::EXTENSION . '<prop-filter name="FN"><text-match>perreault</text-match></prop-filter>',
        );

        self::assertTrue($filter->holds($this->card('FN:Simon Perreault')));
        self::assertFalse($filter->holds($this->card('FN:Simon Howes')));
    }

    /**
     * **And a filter of nothing but an extension is the empty filter**, which
     * §10.5 admits and which this suite already has an answer for: an `anyof`
     * over no condition is false and an `allof` over none is true. The
     * striking leaves that element, not an error.
     */
    public function testAFilterOfNothingButAnExtensionFollowsItsOwnTest(): void
    {
        $card = $this->card('FN:Simon Perreault');

        self::assertFalse($this->filterOf(self::EXTENSION)->holds($card));
        self::assertTrue($this->filterOf(self::EXTENSION, 'test="allof"')->holds($card));
    }

    /**
     * §10.5.1, where the extension stands beside the condition that does the
     * asking.
     */
    public function testAPropFilterIsReadPastAnElementNobodyKnows(): void
    {
        $filter = $this->propFilterOn('FN', self::EXTENSION . '<text-match>perreault</text-match>');

        self::assertTrue($filter->holds($this->card('FN:Simon Perreault')));
        self::assertFalse($filter->holds($this->card('FN:Simon Howes')));
    }

    /**
     * **The choice is found by name and not by what stands beside it**: this
     * reader counted every child before it judged the `is-not-defined`, so an
     * extension made the choice look like a combination.
     */
    public function testAnIsNotDefinedIsFoundBesideAnExtension(): void
    {
        $filter = $this->propFilterOn('NICKNAME', self::EXTENSION . '<is-not-defined/>');

        self::assertTrue($filter->holds($this->card('FN:Simon Perreault')));
        self::assertFalse($filter->holds($this->card('FN:Simon Perreault', 'NICKNAME:Si')));
    }

    /**
     * §10.5.2, which counted its children before it looked at them — so an
     * extension beside the `text-match` cost a client its whole report.
     */
    public function testAParamFilterIsReadPastAnElementNobodyKnows(): void
    {
        $filter = $this->paramFilterOn('TYPE', self::EXTENSION . '<text-match>work</text-match>');

        self::assertTrue($filter->holds($this->tel(new Parameter('TYPE', ['work']))));
        self::assertFalse($filter->holds($this->tel(new Parameter('TYPE', ['home']))));
    }

    /**
     * §10.4: the element a client asks its data back with, where an extension
     * beside a `prop` leaves the narrowing standing.
     */
    public function testAddressDataIsReadPastAnElementNobodyKnows(): void
    {
        $text = $this->dataOf(self::EXTENSION . '<prop name="FN"/>')->textOf($this->cardOf(self::SIMON));

        self::assertStringContainsString("FN:Simon Perreault\r\n", $text);
        self::assertStringNotContainsString('NICKNAME', $text);
    }

    /**
     * **And one carrying nothing else asks for the card entire**, which is
     * what §10.4 says of an element with no `CARDDAV:prop` in it: "If the
     * CARDDAV:address-data XML element doesn't contain any CARDDAV:prop
     * elements, address object resources will be returned in their entirety."
     */
    public function testAddressDataOfNothingButAnExtensionAsksForTheWholeCard(): void
    {
        $text = $this->dataOf(self::EXTENSION)->textOf($this->cardOf(self::SIMON));

        self::assertStringContainsString("FN:Simon Perreault\r\n", $text);
        self::assertStringContainsString("NICKNAME:Si\r\n", $text);
    }

    /**
     * **And item 4 is the same permission for attributes**: "Extension
     * attributes (attributes not already defined as valid for this element)
     * may be added anywhere, except when explicitly stated otherwise." Each of
     * these readers asks for the attributes it knows by name, so one it does
     * not know is never looked at — which is how §17 names the two in one
     * breath, "as if unexpected elements and attributes […] were not there".
     */
    public function testAnAttributeNobodyKnowsIsReadPast(): void
    {
        $extra = 'xmlns:E="http://www.example.com/ns/" E:leave-out="1"';

        $filter = Filter::of($this->element(sprintf(
            '<filter %s %s><prop-filter name="FN" %s><text-match %s>perreault</text-match>'
                . '</prop-filter></filter>',
            self::CARDDAV,
            $extra,
            $extra,
            $extra,
        )));

        self::assertTrue($filter->holds($this->card('FN:Simon Perreault')));
        self::assertFalse($filter->holds($this->card('FN:Simon Howes')));

        $narrowed = AddressData::of(
            $this->element(sprintf(
                '<address-data %s %s><prop name="FN" %s/></address-data>',
                self::CARDDAV,
                $extra,
                $extra,
            )),
            self::SUPPORTED,
        );

        $text = $narrowed->textOf($this->cardOf(self::SIMON));

        self::assertStringContainsString("FN:Simon Perreault\r\n", $text);
        self::assertStringNotContainsString('NICKNAME', $text);
    }

    /**
     * **And a parameter condition is read past one too**, §10.5.2's reader
     * asking only for the `name` the DTD makes `#REQUIRED`.
     */
    public function testAParamFilterIsReadPastAnAttributeNobodyKnows(): void
    {
        $filter = ParamFilter::of($this->element(sprintf(
            '<param-filter %s name="TYPE" xmlns:E="http://www.example.com/ns/" E:leave-out="1">'
                . '<text-match>work</text-match></param-filter>',
            self::CARDDAV,
        )));

        self::assertTrue($filter->holds($this->tel(new Parameter('TYPE', ['work']))));
        self::assertFalse($filter->holds($this->tel(new Parameter('TYPE', ['home']))));
    }

    /**
     * **And to every "read past" belongs a "refused".** What the striking
     * leaves is judged as it was before: two branches of one choice are the
     * illegal combination RFC 2518 Appendix 3 will have no kindness for, and
     * an extension beside them changes nothing about that either.
     *
     * @param callable(self): mixed $reading What a client asked for
     */
    #[DataProvider('illegalCombinations')]
    public function testAnIllegalCombinationOfNamesItKnowsIsStillRefused(callable $reading): void
    {
        $this->expectException(BadRequest::class);

        $reading($this);
    }

    /**
     * @return iterable<string, array{callable(self): mixed}>
     */
    public static function illegalCombinations(): iterable
    {
        yield 'address-data asking two ways' => [
            static fn (self $case): mixed => $case->dataOf(
                self::EXTENSION . '<allprop/><prop name="FN"/>',
            ),
        ];

        yield 'a prop-filter that asks and denies at once' => [
            static fn (self $case): mixed => $case->propFilterOn(
                'FN',
                self::EXTENSION . '<is-not-defined/><text-match>perreault</text-match>',
            ),
        ];

        yield 'a param-filter with both branches of its choice' => [
            static fn (self $case): mixed => $case->paramFilterOn(
                'TYPE',
                self::EXTENSION . '<is-not-defined/><text-match>work</text-match>',
            ),
        ];
    }

    private function filterOf(string $children, string $test = ''): Filter
    {
        return Filter::of($this->element(sprintf(
            '<filter %s %s>%s</filter>',
            self::CARDDAV,
            $test,
            $children,
        )));
    }

    private function propFilterOn(string $name, string $children): PropFilter
    {
        return PropFilter::of($this->element(sprintf(
            '<prop-filter %s name="%s">%s</prop-filter>',
            self::CARDDAV,
            $name,
            $children,
        )));
    }

    private function paramFilterOn(string $name, string $children): ParamFilter
    {
        return ParamFilter::of($this->element(sprintf(
            '<param-filter %s name="%s">%s</param-filter>',
            self::CARDDAV,
            $name,
            $children,
        )));
    }

    private function dataOf(string $children): AddressData
    {
        return AddressData::of(
            $this->element(sprintf('<address-data %s>%s</address-data>', self::CARDDAV, $children)),
            self::SUPPORTED,
        );
    }

    private function element(string $fragment): Element
    {
        return (new Reader())->parse($fragment);
    }

    private function tel(Parameter ...$parameters): Property
    {
        return new Property('TEL', '+1 418 656 9254', array_values($parameters));
    }

    /**
     * One card, built from the lines a client would have stored.
     */
    private function card(string ...$lines): Component
    {
        return $this->cardOf(sprintf(
            "BEGIN:VCARD\r\nVERSION:4.0\r\n%s\r\nEND:VCARD\r\n",
            implode("\r\n", $lines),
        ));
    }

    private function cardOf(string $text): Component
    {
        $objects = iterator_to_array((new CardReader($text))->objects(), false);
        $first = $objects[0] ?? null;

        self::assertInstanceOf(Component::class, $first);

        return $first;
    }
}
