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

namespace DavServices\Tests\Unit\Acl;

use DateTimeImmutable;
use DavServices\Dav\INode;
use DavServices\Dav\IResourceType;
use DavServices\Tests\Unit\Dav\IMember;
use DavServices\Tests\Unit\Dav\MemoryCollection;

/**
 * A principal a deployment brought along, and not this library's own.
 *
 * RFC 3744 §4 says what makes a resource a principal, and it says it about
 * what the resource **reports**, not about what class it is: "a principal
 * MUST report the DAV:principal XML element in the value of the
 * DAV:resourcetype property". So a deployment that keeps its people in a
 * backend of its own and hangs its own node in the tree has principals, and
 * §8.1.1's `DAV:recognized-principal` has to recognise them.
 *
 * This double exists to say that out loud: it is no `Acl\Principal`, it has
 * no `PrincipalInfo` behind it, and it answers nothing but its resource type.
 */
final class APrincipalOfItsOwn implements IMember, INode, IResourceType
{
    public function __construct(private readonly string $name)
    {
    }

    public function attachTo(MemoryCollection $parent): void
    {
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
    }

    /**
     * @return list<string>
     */
    public function resourceTypes(): array
    {
        return ['{DAV:}principal'];
    }
}
