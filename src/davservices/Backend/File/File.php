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

namespace DavServices\Backend\File;

use DateTimeImmutable;
use DavServices\Dav\IFile;
use RuntimeException;

/**
 * One file on a disc.
 *
 * The reference backend of R-BE-05: it is here to be read, copied and measured
 * against, **not to be run in production**. It knows nothing of locking
 * between processes, of quotas, or of what happens when two requests write to
 * one path at the same moment.
 *
 * Two things about it are worth more than they look, because every backend
 * written after this one will copy them.
 *
 * **Nothing is read into a string.** A file goes out as the handle it is
 * (R-TREE-02) and a write goes in the same way (R-TREE-03). A backend that
 * read a recording into memory to hand it over would be deciding, on behalf of
 * every server built on it, how large a file may be.
 *
 * **The entity tag is read out of the file**, and that is the one place where
 * this store spends what it could have saved. Size and time of change are
 * free, and a listing made of them opens nothing — but RFC 4918 §8.8 lets a
 * tag stand for one state of a URL and for no other, and that pair cannot
 * keep the promise for two writes inside one second. {@see self::etag()} has
 * the argument; what it costs is measured in
 * {@see \DavServices\Tests\Unit\Backend\File\ATagTwoStatesWouldShareTest}.
 */
final class File implements IFile
{
    /**
     * What a name says about what is in the file.
     *
     * A small table rather than `finfo`, which is an extension: a library that
     * needs one has decided something for everybody who uses it. What is not
     * in here is `application/octet-stream`, which is the honest answer to
     * "this server does not know".
     *
     * **A calendar body names its charset**, which RFC 5545 §3.1.4 makes a
     * duty of whoever sends one: "The 'charset' Content-Type parameter MUST be
     * used in MIME transports to specify the charset being used." §8.1
     * registers the type "for use as a MIME content type" and lists `charset`
     * among its parameters, so a body of it travelling over HTTP is where that
     * sentence applies. UTF-8 is the only charset this server could name:
     * §3.1.4's sentence before makes it the default of an iCalendar stream and
     * §8.1 deprecates every other one.
     *
     * 📌 **The examples of RFC 4791 do not settle it.** §5.3.2's `PUT` and
     * §7.10.1's answer both show a bare `Content-Type: text/calendar`, and an
     * example is no definition — while
     * {@see \DavServices\CalDav\Report\FreeBusyQuery} has written the
     * parameter on the one body it composes since it was written.
     *
     * 📌 **And `text/vcard` is left alone.** RFC 6350 §10.1 permits no other
     * encoding — "encodings other than UTF-8 [RFC3629] MUST NOT be used" — but
     * asks for no parameter and lists only `version` as an optional one.
     */
    private const TYPES = [
        'ics' => 'text/calendar; charset=utf-8',
        'ifb' => 'text/calendar; charset=utf-8',
        'vcf' => 'text/vcard',
        'txt' => 'text/plain',
        'html' => 'text/html',
        'css' => 'text/css',
        'js' => 'text/javascript',
        'json' => 'application/json',
        'xml' => 'application/xml',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'svg' => 'image/svg+xml',
        'zip' => 'application/zip',
    ];

    /**
     * @param string $location Where the file is on the disc
     * @param string $name What it is called inside its collection
     */
    public function __construct(
        private readonly string $location,
        private readonly string $name,
    ) {
    }

    /**
     * The name it has inside its collection, which is not the same thing as
     * where it lies on the disc: here the two agree, and a backend that stored
     * files under an identifier would keep them apart.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Where this file is on the disc, for a collection that can copy or move
     * it in one operation rather than through the server.
     */
    public function location(): string
    {
        return $this->location;
    }

    /**
     * The time the filesystem keeps, or nothing where the file has gone away
     * under the request.
     */
    public function lastModified(): ?DateTimeImmutable
    {
        $stat = $this->stat();

        return $stat === null ? null : new DateTimeImmutable('@' . $stat['mtime']);
    }

    /**
     * Removes the file. One that is already gone is no error: something else
     * has done what the client asked for.
     */
    public function delete(): void
    {
        if (is_file($this->location) && !unlink($this->location)) {
            throw new RuntimeException(sprintf('"%s" could not be removed.', $this->location)); // @codeCoverageIgnore
        }
    }

    /**
     * The open file, for the server to send from (R-TREE-02).
     *
     * A file that has gone away under the request is refused rather than
     * answered with nothing: an empty answer is what the client stores as the
     * truth about it.
     *
     * @throws RuntimeException If the file cannot be opened
     *
     * @return resource
     */
    public function get(): mixed
    {
        $stream = @fopen($this->location, 'rb');

        // Not an empty answer: a file that has gone away under the request is
        // a `500` the application can look into, where an empty one is stored
        // by the client as the truth.
        if ($stream === false) {
            throw new RuntimeException(sprintf('"%s" could not be opened.', $this->location));
        }

        return $stream;
    }

    /**
     * Writes what the client sent — a handle at a time where it sent a handle
     * (R-TREE-03), so that a file larger than this process's memory still
     * arrives whole.
     *
     * @param resource|string $content
     *
     * @throws RuntimeException If the file cannot be written
     */
    public function put(mixed $content): ?string
    {
        // @codeCoverageIgnoreStart
        // A disc that is full, a file somebody made read-only underneath. No
        // test can bring a filesystem into that state on every platform this
        // runs on, and a write that quietly failed would lose what a client
        // sent.
        $target = @fopen($this->location, 'wb');

        if ($target === false) {
            throw new RuntimeException(sprintf('"%s" could not be written.', $this->location));
        }
        // @codeCoverageIgnoreEnd

        if (is_string($content)) {
            fwrite($target, $content);
        } else {
            // Copied from one handle to the other, so that a file larger than
            // the memory this process has still arrives whole.
            stream_copy_to_stream($content, $target);
        }

        fclose($target);

        return $this->etag();
    }

    /**
     * What the name says is in the file. A filesystem keeps no type of its
     * own, so there is nothing else to go on — and there is always an answer,
     * because `application/octet-stream` is what "this server does not know"
     * is called.
     */
    public function contentType(): string
    {
        $extension = strtolower(pathinfo($this->name, PATHINFO_EXTENSION));

        return self::TYPES[$extension] ?? 'application/octet-stream';
    }

    /**
     * How long the file is, asked of the filesystem each time: another request
     * may have written to it since.
     */
    public function contentLength(): ?int
    {
        $stat = $this->stat();

        return $stat === null ? null : $stat['size'];
    }

    /**
     * A digest of the content: 128 bits of a sha256 of it, quoted, and
     * **strong**.
     *
     * RFC 4918 §8.8: "For any given URL, an 'ETag' value MUST NOT be reused
     * for different representations returned by GET." The size and the time
     * of change are what a filesystem answers at no cost, and they were what
     * this answered — but two writes inside one second that leave the length
     * alone are one pair, and the bullet above that one in §8.8 is the only
     * one allowed "the limits of timestamp resolution". A number this store
     * counted up itself would be no better: a card here is a file a person
     * may edit, and a write this store never saw cannot increment anything it
     * keeps.
     *
     * Strong is what the reading buys besides. §8.6 prefers strong tags and
     * notes that weak ones "cannot be used in If-Match headers" — the header
     * §7.2 sends a client to in order not to overwrite what it never saw.
     *
     * {@see \DavServices\Tests\Unit\Backend\File\ATagTwoStatesWouldShareTest}
     * argues the section and measures what the reading costs a listing.
     *
     * Nothing where the file has gone away under the request.
     */
    public function etag(): ?string
    {
        $digest = @hash_file('sha256', $this->location);

        return $digest === false ? null : sprintf('"%s"', substr($digest, 0, 32));
    }

    /**
     * What the filesystem says about the file now, or nothing where it is gone.
     *
     * Asked afresh every time, because **PHP keeps what it was told about a
     * path and a write through this very object does not change its mind**: a
     * file written a moment ago is reported with the length it had before,
     * which a client then stores as the truth. One call answers both questions
     * at once, so a length and a time reported together are of one moment.
     *
     * @return array{mtime: int, size: int}|null
     */
    private function stat(): ?array
    {
        clearstatcache(true, $this->location);

        $stat = @stat($this->location);

        return $stat === false ? null : ['mtime' => $stat['mtime'], 'size' => $stat['size']];
    }
}
