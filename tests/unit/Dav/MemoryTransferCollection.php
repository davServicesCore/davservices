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

use DavServices\Dav\ICopyTarget;
use DavServices\Dav\IFile;
use DavServices\Dav\IMoveTarget;
use DavServices\Dav\INode;

/**
 * A collection that can take a node over itself (R-TREE-06).
 *
 * The bargain of `ICopyTarget` and `IMoveTarget`: a backend that can rename a
 * row or a directory in one operation says so, and the server does not walk
 * the tree node by node. Saying no is not a failure — it hands the work back —
 * so this double can do either on demand.
 */
final class MemoryTransferCollection extends MemoryCollection implements ICopyTarget, IMoveTarget
{
    /** @var list<string> The names it was asked to copy in */
    public array $copiedIn = [];

    /** @var list<string> The names it was asked to move in */
    public array $movedIn = [];

    /** Whether it does the work itself or hands it back to the server. */
    private bool $doesItItself = true;

    /** Whether it makes a collection of a file it takes over. */
    private bool $makesACollection = false;

    /** What it stores instead of the file's own content, where not that. */
    private ?string $writesInstead = null;

    /**
     * Hands the work back, as a backend does that cannot see the source.
     */
    public function handsItBack(): self
    {
        $this->doesItItself = false;

        return $this;
    }

    /**
     * Takes a file over and makes a collection of it, as a backend does that
     * has misunderstood its own contract.
     *
     * `ICopyTarget` and `IMoveTarget` promise the server that the backend can
     * do the work; nothing in either says what it ends up with, so a caller
     * that reads the destination afterwards has to be written for this.
     */
    public function makesACollectionOfAFile(): self
    {
        $this->makesACollection = true;

        return $this;
    }

    /**
     * And takes it over to store something else, which is the same surprise
     * one layer down: a file is there, and what it holds is not what was sent.
     */
    public function writesSomethingElse(string $content): self
    {
        $this->writesInstead = $content;

        return $this;
    }

    public function copyInto(string $name, string $sourcePath, INode $source): bool
    {
        $this->copiedIn[] = $name;

        if (!$this->doesItItself) {
            return false;
        }

        $this->add($this->likeness($name, $source));

        return true;
    }

    public function moveInto(string $name, string $sourcePath, INode $source): bool
    {
        $this->movedIn[] = $name;

        if (!$this->doesItItself) {
            return false;
        }

        $this->add($this->likeness($name, $source));
        $source->delete();

        return true;
    }

    /**
     * What the backend would have made of it, near enough for a test.
     */
    private function likeness(string $name, INode $source): IMember
    {
        if (!$source instanceof IFile || $this->makesACollection) {
            return new MemoryCollection($name);
        }

        if ($this->writesInstead !== null) {
            return new MemoryFile($name, $this->writesInstead);
        }

        $content = $source->get();

        return new MemoryFile($name, is_string($content) ? $content : (string) stream_get_contents($content));
    }
}
