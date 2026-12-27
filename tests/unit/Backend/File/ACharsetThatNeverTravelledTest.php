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
 * Test list for the charset a calendar body never said it was in. P3-31.
 *
 * **RFC 5545 §3.1.4 is three sentences, and the third is a MUST on whoever
 * sends the body:**
 *
 * > There is not a property parameter to declare the charset used in a
 * > property value. The default charset for an iCalendar stream is UTF-8 as
 * > defined in [RFC3629]. **The "charset" Content-Type parameter MUST be used
 * > in MIME transports to specify the charset being used.**
 *
 * §8.1 registers the media type "for use as a MIME content type" and lists
 * `charset` among its parameters, so an HTTP body of this type is where that
 * sentence applies: "The charset supported by this revision of iCalendar is
 * UTF-8."
 *
 * ## The finding
 *
 * This library's own suite asserted the breach. `FileTest::types()` pinned
 * `work.ics` to a bare `text/calendar`, and
 * {@see ServerOnADirectoryTest::testServesACollectionOfFilesFromEndToEnd()}
 * pinned the same string on the `Content-Type` of a `GET` — so every stored
 * calendar object resource went out saying nothing about the charset it was
 * in, while `CalDav\Report\FreeBusyQuery` wrote `charset=utf-8` on the one
 * body it composes itself. Half the server kept the sentence and half did not.
 *
 * ## The decisions
 *
 * 📌 **The examples of RFC 4791 do not settle it.** §5.3.2's `PUT` and
 * §7.10.1's answer both show a bare `Content-Type: text/calendar`, and an
 * example is no definition — the same reading this library already makes of
 * §7.10.1 about the `UID` it writes into a busy-time answer. The MUST is in
 * the memo that defines the format, and the one body this server already
 * composes keeps it.
 *
 * 📌 **UTF-8 is the only charset this server could truthfully name.** §8.1
 * deprecates every other one, and the sentence before the MUST makes UTF-8 the
 * default of an iCalendar stream, so naming it adds no claim beyond what a
 * reader must already assume.
 *
 * 📌 **`text/vcard` is left as it was.** RFC 6350 §10.1 permits no other
 * encoding — "encodings other than UTF-8 [RFC3629] MUST NOT be used" — but it
 * states no duty to name the parameter, listing only `version` as an optional
 * one. A server that invented the duty would be charting a sentence nobody
 * wrote.
 *
 * ⚠ **The other half of §8.1 stays open, and this file says so rather than
 * claiming it.** Of `component` the registration writes: "If the iCalendar
 * object contains more than one calendar component type, then multiple
 * component parameters MUST be specified." A stored object that carries a
 * `VEVENT` and the `VTIMEZONE` its `TZID` needs holds two of the types that
 * parameter names, so the condition is met and the consequent is a
 * MUST — read in parallel with `method`, which the same registration also
 * lists as optional and then requires under a condition of its own.
 * 📌 **The reading that it binds only the plurality of a parameter somebody
 * gives is rejected at the text**: "multiple component parameters MUST be
 * specified" says they must be specified, and a registration that meant to
 * leave presence alone would have nothing to say about it. What keeping it
 * costs is a parse of the body on every `GET`, which is a question of its own
 * and not this chunk's; {@see testNoComponentParameterIsWrittenYet()} pins
 * what the library does today.
 */
#[CoversClass(File::class)]
final class ACharsetThatNeverTravelledTest extends TestCase
{
    /** What §3.1.4's third sentence costs: nine characters. */
    private const CALENDAR = 'text/calendar; charset=utf-8';

    private string $root = '';

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/davservices-charset-' . bin2hex(random_bytes(8));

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
     * **A calendar object says which charset it is in**, and both extensions
     * §8.1's registration covers say it alike.
     */
    #[DataProvider('calendarNames')]
    public function testACalendarObjectSaysWhichCharsetItIsIn(string $name): void
    {
        self::assertSame(self::CALENDAR, $this->fileCalled($name)->contentType());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function calendarNames(): iterable
    {
        yield 'an object' => ['work.ics'];
        yield 'busy time' => ['busy.ifb'];
        yield 'the same in capitals' => ['WORK.ICS'];
    }

    /**
     * **And it says it where the sentence asks**, on the `Content-Type` of the
     * body itself.
     */
    public function testTheHeaderOfAGetCarriesIt(): void
    {
        $server = $this->server();
        $answer = (new Get($server))(new Request('GET', '/work.ics'));

        self::assertSame(200, $answer->status());
        self::assertSame(self::CALENDAR, $answer->headers()->first('Content-Type'));
    }

    /**
     * **And `DAV:getcontenttype` says the same thing**, which RFC 4918 §15.5
     * requires of it: the property "Contains the Content-Type header value […]
     * as it would be returned by a GET without accept headers", and its value
     * is a `media-type`, parameters and all.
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

        self::assertStringContainsString('<d:getcontenttype>' . self::CALENDAR . '</d:getcontenttype>', $answer);
    }

    /**
     * 📌 **Nothing else grows a parameter.** `text/vcard` is RFC 6350 §10.1's
     * to decide and it asks for none, and no memo this library serves says
     * anything about the rest.
     */
    #[DataProvider('untouchedNames')]
    public function testEveryOtherTypeIsLeftAsItWas(string $name, string $type): void
    {
        self::assertSame($type, $this->fileCalled($name)->contentType());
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
     * ⚠ **And no `component` parameter is written yet**, though this object
     * holds two of the types that parameter names — a `VEVENT` and the
     * `VTIMEZONE` its `TZID` needs. The case says what the library does today
     * rather than what §8.1 asks for, and the row for §8.1 keeps the gap.
     */
    public function testNoComponentParameterIsWrittenYet(): void
    {
        self::assertStringNotContainsString('component', $this->fileCalled('work.ics')->contentType());
    }

    /**
     * A file on the disc under that name, holding an object with two component
     * types in it.
     */
    private function fileCalled(string $name): File
    {
        file_put_contents($this->root . '/' . $name, self::OBJECT);

        return new File($this->root . '/' . $name, $name);
    }

    /**
     * The pieces an application puts together, over the directory this case
     * wrote into.
     */
    private function server(): Server
    {
        $this->fileCalled('work.ics');

        $events = new EventEmitter();
        $live = new LiveProperties();

        $events->on(PropertiesRequested::class, $live(...));

        return new Server(new Tree(new Directory($this->root)), $events);
    }

    /**
     * An object carrying a `VEVENT` and the `VTIMEZONE` its `TZID` needs, so
     * that §8.1's `component` condition — "more than one calendar component
     * type" — is met by the very body under test.
     */
    private const OBJECT = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
        . "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\n"
        . "TZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
        . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART;TZID=Europe/Berlin:20260105T120000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
}
