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

namespace DavServices\Tests\Unit\Backend\File;

use DavServices\Backend\File\CalendarBackend;
use DavServices\Backend\File\CardBackend;
use DavServices\Backend\File\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * One entity tag may never stand for two states of one URL, and all three
 * stores this library ships on a filesystem used to let it.
 *
 * ## What RFC 4918 §8.8 says, and what it is careful not to say
 *
 * The section lists two rules a server "must ensure" whenever an operation
 * touches the URL namespace, and the difference between the two is this whole
 * chunk:
 *
 * > o For any given URL, the "Last-Modified" value MUST increment every time
 * >   the representation returned upon GET changes (within the limits of
 * >   timestamp resolution).
 * >
 * > o For any given URL, an "ETag" value MUST NOT be reused for different
 * >   representations returned by GET.
 *
 * The first rule is given a clause for the clock. The second is not. The
 * resolution of a timestamp was in the authors' hands one line earlier and
 * they did not reach for it again, so "this filesystem counts in whole
 * seconds" is an excuse the first rule makes and the second refuses. It is
 * also the excuse all three stores here were living on.
 *
 * §8.8 then names one of the cases below outright:
 *
 * > Note that these considerations also apply to specific use cases, such as
 * > using PUT to create a new resource at a URL that has been mapped before,
 * > but has been deleted since then.
 *
 * ## What was measured before anything was changed
 *
 * On `770fd1b`, one URL per store, two representations of the same length,
 * both changes inside one second:
 *
 * | asked of | first state | second state | marked weak |
 * | --- | --- | --- | --- |
 * | `File\File` | `W/"6553f100-4"` | `W/"6553f100-4"` | yes |
 * | `File\CardBackend` | `"6553f100-1a"` | `"6553f100-1a"` | **no** |
 * | `File\CalendarBackend` | `"6553f100-23"` | `"6553f100-23"` | **no** |
 *
 * Two more, both straight out of the RFC and both on `File\File`:
 *
 * - §8.6's SHOULD NOT. The body unchanged, byte for byte, and only the clock
 *   moved on: `W/"6553f100-9"` became `W/"6553ff10-9"`.
 * - §8.8's note above. The file deleted and another representation of the
 *   same length written to the URL in the same second: `W/"6553f100-4"`
 *   twice.
 *
 * ## What this overrules
 *
 * `File\File` said of itself: "**The entity tag is made without reading the
 * file.** Size and time of change are what a filesystem answers at no cost
 * […] The tag is weak because that is the truth about it". The first half is
 * true and the conclusion does not follow from it. §8.8 forbids the reuse
 * **outright**, and a `W/` is a label on the answer rather than an answer:
 * §8.6 is what the label costs —
 *
 * > Strong ETags are much more useful for authoring use cases than weak
 * > ETags […] Note also that weak ETags have certain restrictions in HTTP,
 * > e.g., these cannot be used in If-Match headers.
 *
 * — so a store marking its tags weak has not only kept the collision, it has
 * put its clients outside the one header §8.6 and §7.2 send them to in order
 * to avoid the lost update. R-HTTP-08 asks for strong tags in the same words.
 *
 * The two CalDAV and CardDAV stores were in a worse place still. Both mark
 * their tags **strong** — RFC 4791 §5.3.4 and RFC 6352 §6.3.2.3 each make
 * `DAV:getetag` a MUST and a *strong* entity tag on every object — and both
 * made that tag out of the clock. A client was being told the comparison was
 * exact about a value that could not tell two cards apart.
 *
 * And §8.6 names what a tag is, which decides where it has to come from:
 *
 * > The ETag represents the state of the body or contents of the resource.
 *
 * ## Why the content, and not a number the store keeps
 *
 * The one other way to a tag that cannot repeat is a revision the store
 * counts up on every write. A database-backed store should do exactly that,
 * and the class notes have said so all along. **This family of stores cannot**
 * — not because it would be hard, but because of what they are for: a card
 * here is "a file a person can read with `cat`", an address book is a
 * directory somebody may unpack a backup into, and a write the store never
 * saw cannot increment anything the store keeps. A counter would be a tag
 * that repeats the moment anybody touches the directory, which is the one
 * thing these stores invite them to do.
 *
 * A digest of the content repeats for nobody, whoever wrote the file and
 * whether or not the server ever heard about it.
 *
 * ## What it costs, measured rather than feared
 *
 * 200 files, warm cache, the middle of seven runs each, this machine:
 *
 * | files of | the directory entry alone | a sha256 of each |
 * | --- | --- | --- |
 * | 2 KB — a card, an event | 8.79 ms | 9.09 ms |
 * | 20 KB — a long recurrence | 13.00 ms | 27.08 ms |
 * | 200 KB — a document store | 8.15 ms | 164.09 ms |
 *
 * At the size these stores are for, the digest disappears into the cost of
 * walking the directory; a store of large files pays for it in earnest. That
 * is the price of a MUST, and it is paid where it is due: a listing that
 * reads is slower, a tag that repeats is wrong. R-BE-02 is untouched by it —
 * it asks that the *cuts* make N+1 queries avoidable, and one call still
 * answers a whole collection.
 *
 * The shape is not invented here: 32 hex digits of a sha256, which is what
 * this library's other implementation of the same contract
 * ({@see \DavServices\Tests\Unit\Backend\MemoryCardBackend}) has answered
 * from the beginning.
 */
#[CoversClass(CalendarBackend::class)]
#[CoversClass(CardBackend::class)]
#[CoversClass(File::class)]
final class ATagTwoStatesWouldShareTest extends TestCase
{
    /**
     * The one second §8.8 is about. Every write in this class is pinned to
     * it, because a case that let the clock run would go green whenever two
     * writes fell either side of a tick — green by luck, which is the one
     * kind of green that proves nothing.
     */
    private const ONE_SECOND = 1_700_000_000;

    private const CARD = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:a-1\r\nFN:%s\r\nEND:VCARD\r\n";

    private const OBJECT = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:a-1\r\nDTSTAMP:20261209T100000Z\r\nSUMMARY:%s\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    private string $root = '';

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/davservices-tags-' . bin2hex(random_bytes(8));
        $parts = ['', '/files', '/cards', '/cards/alice', '/cards/alice/work', '/calendars', '/calendars/alice', '/calendars/alice/work'];

        foreach ($parts as $part) {
            if (!mkdir($root . $part) && !is_dir($root . $part)) {
                self::fail(sprintf('The test could not make "%s".', $root . $part));
            }
        }

        $this->root = $root;
    }

    protected function tearDown(): void
    {
        self::removeEverythingUnder($this->root);
    }

    /**
     * §8.8's second bullet on the plain file store: two representations of
     * one URL, of one length, inside one second.
     */
    public function testAFileNeverAnswersOneTagForTwoRepresentations(): void
    {
        $file = new File($this->root . '/files/work.ics', 'work.ics');

        $file->put('AAAA');
        self::asIfTheClockHadNotMoved($file->location());
        $first = $file->etag();

        $file->put('BBBB');
        self::asIfTheClockHadNotMoved($file->location());

        self::assertNotNull($first);
        self::assertNotSame($first, $file->etag());
    }

    /**
     * The same of the card store, whose tag RFC 6352 §6.3.2.3 makes a strong
     * one: "The DAV:getetag property MUST be defined and set to a strong
     * entity tag on all address object resources."
     */
    public function testTwoCardsOfOneLengthNeverShareATag(): void
    {
        $cards = new CardBackend($this->root . '/cards');
        $location = $this->root . '/cards/alice/work/alice.vcf';
        [$ann, $bob] = self::twoStatesOfOneLength(self::CARD);

        $cards->put('alice', 'work', 'alice.vcf', $ann);
        self::asIfTheClockHadNotMoved($location);
        $first = $cards->card('alice', 'work', 'alice.vcf')?->etag();

        $cards->put('alice', 'work', 'alice.vcf', $bob);
        self::asIfTheClockHadNotMoved($location);
        $second = $cards->card('alice', 'work', 'alice.vcf')?->etag();

        self::assertNotNull($first);
        self::assertNotSame($first, $second);
    }

    /**
     * And of the calendar store, where RFC 4791 §5.3.4 says the same and says
     * what the tag is for: a client compares the one a `PUT` answered with
     * the one a `PROPFIND` reports "and know that if they are equal, then the
     * calendar object resource on the server has not been changed".
     */
    public function testTwoCalendarObjectsOfOneLengthNeverShareATag(): void
    {
        $calendars = new CalendarBackend($this->root . '/calendars');
        $location = $this->root . '/calendars/alice/work/meeting.ics';
        [$ann, $bob] = self::twoStatesOfOneLength(self::OBJECT);

        $calendars->put('alice', 'work', 'meeting.ics', $ann);
        self::asIfTheClockHadNotMoved($location);
        $first = $calendars->object('alice', 'work', 'meeting.ics')?->etag();

        $calendars->put('alice', 'work', 'meeting.ics', $bob);
        self::asIfTheClockHadNotMoved($location);
        $second = $calendars->object('alice', 'work', 'meeting.ics')?->etag();

        self::assertNotNull($first);
        self::assertNotSame($first, $second);
    }

    /**
     * §8.6, the other way round: "a WebDAV server SHOULD NOT change the ETag
     * (or the Last-Modified time) for a resource that has an unchanged body
     * and location."
     *
     * A backup restored, an archive unpacked over the file, a plain `touch`:
     * the body is the same byte for byte and only the clock has moved. A tag
     * made of the clock moves with it, and every client holding that file
     * throws away a copy that was never stale.
     *
     * `Last-Modified` does move here, and that is §8.8's first bullet rather
     * than a gap left behind: the filesystem's time of change is all this
     * store knows about when the file was written, and a store that keeps no
     * copy of the body cannot tell a touch from a write. Of the two things
     * §8.6 would have stand still, the tag is the one that can.
     */
    public function testATagStandsStillWhenOnlyTheClockMoved(): void
    {
        $file = new File($this->root . '/files/work.ics', 'work.ics');

        $file->put('a meeting');
        self::asIfTheClockHadNotMoved($file->location());
        $before = $file->etag();

        touch($file->location(), self::ONE_SECOND + 3_600);
        clearstatcache(true, $file->location());

        self::assertNotNull($before);
        self::assertSame($before, $file->etag());
        self::assertSame(self::ONE_SECOND + 3_600, $file->lastModified()?->getTimestamp());
    }

    /**
     * The case §8.8 names itself: a URL that was mapped, deleted, and mapped
     * again by a `PUT` — with another representation of the same length, in
     * the same second.
     */
    public function testAUrlThatWasDeletedAndWrittenAgainGetsAnotherTag(): void
    {
        $file = new File($this->root . '/files/notes.txt', 'notes.txt');

        $file->put('AAAA');
        self::asIfTheClockHadNotMoved($file->location());
        $first = $file->etag();

        $file->delete();

        $file->put('BBBB');
        self::asIfTheClockHadNotMoved($file->location());

        self::assertNotNull($first);
        self::assertNotSame($first, $file->etag());
    }

    /**
     * §8.8 binds its rule to one URL at a time — "For any given URL" — so two
     * URLs holding the same bytes are free to answer one tag, and here they
     * do, however far apart their clocks stand.
     *
     * That freedom is what answers the section's practical bullet, which has
     * a server "re-assign 'ETag' values" for everything a namespace operation
     * touched "unless the server allocates entity tags in a way so that they
     * are unique across the whole URL namespace managed by the server". A tag
     * made of the content needs re-assigning after no operation at all: it
     * travels with the bytes a `COPY` or a `MOVE` carries, and a URL can only
     * be handed a tag it has worn before together with the bytes it wore it
     * for.
     */
    public function testTwoNamesForOneContentAnswerOneTag(): void
    {
        $file = new File($this->root . '/files/work.ics', 'work.ics');
        $copy = new File($this->root . '/files/copy.ics', 'copy.ics');

        $file->put('a meeting');
        $copy->put('a meeting');

        self::asIfTheClockHadNotMoved($file->location());
        touch($copy->location(), self::ONE_SECOND + 3_600);
        clearstatcache(true, $copy->location());

        self::assertNotNull($file->etag());
        self::assertSame($file->etag(), $copy->etag());
    }

    /**
     * One shape for all three stores, asserted against the digest rather than
     * against a pattern: a tag is what a client stores and comes back with,
     * so the shape is something clients can see, and a hand that changed it
     * should pay for it with a red test.
     */
    public function testTheTagIsTheDigestOfTheContentAndNothingElse(): void
    {
        $cards = new CardBackend($this->root . '/cards');
        $calendars = new CalendarBackend($this->root . '/calendars');
        [$card] = self::twoStatesOfOneLength(self::CARD);
        [$object] = self::twoStatesOfOneLength(self::OBJECT);

        $file = new File($this->root . '/files/work.ics', 'work.ics');

        self::assertSame(self::digestOf('a meeting'), $file->put('a meeting'));
        self::assertSame(self::digestOf($card), $cards->put('alice', 'work', 'alice.vcf', $card));
        self::assertSame(self::digestOf($object), $calendars->put('alice', 'work', 'meeting.ics', $object));
    }

    /**
     * The shape, spelled out where a reader can see it: 128 bits of a sha256
     * of the bytes, quoted, and with no `W/` in front of it.
     */
    private static function digestOf(string $content): string
    {
        return '"' . substr(hash('sha256', $content), 0, 32) . '"';
    }

    /**
     * Puts the file's clock back to where it stood before the write, which is
     * where it would have stood anyway had both writes fallen inside one
     * second — and asserts that it went back, because a `touch` that failed
     * would hand every case here a green it had not earned.
     */
    private static function asIfTheClockHadNotMoved(string $location): void
    {
        touch($location, self::ONE_SECOND);
        clearstatcache(true, $location);

        self::assertSame(self::ONE_SECOND, filemtime($location));
    }

    /**
     * One resource twice, differing in one place and not in length: the pair
     * §8.8 is about. Built from a single pattern so that the two can only be
     * of one length, and asserted all the same — a later hand editing the
     * pattern would otherwise take the point out of three cases without one
     * of them going red.
     *
     * @return array{string, string}
     */
    private static function twoStatesOfOneLength(string $pattern): array
    {
        $first = sprintf($pattern, 'Ann');
        $second = sprintf($pattern, 'Bob');

        self::assertNotSame($first, $second);
        self::assertSame(strlen($first), strlen($second));

        return [$first, $second];
    }

    private static function removeEverythingUnder(string $directory): void
    {
        $entries = glob($directory . '/*');

        foreach ($entries === false ? [] : $entries as $entry) {
            is_dir($entry) ? self::removeEverythingUnder($entry) : unlink($entry);
        }

        rmdir($directory);
    }
}
