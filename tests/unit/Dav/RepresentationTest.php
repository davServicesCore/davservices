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

namespace DavServices\Tests\Unit\Dav;

use DateTimeImmutable;
use DavServices\Dav\Representation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 9110 §8.8.3 and §3.2.
 *
 * **What goes out is described by the representation, what it is by the file.**
 * The octets, their media type and their length are this object's own; the
 * name, the time it last changed and the two ways of changing it belong to the
 * file behind it.
 *
 * **It carries no entity tag.** §8.8.3 makes the field "the current entity
 * tag for the selected representation", one way of having several being
 * "content negotiation resulting in multiple representations being valid at
 * the same time"; the stored tag describes the stored octets, so answering
 * with it would have the next `If-None-Match` answered `304` for a body the
 * client never had.
 *
 * **Its length is its own**, because a conversion is longer or shorter than
 * what it was made from — and a `Content-Length` borrowed from the file would
 * cut the body off or leave the client waiting.
 */
#[CoversClass(Representation::class)]
final class RepresentationTest extends TestCase
{
    private const MADE = "BEGIN:VCARD\r\nVERSION:3.0\r\nEND:VCARD\r\n";

    public function testHandsOverTheOctetsItWasMadeWith(): void
    {
        self::assertSame(self::MADE, $this->representation()->get());
    }

    public function testSaysWhatTheOctetsAre(): void
    {
        self::assertSame('text/vcard; version=3.0', $this->representation()->contentType());
    }

    /**
     * Not the length of what it was made from: the stored card is 4.0 and
     * longer than the 3.0 made of it.
     */
    public function testMeasuresItself(): void
    {
        self::assertSame(strlen(self::MADE), $this->representation()->contentLength());
    }

    /**
     * §8.8.3: the stored tag is about the stored octets, and these are not
     * those.
     */
    public function testCarriesNoEntityTagAtAll(): void
    {
        $file = new MemoryFile('simon.vcf', 'stored');
        $representation = new Representation($file, self::MADE, 'text/vcard');

        self::assertNotSame($file->etag(), $representation->etag());
        self::assertNull($representation->etag());
    }

    /**
     * A representation is not a second member of the collection.
     */
    public function testIsKnownByTheNameOfTheFileItStandsFor(): void
    {
        self::assertSame('simon.vcf', $this->representation()->name());
    }

    /**
     * `Last-Modified` is about the resource rather than about the conversion:
     * what was made of a file is as old as the file.
     */
    public function testIsAsOldAsTheFileItWasMadeFrom(): void
    {
        $when = new DateTimeImmutable('2026-12-26 11:00:00');
        $file = new StreamFile('simon.vcf', 'stored', lastModified: $when);

        self::assertSame($when, (new Representation($file, self::MADE, 'text/vcard'))->lastModified());
    }

    /**
     * **A write through a view means the file.** Keeping the content here
     * instead would leave the store unchanged and tell the client otherwise.
     */
    public function testWritesThroughToTheFile(): void
    {
        $file = new MemoryFile('simon.vcf', 'stored');
        $written = $this->representation($file)->put('written');

        self::assertSame('written', $file->get());
        self::assertSame($file->etag(), $written);
    }

    public function testDeletesTheFileItStandsFor(): void
    {
        $collection = new MemoryCollection('work');
        $file = new MemoryFile('simon.vcf', 'stored');

        $collection->add($file);

        $this->representation($file)->delete();

        self::assertSame([], $collection->children());
    }

    private function representation(?MemoryFile $file = null): Representation
    {
        return new Representation(
            $file ?? new MemoryFile('simon.vcf', "BEGIN:VCARD\r\nVERSION:4.0\r\nEND:VCARD\r\n"),
            self::MADE,
            'text/vcard; version=3.0',
        );
    }
}
