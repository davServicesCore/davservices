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

namespace DavServices\Tests\Unit\Dav\Property;

use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Property\LivePropertyValues;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the third name RFC 4918 §15 leaves a client to write, and the
 * one {@see AValueTheDefinitionDoesNotAllowTest} named as work of its own:
 * `DAV:getcontentlanguage` (R-PROP-01).
 *
 * The duty is RFC 4918 §4.1's, as it is for the other two: "A live property
 * has its syntax and semantics enforced by the server. Live properties include
 * cases where [...] b) the value of the property is maintained by the client,
 * but the server performs syntax checking on submitted values. All instances
 * of a given live property **MUST** comply with the definition associated with
 * that property name."
 *
 * **The definition takes four memos to read, and the chain is the whole
 * decision.** §15.3's Value is "language-tag (language-tag is defined in
 * Section 3.10 of [RFC2616])", and its Purpose says what the property holds:
 * "Contains the Content-Language header value (from Section 14.12 of
 * [RFC2616]) as it would be returned by a GET without accept headers." That
 * header's definition has moved twice since: RFC 7231 says "Obsoletes: 2616"
 * and RFC 9110 says "Obsoletes: 2818, 7230, 7231, ...". RFC 9110 §8.5.1 then
 * writes the production out: `language-tag = <Language-Tag, see [RFC5646],
 * Section 2.1>`.
 *
 * **So the grammar is RFC 5646 §2.1's, not RFC 2616 §3.10's**, and the
 * difference is not academic. §3.10 wrote `primary-tag = 1*8ALPHA` and
 * `subtag = 1*8ALPHA`: letters only. RFC 9110 §8.5.1 gives `es-419` as an
 * example tag, and `419` is a UN M.49 region subtag of three digits — a server
 * holding to the obsolete grammar would refuse a tag the memo that defines the
 * header prints as an example. The other way round, `1*8ALPHA` takes a single
 * letter as a whole tag, which RFC 5646 allows only as `x`.
 *
 * **And the check stops at well-formedness**, which RFC 5646 §2.2.9 defines
 * for exactly this purpose: "A tag is considered 'well-formed' if it conforms
 * to the ABNF (Section 2.1). Language tags may be well-formed in terms of
 * syntax but not valid in terms of content." Validity needs the IANA Language
 * Subtag Registry, and the same section says why a server must not reach for
 * it: "Note that a tag's validity depends on the date of the registry used to
 * validate the tag. A more recent copy of the registry might contain a subtag
 * that an older version does not." §4.1 asks for syntax checking; a server
 * that checked content would refuse tomorrow's tag today.
 *
 * Measured on `16e1311`, against the tree `examples/minimal-webdav` builds:
 * every value below was taken with `200` and handed back by the next
 * `PROPFIND`, `en GB`, `de_DE`, `123`, `yesterday, maybe` and
 * `<D:collection/>` among them.
 */
#[CoversClass(LivePropertyValues::class)]
#[CoversClass(PropPatch::class)]
final class ALanguageTagThatIsNotOneTest extends TestCase
{
    /**
     * One shape per production of RFC 5646 §2.1's `langtag`, plus the two
     * productions beside it.
     *
     * @return iterable<string, array{string}>
     */
    public static function tagsTheAbnfCallsWellFormed(): iterable
    {
        yield 'a language at its shortest, 2*3ALPHA' => ['en'];
        yield 'a three-letter language' => ['sgn'];
        yield 'the 4ALPHA language reserved for future use' => ['abcd'];
        yield 'a registered language subtag, 5*8ALPHA' => ['abcdefgh'];
        yield 'a language with one extlang' => ['zh-yue'];
        yield 'a language with three, which is extlang at its longest' => ['zh-aaa-bbb-ccc'];
        yield 'a script, 4ALPHA' => ['en-Latn'];
        yield 'a region as an ISO 3166-1 code' => ['en-GB'];
        yield 'a region as a UN M.49 code, which is digits' => ['es-419'];
        yield 'language, script and region together' => ['zh-Hant-TW'];
        yield 'a variant that starts with a digit, so four long' => ['de-CH-1901'];
        yield 'two variants of 5*8alphanum' => ['sl-rozaj-biske'];
        yield 'an extension under its singleton' => ['de-DE-u-co-phonebk'];
        yield 'two extensions, each with its own singleton' => ['en-a-bbb-x-a-ccc'];
        yield 'a private use subtag on a language' => ['en-x-personal'];
        yield 'the privateuse production on its own' => ['x-pig-latin'];
        yield 'a privateuse subtag at its longest, 1*8alphanum' => ['x-abcdefgh'];
        yield 'another case of the same tag, which §2.1.1 calls the same tag' => ['EN-gb'];
        yield 'a tag that is well-formed and not valid, which §2.2.9 separates' => ['de-1901-1901'];
        yield 'a variant of four where a region of four digits would be read first' => ['en-4190'];
    }

    #[DataProvider('tagsTheAbnfCallsWellFormed')]
    public function testATagTheAbnfCallsWellFormedIsWritten(string $tag): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf(
            '<D:set><D:prop><D:getcontentlanguage>%s</D:getcontentlanguage></D:prop></D:set>',
            $tag,
        ));

        $stored = $this->fileIn($root)->properties(['{DAV:}getcontentlanguage']);
        $value = $stored['{DAV:}getcontentlanguage'] ?? null;

        self::assertSame(200, self::statusOf((string) $response->body(), 'getcontentlanguage'));
        self::assertInstanceOf(Element::class, $value);

        // Recorded as it came: §2.1.1 allows a convention for capitalisation
        // but forbids reading meaning into one, and §15.3 asks for no
        // canonical form, so `EN-gb` is kept as `EN-gb`.
        self::assertSame($tag, $value->text());
    }

    /**
     * **And to every "written" belongs a "refused".** Every shape §2.1 leaves
     * out, with the production it fails.
     *
     * @return iterable<string, array{string}>
     */
    public static function tagsTheAbnfDoesNotAllow(): iterable
    {
        yield 'one letter, which is no language subtag' => ['a'];
        yield 'the privateuse singleton with nothing after it' => ['x'];
        yield 'nine letters, past the maximum every subtag has' => ['abcdefghi'];
        yield 'nine alphanumerics in a variant' => ['en-123456789'];
        yield 'a trailing hyphen' => ['en-'];
        yield 'a leading hyphen' => ['-en'];
        yield 'an empty subtag between two hyphens' => ['en--GB'];
        yield 'a space, which §2.1 forbids anywhere in a tag' => ['en GB'];
        yield 'an underscore where the memo writes a hyphen' => ['de_DE'];
        yield 'digits where a language subtag belongs' => ['123'];
        yield 'a sentence' => ['yesterday, maybe'];
        yield 'an irregular tag that is not on the list' => ['i-klingonn'];
        yield 'two digits, which is neither a region nor a variant' => ['en-41'];
        yield 'nothing at all' => [''];
    }

    /**
     * §9.2.1's own line for this, as for the other two names: "409 (Conflict)
     * - The client has provided a value whose semantics are not appropriate
     * for the property." §16 names no precondition for it, so none is given.
     */
    #[DataProvider('tagsTheAbnfDoesNotAllow')]
    public function testATagTheAbnfDoesNotAllowIsRefused(string $tag): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf(
            '<D:set><D:prop><D:getcontentlanguage>%s</D:getcontentlanguage></D:prop></D:set>',
            $tag,
        ));
        $body = (string) $response->body();

        self::assertSame(207, $response->status());
        self::assertSame(409, self::statusOf($body, 'getcontentlanguage'));
        self::assertStringNotContainsString('<d:error>', $body);
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * §2.1's `irregular` production, whole: "non-redundant tags registered
     * during the RFC 3066 era" that "do not match the 'langtag' production and
     * would not otherwise be considered 'well-formed'". §2.1 calls them "a
     * fixed list that can never change", so the list is here in full and each
     * one has to be taken.
     *
     * @return iterable<string, array{string}>
     */
    public static function theIrregularTagsTheMemoListsForever(): iterable
    {
        foreach ([
            'en-GB-oed',
            'i-ami',
            'i-bnn',
            'i-default',
            'i-enochian',
            'i-hak',
            'i-klingon',
            'i-lux',
            'i-mingo',
            'i-navajo',
            'i-pwn',
            'i-tao',
            'i-tay',
            'i-tsu',
            'sgn-BE-FR',
            'sgn-BE-NL',
            'sgn-CH-DE',
        ] as $tag) {
            yield $tag => [$tag];
        }
    }

    #[DataProvider('theIrregularTagsTheMemoListsForever')]
    public function testAnIrregularGrandfatheredTagIsWritten(string $tag): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf(
            '<D:set><D:prop><D:getcontentlanguage>%s</D:getcontentlanguage></D:prop></D:set>',
            $tag,
        ));

        self::assertSame(200, self::statusOf((string) $response->body(), 'getcontentlanguage'));
        self::assertSame(['{DAV:}getcontentlanguage'], $this->fileIn($root)->propertyNames());
    }

    /**
     * **And §2.1's `regular` production needs no list of its own**, which the
     * memo says in the production's own comment: "these tags match the
     * 'langtag' production, but their subtags are not extended language or
     * variant subtags: their meaning is defined by their registration". Being
     * well-formed is all this check asks, so every one of them passes through
     * `langtag`. Listed anyway would be nine alternatives no input could ever
     * reach.
     *
     * @return iterable<string, array{string}>
     */
    public static function theRegularTagsThatNeedNoListing(): iterable
    {
        foreach ([
            'art-lojban',
            'cel-gaulish',
            'no-bok',
            'no-nyn',
            'zh-guoyu',
            'zh-hakka',
            'zh-min',
            'zh-min-nan',
            'zh-xiang',
        ] as $tag) {
            yield $tag => [$tag];
        }
    }

    #[DataProvider('theRegularTagsThatNeedNoListing')]
    public function testARegularGrandfatheredTagMatchesTheLangtagProduction(string $tag): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf(
            '<D:set><D:prop><D:getcontentlanguage>%s</D:getcontentlanguage></D:prop></D:set>',
            $tag,
        ));

        self::assertSame(200, self::statusOf((string) $response->body(), 'getcontentlanguage'));
        self::assertSame(['{DAV:}getcontentlanguage'], $this->fileIn($root)->propertyNames());
    }

    /**
     * An element is no language tag, the same way it is no display name: §15.3
     * writes `<!ELEMENT getcontentlanguage (#PCDATA) >`, and #PCDATA is
     * character data.
     */
    public function testAnElementIsNoLanguageTag(): void
    {
        $root = $this->tree();
        $response = $this->propPatch(
            $root,
            '<D:set><D:prop><D:getcontentlanguage><D:collection/></D:getcontentlanguage></D:prop></D:set>',
        );

        self::assertSame(409, self::statusOf((string) $response->body(), 'getcontentlanguage'));
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * **And a tag with an element beside it is no tag either.** §15.3's
     * content model is `<!ELEMENT getcontentlanguage (#PCDATA) >`, so a value
     * whose text reads `en-GB` and which carries a child element is not what
     * the definition allows, however well the text alone would pass.
     */
    public function testAWellFormedTagWithAnElementBesideItIsRefused(): void
    {
        $element = new Element('{DAV:}getcontentlanguage');

        $element->appendText('en-GB');
        $element->append(new Element('{DAV:}collection'));

        $result = new PropPatchResult('work.ics', ['{DAV:}getcontentlanguage' => $element]);

        LivePropertyValues::refuseWhatDoesNotComplyIn($result);

        self::assertSame('en-GB', $element->text());
        self::assertSame([409 => ['{DAV:}getcontentlanguage' => null]], $result->byStatus());
    }

    /**
     * **A value nobody could mean is still answered rather than suffered.** A
     * language tag has no length limit in §2.1 beyond the eight characters of
     * each subtag, so a client can send a kilometre of well-shaped subtags and
     * one wrong character at the end — the shape a pattern backtracks worst
     * on. PCRE gives up rather than hangs, and giving up is `false` from
     * `preg_match()`, which is not the `1` this check asks for: the tag is
     * refused either way.
     */
    public function testATagAsLongAsPatienceIsRefusedRatherThanSuffered(): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf(
            '<D:set><D:prop><D:getcontentlanguage>%s</D:getcontentlanguage></D:prop></D:set>',
            'en' . str_repeat('-abcde', 2000) . '!',
        ));

        self::assertSame(409, self::statusOf((string) $response->body(), 'getcontentlanguage'));
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * A removal carries no value, so there is nothing to check — §14.23 names
     * a property without giving it one.
     */
    public function testARemovalOfItIsNotAValueAtAll(): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, '<D:remove><D:prop><D:getcontentlanguage/></D:prop></D:remove>');

        self::assertNotSame(409, self::statusOf((string) $response->body(), 'getcontentlanguage'));
    }

    /**
     * The check asked on its own, as the method asks it, so that the branch
     * this name takes is attributed to a case of its own rather than to a
     * class that happens to run it.
     */
    public function testItSettlesTheTagAndLeavesTheRest(): void
    {
        $result = new PropPatchResult('work.ics', [
            '{DAV:}getcontentlanguage' => 'de_DE',
            '{DAV:}displayname' => 'Work',
        ]);

        LivePropertyValues::refuseWhatDoesNotComplyIn($result);

        self::assertSame(
            [409 => ['{DAV:}getcontentlanguage' => null], 424 => ['{DAV:}displayname' => null]],
            $result->byStatus(),
        );
        self::assertSame(['{DAV:}displayname' => 'Work'], $result->open());
        self::assertSame([], $result->errors());
    }

    /**
     * And a tag the ABNF allows leaves the result untouched, carried in an
     * element as a `PROPPATCH` body carries it.
     */
    public function testATagInAnElementIsLeftAlone(): void
    {
        $element = new Element('{DAV:}getcontentlanguage');

        $element->appendText('en-GB');

        $result = new PropPatchResult('work.ics', ['{DAV:}getcontentlanguage' => $element]);

        LivePropertyValues::refuseWhatDoesNotComplyIn($result);

        self::assertFalse($result->hasFailure());
        self::assertSame(['{DAV:}getcontentlanguage' => $element], $result->open());
    }

    private function tree(): MemoryCollection
    {
        return (new MemoryCollection(''))->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));
    }

    private function fileIn(MemoryCollection $root): MemoryFile
    {
        $file = $root->child('work.ics');

        if (!$file instanceof MemoryFile) {
            self::fail('The test tree has no work.ics in it.');
        }

        return $file;
    }

    private function propPatch(MemoryCollection $root, string $instructions): Response
    {
        $server = new Server(new Tree($root));
        $propPatch = new PropPatch($server);

        $server->onMethod('PROPPATCH', $propPatch(...));

        return $server->handle(new Request('PROPPATCH', '/work.ics', body: new Body(sprintf(
            '<D:propertyupdate xmlns:D="DAV:">%s</D:propertyupdate>',
            $instructions,
        ))));
    }

    /**
     * The status of the `DAV:propstat` the name stands in, which is how a
     * client reads one: the block, not the response's own code.
     */
    private static function statusOf(string $body, string $name): ?int
    {
        if (preg_match_all('~<d:propstat>(.*?)</d:propstat>~s', $body, $blocks) === false) {
            return null;
        }

        foreach ($blocks[1] as $block) {
            $holdsTheName = strpos($block, sprintf('<d:%s>', $name)) !== false
                || strpos($block, sprintf('<d:%s/>', $name)) !== false;

            if ($holdsTheName && preg_match('~<d:status>HTTP/1\.1 (\d{3})~', $block, $found) === 1) {
                return (int) $found[1];
            }
        }

        return null;
    }
}
