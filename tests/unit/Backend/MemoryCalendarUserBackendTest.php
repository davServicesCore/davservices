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

use DavServices\Backend\ICalendarUserBackend;
use DavServices\Contract\Backend\CalendarUserBackendContract;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The in-memory directory of calendar users, against its contract.
 *
 * Twenty-two test files were already using this double before it had one,
 * which is the shape of the risk a contract suite is for: behaviour that
 * everything relies on and nothing states.
 *
 * The three addresses here are §2.4.1's three forms, all for one person —
 * "mailto:…", a "urn:uuid:…", and "the URI of his principal resource" — so
 * the round trip is asked of each of them rather than of one.
 */
#[CoversClass(MemoryCalendarUserBackend::class)]
final class MemoryCalendarUserBackendTest extends CalendarUserBackendContract
{
    protected function backend(): ICalendarUserBackend
    {
        return new MemoryCalendarUserBackend([
            'bernard' => [
                'mailto:bernard@example.com',
                'urn:uuid:9d4c5e3a-7f21-4b8e-93a6-1c0f2d5b8a47',
                '/principals/bernard/',
            ],
            'cyrus' => ['mailto:cyrus@example.com'],
            'quiet' => [],
        ]);
    }

    protected function knownPrincipal(): string
    {
        return 'bernard';
    }

    /**
     * `quiet` is in the table with no addresses, which is §2.4.1's "if not
     * present" — and a different state from a name the table has never heard
     * of. Both answer the empty list, and the contract is kept either way.
     */
    protected function principalWithoutAddresses(): string
    {
        return 'quiet';
    }

    protected function urlOf(string $principal): string
    {
        return '/principals/' . $principal . '/';
    }

    /**
     * **A name the table never held answers with none either.**
     *
     * Beside the contract rather than in it: the contract asks for a
     * principal with no addresses, and a real directory answers that for a
     * name it knows and holds nothing for. That an *unknown* name behaves
     * the same is this double's own promise, and the callers rely on it —
     * `Plugin\CalDav` asks before it knows whether anybody is there.
     */
    public function testAnUnknownPrincipalAnswersWithAnEmptyList(): void
    {
        self::assertSame([], $this->backend()->addressesOf('nobody'));
    }

    /**
     * **Two people are kept apart.**
     *
     * One table read two ways has to stay one table: an address of Cyrus's
     * resolving to Bernard would be the contradiction the interface names,
     * and a double holding a single list could not tell them apart.
     */
    public function testEachPersonKeepsTheirOwnAddresses(): void
    {
        $backend = $this->backend();

        self::assertSame(
            '/principals/cyrus/',
            $backend->principalFor('mailto:cyrus@example.com'),
        );
        self::assertSame(
            ['mailto:cyrus@example.com'],
            $backend->addressesOf('cyrus'),
        );
    }

    /**
     * **Where the principals are mounted is the double's to say.**
     *
     * The interface asks for "the principal's URL, as this server publishes
     * it", so the double takes the mount point rather than hard-coding one —
     * and a deployment that mounts them elsewhere is still keeping the
     * contract.
     */
    public function testTheMountPointIsTheDoublesOwn(): void
    {
        $elsewhere = new MemoryCalendarUserBackend(
            ['bernard' => ['mailto:bernard@example.com']],
            '/users/',
        );

        self::assertSame(
            '/users/bernard/',
            $elsewhere->principalFor('mailto:bernard@example.com'),
        );
    }
}
