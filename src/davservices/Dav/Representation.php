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

namespace DavServices\Dav;

use DateTimeImmutable;
use DavServices\Exception\Forbidden;

/**
 * One file seen in another form: the octets of a representation that was made
 * rather than stored.
 *
 * {@see Event\RepresentationRequested} is where one of these is offered, and
 * everything a `GET` does afterwards it does to this: the length, the media
 * type and the entity tag describe what goes out, while the name, the time and
 * the two ways of changing it belong to the file behind it and are passed
 * straight through.
 *
 * **It carries no entity tag.** RFC 9110 §8.8.3 makes the field "the current
 * entity tag for the selected representation", and names this very case among
 * the reasons there are several to select from: "content negotiation resulting
 * in multiple representations being valid at the same time". The stored tag
 * describes the stored octets. Answering
 * with it would tell a client that the converted body it is holding is the one
 * the server would send again for that tag — and the next request with an
 * `If-None-Match` would be answered `304` for a representation it never had.
 * A backend that cannot say has null to say, which is what every caller here
 * already copes with.
 *
 * **Its length is its own.** A conversion is longer or shorter than what it
 * came from, and a `Content-Length` taken from the file behind it would cut a
 * body off or leave a client waiting for octets that never come.
 */
final class Representation implements IFile
{
    /**
     * @param IFile $file The file this is a representation of
     * @param string $content The octets that go out
     * @param string $contentType What they are
     */
    public function __construct(
        private readonly IFile $file,
        private readonly string $content,
        private readonly string $contentType,
    ) {
    }

    /**
     * The octets, which are already in memory: whoever made them had to hold
     * them to make them.
     */
    public function get(): string
    {
        return $this->content;
    }

    /**
     * Writes to the file this stands for.
     *
     * A representation is a way of reading, not a second place to keep
     * something. A caller that writes through it means the file, and silently
     * keeping the content here instead would leave the store unchanged and the
     * client told otherwise.
     *
     * @param resource|string $content
     *
     * @throws Forbidden If the file will not be written
     */
    public function put(mixed $content): ?string
    {
        return $this->file->put($content);
    }

    /**
     * What these octets are, `version` parameter and all.
     */
    public function contentType(): string
    {
        return $this->contentType;
    }

    /**
     * How long they are, which is known exactly.
     */
    public function contentLength(): int
    {
        return strlen($this->content);
    }

    /**
     * Nothing, for the reason the class says.
     */
    public function etag(): ?string
    {
        return null;
    }

    /**
     * The name of the file this stands for: a representation is not a second
     * member of the collection.
     */
    public function name(): string
    {
        return $this->file->name();
    }

    /**
     * When the file last changed. What was made of it is as old as what it was
     * made from, and `Last-Modified` is about the resource rather than the
     * conversion.
     */
    public function lastModified(): ?DateTimeImmutable
    {
        return $this->file->lastModified();
    }

    /**
     * Removes the file this stands for, for the reason {@see self::put()}
     * gives.
     *
     * @throws Forbidden If the file will not be removed
     */
    public function delete(): void
    {
        $this->file->delete();
    }
}
