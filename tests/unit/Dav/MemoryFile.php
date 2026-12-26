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
use DavServices\Dav\IFile;
use DavServices\Dav\IProperties;
use DavServices\Exception\Forbidden;
use DavServices\Exception\IHttpFailure;
use DavServices\Xml\Element;

/**
 * A file that lives in a string, for the tests of this layer.
 */
final class MemoryFile implements IFile, IMember, IProperties
{
    /**
     * The names of the last `properties()` call, so that a test can show the
     * node was not asked for what somebody had answered already.
     *
     * @var list<string>
     */
    public array $askedFor = [];

    /** Whether the last write arrived as a stream, which R-TREE-03 asks for. */
    public bool $wasWrittenFromAStream = false;

    /**
     * How often the entity tag has been worked out, so that a test can show
     * nothing was computed for a property nobody asked for.
     */
    public int $entityTagsGiven = 0;

    /**
     * How often the node was asked to change properties, so that a test can
     * show it was never asked after a refusal.
     */
    public int $patchesAsked = 0;

    /**
     * How often the content has been read, so that a test can show nothing
     * read a file to answer a question that did not need its content.
     */
    public int $readsAsked = 0;

    /** @var array<string, Element|string|null> */
    private array $properties = [];

    /**
     * The properties this file will not have changed, by name.
     *
     * @var array<string, int>
     */
    private array $propertyRefusals = [];

    /** Whether a change is reported at all, as a careless backend might not. */
    private bool $reportsWhatItChanged = true;

    /** Set where being deleted is to be refused. */
    private ?IHttpFailure $deletionRefusal = null;

    /** Set where being read is to be refused. */
    private ?IHttpFailure $readingRefusal = null;

    /** Set where being asked about at all is to be refused. */
    private ?IHttpFailure $propertyAnswer = null;

    private ?MemoryCollection $parent = null;

    public function __construct(
        private readonly string $name,
        private string $content = '',
    ) {
    }

    public function attachTo(MemoryCollection $parent): void
    {
        $this->parent = $parent;
    }

    /**
     * Refuses to go away — a locked file, or one the backend holds on to.
     */
    public function refuseDeletion(?IHttpFailure $refusal = null): self
    {
        $this->deletionRefusal = $refusal ?? new Forbidden(sprintf('"%s" is not to be deleted.', $this->name));

        return $this;
    }

    /**
     * Gives the file a property of its own, as a backend keeps a dead one.
     */
    public function withProperty(string $name, Element|string|null $value): self
    {
        $this->properties[$name] = $value;

        return $this;
    }

    /**
     * Will not answer about itself at all, as a backend does for a member that
     * is no longer its to describe: one that moved to another store names the
     * place with a {@see \DavServices\Exception\Redirect}.
     */
    public function refuseProperties(IHttpFailure $refusal): self
    {
        $this->propertyAnswer = $refusal;

        return $this;
    }

    public function propertyNames(): array
    {
        if ($this->propertyAnswer !== null) {
            throw $this->propertyAnswer;
        }

        return array_keys($this->properties);
    }

    public function properties(array $names): array
    {
        if ($this->propertyAnswer !== null) {
            throw $this->propertyAnswer;
        }

        $this->askedFor = $names;
        $found = [];

        foreach ($names as $name) {
            if (array_key_exists($name, $this->properties)) {
                $found[$name] = $this->properties[$name];
            }
        }

        return $found;
    }

    /**
     * Will not have that property changed, as a backend does that keeps a
     * property of its own or holds one read-only.
     */
    public function refuseProperty(string $name, int $status = 403): self
    {
        $this->propertyRefusals[$name] = $status;

        return $this;
    }

    /**
     * Says nothing about what it changed, as a careless backend might not.
     */
    public function saysNothingAboutChanges(): self
    {
        $this->reportsWhatItChanged = false;

        return $this;
    }

    public function patchProperties(array $mutations): array
    {
        $this->patchesAsked++;

        $statuses = [];
        $refused = false;

        foreach (array_keys($mutations) as $name) {
            $status = $this->propertyRefusals[$name] ?? 200;
            $refused = $refused || $status !== 200;
            $statuses[$name] = $status;
        }

        if ($refused) {
            // All of them or none (RFC 4918 §9.2).
            return $statuses;
        }

        foreach ($mutations as $name => $value) {
            if ($value === null) {
                unset($this->properties[$name]);
            } else {
                $this->properties[$name] = $value;
            }
        }

        return $this->reportsWhatItChanged ? $statuses : [];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function lastModified(): ?DateTimeImmutable
    {
        return null;
    }

    public function delete(): void
    {
        if ($this->deletionRefusal !== null) {
            throw $this->deletionRefusal;
        }

        $this->content = '';
        $this->parent?->remove($this->name);
    }

    /**
     * Will not be read, as a backend does whose storage has gone away under it.
     */
    public function refuseReading(?IHttpFailure $refusal = null): self
    {
        $this->readingRefusal = $refusal ?? new Forbidden(sprintf('"%s" is not to be read.', $this->name));

        return $this;
    }

    public function get(): string
    {
        $this->readsAsked++;

        if ($this->readingRefusal !== null) {
            throw $this->readingRefusal;
        }

        return $this->content;
    }

    public function put(mixed $content): string
    {
        $this->wasWrittenFromAStream = !is_string($content);
        $this->content = is_string($content) ? $content : (string) stream_get_contents($content);

        return $this->etag();
    }

    public function contentType(): string
    {
        return 'application/octet-stream';
    }

    public function contentLength(): int
    {
        return strlen($this->content);
    }

    public function etag(): string
    {
        $this->entityTagsGiven++;

        return '"' . md5($this->content) . '"';
    }
}
