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

/**
 * A way of getting a scheduling message to a calendar user (RFC 6638 §3.2.9).
 *
 * **The memo writes this seam into its own introduction.** §1:
 *
 * > This specification only addresses how scheduling occurs with users on a
 * > single system (i.e., scheduling between CalDAV servers, or some other
 * > calendaring and scheduling system, is not defined). However, this
 * > specification is compatible with servers being able to send or receive
 * > scheduling messages with "external" users (e.g., using the iCalendar
 * > Message-Based Interoperability Protocol (iMIP) [RFC6047]).
 *
 * **And into its table of status codes.** Two of §3.2.9's eleven rows describe
 * nothing a local delivery can do: `1.0` is a message "pending… the server is
 * still in the process of sending", and `1.1` is one that "has been
 * successfully sent" where "the server does not have explicit information about
 * whether the scheduling message was successfully delivered to the recipient.
 * This state can occur with 'store and forward' style scheduling protocols such
 * as iMIP [RFC6047] (iTIP using email)." A server that writes the message into
 * an Inbox of its own either has it or has not, and so can answer neither — the
 * rows are there for something else to answer with.
 *
 * {@see LocalTransport} is the one this library ships, and R-CAL-33 makes it
 * the only delivery v1.0 promises. What this interface is for is R-CAL-36: an
 * iMIP transport in v1.1 is a class a deployment names, not a change to the
 * scheduling core.
 *
 * ## What a transport decides and what it does not
 *
 * It is handed one message, the address it is for and the calendar user sending
 * it — and nothing else. §6.1's privileges, §3.2.6's recurrence restrictions
 * and §3.2.1.1's table are all settled before any transport is reached, or by
 * the transport that reaches a calendar user on this server.
 *
 * **Null is "no calendar user of mine", which is not a status.** §3.2.9's `3.7`
 * — "the server did not recognize the calendar user address as a valid calendar
 * user" — is the *server's* word, and it is true only once every transport has
 * been asked and none owned the address. {@see Transports} is what asks them in
 * turn, and {@see \DavServices\Plugin\Scheduling} is what turns an address
 * nobody owned into that code.
 */
interface ITransport
{
    /**
     * Gets the message to that calendar user, and says what came of it.
     *
     * @param SchedulingMessage $message What is being sent, built to RFC 5546
     *                                   §3.2's restrictions already
     * @param string $address The calendar user address it is for, as the
     *                        property writes it (RFC 5545 §3.1 making a value
     *                        case-sensitive, so a transport decides for itself
     *                        what counts as its own)
     * @param string $sender The path of the principal sending it, which is
     *                       what §6.1 has the recipient judge: the privileges
     *                       of a scheduling Inbox collection "determine whether
     *                       delivery of scheduling messages from a calendar
     *                       user is allowed by the calendar user who 'owns' the
     *                       scheduling Inbox collection". **A path and not an
     *                       address**, because that is the question — a
     *                       privilege is held by a principal, and a transport
     *                       that wants the address reads the `ORGANIZER` or
     *                       `ATTENDEE` the message carries
     * @param ITransport $onward Where a message this delivery has to send on
     *                           goes: §4.2 asks the recipient's server to tell
     *                           "all the other 'Attendees'", and those have
     *                           addresses of their own that another transport
     *                           may own. **A transport that never sends on
     *                           ignores it**, which is every transport carrying
     *                           a message off this server
     *
     * @return DeliveryStatus|null What came of it, or null where this
     *                             transport owns no calendar user at that
     *                             address
     */
    public function deliver(
        SchedulingMessage $message,
        string $address,
        string $sender,
        self $onward,
    ): ?DeliveryStatus;
}
