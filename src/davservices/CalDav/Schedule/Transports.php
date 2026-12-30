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
 * The ways this deployment has of reaching a calendar user, asked in turn.
 *
 * **One transport per calendar user, and the first that owns the address
 * answers.** Two transports delivering one message would put two notices where
 * RFC 6638 §4 has an Inbox hold one: "the scheduling message is stored in the
 * scheduling Inbox collection as an indicator to the client that a scheduling
 * operation has taken place".
 *
 * **Which transport owns which address is the transport's own to say**, and
 * that is the only arrangement the memo leaves room for: §2.4.1's mapping is
 * what {@see LocalTransport} reads, and nothing in RFC 6638 says what an
 * address outside it looks like. A library that matched on the URI scheme
 * would be deciding it instead — and `mailto:` is the scheme of almost every
 * example in the memo, local and external alike.
 *
 * **It is an {@see ITransport} itself**, which is what lets it be the `$onward`
 * every transport is handed: §4.2's message to "all the other 'Attendees'" is
 * sent by the recipient's server and has to find each of them by the same
 * rules, whoever owns them.
 *
 * Null where nobody owned the address, which is {@see ITransport}'s own answer
 * for it — §3.2.9's `3.7` is a word about the server, not about one way of
 * reaching somebody, and is written by the caller
 * ({@see \DavServices\Plugin\Scheduling}).
 */
final class Transports implements ITransport
{
    /**
     * The ways, in the order they are to be asked.
     *
     * **A list, and the `array_values()` that makes one cannot be tested
     * away.** A variadic does not only collect positional arguments: a named
     * one it does not know goes in too, under its name, so
     * `new Transports(...['imip' => $way])` hands over a string key.
     * `array_values()` is what takes those off — and since the walk below is a
     * `foreach`, no test can tell the keys apart. The mutant that drops the
     * call therefore escapes, measured on 30.12.2026 and left standing: it is
     * the shape of the thing, not a case nobody wrote.
     *
     * @var list<ITransport>
     */
    private readonly array $ways;

    /**
     * @param ITransport ...$ways In the order they are to be asked
     */
    public function __construct(ITransport ...$ways)
    {
        $this->ways = array_values($ways);
    }

    /**
     * Asks each way in turn, and answers with the first that owned the address.
     *
     * **The message is handed on untouched.** Which transport owns a calendar
     * user is a question about the address, so nothing here reads the message:
     * a walk that looked inside would be deciding on the content what the
     * sections decide on the recipient.
     *
     * @param ITransport $onward Passed through as it was given, which is
     *                           itself wherever this is the server's list:
     *                           §4.2's onward message has to find the other
     *                           attendees by these same rules
     *
     * @return DeliveryStatus|null What the first way that owned the address
     *                             answered, or null where none did
     */
    public function deliver(
        SchedulingMessage $message,
        string $address,
        string $sender,
        ITransport $onward,
    ): ?DeliveryStatus {
        foreach ($this->ways as $way) {
            $sent = $way->deliver($message, $address, $sender, $onward);

            if ($sent !== null) {
                return $sent;
            }
        }

        return null;
    }
}
