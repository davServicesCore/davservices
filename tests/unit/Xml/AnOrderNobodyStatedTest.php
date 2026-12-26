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

namespace DavServices\Tests\Unit\Xml;

use DavServices\CalDav\Filter\CompFilter;
use DavServices\CalDav\Filter\Filter;
use DavServices\CalDav\Filter\PropFilter;
use DavServices\Dav\Locks\LockRequest;
use DavServices\Dav\Locks\LockScope;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\BadRequest;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a memo frees the order of the children it names, this server reads
 * them by name; where no memo frees it, the fragment's sequence stands.
 *
 * ## The sentence, and the two things it does not say
 *
 * RFC 4918 §17:
 *
 * > o  Element ordering is irrelevant unless otherwise stated,
 *
 * It says nothing about **which** fragments, because the sentence that
 * introduces the list already did: "XML DTD fragments are included for all the
 * XML elements defined in this specification. However, correct XML will not be
 * valid according to any DTD due to namespace usage and extension rules.  In
 * particular:". The bullets are the reasons correct XML will not validate
 * against *that* memo's fragments.
 *
 * And it says nothing about what "otherwise stated" looks like, because the
 * memo shows one. RFC 4918 §9.2: "Servers MUST process PROPPATCH instructions
 * in document order (an exception to the normal rule that ordering is
 * irrelevant)." A sentence in the normative text, flagged as the exception it
 * is — which is also why a sequence written in a fragment cannot be the
 * statement meant. Ordering can only make correct XML invalid against a DTD
 * where the DTD writes a sequence, so a reading that let a sequence count
 * would leave the bullet describing nothing at all.
 *
 * ## Where it reaches, and where CalDAV stands
 *
 * `DAV:propfind` and `DAV:lockinfo` are RFC 4918's own, and both are read by
 * name here. A `CALDAV:comp-filter` is not: RFC 4791 §1.2 binds the processing
 * of its XML to "the rules described in [RFC2518]; in particular, Section 14,
 * and Appendix 3 of that specification", and names rfc2518bis — the draft that
 * became RFC 4918 — only among its informative references (§14.2). RFC 2518
 * frees no order: its Section 14 is the ignore rule, and the one mention of
 * ordering in Appendix 3 stands in the passage that ends "There is no kindness
 * in accepting illegal combinations of XML elements."
 *
 * Every later memo of this family states the rule for its own fragments: RFC 6352
 * §2 and RFC 5689 §2 write "Element ordering is irrelevant unless explicitly
 * stated.", RFC 6578 §2 the same with an "otherwise" after it, and CalDAV's own
 * scheduling extension RFC 6638 §2 says it in lower case. None of them would need
 * to if the bullet travelled with a reference. CalDAV itself, the oldest, says
 * nothing of the sort, and every example it prints puts the children in the order
 * its fragments write.
 *
 * ## Measured on 25.12.2026 against `5d01b8a`
 *
 * | body | answer |
 * |---|---|
 * | `DAV:propfind` with its `DAV:include` in front | the included name answered |
 * | `DAV:lockinfo` in any of the six orders of its three | the lock read |
 * | `CALDAV:comp-filter` with a `CALDAV:time-range` last | `400` |
 *
 * 📌 **The cases here hold a reading, not a change.** Nothing in this library
 * moved for them: the two DAV readers already took their children by name, and
 * the three CalDAV refusals were already there. What was missing was the
 * reason, and a case that fails if either half is ever turned round.
 */
#[CoversClass(PropFind::class)]
#[CoversClass(LockRequest::class)]
#[CoversClass(Filter::class)]
#[CoversClass(CompFilter::class)]
#[CoversClass(PropFilter::class)]
final class AnOrderNobodyStatedTest extends TestCase
{
    private const SCOPE = '<D:lockscope><D:exclusive/></D:lockscope>';

    private const TYPE = '<D:locktype><D:write/></D:locktype>';

    private const OWNER = '<D:owner><D:href>/principals/alice</D:href></D:owner>';

    /**
     * RFC 4918 §14.20 writes `( propname | (allprop, include?) | prop )`, and
     * a client that sent the two the other way round asked for exactly the
     * same thing.
     */
    #[DataProvider('theTwoWaysOfAskingForEverythingAndMore')]
    public function testAPropFindIsReadWhicheverWayRoundItsTwoChildrenArrive(string $children): void
    {
        $answered = $this->propFind($children);

        self::assertStringContainsString('>Work<', $answered);
        self::assertStringContainsString('<d:quota-used-bytes/>', $answered);
        self::assertStringContainsString('HTTP/1.1 404 Not Found', $answered);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function theTwoWaysOfAskingForEverythingAndMore(): iterable
    {
        yield 'the order the fragment writes' => [
            '<D:allprop/><D:include><D:quota-used-bytes/></D:include>',
        ];

        yield 'the other way round' => [
            '<D:include><D:quota-used-bytes/></D:include><D:allprop/>',
        ];
    }

    /**
     * RFC 4918 §14.11 writes `(lockscope, locktype, owner?)`, so there are six
     * orders a client can send those three in and one lock they all ask for.
     */
    #[DataProvider('everyOrderTheThreeCanArriveIn')]
    public function testALockIsTakenWhateverOrderItsChildrenArriveIn(string $children): void
    {
        $asked = $this->lock($children);

        self::assertSame(LockScope::Exclusive, $asked->scope());

        $owner = $asked->owner();

        self::assertInstanceOf(Element::class, $owner);
        self::assertSame('{DAV:}owner', $owner->name());
        self::assertSame('/principals/alice', $owner->child('{DAV:}href')?->text());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function everyOrderTheThreeCanArriveIn(): iterable
    {
        yield 'the order the fragment writes' => [self::SCOPE . self::TYPE . self::OWNER];

        yield 'the owner in the middle' => [self::SCOPE . self::OWNER . self::TYPE];

        yield 'the type in front' => [self::TYPE . self::SCOPE . self::OWNER];

        yield 'the type in front, the owner in the middle' => [self::TYPE . self::OWNER . self::SCOPE];

        yield 'the owner in front' => [self::OWNER . self::SCOPE . self::TYPE];

        yield 'the owner in front, the scope last' => [self::OWNER . self::TYPE . self::SCOPE];
    }

    /**
     * And the other half of the reading: a CalDAV fragment's sequence is the
     * sequence it means, there being no memo that frees it.
     */
    #[DataProvider('filtersOutOfTheOrderTheirFragmentWrites')]
    public function testTheOrderACalDavFragmentWritesIsStillHeld(string $children, string $refusal): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage($refusal);

        Filter::of($this->filter($children));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function filtersOutOfTheOrderTheirFragmentWrites(): iterable
    {
        yield 'a time-range behind a prop-filter' => [
            '<C:comp-filter name="VCALENDAR"><C:comp-filter name="VEVENT">'
            . '<C:prop-filter name="SUMMARY"><C:text-match>Away</C:text-match></C:prop-filter>'
            . '<C:time-range start="20060104T000000Z" end="20060105T000000Z"/>'
            . '</C:comp-filter></C:comp-filter>',
            'A time-range comes before the filters of a CALDAV:comp-filter',
        ];

        yield 'a prop-filter behind a comp-filter' => [
            '<C:comp-filter name="VCALENDAR"><C:comp-filter name="VTODO">'
            . '<C:comp-filter name="VALARM"/>'
            . '<C:prop-filter name="SUMMARY"><C:text-match>Away</C:text-match></C:prop-filter>'
            . '</C:comp-filter></C:comp-filter>',
            'A prop-filter comes before the comp-filters of a CALDAV:comp-filter',
        ];

        yield 'a text-match behind a param-filter' => [
            '<C:comp-filter name="VCALENDAR"><C:comp-filter name="VEVENT">'
            . '<C:prop-filter name="ATTENDEE">'
            . '<C:param-filter name="PARTSTAT"><C:text-match>NEEDS-ACTION</C:text-match></C:param-filter>'
            . '<C:text-match>mailto:lisa@example.com</C:text-match>'
            . '</C:prop-filter>'
            . '</C:comp-filter></C:comp-filter>',
            'comes before the param-filters of a CALDAV:prop-filter',
        ];
    }

    /**
     * What a `PROPFIND` of that body answers, as the body of its response.
     */
    private function propFind(string $children): string
    {
        $root = (new MemoryCollection(''))->add((new MemoryFile('work.ics'))
            ->withProperty('{DAV:}displayname', 'Work'));
        $server = new Server(new Tree($root));
        $propFind = new PropFind($server);

        return (string) $propFind(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body(sprintf('<D:propfind xmlns:D="DAV:">%s</D:propfind>', $children)),
        ))->body();
    }

    /**
     * One `LOCK` request, read.
     */
    private function lock(string $children): LockRequest
    {
        return LockRequest::read(
            (new Reader())->parse(sprintf('<D:lockinfo xmlns:D="DAV:">%s</D:lockinfo>', $children)),
            new Headers(['Depth' => '0']),
        );
    }

    /**
     * One `CALDAV:filter`, parsed but not yet read.
     */
    private function filter(string $children): Element
    {
        return (new Reader())->parse(sprintf(
            '<C:filter xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:D="DAV:">%s</C:filter>',
            $children,
        ));
    }
}
