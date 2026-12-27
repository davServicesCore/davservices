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

namespace DavServices\Tests\Unit\CalDav\Report;

use DateTimeImmutable;
use DavServices\Acl\Principal;
use DavServices\CalDav\Calendar;
use DavServices\CalDav\Report\FreeBusyQuery;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the `ORGANIZER` of a published busy time, RFC 5545 §3.8.4.3.
 *
 * The section's conformance paragraph says it twice, and the second sentence
 * is this report's:
 *
 * > "This property MUST be specified in an iCalendar object that specifies the
 * > publication of a calendar user's busy time."
 *
 * And its description says which calendar user that is:
 *
 * > "When publishing a "VFREEBUSY" calendar component, the property is used to
 * > specify the calendar that the published busy time came from."
 *
 * **The calendar the busy time came from is the one the report ran on**, so
 * the value is a calendar user address of the principal that collection's
 * `DAV:owner` names — read through the properties this server answers, the
 * way {@see \DavServices\Plugin\Scheduling} reads the same two.
 */
#[CoversClass(FreeBusyQuery::class)]
final class AnOrganiserAPublicationOwesTest extends TestCase
{
    private const CALENDAR = 'calendars/work';

    private const PRINCIPAL = '/principals/bernard/';

    private const RANGE = 'start="20260105T000000Z" end="20260106T000000Z"';

    private const NOW = '2026-01-01T00:00:00+00:00';

    private const OWNER = '{DAV:}owner';

    private const ADDRESS_SET = '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set';

    private const HREF = '{DAV:}href';

    public function testThePublicationNamesTheCalendarItCameFrom(): void
    {
        self::assertStringContainsString(
            "ORGANIZER:mailto:bernard@example.com\r\n",
            $this->publication(self::ownedBy(self::PRINCIPAL), ['mailto:bernard@example.com']),
        );
    }

    public function testTheFirstOfSeveralAddressesIsTheOneWritten(): void
    {
        $written = $this->publication(self::ownedBy(self::PRINCIPAL), [
            'mailto:bernard@example.com',
            'mailto:bernard@example.net',
        ]);

        self::assertStringContainsString("ORGANIZER:mailto:bernard@example.com\r\n", $written);
        self::assertStringNotContainsString('example.net', $written);
    }

    /**
     * @param Element|null $owner What `DAV:owner` is answered with, or null
     *                            for a collection that answers it with nothing
     * @param list<string>|null $addresses The owner's calendar user addresses,
     *                                     or null where the set is not
     *                                     answered at all
     */
    #[DataProvider('ownersThatNameNobody')]
    public function testAPublicationNamesNobodyWhereThisServerCanName(?Element $owner, ?array $addresses): void
    {
        self::assertStringNotContainsString('ORGANIZER', $this->publication($owner, $addresses));
    }

    /**
     * Every way an owner can fail to name a calendar user.
     *
     * **§2.4.1 admits an empty set too**: it defines
     * `calendar-user-address-set` as `(DAV:href*)`, so a principal may answer
     * the property with nothing in it, which says as much as not answering it
     * at all — "If not present, then the associated calendar user is not
     * enabled for scheduling on the server".
     *
     * **RFC 3744 §5.1 allows two of them outright**: "Servers MAY implement
     * DAV:owner as protected property and MAY return an empty DAV:owner
     * element as property value in case no owner information is available."
     * So a collection may answer the property with nothing in it, and — the
     * element being `(href?)` — a collection that answers it not at all is
     * saying the same thing. Neither names a principal, and a `VFREEBUSY`
     * written under a guessed name would be worse than one written under
     * none: §3.8.4.3's description has the property "specify the calendar
     * that the published busy time came from", and a name nobody holds
     * specifies nothing.
     *
     * @return iterable<string, array{Element|null, list<string>|null}>
     */
    public static function ownersThatNameNobody(): iterable
    {
        yield 'a collection that answers no owner at all' => [null, ['mailto:bernard@example.com']];
        yield 'an owner element that names nobody' => [new Element(self::OWNER), ['mailto:bernard@example.com']];
        yield 'an owner child that is no href' => [
            self::naming(self::OWNER, [self::PRINCIPAL], '{DAV:}principal'),
            ['mailto:bernard@example.com'],
        ];
        yield 'an owner with no address of their own' => [self::ownedBy(self::PRINCIPAL), null];
        yield 'an address set that names nobody' => [self::ownedBy(self::PRINCIPAL), []];
        yield 'an owner href that leads nowhere' => [
            self::ownedBy('/principals/nobody/'),
            ['mailto:bernard@example.com'],
        ];
        yield 'an owner that is no principal' => [
            self::ownedBy('/calendars/work/'),
            ['mailto:bernard@example.com'],
        ];
        yield 'an owner href that climbs out of the tree' => [
            self::ownedBy('/../principals/bernard/'),
            ['mailto:bernard@example.com'],
        ];
    }

    /**
     * An XML writer is free to put whitespace around an element's content, and
     * what `DAV:owner` names is the URL inside the href rather than the line
     * breaks a pretty-printer left around it. Both properties are read the
     * same way, so both are answered here with indentation on them.
     */
    public function testAnHrefThatArrivedPrettyPrintedStillNamesItsOwner(): void
    {
        self::assertStringContainsString(
            "ORGANIZER:mailto:bernard@example.com\r\n",
            $this->publication(
                self::ownedBy("\n      " . self::PRINCIPAL . "\n    "),
                ["\n      mailto:bernard@example.com\n    "],
            ),
        );
    }

    /**
     * An owner this server does not serve at all.
     *
     * RFC 3744 §5.1.1's own example answers `DAV:owner` with an absolute URL,
     * `http://www.example.com/acl/users/gstein`, so nothing says the principal
     * a collection names is one this server holds. Where the href lies outside
     * what this server is mounted at, there is no node to read an address off
     * and no address is written.
     */
    public function testAnOwnerOutsideWhatThisServerServesNamesNobody(): void
    {
        self::assertStringNotContainsString(
            'ORGANIZER',
            $this->publication(
                self::ownedBy(self::PRINCIPAL),
                ['mailto:bernard@example.com'],
                '/dav/',
            ),
        );
    }

    public function testTheOrganiserStandsInTheBusyTimeAndNotInTheCalendar(): void
    {
        $written = $this->publication(self::ownedBy(self::PRINCIPAL), ['mailto:bernard@example.com']);
        $calendar = substr($written, 0, (int) strpos($written, 'BEGIN:VFREEBUSY'));

        self::assertStringContainsString('BEGIN:VFREEBUSY', $written);
        self::assertStringNotContainsString('ORGANIZER', $calendar);
    }

    public function testThePublicationStillCarriesWhatItCarriedBefore(): void
    {
        $written = $this->publication(self::ownedBy(self::PRINCIPAL), ['mailto:bernard@example.com']);

        self::assertStringContainsString("DTSTART:20260105T000000Z\r\n", $written);
        self::assertStringContainsString("DTEND:20260106T000000Z\r\n", $written);
        self::assertStringContainsString("FREEBUSY:20260105T120000Z/20260105T130000Z\r\n", $written);
    }

    /**
     * The answer to a report over a calendar whose owner is answered that way.
     *
     * @param Element|null $owner What `DAV:owner` is answered with, or null
     *                            for a collection that answers it with nothing
     * @param list<string>|null $addresses The owner's calendar user addresses,
     *                                     or null where the set is not
     *                                     answered at all
     * @param string $base Where this server is mounted. The tree is the same
     *                     either way; a server mounted below the root is how
     *                     an owner href can name a place it does not serve
     */
    private function publication(?Element $owner, ?array $addresses, string $base = '/'): string
    {
        $events = new EventEmitter();

        $events->on(PropertiesRequested::class, static function (PropertiesRequested $event) use ($owner, $addresses): void {
            $result = $event->result();

            if ($result->wants(self::OWNER) && $owner !== null && $event->node() instanceof Calendar) {
                $result->set(self::OWNER, $owner);
            }

            // Answered for whatever the owner names, principal or not, so
            // that a case can ask what happens when it is not one.
            if ($result->wants(self::ADDRESS_SET) && $addresses !== null) {
                $result->set(self::ADDRESS_SET, self::naming(self::ADDRESS_SET, $addresses));
            }
        });

        $work = new MemoryCollection('work');

        $work->add(new MemoryFile('meeting.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//davServices//Tests//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
            . "DTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"));

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))->add(Calendar::of($work)))
                ->add((new MemoryCollection('principals'))->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))),
        );

        $server = new Server($tree, $events, baseUri: $base);
        $body = sprintf(
            '<free-busy-query xmlns="urn:ietf:params:xml:ns:caldav"><time-range %s/></free-busy-query>',
            self::RANGE,
        );
        $report = new FreeBusyQuery(
            $server,
            now: static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW),
        );

        return (string) $report(
            new Request(
                'REPORT',
                rtrim($base, '/') . '/' . self::CALENDAR,
                headers: new Headers(['Depth' => '1']),
                body: new Body($body),
            ),
            $server->reader()->parse($body),
        )->body();
    }

    /**
     * `DAV:owner` as RFC 3744 §5.1.1's example writes it, one href deep.
     */
    private static function ownedBy(string $href): Element
    {
        return self::naming(self::OWNER, [$href]);
    }

    /**
     * One property naming URLs, as a deployment answers both of these.
     *
     * @param list<string> $urls
     * @param string $child What each URL is wrapped in. `DAV:href` is the one
     *                      both properties are defined with; a case hands in
     *                      another name to ask what a wrapper this server does
     *                      not know comes to
     */
    private static function naming(string $property, array $urls, string $child = self::HREF): Element
    {
        $element = new Element($property);

        foreach ($urls as $url) {
            $wrapper = new Element($child);

            $wrapper->appendText($url);
            $element->append($wrapper);
        }

        return $element;
    }
}
