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

namespace DavServices\Tests\Unit\Backend;

use DavServices\Backend\IAuthBackend;
use DavServices\Contract\Backend\AuthBackendContract;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The in-memory credential store, against its contract.
 *
 * **It was the one `Memory*` double with no contract behind it**, while every
 * other one in this directory runs against theirs. Dozens of test files sign
 * in through it, so its behaviour was load-bearing and unstated — and its own
 * class comment already claimed to keep the contract's hardest rule, that an
 * unknown user-id costs what a known one costs. A claim in a comment is a
 * claim; this is the measurement.
 *
 * The four accounts are the ones the contract asks after: Alice signing in
 * under her own name, Carter signing in as the principal `carol`, Dagmar with
 * a password outside ASCII, and Erin with colons in hers.
 */
#[CoversClass(MemoryAuthBackend::class)]
final class MemoryAuthBackendTest extends AuthBackendContract
{
    protected function backend(): IAuthBackend
    {
        return new MemoryAuthBackend([
            'alice'    => ['open sesame', 'alice'],
            'c.carter' => ['hunter2', 'carol'],
            'dagmar'   => ["123\xC2\xA3", 'dagmar'],
            'erin'     => ['pass:word:with:colons', 'erin'],
        ]);
    }

    /**
     * **Every asking is counted, including the refused ones.**
     *
     * The counter is why this double exists rather than a stub: the tests
     * above it show that a signed-in session is remembered instead of being
     * re-checked on every request. A counter that only moved for successes
     * would make a backend that re-asks on every refusal look quiet.
     */
    public function testEveryAskingIsCounted(): void
    {
        $backend = new MemoryAuthBackend(['alice' => ['open sesame', 'alice']]);

        $backend->principalFor('alice', 'open sesame');
        $backend->principalFor('alice', 'wrong');
        $backend->principalFor('nobody', 'open sesame');

        self::assertSame(3, $backend->asked);
    }

    /**
     * **A store with nobody in it refuses everybody, and still does the work.**
     *
     * The default construction, which is what a test that does not care about
     * credentials gets. It has to answer null rather than fall over, and it
     * has to count the asking like any other.
     */
    public function testAnEmptyStoreRefusesEverybody(): void
    {
        $backend = new MemoryAuthBackend();

        self::assertNull($backend->principalFor('alice', 'open sesame'));
        self::assertSame(1, $backend->asked);
    }
}
