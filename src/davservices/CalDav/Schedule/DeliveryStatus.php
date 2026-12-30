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

use DavServices\VObject\Parameter;

/**
 * What came of delivering a scheduling message (RFC 6638 §3.2.9).
 *
 * §3.2.9 has two kinds of status, and this is the first: "a 'delivery' status
 * that indicates whether the scheduling message from the 'Organizer' to the
 * 'Attendee' was delivered or not, or what the current status of delivery is".
 * It is carried by §7.3's `SCHEDULE-STATUS` parameter, and §3.2.1.1 makes
 * writing it a MUST of its own:
 *
 * > The server MUST add a "SCHEDULE-STATUS" iCalendar property parameter (see
 * > Section 7.3) to the "ATTENDEE" iCalendar property in the scheduling object
 * > resource being created, and set its value as described in Section 3.2.9.
 *
 * ## Seven of the table's codes, because seven are the answers a transport has
 *
 * §3.2.9 tabulates eleven. Six of the ones here are the ones a local delivery
 * can end in, each with the sentence that picks it, and the seventh belongs to
 * a transport that carries the message off this server ({@see ITransport}):
 *
 * - **{@see Delivered}** — "The scheduling message has been successfully
 *   delivered." A message written into the calendar user's own scheduling
 *   Inbox collection on this server has been, with nothing left to find out.
 * - **{@see Sent}** — "The scheduling message has been successfully sent.
 *   However, the server does not have explicit information about whether the
 *   scheduling message was successfully delivered to the recipient. This state
 *   can occur with 'store and forward' style scheduling protocols such as iMIP
 *   [RFC6047] (iTIP using email)." Nothing this library ships answers it; it is
 *   here because §1 has the memo be "compatible with servers being able to send
 *   or receive scheduling messages with 'external' users", and a code no
 *   deployment can reach is a row of the table kept empty by construction.
 * - **{@see NoSuchCalendarUser}** — "the server did not recognize the calendar
 *   user address as a valid calendar user", which is what
 *   {@see \DavServices\Backend\ICalendarUserBackend::principalFor()} answering
 *   nothing says.
 * - **{@see NotCompleted}** — "the server could not complete delivery of the
 *   message. This is likely a temporary failure, and the originator can try to
 *   send the message again at a later time." A store that refused the write.
 * - **{@see NoWayToDeliver}** — "the server was not able to find a way to
 *   deliver the message", which covers §2.2.1's own sentence about a calendar
 *   user with no scheduling Inbox collection: "If not present, then the
 *   associated calendar user is not enabled for reception of scheduling
 *   messages on the server."
 * - **{@see Rejected}** — "not delivered and was rejected because scheduling
 *   with that recipient is not allowed". §4.3 uses that very verb for a
 *   calendar user with no calendar to keep the event in: "If there is no valid
 *   calendar collection, then the server MUST **reject** the attempt to deliver
 *   the scheduling message to the 'Attendee'." Of the two permanent failures
 *   this one tells the organizer not to try again, where `5.2` would have them
 *   check the address — and the address was right.
 *
 * **`1.0` is still somebody else's to report.** It is a message "pending" —
 * "the server is still in the process of sending the message" — and nothing
 * here sends in the background: every transport this interface is asked of
 * answers before the request does. A transport that queued its messages would
 * need it, and would also need somewhere to write the status again later, which
 * §3.2.9's own sentence foresees: "The status code value can be expected to
 * change once the server has completed its sending and delivery attempts."
 *
 * **And the 2.x codes are not this server's to choose.** They are §3.2.9's
 * other kind — "a 'reply' status corresponding to the 'Attendee's' own
 * 'REQUEST-STATUS' information from the scheduling message reply that is sent
 * back to the 'Organizer'" — so they arrive in a message rather than being
 * decided here, and §3.2.9 says as much: "The status code for 'reply' status
 * can be any of the valid iTIP [RFC5546] 'REQUEST-STATUS' values."
 * {@see Reply} is what reads them out of a message, and what writes §4.2's
 * own `2.0` where a reply reports nothing at all.
 *
 * ## Where it may not be written
 *
 * §3.2.1.1: "Servers MUST NOT set the 'SCHEDULE-STATUS' property parameter on
 * the 'ATTENDEE' property of 'Attendees' for which it did not attempt to
 * deliver a scheduling message." So an attendee this server was told to leave
 * alone — §7.1's `CLIENT` or `NONE` — gets none of these, and neither does the
 * organizer's own `ATTENDEE` property: §3.2.1 forbids a message there, and no
 * message means no status.
 */
enum DeliveryStatus: string
{
    /**
     * §3.2.9.3: "The iTIP message has been sent and delivered."
     */
    case Delivered = '1.2';

    /**
     * §3.2.9.2: "Sent." — "The iTIP message has been sent, though no
     * information about successful delivery is known."
     *
     * **No transport in this library answers it**, and that is the point of
     * its being here: see the note above, and {@see ITransport}.
     */
    case Sent = '1.1';

    /**
     * §3.2.9's `3.7`: no calendar user is reachable at that address.
     *
     * **The server's word and not a transport's**, since it is true only once
     * every transport has been asked and none owned the address — which is
     * what {@see ITransport} answers null for.
     */
    case NoSuchCalendarUser = '3.7';

    /**
     * §3.2.9's `3.8`: "The scheduling message was not delivered due to
     * insufficient privileges."
     *
     * **The recipient's rules, not the sender's.** §6.1 says what the
     * privileges of a scheduling Inbox collection are for: they "determine
     * whether delivery of scheduling messages **from a calendar user** is
     * allowed by the calendar user who 'owns' the scheduling Inbox
     * collection. This allows calendar users to choose which other calendar
     * users can schedule with them."
     *
     * **So this is a report and not a refusal**, which is what §3.2.9's note
     * — "this code applies to privileges granted by both the 'Organizer' and
     * 'Attendee' calendar users" — names two **recipients** for: whichever
     * way the message is going, the one who would receive it is the one who
     * did not grant it. An organizer's event is therefore neither lost nor
     * withheld from the other attendees because one recipient will not hear
     * from them.
     *
     * The other half of §6 refuses instead, and says so in its own words:
     * §6.2.2 wants its privilege "in order to be allowed to create, modify,
     * or delete", which is a condition on the write and a `403`.
     */
    case InsufficientPrivileges = '3.8';

    /**
     * §3.2.9's `5.1`: the server could not complete the delivery, and the
     * message may be worth sending again later.
     */
    case NotCompleted = '5.1';

    /**
     * §3.2.9's `5.2`: there is no way to deliver to that calendar user.
     */
    case NoWayToDeliver = '5.2';

    /**
     * §3.2.9's `5.3`: the message was rejected, scheduling with that
     * recipient not being allowed — which is also what §4.3 asks for where a
     * calendar user has no calendar at all to keep an event in.
     */
    case Rejected = '5.3';

    /**
     * §7.3's parameter name, which is where one of these values goes — and
     * the one {@see SchedulingMessage} has to leave out of a message.
     *
     * **One parameter for both of §3.2.9's kinds of status**, which is how §7.3
     * describes its own purpose: "the status codes returned from processing of
     * the most recent scheduling message sent to the corresponding 'Attendee',
     * or received from the corresponding 'Organizer'". So a delivery status
     * written when an invitation went out is replaced by the reply status that
     * came of it ({@see Reply}), the reply being what the sending was for.
     */
    public const NAME = 'SCHEDULE-STATUS';

    /**
     * The one value §7.3 writes, which is a list where both of its kinds of
     * status have something to say.
     *
     * > schedulestatusparam = "SCHEDULE-STATUS" "="
     * >                     ( statcode
     * >                    / DQUOTE statcode *("," statcode) DQUOTE)
     *
     * **A list is one value and not several**, so the commas are inside a
     * quoted string — the reading {@see Reply::reportedIn()} already makes of
     * the same grammar, and {@see \DavServices\VObject\Serializer} is what
     * puts the quotes there.
     *
     * **What was ignored comes first**, which §7.3 does not decide and this
     * does: §7.2's 2.3 is about the parameter the client wrote, and the
     * delivery status is what came of the sending that followed it.
     *
     * A null code is the one case where nothing was sent and there is still
     * something to say — §7.2's 2.3 on its own.
     */
    public static function parameterFor(bool $ignored, ?string $code): Parameter
    {
        $codes = $ignored ? [ForceSend::IGNORED] : [];

        if ($code !== null) {
            $codes[] = $code;
        }

        return new Parameter(self::NAME, [implode(',', $codes)]);
    }

}
