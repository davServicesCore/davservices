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
 * **A live property a client writes is still a live property** — RFC 4918
 * §4.1, which is where the obligation lives rather than in §15:
 *
 * > There are two categories of properties: "live" and "dead". A live property
 * > has its syntax and semantics enforced by the server. Live properties
 * > include cases where a) the value of a property is protected and maintained
 * > by the server, and b) **the value of the property is maintained by the
 * > client, but the server performs syntax checking on submitted values**. All
 * > instances of a given live property **MUST** comply with the definition
 * > associated with that property name. A dead property has its syntax and
 * > semantics enforced by the client; the server merely records the value of
 * > the property verbatim.
 *
 * Clause (b) describes exactly the arrangement this library has for the three
 * names a `PROPPATCH` may change, and the MUST that follows it is the one this
 * class keeps. §9.2.1 gives the status for breaking it, in a line of its own:
 *
 * > 409 (Conflict) - The client has provided a value whose semantics are not
 * > appropriate for the property.
 *
 * **The definitions are each in their own section.** §15.1 gives
 * `DAV:creationdate` the value "date-time (defined in [RFC3339], see the ABNF
 * in Section 5.6.)", and §15.2 gives `DAV:displayname` the value "Any text."
 * RFC 3339 §5.6 is now in `docs/referenzen/rfc/` with the other memos, because
 * a check written against an ABNF nobody here could read would be a guess:
 *
 * > date-time       = full-date "T" full-time
 * > full-date       = date-fullyear "-" date-month "-" date-mday
 * > full-time       = partial-time time-offset
 * > partial-time    = time-hour ":" time-minute ":" time-second [time-secfrac]
 * > time-offset     = "Z" / time-numoffset
 * > time-numoffset  = ("+" / "-") time-hour ":" time-minute
 *
 * with the ranges in its comments — month 01-12, the day "based on
 * month/year", hour 00-23, minute 00-59, and second "00-58, 00-59, 00-60 based
 * on leap second rules". **And one note decides a case that reading alone
 * would get wrong**: "the 'T' and 'Z' characters in this syntax may
 * alternatively be lower case 't' or 'z' respectively", which a specification
 * MAY further limit — §15.1 does not, so a lower-case date complies here.
 *
 * **The before-state, measured on 10.12.2026** against the tree
 * `examples/minimal-webdav` builds (`Backend\File\Directory`, whose `File`
 * keeps no properties of its own, so the dead-property store takes the write):
 *
 * | set as `DAV:creationdate` | what it is | answer |
 * |---|---|---|
 * | `1990-01-01T00:00:00Z` | a valid date-time | `200`, read back unchanged |
 * | `yesterday` | not a date at all | `200`, read back unchanged |
 * | `1990-13-45T99:99:99Z` | the shape, impossible numbers | `200`, read back unchanged |
 * | `Mon, 01 Jan 1990 00:00:00 GMT` | an HTTP-date, the wrong format | `200`, read back unchanged |
 * | `1990-01-01` | a full-date with no full-time | `200`, read back unchanged |
 * | (empty) | nothing at all | `200`, read back empty |
 *
 * and `DAV:displayname` took `<D:collection/>` the same way, answering `200`
 * and handing `<d:collection/>` back to the next `PROPFIND` as the name a
 * client is meant to show a user. Six values, one answer, and §4.1's MUST
 * applies to every one of them.
 *
 * **Two readings were weighed and refused.**
 *
 * **"A value a client sets makes it a dead property, and §4.1 leaves those to
 * the client."** §4.1 sorts properties by *name*, not by who wrote the value:
 * "All instances of a given live property MUST comply with the definition
 * associated with that property name", and clause (b) exists precisely for the
 * live property whose "value is maintained by the client". A name §15 defines
 * does not become dead because a client set it — §9.8.2 says the converse in
 * the same breath: "Servers SHOULD NOT convert live properties into dead
 * properties on the destination resource, because clients may then draw
 * incorrect conclusions about the state or functionality of a resource."
 *
 * **"Then check every live name a client could send."** The names a client may
 * change here are three, and only two are checked. `DAV:getcontentlanguage` is
 * left out and said so: §15.3 gives it the value "language-tag (language-tag is
 * defined in Section 3.10 of [RFC2616])", RFC 2616 is obsolete and its
 * successor RFC 9110 §8.5.1 defers to "<Language-Tag, see [RFC5646], Section
 * 2.1>" — and neither RFC 2616 nor RFC 5646 is in `docs/referenzen/rfc/`. The
 * grammar is also no one-liner. It is named here as its own piece of work
 * rather than guessed at.
 */
#[CoversClass(LivePropertyValues::class)]
#[CoversClass(PropPatch::class)]
final class AValueTheDefinitionDoesNotAllowTest extends TestCase
{
    /**
     * Every shape §15.1's "date-time (defined in [RFC3339])" leaves out, with
     * the production it fails.
     *
     * @return iterable<string, array{string}>
     */
    public static function datesTheDefinitionDoesNotAllow(): iterable
    {
        yield 'not a date at all' => ['yesterday'];
        yield 'the shape, impossible numbers' => ['1990-13-45T99:99:99Z'];
        yield 'an HTTP-date, which is the wrong format' => ['Mon, 01 Jan 1990 00:00:00 GMT'];
        yield 'a full-date with no full-time' => ['1990-01-01'];
        yield 'a full-time with no time-offset' => ['1990-01-01T00:00:00'];
        yield 'a space where the memo writes T' => ['1990-01-01 00:00:00Z'];
        yield 'a day the month does not have' => ['1990-02-30T00:00:00Z'];
        yield 'an hour past 23' => ['1990-01-01T24:00:00Z'];
        yield 'a minute past 59' => ['1990-01-01T00:60:00Z'];
        yield 'a second past 60, which the leap second rule stops at' => ['1990-01-01T00:00:61Z'];
        yield 'a time-numoffset hour past 23' => ['1990-01-01T00:00:00+99:00'];
        yield 'a time-numoffset minute past 59' => ['1990-01-01T00:00:00+01:60'];
        yield 'a time-secfrac with no digit in it' => ['1990-01-01T00:00:00.Z'];
        yield 'a year of two digits' => ['90-01-01T00:00:00Z'];
        yield 'nothing at all' => [''];
    }

    /**
     * §9.2.1's own line for this: "409 (Conflict) - The client has provided a
     * value whose semantics are not appropriate for the property." No
     * precondition element is named for it anywhere in §16, so none is given.
     */
    #[DataProvider('datesTheDefinitionDoesNotAllow')]
    public function testADateTheDefinitionDoesNotAllowIsRefused(string $value): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf('<D:set><D:prop><D:creationdate>%s</D:creationdate></D:prop></D:set>', $value));
        $body = (string) $response->body();

        self::assertSame(207, $response->status());
        self::assertSame(409, self::statusOf($body, 'creationdate'));
        self::assertStringNotContainsString('<d:error>', $body);
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * **And to every "refused" belongs a "not".** Every production RFC 3339
     * §5.6 does allow, including the two its own notes turn on: the lower-case
     * spelling, and the leap second.
     *
     * @return iterable<string, array{string}>
     */
    public static function datesTheDefinitionAllows(): iterable
    {
        yield 'the plain form' => ['1990-01-01T00:00:00Z'];
        yield 'lower case, which §5.6 allows and §15.1 does not further limit' => ['1990-01-01t00:00:00z'];
        yield 'a time-secfrac' => ['1990-01-01T00:00:00.123456Z'];
        yield 'a positive time-numoffset' => ['1990-01-01T00:00:00+01:00'];
        yield 'a negative time-numoffset' => ['1990-01-01T00:00:00-05:30'];
        yield 'the offset §4.3 spells for an unknown one' => ['1990-01-01T00:00:00-00:00'];
        yield 'the leap second §5.6 stops at' => ['1990-12-31T23:59:60Z'];
        yield 'a leap day' => ['2024-02-29T00:00:00Z'];
        yield 'the last day of a long month' => ['1990-01-31T23:59:59Z'];
    }

    #[DataProvider('datesTheDefinitionAllows')]
    public function testADateTheDefinitionAllowsIsWritten(string $value): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf('<D:set><D:prop><D:creationdate>%s</D:creationdate></D:prop></D:set>', $value));

        self::assertSame(200, self::statusOf((string) $response->body(), 'creationdate'));
        self::assertSame(['{DAV:}creationdate'], $this->fileIn($root)->propertyNames());
    }

    /**
     * §15.2's value is "Any text.", and an element is not text. A client that
     * shows the property to a user would be showing it markup.
     */
    public function testADisplayNameThatIsNotTextIsRefused(): void
    {
        $root = $this->tree();
        $response = $this->propPatch(
            $root,
            '<D:set><D:prop><D:displayname><D:collection/></D:displayname></D:prop></D:set>',
        );

        self::assertSame(409, self::statusOf((string) $response->body(), 'displayname'));
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * **And any text really is any.** §15.2 sets no further restriction, so a
     * name is not refused for being long, empty or awkward — only for not
     * being text.
     *
     * @return iterable<string, array{string}>
     */
    public static function textAnyNameMayBe(): iterable
    {
        yield 'a plain name' => ['Work'];
        yield 'nothing at all, which is still text' => [''];
        yield 'a name that reads like markup' => ['&lt;collection&gt;'];
        yield 'a name in another script' => ['Arbeitskalender &#8212; 2026'];
    }

    #[DataProvider('textAnyNameMayBe')]
    public function testAnyTextIsADisplayName(string $value): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf('<D:set><D:prop><D:displayname>%s</D:displayname></D:prop></D:set>', $value));

        self::assertSame(200, self::statusOf((string) $response->body(), 'displayname'));
        self::assertSame(['{DAV:}displayname'], $this->fileIn($root)->propertyNames());
    }

    /**
     * §9.2: all of them or none. A value the definition does not allow takes
     * the whole request down, and a name beside it that was perfectly good
     * hears `424` rather than a `200` nothing kept.
     */
    public function testAValueTheDefinitionRefusesTakesTheWholeRequestDown(): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, '<D:set><D:prop>'
            . '<D:displayname>Work</D:displayname>'
            . '<D:creationdate>yesterday</D:creationdate>'
            . '</D:prop></D:set>');
        $body = (string) $response->body();

        self::assertSame(409, self::statusOf($body, 'creationdate'));
        self::assertSame(424, self::statusOf($body, 'displayname'));
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * **A removal carries no value, so there is nothing to check.** §14.23's
     * `DAV:remove` names a property without giving it a value, and a `409`
     * about semantics that were never submitted would be an answer to a
     * question nobody asked.
     */
    public function testARemovalIsNotAValueAtAll(): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, '<D:remove><D:prop><D:creationdate/></D:prop></D:remove>');

        self::assertNotSame(409, self::statusOf((string) $response->body(), 'creationdate'));
    }

    /**
     * **And a name this memo never defined is the client's own business.**
     * §4.1 of a dead property: "the server merely records the value of the
     * property verbatim." Whatever XML it carries, nothing here judges it.
     */
    public function testANameWithNoDefinitionOfItsOwnIsLeftAlone(): void
    {
        $root = $this->tree();
        $response = $this->propPatch(
            $root,
            '<D:set><D:prop><X:colour xmlns:X="urn:example"><X:shade>mauve</X:shade></X:colour></D:prop></D:set>',
        );

        self::assertSame(200, self::statusOf((string) $response->body(), 'colour'));
        self::assertSame(['{urn:example}colour'], $this->fileIn($root)->propertyNames());
    }

    /**
     * The check asked on its own, as the method asks it: one name whose value
     * the definition refuses and one it allows.
     *
     * **Named because it is run from a foreign class otherwise**, and a
     * method's branches are attributed to the class under test only where a
     * case of its own takes them.
     */
    public function testItSettlesOnlyTheNameWhoseValueIsWrong(): void
    {
        $result = new PropPatchResult('work.ics', [
            '{DAV:}creationdate' => 'yesterday',
            '{DAV:}displayname' => 'Work',
        ]);

        LivePropertyValues::refuseWhatDoesNotComplyIn($result);

        self::assertSame(
            [409 => ['{DAV:}creationdate' => null], 424 => ['{DAV:}displayname' => null]],
            $result->byStatus(),
        );
        self::assertSame(['{DAV:}displayname' => 'Work'], $result->open());
        self::assertSame([], $result->errors());
    }

    /**
     * And a body whose every value complies is left entirely alone, so that
     * the check cannot be the thing that decides a request it has no business
     * in.
     */
    public function testItRefusesNothingWhereEveryValueComplies(): void
    {
        $element = new Element('{DAV:}creationdate');

        $element->appendText('1990-01-01T00:00:00Z');

        $result = new PropPatchResult('work.ics', [
            '{DAV:}creationdate' => $element,
            '{DAV:}displayname' => 'Work',
        ]);

        LivePropertyValues::refuseWhatDoesNotComplyIn($result);

        self::assertFalse($result->hasFailure());
        self::assertSame(
            ['{DAV:}creationdate' => $element, '{DAV:}displayname' => 'Work'],
            $result->open(),
        );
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
                || strpos($block, sprintf('<d:%s/>', $name)) !== false
                || strpos($block, sprintf(':%s ', $name)) !== false
                || strpos($block, sprintf(':%s/', $name)) !== false;

            if ($holdsTheName && preg_match('~<d:status>HTTP/1\.1 (\d{3})~', $block, $found) === 1) {
                return (int) $found[1];
            }
        }

        return null;
    }
}
