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

namespace DavServices\Tests\Unit\VObject\VCard;

use DavServices\VObject\Component;
use DavServices\VObject\Lexer;
use DavServices\VObject\Reader;
use DavServices\VObject\VCard\Conversion;
use DavServices\VObject\VCard\Converter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the two properties RFC 2426 §3.4 groups as geographical, which
 * both memos write in shapes that have nothing in common. R-CARD-06, R-VOBJ-08.
 *
 * > R-CARD-06: Konvertierung zwischen vCard 3.0 und 4.0 MUSS verlustarm
 * > möglich sein.
 *
 * ## One place, two spellings
 *
 * RFC 2426 §3.4.2 makes `GEO` "A single structured value consisting of two
 * float values separated by the SEMI-COLON character (ASCII decimal 59)" and
 * prints `GEO:37.386013;-122.082932`. RFC 6350 §6.5.2 makes the same property
 * "A single URI." with `GEO-value = URI`, and prints **the same place**:
 * `GEO:geo:37.386013,-122.082932`. Neither spelling is valid in the other
 * version, so a value carried across untouched is a value no reader of the
 * card it lands in can take.
 *
 * ## One zone, two defaults
 *
 * RFC 2426 §3.4.1: "The default is a single utc-offset value. It can also be
 * reset to a single text value." RFC 6350 §6.5.1: "The default is a single
 * text value. It can also be reset to a single URI or utc-offset value." The
 * two defaults are each other's opposite, so a `TZ` that said nothing about
 * its type changes what it means the moment the version number changes.
 *
 * **And the offset itself is spelt twice.** RFC 2426 §2.4.4 and RFC 6350 §4.7
 * are the same paragraph with one word swapped: both give hours 00 to 23 and
 * minutes 00 to 59, two digits each, high-order zeroes required — and where
 * one ends "The extended format for ISO 8601 UTC offsets MUST be used", the
 * other ends "The basic format for ISO 8601 UTC offsets MUST be used". The
 * whole difference is the colon, and neither memo admits the other's spelling.
 *
 * 📌 **Neither is iCalendar's offset**, which RFC 5545 §3.3.14 writes with an
 * optional `time-second`. A vCard has no such thing in either version, §4.7
 * defining its own value type rather than importing that one, so an offset
 * crossing between vCard versions never has seconds to lose.
 *
 * ## What cannot be carried is named
 *
 * R-VOBJ-08 asks for "dokumentierte Verluste". A `geo:` URI with a height in
 * it has no room in 3.0, which has two floats and no third; a `GEO` written in
 * another scheme — which RFC 6350 §6.5.2 permits, "but other schemes MAY be
 * used" — has no room in 3.0 at all, §3.4.2 and §4 both admitting nothing but
 * the pair. Each of those is a loss said out loud rather than a value written
 * out broken.
 */
#[CoversClass(Converter::class)]
#[CoversClass(Conversion::class)]
// Named for the same reason ConverterTest names them: this list reads its
// cards with the reader, and a shard that runs a class without naming it does
// the work and throws the attribution away.
#[CoversClass(Reader::class)]
#[CoversClass(Lexer::class)]
final class APlaceNobodyTranslatedTest extends TestCase
{
    /**
     * **The pair of floats becomes the URI RFC 6350 §6.5.2 asks for**, and the
     * example is the one both memos print: §3.4.2's `GEO:37.386013;-122.082932`
     * is §6.5.2's `GEO:geo:37.386013,-122.082932`.
     */
    public function testAPlaceBecomesAGeoUri(): void
    {
        $converted = Converter::toFourZero(self::card('3.0', ['GEO:37.386013;-122.082932']));

        self::assertSame('geo:37.386013,-122.082932', self::valueOf($converted->card(), 'GEO'));
        self::assertSame([], $converted->losses());
    }

    /**
     * **And the URI becomes the pair again**, which is the other direction of
     * the same two examples.
     */
    public function testAGeoUriBecomesAPairOfFloats(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['GEO:geo:37.386013,-122.082932']));

        self::assertSame('37.386013;-122.082932', self::valueOf($converted->card(), 'GEO'));
        self::assertSame([], $converted->losses());
    }

    /**
     * **The scheme is matched whatever its case and written the way the memo
     * prints it.** Neither vCard memo says anything about the case of a
     * scheme, so refusing `GEO:` for not being `geo:` would refuse a card over
     * a rule neither of them makes; RFC 6350 §6.5.2's own example is
     * `GEO:geo:37.386013,-122.082932`, and that spelling is what comes out.
     *
     * 📌 **The same treatment RFC 9110 §4.2.3 gives the schemes it speaks
     * for**, in a list of rules for `http` and `https` URIs: "The scheme and
     * host are case-insensitive and normally provided in lowercase; all other
     * components are compared in a case-sensitive manner." That section is
     * about two other schemes and settles nothing about this one — it is
     * named because the reading here is the same, not because it carries it.
     */
    public function testTheSchemeIsReadWhateverItsCase(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['GEO:GEO:37.386013,-122.082932']));

        self::assertSame('37.386013;-122.082932', self::valueOf($converted->card(), 'GEO'));
        self::assertSame([], $converted->losses());
    }

    /**
     * **A height above the ground has nowhere to go**, RFC 2426 §3.4.2 giving
     * the value two floats and no third. The two that fit come across and the
     * one that does not is said.
     */
    public function testAHeightAboveTheGroundIsSaid(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['GEO:geo:37.386013,-122.082932,120']));

        self::assertSame('37.386013;-122.082932', self::valueOf($converted->card(), 'GEO'));
        self::assertSame(
            ['vCard 3.0 writes GEO as two floats (RFC 2426 §3.4.2), so GEO lost ",120".'],
            self::messagesIn($converted->losses()),
        );
    }

    /**
     * **A place written in another scheme is left behind**, and that is RFC
     * 6350 §6.5.2's own permission read against RFC 2426 §3.4.2's refusal:
     * "other schemes MAY be used" there, and nothing but two floats here.
     * Writing the URI into a 3.0 card would write a value §4's grammar admits
     * as nothing at all.
     */
    public function testAPlaceWrittenInAnotherSchemeIsLeftBehind(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['GEO:https://example.com/where']));

        self::assertNull($converted->card()->property('GEO'));
        self::assertSame(
            ['vCard 3.0 writes GEO as two floats (RFC 2426 §3.4.2) and has no room for '
                . '"https://example.com/where", so it was left behind.'],
            self::messagesIn($converted->losses()),
        );
    }

    /**
     * **A value that is no pair of floats is carried as it stands and said.**
     * Such a card is already broken when it arrives — §3.4.2 admits nothing
     * else — and a converter that invented a URI out of it would be guessing
     * at what its author meant.
     */
    public function testAPlaceThatIsNoPairOfFloatsIsCarriedAndSaid(): void
    {
        $converted = Converter::toFourZero(self::card('3.0', ['GEO:somewhere nice']));

        self::assertSame('somewhere nice', self::valueOf($converted->card(), 'GEO'));
        self::assertSame(
            ['vCard 4.0 writes GEO as a URI (RFC 6350 §6.5.2) and "somewhere nice" is no pair of floats '
                . '(RFC 2426 §3.4.2), so it was carried as it stands.'],
            self::messagesIn($converted->losses()),
        );
    }

    /**
     * **A place survives the round trip**, which is what R-CARD-06 asks of a
     * conversion that is "verlustarm": the value that went up comes back down.
     */
    public function testAPlaceSurvivesTheRoundTrip(): void
    {
        $up = Converter::toFourZero(self::card('3.0', ['GEO:37.386013;-122.082932']));
        $down = Converter::toThreeZero($up->card());

        self::assertSame('37.386013;-122.082932', self::valueOf($down->card(), 'GEO'));
        self::assertSame([], $down->losses());
    }

    /**
     * **A `VALUE=uri` on a place is dropped with the URI it described.**
     * RFC 6350 §6.5.2 writes `GEO-param = "VALUE=uri" / …`, RFC 2426 §3.4.2
     * writes no parameter at all and §4 says `No parameters allowed`, so
     * carrying it over would call a pair of floats a URI.
     */
    public function testAUriTypeOnAPlaceIsDropped(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['GEO;VALUE=uri:geo:37.386013,-122.082932']));
        $written = $converted->card()->property('GEO');

        self::assertSame('37.386013;-122.082932', $written?->value());
        self::assertNull($written->parameter('VALUE'));
        self::assertSame([], $converted->losses());
    }

    /**
     * **The value type is read whatever its spelling**, RFC 6350 §6.5.1
     * writing the three it admits as ABNF literals and RFC 5234 §2.3 making a
     * literal case-insensitive: "ABNF strings are case insensitive and the
     * character set for these strings is US-ASCII."
     */
    public function testTheValueTypeIsReadWhateverItsSpelling(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['TZ;value=UTC-OFFSET:-0500']));
        $written = $converted->card()->property('TZ');

        self::assertSame('-05:00', $written?->value());
        self::assertNull($written->parameter('VALUE'));
        self::assertSame([], $converted->losses());
    }

    /**
     * **A preference still crosses over**, because RFC 6350 §6.5.2 lets this
     * property carry one — `GEO-param = "VALUE=uri" / pid-param / pref-param /
     * type-param / mediatype-param / altid-param / any-param` — and Appendix
     * A.3 is where the flag and the level change places. Translating the value
     * must not cost the property its parameters.
     */
    public function testAPreferenceOnAPlaceStillCrossesOver(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['GEO;PREF=1:geo:37.386013,-122.082932']));
        $written = $converted->card()->property('GEO');

        self::assertSame('37.386013;-122.082932', $written?->value());
        self::assertSame('pref', $written->parameter('TYPE')?->value());
        self::assertSame([], $converted->losses());
    }

    /**
     * **A zone with no type said becomes an offset said out loud.** RFC 2426
     * §3.4.1 makes `utc-offset` the default, RFC 6350 §6.5.1 makes `text` the
     * default, so the only way to keep what the 3.0 card meant is to say it:
     * `VALUE=utc-offset`, in §4.7's basic format.
     */
    public function testAZoneBecomesAnOffsetSaidOutLoud(): void
    {
        $converted = Converter::toFourZero(self::card('3.0', ['TZ:-05:00']));
        $written = $converted->card()->property('TZ');

        self::assertSame('-0500', $written?->value());
        self::assertSame('utc-offset', $written->parameter('VALUE')?->value());
        self::assertSame([], $converted->losses());
    }

    /**
     * **And an offset said out loud goes back to the extended format**, with
     * the parameter dropped: RFC 2426 §3.4.1 writes only one `VALUE` for this
     * property — "It can also be reset to a single text value" — so
     * `utc-offset` is what the default already says.
     */
    public function testAnOffsetGoesBackToTheExtendedFormat(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['TZ;VALUE=utc-offset:-0500']));
        $written = $converted->card()->property('TZ');

        self::assertSame('-05:00', $written?->value());
        self::assertNull($written->parameter('VALUE'));
        self::assertSame([], $converted->losses());
    }

    /**
     * **A positive offset keeps its sign**, RFC 6350 §4.7 and RFC 2426 §2.4.4
     * both writing the sign into the grammar rather than leaving it optional.
     */
    public function testAPositiveOffsetKeepsItsSign(): void
    {
        $up = Converter::toFourZero(self::card('3.0', ['TZ:+02:00']));

        self::assertSame('+0200', self::valueOf($up->card(), 'TZ'));

        $down = Converter::toThreeZero($up->card());

        self::assertSame('+02:00', self::valueOf($down->card(), 'TZ'));
        self::assertSame([], $down->losses());
    }

    /**
     * **A zone that says nothing in a 4.0 card is text, and 3.0 has to be
     * told.** §6.5.1's default is text and §3.4.1's is an offset, so a bare
     * `TZ:America/New_York` coming down says a zone name is a number of hours.
     */
    public function testAZoneWithNoTypeIsSaidToBeText(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['TZ:America/New_York']));
        $written = $converted->card()->property('TZ');

        self::assertSame('America/New_York', $written?->value());
        self::assertSame('text', $written->parameter('VALUE')?->value());
        self::assertSame([], $converted->losses());
    }

    /**
     * **A zone that already says it is text is left alone**, both memos
     * spelling that one the same way. §3.4.1's own second example is
     * `TZ;VALUE=text:-05:00; EST; Raleigh/North America`, which is why a value
     * that looks like an offset is not touched when the card has said it is
     * not one.
     */
    public function testAZoneThatSaysItIsTextIsLeftAlone(): void
    {
        $up = Converter::toFourZero(self::card('3.0', ['TZ;VALUE=text:-05:00']));
        $written = $up->card()->property('TZ');

        self::assertSame('-05:00', $written?->value());
        self::assertSame('text', $written->parameter('VALUE')?->value());

        $down = Converter::toThreeZero(self::card('4.0', ['TZ;VALUE=text:Raleigh']));

        self::assertSame('Raleigh', self::valueOf($down->card(), 'TZ'));
        self::assertSame('text', $down->card()->property('TZ')?->parameter('VALUE')?->value());
        self::assertSame([], $down->losses());
    }

    /**
     * **A zone written as a URI is carried as text and the type is named as a
     * loss.** RFC 6350 §6.5.1 allows `VALUE=uri`, RFC 2426 §3.4.1 allows an
     * offset or text and nothing else, and a URI is at least text — so the
     * value comes across and what it was declared to be does not.
     */
    public function testAZoneWrittenAsAUriIsCarriedAsText(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['TZ;VALUE=uri:https://example.com/tz/eastern']));
        $written = $converted->card()->property('TZ');

        self::assertSame('https://example.com/tz/eastern', $written?->value());
        self::assertSame('text', $written->parameter('VALUE')?->value());
        self::assertSame(
            ['vCard 3.0 writes TZ as an offset or as text (RFC 2426 §3.4.1), so VALUE=uri became VALUE=text.'],
            self::messagesIn($converted->losses()),
        );
    }

    /**
     * **A value that calls itself an offset and is none is carried and said**,
     * the same answer a place that is no pair of floats gets: the card arrived
     * broken, and guessing at hours and minutes would be inventing them.
     */
    public function testAnOffsetThatIsNoOffsetIsCarriedAndSaid(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['TZ;VALUE=utc-offset:lunchtime']));

        self::assertSame('lunchtime', self::valueOf($converted->card(), 'TZ'));
        self::assertSame(
            ['vCard 3.0 writes an offset with a colon (RFC 2426 §2.4.4) and "lunchtime" is no offset '
                . '(RFC 6350 §4.7), so it was carried as it stands.'],
            self::messagesIn($converted->losses()),
        );
    }

    /**
     * **And the same going up**: a bare 3.0 `TZ` is an offset by §3.4.1, so one
     * that is no offset is a card that broke its own rule, and it crosses over
     * as it stands with the reason said.
     */
    public function testAZoneThatIsNoOffsetIsCarriedAndSaid(): void
    {
        $converted = Converter::toFourZero(self::card('3.0', ['TZ:Raleigh']));

        self::assertSame('Raleigh', self::valueOf($converted->card(), 'TZ'));
        self::assertSame(
            ['A bare TZ is an offset in vCard 3.0 (RFC 2426 §3.4.1) and text in 4.0 (RFC 6350 §6.5.1), '
                . 'and "Raleigh" is no offset (§2.4.4), so it was carried as it stands.'],
            self::messagesIn($converted->losses()),
        );
    }

    /**
     * **An offset outside the clock is no offset either**, both §2.4.4 and
     * §4.7 giving hours 00 to 23 and minutes 00 to 59 in so many words.
     */
    public function testAnOffsetOutsideTheClockIsNoOffset(): void
    {
        $converted = Converter::toFourZero(self::card('3.0', ['TZ:-25:00']));

        self::assertSame('-25:00', self::valueOf($converted->card(), 'TZ'));
        self::assertSame(
            ['A bare TZ is an offset in vCard 3.0 (RFC 2426 §3.4.1) and text in 4.0 (RFC 6350 §6.5.1), '
                . 'and "-25:00" is no offset (§2.4.4), so it was carried as it stands.'],
            self::messagesIn($converted->losses()),
        );
    }

    /**
     * **The `VALUE` is looked for among all of them and the rest are kept.**
     * RFC 6350 §6.5.1 lets a zone carry more than its type —
     * `TZ-param =/ altid-param / pid-param / pref-param / type-param /
     * any-param` — so a reader that only looked at the first parameter would
     * read `VALUE` off a card that names something else first, and a
     * conversion that rewrote the value would cost the property everything
     * else it carried.
     *
     * 📌 **Found by the coverage floor rather than by thinking of it**:
     * every other case here gives the zone a `VALUE` and nothing else, or no
     * parameter at all, which left the one branch that walks past a parameter
     * cold.
     */
    public function testTheValueTypeIsLookedForAmongAllOfThem(): void
    {
        $down = Converter::toThreeZero(self::card('4.0', ['TZ;X-FOO=bar;VALUE=utc-offset:-0500']));
        $written = $down->card()->property('TZ');

        self::assertSame('-05:00', $written?->value());
        self::assertSame('bar', $written->parameter('X-FOO')?->value());
        self::assertNull($written->parameter('VALUE'));

        $up = Converter::toFourZero(self::card('3.0', ['TZ;X-FOO=bar:-05:00']));
        $again = $up->card()->property('TZ');

        self::assertSame('-0500', $again?->value());
        self::assertSame('bar', $again->parameter('X-FOO')?->value());
        self::assertSame('utc-offset', $again->parameter('VALUE')?->value());
        self::assertSame([], $up->losses());
    }

    /**
     * **Telling a zone it is text costs it nothing else.** The parameter is
     * added to the ones already there rather than put in their place, which is
     * the case the mutation round asked for: every other zone here that ends
     * up as text carried a `VALUE` and nothing besides.
     */
    public function testTellingAZoneItIsTextKeepsItsOtherParameters(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['TZ;X-FOO=bar:America/New_York']));
        $written = $converted->card()->property('TZ');

        self::assertSame('America/New_York', $written?->value());
        self::assertSame('bar', $written->parameter('X-FOO')?->value());
        self::assertSame('text', $written->parameter('VALUE')?->value());
        self::assertSame([], $converted->losses());
    }

    /**
     * **And every one of them is kept, not just the first.** Two parameters
     * beside the `VALUE` is the smallest card that tells a list apart from its
     * first entry, and RFC 6350 §3.3 allows as many as the property admits:
     * `contentline = [group "."] name *(";" param) ":" value CRLF`.
     */
    public function testEveryOtherParameterIsKept(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', [
            'TZ;X-FOO=bar;X-BAZ=qux;VALUE=utc-offset:-0500',
        ]));
        $written = $converted->card()->property('TZ');

        self::assertSame('-05:00', $written?->value());
        self::assertSame('bar', $written->parameter('X-FOO')?->value());
        self::assertSame('qux', $written->parameter('X-BAZ')?->value());
        self::assertNull($written->parameter('VALUE'));
        self::assertSame([], $converted->losses());
    }

    /**
     * **A `VALUE` with nothing after it says nothing**, RFC 6350 §5.2 writing
     * `value-param = "VALUE=" value-type` with the equals sign and the type
     * inside the production. So such a zone falls to 4.0's own default, which
     * is text, and comes down as text — with the empty parameter gone and
     * nothing named as a loss, because nothing was lost.
     */
    public function testABareValueParameterSaysNothing(): void
    {
        $converted = Converter::toThreeZero(self::card('4.0', ['TZ;VALUE:America/New_York']));
        $written = $converted->card()->property('TZ');

        self::assertSame('America/New_York', $written?->value());
        self::assertSame('text', $written->parameter('VALUE')?->value());
        self::assertSame([], $converted->losses());
    }

    /**
     * **Nothing else is translated**, which is the half of this that says
     * where it stops: a `URL` whose value happens to be a `geo:` URI is a
     * `URL` in both versions (RFC 2426 §3.6.8, RFC 6350 §6.7.8) and crosses
     * over as it stands.
     */
    public function testAnotherPropertyIsNotTranslated(): void
    {
        $down = Converter::toThreeZero(self::card('4.0', ['URL:geo:37.386013,-122.082932']));

        self::assertSame('geo:37.386013,-122.082932', self::valueOf($down->card(), 'URL'));

        $up = Converter::toFourZero(self::card('3.0', ['URL:37.386013;-122.082932']));

        self::assertSame('37.386013;-122.082932', self::valueOf($up->card(), 'URL'));
        self::assertSame([], $up->losses());
    }

    /**
     * **And neither version of this crosses the step down to 2.1**, because
     * RFC 2426 §5 is the only normative account of that step there is and it
     * says nothing about either property. A rule nobody wrote is not a rule to
     * keep.
     */
    public function testTheStepDownToTwoOneLeavesBothAlone(): void
    {
        $converted = Converter::toTwoOne(self::card('3.0', [
            'GEO:37.386013;-122.082932',
            'TZ:-05:00',
            'N:Dawson;Frank;;;',
        ]));

        self::assertSame('37.386013;-122.082932', self::valueOf($converted->card(), 'GEO'));
        self::assertSame('-05:00', self::valueOf($converted->card(), 'TZ'));
        self::assertSame([], self::whereOf($converted->losses()));
    }

    /**
     * A card of the version asked for, with the lines given added to it.
     *
     * @param list<string> $lines
     */
    private static function card(string $version, array $lines = []): Component
    {
        $text = "BEGIN:VCARD\r\nVERSION:" . $version . "\r\nFN:Frank Dawson\r\n"
            . implode("\r\n", $lines) . ($lines === [] ? '' : "\r\n")
            . "END:VCARD\r\n";

        $objects = iterator_to_array((new Reader($text))->objects(), false);
        $card = $objects[0] ?? null;

        self::assertInstanceOf(Component::class, $card);

        return $card;
    }

    /**
     * The value of the one property of that name.
     */
    private static function valueOf(Component $card, string $name): ?string
    {
        return $card->property($name)?->value();
    }

    /**
     * What the findings say, in order.
     *
     * **The message is asserted rather than only the property it is about**,
     * because the message *is* the documented loss R-VOBJ-08 asks for: which
     * section removed what, and which value it was. A list that only counted
     * the losses would pass while the text of one said the wrong thing.
     *
     * @param list<\DavServices\VObject\Finding> $losses
     *
     * @return list<string>
     */
    private static function messagesIn(array $losses): array
    {
        $messages = [];

        foreach ($losses as $loss) {
            $messages[] = $loss->message();
        }

        return $messages;
    }

    /**
     * What the findings are about, in order, each named once.
     *
     * @param list<\DavServices\VObject\Finding> $losses
     *
     * @return list<string>
     */
    private static function whereOf(array $losses): array
    {
        $where = [];

        foreach ($losses as $loss) {
            $where[$loss->where()] = $loss->where();
        }

        return array_values($where);
    }
}
