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

namespace DavServices\Tests\Unit\Plugin;

use DavServices\CalDav\Calendar;
use DavServices\CalDav\CalendarObject;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CalDav;
use DavServices\Tests\Unit\CalDav\MemoryCalendarHome;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * **RFC 4791 §5.3.2.1's second precondition, which nothing here ever asked.**
 *
 * > (CALDAV:valid-calendar-data): The resource submitted in the PUT request,
 * > or targeted by a COPY or MOVE request, MUST be valid data for the media
 * > type being specified (i.e., MUST contain valid iCalendar data);
 *
 * This server read the body far enough to know that it is one `VCALENDAR` and
 * no further. Everything RFC 5545 asks of what is inside — that a calendar
 * carries a `PRODID`, that a component holds the properties its own grammar
 * makes REQUIRED, that no property stands more often than it may — went
 * unasked, although {@see \DavServices\VObject\Validator} has answered all of
 * it from the start. Its only caller in `src/` was
 * {@see \DavServices\VObject\Repairer}, and nothing called that.
 *
 * The one thing it did ask of the contents is the `VERSION`, and that belongs
 * to the precondition before this one — see
 * {@see self::testAnswersACalendarWithNoVersionWithTheEarlierPrecondition()}.
 *
 * ## Who carries the duty, and which way it points
 *
 * The client submits and the server checks: a precondition is what a request
 * must satisfy, and RFC 4918 §16 says what happens when one is not satisfied —
 * the method fails and the body names the precondition. So this is a **lower
 * bound on the server's refusals**, not an upper one: a server that stored
 * invalid iCalendar would be storing what the sentence says it MUST NOT be
 * given.
 *
 * ## Which findings make data invalid
 *
 * {@see \DavServices\VObject\Severity} sorts them, and the sentence divides
 * them at exactly the line the enumeration already draws:
 *
 * - `Error` — "A MUST is broken and nothing but the author knows what was
 *   meant". Invalid.
 * - `Repair` — "A MUST is broken **and** the specification leaves exactly one
 *   way to put it right". **Also invalid**: a broken MUST is a broken MUST,
 *   and no sentence of RFC 4791 lets this server put a client's submission
 *   right instead of refusing it. RFC 5545 §3.6 argues the same way from the
 *   other side — "SHOULD NOT silently drop any components as that can lead to
 *   user data loss".
 * - `Warning` — "Nothing is broken, but something is likely a mistake". A
 *   SHOULD NOT is not a MUST, so such data is valid and this precondition has
 *   nothing to say about it.
 *
 * 📌 **The narrower reading is rejected**, that only `Error` makes data
 * invalid and a `Repair` finding may be stored as it came. It would read "MUST
 * contain valid iCalendar data" as "MUST contain data this server cannot
 * guess at", which is a sentence about the server rather than about the data.
 *
 * ## What this takes back from the guard beside it
 *
 * {@see \DavServices\CalDav\CalendarObject::mustHoldOneUid()} refused a
 * `VEVENT` without a `UID` under `CALDAV:valid-calendar-object-resource`,
 * which is §5.3.2.1's precondition for "all restrictions specified in Section
 * 4.1". §4.1 writes three sentences about a `UID` and every one of them
 * presupposes a value — "The UID property value of the calendar components
 * … MUST be unique", "components … that have different UID property values",
 * "components with the same UID property value" — so none of them asks a
 * component to have one. The sentence that does is RFC 5545 §3.6.1, and it is
 * broken outright.
 *
 * 📌 **The old answer is rejected.** Neither memo fixes an order between the
 * preconditions — RFC 4918 §16 defines what a precondition is and says
 * nothing about which to report when two fit — so the one whose sentence is
 * plainly broken answers, not the one that needs an inference to reach. The
 * refusals themselves are unchanged; only the name the client is given is.
 *
 * ## The charset, and which half of §6 is behind it
 *
 * RFC 5545 §6 names both charsets and only its first half is a duty this
 * server can break:
 *
 * > Applications MUST generate iCalendar streams in the UTF-8 charset and
 * > MUST accept an iCalendar stream in the UTF-8 or US-ASCII charset.
 *
 * **Generating is where it bites.** This library gives back the octets it was
 * given rather than normalising them — what a client wrote is what a client
 * reads — so octets it stores are octets it will one day serve, and a stream
 * no UTF-8 decoder can read is not one generated in the UTF-8 charset. The
 * door is the only place the question can be asked: a writer that transcoded
 * a value, or choked on it on the way out, would be the wrong answer for a
 * writer.
 *
 * 📌 **The second half is rejected as the ground for refusing.** A duty to
 * accept is a lower bound on what the server takes in and says nothing
 * whatever about what it may refuse; read as a ground for refusing, it would
 * be read backwards. It is kept whole all the same, because RFC 3629 §1 makes
 * every US-ASCII stream a UTF-8 stream already:
 *
 * > US-ASCII characters are encoded in one octet having the normal US-ASCII
 * > value, and any octet with such a value can only stand for a US-ASCII
 * > character, and nothing else.
 *
 * ## Which precondition answers it
 *
 * §5.3.2.1's, because §8.1 registers the media type whose name that section
 * means by "the media type being specified":
 *
 * > The charset supported by this revision of iCalendar is UTF-8.
 *
 * §3.1.4 says the same of a stream — "The default charset for an iCalendar
 * stream is UTF-8 as defined in [RFC3629]" — so octets no UTF-8 decoder can
 * read are not valid data for that media type.
 */
#[CoversClass(CalDav::class)]
#[CoversClass(CalendarObject::class)]
final class AnInvalidCalendarNobodyCheckedTest extends TestCase
{
    private const EVENT = "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTAMP:20260101T000000Z\r\n"
        . "DTSTART:20260105T120000Z\r\nDTEND:20260105T130000Z\r\nSUMMARY:An hour\r\n";

    private const VALID = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
        . self::EVENT . "END:VEVENT\r\nEND:VCALENDAR\r\n";

    /**
     * **The `PRODID` RFC 5545 §3.6 makes REQUIRED**, which this server took
     * without a word until now. The finding is a `Severity::Error`: §3.7.3
     * leaves the value open, so nobody but the author can say what belongs
     * there.
     */
    public function testRefusesACalendarWithNoProductIdentifier(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . self::EVENT . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/work/no-prodid.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * **The `VERSION` beside it is answered one precondition earlier**, and
     * this says which. §5.3.2.1 lists `CALDAV:supported-calendar-data` before
     * `CALDAV:valid-calendar-data` — "MUST be a supported media type (i.e.,
     * iCalendar) for calendar object resources" — and §5.2.4 is where a server
     * says which version of that type it keeps. A calendar that names no
     * version has not said it is the one this server keeps, so it never
     * reaches the question about what is inside it.
     *
     * 📌 **Answering it as invalid data is rejected**, although a missing
     * `VERSION` does break RFC 5545 §3.6's MUST as surely as a missing
     * `PRODID` does. Two preconditions fit, the memo lists one of them first,
     * and the one it lists first is about the type rather than about the
     * contents.
     */
    public function testAnswersACalendarWithNoVersionWithTheEarlierPrecondition(): void
    {
        $body = "BEGIN:VCALENDAR\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::EVENT . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/work/no-version.ics', $body);

        self::assertSame(415, $response->status());
        self::assertStringContainsString('supported-calendar-data', (string) $response->body());
    }

    /**
     * **But a `Severity::Repair` is refused where it does reach the question**,
     * which is asked of the precondition itself rather than through a request,
     * because the version check in {@see \DavServices\CalDav\Limits} stands in
     * front of the only calendar finding that carries one.
     *
     * §3.7.4 registers exactly one value, so the specification does leave one
     * way to put a missing `VERSION` right — and this server does not take it,
     * because nothing in RFC 4791 lets it write that value into somebody
     * else's file.
     */
    public function testRefusesDataWhoseOneFaultTheSpecificationCouldPutRight(): void
    {
        $object = CalendarObject::in(
            "BEGIN:VCALENDAR\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
                . self::EVENT . "END:VEVENT\r\nEND:VCALENDAR\r\n",
        );

        self::assertNotNull($object);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('VERSION MUST be specified once');

        CalendarObject::mustHoldValidData($object);
    }

    /**
     * **A component whose own grammar asks for more than it holds.** §3.6.1
     * makes `DTSTAMP` REQUIRED in a `VEVENT` under the same two comment lines
     * that make `UID` one, and only the second of the two was ever asked for.
     */
    public function testRefusesAnEventWithNoTimeStamp(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1@example.com\r\nDTSTART:20260105T120000Z\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/work/no-stamp.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * **But a SHOULD NOT is no breach of this precondition.** §3.6.1 puts
     * `rrule` under "; The following is OPTIONAL," and "; but SHOULD NOT occur
     * more than once.", which the validator answers with a `Severity::Warning`,
     * and warnings say that nothing is broken.
     */
    public function testStoresACalendarWhoseOnlyFaultIsAShouldNot(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::EVENT . "RRULE:FREQ=DAILY;COUNT=2\r\nRRULE:FREQ=WEEKLY;COUNT=2\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        self::assertSame(
            201,
            $this->putting($this->serverTaking(), '/calendars/work/twice.ics', $body)->status(),
        );
    }

    /**
     * **Where both preconditions fit, the one about the data answers.** This
     * body breaks §4.1 — two types of component in one resource — and RFC 5545
     * §3.6.2 as well, the `VTODO` carrying no `UID`, so either element would be
     * a true thing to say about it.
     *
     * 📌 **Answering with §4.1's element is rejected**, which is what the order
     * of the two guards decides and nothing else here would catch. RFC 4918
     * §16 says what a precondition is and nothing about which to report when
     * several fail, and §5.3.2.1 lists `CALDAV:valid-calendar-data` before
     * `CALDAV:valid-calendar-object-resource` — a listing rather than an
     * order, but the only hint either memo gives.
     */
    public function testAnswersWithTheDataPreconditionWhereBothFit(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::EVENT . "END:VEVENT\r\n"
            . "BEGIN:VTODO\r\nDTSTAMP:20260101T000000Z\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/work/both.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
        self::assertStringNotContainsString('valid-calendar-object-resource', (string) $response->body());
    }

    /**
     * **A warning does not stop the walk**, which is the half the case above
     * cannot show. The first `VEVENT` here carries two `RRULE`s and nothing
     * else wrong, so the validator reports its warning **first**; the second
     * carries no `UID` at all. A guard that gave up on the first finding it
     * was willing to let pass would never reach the second, and this body
     * would be stored.
     *
     * Measured rather than assumed: `Validator::check()` answers these two in
     * that order, the warning at index 0 and the error at index 1.
     */
    public function testLooksPastAWarningToTheErrorBehindIt(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::EVENT . "RRULE:FREQ=DAILY;COUNT=2\r\nRRULE:FREQ=WEEKLY;COUNT=2\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260106T120000Z\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/work/warn-then-err.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * **And the refusal says which sentence it rests on**, which no request can
     * show: RFC 4918 §16 puts the precondition's element in the body and the
     * prose nowhere, so the message is asked of the guard itself.
     */
    public function testSaysWhichSentenceTheCharsetRefusalRestsOn(): void
    {
        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage(
            'A calendar object is written in UTF-8 (RFC 5545 §8.1): '
                . 'the CALDAV:valid-calendar-data precondition of RFC 4791 §5.3.2.1.',
        );

        CalendarObject::mustBeWrittenInUtf8("BEGIN:VCALENDAR\r\nX-A:caf\xFF\r\nEND:VCALENDAR\r\n");
    }

    /**
     * **Octets no UTF-8 decoder can read**, which is the charset half: `\xFF`
     * appears in no UTF-8 sequence RFC 3629 defines, so this is not data for
     * the media type §8.1 registered.
     *
     * **The body is otherwise beyond reproach**, and that is the point of it:
     * an earlier version of this case left the `DTSTART` out, so the validator
     * refused it under the same precondition and the case was green whether the
     * charset was asked or not. The parser takes these octets without a murmur
     * — a `Lexer` that reads octets is the right answer for a reader — so with
     * no check at the door this body is stored and served back.
     */
    public function testRefusesOctetsThatAreNoUtf8(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::EVENT . "LOCATION:caf\xFF\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $response = $this->putting($this->serverTaking(), '/calendars/work/bad-octets.ics', $body);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * **And the same body in UTF-8 is stored**, which is the half that says the
     * charset is the only thing standing between the two: one octet apart, and
     * nothing else in either is different.
     */
    public function testStoresTheSameBodyWrittenInUtf8(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::EVENT . "LOCATION:caf\u{00E9}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        self::assertSame(
            201,
            $this->putting($this->serverTaking(), '/calendars/work/good-octets.ics', $body)->status(),
        );
    }

    /**
     * **And a stream in US-ASCII is taken**, which is the second half of §6's
     * duty: every octet in here stands for the US-ASCII character of the same
     * value, which RFC 3629 §1 says is what UTF-8 does with it too.
     */
    public function testStoresWhatIsWrittenInUsAscii(): void
    {
        self::assertSame(
            201,
            $this->putting($this->serverTaking(), '/calendars/work/ascii.ics', self::VALID)->status(),
        );
    }

    /**
     * **A stream in UTF-8 is taken and given back unchanged**, which is the
     * first half: a server that hands on the octets it was handed has
     * generated UTF-8.
     */
    public function testStoresWhatIsWrittenInUtf8AndGivesItBackUnchanged(): void
    {
        $body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Example Corp.//CalDAV Client//EN\r\n"
            . self::EVENT . "LOCATION:Caf\u{00E9} \u{4E2D}\u{6587}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

        $server = $this->serverTaking();

        self::assertSame(201, $this->putting($server, '/calendars/work/utf8.ics', $body)->status());
        self::assertStringContainsString(
            "LOCATION:Caf\u{00E9} \u{4E2D}\u{6587}",
            (string) $server->handle(new Request('GET', '/calendars/work/utf8.ics'))->body(),
        );
    }

    /**
     * **The same question on the way in by `COPY`**, which §5.3.2.1 names
     * beside the `PUT`: "The resource submitted in the PUT request, **or
     * targeted by a COPY or MOVE request**". The source stands outside any
     * calendar, where no precondition of this section reaches it, and the
     * destination is inside one.
     */
    public function testRefusesAnInvalidCalendarOnItsWayInByCopy(): void
    {
        $server = $this->serverTaking();
        $loose = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . self::EVENT . "END:VEVENT\r\nEND:VCALENDAR\r\n";

        self::assertSame(201, $this->putting($server, '/loose.ics', $loose)->status());

        $response = $server->handle(new Request('COPY', '/loose.ics', new Headers([
            'Host' => 'dav.example',
            'Destination' => 'http://dav.example/calendars/work/copied.ics',
        ])));

        self::assertSame(403, $response->status());
        self::assertStringContainsString('valid-calendar-data', (string) $response->body());
    }

    /**
     * A server of its own per case, because a `GET` asks what the `PUT`
     * before it left behind.
     */
    private function serverTaking(): Server
    {
        $calendars = new MemoryCalendarHome('calendars');

        $calendars->add(Calendar::of(new MemoryCollection('work')));

        $server = new Server(new Tree((new MemoryCollection(''))->add($calendars)));

        (new CalDav($server))->register(new Report($server));

        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('GET', (new Get($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));

        return $server;
    }

    private function putting(Server $server, string $path, string $body): Response
    {
        return $server->handle(new Request('PUT', $path, body: new Body($body)));
    }
}
