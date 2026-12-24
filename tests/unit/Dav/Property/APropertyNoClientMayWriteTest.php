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

namespace DavServices\Tests\Unit\Dav\Property;

use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Property\ProtectedProperties;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **A protected property is one a `PROPPATCH` cannot change** — RFC 4918 §15,
 * first paragraph after the preamble:
 *
 * > A protected property is one that cannot be changed with a PROPPATCH
 * > request. There may be other requests that would result in a change to a
 * > protected property (as when a LOCK request affects the value of
 * > DAV:lockdiscovery). Note that a given property could be protected on one
 * > type of resource, but not protected on another type of resource.
 *
 * and, two paragraphs down, the rule that settles most of the list at once:
 *
 * > A computed property is one with a value defined in terms of a computation
 * > (based on the content and other properties of that resource, or even of
 * > some other resource). A computed property is always a protected property.
 *
 * §9.2.1 says what a refusal looks like, and names the very property this
 * server used to let a client write:
 *
 * > 403 (Forbidden): The client has attempted to set a protected property,
 * > such as DAV:getetag. If returning this error, the server SHOULD use the
 * > precondition code 'cannot-modify-protected-property' inside the response
 * > body.
 *
 * **The before-state, measured on 10.12.2026** against a server wired as
 * `examples/minimal-webdav` wires one — the live properties, a dead-property
 * store and the lock plugin — with one `DAV:set` per name:
 *
 * | name set | what the memo says of it | answer |
 * |---|---|---|
 * | `DAV:getetag` | MUST be protected (§15.6) | `207`, per-property `200` |
 * | `DAV:lockdiscovery` | MUST be protected (§15.8) | `207`, per-property `200` |
 * | `DAV:supportedlock` | MUST be protected (§15.10) | `207`, per-property `200` |
 * | `DAV:getcontentlength` | computed, therefore protected (§15.4) | `207`, per-property `200` |
 * | `DAV:getlastmodified` | SHOULD be protected (§15.7) | `207`, per-property `200` |
 * | `DAV:resourcetype` | SHOULD be protected (§15.9) | `207`, per-property `200` |
 * | `DAV:getcontenttype` | potentially protected (§15.5) | `207`, per-property `200` |
 * | `DAV:displayname` | SHOULD NOT be protected (§15.2) | `207`, per-property `200` |
 * | `DAV:creationdate` | MAY be protected (§15.1) | `207`, per-property `200` |
 *
 * Nine names, one answer, and three of them say MUST. **And the forged value
 * was recorded**: a `PROPFIND` of `DAV:getlastmodified` on the same resource
 * afterwards answered `Mon, 01 Jan 1990 00:00:00 GMT`, the value the client had
 * written.
 *
 * **The table's figures stand; the sentence that followed them did not.** It
 * said the forgery came back "because the node had no time of its own", which
 * is false of a real `Backend\File\File`. Measured against one on 10.12.2026:
 * the value is stored either way, and a `PROPFIND` answers it only where the
 * dead-property listener was registered before the live one. The other way
 * round, as `examples/minimal-webdav` registers them, the file's own time wins.
 * §15.7 names exactly that damage — "some clients may rely on the value
 * for appropriate caching behavior, or on the value of the Last-Modified header
 * to which this property is linked".
 *
 * **Where the knowledge belongs, and why not in a plugin.** Four plugins
 * already refuse a change to what each computes, with this same `403`:
 * `CalDav`, `Notifications`, `Sharing`, `Sync`. The names below are the
 * memo's own, defined in §15 for every RFC 4918 server, and a deployment that
 * registers no lock plugin must still not let a client store a
 * `DAV:lockdiscovery` — `Plugin\DeadProperties` would answer the stored value to
 * the next `PROPFIND` as though it were the lock state. So the refusal is in the
 * method every `PROPPATCH` goes through, before any listener is asked, and the
 * `$protectedFromChange` argument of `Plugin\DeadProperties` is left to what it
 * is for: a deployment freezing names of its **own**.
 *
 * Two readings were weighed and refused.
 *
 * **"§15's note makes this a deployment's choice."** The note says a property
 * "could be protected on one type of resource, but not protected on another" —
 * it permits variation, it does not require it, and it cannot reach the three
 * MUSTs or the computed ones. What it does reach is `DAV:getcontenttype`, which
 * §15.5 calls "potentially protected if the server prefers to assign content
 * types on its own", and this server does: `Backend\File\File::contentType()`
 * reads the extension and answers from it, so a value a client wrote could never
 * come back. A `200` would be a promise nothing keeps.
 *
 * **"A SHOULD may be left to the deployment."** §15.7 and §15.9 are SHOULDs,
 * and each gives its reason in the same sentence: clients rely on the modified
 * time for caching, and a resource's type "is generally decided through the
 * operation creating the resource (MKCOL vs PUT), not by PROPPATCH". Both
 * reasons hold for this server, so the SHOULD is followed rather than weighed
 * again per deployment.
 *
 * **"Then the same guard belongs on every `DAV:set`."** It does not, and the
 * refutation is another memo's MUST. §15's definition names one method — a
 * protected property "cannot be changed with a PROPPATCH request" — and
 * RFC 5689 §3 requires of one of these very names the opposite through another:
 *
 * > In particular, to create a collection of a particular type, the
 * > DAV:resourcetype XML element MUST be included in a DAV:set XML element and
 * > MUST specify the expected resource type elements for the new resource [...]
 *
 * So an extended `MKCOL`, and the `MKCALENDAR` whose marshalling RFC 4791
 * §5.3.1 defers to "the definition of the DAV:set instruction", MUST accept the
 * `DAV:resourcetype` a `PROPPATCH` must refuse — and RFC 4791 §5.3.1's own
 * postcondition says the same of the result: "The DAV:resourcetype of the
 * calendar collection MUST contain both DAV:collection and CALDAV:calendar XML
 * elements." The refusal is therefore reached from `Dav\Method\PropPatch`
 * alone; `Dav\Method\MkCol` and `CalDav\Method\MkCalendar`, which read their
 * `DAV:set` bodies themselves and build no `PropPatchResult`, are left as they
 * are. Nothing shipped implements `createExtendedCollection()`, so what a
 * collection does with a name it was handed is the deployment's answer to give.
 */
#[CoversClass(ProtectedProperties::class)]
#[CoversClass(PropPatch::class)]
final class APropertyNoClientMayWriteTest extends TestCase
{
    private const CANNOT_MODIFY = '<d:cannot-modify-protected-property/>';

    /**
     * Every name this server defines the value of, with the sentence that
     * protects it.
     *
     * @return iterable<string, array{string}>
     */
    public static function namesNoClientMayWrite(): iterable
    {
        yield 'DAV:getetag, a MUST of §15.6' => ['getetag'];
        yield 'DAV:lockdiscovery, a MUST of §15.8' => ['lockdiscovery'];
        yield 'DAV:supportedlock, a MUST of §15.10' => ['supportedlock'];
        yield 'DAV:getcontentlength, computed (§15.4)' => ['getcontentlength'];
        yield 'DAV:getlastmodified, a SHOULD of §15.7' => ['getlastmodified'];
        yield 'DAV:resourcetype, a SHOULD of §15.9' => ['resourcetype'];
        yield 'DAV:getcontenttype, this server assigning it (§15.5)' => ['getcontenttype'];
        yield 'DAV:supported-report-set, computed from what is registered' => ['supported-report-set'];
        yield 'DAV:quota-used-bytes, computed (RFC 4331 §4)' => ['quota-used-bytes'];
        yield 'DAV:quota-available-bytes, protected (RFC 4331 §3)' => ['quota-available-bytes'];
    }

    /**
     * §9.2.1's `403` with §16's precondition, and nothing written.
     */
    #[DataProvider('namesNoClientMayWrite')]
    public function testARequestToSetItIsRefused(string $name): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf('<D:set><D:prop><D:%1$s>forged</D:%1$s></D:prop></D:set>', $name));
        $body = (string) $response->body();

        self::assertSame(207, $response->status());
        self::assertSame(403, self::statusOf($body, $name));
        self::assertStringContainsString(self::CANNOT_MODIFY, $body);
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * And a `DAV:remove` of it is the same request in reverse — §14.23 is an
     * instruction of the same `DAV:propertyupdate`, so a protected property is
     * no more removable than it is settable.
     */
    #[DataProvider('namesNoClientMayWrite')]
    public function testARequestToRemoveItIsRefused(string $name): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf('<D:remove><D:prop><D:%s/></D:prop></D:remove>', $name));

        self::assertSame(403, self::statusOf((string) $response->body(), $name));
    }

    /**
     * **§16 says where the condition goes, not merely that it is given**, and a
     * body that holds the element somewhere does not answer that:
     *
     * > In a 207 Multi-Status response, the XML element MUST appear inside an
     * > 'error' element in the appropriate 'propstat or 'response' element
     * > depending on whether the condition applies to one or more properties or
     * > to the resource as a whole.
     *
     * One property, so the `propstat` is the place. The whole block is asserted
     * rather than the element alone.
     */
    public function testTheRefusalCarriesTheConditionWhereTheMemoPutsIt(): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, '<D:set><D:prop><D:getetag>"forged"</D:getetag></D:prop></D:set>');

        self::assertStringContainsString(
            '<d:propstat><d:prop><d:getetag/></d:prop>'
            . '<d:status>HTTP/1.1 403 Forbidden</d:status>'
            . '<d:error><d:cannot-modify-protected-property/></d:error>'
            . '</d:propstat>',
            (string) $response->body(),
        );
    }

    /**
     * **And to every "refused" belongs a "not".** Three names of this memo a
     * client may write, and the reason each may is in the same `Protected:`
     * line that refuses the others.
     *
     * **Each with a value its own definition allows.** Being free to write a
     * property is not being free to write anything into it: §4.1 has the
     * server check the value as well — "All instances of a given live property
     * MUST comply with the definition associated with that property name" —
     * and `Work` is no `date-time`, which is what §15.1 gives
     * `DAV:creationdate`. These cases said `Work` for all three until
     * 10.12.2026 and passed, because nothing looked. That half is held by
     * {@see AValueTheDefinitionDoesNotAllowTest}.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function namesAClientMayWrite(): iterable
    {
        yield 'DAV:displayname, which §15.2 says SHOULD NOT be protected' => ['displayname', 'Work'];
        yield 'DAV:getcontentlanguage, which §15.3 says SHOULD NOT be protected' => ['getcontentlanguage', 'en-GB'];
        yield 'DAV:creationdate, which §15.1 leaves to the server' => ['creationdate', '1990-01-01T00:00:00Z'];
    }

    #[DataProvider('namesAClientMayWrite')]
    public function testARequestToSetItGoesThrough(string $name, string $value): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, sprintf(
            '<D:set><D:prop><D:%1$s>%2$s</D:%1$s></D:prop></D:set>',
            $name,
            $value,
        ));

        self::assertSame(200, self::statusOf((string) $response->body(), $name));
        self::assertSame([sprintf('{DAV:}%s', $name)], $this->fileIn($root)->propertyNames());
    }

    /**
     * §9.2: all of them or none. A protected name among the instructions takes
     * the whole request down, and the others hear `424 Failed Dependency`
     * rather than a `200` that was never written.
     */
    public function testAProtectedNameTakesTheWholeRequestDown(): void
    {
        $root = $this->tree();
        $response = $this->propPatch($root, '<D:set><D:prop>'
            . '<D:displayname>Work</D:displayname>'
            . '<D:getetag>"forged"</D:getetag>'
            . '</D:prop></D:set>');
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'getetag'));
        self::assertSame(424, self::statusOf($body, 'displayname'));
        self::assertSame([], $this->fileIn($root)->propertyNames());
    }

    /**
     * **And it does not matter who else is listening.** A store that claims
     * every open name — which is what `Plugin\DeadProperties` does unless a
     * deployment lists the name — is asked after the refusal and finds nothing
     * open; and even where a listener had claimed one, a status is a refusal
     * and `PropPatchResult::hasFailure()` stops every writer.
     */
    public function testAStoreThatClaimsEverythingGetsNoChanceAtIt(): void
    {
        $root = $this->tree();
        $claimed = [];
        $events = new EventEmitter();

        $events->on(PropertiesChanging::class, static function (PropertiesChanging $event) use (&$claimed): void {
            $result = $event->result();

            foreach (array_keys($result->open()) as $name) {
                $claimed[] = $name;
                $result->willWrite($name, static function () use (&$claimed, $name): void {
                    $claimed[] = 'wrote ' . $name;
                });
            }
        });

        $response = $this->propPatch($root, '<D:set><D:prop><D:getetag>"forged"</D:getetag></D:prop></D:set>', $events);

        self::assertSame(403, self::statusOf((string) $response->body(), 'getetag'));
        self::assertSame([], $claimed);
    }

    /**
     * The refusal asked on its own, as the method asks it: a result holding
     * one protected name and one free one comes back with the first settled
     * and the second untouched.
     *
     * **Named because it is run from a foreign class otherwise**, and a
     * method's branches are attributed to the class under test only where a
     * case of its own takes them.
     */
    public function testItSettlesTheProtectedNamesAndLeavesTheRest(): void
    {
        $result = new PropPatchResult('work.ics', [
            '{DAV:}getetag' => '"forged"',
            '{DAV:}displayname' => 'Work',
        ]);

        ProtectedProperties::refuseWhatIsProtectedIn($result, new MemoryFile('work.ics', ''));

        self::assertSame(
            [403 => ['{DAV:}getetag' => null], 424 => ['{DAV:}displayname' => null]],
            $result->byStatus(),
        );
        self::assertSame(['{DAV:}displayname' => 'Work'], $result->open());
        self::assertSame(['{DAV:}getetag'], array_keys($result->errors()));
    }

    /**
     * A body that names nothing protected is left entirely alone, so that the
     * guard cannot be the thing that decides a request it has no business in.
     */
    public function testItSettlesNothingWhereNothingIsProtected(): void
    {
        $result = new PropPatchResult('work.ics', ['{DAV:}displayname' => 'Work']);

        ProtectedProperties::refuseWhatIsProtectedIn($result, new MemoryFile('work.ics', ''));

        self::assertFalse($result->hasFailure());
        self::assertSame(['{DAV:}displayname' => 'Work'], $result->open());
        self::assertSame([], $result->errors());
    }

    private function tree(): MemoryCollection
    {
        return (new MemoryCollection(''))->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));
    }

    private function fileIn(MemoryCollection $root): MemoryFile
    {
        $file = $root->child('work.ics');

        if (!$file instanceof MemoryFile) {
            self::fail('The test tree has no work.ics in it.');
        }

        return $file;
    }

    private function propPatch(MemoryCollection $root, string $instructions, ?EventEmitter $events = null): Response
    {
        $server = new Server(new Tree($root), $events);
        $propPatch = new PropPatch($server);

        $server->onMethod('PROPPATCH', $propPatch(...));

        return $server->handle(new Request('PROPPATCH', '/work.ics', body: new Body(sprintf(
            '<D:propertyupdate xmlns:D="DAV:">%s</D:propertyupdate>',
            $instructions,
        ))));
    }

    /**
     * The status of the `DAV:propstat` the name stands in, which is how a
     * client reads one: the block, not the response's own code.
     */
    private static function statusOf(string $body, string $name): ?int
    {
        if (preg_match_all('~<d:propstat>(.*?)</d:propstat>~s', $body, $blocks) === false) {
            return null;
        }

        foreach ($blocks[1] as $block) {
            $holdsTheName = strpos($block, sprintf('<d:%s>', $name)) !== false
                || strpos($block, sprintf('<d:%s/>', $name)) !== false;

            if ($holdsTheName && preg_match('~<d:status>HTTP/1\.1 (\d{3})~', $block, $found) === 1) {
                return (int) $found[1];
            }
        }

        return null;
    }
}
