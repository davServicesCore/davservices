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

namespace DavServices\Dav\Event;

use DavServices\Dav\IFile;
use DavServices\Event\Event;
use DavServices\Http\Request;
use RuntimeException;

/**
 * Raised when a `GET` or `HEAD` has found its file and is about to describe
 * it: **which representation of that file goes out**.
 *
 * This is content negotiation's seam. RFC 9110 §3.2 calls what a client
 * fetches a representation rather than the resource itself, and §12 lets more
 * than one stand for the same resource: CardDAV asks for exactly that, where
 * §5.1.1 of RFC 6352 tells a client to use "the Accept request header defined
 * in Section 14.1 of [RFC2616]" to say which version of a card it can read.
 *
 * **A listener substitutes a file, not an answer.** What it hands over is
 * described, conditioned and ranged by the same code as the stored one, so a
 * converted card still answers a `Range`, still drops its body for a `HEAD`,
 * and is still weighed against `If-None-Match` — as its own representation,
 * which is what §8.8.3 ties an entity tag to. A plugin that answered here
 * instead would have to build all of that again, and would get one of the
 * three wrong.
 *
 * **It is raised before the preconditions are weighed**, for the same reason:
 * the conditions belong to the representation that is going out, not to the
 * one that happened to be stored.
 */
final class RepresentationRequested extends Event
{
    private ?IFile $representation = null;

    public function __construct(
        private readonly Request $request,
        private readonly IFile $file,
        private readonly string $path,
    ) {
    }

    /**
     * The request being answered, which is what an `Accept` arrives in.
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * The file as the tree holds it.
     */
    public function file(): IFile
    {
        return $this->file;
    }

    /**
     * Where it hangs, which is how a listener tells whether the rule it keeps
     * applies to this resource at all.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Sends this instead of the stored file.
     *
     * **A second listener is a mistake in the wiring**, and it is said out
     * loud rather than settled by whichever was registered first: one resource
     * gets one representation, and a server that picked between two by
     * accident of order would hand the same client a different answer each
     * time its plugins were wired in another sequence.
     *
     * @throws RuntimeException If another listener has already offered one
     */
    public function answerWith(IFile $representation): void
    {
        if ($this->representation !== null) {
            throw new RuntimeException(sprintf(
                'Two listeners offer a representation of "%s"; only one can go out.',
                $this->path,
            ));
        }

        $this->representation = $representation;
    }

    /**
     * What a listener offered, or null where none has — in which case the
     * stored file is the representation.
     */
    public function representation(): ?IFile
    {
        return $this->representation;
    }
}
