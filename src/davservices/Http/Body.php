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

namespace DavServices\Http;

use DavServices\Exception\PayloadTooLarge;

/**
 * The body of one message, readable as often as it is needed.
 *
 * What arrives from a client is a stream that is gone once it has been read,
 * while a request passes through a chain of plugins that each want to look at
 * it. The body is therefore copied into `php://temp` the first time somebody
 * asks for it: small bodies stay in memory, larger ones are moved to disk by
 * PHP itself, and every reader gets the whole of it from the beginning.
 *
 * The copy is made on demand rather than up front, because most requests —
 * `GET`, `HEAD`, `OPTIONS`, `DELETE`, `PROPFIND` with an empty body — never
 * read one, and copying what nobody reads is work for nothing.
 *
 * **No reader takes more than it asked for.** The copy grows to what the
 * reader wanted and no further, and the source is kept until it has nothing
 * more to give, so a later reader carries on where the one before it stopped.
 * That is what lets a ceiling mean something (R-HTTP-12): an oversized body is
 * refused with one byte more than it was allowed in hand, rather than with the
 * whole of it stored — and the question whether anything was sent at all is
 * answered by a single byte.
 *
 * PHP reports a failed stream operation as `false`. A body that cannot be read
 * is an empty body here, and the request it belongs to is refused by whichever
 * handler needed it — there is nothing this class could do about a source that
 * has gone away mid-request.
 */
final class Body
{
    /** What `php://temp` keeps in memory before it moves the buffer to disk. */
    public const DEFAULT_MEMORY_LIMIT = 2_097_152;

    /** @var resource|string|null Dropped once it has nothing more to give. */
    private mixed $source;

    /** @var resource|null The copy every reader is served from. */
    private mixed $buffer = null;

    /** How much of the source the buffer holds, counted while it is taken. */
    private int $size = 0;

    /** Kept so that a body refused once is refused again rather than served short. */
    private ?PayloadTooLarge $refusal = null;

    /**
     * @param resource|string|null $source What the message arrived with
     * @param int $memoryLimit Bytes to hold in memory before
     *                         the buffer moves to disk
     */
    public function __construct(mixed $source = null, private readonly int $memoryLimit = self::DEFAULT_MEMORY_LIMIT)
    {
        $this->source = $source;
    }

    /**
     * The whole body, rewound and ready to be read again afterwards.
     *
     * **Impure, and that is the point.** The first call draws the source into
     * the buffer and every call rewinds it, so two calls are two different
     * events however alike their answers look. A reader that assumed
     * otherwise would conclude that reading a body twice cannot be worth
     * testing — which is the one thing this class exists to make true.
     *
     * @param int|null $maximumBytes The ceiling this reader applies, or null
     *                               for none. An upload is read as a stream,
     *                               and R-HTTP-12 gives it a ceiling of its
     *                               own, so the stream has to be able to
     *                               carry one as well.
     *
     * @throws PayloadTooLarge If the body is longer than the ceiling, or if an
     *                         earlier read refused it
     *
     * @return resource
     *
     * @phpstan-impure
     */
    public function stream(?int $maximumBytes = null): mixed
    {
        $buffer = $this->buffered($maximumBytes);
        rewind($buffer);

        return $buffer;
    }

    /**
     * The whole body as a string.
     *
     * @param int|null $maximumBytes The ceiling this reader applies, or null
     *                               for none. R-HTTP-12 gives XML bodies and
     *                               uploads ceilings of their own, so it
     *                               belongs to the read rather than to the body.
     *
     * @throws PayloadTooLarge If the body is longer than the ceiling
     *
     * @phpstan-impure See {@see self::stream()}: the first call fills the
     *                 buffer, and every call moves the file pointer
     */
    public function contents(?int $maximumBytes = null): string
    {
        $buffer = $this->buffered($maximumBytes);
        rewind($buffer);

        return (string) stream_get_contents($buffer);
    }

    /**
     * Is there nothing to read?
     *
     * A `PROPFIND` without a body means `allprop` (RFC 4918 §9.1), so nearly
     * every request is asked this — and RFC 4918 §8.4 asks it of every one:
     * "Servers MUST examine all requests for a body, even when a body was not
     * expected."
     *
     * **One byte answers it**, and the question takes no more than that. A
     * ceiling has no part in it: §8.4's own answer for a body that would be
     * ignored is the `415` it names, which is a different refusal from the
     * `413` for a body too large to read — so a question that refused would
     * turn the one into the other. What the byte costs is kept, and the
     * reader that comes next carries on behind it.
     *
     * @throws PayloadTooLarge If an earlier read refused the body
     */
    public function isEmpty(): bool
    {
        $this->draw(1, $this->opened());

        return $this->size === 0;
    }

    /**
     * The buffer, holding the body as far as this reader needs it.
     *
     * @throws PayloadTooLarge
     *
     * @return resource
     */
    private function buffered(?int $maximumBytes): mixed
    {
        $buffer = $this->opened();

        $this->draw($maximumBytes === null ? null : $maximumBytes + 1, $buffer);
        $this->refuseIfTooLong($maximumBytes, $buffer);

        return $buffer;
    }

    /**
     * The buffer, opened on the first call and the same one afterwards.
     *
     * @throws PayloadTooLarge If a reader before this one refused the body
     *
     * @return resource
     */
    private function opened(): mixed
    {
        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        /** @var resource $buffer */
        $buffer = $this->buffer ?? fopen('php://temp/maxmemory:' . $this->memoryLimit, 'r+b');

        return $this->buffer = $buffer;
    }

    /**
     * Takes from the source until the buffer holds what was wanted, or until
     * the source has nothing more to give.
     *
     * Storing the whole of an oversized body only to refuse it afterwards
     * would spend exactly the memory and the disk that the ceiling is there to
     * protect, and one byte past it is all it takes to know. So the source is
     * kept rather than spent in one go: what is wanted is counted from what
     * the buffer already holds, and the take begins at the end of it.
     *
     * @param int|null $wanted What the buffer should hold afterwards, or null
     *                         for the whole of the source
     * @param resource $buffer
     */
    private function draw(?int $wanted, mixed $buffer): void
    {
        $source = $this->source;

        if ($source === null || ($wanted !== null && $this->size >= $wanted)) {
            return;
        }

        $missing = $wanted === null ? null : $wanted - $this->size;

        fseek($buffer, 0, SEEK_END);

        if (is_string($source)) {
            $taken = substr($source, $this->size, $missing);
            $drawn = strlen($taken);

            fwrite($buffer, $taken);
        } else {
            $copied = $missing === null
                ? stream_copy_to_stream($source, $buffer)
                : stream_copy_to_stream($source, $buffer, $missing);

            // PHP reports a failed copy as `false`, and a source that has gone
            // away mid-request has nothing more to give.
            if ($copied === false) {
                $this->source = null;

                return;
            }

            $drawn = $copied;
        }

        $this->size += $drawn;

        if ($missing === null || $drawn < $missing) {
            $this->source = null;
        }
    }

    /**
     * @param resource $buffer Closed on refusal, since nothing will ever be
     *                         served from it
     *
     * @throws PayloadTooLarge
     */
    private function refuseIfTooLong(?int $maximumBytes, mixed $buffer): void
    {
        if ($maximumBytes === null || $this->size <= $maximumBytes) {
            return;
        }

        $this->refusal = new PayloadTooLarge(
            sprintf('The body is longer than the %d bytes this request may carry.', $maximumBytes),
        );

        fclose($buffer);
        $this->buffer = null;

        throw $this->refusal;
    }
}
