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

namespace DavServices\Tests\Unit\Backend\File;

use DavServices\Backend\File\Directory;
use DavServices\Backend\File\File;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Property\LiveProperties;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the component type the header never named. P3-44.
 *
 * **The other half of RFC 5545 §8.1's registration**, and the last ⚠ of the
 * whole matrix. Of the `component` parameter the registration writes:
 *
 * > The "component" parameter conveys the type of iCalendar calendar component
 * > within the body part. If the iCalendar object contains more than one
 * > calendar component type, then multiple component parameters MUST be
 * > specified.
 *
 * ## The finding
 *
 * Measured on `d31a35c`: a stored object carrying a `VTIMEZONE` and the
 * `VEVENT` whose `TZID` needs it — two of the types that parameter names, so
 * the condition is met — went out as a bare `text/calendar; charset=utf-8`,
 * on the `Content-Type` of a `GET` and in `DAV:getcontenttype` alike.
 * {@see ACharsetThatNeverTravelledTest} recorded that on 27.12.2026 and
 * pinned it rather than claiming the sentence; this chunk closes it.
 *
 * ## What the RFC decides
 *
 * 📌 **The parameter names the components of the body part, which are the
 * ones §3.6 lets stand there.** Its grammar is the `component` production of
 * that section, name for name: `"VEVENT" / "VTODO" / "VJOURNAL" /
 * "VFREEBUSY" / "VTIMEZONE" / iana-token / x-name` against `1*(eventc / todoc
 * / journalc / freebusyc / timezonec / iana-comp / x-comp)`. A `VALARM` and
 * the `STANDARD` and `DAYLIGHT` of an observance are components of RFC 5545
 * §3.6 too, and neither grammar admits one here: they are inside a component
 * rather than inside the object.
 *
 * 📌 **Written for one type as well as for several.** The MUST binds "if the
 * iCalendar object contains more than one calendar component type", and the
 * sentence before it is what the parameter is for — "conveys the type of
 * iCalendar calendar component within the body part". 📌 **The reading that
 * it goes out only where the MUST binds is rejected**: absence would then
 * carry two meanings at once, one type or a server that does not say, and a
 * client cannot tell them apart.
 *
 * 📌 **In the order the body names them**, the registration giving none. What
 * it must not depend on is anything outside the body: a parameter list sorted
 * by a name would still describe the body, but the body's own order is the
 * one thing every reader of it can check.
 *
 * 📌 **In capitals**, which §3.1 leaves open — "All names of properties,
 * property parameters, enumerated property values and property parameter
 * values are case-insensitive" — and §8.1's own grammar settles: it spells
 * each of the five that way, and an x-name is upper-case in §3.1's `x-name`
 * production as well.
 *
 * 📌 **And a body nobody can read names nothing.** The parameter is a claim
 * about what is in the body part, and a file holding something else is a file
 * this backend has nothing to say about — the bare media type its name earns
 * it, as before.
 */
#[CoversClass(File::class)]
final class ATypeTheHeaderNeverNamedTest extends TestCase
{
    /** What the name alone earns a calendar body, parameters aside. */
    private const CALENDAR = 'text/calendar; charset=utf-8';

    private string $root = '';

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/davservices-component-' . bin2hex(random_bytes(8));

        if (!mkdir($root)) {
            self::fail(sprintf('The test could not make "%s".', $root));
        }

        $this->root = $root;
    }

    protected function tearDown(): void
    {
        $entries = glob($this->root . '/*');

        foreach ($entries === false ? [] : $entries as $entry) {
            unlink($entry);
        }

        rmdir($this->root);
    }

    /**
     * **Two types in the body, two parameters on the header**, which is the
     * sentence itself: "If the iCalendar object contains more than one
     * calendar component type, then multiple component parameters MUST be
     * specified."
     */
    public function testAnObjectOfTwoTypesNamesBoth(): void
    {
        self::assertSame(
            self::CALENDAR . '; component=VTIMEZONE; component=VEVENT',
            $this->fileHolding(self::TWO_TYPES)->contentType(),
        );
    }

    /**
     * **One type, one parameter, however many components carry it.** The
     * sentence counts types and not components — "more than one calendar
     * component type" — and a recurrence set is several `VEVENT`s of one.
     */
    public function testEachTypeIsNamedOnceHoweverOftenItStands(): void
    {
        self::assertSame(
            self::CALENDAR . '; component=VEVENT',
            $this->fileHolding(self::TWO_EVENTS)->contentType(),
        );
    }

    /**
     * **A component inside a component is no component of the body part.**
     * This object holds a `VALARM` inside its `VEVENT` and a `STANDARD` and a
     * `DAYLIGHT` inside its `VTIMEZONE`, and §3.6's `component` production —
     * which §8.1's parameter grammar mirrors name for name — admits none of
     * the three where the object's own components stand.
     */
    public function testWhatStandsInsideAComponentIsNotNamed(): void
    {
        $type = $this->fileHolding(self::NESTED)->contentType();

        self::assertSame(self::CALENDAR . '; component=VTIMEZONE; component=VEVENT', $type);
        self::assertStringNotContainsString('VALARM', $type);
        self::assertStringNotContainsString('STANDARD', $type);
        self::assertStringNotContainsString('DAYLIGHT', $type);
    }

    /**
     * **One type is named too**, the sentence before the MUST being what the
     * parameter is for: it "conveys the type of iCalendar calendar component
     * within the body part".
     */
    #[DataProvider('oneTypeEach')]
    public function testAnObjectOfOneTypeNamesIt(string $name, string $body, string $component): void
    {
        self::assertSame(
            self::CALENDAR . '; component=' . $component,
            $this->fileHolding($body, $name)->contentType(),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function oneTypeEach(): iterable
    {
        yield 'an event' => ['work.ics', self::ONE_EVENT, 'VEVENT'];
        yield 'busy time' => ['busy.ifb', self::BUSY, 'VFREEBUSY'];
        yield 'a zone on its own' => ['zone.ics', self::ZONE, 'VTIMEZONE'];
    }

    /**
     * **A name the five do not carry is named as it stands**, both forms the
     * grammar allows beside them: `iana-token` and `x-name`.
     */
    #[DataProvider('namesBeyondTheFive')]
    public function testAnExtensionTypeIsNamedAsItStands(string $body, string $component): void
    {
        self::assertSame(
            self::CALENDAR . '; component=' . $component,
            $this->fileHolding($body)->contentType(),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function namesBeyondTheFive(): iterable
    {
        yield 'an iana-token' => [self::objectOf('VPOLL'), 'VPOLL'];
        yield 'an x-name' => [self::objectOf('X-PARTY'), 'X-PARTY'];
    }

    /**
     * **The parameter is written in capitals**, whatever case the body used.
     * §3.1 makes the names case-insensitive and §8.1's grammar spells all of
     * them one way, so this is the spelling that matches the registration.
     */
    public function testTheTypeIsNamedInCapitals(): void
    {
        self::assertSame(
            self::CALENDAR . '; component=VEVENT',
            $this->fileHolding(self::LOWER_CASE)->contentType(),
        );
    }

    /**
     * **A `BEGIN` folded over two lines is still a `BEGIN`.** §3.1 lets a
     * content line be split anywhere — "a long line can be split between any
     * two characters by inserting a CRLF immediately followed by a single
     * linear white-space character" — so the name is read after the
     * unfolding and not before it.
     */
    public function testAFoldedBeginIsRead(): void
    {
        self::assertSame(
            self::CALENDAR . '; component=VEVENT',
            $this->fileHolding(self::FOLDED)->contentType(),
        );
    }

    /**
     * **Several objects in one stream are one body part.** §8.1 speaks of
     * "the iCalendar objects of the iCalendar stream" where it means the
     * whole of it, and the parameter describes "the body part" rather than
     * one object in it.
     */
    public function testAStreamOfTwoObjectsNamesTheTypesOfBoth(): void
    {
        self::assertSame(
            self::CALENDAR . '; component=VEVENT; component=VTODO',
            $this->fileHolding(self::ONE_EVENT . self::ONE_TODO)->contentType(),
        );
    }

    /**
     * **And where there is nothing to name, nothing is named.** Three ways
     * that happens: a body that is no iCalendar stream at all, an object
     * holding properties and no component, and a file that has gone away
     * under the request.
     */
    #[DataProvider('nothingToName')]
    public function testABodyWithNoTypeToNameKeepsTheBareType(string $body): void
    {
        self::assertSame(self::CALENDAR, $this->fileHolding($body)->contentType());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nothingToName(): iterable
    {
        yield 'no calendar at all' => ['a shopping list, in a file called work.ics'];
        yield 'an object with no component' => [
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//EN\r\nEND:VCALENDAR\r\n",
        ];
        yield 'nothing whatever' => [''];
        yield 'a component with no object round it' => [
            "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\nEND:VEVENT\r\n",
        ];
    }

    /**
     * **A `BEGIN` that names nothing opens no component**, and the one beside
     * it is still named: §3.6 has the line as `"BEGIN" ":" iana-token CRLF`,
     * so a value this parameter could carry is a value the line has.
     */
    public function testABeginThatNamesNothingIsNoComponent(): void
    {
        self::assertSame(
            self::CALENDAR . '; component=VEVENT',
            $this->fileHolding(self::NAMELESS)->contentType(),
        );
    }

    /**
     * **A body that stops being readable names nothing either**, however far
     * it got: this one opens an object and a `VEVENT` and then carries a line
     * with no colon in it. The parameter is a claim about the body part, and
     * half a body part is not one — so what the name earns is all that is
     * said, as for a body that was never a stream at all.
     */
    public function testABodyThatBreaksOffPartWayNamesNothing(): void
    {
        self::assertSame(self::CALENDAR, $this->fileHolding(self::BROKEN_OFF)->contentType());
    }

    /**
     * **A file that is not there says what its name says**, and nothing about
     * a body nobody could open.
     */
    public function testAFileThatIsNotThereKeepsTheBareType(): void
    {
        self::assertSame(self::CALENDAR, (new File($this->root . '/gone.ics', 'gone.ics'))->contentType());
    }

    /**
     * **And the body is closed again when it has been read.** A listing asks
     * every member of a collection for its type, so a handle left open here
     * would be one per member — and a store that ran a server out of file
     * descriptors on a `PROPFIND` would be worse than one that said nothing
     * about the components at all.
     */
    public function testTheBodyIsClosedAgainWhenItHasBeenRead(): void
    {
        $file = $this->fileHolding(self::TWO_TYPES);
        $open = count(get_resources('stream'));

        $file->contentType();

        self::assertSame($open, count(get_resources('stream')));
    }

    /**
     * 📌 **No other type grows a parameter**, §8.1 registering `text/calendar`
     * and nothing else: a `text/vcard` is RFC 6350 §10.1's to decide and it
     * asks for none, and the rest carry a calendar body in no memo at all.
     */
    #[DataProvider('untouchedNames')]
    public function testEveryOtherTypeIsLeftAsItWas(string $name, string $type): void
    {
        self::assertSame($type, $this->fileHolding(self::TWO_TYPES, $name)->contentType());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function untouchedNames(): iterable
    {
        yield 'a contact' => ['alice.vcf', 'text/vcard'];
        yield 'plain text' => ['notes.txt', 'text/plain'];
        yield 'a picture' => ['logo.png', 'image/png'];
        yield 'something nobody knows' => ['backup.qqq', 'application/octet-stream'];
    }

    /**
     * **The header of a `GET` carries it**, which is where §8.1's registration
     * applies: the type is registered "for use as a MIME content type", and
     * the body part is what travels.
     */
    public function testTheHeaderOfAGetCarriesIt(): void
    {
        $server = $this->server();
        $answer = (new Get($server))(new Request('GET', '/work.ics'));

        self::assertSame(200, $answer->status());
        self::assertSame(
            self::CALENDAR . '; component=VTIMEZONE; component=VEVENT',
            $answer->headers()->first('Content-Type'),
        );
    }

    /**
     * **And `DAV:getcontenttype` says the same**, RFC 4918 §15.5 having it
     * "Contains the Content-Type header value […] as it would be returned by
     * a GET without accept headers" — so the two cannot be allowed to drift,
     * and a listing is where a client reads the type without asking for the
     * body.
     */
    public function testTheLivePropertySaysTheSameThing(): void
    {
        $server = $this->server();
        $answer = (string) (new PropFind($server))(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body(
                '<?xml version="1.0" encoding="utf-8"?>'
                . '<D:propfind xmlns:D="DAV:"><D:prop><D:getcontenttype/></D:prop></D:propfind>',
            ),
        ))->body();

        self::assertStringContainsString(
            '<d:getcontenttype>' . self::CALENDAR . '; component=VTIMEZONE; component=VEVENT</d:getcontenttype>',
            $answer,
        );
    }

    /**
     * A file on the disc holding that body, under a name whose extension
     * decides what it is.
     */
    private function fileHolding(string $body, string $name = 'work.ics'): File
    {
        file_put_contents($this->root . '/' . $name, $body);

        return new File($this->root . '/' . $name, $name);
    }

    /**
     * The pieces an application puts together, over the directory this case
     * wrote into.
     */
    private function server(): Server
    {
        $this->fileHolding(self::TWO_TYPES);

        $events = new EventEmitter();
        $live = new LiveProperties();

        $events->on(PropertiesRequested::class, $live(...));

        return new Server(new Tree(new Directory($this->root)), $events);
    }

    /**
     * An object whose one component carries that name, for the two forms
     * §8.1's grammar allows beside the five it spells out.
     */
    private static function objectOf(string $name): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//EN\r\n"
            . 'BEGIN:' . $name . "\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
            . 'END:' . $name . "\r\nEND:VCALENDAR\r\n";
    }

    /** The head every body below shares. */
    private const HEAD = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n";

    /** A zone and the event whose `TZID` needs it: two types, in that order. */
    private const TWO_TYPES = self::HEAD
        . "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\n"
        . "TZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART;TZID=Europe/Berlin:20260105T120000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** The same object with an alarm in the event and a second observance. */
    private const NESTED = self::HEAD
        . "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\n"
        . "TZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\n"
        . "BEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\n"
        . "END:DAYLIGHT\r\nEND:VTIMEZONE\r\n"
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART;TZID=Europe/Berlin:20260105T120000\r\n"
        . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT15M\r\nDESCRIPTION:Tea\r\nEND:VALARM\r\n"
        . "END:VEVENT\r\nEND:VCALENDAR\r\n";

    /** One event, and nothing else. */
    private const ONE_EVENT = self::HEAD
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** One task, for the stream that holds two objects. */
    private const ONE_TODO = self::HEAD
        . "BEGIN:VTODO\r\nUID:2@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DUE:20260105T120000Z\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";

    /** Two events of one type, which the recurrence overrides of §3.8.4.4 are. */
    private const TWO_EVENTS = self::HEAD
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nEND:VEVENT\r\n"
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "RECURRENCE-ID:20260106T120000Z\r\nDTSTART:20260106T140000Z\r\nEND:VEVENT\r\n"
        . "END:VCALENDAR\r\n";

    /** Busy time, which is what the `.ifb` extension is registered for. */
    private const BUSY = self::HEAD
        . "BEGIN:VFREEBUSY\r\nUID:3@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T000000Z\r\nDTEND:20260106T000000Z\r\nEND:VFREEBUSY\r\nEND:VCALENDAR\r\n";

    /** A zone published on its own, which §3.6 names as a form of its own. */
    private const ZONE = self::HEAD
        . "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\n"
        . "TZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n";

    /** The same event with every structural name in lower case. */
    private const LOWER_CASE = "begin:vcalendar\r\nversion:2.0\r\nprodid:-//Example Corp.//EN\r\n"
        . "begin:vevent\r\nuid:1@example.com\r\ndtstamp:20260101T000000Z\r\n"
        . "dtstart:20260105T120000Z\r\nend:vevent\r\nend:vcalendar\r\n";

    /** An object that opens a component and then carries a line with no colon. */
    private const BROKEN_OFF = self::HEAD
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "a shopping list\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** An object holding a nameless `BEGIN` beside a component that has one. */
    private const NAMELESS = self::HEAD
        . "BEGIN:\r\nEND:\r\n"
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    /** The same event again, with the `BEGIN` of its component folded. */
    private const FOLDED = self::HEAD
        . "BEG\r\n IN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
}
