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

namespace DavServices\Tests\Unit\Dav\Event;

use DavServices\Dav\Event\RepresentationRequested;
use DavServices\Dav\Representation;
use DavServices\Http\Request;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test list, derived from RFC 9110 §3.2 and §12 and from RFC 6352 §5.1.1.
 *
 * **A listener substitutes a file, not an answer.** What it offers is
 * described, conditioned and ranged by the same code as the stored one, so a
 * converted card still answers a `Range` and is still weighed against an
 * `If-None-Match` as its own representation.
 *
 * **Two listeners offering one each is a mistake in the wiring**, and it is
 * said out loud rather than settled by registration order: one resource gets
 * one representation, and deciding between two by accident of order would hand
 * the same client a different answer whenever its plugins were wired in
 * another sequence.
 */
#[CoversClass(RepresentationRequested::class)]
final class RepresentationRequestedTest extends TestCase
{
    public function testKnowsTheRequestItIsAbout(): void
    {
        $request = new Request('GET', '/books/work/simon.vcf');

        self::assertSame($request, $this->event($request)->request());
    }

    public function testKnowsTheFileAsTheTreeHoldsIt(): void
    {
        $file = new MemoryFile('simon.vcf', 'BEGIN:VCARD');
        $event = new RepresentationRequested(
            new Request('GET', '/books/work/simon.vcf'),
            $file,
            'books/work/simon.vcf',
        );

        self::assertSame($file, $event->file());
    }

    /**
     * Where it hangs is how a listener tells whether its own rule applies to
     * this resource at all.
     */
    public function testKnowsWhereTheFileHangs(): void
    {
        self::assertSame('books/work/simon.vcf', $this->event()->path());
    }

    /**
     * With nobody offering one, the stored file is the representation — which
     * the method reads as null rather than as a copy of itself.
     */
    public function testOffersNothingUntilAListenerDoes(): void
    {
        self::assertNull($this->event()->representation());
    }

    public function testTakesWhatAListenerOffers(): void
    {
        $event = $this->event();
        $instead = $this->representation();

        $event->answerWith($instead);

        self::assertSame($instead, $event->representation());
    }

    /**
     * The one thing that must not be settled by registration order.
     */
    public function testRefusesASecondListenersRepresentation(): void
    {
        $event = $this->event();

        $event->answerWith($this->representation());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('books/work/simon.vcf');

        $event->answerWith($this->representation());
    }

    private function event(?Request $request = null): RepresentationRequested
    {
        return new RepresentationRequested(
            $request ?? new Request('GET', '/books/work/simon.vcf'),
            new MemoryFile('simon.vcf', 'BEGIN:VCARD'),
            'books/work/simon.vcf',
        );
    }

    private function representation(): Representation
    {
        return new Representation(new MemoryFile('simon.vcf'), 'BEGIN:VCARD', 'text/vcard; version=3.0');
    }
}
