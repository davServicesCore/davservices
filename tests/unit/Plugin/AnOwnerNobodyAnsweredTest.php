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

use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Plugin\DeadProperties;
use DavServices\Plugin\Principals;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Backend\MemoryPropertyStorage;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryPropertyCollection;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §5, §5.1, §5.1.2 and §5.2.
 *
 * **Two of the eight properties §5 requires were answered by nobody.** The
 * section ends on one sentence that is not conditional:
 *
 * > HTTP resources that support the WebDAV Access Control Protocol MUST
 * > contain the following properties.
 *
 * {@see Acl} answered five of them and {@see Principals} the eighth;
 * `DAV:owner` and `DAV:group` came back `404` from every resource of a server
 * that announces `access-control`. §5.1 and §5.2 each leave such a server two
 * freedoms and no third:
 *
 * > Servers MAY implement DAV:owner as protected property and MAY return an
 * > empty DAV:owner element as property value in case no owner information is
 * > available.
 *
 * So a server that knows no owner answers the empty element. Not answering at
 * all is not among the choices, and §5.1's own grammar — `<!ELEMENT owner
 * (href?)>` — is what makes the empty one a value rather than a gap.
 *
 * **And the gap was not idle.** Two plugins read `DAV:owner` through
 * {@see \DavServices\Dav\Property\Answers} as the truth about whose resource
 * this is: `Plugin\Sharing::ownerOf()` to decide who shared a collection, and
 * `Plugin\Scheduling::ownerAt()` to decide whose calendar a scheduling object
 * sits in. With nothing answering the property, the only value either of them
 * could ever find was one a client had written. Measured on 23.12.2026
 * against `63236a3`, as alice holding `DAV:write-properties`:
 *
 * | `PROPPATCH` | answered | and the next `PROPFIND` said |
 * |---|---|---|
 * | `DAV:owner` | `200` | `<D:href>/principals/mallory</D:href>` |
 * | `DAV:group` | `200` | the same |
 * | `DAV:principal-collection-set` | `200` | the same |
 * | `DAV:acl`, `DAV:current-user-privilege-set` | `200` | `403`, the plugin's own refusal |
 * | the other three | `200` | what the plugin computes |
 *
 * **Which is why the MAY of §5.1 is taken.** The first three rows are the
 * reason: a sharee holding `DAV:write-properties` could appoint themselves the
 * owner of the collection and be read as such by both plugins. §5.1.2 writes
 * the refusal out — a `207` carrying "a 403 (Forbidden) status code for the
 * act of setting DAV:owner" with `DAV:cannot-modify-protected-property` — and
 * the five of §5.3 to §5.7 need no MAY at all, each of their sections saying
 * the property *is* protected. RFC 4918 §15 says what that means: "A protected
 * property is one that cannot be changed with a PROPPATCH request."
 *
 * **The floor comes last, because a floor is not an answer.** Whoever knows an
 * owner — a listener of the deployment's, a dead property store, the node
 * itself — has to be heard first, so the empty element is laid down after
 * every other listener and after what the node keeps. {@see Acl} asks the node
 * for those two names itself, because {@see \DavServices\Dav\Property\Answers}
 * asks it only once the listeners are done and the first answer stands.
 *
 * **And `allprop` is offered neither of them**, which is §5's other sentence:
 * "a PROPFIND allprop request […] SHOULD NOT return the names and values of
 * the properties defined in this section". The five answered before this
 * chunk still do; that is a gap of its own and is not made worse here.
 */
#[CoversClass(Acl::class)]
#[CoversClass(Principals::class)]
final class AnOwnerNobodyAnsweredTest extends TestCase
{
    private const ALICE = 'principals/alice';

    private const WORK = 'calendars/work';

    private const OWNER = '{DAV:}owner';

    /**
     * **§5's MUST, for the first of the two.** A server that announces
     * `access-control` and answers `404` has not contained the property.
     */
    public function testWhatAResourceSaysAboutItsOwnerIsNoLongerNothing(): void
    {
        $body = $this->propFind('<D:owner/>');

        self::assertStringContainsString('<d:owner/>', $body);
        self::assertSame(200, $this->statusOf($body, 'owner'));
    }

    /**
     * **And for the second**, which §5.2 gives the same two freedoms in the
     * same words: "Servers MAY implement DAV:group as protected property and
     * MAY return an empty DAV:group element as property value in case no group
     * information is available."
     */
    public function testAndTheSameOfItsGroup(): void
    {
        $body = $this->propFind('<D:group/>');

        self::assertStringContainsString('<d:group/>', $body);
        self::assertSame(200, $this->statusOf($body, 'group'));
    }

    /**
     * **What the resource keeps is what it says.** The empty element is the
     * floor of §5.1 and not a value, so a node that knows its owner is asked
     * before the floor is laid down — and the one request shows both: the
     * owner this node keeps, and the group it does not.
     */
    public function testWhatTheResourceKeepsIsWhatItSays(): void
    {
        $work = new MemoryPropertyCollection('work');

        $work->patchProperties([self::OWNER => self::hrefTo('/principals/bob')]);

        $body = $this->propFind('<D:owner/><D:group/>', $work);

        self::assertStringContainsString('<d:owner><d:href>/principals/bob</d:href></d:owner>', $body);
        self::assertSame(200, $this->statusOf($body, 'owner'));

        // And the floor for the one it does not keep, which a `404` would
        // have spelt `<d:group/>` just as well.
        self::assertStringContainsString('<d:group/>', $body);
        self::assertSame(200, $this->statusOf($body, 'group'));
    }

    /**
     * **And so is what a deployment answers for it.** Who owns a resource is
     * knowledge this library has no way of working out, so a listener of the
     * application's own is the one answer that must not be talked over
     * (R-ARC-02).
     */
    public function testAndSoIsWhatADeploymentAnswersForIt(): void
    {
        $server = $this->server();

        $server->events()->on(
            PropertiesRequested::class,
            static fn (PropertiesRequested $event) => $event->result()->set(
                self::OWNER,
                self::hrefTo('/principals/carol'),
            ),
        );

        $body = (string) $this->ask($server, '<D:owner/>')->body();

        self::assertStringContainsString('<d:owner><d:href>/principals/carol</d:href></d:owner>', $body);
    }

    /**
     * **Nobody may appoint themselves owner** (§5.1.2), which is the measured
     * reason the MAY of §5.1 is taken at all.
     */
    public function testNobodyMayAppointThemselvesOwner(): void
    {
        $body = $this->propPatch('<D:owner><D:href>/principals/mallory</D:href></D:owner>');

        self::assertSame(403, $this->statusOf($body, 'owner'));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
    }

    /**
     * Nor the group of the resource, for the same reason in the same words
     * (§5.2).
     */
    public function testNorTheGroupOfTheResource(): void
    {
        $body = $this->propPatch('<D:group><D:href>/principals/mallory</D:href></D:group>');

        self::assertSame(403, $this->statusOf($body, 'group'));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
    }

    /**
     * **And the forgery never reaches whoever reads it.** The refusal is only
     * half the answer: what matters is that the next `PROPFIND` says what the
     * resource says and not what a client wished. The store that would have
     * kept it is registered here, so the case fails the moment the guard is
     * taken away.
     */
    public function testAndTheForgeryNeverReachesWhoeverReadsIt(): void
    {
        $server = $this->server();

        $this->change($server, '<D:owner><D:href>/principals/mallory</D:href></D:owner>');

        $body = (string) $this->ask($server, '<D:owner/>')->body();

        self::assertStringNotContainsString('mallory', $body);
        self::assertStringContainsString('<d:owner/>', $body);
    }

    /**
     * **And taking one away is changing it.** RFC 4918 §15 words it of the
     * method and not of the instruction — "A protected property is one that
     * cannot be changed with a PROPPATCH request" — while §5.1.2's example
     * happens to show a `DAV:set`. A guard that read only what a request
     * writes would let a client empty the property instead.
     */
    public function testNorMayAnybodyTakeTheOwnerAway(): void
    {
        $body = $this->remove('<D:owner/>');

        self::assertSame(403, $this->statusOf($body, 'owner'));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
    }

    /**
     * Nor the collection of principals, from the plugin that answers that one
     * (§5.8).
     */
    public function testNorTheCollectionOfPrincipalsThatWay(): void
    {
        $body = $this->remove('<D:principal-collection-set/>', true);

        self::assertSame(403, $this->statusOf($body, 'principal-collection-set'));
    }

    /**
     * **The five of §5.3 to §5.7 need no MAY.** Each of those sections states
     * that the property is protected, and RFC 4918 §15 settles what a server
     * then owes a client that tries anyway.
     */
    #[DataProvider('theFiveTheServerComputes')]
    public function testNorAnyOfTheFiveTheServerComputes(string $local): void
    {
        $body = $this->propPatch(sprintf('<D:%s/>', $local));

        self::assertSame(403, $this->statusOf($body, $local));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function theFiveTheServerComputes(): iterable
    {
        yield '§5.3' => ['supported-privilege-set'];
        yield '§5.4' => ['current-user-privilege-set'];
        yield '§5.5' => ['acl'];
        yield '§5.6' => ['acl-restrictions'];
        yield '§5.7' => ['inherited-acl-set'];
    }

    /**
     * **Nor the collection of principals**, which §5.8 opens on "This
     * protected property of a resource contains a set of URLs". It is refused
     * by the plugin that answers it, each plugin protecting what it computes:
     * a server mounting one and not the other would otherwise refuse a
     * property nobody there can answer.
     */
    public function testNorTheCollectionOfPrincipals(): void
    {
        $body = $this->propPatch(
            '<D:principal-collection-set><D:href>/principals/mallory</D:href></D:principal-collection-set>',
            true,
        );

        self::assertSame(403, $this->statusOf($body, 'principal-collection-set'));
        self::assertStringContainsString('<d:cannot-modify-protected-property/>', $body);
    }

    /**
     * **And a property that is none of theirs is written as before.** A guard
     * that refused everything would be no guard at all.
     */
    public function testAPropertyThatIsNoneOfTheirsIsWrittenAsBefore(): void
    {
        $body = $this->propPatch('<X:note xmlns:X="http://example.com/ns">mine</X:note>', true);

        self::assertStringContainsString('note', $body);
        self::assertStringContainsString('<d:status>HTTP/1.1 200 OK</d:status>', $body);
        self::assertStringNotContainsString('cannot-modify-protected-property', $body);
    }

    /**
     * **Neither of them is offered to `allprop`** (§5), where a client has
     * named nothing and this section is expensive to answer.
     */
    public function testNeitherIsOfferedToAnAllpropRequest(): void
    {
        $work = new MemoryPropertyCollection('work');

        $body = (string) $this->ask($this->server($work), null)->body();

        self::assertStringNotContainsString('<d:owner', $body);
        self::assertStringNotContainsString('<d:group', $body);

        // And it costs the node the one question it was always going to be
        // asked, which is what withholding them is for: the floor asks for
        // nothing where nobody named anything.
        self::assertSame(1, $work->valuesAsked);
    }

    /**
     * **`propname` names both and asks the node for no value**, which is what
     * {@see \DavServices\Dav\IProperties::propertyNames()} exists for: a
     * request carrying names and no values must not pay for the values.
     */
    public function testPropnameNamesBothAndAsksTheNodeForNoValue(): void
    {
        $work = new MemoryPropertyCollection('work');

        $body = (string) $this->ask($this->server($work), null, 'propname')->body();

        self::assertStringContainsString('<d:owner/>', $body);
        self::assertStringContainsString('<d:group/>', $body);
        self::assertSame(0, $work->valuesAsked);
    }

    /**
     * A server with the access control plugin, alice signed in and holding
     * what it takes to read here and to write properties here.
     */
    private function server(?MemoryCollection $work = null, bool $withPrincipals = false): Server
    {
        $root = new MemoryCollection('');
        $calendars = new MemoryCollection('calendars');

        $calendars->add($work ?? new MemoryCollection('work'));
        $root->add($calendars);

        $server = new Server(new Tree($root));

        (new Acl($server, new ArrayPrivilegeResolver([
            '/' . self::ALICE => [self::WORK => ['{DAV:}read', '{DAV:}write-properties']],
        ])))->register(new Report($server));

        if ($withPrincipals) {
            (new Principals($server))->register();
        }

        // The store a forged value would have been kept in, so that refusing
        // the write is the only thing standing between a client and a value
        // the whole server would then read back.
        (new DeadProperties(new MemoryPropertyStorage()))->registerOn($server->events());

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith(self::ALICE),
        );

        $server->onMethod('PROPFIND', (new PropFind($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));

        return $server;
    }

    /**
     * One `PROPFIND`, as a client would send it.
     *
     * @param string|null $asked What stands between `DAV:prop`, or null for a
     *                           request that names nothing
     * @param string $form Which nameless form that is: `allprop` or `propname`
     */
    private function ask(Server $server, ?string $asked, string $form = 'allprop'): Response
    {
        $body = $asked === null
            ? sprintf('<D:propfind xmlns:D="DAV:"><D:%s/></D:propfind>', $form)
            : sprintf('<D:propfind xmlns:D="DAV:"><D:prop>%s</D:prop></D:propfind>', $asked);

        return $server->handle(new Request(
            'PROPFIND',
            '/calendars/work',
            headers: new Headers(['Depth' => '0']),
            body: new Body($body),
        ));
    }

    private function propFind(string $asked, ?MemoryCollection $work = null): string
    {
        return (string) $this->ask($this->server($work), $asked)->body();
    }

    private function propPatch(string $instructions, bool $withPrincipals = false): string
    {
        return (string) $this->change($this->server(null, $withPrincipals), $instructions)->body();
    }

    /**
     * One `PROPPATCH` whose instruction is a `DAV:remove` rather than a
     * `DAV:set`.
     */
    private function remove(string $names, bool $withPrincipals = false): string
    {
        $server = $this->server(null, $withPrincipals);

        return (string) $server->handle(new Request('PROPPATCH', '/calendars/work', body: new Body(sprintf(
            '<D:propertyupdate xmlns:D="DAV:"><D:remove><D:prop>%s</D:prop></D:remove></D:propertyupdate>',
            $names,
        ))))->body();
    }

    private function change(Server $server, string $instructions): Response
    {
        return $server->handle(new Request('PROPPATCH', '/calendars/work', body: new Body(sprintf(
            '<D:propertyupdate xmlns:D="DAV:"><D:set><D:prop>%s</D:prop></D:set></D:propertyupdate>',
            $instructions,
        ))));
    }

    /**
     * The status of the `propstat` a name stands in, which is how a client
     * reads one: the block it is in, never the response's own code.
     */
    private function statusOf(string $body, string $local): int
    {
        foreach (explode('<d:propstat>', $body) as $block) {
            if (!str_contains($block, sprintf('<d:%s/>', $local))
                && !str_contains($block, sprintf('<d:%s>', $local))) {
                continue;
            }

            foreach ([200, 403, 404] as $status) {
                if (str_contains($block, sprintf('<d:status>HTTP/1.1 %d ', $status))) {
                    return $status;
                }
            }
        }

        self::fail(sprintf('No propstat for "%s" in: %s', $local, $body));
    }

    /**
     * One `DAV:owner` holding one href, which is the whole of §5.1's grammar:
     * `<!ELEMENT owner (href?)>`.
     */
    private static function hrefTo(string $url): Element
    {
        $owner = new Element(self::OWNER);
        $href = new Element('{DAV:}href');

        $href->appendText($url);
        $owner->append($href);

        return $owner;
    }
}
