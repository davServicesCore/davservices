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

use DavServices\Acl\Principal;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Property\ProtectedProperties;
use DavServices\Dav\PropPatchResult;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Tests\Unit\Dav\TypedNode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **Three properties of RFC 3744 §4 are protected by their own memo, and the
 * refusal never said so.** A principal answered every `PROPPATCH` with a bare
 * `403`, which is a different sentence of RFC 4918 §9.2.1 from the one these
 * names are owed. The two sit one under the other there:
 *
 * > 403 (Forbidden) - The client, for reasons the server chooses not to
 * > specify, cannot alter one of the properties.
 * >
 * > 403 (Forbidden): The client has attempted to set a protected property,
 * > such as DAV:getetag. If returning this error, the server SHOULD use the
 * > precondition code 'cannot-modify-protected-property' inside the response
 * > body.
 *
 * **Measured on 24.12.2026** against `dedf7a6`, one `PROPPATCH` per name on
 * `/principals/alice` — each sent alone, because §9.2's all-or-none answers
 * `424` for everything after the first failure and would have hidden what
 * each name does on its own:
 *
 * | name set | what the memo says of it | answer |
 * |---|---|---|
 * | `DAV:principal-URL` | "This protected property" (§4.2) | `403`, no `DAV:error` |
 * | `DAV:alternate-URI-set` | "This protected property" (§4.1) | `403`, no `DAV:error` |
 * | `DAV:group-membership` | "This protected property" (§4.4) | `403`, no `DAV:error` |
 * | `DAV:group-member-set` | §4.3 says nothing of protection | `403`, no `DAV:error` |
 *
 * **Which of the two `403`s is owed is decided by the precondition's own
 * definition**, not by the status. RFC 4918 §16 defines the element and sends
 * the reader on — "The client attempted to set a protected property in a
 * PROPPATCH (such as DAV:getetag). See also [RFC3253], Section 3.12." — and
 * RFC 3253 §3.12 is where the scope is written:
 *
 * > (DAV:cannot-modify-protected-property): An attempt to modify a property
 * > that is defined by this document, as being protected for that kind of
 * > resource, MUST fail.
 *
 * Two things follow, and they settle this whole file. A property must be
 * **defined** as protected by a specification, so the element is not for
 * everything a read-only resource refuses; and protection is **for a kind of
 * resource**, which is RFC 4918 §15's note read from the other side — "Note
 * that a given property could be protected on one type of resource, but not
 * protected on another type of resource."
 *
 * **So the guard asks the node what kind it is**, and RFC 3744 §4 says how a
 * principal answers that: "a principal MUST report the DAV:principal XML
 * element in the value of the DAV:resourcetype property". A deployment's own
 * principal class is reached by that and would not be reached by a check for
 * this library's one.
 *
 * Three readings were weighed and refused.
 *
 * **"Every refusal on a principal names it, because nothing there can be
 * changed at all."** §15's definition would bear it — "A protected property
 * is one that cannot be changed with a PROPPATCH request" — but §3.12's does
 * not: a dead property a client invented is not "defined ... as being
 * protected", and neither is `DAV:displayname`, which §15.2 says SHOULD NOT
 * be protected and this server refuses on a principal for a reason of its own
 * (who exists is the application's business). Taken the other way, §9.2.1's
 * first `403` would have no case left on such a resource, and the memo wrote
 * two sentences rather than one.
 *
 * **"The refusal belongs in `Plugin\Principals`, which answers these three."**
 * That is the argument its sibling refusal was written under, and it is the
 * wrong one here: §3.12 ties protection to the kind of resource, RFC 3744 §4
 * defines that kind by `DAV:resourcetype`, and a plugin a deployment has not
 * registered would leave the memo's own protection unkept. The same reason
 * put RFC 4918 §15's flat list in the method rather than in a listener.
 *
 * **"`Dav\IProperties::patchProperties()` must widen to carry the reason."**
 * That is what this library's own conformance matrix said was in the way, and
 * nothing of the sort is needed: the protection is the memo's and the kind is
 * the node's, both known before the node is asked at all.
 *
 * @see \DavServices\Tests\Unit\Dav\Property\APropertyNoClientMayWriteTest for
 *      the flat list of RFC 4918 §15, which this one is the per-kind half of
 */
#[CoversClass(ProtectedProperties::class)]
#[CoversClass(PropPatch::class)]
final class APreconditionNobodyNamedTest extends TestCase
{
    private const CANNOT_MODIFY = '<d:cannot-modify-protected-property/>';

    /**
     * The three of RFC 3744 §4 whose own section calls them protected, each
     * with the words that do it.
     *
     * @return iterable<string, array{string}>
     */
    public static function namesSectionFourProtects(): iterable
    {
        yield 'DAV:alternate-URI-set — "This protected property" (§4.1)' => ['alternate-URI-set'];
        yield 'DAV:principal-URL — "This protected property" (§4.2)' => ['principal-URL'];
        yield 'DAV:group-membership — "This protected property" (§4.4)' => ['group-membership'];
    }

    /**
     * §9.2.1's `403` and §16's precondition, on the resource RFC 3744 §4
     * defines them for.
     */
    #[DataProvider('namesSectionFourProtects')]
    public function testARequestToSetOneOfThemIsRefusedWithTheCondition(string $name): void
    {
        $response = $this->propPatch('/alice', sprintf(
            '<D:set><D:prop><D:%1$s>forged</D:%1$s></D:prop></D:set>',
            $name,
        ));
        $body = (string) $response->body();

        self::assertSame(207, $response->status());
        self::assertSame(403, self::statusOf($body, $name));
        self::assertStringContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * And a `DAV:remove` of one is the same request in reverse: RFC 4918
     * §14.23 is an instruction of the same `DAV:propertyupdate`, so what a
     * client may not set it may not take away either.
     */
    #[DataProvider('namesSectionFourProtects')]
    public function testARequestToRemoveOneOfThemIsRefusedTheSameWay(string $name): void
    {
        $response = $this->propPatch('/alice', sprintf('<D:remove><D:prop><D:%s/></D:prop></D:remove>', $name));
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, $name));
        self::assertStringContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * **RFC 4918 §16 says where the element goes, not merely that it is
     * given**: "In a 207 Multi-Status response, the XML element MUST appear
     * inside an 'error' element in the appropriate 'propstat or 'response'
     * element depending on whether the condition applies to one or more
     * properties or to the resource as a whole."
     *
     * One property, so the `propstat` is the place, and the whole block is
     * asserted rather than the element alone.
     */
    public function testTheRefusalCarriesTheConditionWhereTheMemoPutsIt(): void
    {
        $response = $this->propPatch(
            '/alice',
            '<D:set><D:prop><D:principal-URL><D:href>/elsewhere</D:href></D:principal-URL></D:prop></D:set>',
        );

        self::assertStringContainsString(
            '<d:propstat><d:prop><d:principal-URL/></d:prop>'
            . '<d:status>HTTP/1.1 403 Forbidden</d:status>'
            . '<d:error><d:cannot-modify-protected-property/></d:error>'
            . '</d:propstat>',
            (string) $response->body(),
        );
    }

    /**
     * **And to every "refused with it" belongs a "refused without it".**
     * `DAV:group-member-set` is the one property of §4 whose section neither
     * calls it protected nor asks that it be supported at all, so a server
     * that will not have it written says only what §9.2.1's first `403` says:
     * the client cannot alter it, for reasons the server does not specify.
     * Naming the precondition here would claim a memo protects it, and none
     * does.
     */
    public function testTheOnePropertyOfSectionFourNobodyProtectedIsRefusedWithoutIt(): void
    {
        $response = $this->propPatch(
            '/alice',
            '<D:set><D:prop><D:group-member-set/></D:prop></D:set>',
        );
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'group-member-set'));
        self::assertStringNotContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * The same for a name no memo knows. A principal takes no property from a
     * client, which is a refusal of this server's own making — RFC 3253
     * §3.12's element is for a property "defined by this document, as being
     * protected", and a client's own name is defined by nobody.
     */
    public function testAPropertyOfNobodysIsRefusedWithoutItToo(): void
    {
        $response = $this->propPatch(
            '/alice',
            '<D:set><D:prop><X:colour xmlns:X="http://example.com/ns">red</X:colour></D:prop></D:set>',
        );
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'colour'));
        self::assertStringNotContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * **And the guard reaches no resource of another kind**, which is the
     * whole of "protected on one type of resource, but not protected on
     * another". On a file, `{DAV:}principal-URL` is nobody's live property and
     * the store keeps it like any other dead one.
     *
     * 📌 Whether a client *should* be able to store a `DAV:` name of RFC 3744
     * on a resource that is no principal is a question about the reserved
     * namespace, and it is RFC 4918's to answer rather than this chunk's. What
     * this case holds is only that the kind decides, and that nothing here
     * changed for a resource of another one.
     */
    public function testTheSameNameOnAResourceThatIsNoPrincipalIsLeftAlone(): void
    {
        $root = $this->tree();
        $response = $this->propPatchIn(
            $root,
            '/work.ics',
            '<D:set><D:prop><D:principal-URL>mine</D:principal-URL></D:prop></D:set>',
        );
        $file = $root->child('work.ics');

        self::assertSame(200, self::statusOf((string) $response->body(), 'principal-URL'));
        self::assertInstanceOf(MemoryFile::class, $file);
        self::assertSame(['{DAV:}principal-URL'], $file->propertyNames());
    }

    /**
     * **A principal of a deployment's own making is reached as well**, because
     * the guard asks the resource what kind it is rather than which class it
     * came from. RFC 3744 §4: "a principal MUST report the DAV:principal XML
     * element in the value of the DAV:resourcetype property".
     */
    public function testANodeOfADeploymentsOwnThatReportsThatKindIsRefusedToo(): void
    {
        $root = (new MemoryCollection(''))->add(new TypedNode('somebody', '{DAV:}principal'));
        $response = $this->propPatchIn(
            $root,
            '/somebody',
            '<D:set><D:prop><D:group-membership/></D:prop></D:set>',
        );
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'group-membership'));
        self::assertStringContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * **And every kind it reports is read**, not merely the first.
     * `DAV:resourcetype` holds a list, which RFC 4918 §15.9 says in so many
     * words — "Each child element identifies a specific type the resource
     * belongs to" — and whose own example carries two of them. A resource
     * that is a principal and something else besides is a principal all the
     * same.
     */
    public function testEveryKindANodeReportsIsRead(): void
    {
        $root = (new MemoryCollection(''))->add(new TypedNode(
            'somebody',
            '{urn:ietf:params:xml:ns:caldav}calendar',
            '{DAV:}principal',
        ));
        $response = $this->propPatchIn(
            $root,
            '/somebody',
            '<D:set><D:prop><D:alternate-URI-set/></D:prop></D:set>',
        );
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'alternate-URI-set'));
        self::assertStringContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * And a node that reports a kind this table says nothing about keeps the
     * answer it had: the guard adds names for the kinds it knows and nothing
     * for any other.
     */
    public function testANodeOfAKindNobodyProtectsAnythingForIsLeftAlone(): void
    {
        $root = (new MemoryCollection(''))
            ->add(new TypedNode('somebody', '{urn:ietf:params:xml:ns:caldav}calendar'));
        $response = $this->propPatchIn(
            $root,
            '/somebody',
            '<D:set><D:prop><D:principal-URL>mine</D:principal-URL></D:prop></D:set>',
        );
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'principal-URL'));
        self::assertStringNotContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * The flat list of RFC 4918 §15 is not displaced by the per-kind one: a
     * principal is a resource of that memo too.
     */
    public function testTheNamesProtectedEverywhereStillReachAPrincipal(): void
    {
        $response = $this->propPatch('/alice', '<D:set><D:prop><D:getetag>"forged"</D:getetag></D:prop></D:set>');
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'getetag'));
        self::assertStringContainsString(self::CANNOT_MODIFY, $body);
    }

    /**
     * §9.2: all of them or none. One protected name takes the request down,
     * and `DAV:displayname` — which this server refuses on a principal for a
     * reason of its own — never gets as far as being refused for that reason.
     */
    public function testOneOfThemTakesTheWholeRequestDown(): void
    {
        $response = $this->propPatch('/alice', '<D:set><D:prop>'
            . '<D:principal-URL>mine</D:principal-URL>'
            . '<D:displayname>Someone else</D:displayname>'
            . '</D:prop></D:set>');
        $body = (string) $response->body();

        self::assertSame(403, self::statusOf($body, 'principal-URL'));
        self::assertSame(424, self::statusOf($body, 'displayname'));
    }

    /**
     * The guard asked on its own, as the method asks it: a result holding one
     * name the kind protects and one it does not comes back with the first
     * settled and the second open.
     *
     * **Named because it is run from a foreign class otherwise**, and a
     * method's branches are attributed to the class under test only where a
     * case of its own takes them.
     */
    public function testItSettlesWhatTheKindProtectsAndLeavesTheRest(): void
    {
        $result = new PropPatchResult('principals/alice', [
            '{DAV:}principal-URL' => 'mine',
            '{DAV:}group-member-set' => null,
        ]);

        ProtectedProperties::refuseWhatIsProtectedIn($result, $this->principal());

        self::assertSame(
            [403 => ['{DAV:}principal-URL' => null], 424 => ['{DAV:}group-member-set' => null]],
            $result->byStatus(),
        );
        self::assertSame(['{DAV:}group-member-set' => null], $result->open());
        self::assertSame(['{DAV:}principal-URL'], array_keys($result->errors()));
    }

    /**
     * **And none of it depends on nobody having claimed the name yet.** The
     * method asks this first, where every name is still open, so a guard
     * reading only the open ones would come to the same answer — today. It
     * reads every mutation all the same, because what a memo protects is no
     * matter of who got there first: that is the whole difference the sibling
     * refusal in `Plugin\Principals` turned on, where a store claims what
     * nobody has taken and the forgery is kept or refused by this very
     * choice.
     */
    public function testItRefusesAProtectedNameSomebodyHasAlreadyClaimed(): void
    {
        $result = new PropPatchResult('principals/alice', ['{DAV:}principal-URL' => 'mine']);

        $result->willWrite('{DAV:}principal-URL', static function (): void {
            self::fail('A name the memo protects was written after all.');
        });

        ProtectedProperties::refuseWhatIsProtectedIn($result, $this->principal());

        self::assertTrue($result->hasFailure());
        self::assertSame([403 => ['{DAV:}principal-URL' => null]], $result->byStatus());
        self::assertSame(['{DAV:}principal-URL'], array_keys($result->errors()));
    }

    /**
     * And a node that says nothing about its kind at all settles nothing
     * beyond the flat list, so the guard cannot be the thing that decides a
     * request it has no business in.
     */
    public function testItSettlesNothingWhereTheNodeSaysNothingAboutItsKind(): void
    {
        $result = new PropPatchResult('work.ics', ['{DAV:}principal-URL' => 'mine']);

        ProtectedProperties::refuseWhatIsProtectedIn($result, new MemoryFile('work.ics', ''));

        self::assertFalse($result->hasFailure());
        self::assertSame(['{DAV:}principal-URL' => 'mine'], $result->open());
        self::assertSame([], $result->errors());
    }

    private function principal(): Principal
    {
        return new Principal(new PrincipalInfo(
            'alice',
            'Alice',
            ['mailto:alice@example.com'],
            ['staff'],
            ['bob'],
        ));
    }

    private function tree(): MemoryCollection
    {
        return (new MemoryCollection(''))
            ->add($this->principal())
            ->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));
    }

    private function propPatch(string $target, string $instructions): Response
    {
        return $this->propPatchIn($this->tree(), $target, $instructions);
    }

    private function propPatchIn(MemoryCollection $root, string $target, string $instructions): Response
    {
        $server = new Server(new Tree($root));
        $propPatch = new PropPatch($server);

        $server->onMethod('PROPPATCH', $propPatch(...));

        return $server->handle(new Request('PROPPATCH', $target, body: new Body(sprintf(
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
            $holdsTheName = strpos($block, sprintf(':%s>', $name)) !== false
                || strpos($block, sprintf(':%s/>', $name)) !== false;

            if ($holdsTheName && preg_match('~<d:status>HTTP/1\.1 (\d{3})~', $block, $found) === 1) {
                return (int) $found[1];
            }
        }

        return null;
    }
}
