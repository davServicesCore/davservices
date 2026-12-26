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

namespace DavServices\Tests\Unit\Http;

use DavServices\Http\Accepted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **RFC 2616 §14.1, which is the section RFC 6352 §5.1.1 names for the header.**
 *
 * The table below is the memo's own worked example, assertion for assertion:
 * the `Accept` field in `self::THE_MEMOS_EXAMPLE` "would cause the following
 * values to be associated", and those values are what this class is for.
 *
 * R-CARD-05, by way of §5.1.1.1.
 */
#[CoversClass(Accepted::class)]
final class AcceptedTest extends TestCase
{
    private const THE_MEMOS_EXAMPLE = 'text/*;q=0.3, text/html;q=0.7, text/html;level=1, '
        . 'text/html;level=2;q=0.4, */*;q=0.5';

    /**
     * **The worked example of §14.1, read back value for value.** Each row is
     * one line of the memo's own table.
     *
     * @param array<string, string> $parameters
     */
    #[DataProvider('theMemosOwnTable')]
    public function testTheQualityIsTheMostSpecificMatchingRange(
        string $type,
        array $parameters,
        float $quality,
    ): void {
        self::assertSame(
            $quality,
            Accepted::of(self::THE_MEMOS_EXAMPLE)->qualityOf($type, $parameters),
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string>, float}>
     */
    public static function theMemosOwnTable(): iterable
    {
        yield 'text/html;level=1 = 1' => ['text/html', ['level' => '1'], 1.0];
        yield 'text/html = 0.7' => ['text/html', [], 0.7];
        yield 'text/plain = 0.3' => ['text/plain', [], 0.3];
        yield 'image/jpeg = 0.5' => ['image/jpeg', [], 0.5];
        yield 'text/html;level=2 = 0.4' => ['text/html', ['level' => '2'], 0.4];
        yield 'text/html;level=3 = 0.7' => ['text/html', ['level' => '3'], 0.7];
    }

    /**
     * **No header means everything**: "If no Accept header field is present,
     * then it is assumed that the client accepts all media types."
     */
    public function testWithoutAHeaderEverythingIsAcceptable(): void
    {
        self::assertSame(1.0, Accepted::of(null)->qualityOf('text/vcard', ['version' => '4.0']));
    }

    /**
     * **And a header with nothing in it is read the same way.** §14.1's
     * `#(media-range …)` admits an empty list, and a client that listed nothing
     * has ruled nothing out; refusing a `GET` over an empty field would answer
     * a typo with a `406`.
     */
    public function testAnEmptyHeaderIsAsGoodAsNone(): void
    {
        self::assertSame(1.0, Accepted::of('  ')->qualityOf('application/xml'));
    }

    /**
     * **A quality of zero is a refusal**, and §3.9 says so in as many words:
     * "If a parameter has a quality value of 0, then content with this
     * parameter is `not acceptable' for the client."
     */
    public function testAZeroQualityIsNotAcceptable(): void
    {
        self::assertSame(0.0, Accepted::of('text/vcard;q=0')->qualityOf('text/vcard'));
    }

    /**
     * **The other worked example**, for the plain reading of a `q` beside a
     * range: "I prefer audio/basic, but send me any audio type if it is the
     * best available after an 80% mark-down in quality."
     */
    public function testTheOtherWorkedExample(): void
    {
        $accepted = Accepted::of('audio/*; q=0.2, audio/basic');

        self::assertSame(1.0, $accepted->qualityOf('audio/basic'));
        self::assertSame(0.2, $accepted->qualityOf('audio/mpeg'));
    }

    /**
     * **A type nobody named is not acceptable** where something else was: the
     * ranges are the whole of what the client will take.
     */
    public function testATypeNoRangeMatchesIsNotAcceptable(): void
    {
        self::assertSame(0.0, Accepted::of('text/vcard')->qualityOf('application/json'));
    }

    /**
     * **Names are matched without regard to case**, RFC 2616 §3.7 making "the
     * type, subtype, and parameter attribute names" case-insensitive. The
     * *value* is left alone, because the same section leaves that to the
     * parameter's own semantics — and a `version` is a string these memos print
     * as it is.
     */
    public function testTheNamesAreCaseInsensitiveAndTheValueIsNot(): void
    {
        $accepted = Accepted::of('TEXT/VCARD;VERSION=3.0');

        self::assertSame(1.0, $accepted->qualityOf('text/vcard', ['version' => '3.0']));
        self::assertSame(0.0, $accepted->qualityOf('text/vcard', ['version' => '3.0 ']));
    }

    /**
     * **A quoted value is the value inside the quotes**, §3.6's `value = token
     * | quoted-string` — and a comma inside those quotes does not end the
     * range, which is the one thing a splitter can get wrong.
     */
    public function testAQuotedValueIsUnquotedAndKeepsItsCommas(): void
    {
        $accepted = Accepted::of('text/vcard;version="3,0", application/json');

        self::assertSame(1.0, $accepted->qualityOf('text/vcard', ['version' => '3,0']));
        self::assertSame(1.0, $accepted->qualityOf('application/json'));
    }

    /**
     * **Everything after the first `q` is somebody else's business**: "The
     * first 'q' parameter (if any) separates the media-range parameter(s) from
     * the accept-params", and an `accept-extension` is no part of the media
     * type being asked for.
     */
    public function testWhatFollowsTheQualityIsNoPartOfTheRange(): void
    {
        self::assertSame(
            0.5,
            Accepted::of('text/vcard;q=0.5;charset=utf-8')->qualityOf('text/vcard'),
        );
    }

    /**
     * **A `q` nobody could parse is read as the default.** §14.1 fixes the
     * default at `q=1` and §3.9 writes the grammar of a `qvalue`; a value
     * outside it says what the client meant by nothing, and answering a
     * mistyped weight with a `406` would be reading a refusal into a typo.
     *
     * **The grammar is anchored at both ends**, so a weight with something in
     * front of it is no more a weight than one with something after it: `x1`
     * and `0.5x` are typos, not a refusal and not a mark-down.
     */
    #[DataProvider('weightsThatAreNone')]
    public function testAQualityOutsideTheGrammarIsTheDefault(string $header): void
    {
        self::assertSame(1.0, Accepted::of($header)->qualityOf('text/vcard'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function weightsThatAreNone(): iterable
    {
        yield 'a word' => ['text/vcard;q=high'];
        yield 'something in front of it' => ['text/vcard;q=x1'];
        yield 'something after it' => ['text/vcard;q=0.5x'];
        yield 'outside the range' => ['text/vcard;q=1.5'];
    }

    /**
     * **The more specific range wins wherever it stands.** §14.1 ranks by
     * precedence alone — "the most specific reference has precedence" — and a
     * client that wrote the catch-all first has still asked for `text/*` by
     * naming it.
     */
    public function testTheMoreSpecificRangeWinsWhereverItStands(): void
    {
        $accepted = Accepted::of('*/*;q=0.5, text/*;q=0.3, text/html;q=0.7');

        self::assertSame(0.3, $accepted->qualityOf('text/plain'));
        self::assertSame(0.7, $accepted->qualityOf('text/html'));
        self::assertSame(0.5, $accepted->qualityOf('image/jpeg'));
    }

    /**
     * **The type a caller asks about is folded too**, RFC 2616 §3.7: "The type,
     * subtype, and parameter attribute names are case-insensitive." A server
     * that published `TEXT/VCARD` would otherwise be told its own media type is
     * unacceptable.
     */
    public function testTheTypeAskedAboutIsReadWithoutRegardToCase(): void
    {
        $accepted = Accepted::of('text/vcard;q=0.6');

        self::assertSame(0.6, $accepted->qualityOf('TEXT/vcard'));
        self::assertSame(0.6, $accepted->qualityOf('text/VCARD'));
    }

    /**
     * **Spaces around a parameter's `=` are read rather than refused**, though
     * §3.7 forbids them: "Linear white space (LWS) MUST NOT be used between the
     * type and subtype, nor between an attribute and its value." §19.3 is why
     * they are read anyway — "We therefore recommend that operational
     * applications be tolerant of deviations whenever those deviations can be
     * interpreted unambiguously" — and a quoted version with a space in front
     * of it is unambiguous.
     */
    public function testAParameterWrittenWithSpacesIsStillRead(): void
    {
        self::assertSame(
            1.0,
            Accepted::of('text/vcard; version = "3.0"')->qualityOf('text/vcard', ['version' => '3.0']),
        );
    }

    /**
     * **Everything after a second slash belongs to the subtype.** That is what
     * the limit on the split is for, and answering `text/vcard/odd` as though
     * it were `text/vcard` would hand a caller a body for a media type nobody
     * asked about.
     */
    public function testASecondSlashIsPartOfTheSubtype(): void
    {
        self::assertSame(0.0, Accepted::of('text/vcard')->qualityOf('text/vcard/odd'));
    }

    /**
     * **A piece that is no parameter does not narrow the range.** §3.6 writes a
     * parameter as `attribute "=" value`, so a token standing on its own is
     * none — and reading it as a parameter with an empty value would narrow the
     * range to a media type carrying that very token, which is to say to
     * nothing. The leniency is the one §14.1's own default asks for elsewhere.
     */
    public function testAPieceThatIsNoParameterNarrowsNothing(): void
    {
        $accepted = Accepted::of('text/vcard;broken;;q=0.6');

        self::assertSame(0.6, $accepted->qualityOf('text/vcard', ['version' => '4.0']));
        self::assertSame(0.6, $accepted->qualityOf('text/vcard'));
    }

    /**
     * **A range that is no range at all is passed over**, and the ones beside
     * it still hold: `#(...)` is a list, and one malformed element of a list
     * says nothing about the rest.
     */
    public function testARangeWithoutASubtypeIsPassedOver(): void
    {
        $accepted = Accepted::of('nonsense, text/vcard;q=0.4');

        self::assertSame(0.4, $accepted->qualityOf('text/vcard'));
        self::assertSame(0.0, $accepted->qualityOf('application/json'));
    }

    /**
     * **Where two ranges of the same specificity both match, the first stands.**
     * §14.1 fixes the order by precedence — "the most specific reference has
     * precedence" — and says nothing about a tie, because a client naming the
     * same range twice has not said which of the two it meant.
     */
    public function testTheFirstOfTwoEquallySpecificRangesDecides(): void
    {
        self::assertSame(
            0.2,
            Accepted::of('text/vcard;q=0.2, text/vcard;q=0.9')->qualityOf('text/vcard'),
        );
    }
}
