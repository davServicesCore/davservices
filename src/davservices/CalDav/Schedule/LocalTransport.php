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

namespace DavServices\CalDav\Schedule;

use DavServices\Acl\Principal;
use DavServices\Backend\ICalendarUserBackend;
use DavServices\CalDav\Calendar;
use DavServices\CalDav\CalendarObject;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\ICollection;
use DavServices\Dav\IFile;
use DavServices\Dav\Property\Answers;
use DavServices\Dav\Server;
use DavServices\Exception\IHttpFailure;
use DavServices\VObject\Component;
use DavServices\VObject\Parameter;
use DavServices\VObject\Property;
use DavServices\VObject\Serializer;

/**
 * Delivery into a scheduling Inbox collection on this server (RFC 6638 §4).
 *
 * **The only delivery v1.0 promises** (R-CAL-33), and the only one RFC 6638
 * defines: §1 says so of itself — "This specification only addresses how
 * scheduling occurs with users on a single system (i.e., scheduling between
 * CalDAV servers, or some other calendaring and scheduling system, is not
 * defined)."
 *
 * ## The way to a calendar user is §2.4.1's own
 *
 * > This property is needed to map calendar user addresses in iCalendar data
 * > to principal resources and their associated scheduling Inbox and Outbox
 * > collections.
 *
 * So an address becomes a principal, a principal becomes the Inbox §2.2.1
 * names, and each step that leads nowhere has a code of its own (§3.2.9).
 * **An address no directory knows is not this transport's**, which is what
 * {@see ITransport} has it answer null for: another transport may own it, and
 * only when none does is the server's `3.7` true.
 *
 * ## Why §4 is here and not in the plugin
 *
 * §4.1 and §4.2 both end on the same rule, each naming the Inbox it is about.
 * §4.2: "The scheduling message MUST only appear in the "Organizer's"
 * scheduling Inbox collection once all automatic processing has been done."
 * §4.1 says it of the other side, with "In each case," in front of it and
 * "Attendee's" in place of "Organizer's". The processing is therefore part of
 * arriving rather than something done to a message that has arrived — a notice
 * without the event behind it would send a client looking for something that is
 * not there. So the one transport that makes a message arrive on this server is
 * the one that does it.
 *
 * 📌 **A transport that receives from outside will want it too**, which is the
 * shape of iMIP in both directions (§1, R-CAL-36). Splitting §4 out again is
 * that chunk's to do, with the second caller in hand: a seam drawn for one
 * caller is a guess about the second.
 */
final class LocalTransport implements ITransport
{
    private readonly Whereabouts $where;

    /**
     * @param ICalendarUserBackend|null $calendarUsers Who is reachable at
     *                                                 which calendar user
     *                                                 address (§2.4.1). With
     *                                                 none, this transport
     *                                                 owns no address at all
     *                                                 and every message is
     *                                                 another one's
     */
    public function __construct(
        private readonly Server $server,
        private readonly ?ICalendarUserBackend $calendarUsers = null,
    ) {
        $this->where = new Whereabouts($server);
    }

    /**
     * Puts the message where that calendar user will find it, and says what
     * came of it (§3.2.9).
     *
     * The way there is §2.4.1's own: "This property is needed to map calendar
     * user addresses in iCalendar data to principal resources and their
     * associated scheduling Inbox and Outbox collections." So an address
     * becomes a principal, a principal becomes the Inbox §2.2.1 names, and
     * each step that leads nowhere has a code of its own.
     *
     * **A message that is already there is delivered.** Its name is a digest
     * of itself ({@see SchedulingMessage::name()}), so the same message
     * arriving twice — two calendars of one owner holding one event — leaves
     * the calendar user one thing to acknowledge rather than two.
     *
     * **And a store that refuses is not the organizer's fault.** §3.2.9's
     * `5.1` is for exactly that: "the server could not complete delivery of
     * the message. This is likely a temporary failure, and the originator can
     * try to send the message again at a later time."
     *
     * **An address no directory knows is answered with nothing**, which is
     * {@see ITransport}'s own answer for "no calendar user of mine" and not
     * §3.2.9's `3.7`: that code says "the server did not recognize the calendar
     * user address", and the server has not finished asking. A deployment with
     * an iMIP transport behind this one has an external attendee reached;
     * without one the caller writes the `3.7` that used to be written here.
     *
     * **The two that follow are still this transport's to report**, because
     * each is an address it *does* own: §2.2.1 says what `5.2` is for — "If not
     * present, then the associated calendar user is not enabled for reception
     * of scheduling messages on the server" — and a principal that cannot be
     * addressed at all is the same answer.
     */
    public function deliver(
        SchedulingMessage $message,
        string $address,
        string $sender,
        ITransport $onward,
    ): ?DeliveryStatus {
        $url = $this->calendarUsers?->principalFor($address);

        if ($url === null) {
            return null;
        }

        $who = $this->where->principalAt($url);

        if ($who === null) {
            return DeliveryStatus::NoWayToDeliver;
        }

        [$principal, $node] = $who;
        $inbox = $this->where->collectionsOf(Inbox::INBOX, $principal, $node)[0] ?? null;

        if ($inbox === null) {
            return DeliveryStatus::NoWayToDeliver;
        }

        [$where, $collection] = $inbox;

        // **§6.1: the recipient decides who may schedule with them**, and
        // §3.2.9's `3.8` is how a no is answered — nothing is delivered and
        // the request carries on. Asked of the **sender**, which §6.1 says in
        // so many words: the privileges "determine whether delivery of
        // scheduling messages from a calendar user is allowed by the calendar
        // user who 'owns' the scheduling Inbox collection".
        //
        // **Before everything else the delivery does**, including §4's
        // automatic processing: §6.1's second paragraph puts that under this
        // same grant — "the ability to create or update the scheduling object
        // resource in the calendar is controlled by the privileges assigned
        // to the scheduling Inbox collection" — so a delivery that was not
        // allowed must not have written on a calendar of theirs either. And
        // before the shortcut below, because a message nobody may deliver is
        // not delivered whether or not one like it arrived once.
        $asked = new PrivilegeNeeded($where, $message->deliveryPrivilege(), $sender);

        if ($this->server->events()->emit($asked)->refusal() !== null) {
            return DeliveryStatus::InsufficientPrivileges;
        }

        // **The same message again has been processed already.** A second copy
        // would overwrite whatever the calendar user has made of the first —
        // their answer, most of all — and §4 has the Inbox hold an indicator
        // rather than a log.
        if ($collection->hasChild($message->name())) {
            return DeliveryStatus::Delivered;
        }

        $failed = $this->processedForTheRecipient($message, $principal, $node, $where, $onward);

        // §4.1 and §4.2 ask for the same order in the same words: "the
        // scheduling message MUST only appear in the […] scheduling Inbox
        // collection once all automatic processing has been done." A notice
        // without the event behind it would send a client looking for
        // something that is not there.
        if ($failed !== null) {
            return $failed;
        }

        try {
            $collection->createFile($message->name(), $message->text());
        } catch (IHttpFailure) {
            return DeliveryStatus::NotCompleted;
        }

        return DeliveryStatus::Delivered;
    }


    /**
     * §4: what the recipient's server makes of the message, before anything
     * says it arrived.
     *
     * **Two halves, and the `METHOD` says which.** §4.1 is "for a scheduling
     * message sent by an 'Organizer'" and §4.2 "for a scheduling message reply
     * sent by an 'Attendee'", and the two ask for different things of
     * different resources: one creates or updates the recipient's copy, the
     * other writes two parameters on a resource they already have.
     *
     * {@see SchedulingMessage::whatTheOrganizerProcesses()} is where that is
     * read, because the message is the one thing that knows which it is.
     *
     * @return DeliveryStatus|null What came of it, or null where it was done
     */
    private function processedForTheRecipient(
        SchedulingMessage $message,
        string $principal,
        Principal $node,
        string $inbox,
        ITransport $onward,
    ): ?DeliveryStatus {
        $reply = $message->whatTheOrganizerProcesses();

        return $reply === null
            ? $this->copyForTheRecipient($message, $principal, $node, $inbox)
            : $this->answeredOnTheirCopy($message, $reply, $principal, $node, $onward);
    }


    /**
     * §4.2: the answer written onto the organizer's own copy.
     *
     * > For a scheduling message reply sent by an "Attendee", the server first
     * > locates the corresponding scheduling object resource belonging to the
     * > "Organizer". If the corresponding scheduling object resource cannot be
     * > found, the server SHOULD ignore the scheduling message.
     *
     * **"Ignore" is about the processing that sentence leads into**, and the
     * notice stays in the Inbox: §4 puts one there "as an indicator to the
     * client that a scheduling operation has taken place", and a reply about
     * an event the organizer has deleted is something only they can make sense
     * of — RFC 5546 §3.2.3 leaves the uninvited attendee to them in the same
     * way. The delivery itself succeeded, and §3.2.9 has no code for a message
     * that arrived and changed nothing.
     *
     * **The resource is stored again only where the reply reached something**,
     * which is what {@see Reply::appliedTo()} answers. §7.3 forbids the
     * parameter where nothing was sent, and a write that changed nothing would
     * still change the bytes: the serialiser folds what a client wrote in one
     * line (RFC 5545 §3.1).
     *
     * @return DeliveryStatus|null What came of it, or null where it was done
     */
    private function answeredOnTheirCopy(
        SchedulingMessage $message,
        Component $reply,
        string $principal,
        Principal $node,
        ITransport $onward,
    ): ?DeliveryStatus {
        $calendars = $this->where->collectionsOf(Calendar::CALENDAR, $principal, $node);

        // Whatever their store refuses — a listing, a read, a write — is one
        // answer, as it is for the other half of §4: §3.2.9's `5.1`, "the
        // server could not complete delivery of the message".
        try {
            $theirs = self::theirCopyFor($message, $calendars);

            if ($theirs === null) {
                return null;
            }

            [$file, $object] = $theirs;

            // Asked before the answer is written, there being nothing left to
            // compare it against afterwards.
            $replied = Reply::whoseAnswerItChanges($object, $reply);

            if (Reply::appliedTo($object, $reply)) {
                $this->tellTheOtherAttendeesOf([$principal, $node], $object, $replied, $onward);
                $file->put((new Serializer())->write($object));
            }
        } catch (IHttpFailure) {
            return DeliveryStatus::NotCompleted;
        }

        return null;
    }


    /**
     * §4.2's last SHOULD: the other attendees hear what the answer was.
     *
     * > The server SHOULD send scheduling messages to all the other
     * > "Attendees" indicating the change in participation status of the
     * > "Attendee" replying, subject to the recurrence requirements of Section
     * > 3.2.6.
     *
     * **The message is an unsolicited `REQUEST`.** §4.2 names no method; RFC
     * 5546 §3.2.2.2 names this one and says in the same breath what it is for:
     * "The 'Organizer' of an event may also send unsolicited 'REQUEST'
     * methods. The unsolicited 'REQUEST' methods may be used to update the
     * details of the event without rescheduling it, to update the 'PARTSTAT'
     * parameter of 'Attendees', or to reconfirm the event." **Nothing moves
     * the `SEQUENCE`**: a rescheduling this is not — "An update to an existing
     * event does not involve changes to the time or recurrence intervals" —
     * and §3.2.2.7 says of its own unsolicited `REQUEST` that "The 'SEQUENCE'
     * property for the event is not changed from its previous value."
     *
     * **Told afresh is the right reading of the table**, which is why
     * {@see Modification::whatEachCalendarUserIsTold()} is asked with no
     * original: an unsolicited `REQUEST` carries the resource as a whole, as
     * far as it concerns the calendar user it goes to, and that is §3.2.1.1's
     * `<Absent>` row. A reply takes nobody off a list, so there is no
     * cancellation here for an original to be needed for.
     *
     * **Which is why §7.1 is not asked again here.** Every record that reader
     * returns for an absent original is a `SERVER` one: the other three cells
     * of the table read a previous component, and a calendar user whose
     * property says `CLIENT` or `NONE` is left out of the records altogether
     * where nothing is being cancelled.
     *
     * **§6.2.2's privilege is not asked**, by that section's own sentence: it
     * grants what a user needs "in order to be allowed to create, modify, or
     * delete scheduling object resources in a way that will trigger the CalDAV
     * server to deliver scheduling messages to 'Attendees'". No user creates,
     * modifies or deletes this resource — the attendee wrote their own copy,
     * where §6.2.3's privilege was asked and held, and the organizer asked for
     * nothing at all. A refusal here would also throw in the middle of §4.2,
     * which is to say break its two MUSTs for the sake of its SHOULD.
     *
     * **The organizer is not one of the others**, their own addresses being
     * left out as they are everywhere this server sends; §4 has already put the
     * reply itself in their Inbox.
     *
     * @param array{string, Principal} $owner Whose copy this is — the
     *                                        organizer, the Inbox the reply
     *                                        arrived in being theirs
     * @param Component $object That copy, with the answer written on it
     * @param list<string> $replied The calendar users whose participation
     *                              status this reply changed, and so the
     *                              attendees §4.2's "all the other" excludes
     */
    private function tellTheOtherAttendeesOf(
        array $owner,
        Component $object,
        array $replied,
        ITransport $onward,
    ): void {
        if ($replied === []) {
            return;
        }

        $addresses = $this->where->addressesOf($owner);
        [$sender] = $owner;

        foreach (Modification::whatEachCalendarUserIsTold(null, $object) as $told) {
            [$address, , , $properties] = $told;

            if (in_array($address, $replied, true) || in_array($address, $addresses, true)) {
                continue;
            }

            // Built per calendar user, because §3.2.6 makes it a different
            // message for each of them.
            $message = SchedulingMessage::requesting(Restriction::whatTheyMayBeTold($object, $address));

            // **What their store refuses stays theirs.** §4.2's two MUSTs are
            // kept on this resource already and are written by the caller; a
            // refusal let out of here would take them back for the sake of
            // this SHOULD, and leave the organizer looking at the answer the
            // reply superseded. §3.2.9's `5.1` is what the attempt was worth:
            // "the server could not complete delivery of the message".
            try {
                $sent = $onward->deliver($message, $address, $sender, $onward)
                    ?? DeliveryStatus::NoSuchCalendarUser;
            } catch (IHttpFailure) {
                $sent = DeliveryStatus::NotCompleted;
            }

            $status = DeliveryStatus::parameterFor(false, $sent->value);

            foreach ($properties as $property) {
                $property[DeliveryStatus::NAME] = $status;
            }
        }
    }


    /**
     * §4.1: the event itself, on a calendar of the recipient's own.
     *
     * > Servers MUST automatically process incoming scheduling messages using
     * > the rules defined by [RFC5546], by creating or updating the
     * > corresponding scheduling object resources on calendars owned by the
     * > owner of the scheduling Inbox collection.
     *
     * **New or not is decided by the `UID`**, which is RFC 5546 §3.2.2 — the
     * rules §4 sends us to: "If the 'UID' property value in the 'REQUEST' is
     * not found on the recipient's calendar, then the 'REQUEST' is for a new
     * 'VEVENT' calendar component. If the 'UID' property value is found on the
     * recipient's calendar, then the 'REQUEST' is for a rescheduling, an
     * update, or a reconfirmation of the 'VEVENT' calendar component."
     *
     * That is the `UID` **alone**, with nothing asked about whose resource it
     * is. RFC 5545 §3.8.4.7 makes it "the persistent, globally unique
     * identifier", so two resources carrying one are one event, and a client
     * that reuses one has said as much. The alternative — holding the match to
     * {@see SchedulingObject::Attendees} as well — would leave a second
     * resource with that `UID` in the same collection, which RFC 4791 §4.1
     * forbids outright.
     *
     * **An update keeps the resource's name**, so that a client watching that
     * URL sees it change rather than losing one and gaining another. What goes
     * with it is the attendee's own `PARTSTAT`: RFC 5546 §3.2.2.2 lets an
     * organizer's `REQUEST` carry participation status, and what arrived is
     * what is written.
     *
     * **§3.2.10 is what tells their client about it**, and it is the one
     * thing that section calls consequential without qualification — an
     * inconsequential change being "one that does not directly impact the
     * user's own participation status". So the `CALDAV:schedule-tag` moves
     * here ({@see ScheduleTag}), a client guarding a write with the value it
     * last saw is answered `412`, and the old answer is not written back over
     * the question.
     *
     * @return DeliveryStatus|null What came of it, or null where it was done
     */
    private function copyForTheRecipient(
        SchedulingMessage $message,
        string $principal,
        Principal $node,
        string $inbox,
    ): ?DeliveryStatus {
        $kept = $message->whatTheRecipientKeeps();

        // **One message leaves their calendar alone**, and §4 is why: the two
        // things it names are "creating or updating the corresponding
        // scheduling object resources", and an uninvitation
        // ({@see SchedulingMessage::uninviting()}) asks for neither. The notice
        // in the Inbox is the whole of it, which is what §4 puts one there for.
        if ($kept === null) {
            return null;
        }

        $calendars = $this->where->collectionsOf(Calendar::CALENDAR, $principal, $node);

        // Whatever the recipient's store refuses — a listing, a read, a write
        // — is one answer: §3.2.9's `5.1`, "the server could not complete
        // delivery of the message". The organizer's own event is not lost over
        // somebody else's calendar.
        try {
            $theirs = self::theirCopyFor($message, $calendars);

            if ($theirs !== null) {
                [$file] = $theirs;

                $file->put($kept);

                return null;
            }

            $where = $this->whereANewOneGoes($calendars, $inbox, $node);

            // §4.3: "If there is no valid calendar collection, then the server
            // MUST reject the attempt to deliver the scheduling message to the
            // 'Attendee'."
            if ($where === null) {
                return DeliveryStatus::Rejected;
            }

            $where->createFile($message->name(), $kept);
        } catch (IHttpFailure) {
            return DeliveryStatus::NotCompleted;
        }

        return null;
    }


    /**
     * The resource on one of these calendars that this message is about, with
     * what it holds, or null where there is none.
     *
     * Every calendar of theirs is asked, because §4.1 and §4.2 both look for a
     * resource "belonging to" a calendar user rather than one in any
     * particular collection — and RFC 4791 §4.1 makes a `UID` unique only "in
     * the scope of the calendar collection in which they are stored", so the
     * one copy can be in any of them.
     *
     * **Both the file and the object**, because the two halves of §4 need one
     * each and reading a resource twice is two chances to disagree about what
     * it says.
     *
     * **A message about no event at all corresponds to nothing.** RFC 5546
     * §2.1.5 makes the `UID` "the primary key for referencing a particular
     * iCalendar component", so a message carrying none names no resource of
     * anybody's — and RFC 5545 §3.6.1 makes the property REQUIRED, so one that
     * does is data no client should have written.
     *
     * **What is no calendar object resource is walked past**, not tripped over:
     * RFC 4791 §4.2 lets a calendar hold "collections that are not calendar
     * collections", and a member this server cannot read as one object carries
     * no `UID` to match.
     *
     * @param list<array{string, ICollection}> $calendars
     *
     * @return array{IFile, Component}|null
     */
    private static function theirCopyFor(SchedulingMessage $message, array $calendars): ?array
    {
        $uid = $message->uid();

        if ($uid === null) {
            return null;
        }

        foreach ($calendars as [, $calendar]) {
            foreach ($calendar->children() as $child) {
                if (!$child instanceof IFile) {
                    continue;
                }

                $object = CalendarObject::in($child->get());

                if ($object !== null && CalendarObject::uidIn($object) === $uid) {
                    return [$child, $object];
                }
            }
        }

        return null;
    }


    /**
     * Which of these calendars a new copy goes into, or null where there is
     * none to go into.
     *
     * §4.3 asks for the default calendar where there is one — "Servers SHOULD
     * create new scheduling object resources in the default calendar
     * collection, if the CALDAV:schedule-default-calendar-URL WebDAV property
     * is set" — and leaves the choice open where there is not. §9.2: "When
     * there is no default calendar, the server is free to choose the calendar
     * in which a new scheduling object resource is created."
     *
     * **The first of their calendars is the choice this server makes**, which
     * is the only one it can make without a rule the memo does not state — the
     * same reading {@see Whereabouts::find()} makes of §2.1.1's single `DAV:href`.
     *
     * And nothing at all is §4.3's rejection: "A calendar user that is an
     * 'Attendee' in a scheduling operation MUST have at least one valid
     * calendar collection available."
     *
     * @param list<array{string, ICollection}> $calendars
     */
    private function whereANewOneGoes(array $calendars, string $inbox, Principal $node): ?ICollection
    {
        $first = $calendars[0] ?? null;

        if ($first === null) {
            return null;
        }

        $named = $this->where->defaultCalendarAt($inbox);

        foreach ($calendars as [$path, $calendar]) {
            if ($path === $named) {
                return $calendar;
            }
        }

        // **A default this server cannot find among their calendars is passed
        // over**, which is what §4.3 holds the property to: "the server MUST
        // ensure that any new value for that property refers to a valid
        // calendar collection belonging to the owner of the scheduling Inbox
        // collection". What a store answers is read rather than trusted, and
        // delivering into somebody else's calendar on the strength of a
        // property would be the worst way to honour a SHOULD.
        return $first[1];
    }

}
