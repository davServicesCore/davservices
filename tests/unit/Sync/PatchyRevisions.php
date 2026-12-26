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

namespace DavServices\Tests\Unit\Sync;

use DavServices\Event\EventEmitter;
use DavServices\Sync\Changes;
use DavServices\Sync\IRevisions;

/**
 * A store that keeps synchronisation state for every collection but the ones
 * it was named.
 *
 * **The server RFC 6578 §3.3 is written for.** A journal answers a revision
 * for every path it is asked about and {@see FixedRevisions} answers the same
 * one for all of them, so neither can ever be asked about a child collection
 * it keeps nothing for — and §3.3's `403` is exactly what such a child is owed:
 * "it might not be possible to synchronize some child collections within the
 * collection targeted by the report."
 *
 * It wraps another store rather than inventing one, so the same blindness can
 * be put over a listing ({@see FixedRevisions}) and over a history
 * ({@see \DavServices\Sync\Journal}) without either being written twice.
 */
final class PatchyRevisions implements IRevisions
{
    /** @var array<string, true> */
    private readonly array $blindTo;

    /**
     * @param IRevisions $kept What answers for every other collection
     * @param string $blindTo Paths this store keeps no state for
     */
    private function __construct(private readonly IRevisions $kept, string ...$blindTo)
    {
        $this->blindTo = array_fill_keys($blindTo, true);
    }

    /**
     * That store, with those paths blinded.
     */
    public static function of(IRevisions $kept, string ...$blindTo): self
    {
        return new self($kept, ...$blindTo);
    }

    public function revisionOf(string $collection): ?int
    {
        if (isset($this->blindTo[$collection])) {
            return null;
        }

        return $this->kept->revisionOf($collection);
    }

    /**
     * The history is the wrapped store's, untouched: what this double changes
     * is which collections can be synchronised and not what happened in them.
     */
    public function changesSince(
        int $revision,
        string $collection,
        int $depth,
        int $atMost = self::EVERYTHING,
    ): ?Changes {
        return $this->kept->changesSince($revision, $collection, $depth, $atMost);
    }

    public function keepTrack(EventEmitter $events): void
    {
        $this->kept->keepTrack($events);
    }
}
