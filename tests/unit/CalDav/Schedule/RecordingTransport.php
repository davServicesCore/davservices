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

namespace DavServices\Tests\Unit\CalDav\Schedule;

use DavServices\CalDav\Schedule\DeliveryStatus;
use DavServices\CalDav\Schedule\ITransport;
use DavServices\CalDav\Schedule\SchedulingMessage;

/**
 * A transport that writes down what it was given and answers what it was told
 * to.
 *
 * **The shape an iMIP transport has, with the sending left out.** RFC 6638 §1
 * names that protocol as what the memo is "compatible with", and §3.2.9's `1.1`
 * row is the answer such a transport gives: "The scheduling message has been
 * successfully sent. However, the server does not have explicit information
 * about whether the scheduling message was successfully delivered to the
 * recipient."
 */
final class RecordingTransport implements ITransport
{
    /** @var list<array{SchedulingMessage, string, string}> */
    public array $sent = [];

    /**
     * @param DeliveryStatus|null $answer What it answers, or null for a
     *                                    transport that owns no address at all
     */
    public function __construct(private readonly ?DeliveryStatus $answer)
    {
    }

    public function deliver(
        SchedulingMessage $message,
        string $address,
        string $sender,
        ITransport $onward,
    ): ?DeliveryStatus {
        $this->sent[] = [$message, $address, $sender];

        return $this->answer;
    }
}
