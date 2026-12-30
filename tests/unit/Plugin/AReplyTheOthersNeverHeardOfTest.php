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
use DavServices\CalDav\Schedule\Whereabouts;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\Method\Put;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Request;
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
 * Test list for §4.2's last SHOULD — the reply the other attendees never heard
 * of (RFC 6638 §4.2 with RFC 5546 §3.2.2.2). R-CAL-45, R-CAL-32.
 *
 * > The server SHOULD send scheduling messages to all the other "Attendees"
 * > indicating the change in participation status of the "Attendee" replying,
 * > subject to the recurrence requirements of Section 3.2.6.
 *
 * **Measured on `98924f1` before any of this was written**, three attendees on
 * one event and each reply tried on its own:
 *
 * | Was geschah | Bernard (Veranstalter) | Dorothy (die andere) | Cyrus (antwortet) |
 * |---|---|---|---|
 * | Cyrus nimmt an | `REPLY` + `PARTSTAT=ACCEPTED` | **nichts** | nichts |
 * | Cyrus lehnt ab | `REPLY` + `PARTSTAT=DECLINED` | **nichts** | nichts |
 * | Cyrus meldet Vorbehalt | `REPLY` | **nichts** | nichts |
 * | *Kontrolle*: Veranstalter ändert den Betreff | — | `REQUEST` | `REQUEST` |
 * | *Kontrolle*: Veranstalter setzt den fremden `PARTSTAT` | — | `403` | `403` |
 *
 * §4.2's two MUSTs were kept throughout — the organizer's own copy came out of
 * it carrying `ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-STATUS=2.0` for Cyrus — and
 * the controls say the sending machinery works: the same change made by the
 * organizer's own hand reaches everybody. **The two controls together are why
 * this matters.** The organizer cannot write that answer by hand at all, §3.2.1
 * answering such a `PUT` with `403`, so the server's own processing is the only
 * road this information has, and without it Dorothy sits in a meeting she
 * believes nobody has answered for.
 *
 * **The message is a `REQUEST` and its `SEQUENCE` does not move.** §4.2 says
 * "scheduling messages" and names no method; RFC 5546 §3.2.2.2 names it, and in
 * the same breath says what it may be used for: "The 'Organizer' of an event
 * may also send unsolicited 'REQUEST' methods. The unsolicited 'REQUEST'
 * methods may be used to update the details of the event without rescheduling
 * it, to update the 'PARTSTAT' parameter of 'Attendees', or to reconfirm the
 * event." A rescheduling it is not — "An update to an existing event does not
 * involve changes to the time or recurrence intervals" — and §3.2.2.7 says of
 * its own unsolicited `REQUEST` that "The 'SEQUENCE' property for the event is
 * not changed from its previous value."
 *
 * 📌 **Rejected is the reading that tells the attendee who replied.** §4.2 says
 * "all the other 'Attendees'", and RFC 5546 §3.2.3's table says who that
 * excludes: `ATTENDEE | 1 | MUST be the address of the Attendee replying.`
 * Their own copy is where the answer came from, and a `REQUEST` back would tell
 * them what they have just said.
 *
 * 📌 **Rejected is the reading that asks §6.2.2's privilege for this.** That
 * section grants what a *user* needs "in order to be allowed to create, modify,
 * or delete scheduling object resources in a way that will trigger the CalDAV
 * server to deliver scheduling messages to 'Attendees'" — and here no user
 * creates, modifies or deletes the organizer's resource. The attendee's own
 * write passed §6.2.3's `CALDAV:schedule-send-reply` already, and the organizer
 * asked for nothing. Asking it would also let a refusal throw in the middle of
 * §4.2, which is to say break two MUSTs for the sake of a SHOULD.
 *
 * 📌 **Rejected is the reading that sends on every applied reply.** The
 * sentence says "indicating **the change** in participation status", so a reply
 * that repeats an answer the resource already carries indicates nothing and
 * goes nowhere. §4.2's own MUSTs still run on it — a `SCHEDULE-STATUS` may well
 * change where a `PARTSTAT` does not.
 *
 * 📌 **Rejected is the reading that lets a refusal out of the sending.** The
 * others are told before the organizer's copy is stored, because §7.3 has that
 * copy record what each of them was sent; a store of theirs that refuses — a
 * listing of their calendar home, say — would therefore take §4.2's two MUSTs
 * back with it and leave the organizer looking at the answer the reply
 * superseded. §3.2.9's `5.1` is what such an attempt is worth, and it is worth
 * no more than that attendee's own parameter.
 */
#[CoversClass(Scheduling::class)]
#[CoversClass(Whereabouts::class)]
#[CoversClass(LocalTransport::class)]
#[CoversClass(DeliveryStatus::class)]
final class AReplyTheOthersNeverHeardOfTest extends TestCase
{
    private const NS = 'urn:ietf:params:xml:ns:caldav';

    private const HOME_SET = '{' . self::NS . '}calendar-home-set';

    private const ADDRESS_SET = '{' . self::NS . '}calendar-user-address-set';

    private const OWNER = '{DAV:}owner';

    private const HREF = '{DAV:}href';

    private const ORGANISED = 'ORGANIZER:mailto:bernard@example.com';

    private const CYRUS = 'mailto:cyrus@example.com';

    private const DOROTHY = 'mailto:dorothy@example.com';

    /** Where Cyrus keeps his own copy, and so what his `PUT` targets. */
    private const THEIRS = 'calendars/cyrus/work/event.ics';

    /** Where Bernard keeps his. */
    private const HIS = 'calendars/bernard/work';

    /** @var array<string, list<string>> */
    private const ADDRESSES = [
        'bernard' => ['mailto:bernard@example.com'],
        'cyrus' => [self::CYRUS],
        'dorothy' => [self::DOROTHY],
    ];

    private ?Tree $tree = null;

    private ?Server $server = null;

    /** @var array<string, MemoryCollection> */
    private array $stores = [];

    /**
     * The two parameters §7.1 has this server deliver nothing for.
     *
     * @return iterable<string, array{string}>
     */
    public static function agentsThisServerDoesNotDeliverFor(): iterable
    {
        yield 'CLIENT' => ['CLIENT'];

        yield 'NONE' => ['NONE'];
    }

    /**
     * **The other attendee is told what the answer was.** §4.2's last sentence,
     * and the message says which participation status changed.
     */
    public function testTheOtherAttendeeIsToldOfTheAnswer(): void
    {
        $this->given();

        self::assertSame(204, $this->answering('ACCEPTED'));

        $told = $this->theOneResourceIn('calendars/dorothy/inbox');

        self::assertStringContainsString("METHOD:REQUEST\r\n", $told);
        self::assertStringContainsString('ATTENDEE;PARTSTAT=ACCEPTED', $told);
        self::assertStringContainsString(self::CYRUS, $told);
    }

    /**
     * **And the attendee who replied is told nothing**, §4.2 saying "all the
     * other 'Attendees'".
     */
    public function testTheAttendeeReplyingIsNotTold(): void
    {
        $this->given();
        $this->answering('ACCEPTED');

        self::assertSame([], $this->namesIn('calendars/cyrus/inbox'));
    }

    /**
     * **The organizer keeps the reply and nothing else.** §4 puts the notice in
     * their Inbox; they are not one of the other attendees, and their own copy
     * is where §4.2 wrote the answer.
     */
    public function testTheOrganizerKeepsOnlyTheReply(): void
    {
        $this->given();
        $this->answering('ACCEPTED');

        self::assertStringContainsString(
            "METHOD:REPLY\r\n",
            $this->theOneResourceIn('calendars/bernard/inbox'),
        );
    }

    /**
     * **The `SEQUENCE` does not move**, RFC 5546 §3.2.2.7: "The 'SEQUENCE'
     * property for the event is not changed from its previous value."
     */
    public function testTheSequenceOfTheMessageIsTheOneTheResourceCarried(): void
    {
        $this->given();
        $this->answering('ACCEPTED');

        self::assertStringContainsString(
            "SEQUENCE:2\r\n",
            $this->theOneResourceIn('calendars/dorothy/inbox'),
        );
        self::assertStringContainsString(
            "SEQUENCE:2\r\n",
            $this->theStoredObject(self::HIS . '/event.ics'),
        );
    }

    /**
     * **What was sent is recorded on the resource**, §7.3 asking for
     * `SCHEDULE-STATUS` "on any 'ATTENDEE' properties corresponding to calendar
     * users who were sent a scheduling message" — Dorothy was sent one.
     */
    public function testWhatTheOtherWasSentIsRecordedOnTheOrganizersCopy(): void
    {
        $this->given();
        $this->answering('ACCEPTED');

        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=NEEDS-ACTION;SCHEDULE-STATUS=1.2:' . self::DOROTHY,
            self::unfolded($this->theStoredObject(self::HIS . '/event.ics')),
        );
    }

    /**
     * **A calendar user this server cannot reach gets §3.2.9's `3.7`**, and the
     * reply itself is still processed: §4.2's MUSTs do not depend on a SHOULD
     * reaching anybody.
     */
    public function testAnUnreachableOtherAttendeeLeavesTheReplyItselfAlone(): void
    {
        $this->given(
            $this->anEvent(
                'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS,
                'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:nobody@example.com',
            ),
            $this->anEvent(
                'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS,
                'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:nobody@example.com',
            ),
        );

        self::assertSame(204, $this->answering(
            'ACCEPTED',
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:nobody@example.com',
        ));

        $stored = self::unfolded($this->theStoredObject(self::HIS . '/event.ics'));

        self::assertStringContainsString('SCHEDULE-STATUS=3.7:mailto:nobody@example.com', $stored);
        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-STATUS=2.0:' . self::CYRUS,
            $stored,
        );
    }

    /**
     * **An organizer who attends their own event is told nothing either.**
     * §4.2 puts the reply itself in their Inbox and has the server write their
     * copy; a `REQUEST` of their own making on top of that would tell them what
     * they have just been told, and this server leaves its own addresses out
     * wherever it sends.
     */
    public function testAnOrganizerWhoAttendsAsWellIsNotTold(): void
    {
        $theirs = 'ATTENDEE;PARTSTAT=ACCEPTED:mailto:bernard@example.com';
        $body = $this->anEvent(
            $theirs,
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS,
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::DOROTHY,
        );

        $this->given($body, $body);

        self::assertSame(204, $this->answering(
            'ACCEPTED',
            $theirs,
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::DOROTHY,
        ));

        self::assertStringContainsString(
            "METHOD:REPLY\r\n",
            $this->theOneResourceIn('calendars/bernard/inbox'),
        );
        self::assertCount(1, $this->namesIn('calendars/dorothy/inbox'));
    }

    /**
     * **A store that refuses the other attendee costs the organizer nothing.**
     * §4.2 has two MUSTs and one SHOULD, and the MUSTs are not conditional on
     * the SHOULD getting through: the answer is written, and §3.2.9's `5.1` —
     * "the server could not complete delivery of the message" — is what the
     * attempt is worth.
     */
    public function testAStoreThatRefusesTheOtherAttendeeLeavesTheAnswerWritten(): void
    {
        $this->given();
        $this->theCollection('calendars/dorothy')->refuseListing();

        self::assertSame(204, $this->answering('ACCEPTED'));

        $stored = self::unfolded($this->theStoredObject(self::HIS . '/event.ics'));

        self::assertStringContainsString(
            'ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-STATUS=2.0:' . self::CYRUS,
            $stored,
        );
        self::assertStringContainsString('SCHEDULE-STATUS=5.1:' . self::DOROTHY, $stored);
    }

    /**
     * **An attendee this server does not deliver for is told nothing**, §7.1
     * leaving `CLIENT` and `NONE` to the client that set them.
     *
     * @param string $agent The parameter on Dorothy's property
     */
    #[DataProvider('agentsThisServerDoesNotDeliverFor')]
    public function testAnAttendeeThisServerDoesNotDeliverForIsNotTold(string $agent): void
    {
        $body = $this->anEvent(
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS,
            'ATTENDEE;SCHEDULE-AGENT=' . $agent . ';PARTSTAT=NEEDS-ACTION:' . self::DOROTHY,
        );

        $this->given($body, $body);

        self::assertSame(204, $this->answering(
            'ACCEPTED',
            'ATTENDEE;SCHEDULE-AGENT=' . $agent . ';PARTSTAT=NEEDS-ACTION:' . self::DOROTHY,
        ));

        self::assertSame([], $this->namesIn('calendars/dorothy/inbox'));
    }

    /**
     * **A reply that reached no copy of the organizer's tells nobody.** §4.2's
     * first paragraph has the server "ignore the scheduling message", and there
     * is no change in participation status to indicate.
     */
    public function testAReplyThatReachedNoCopyTellsNobody(): void
    {
        $this->given('');

        self::assertSame(204, $this->answering('ACCEPTED'));

        self::assertSame([], $this->namesIn('calendars/dorothy/inbox'));
        self::assertStringContainsString(
            "METHOD:REPLY\r\n",
            $this->theOneResourceIn('calendars/bernard/inbox'),
        );
    }

    /**
     * **An answer the resource already carries indicates no change**, and §4.2
     * asks for a message about "the change in participation status".
     */
    public function testAnAnswerTheResourceAlreadyCarriesTellsNobody(): void
    {
        $this->given($this->anEvent(
            'ATTENDEE;PARTSTAT=ACCEPTED;SCHEDULE-STATUS=2.0:' . self::CYRUS,
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::DOROTHY,
        ));

        self::assertSame(204, $this->answering('ACCEPTED'));

        self::assertSame([], $this->namesIn('calendars/dorothy/inbox'));
    }

    /**
     * **An attendee invited to one instance hears of that instance only**,
     * which is §3.2.6's first example and the clause §4.2 ends on.
     */
    public function testAnAttendeeOnOneInstanceHearsOfThatInstanceOnly(): void
    {
        $this->given($this->recurring(), $this->recurring());

        self::assertSame(204, $this->put($this->recurring('ACCEPTED')));

        $told = $this->theOneResourceIn('calendars/dorothy/inbox');

        self::assertStringContainsString("RECURRENCE-ID:20261102T100000Z\r\n", $told);
        self::assertStringNotContainsString('RRULE', $told);
    }

    /**
     * A series Cyrus is on throughout and Dorothy only for the second day.
     *
     * @param string $answer Cyrus's `PARTSTAT` on the overridden instance
     */
    private function recurring(string $answer = 'NEEDS-ACTION'): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "SEQUENCE:2\r\nRRULE:FREQ=DAILY;COUNT=3\r\n"
            . self::ORGANISED . "\r\n"
            . 'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS . "\r\n"
            . "END:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\n"
            . "RECURRENCE-ID:20261102T100000Z\r\nDTSTART:20261102T100000Z\r\n"
            . "SEQUENCE:2\r\n"
            . self::ORGANISED . "\r\n"
            . 'ATTENDEE;PARTSTAT=' . $answer . ':' . self::CYRUS . "\r\n"
            . 'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::DOROTHY . "\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * Cyrus writes his own copy with that answer on it.
     *
     * @param string $answer His `PARTSTAT`
     * @param string ...$rest The other properties his copy carries
     */
    private function answering(string $answer, string ...$rest): int
    {
        return $this->put($this->anEvent(
            'ATTENDEE;PARTSTAT=' . $answer . ':' . self::CYRUS,
            ...($rest === [] ? ['ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::DOROTHY] : $rest),
        ));
    }

    private function put(string $body): int
    {
        return ($this->server ?? self::fail('No server.'))
            ->handle(new Request('PUT', '/' . self::THEIRS, body: new Body($body)))
            ->status();
    }

    /**
     * One event, organised by Bernard, carrying those properties.
     */
    private function anEvent(string ...$properties): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//dav.services//test//EN\r\n"
            . "BEGIN:VEVENT\r\nUID:1\r\nDTSTAMP:20261101T090000Z\r\nDTSTART:20261101T100000Z\r\n"
            . "SEQUENCE:2\r\n" . self::lines(self::ORGANISED, ...$properties)
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private static function lines(string ...$properties): string
    {
        $written = '';

        foreach ($properties as $property) {
            $written .= $property . "\r\n";
        }

        return $written;
    }

    /**
     * Bernard organises, Cyrus and Dorothy attend; each keeps a calendar and an
     * Inbox.
     *
     * @param string|null $his Bernard's own copy, or an empty string for a
     *                         reply that reaches none
     * @param string|null $theirs Cyrus's copy as the invitation left it
     */
    private function given(?string $his = null, ?string $theirs = null): void
    {
        $users = new MemoryCalendarUserBackend(self::ADDRESSES);
        $events = new EventEmitter();

        $events->on(PropertiesRequested::class, static function (PropertiesRequested $event) use ($users): void {
            self::answer($event, $users);
        });

        $this->stores = [
            self::HIS => new MemoryCollection('work'),
            'calendars/bernard/inbox' => new MemoryCollection('inbox'),
            'calendars/cyrus/work' => new MemoryCollection('work'),
            'calendars/cyrus/inbox' => new MemoryCollection('inbox'),
            'calendars/dorothy' => new MemoryCollection('dorothy'),
            'calendars/dorothy/work' => new MemoryCollection('work'),
            'calendars/dorothy/inbox' => new MemoryCollection('inbox'),
        ];

        $invited = $this->anEvent(
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::CYRUS,
            'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::DOROTHY,
        );

        $this->stores['calendars/cyrus/work']->createFile('event.ics', $theirs ?? $invited);

        if (($his ?? $invited) !== '') {
            $this->stores[self::HIS]->createFile('event.ics', $his ?? $invited);
        }

        $tree = new Tree(
            (new MemoryCollection(''))
                ->add((new MemoryCollection('calendars'))
                    ->add((new MemoryCollection('bernard'))
                        ->add(Calendar::of($this->stores[self::HIS]))
                        ->add(Inbox::of($this->stores['calendars/bernard/inbox'])))
                    ->add((new MemoryCollection('cyrus'))
                        ->add(Calendar::of($this->stores['calendars/cyrus/work']))
                        ->add(Inbox::of($this->stores['calendars/cyrus/inbox'])))
                    ->add($this->stores['calendars/dorothy']
                        ->add(Calendar::of($this->stores['calendars/dorothy/work']))
                        ->add(Inbox::of($this->stores['calendars/dorothy/inbox']))))
                ->add((new MemoryCollection('principals'))
                    ->add(new Principal(new PrincipalInfo('bernard', 'Bernard')))
                    ->add(new Principal(new PrincipalInfo('cyrus', 'Cyrus')))
                    ->add(new Principal(new PrincipalInfo('dorothy', 'Dorothy')))),
        );

        $server = new Server($tree, $events, new Writer(['DAV:' => 'd', self::NS => 'C']));

        $server->onMethod('PUT', (new Put($server))(...));

        (new Scheduling($server, $users))->register();

        $this->tree = $tree;
        $this->server = $server;
    }

    /**
     * The three properties this plugin reads, answered the way a deployment
     * would.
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
                $result->set(self::ADDRESS_SET, self::naming(self::ADDRESS_SET, $users->addressesOf($node->name())));
            }

            return;
        }

        $segments = Path::segments($result->path());

        if (!$result->wants(self::OWNER) || count($segments) !== 3) {
            return;
        }

        $result->set(self::OWNER, self::naming(self::OWNER, ['/principals/' . $segments[1] . '/']));
    }

    /**
     * @param list<string> $hrefs
     */
    private static function naming(string $property, array $hrefs): Element
    {
        $element = new Element($property);

        foreach ($hrefs as $href) {
            $child = new Element(self::HREF);

            $child->appendText($href);
            $element->append($child);
        }

        return $element;
    }

    /**
     * The store behind that path, to be told what to refuse.
     */
    private function theCollection(string $path): MemoryCollection
    {
        return $this->stores[$path] ?? self::fail('No such collection: ' . $path);
    }

    /**
     * The content of the resource at that path.
     */
    private function theStoredObject(string $path): string
    {
        $node = ($this->tree ?? self::fail('No tree.'))->node($path);

        self::assertInstanceOf(IFile::class, $node);

        $content = $node->get();

        return is_string($content) ? $content : self::fail('The double keeps its content as a string.');
    }

    /**
     * That text with the folding taken out, RFC 5545 §3.1 breaking a line
     * longer than 75 octets — which an attendee with two parameters passes.
     */
    private static function unfolded(string $text): string
    {
        return str_replace("\r\n ", '', $text);
    }

    /**
     * The one resource in that collection.
     */
    private function theOneResourceIn(string $path): string
    {
        $names = $this->namesIn($path);

        self::assertCount(1, $names);

        return $this->theStoredObject(Path::join($path, $names[0] ?? self::fail('Nothing in ' . $path)));
    }

    /**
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
}
