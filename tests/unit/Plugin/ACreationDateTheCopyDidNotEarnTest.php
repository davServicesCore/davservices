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

namespace DavServices\Tests\Unit\Plugin;

use DavServices\Dav\Event\AfterCopy;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\DeadProperties;
use DavServices\Tests\Unit\Backend\MemoryPropertyStorage;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\StreamFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **Two properties of one section, and opposite rules for the same method.**
 * RFC 4918 §15.2, of `DAV:displayname`:
 *
 * > COPY/MOVE behavior: This property value SHOULD be preserved in COPY and
 * > MOVE operations.
 *
 * and §15.1, of `DAV:creationdate`:
 *
 * > COPY/MOVE behavior: This property value SHOULD be kept during a MOVE
 * > operation, but is normally re-initialized when a resource is created with
 * > a COPY. **It should not be set in a COPY.**
 *
 * §15's preamble says these lines mean what they say here — "COPY and MOVE
 * behavior refers to local COPY and MOVE operations" — and §9.8.2 names this
 * very property while explaining why:
 *
 * > When the destination is an unmapped URL, a COPY operation creates a new
 * > resource much like a PUT operation does. Live properties that are related
 * > to resource creation (such as DAV:creationdate) should have their values
 * > set accordingly.
 *
 * **The before-state, measured on 10.12.2026** against the tree
 * `examples/minimal-webdav` builds, a client having set each name by
 * `PROPPATCH` first:
 *
 * | after | `DAV:displayname` | `DAV:creationdate` |
 * |---|---|---|
 * | `COPY /work.ics` → `/copied.ics` | `"Work"`, as §15.2 asks | `"1990-01-01T00:00:00Z"`, which §15.1 says should not be set |
 * | `MOVE /work.ics` → `/moved.ics` | `"Work"`, as §15.2 asks | `"1990-01-01T00:00:00Z"`, as §15.1 asks |
 *
 * Three of the four rows were already right. The fourth gave a resource
 * created seconds ago a creation date from 1990, and a client has no way to
 * tell it from one the server stands behind.
 *
 * **Two readings were weighed and refused.**
 *
 * **"§9.8.2 says to duplicate all dead properties, and here it is one."** It
 * does — "After a successful COPY invocation, all dead properties on the
 * source resource SHOULD be duplicated on the destination resource" — and
 * §15.1 is the more specific sentence about this one name, which §15's
 * preamble puts there for exactly this method. §9.8.2's own last paragraph
 * agrees rather than conflicts, and the same section warns against the state
 * this library was in: "Servers SHOULD NOT convert live properties into dead
 * properties on the destination resource, because clients may then draw
 * incorrect conclusions about the state or functionality of a resource." A
 * `DAV:creationdate` is a live property by §15.1 whatever store happens to
 * hold it.
 *
 * **"Then re-initialise it on the copy instead of dropping it."** §9.8.2 says
 * values "related to resource creation ... should have their values set
 * accordingly", which would mean writing the moment of the copy. Nothing
 * shipped records a creation date for any resource — §15.1 sanctions that
 * outright, "Servers that are incapable of persistently recording the creation
 * date SHOULD instead leave it undefined (i.e. report 'Not Found')" — so
 * writing one here would invent the one live property the server has no source
 * for, on copies alone, while every other resource reports Not Found. Dropping
 * it answers both sentences: the copy is not "set" in a COPY, and it reports
 * Not Found like everything else.
 */
#[CoversClass(DeadProperties::class)]
final class ACreationDateTheCopyDidNotEarnTest extends TestCase
{
    private const CREATION_DATE = '{DAV:}creationdate';

    private const DISPLAY_NAME = '{DAV:}displayname';

    /** The third name a client may set, whose §15.3 says the same of a copy. */
    private const CONTENT_LANGUAGE = '{DAV:}getcontentlanguage';

    /**
     * §15.1: "It should not be set in a COPY."
     */
    public function testACreationDateDoesNotTravelWithACopy(): void
    {
        $storage = $this->storageHolding([self::CREATION_DATE => '1990-01-01T00:00:00Z']);

        $this->transfer($storage, 'COPY', '/work.ics', '/copied.ics');

        self::assertSame([], $storage->propertyNames('copied.ics'));
    }

    /**
     * And the resource it was copied from keeps its own, the rule being about
     * what a COPY *sets* rather than about what it takes away.
     */
    public function testTheOriginalKeepsTheCreationDateItHad(): void
    {
        $storage = $this->storageHolding([self::CREATION_DATE => '1990-01-01T00:00:00Z']);

        $this->transfer($storage, 'COPY', '/work.ics', '/copied.ics');

        self::assertSame([self::CREATION_DATE], $storage->propertyNames('work.ics'));
    }

    /**
     * §15.1: "This property value SHOULD be kept during a MOVE operation."
     */
    public function testACreationDateTravelsWithAMove(): void
    {
        $storage = $this->storageHolding([self::CREATION_DATE => '1990-01-01T00:00:00Z']);

        $this->transfer($storage, 'MOVE', '/work.ics', '/moved.ics');

        self::assertSame([self::CREATION_DATE], $storage->propertyNames('moved.ics'));
        self::assertSame([], $storage->propertyNames('work.ics'));
    }

    /**
     * **And to every "left behind" belongs a "carried".** §15.2's own
     * COPY/MOVE line is the opposite of §15.1's, and both are kept.
     *
     * @return iterable<string, array{string}>
     */
    public static function theMethodsADisplayNameSurvives(): iterable
    {
        yield 'a COPY, which §15.2 says preserves it' => ['COPY'];
        yield 'a MOVE, which §15.2 says preserves it too' => ['MOVE'];
    }

    #[DataProvider('theMethodsADisplayNameSurvives')]
    public function testADisplayNameTravelsWithEither(string $method): void
    {
        $storage = $this->storageHolding([self::DISPLAY_NAME => 'Work']);

        $this->transfer($storage, $method, '/work.ics', '/elsewhere.ics');

        self::assertSame([self::DISPLAY_NAME], $storage->propertyNames('elsewhere.ics'));
    }

    /**
     * **§15.3 says the same of its own property, word for word**: "This
     * property value SHOULD be preserved in COPY and MOVE operations." The
     * mechanism is name-agnostic — what the store keeps is duplicated, bar the
     * one name §15.1 keeps out of a `COPY` — so these cases are here to say
     * that the third name a client may set is carried by it, not to try a
     * second mechanism.
     *
     * @return iterable<string, array{string}>
     */
    public static function theMethodsAContentLanguageSurvives(): iterable
    {
        yield 'a COPY, which §15.3 says preserves it' => ['COPY'];
        yield 'a MOVE, which §15.3 says preserves it too' => ['MOVE'];
    }

    #[DataProvider('theMethodsAContentLanguageSurvives')]
    public function testAContentLanguageTravelsWithEither(string $method): void
    {
        $storage = $this->storageHolding([self::CONTENT_LANGUAGE => 'en-GB']);

        $this->transfer($storage, $method, '/work.ics', '/elsewhere.ics');

        self::assertSame([self::CONTENT_LANGUAGE], $storage->propertyNames('elsewhere.ics'));
    }

    /**
     * **And a name the memo never defined is still duplicated**, which is
     * §9.8.2's general rule and the one this change must not break: "all dead
     * properties on the source resource SHOULD be duplicated on the
     * destination resource".
     */
    public function testEverythingElseStillTravelsWithACopy(): void
    {
        $storage = $this->storageHolding([
            self::CREATION_DATE => '1990-01-01T00:00:00Z',
            self::DISPLAY_NAME => 'Work',
            '{urn:example}colour' => 'mauve',
        ]);

        $this->transfer($storage, 'COPY', '/work.ics', '/copied.ics');

        self::assertSame([self::DISPLAY_NAME, '{urn:example}colour'], $storage->propertyNames('copied.ics'));
    }

    /**
     * A copy of a path that was holding nothing but the creation date leaves
     * the destination with no entry at all, rather than with an empty one a
     * later `PROPFIND` would have to read.
     */
    public function testACopyOfNothingElseLeavesNoEntryBehind(): void
    {
        $storage = $this->storageHolding([self::CREATION_DATE => '1990-01-01T00:00:00Z']);

        $this->transfer($storage, 'COPY', '/work.ics', '/copied.ics');

        self::assertSame([], $storage->propertyNames('copied.ics'));
        self::assertFalse($storage->properties('copied.ics', [self::CREATION_DATE]) !== []);
    }

    /**
     * **Named because it is run from a foreign class otherwise**: Xdebug
     * measures no branch of a listener reached only through a first-class
     * callable, so the seam is asked directly as well.
     */
    public function testAskedDirectlyTheCopyLeavesTheCreationDateBehind(): void
    {
        $storage = $this->storageHolding([
            self::CREATION_DATE => '1990-01-01T00:00:00Z',
            self::DISPLAY_NAME => 'Work',
        ]);

        (new DeadProperties($storage))->copy(new AfterCopy('work.ics', 'archive.ics'));

        self::assertSame([self::DISPLAY_NAME], $storage->propertyNames('archive.ics'));
    }

    /**
     * And asked directly about a path that holds no creation date, it writes
     * nothing extra — the removal is not a mutation of its own.
     */
    public function testAskedDirectlyACopyWithoutOneIsUntouched(): void
    {
        $storage = $this->storageHolding([self::DISPLAY_NAME => 'Work']);

        (new DeadProperties($storage))->copy(new AfterCopy('work.ics', 'archive.ics'));

        self::assertSame([self::DISPLAY_NAME], $storage->propertyNames('archive.ics'));
    }

    /**
     * @param array<string, string> $properties
     */
    private function storageHolding(array $properties): MemoryPropertyStorage
    {
        $storage = new MemoryPropertyStorage();

        $storage->patchProperties('work.ics', $properties);

        return $storage;
    }

    private function transfer(MemoryPropertyStorage $storage, string $method, string $from, string $to): void
    {
        $root = (new MemoryCollection(''))->add(new StreamFile('work.ics'));
        $events = new EventEmitter();

        (new DeadProperties($storage))->registerOn($events);

        $server = new Server(new Tree($root), $events);
        $copy = new Copy($server);
        $move = new Move($server);

        $server->onMethod('COPY', $copy(...));
        $server->onMethod('MOVE', $move(...));

        $server->handle(new Request($method, $from, new Headers(['Destination' => $to])));
    }
}
