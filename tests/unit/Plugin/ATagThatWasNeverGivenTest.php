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

use DavServices\Acl\Principal;
use DavServices\Backend\ICalendarUserBackend;
use DavServices\CalDav\Calendar;
use DavServices\CalDav\Schedule\DeliveryStatus;
use DavServices\CalDav\Schedule\Inbox;
use DavServices\CalDav\Schedule\LocalTransport;
use DavServices\CalDav\Schedule\Outbox;
use DavServices\CalDav\Schedule\ScheduleTag;
use DavServices\CalDav\Schedule\Whereabouts;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\AfterMethod;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Delete;
use DavServices\Dav\Method\Get;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Property\LiveProperties;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Scheduling;
use DavServices\Tests\Unit\Backend\MemoryCalendarUserBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\Writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for RFC 6638 §3.2.10 — `CALDAV:schedule-tag`, its two header
 * fields (§8.2, §8.3), its property (§9.3) and the two sections that read it
 * (§3.2.10.1, §3.2.10.2). R-CAL-31.
 *
 * §3.2.10 opens with the problem and names the cost of not solving it:
 *
 * > Scheduling object resources on the server might change frequently as
 * > "Attendees" change their participation status, triggering updates to the
 * > "Organizer", and refreshes of other "Attendees'" copies of the scheduling
 * > object resource. This can lead to an "inconsequential" change to a
 * > calendar user's data -- one that does not directly impact the user's own
 * > participation status. When this occurs, clients have to reload calendar
 * > data and reconcile with changes being made by calendar users.
 *
 * Measured on `2a8848d`, every duty of the four sections at once:
 *
 * | Asked | Answered | Owed |
 * |---|---|---|
 * | `PUT` of a scheduling object resource | `201`, no `Schedule-Tag` | §3.2.10 |
 * | `GET` of one | `200`, an `ETag`, no `Schedule-Tag` | §3.2.10, §8.2 |
 * | `PROPFIND` for `CALDAV:schedule-tag` | `207` with `404 Not Found` | §9.3 |
 * | `COPY` into a calendar | `201`, no `Schedule-Tag` | §3.2.10 |
 * | `PUT` with `If-Schedule-Tag-Match` | `204`, **the acceptance destroyed** | §3.2.10.1 |
 * | `DELETE` with a stale `If-Schedule-Tag-Match` | `204`, **the resource gone** | §3.2.10.2 |
 *
 * And the conflict the section exists to avoid, twice over: an attendee's
 * answer moved the organizer's `ETag`, so his own `PUT` was refused `412`; and
 * in §3.2.10's own example — "when 'Attendee' 'A' replies to 'Organizer' 'O',
 * and 'Attendee' 'B' receives a scheduling message update" — attendee B's
 * `ETag` moved as well, where the section says hers "would remain the same".
 *
 * ## What the value is
 *
 * §9.3 says what the property is for in one line — "Indicates whether a
 * scheduling object resource has had a 'consequential' change made to it" —
 * and §3.2.10 says what that word means twice, in the same place both times:
 * an inconsequential change is "one that does not directly impact **the
 * user's own** participation status", arising from "a reply from **another**
 * 'Attendee'". §3.2.10.1 draws the same line a third time, telling the server
 * which part of a merged resource is not the client's to own: "all
 * 'Attendees' **other than the owner** of the scheduling object resource".
 *
 * So the tag is worked out from the resource itself, over everything in it
 * except the participation status of the attendees who are not its owner —
 * each such `ATTENDEE` property's `PARTSTAT` and `SCHEDULE-STATUS`, and the
 * `SCHEDULE-STATUS` of the `ORGANIZER`. Two resources that say the same thing
 * about what their owner is party to carry the same tag, and the rules of
 * §3.2.10 come out of that rather than being kept one by one.
 *
 * 📌 Rejected is storing the value. §3.2.10 asks for a tag that changes under
 * named conditions and never asks for one that is remembered, and §9.3's
 * COPY/MOVE behaviour says the opposite in so many words: "This property
 * value is determined by the server and MAY be different from the value on
 * the source resource." A stored tag would need a place for per-resource
 * server state that no calendar object in this library has —
 * {@see \DavServices\Dav\IProperties} is implemented by collections alone —
 * and it would have to be kept in step with every path through which a
 * resource can change, including the ones a backend takes on itself
 * (R-TREE-06).
 *
 * 📌 Rejected is masking the owner's own participation status along with the
 * others', which is what the letter of the attendee's second rule would ask
 * for: it has the tag stand still for an update "that only specifies changes
 * in the participation status of 'Attendees'", all of them. Three sentences
 * decide against it — §3.2.10's own definition of the word ("the user's own
 * participation status"), its account of where such an update comes from ("a
 * reply from another 'Attendee'"), and §3.2.10.1's "other than the owner" —
 * and the cost of the other reading is the thing the mechanism exists to
 * prevent. An organizer who puts an attendee back to `NEEDS-ACTION` has asked
 * that attendee to answer again; a tag that stood still there would let the
 * attendee's own client write its old `ACCEPTED` back over the question,
 * through the very merge §3.2.10.1 asks for.
 *
 * 📌 Rejected is the reading that keeps the letter of "MUST change the
 * CALDAV:schedule-tag property value when the scheduling object resource is
 * changed directly via an HTTP request" for a request that changes nothing
 * but masked data. A client may set another attendee's `PARTSTAT` back to
 * `NEEDS-ACTION` — §3.2.1 refuses every other value and that one is named as
 * the exception — and a resource that differs from the stored one in nothing
 * else has had no consequential change made to it, which is what §9.3 says
 * the property indicates. Nothing is lost by it either: what the mask hides
 * from the tag is exactly what §3.2.10.1's merge carries over, so the two are
 * each other's complement and the write survives.
 */
#[CoversClass(Scheduling::class)]
#[CoversClass(ScheduleTag::class)]
#[CoversClass(Whereabouts::class)]
#[CoversClass(LocalTransport::class)]
#[CoversClass(DeliveryStatus::class)]
final class ATagThatWasNeverGivenTest extends TestCase
{
    private const NS = 'urn:ietf:params:xml:ns:caldav';

    private const HOME_SET = '{' . self::NS . '}calendar-home-set';

    private const ADDRESS_SET = '{' . self::NS . '}calendar-user-address-set';

    private const OWNER = '{DAV:}owner';

    private const ADDRESSES = [
        'bernard' => ['mailto:bernard@example.com'],
        'cyrus' => ['mailto:cyrus@example.com'],
        'dorothy' => ['mailto:dorothy@example.com'],
    ];

    private const MINE = 'calendars/bernard/work/mine.ics';

    private const HERS = 'calendars/dorothy/work/hers.ics';

    private ?Server $server = null;

    private ?Tree $tree = null;

    /**
     * @var array<string, MemoryCollection>
     */
    private array $stores = [];

    /**
     * §3.2.10: "A response to any successful GET or PUT request targeting a
     * scheduling object resource MUST include a Schedule-Tag response header
     * with the value set to the same value as the CALDAV:schedule-tag WebDAV
     * property of the resource."
     */
    #[DataProvider('bothReads')]
    public function testAReadOfASchedulingObjectResourceCarriesItsTag(string $method): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $tag = $this->ask($method, self::MINE)->headers()->first('Schedule-Tag');

        self::assertNotNull($tag);
        self::assertSame(1, preg_match('/^"[^"]+"$/', $tag));
    }

    /**
     * RFC 9110 §9.3.2 is what carries it over to the method §3.2.10 does not
     * name: "The server SHOULD send the same header fields in response to a
     * HEAD request as it would have sent if the request method had been GET."
     *
     * @return iterable<string, array{string}>
     */
    public static function bothReads(): iterable
    {
        yield 'GET' => ['GET'];

        yield 'HEAD' => ['HEAD'];
    }

    /**
     * The other half of that sentence: the request that stores one.
     */
    public function testStoringOneGivesTheTagBackAtOnce(): void
    {
        $this->given();

        $stored = $this->ask('PUT', self::MINE, $this->theMeeting());
        $given = $stored->headers()->first('Schedule-Tag');

        self::assertSame(201, $stored->status());
        self::assertNotNull($given);
        self::assertSame($this->ask('GET', self::MINE)->headers()->first('Schedule-Tag'), $given);
    }

    /**
     * **And a calendar object resource that is no scheduling object resource
     * gets none.** §9.3: "The CALDAV:schedule-tag property MUST be defined on
     * all scheduling object resources", and §8.2: "All scheduling object
     * resources MUST support the Schedule-Tag header." Neither says anything
     * about the rest, and §3.1's two kinds are what a resource has to be one
     * of — an event nobody organises is neither.
     */
    public function testAnEventThatSchedulesNothingIsGivenNoTag(): void
    {
        $this->given();
        $this->store(self::MINE, $this->anEvent('SUMMARY:on my own'));

        self::assertNull($this->ask('GET', self::MINE)->headers()->first('Schedule-Tag'));
    }

    /**
     * **And neither is a scheduling message in an Inbox**, which is not a
     * scheduling object resource at all. §3.1 decides the two kinds of "a
     * calendar object resource", and §3 opens on where those live: "When a
     * calendar object resource is created, modified, or removed from a
     * **calendar collection**, the server examines the calendar data". An
     * Inbox is §2.2's own kind of collection, holding "scheduling messages"
     * that a client reads and removes.
     */
    public function testAMessageInAnInboxIsGivenNoTagEither(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $delivered = $this->theOnePathIn('calendars/cyrus/inbox');

        self::assertStringContainsString('METHOD:REQUEST', $this->storedAt($delivered));
        self::assertNull($this->ask('GET', $delivered)->headers()->first(Scheduling::TAG_FIELD));
    }

    /**
     * §8.2: "The Schedule-Tag response header provides the current value of
     * the CALDAV:schedule-tag property value." So the two are one value asked
     * for in two ways, and a client may use either (§8.3).
     */
    public function testThePropertyHoldsWhatTheHeaderSaid(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $tag = $this->ask('GET', self::MINE)->headers()->first('Schedule-Tag');

        self::assertNotNull($tag);

        // The quotation marks of the `opaque-tag` are the value's own, so XML
        // escapes them where the header field does not.
        self::assertStringContainsString(
            '<C:schedule-tag>' . str_replace('"', '&quot;', $tag) . '</C:schedule-tag>',
            $this->propertyOf(self::MINE),
        );
    }

    /**
     * And the resource that is owed no header is owed no property either.
     */
    public function testAnEventThatSchedulesNothingHasNoSuchProperty(): void
    {
        $this->given();
        $this->store(self::MINE, $this->anEvent('SUMMARY:on my own'));

        self::assertStringContainsString('404 Not Found', $this->propertyOf(self::MINE));
    }

    /**
     * The organizer's first rule, which is the one the whole section is for:
     *
     * > The server MUST NOT change the CALDAV:schedule-tag property value
     * > when the scheduling object resource is updated as the result of
     * > automatically processing a scheduling message reply from an
     * > "Attendee". For instance, when an "Attendee" replies to the
     * > "Organizer", the CALDAV:schedule-tag property is unchanged after the
     * > "Organizer's" scheduling object resource has been automatically
     * > updated by the server with the "Attendee's" new participation status.
     *
     * The entity tag moves, and that is the point: §3.2.10 has the client use
     * one of them rather than the other — "Clients SHOULD use the
     * If-Schedule-Tag-Match header on requests that update scheduling object
     * resources, instead of HTTP ETag-based precondition tests (e.g.,
     * If-Match)."
     */
    public function testAnAnswerFromAnAttendeeLeavesTheOrganizersTagAlone(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $was = $this->tagOf(self::MINE);
        $entity = $this->entityTagOf(self::MINE);

        self::assertSame(204, $this->accepts('cyrus')->status());
        self::assertStringContainsString('PARTSTAT=ACCEPTED', $this->storedAt(self::MINE));
        self::assertSame($was, $this->tagOf(self::MINE));
        self::assertNotSame($entity, $this->entityTagOf(self::MINE));
    }

    /**
     * **And so does one about a single instance of a series nothing has
     * overridden yet**, which is the other half of the same rule: §4.2 has the
     * server take "into account the fact that an 'Attendee' could have created
     * a new overridden iCalendar component to indicate different participation
     * status on one or more instances of a recurring event", so recording that
     * answer brings a component into being that was not there before.
     */
    public function testAndSoDoesOneAboutAnInstanceTheSeriesHadNoComponentFor(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theSeries());

        $was = $this->tagOf(self::MINE);

        self::assertSame(204, $this->ask(
            'PUT',
            $this->theOnePathIn('calendars/cyrus/work'),
            $this->theSeries(answeredOn: '20261102T100000Z'),
        )->status());

        self::assertStringContainsString('RECURRENCE-ID:20261102T100000Z', $this->storedAt(self::MINE));
        self::assertSame($was, $this->tagOf(self::MINE));
    }

    /**
     * The organizer's second rule: "The server MUST change the
     * CALDAV:schedule-tag property value when the scheduling object resource
     * is changed directly via an HTTP request (e.g., PUT, COPY, or MOVE)."
     */
    public function testTheOrganizersOwnChangeMovesHisTag(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $was = $this->tagOf(self::MINE);

        self::assertSame(204, $this->ask('PUT', self::MINE, $this->theMeeting(summary: 'Moved indoors'))->status());
        self::assertNotSame($was, $this->tagOf(self::MINE));
    }

    /**
     * The attendee's second rule, in §3.2.10's own example:
     *
     * > For instance, when "Attendee" "A" replies to "Organizer" "O", and
     * > "Attendee" "B" receives a scheduling message update from "Organizer"
     * > "O" with the new participation status of "Attendee" "A", the
     * > CALDAV:schedule-tag property of "Attendee" "B"'s scheduling object
     * > resource would remain the same.
     */
    public function testWhatOneAttendeeAnsweredLeavesTheOthersTagAlone(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $hers = $this->theOnePathIn('calendars/dorothy/work');
        $was = $this->tagOf($hers);
        $entity = $this->entityTagOf($hers);

        self::assertSame(204, $this->accepts('cyrus')->status());
        self::assertStringContainsString('PARTSTAT=ACCEPTED', $this->storedAt($hers));
        self::assertSame($was, $this->tagOf($hers));
        self::assertNotSame($entity, $this->entityTagOf($hers));
    }

    /**
     * The attendee's first rule: "The server MUST change the
     * CALDAV:schedule-tag property value when the scheduling object resource
     * is changed as the result of processing a scheduling message update from
     * an 'Organizer' that contains changes other than just the participation
     * status of 'Attendees'."
     */
    public function testAnUpdateBeyondParticipationStatusMovesHerTag(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $hers = $this->theOnePathIn('calendars/dorothy/work');
        $was = $this->tagOf($hers);

        self::assertSame(204, $this->ask('PUT', self::MINE, $this->theMeeting(summary: 'Moved indoors'))->status());
        self::assertStringContainsString('Moved indoors', $this->storedAt($hers));
        self::assertNotSame($was, $this->tagOf($hers));
    }

    /**
     * The attendee's third rule, which is the organizer's second again:
     * changed "directly via an HTTP request".
     */
    public function testHerOwnAnswerMovesHerTag(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $hers = $this->theOnePathIn('calendars/dorothy/work');
        $was = $this->tagOf($hers);

        self::assertSame(204, $this->accepts('dorothy')->status());
        self::assertNotSame($was, $this->tagOf($hers));
    }

    /**
     * **And a question put back to her moves it too**, which is where the
     * letter of the attendee's second rule is set aside for §3.2.10's own
     * definition of the word. An organizer who puts her back to
     * `NEEDS-ACTION` has asked her to answer again, and §3.2.10 calls a change
     * inconsequential only where it "does not directly impact the user's own
     * participation status". Hers is the one thing this update is about.
     */
    public function testAQuestionPutBackToHerMovesHerTagAsWell(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());
        $this->accepts('dorothy');

        $hers = $this->theOnePathIn('calendars/dorothy/work');
        $was = $this->tagOf($hers);

        self::assertSame(204, $this->ask(
            'PUT',
            self::MINE,
            $this->theMeeting(dorothy: ';PARTSTAT=NEEDS-ACTION'),
        )->status());

        self::assertNotSame($was, $this->tagOf($hers));
    }

    /**
     * The mask itself, with no delivery anywhere near it: two resources that
     * differ in the owner's own `PARTSTAT` and in nothing else carry two
     * tags.
     *
     * **The rules above are kept for the wrong reason without this pair.**
     * Writing an answer sets a `SCHEDULE-STATUS` on the `ORGANIZER` as well
     * (§3.2.1.3), so a tag taken over everything but the owner's own status
     * would still move for an answer she gave — and stand still for the one
     * thing §3.2.10 calls consequential. So the two resources are put into
     * the store directly, past every seam, and only the tag is asked for.
     */
    public function testTheOwnersOwnParticipationStatusIsPartOfTheTag(): void
    {
        $this->given();
        $this->store(self::HERS, $this->theMeeting(dorothy: ';PARTSTAT=NEEDS-ACTION'));

        $was = $this->tagOf(self::HERS);

        $this->store(self::HERS, $this->theMeeting(dorothy: ';PARTSTAT=ACCEPTED'));

        self::assertNotSame($was, $this->tagOf(self::HERS));
    }

    /**
     * And every other attendee's is not, which is the same measurement with
     * the other name in it.
     */
    public function testAndNobodyElsesIs(): void
    {
        $this->given();
        $this->store(self::HERS, $this->theMeeting(cyrus: ';PARTSTAT=NEEDS-ACTION'));

        $was = $this->tagOf(self::HERS);

        $this->store(self::HERS, $this->theMeeting(cyrus: ';PARTSTAT=ACCEPTED'));

        self::assertSame($was, $this->tagOf(self::HERS));
    }

    /**
     * **And neither is the status of a delivery to them**, the other half of
     * what §4.2 writes in one breath: "The server MUST also update or add the
     * 'SCHEDULE-STATUS' property parameter on each matching 'ATTENDEE'
     * iCalendar property and set its value to that of the 'REQUEST-STATUS'
     * property in the reply".
     */
    public function testNorTheStatusOfADeliveryToThem(): void
    {
        $this->given();
        $this->store(self::HERS, $this->theMeeting(cyrus: ';SCHEDULE-STATUS=1.2'));

        $was = $this->tagOf(self::HERS);

        $this->store(self::HERS, $this->theMeeting(cyrus: ';SCHEDULE-STATUS=2.0'));

        self::assertSame($was, $this->tagOf(self::HERS));
    }

    /**
     * **But what the organizer was told about her answer is hers**, and the
     * `ORGANIZER` property's `SCHEDULE-STATUS` is therefore left where it
     * stands: §3.2.1.3 has the server write it "on the 'ORGANIZER' property"
     * of an attendee's own copy, and what it says is whether her answer
     * arrived.
     */
    public function testWhatSheWasToldAboutHerOwnAnswerIsPartOfIt(): void
    {
        $this->given();
        $this->store(self::HERS, $this->theMeeting(organizer: ';SCHEDULE-STATUS=1.2'));

        $was = $this->tagOf(self::HERS);

        $this->store(self::HERS, $this->theMeeting(organizer: ';SCHEDULE-STATUS=2.0'));

        self::assertNotSame($was, $this->tagOf(self::HERS));
    }

    /**
     * §3.2.10's third sentence about the field: "A response to any successful
     * COPY or MOVE request that specifies a Destination request header
     * targeting a scheduling object resource MUST include a Schedule-Tag
     * response header with the value set to the same value as the
     * CALDAV:schedule-tag WebDAV property of the **destination** resource."
     *
     * Which is the destination and not the Request-URI, as §9.3's COPY/MOVE
     * behaviour says in its own words: "This property value is determined by
     * the server and MAY be different from the value on the source resource."
     *
     * @return iterable<string, array{string}>
     */
    public static function bothTransfers(): iterable
    {
        yield 'COPY' => ['COPY'];

        yield 'MOVE' => ['MOVE'];
    }

    #[DataProvider('bothTransfers')]
    public function testATransferIntoACalendarGivesTheDestinationsTag(string $method): void
    {
        $this->given();
        $this->store('calendars/bernard/files/loose.ics', $this->theMeeting());

        $carried = $this->ask($method, 'calendars/bernard/files/loose.ics', headers: [
            'Destination' => '/' . self::MINE,
        ]);

        self::assertSame(201, $carried->status());
        self::assertSame($this->tagOf(self::MINE), $carried->headers()->first(Scheduling::TAG_FIELD));
    }

    /**
     * §9.3: "Protected: This property MUST be protected, as only the server
     * can update the value."
     */
    public function testNoClientMayWriteTheTag(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $answer = (string) $this->ask(
            'PROPPATCH',
            self::MINE,
            '<D:propertyupdate xmlns:D="DAV:" xmlns:C="' . self::NS . '"><D:set><D:prop>'
            . '<C:schedule-tag>"made up"</C:schedule-tag></D:prop></D:set></D:propertyupdate>',
        )->body();

        self::assertStringContainsString('403 Forbidden', $answer);
        self::assertStringContainsString('cannot-modify-protected-property', $answer);
    }

    /**
     * §3.2.10.1's first half: "If the value of the If-Schedule-Tag-Match
     * header matches the current value of the CALDAV:schedule-tag property,
     * the server MUST take any 'ATTENDEE' property changes for all
     * 'Attendees' other than the owner of the scheduling object resource and
     * apply those to the new resource being stored."
     *
     * So the organizer writes over a resource whose only newer content is an
     * answer he never saw, and the answer is still there afterwards. This is
     * the whole of §3.2.10 in one request: without it the client would have
     * had to reload, and with the entity tag alone it was answered `412`.
     */
    public function testWhatTheOthersAnsweredSurvivesAGuardedWrite(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $held = $this->tagOf(self::MINE);

        $this->accepts('cyrus');

        $written = $this->ask('PUT', self::MINE, $this->theMeeting(summary: 'Moved indoors'), [
            'If-Schedule-Tag-Match' => $held,
        ]);

        self::assertSame(204, $written->status());
        self::assertStringContainsString('Moved indoors', $this->storedAt(self::MINE));

        // The delivery status is the fresh invitation's — §3.2.1.1 has one go
        // out for a change the attendees have to see — written over the one
        // the merge carried in. What the merge was for is the `PARTSTAT`
        // beside it, which the client's own body knew nothing about.
        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-STATUS=1.2:mailto:cyrus@example.com',
            $this->storedAt(self::MINE),
        );
    }

    /**
     * **And an answer about one instance alone survives with it**, which is
     * the component §4.2 brings into being rather than a parameter on one that
     * was already there. A merge that worked property by property inside the
     * components both copies have would drop it, and with it the only record
     * that the attendee declined that day.
     */
    public function testAndSoDoesOneAboutASingleInstance(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theSeries());

        $held = $this->tagOf(self::MINE);

        $this->ask('PUT', $this->theOnePathIn('calendars/cyrus/work'), $this->theSeries('20261102T100000Z'));

        self::assertSame(204, $this->ask('PUT', self::MINE, $this->theSeries(), [
            'If-Schedule-Tag-Match' => $held,
        ])->status());

        self::assertStringContainsString('RECURRENCE-ID:20261102T100000Z', $this->storedAt(self::MINE));
        self::assertStringContainsString('PARTSTAT=DECLINED', $this->storedAt(self::MINE));
    }

    /**
     * §3.2.10.1's second half: "Otherwise, the server MUST fail the request
     * with a 412 Precondition Failed status code."
     */
    public function testAWriteGuardedByATagTheResourceNeverHadIsRefused(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $refused = $this->ask('PUT', self::MINE, $this->theMeeting(summary: 'Moved indoors'), [
            'If-Schedule-Tag-Match' => '"not this one"',
        ]);

        self::assertSame(412, $refused->status());
        self::assertStringNotContainsString('Moved indoors', $this->storedAt(self::MINE));
    }

    /**
     * **And one guarded against a resource that is not there yet is refused
     * too**: a resource with no `CALDAV:schedule-tag` property has none for a
     * value to match, and §3.2.10.1 has exactly two outcomes.
     */
    public function testAWriteThatWouldCreateIsRefusedWhateverItNames(): void
    {
        $this->given();

        $refused = $this->ask('PUT', self::MINE, $this->theMeeting(), [
            'If-Schedule-Tag-Match' => '"anything at all"',
        ]);

        self::assertSame(412, $refused->status());
        self::assertSame([], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * §3.2.10.2, for the method the measurement caught destroying a resource
     * on a value that matched nothing: "If the value of the
     * If-Schedule-Tag-Match header matches the current value of the
     * CALDAV:schedule-tag property, the server performs the normal DELETE,
     * COPY, or MOVE request processing for the resource. Otherwise, the
     * server MUST fail the request with a 412 Precondition Failed status
     * code."
     */
    public function testARemovalGuardedByAStaleTagIsRefused(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $refused = $this->ask('DELETE', self::MINE, headers: ['If-Schedule-Tag-Match' => '"not this one"']);

        self::assertSame(412, $refused->status());
        self::assertSame(['mine.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * And one guarded by the tag the resource really carries goes through.
     */
    public function testARemovalGuardedByTheCurrentTagGoesThrough(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $removed = $this->ask('DELETE', self::MINE, headers: [
            'If-Schedule-Tag-Match' => $this->tagOf(self::MINE),
        ]);

        self::assertSame(204, $removed->status());
        self::assertSame([], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * The same of the two that carry a resource somewhere else.
     */
    #[DataProvider('bothTransfers')]
    public function testATransferGuardedByAStaleTagIsRefused(string $method): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $refused = $this->ask($method, self::MINE, headers: [
            'Destination' => '/calendars/bernard/files/filed.ics',
            'If-Schedule-Tag-Match' => '"not this one"',
        ]);

        self::assertSame(412, $refused->status());
        self::assertSame([], $this->namesIn('calendars/bernard/files'));
    }

    /**
     * **But never about where it is going**, which §3.2.10 says in a sentence
     * of its own: "The If-Schedule-Tag-Match request header applies only to
     * the Request-URI, and not to the destination of a COPY or MOVE." So a
     * transfer that names the source's own tag carries over a destination
     * whose tag is something else entirely, and is not refused for it.
     */
    #[DataProvider('bothTransfers')]
    public function testADestinationIsNotHeldToTheValueEither(string $method): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());
        $this->store('calendars/bernard/files/filed.ics', $this->anEvent('SUMMARY:already here', '2'));

        $carried = $this->ask($method, self::MINE, headers: [
            'Destination' => '/calendars/bernard/files/filed.ics',
            'Overwrite' => 'T',
            'If-Schedule-Tag-Match' => $this->tagOf(self::MINE),
        ]);

        self::assertSame(204, $carried->status());
        self::assertStringContainsString('Review', $this->storedAt('calendars/bernard/files/filed.ics'));
    }

    /**
     * **A resource that is no scheduling object resource is held to it all
     * the same**, and the field is what makes the difference: §9.3 defines
     * the property on scheduling object resources, so there is nothing here
     * for a value to match and §3.2.10.2 leaves exactly one other outcome.
     */
    public function testAnEventThatSchedulesNothingHasNoValueToMatchEither(): void
    {
        $this->given();
        $this->store(self::MINE, $this->anEvent('SUMMARY:on my own'));

        $refused = $this->ask('DELETE', self::MINE, headers: ['If-Schedule-Tag-Match' => '"anything"']);

        self::assertSame(412, $refused->status());
        self::assertSame(['mine.ics'], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * And so is a path outside a calendar collection, where §3.1 has no kind
     * to decide and this server no owner to decide it against.
     */
    public function testAndNeitherHasAPathOutsideACalendar(): void
    {
        $this->given();
        $this->store('calendars/bernard/files/loose.ics', $this->theMeeting());

        $refused = $this->ask('DELETE', 'calendars/bernard/files/loose.ics', headers: [
            'If-Schedule-Tag-Match' => '"anything"',
        ]);

        self::assertSame(412, $refused->status());
        self::assertSame(['loose.ics'], $this->namesIn('calendars/bernard/files'));
    }

    /**
     * **But a request that sends no such field is weighed against nothing**,
     * which is RFC 4918 §12.1's other half: "if the client did not include a
     * conditional header in the request, then the server MUST NOT use this
     * status code."
     */
    public function testAnUnguardedRemovalIsNotRefused(): void
    {
        $this->given();
        $this->store(self::MINE, $this->anEvent('SUMMARY:on my own'));

        self::assertSame(204, $this->ask('DELETE', self::MINE)->status());
        self::assertSame([], $this->namesIn('calendars/bernard/work'));
    }

    /**
     * A body this server cannot read is not merged into: there is nothing to
     * carry anything onto, and RFC 4791 §5.3.2's own precondition is the
     * honest refusal for it.
     */
    public function testABodyThatIsNoCalendarObjectIsNotMergedInto(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $written = $this->ask('PUT', self::MINE, 'not a calendar object at all', [
            'If-Schedule-Tag-Match' => $this->tagOf(self::MINE),
        ]);

        self::assertSame(204, $written->status());
        self::assertSame('not a calendar object at all', $this->storedAt(self::MINE));
    }

    /**
     * A parameter the stored resource does not carry is taken off the
     * incoming one rather than left standing. The organizer is allowed to
     * write this one value and only this one — §3.2.1 refuses "a value other
     * than 'NEEDS-ACTION'" — so what he sends back is what his client last
     * saw, and the resource has moved on from it.
     */
    public function testAStatusTheStoredResourceHasLostIsTakenOffAgain(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting(cyrus: ';PARTSTAT=NEEDS-ACTION'));

        $held = $this->tagOf(self::MINE);

        $this->store(self::MINE, $this->theMeeting());

        self::assertSame(204, $this->ask(
            'PUT',
            self::MINE,
            $this->theMeeting(cyrus: ';PARTSTAT=NEEDS-ACTION', summary: 'Moved indoors'),
            ['If-Schedule-Tag-Match' => $held],
        )->status());

        self::assertStringNotContainsString('PARTSTAT', $this->storedAt(self::MINE));
    }

    /**
     * §9.3 carries no sentence keeping the property out of a `DAV:allprop`
     * request, and it does not need one: RFC 4918 §14.2 has that request
     * return "all names and values of dead properties and the live properties
     * **defined by this document**", which a property of another memo is
     * not.
     */
    public function testTheTagIsNoPartOfWhatAllpropReturns(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $answer = (string) $this->ask(
            'PROPFIND',
            self::MINE,
            '<D:propfind xmlns:D="DAV:"><D:allprop/></D:propfind>',
            ['Depth' => '0'],
        )->body();

        self::assertStringContainsString('getetag', $answer);
        self::assertStringNotContainsString('schedule-tag', $answer);
    }

    /**
     * And a `PROPPATCH` about something else is left where it was: §9.3
     * protects one name, not every name a scheduling object resource carries.
     */
    public function testAnotherPropertyIsNotRefusedInItsName(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $answer = (string) $this->ask(
            'PROPPATCH',
            self::MINE,
            '<D:propertyupdate xmlns:D="DAV:"><D:set><D:prop>'
            . '<D:displayname>Review</D:displayname></D:prop></D:set></D:propertyupdate>',
        )->body();

        self::assertStringNotContainsString('cannot-modify-protected-property', $answer);
    }

    /**
     * A resource of overridden instances and no master at all still has a
     * tag: RFC 4791 §4.1 forbids only that a calendar object resource "contain
     * more than one **type** of calendar component", so several of one type are
     * what a recurrence set is made of — and nothing makes one of them the
     * series.
     */
    public function testAResourceThatIsAllInstancesAndNoSeriesHasOneToo(): void
    {
        $this->given();
        $this->store(self::MINE, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nDTSTART:20261102T100000Z\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n");

        $was = $this->tagOf(self::MINE);

        self::assertSame(1, preg_match('/^"[^"]+"$/', $was));
    }

    /**
     * **Named because it is reached from a foreign class otherwise**: Xdebug
     * measures no branch of a listener reached only through a first-class
     * callable, so the seam is asked directly as well — and this is the one
     * case a request cannot put it in, {@see \DavServices\Dav\Method\Transfer}
     * refusing a transfer that names no destination before it ever answers.
     */
    public function testATransferThatNamesNoDestinationIsGivenNoTag(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $event = ($this->server ?? self::fail('No server.'))->events()->emit(new AfterMethod(
            new Request('COPY', '/' . self::MINE),
            new Response(200),
        ));

        self::assertFalse($event->response()->headers()->has(Scheduling::TAG_FIELD));
    }

    /**
     * **The object's own properties are counted too**, §3.2.10 masking
     * nothing but the status information of attendees: a `PRODID` is nobody's
     * participation status, and a client that writes one has changed the
     * resource "directly via an HTTP request".
     */
    public function testTheObjectsOwnPropertiesAreCountedToo(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $was = $this->tagOf(self::MINE);

        $this->store(self::MINE, str_replace('//dav.services//test//EN', '//another//EN', $this->theMeeting()));

        self::assertNotSame($was, $this->tagOf(self::MINE));
    }

    /**
     * **An instance the series cannot produce is counted whole**, because
     * there is nothing to measure it against: RFC 5545 §3.8.4.4 has
     * "The value type of this property MUST be the same as the 'DTSTART'
     * property contained within the recurring component", and a
     * `RECURRENCE-ID` of another type names no instance of this series. So
     * the component stands on its own and everything in it is consequential.
     */
    public function testAnInstanceTheSeriesCannotProduceIsCountedWhole(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theDaysAndOneOddInstance('Odd one out'));

        $was = $this->tagOf(self::MINE);

        $this->store(self::MINE, $this->theDaysAndOneOddInstance('Something else'));

        self::assertNotSame($was, $this->tagOf(self::MINE));
    }

    /**
     * **What an earlier component carried is stored with the rest**, which is
     * the one thing a merge that reported only its last component would lose.
     * The series is answered on the master and on one instance; the client
     * sends the instance's answer back unchanged and knows nothing of the
     * master's.
     */
    public function testWhatAnEarlierComponentCarriedIsStoredToo(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theAnsweredSeries('ACCEPTED'));

        $held = $this->tagOf(self::MINE);

        self::assertSame(204, $this->ask(
            'PUT',
            self::MINE,
            $this->theAnsweredSeries(''),
            ['If-Schedule-Tag-Match' => $held],
        )->status());

        self::assertStringContainsString(
            "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE;PARTSTAT=ACCEPTED',
            $this->storedAt(self::MINE),
        );
    }

    /**
     * **Her own answer is not carried away by the merge**, §3.2.10.1 taking
     * "any 'ATTENDEE' property changes for all 'Attendees' **other than the
     * owner**" and her own being the one thing the request is for. She held
     * the tag from before Cyrus answered; his answer did not move it, so her
     * own write goes through — and it must be her answer that is stored and
     * his that is kept.
     */
    public function testHerOwnAnswerIsNotCarriedAwayByTheMerge(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $hers = $this->theOnePathIn('calendars/dorothy/work');
        $held = $this->tagOf($hers);

        $this->accepts('cyrus');

        self::assertSame(204, $this->ask(
            'PUT',
            $hers,
            $this->theMeeting(dorothy: ';PARTSTAT=DECLINED'),
            ['If-Schedule-Tag-Match' => $held],
        )->status());

        $stored = $this->storedAt($hers);

        self::assertStringContainsString('PARTSTAT=DECLINED:mailto:dorothy@example.com', $stored);
        self::assertStringContainsString('PARTSTAT=ACCEPTED', $stored);
    }

    /**
     * **And a guarded write with nothing to merge leaves the bytes alone.**
     * An attendee carrying `SCHEDULE-AGENT=CLIENT` is one this server sends
     * nothing to (§7.1), so no `SCHEDULE-STATUS` is written back and the
     * merge is the only thing left that could rewrite the body. The folded line
     * is what would show: this server folds at RFC 5545 §3.1's 75 octets and
     * a client may hand it a longer one whole.
     */
    public function testAGuardedWriteWithNothingToMergeLeavesTheBytesAlone(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theClientsOwnMeeting());

        self::assertSame(204, $this->ask('PUT', self::MINE, $this->theClientsOwnMeeting(), [
            'If-Schedule-Tag-Match' => $this->tagOf(self::MINE),
        ])->status());

        self::assertSame($this->theClientsOwnMeeting(), $this->rawAt(self::MINE));
    }

    /**
     * §3.2.10 owes the field to "any **successful** GET or PUT request", and
     * RFC 9110 §15.3 is what that class is. A refused request is answered
     * with the status and nothing else.
     */
    public function testARefusedRequestIsGivenNoTag(): void
    {
        $this->given();
        $this->ask('PUT', self::MINE, $this->theMeeting());

        $refused = $this->ask('PUT', self::MINE, $this->theMeeting(summary: 'Moved indoors'), [
            'If-Schedule-Tag-Match' => '"not this one"',
        ]);

        self::assertSame(412, $refused->status());
        self::assertFalse($refused->headers()->has(Scheduling::TAG_FIELD));
    }

    /**
     * **The order the attendees stand in decides nothing about the mask.**
     * Her own copy names her first and Cyrus after her, and RFC 5545 §3.5
     * allows it — "This memo imposes no ordering of properties within an
     * iCalendar object." A mask that stopped at the owner would leave his
     * answer standing in the value for that arrangement alone, and
     * §3.2.10's second attendee rule would hold for one spelling of a list
     * and not for the other.
     */
    public function testTheOrderTheAttendeesStandInDecidesNothing(): void
    {
        $this->given();
        $this->store(self::HERS, $this->herCopyLedByHerself(';PARTSTAT=NEEDS-ACTION'));

        $was = $this->tagOf(self::HERS);

        $this->store(self::HERS, $this->herCopyLedByHerself(';PARTSTAT=ACCEPTED'));

        self::assertSame($was, $this->tagOf(self::HERS));
    }

    /**
     * **Nor what the merge carries out of them.** The same list the other way
     * about: §3.2.10.1 takes the changes "for all 'Attendees' other than the
     * owner of the scheduling object resource", and all of them is not all of
     * them standing after her. Her client sends back a body that knows
     * nothing of Cyrus's answer, and the answer is in the store afterwards.
     */
    public function testNorWhatTheMergeCarriesOutOfThem(): void
    {
        $this->given();
        $this->store(self::HERS, $this->herCopyLedByHerself(';PARTSTAT=ACCEPTED'));

        $held = $this->tagOf(self::HERS);

        self::assertSame(204, $this->ask(
            'PUT',
            self::HERS,
            $this->herCopyLedByHerself(),
            ['If-Schedule-Tag-Match' => $held],
        )->status());

        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=ACCEPTED:mailto:cyrus@example.com',
            $this->storedAt(self::HERS),
        );
    }

    /**
     * **And a delivery status is carried even where the answer beside it
     * agrees.** §4.2 writes the two in one breath, so the merge reads both:
     * a client that sends back the participation status it was given and
     * drops the `SCHEDULE-STATUS` beside it would otherwise be left claiming
     * nothing about a delivery the server made.
     */
    public function testADeliveryStatusIsCarriedEvenWhereTheAnswerAgrees(): void
    {
        $this->given();
        $this->store(self::HERS, $this->theMeeting(cyrus: ';PARTSTAT=ACCEPTED;SCHEDULE-STATUS=2.0'));

        $held = $this->tagOf(self::HERS);

        self::assertSame(204, $this->ask(
            'PUT',
            self::HERS,
            $this->theMeeting(cyrus: ';PARTSTAT=ACCEPTED'),
            ['If-Schedule-Tag-Match' => $held],
        )->status());

        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-STATUS=2.0:mailto:cyrus@example.com',
            $this->storedAt(self::HERS),
        );
    }

    /**
     * **An instance carried over whole does not stop the next from being
     * merged.** The client knows of the overridden instance and not of the
     * series it belongs to, so the stored master is carried over entire —
     * and the instance beside it still has Cyrus's answer taken off the
     * stored copy. The master says he accepted and the instance that he
     * declined, which is what tells the two apart in the store.
     */
    public function testAnInstanceCarriedWholeDoesNotStopTheNextBeingMerged(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theAnsweredSeries('ACCEPTED'));

        $held = $this->tagOf(self::MINE);

        self::assertSame(204, $this->ask(
            'PUT',
            self::MINE,
            $this->theOddInstanceAlone(),
            ['If-Schedule-Tag-Match' => $held],
        )->status());

        // The delivery status beside it is the fresh invitation's, §3.2.1.1
        // having one go out for a resource the attendees have to see again;
        // the `PARTSTAT` is the merge's, and the master's `ACCEPTED` is what
        // tells it from the instance's.
        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=DECLINED;SCHEDULE-STATUS=1.2:mailto:cyrus@example.com',
            $this->storedAt(self::MINE),
        );
    }

    /**
     * **And an instance left out of the reckoning does not take the next one
     * with it.** The series carries two overridden instances: the first says
     * nothing the series does not once the mask is on it, the second moves
     * the meeting indoors. Dropping the first is what §4.2's parenthesis
     * asks for; dropping the rest with it would hide a change the second
     * rule of both lists calls consequential.
     *
     * The first assertion is what proves the first instance really is left
     * out — the same object without it has the same value — and the second
     * that the one behind it is still counted.
     */
    public function testAnInstanceLeftOutDoesNotTakeTheNextWithIt(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theSeriesAndItsInstances('Review'));

        $both = $this->tagOf(self::MINE);

        $this->store(self::MINE, $this->theSeriesAndItsInstances('Review', theFirst: false));

        self::assertSame($both, $this->tagOf(self::MINE));

        $this->store(self::MINE, $this->theSeriesAndItsInstances('Moved indoors'));

        self::assertNotSame($both, $this->tagOf(self::MINE));
    }

    /**
     * **A success this server never writes is still a success.** §3.2.10 owes
     * the field to "any successful GET or PUT request", and that is a class
     * rather than a list: RFC 9110 §15.3 makes 2xx the class in which "the
     * client's request was successfully received, understood, and accepted",
     * and §15 has a client "MUST understand the class of any status code, as
     * indicated by the first digit, and treat an unrecognized status code as
     * being equivalent to the x00 status code of that class". So the last of
     * the class carries the field and the first outside it does not.
     */
    public function testASuccessThisServerNeverWritesIsStillOne(): void
    {
        $this->given();
        $this->store(self::MINE, $this->theMeeting());

        $events = ($this->server ?? self::fail('No server.'))->events();

        self::assertSame($this->tagOf(self::MINE), $events->emit(new AfterMethod(
            new Request('GET', '/' . self::MINE),
            new Response(299),
        ))->response()->headers()->first(Scheduling::TAG_FIELD));

        self::assertFalse($events->emit(new AfterMethod(
            new Request('GET', '/' . self::MINE),
            new Response(300),
        ))->response()->headers()->has(Scheduling::TAG_FIELD));
    }

    /**
     * The `Schedule-Tag` of what is at that path.
     */
    private function tagOf(string $path): string
    {
        return $this->ask('GET', $path)->headers()->first(Scheduling::TAG_FIELD)
            ?? self::fail('No Schedule-Tag at ' . $path);
    }

    /**
     * And its entity tag, for the rows that are about the two parting ways.
     */
    private function entityTagOf(string $path): string
    {
        return $this->ask('GET', $path)->headers()->first('ETag')
            ?? self::fail('No ETag at ' . $path);
    }

    /**
     * That calendar user accepting their invitation, through their own copy.
     */
    private function accepts(string $who): Response
    {
        $accepted = ';PARTSTAT=ACCEPTED';

        return $this->ask(
            'PUT',
            $this->theOnePathIn('calendars/' . $who . '/work'),
            $who === 'cyrus' ? $this->theMeeting(cyrus: $accepted) : $this->theMeeting(dorothy: $accepted),
        );
    }

    /**
     * The path of the one resource in that collection.
     */
    private function theOnePathIn(string $path): string
    {
        $names = $this->namesIn($path);

        self::assertCount(1, $names);

        return Path::join($path, $names[0] ?? self::fail('Nothing in ' . $path));
    }

    /**
     * The `PROPFIND` answer for that one property.
     */
    private function propertyOf(string $path): string
    {
        return (string) $this->ask(
            'PROPFIND',
            $path,
            '<D:propfind xmlns:D="DAV:" xmlns:C="' . self::NS . '">'
            . '<D:prop><C:schedule-tag/></D:prop></D:propfind>',
            ['Depth' => '0'],
        )->body();
    }

    /**
     * The request, and the answer whole.
     *
     * @param array<string, string> $headers
     */
    private function ask(string $method, string $path, ?string $body = null, array $headers = []): Response
    {
        return ($this->server ?? self::fail('No server.'))->handle(new Request(
            $method,
            '/' . $path,
            new Headers($headers),
            $body === null ? null : new Body($body),
        ));
    }

    /**
     * The meeting Bernard organises, with Cyrus and Dorothy invited — the
     * three calendar users §3.2.10's own example needs, where "Attendee" "A"
     * replies and "Attendee" "B" is told about it.
     *
     * Each attendee's parameters are the caller's to set, so that one answer
     * can be written where another is left alone.
     */
    private function theMeeting(
        string $cyrus = '',
        string $dorothy = '',
        string $summary = 'Review',
        string $organizer = '',
    ): string {
        return $this->anEvent(
            'SUMMARY:' . $summary . "\r\n"
            . 'ORGANIZER' . $organizer . ":mailto:bernard@example.com\r\n"
            . 'ATTENDEE' . $cyrus . ":mailto:cyrus@example.com\r\n"
            . 'ATTENDEE' . $dorothy . ':mailto:dorothy@example.com',
        );
    }

    /**
     * The same meeting with `SCHEDULE-AGENT=CLIENT` on the `ORGANIZER`, so
     * that nothing is sent and nothing is written back — and one content
     * line of 128 octets, longer than this server would write it.
     */
    private function theClientsOwnMeeting(): string
    {
        return $this->anEvent(
            'SUMMARY:' . str_repeat('a', 120) . "\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE;SCHEDULE-AGENT=CLIENT:mailto:cyrus@example.com',
        );
    }

    /**
     * A series held on whole days with one overridden instance named by a
     * date-time — a value type the master's `DTSTART` has not, so the series
     * says nothing about that instance.
     */
    private function theDaysAndOneOddInstance(string $summary): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART;VALUE=DATE:20261101\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nDTSTART:20261102T100000Z\r\n"
            . 'SUMMARY:' . $summary . "\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * The daily series with Cyrus answering twice: on the series, with the
     * status the caller names, and on one instance always.
     */
    private function theAnsweredSeries(string $onTheSeries): string
    {
        $answer = $onTheSeries === '' ? '' : ';PARTSTAT=' . $onTheSeries;

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . 'ATTENDEE' . $answer . ":mailto:cyrus@example.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nDTSTART:20261102T110000Z\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=DECLINED:mailto:cyrus@example.com\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * The same meeting held daily, with Cyrus alone invited — and, where a
     * moment is named, his answer to that one instance on a component of its
     * own.
     */
    private function theSeries(string $answeredOn = ''): string
    {
        $master = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\n";

        if ($answeredOn === '') {
            return $master . "END:VCALENDAR\r\n";
        }

        return $master
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . 'RECURRENCE-ID:' . $answeredOn . "\r\n"
            . 'DTSTART:' . $answeredOn . "\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=DECLINED:mailto:cyrus@example.com\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * Her own copy of that meeting with herself named first, and Cyrus after
     * her — the arrangement RFC 5545 §3.5 leaves open and the one in which
     * anything that stopped at the owner would stop before him.
     */
    private function herCopyLedByHerself(string $cyrus = ''): string
    {
        return $this->anEvent(
            "SUMMARY:Review\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=ACCEPTED:mailto:dorothy@example.com\r\n"
            . 'ATTENDEE' . $cyrus . ':mailto:cyrus@example.com',
        );
    }

    /**
     * The overridden instance of {@see self::theAnsweredSeries()} with no
     * master beside it — what a client sends back that knows of the instance
     * and not of the series.
     */
    private function theOddInstanceAlone(): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nDTSTART:20261102T110000Z\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * The same series with two overridden instances behind it: the first
     * exactly what the series says about that moment, down to the order the
     * properties stand in, so that only the masked `PARTSTAT` differs; the
     * second carrying a `SUMMARY` the series has not.
     *
     * @param bool $theFirst Whether the instance that says nothing of its own
     *                       is there at all
     */
    private function theSeriesAndItsInstances(string $summary, bool $theFirst = true): string
    {
        $silent = "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "DTSTART:20261102T100000Z\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE;PARTSTAT=DECLINED:mailto:cyrus@example.com\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nEND:VEVENT\r\n";

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "RRULE:FREQ=DAILY;COUNT=3\r\nORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\nEND:VEVENT\r\n"
            . ($theFirst ? $silent : '')
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "DTSTART:20261103T100000Z\r\nSUMMARY:" . $summary . "\r\n"
            . "ORGANIZER:mailto:bernard@example.com\r\n"
            . "ATTENDEE:mailto:cyrus@example.com\r\n"
            . "RECURRENCE-ID:20261103T100000Z\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
    }

    /**
     * One event carrying those properties.
     */
    private function anEvent(string $properties, string $uid = '1'): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:" . $uid . "\r\nDTSTAMP:20261101T090000Z\r\n"
            . "DTSTART:20261101T100000Z\r\n"
            . $properties . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * Puts something straight into the store behind a collection, past every
     * seam — so that what a tag is worked out from is the test's choice and
     * not a delivery's.
     */
    private function store(string $path, string $content): void
    {
        [$parent, $name] = Path::split($path);
        $collection = $this->collection($parent);

        if (!$collection->hasChild($name)) {
            $collection->createFile($name, $content);

            return;
        }

        $node = $collection->child($name);

        self::assertInstanceOf(IFile::class, $node);
        $node->put($content);
    }

    /**
     * The store behind the collection at that path.
     */
    private function collection(string $path): MemoryCollection
    {
        return $this->stores[$path] ?? self::fail('No such collection: ' . $path);
    }

    /**
     * What is stored at that path, with RFC 5545 §3.1's folding undone so
     * that a parameter can be looked for whole.
     */
    private function storedAt(string $path): string
    {
        return str_replace("\r\n ", '', $this->rawAt($path));
    }

    /**
     * And what is stored there byte for byte, folding and all, for the rows
     * that are about a body being left exactly as it came.
     */
    private function rawAt(string $path): string
    {
        $node = ($this->tree ?? self::fail('No tree.'))->node($path);

        self::assertInstanceOf(IFile::class, $node);

        $content = $node->get();

        return is_string($content)
            ? $content
            : self::fail('The double keeps its content as a string.');
    }

    /**
     * The names of what is in that collection.
     *
     * @return list<string>
     */
    private function namesIn(string $path): array
    {
        $collection = ($this->tree ?? self::fail('No tree.'))->node($path);

        self::assertInstanceOf(ICollection::class, $collection);

        $names = [];

        foreach ($collection->children() as $child) {
            $names[] = $child->name();
        }

        return $names;
    }

    /**
     * A server holding three calendar users, each with a calendar and the two
     * scheduling collections, and every method these sections speak of.
     */
    private function given(): void
    {
        $users = new MemoryCalendarUserBackend(self::ADDRESSES);
        $events = new EventEmitter();

        $events->on(PropertiesRequested::class, (new LiveProperties())(...));
        $events->on(PropertiesRequested::class, static function (PropertiesRequested $event) use ($users): void {
            self::answer($event, $users);
        });

        $this->stores = [
            'calendars/bernard/work' => new MemoryCollection('work'),
            'calendars/bernard/inbox' => new MemoryCollection('inbox'),
            'calendars/bernard/files' => new MemoryCollection('files'),
            'calendars/cyrus/work' => new MemoryCollection('work'),
            'calendars/cyrus/inbox' => new MemoryCollection('inbox'),
            'calendars/dorothy/work' => new MemoryCollection('work'),
            'calendars/dorothy/inbox' => new MemoryCollection('inbox'),
        ];

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))
                    ->add((new MemoryCollection('bernard'))
                        ->add(Calendar::of($this->collection('calendars/bernard/work')))
                        ->add(Inbox::of($this->collection('calendars/bernard/inbox')))
                        ->add(Outbox::of(new MemoryCollection('outbox')))
                        ->add($this->collection('calendars/bernard/files')))
                    ->add((new MemoryCollection('cyrus'))
                        ->add(Calendar::of($this->collection('calendars/cyrus/work')))
                        ->add(Inbox::of($this->collection('calendars/cyrus/inbox')))
                        ->add(Outbox::of(new MemoryCollection('outbox'))))
                    ->add((new MemoryCollection('dorothy'))
                        ->add(Calendar::of($this->collection('calendars/dorothy/work')))
                        ->add(Inbox::of($this->collection('calendars/dorothy/inbox')))
                        ->add(Outbox::of(new MemoryCollection('outbox')))))
                ->add((new MemoryCollection('principals'))
                    ->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))
                    ->add(new Principal(new PrincipalInfo('cyrus', 'Cyrus')))
                    ->add(new Principal(new PrincipalInfo('dorothy', 'Dorothy')))),
        );

        $server = new Server($tree, $events, new Writer(['DAV:' => 'd', self::NS => 'C']));
        $get = new Get($server);

        $server->onMethod('GET', $get(...));
        $server->onMethod('HEAD', $get(...));
        $server->onMethod('PUT', (new Put($server))(...));
        $server->onMethod('DELETE', (new Delete($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('PROPFIND', (new PropFind($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));

        (new Scheduling($server, $users))->register();

        $this->tree = $tree;
        $this->server = $server;
    }

    /**
     * The three properties this plugin reads, answered the way a deployment
     * answers them.
     */
    private static function answer(PropertiesRequested $event, ICalendarUserBackend $users): void
    {
        $node = $event->node();
        $result = $event->result();

        if ($node instanceof Principal) {
            if ($result->wants(self::HOME_SET)) {
                $result->set(self::HOME_SET, self::naming(self::HOME_SET, ['/calendars/' . $node->name() . '/']));
            }

            if ($result->wants(self::ADDRESS_SET)) {
                $result->set(
                    self::ADDRESS_SET,
                    self::naming(self::ADDRESS_SET, $users->addressesOf($node->name())),
                );
            }

            return;
        }

        $segments = Path::segments($result->path());

        if (!$result->wants(self::OWNER) || count($segments) < 3) {
            return;
        }

        $result->set(self::OWNER, self::naming(self::OWNER, ['/principals/' . $segments[1] . '/']));
    }

    /**
     * A property holding those hrefs.
     *
     * @param list<string> $hrefs
     */
    private static function naming(string $property, array $hrefs): Element
    {
        $element = new Element($property);

        foreach ($hrefs as $href) {
            $child = new Element('{DAV:}href');

            $child->appendText($href);
            $element->append($child);
        }

        return $element;
    }
}
