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

namespace DavServices\Tests\Unit\Acl;

use DavServices\Acl\Ace;
use DavServices\Acl\IAclWriter;

/**
 * A writer that keeps what it was handed, for the tests.
 *
 * It stands in for the thing an application would write against a directory
 * or a database, and it **records rather than stores**: what RFC 3744 §8.1
 * asks of this seam is that the whole list arrive, and a double that answered
 * questions about it afterwards would be a second, slower resolver.
 *
 * **It is never handed a partial list.** §8.1: an invocation "modifies all
 * non-inherited and non-protected ACEs in a resource's access control list to
 * exactly match the ACEs contained within in the DAV:acl XML element … of the
 * request body", so one call carries everything or the request has already
 * failed before reaching here.
 */
final class RecordingAclWriter implements IAclWriter
{
    /** @var list<array{path: string, aces: list<Ace>}> */
    public array $written = [];

    /**
     * @param list<Ace> $aces
     */
    public function setAcl(string $path, array $aces): void
    {
        $this->written[] = ['path' => $path, 'aces' => $aces];
    }

    /**
     * The entries of the one call, where there was exactly one.
     *
     * @return list<Ace>
     */
    public function theOneList(): array
    {
        return $this->written[0]['aces'] ?? [];
    }

    /**
     * Who holds what, as two plain arrays a test can read at a glance.
     *
     * @return array<int, array{string, list<string>}>
     */
    public function asPairs(): array
    {
        return array_map(
            static fn (Ace $ace): array => [$ace->principal(), $ace->privileges()->granted()],
            $this->theOneList(),
        );
    }
}
