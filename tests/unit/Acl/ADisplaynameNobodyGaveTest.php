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

use DavServices\Acl\Principal;
use DavServices\Acl\PrincipalCollection;
use DavServices\Acl\Report\PrincipalPropertySearch;
use DavServices\Acl\SearchableProperty;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Property\LiveProperties;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Acl;
use DavServices\Plugin\Principals;
use DavServices\Tests\Unit\Backend\MemoryPrincipalBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §4, §1, §5.8 and §9.4.
 *
 * **A principal nobody named had no name at all.** RFC 3744 §4, in its first
 * paragraph: "A principal MUST have a non-empty DAV:displayname property
 * (defined in Section 13.2 of [RFC2518]), and a DAV:resourcetype property".
 * Measured on 23.12.2026 against `c710b64`, a principal whose backend gave no
 * display name answered `404 Not Found` for it, carried it in no `allprop`
 * answer, and did not even name it in a `propname` answer.
 *
 * **The memo says it four times, and the other three say why.** §1:
 *
 * > There is no guarantee that the URLs identifying principals will be
 * > meaningful to a human. For example, http://www.example.com/u/256432 and
 * > http://www.example.com/people/Greg.Stein are both valid URLs that could
 * > be used to identify the same principal. To remedy this, every principal
 * > resource has the DAV:displayname property containing a human-readable
 * > name for the principal.
 *
 * §5.8 expects a user agent to "retrieve the DAV:displayname property […] of
 * all principals on that server, thereby yielding human-readable names for
 * each principal that could be displayed in a user interface". And §9.4, of
 * the report that looks a principal up by name: "This is done by searching
 * over DAV:displayname, which is defined on all principals." Measured the
 * same day, two of three principals could not be found by it at all.
 *
 * **So the node lays a floor under the name, and nothing more.** Whoever
 * knows what a person is called keeps the word: the backend's display name
 * stands where there is one. Only where nobody has said does the member name
 * answer — the one name this server does know for this principal, and the one
 * a path is built from, so it is the same under every URL the principal has
 * (RFC 4918 §15.2: the value "SHOULD have the same value independent of the
 * Request-URI used to retrieve it").
 *
 * **It is a floor and not a remedy**, which §1's own example says plainly:
 * a deployment whose member names read `256432` gains a `DAV:displayname`
 * that is no more human-readable than the URL was. §4's MUST is kept either
 * way, and §1's purpose stays where only a deployment can serve it. That is
 * the same division {@see \DavServices\Plugin\Acl} draws for `DAV:owner`: the
 * source of a value is a deployment's, its presence is not.
 */
#[CoversClass(Principal::class)]
#[CoversClass(PrincipalInfo::class)]
final class ADisplaynameNobodyGaveTest extends TestCase
{
    private const DISPLAY_NAME = '{DAV:}displayname';

    /**
     * **§4's MUST, at the node that answers it.**
     */
    public function testAPrincipalNobodyNamedIsCalledByTheNameTheServerKnows(): void
    {
        self::assertSame(
            ['{DAV:}displayname' => 'bob'],
            (new Principal(new PrincipalInfo('bob')))->properties([self::DISPLAY_NAME]),
        );
    }

    /**
     * **And offers it**, which is what an `allprop` request learns a resource
     * has — §4's sentence about `allprop` names its own four properties and
     * not this one, `DAV:displayname` being RFC 4918's.
     */
    public function testAndOffersItLikeAnyOther(): void
    {
        self::assertSame(
            ['{DAV:}displayname'],
            (new Principal(new PrincipalInfo('bob')))->propertyNames(),
        );
    }

    /**
     * **Whoever knows keeps the word.** The floor is under the backend's
     * answer and never over it: a server that replaced a chosen name with a
     * login would be the thing §1 asks it to remedy.
     */
    public function testWhatTheBackendSaidIsWhatComesBack(): void
    {
        self::assertSame(
            ['{DAV:}displayname' => 'Alice Ashton'],
            (new Principal(new PrincipalInfo('alice', 'Alice Ashton')))->properties([self::DISPLAY_NAME]),
        );
    }

    /**
     * **An empty answer is nobody answering**, because §4 does not ask for the
     * property, it asks for a **non-empty** one — and a value of spaces is no
     * more "suitable for presentation to a user" (RFC 4918 §15.2) than no
     * value is. A backend reading an attribute that exists and is blank says
     * nothing about the person, and gets the floor like any other silence.
     *
     * @param string $given What the backend answered
     */
    #[DataProvider('silences')]
    public function testAnEmptyNameIsNobodyHavingSaid(string $given): void
    {
        self::assertSame(
            ['{DAV:}displayname' => 'bob'],
            (new Principal(new PrincipalInfo('bob', $given)))->properties([self::DISPLAY_NAME]),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function silences(): iterable
    {
        yield 'nothing at all' => [''];
        yield 'a space' => [' '];
        yield 'spaces and a tab' => ["  \t "];
        yield 'a line break' => ["\n"];
    }

    /**
     * **A name that only looks blank is a name.** The test is emptiness and
     * not tidiness: `0` is a name a directory may really hold, and PHP's own
     * notion of falsehood is not §4's notion of empty.
     */
    public function testButAZeroIsSomethingSomebodySaid(): void
    {
        self::assertSame(
            ['{DAV:}displayname' => '0'],
            (new Principal(new PrincipalInfo('bob', '0')))->properties([self::DISPLAY_NAME]),
        );
    }

    /**
     * **And the surrounding space of a real name is left alone**, because
     * `DAV:displayname` takes "Any text." (RFC 4918 §15.2) and this node is
     * not the place that decides how a deployment spells things.
     */
    public function testAndANameWithSpaceAroundItIsHandedOverAsGiven(): void
    {
        self::assertSame(
            ['{DAV:}displayname' => ' Alice Ashton '],
            (new Principal(new PrincipalInfo('alice', ' Alice Ashton ')))->properties([self::DISPLAY_NAME]),
        );
    }

    /**
     * **Nothing else is invented here**, which is the "not" to the floor:
     * `DAV:alternate-URI-set` is still kept off the offered list (RFC 3744
     * §4's own sentence about `allprop`), and a name this node does not hold
     * is still answered by nobody.
     */
    public function testButNothingElseIsInventedHere(): void
    {
        $node = new Principal(new PrincipalInfo('bob'));

        self::assertSame([], $node->properties(['{DAV:}getetag']));
        self::assertNotContains('{DAV:}alternate-URI-set', $node->propertyNames());
    }

    /**
     * **A principal with no member name is refused**, and that is what makes
     * the floor non-empty. The member name "is what a path is built from", so
     * a principal without one has no URL either — and §4 wants a non-empty
     * `DAV:displayname`, which a floor of nothing would not be.
     */
    public function testAPrincipalWithoutAMemberNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A principal needs a member name');

        new PrincipalInfo('');
    }

    /**
     * **And a member name of nothing but space is refused too**, for the same
     * reason: a path segment of spaces addresses nothing a client can reach.
     */
    public function testAndOneOfNothingButSpaceIsRefusedToo(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PrincipalInfo('  ');
    }

    /**
     * **The `PROPFIND` that used to answer `404`.**
     */
    public function testThroughAServerTheAnswerIsNoLongerMissing(): void
    {
        $body = $this->ask('/principals/bob', '<D:prop><D:displayname/></D:prop>');

        self::assertSame(200, $this->statusOf($body, 'displayname'));
        self::assertStringContainsString('<d:displayname>bob</d:displayname>', $body);
    }

    /**
     * **And a group nobody named is a principal as much as a person is**
     * (§4 says "A principal", and §9.4's example searches a group by name).
     */
    public function testAndTheSameOfAGroup(): void
    {
        $body = $this->ask('/principals/staff', '<D:prop><D:displayname/></D:prop>');

        self::assertSame(200, $this->statusOf($body, 'displayname'));
        self::assertStringContainsString('<d:displayname>staff</d:displayname>', $body);
    }

    /**
     * **An `allprop` answer carries it**, which §5.8 has a user agent walk the
     * principal collections for.
     */
    public function testAnAllpropAnswerCarriesIt(): void
    {
        self::assertStringContainsString(
            '<d:displayname>bob</d:displayname>',
            $this->ask('/principals/bob', '<D:allprop/>'),
        );
    }

    /**
     * **And a `propname` answer names it**, which is how a client discovers
     * that a resource has a property at all (RFC 4918 §9.1).
     */
    public function testAndAPropnameAnswerNamesIt(): void
    {
        self::assertSame(200, $this->statusOf($this->ask('/principals/bob', '<D:propname/>'), 'displayname'));
    }

    /**
     * **And the report that looks a principal up by name finds it** — §9.4:
     * "This is done by searching over DAV:displayname, which is defined on all
     * principals." Measured against `c710b64`, this search found nobody but
     * the one principal the backend had named.
     */
    public function testAndTheSearchByNameFindsSomebodyNobodyNamed(): void
    {
        $body = (string) $this->server()->handle(new Request(
            'REPORT',
            '/principals',
            headers: new Headers(['Depth' => '0']),
            body: new Body(
                '<D:principal-property-search xmlns:D="DAV:"><D:property-search>'
                . '<D:prop><D:displayname/></D:prop><D:match>bob</D:match></D:property-search>'
                . '<D:prop><D:displayname/></D:prop></D:principal-property-search>',
            ),
        ))->body();

        self::assertStringContainsString('/principals/bob', $body);
    }

    /**
     * Whichever propstat carries this property, as a status code.
     */
    private function statusOf(string $body, string $local): int
    {
        foreach (explode('<d:propstat>', $body) as $part) {
            if (!str_contains($part, '<d:' . $local . '/>') && !str_contains($part, '<d:' . $local . '>')) {
                continue;
            }

            foreach ([200, 403, 404] as $status) {
                if (str_contains($part, sprintf('<d:status>HTTP/1.1 %d ', $status))) {
                    return $status;
                }
            }
        }

        self::fail(sprintf('No propstat of this answer carries DAV:%s: %s', $local, $body));
    }

    private function ask(string $target, string $asked): string
    {
        return (string) $this->server()->handle(new Request(
            'PROPFIND',
            $target,
            headers: new Headers(['Depth' => '0']),
            body: new Body(sprintf('<D:propfind xmlns:D="DAV:">%s</D:propfind>', $asked)),
        ))->body();
    }

    /**
     * One principal the backend named, one it did not, and a group it did not
     * either — so that the only difference between the three is whether
     * anybody said what they are called.
     */
    private function server(): Server
    {
        $root = new MemoryCollection('');

        $root->add(new PrincipalCollection('principals', new MemoryPrincipalBackend(
            new PrincipalInfo('alice', 'Alice Ashton'),
            new PrincipalInfo('bob'),
            new PrincipalInfo('staff', null, [], [], ['alice', 'bob']),
        )));

        $server = new Server(new Tree($root));
        $report = new Report($server);

        (new Acl($server, new ArrayPrivilegeResolver([
            '/principals/alice' => [
                'principals' => ['{DAV:}all'],
                'principals/alice' => ['{DAV:}all'],
                'principals/bob' => ['{DAV:}all'],
                'principals/staff' => ['{DAV:}all'],
            ],
        ])))->register($report);

        (new Principals($server))->register();
        $server->events()->on(PropertiesRequested::class, (new LiveProperties())(...));

        $report->on(
            '{DAV:}principal-property-search',
            (new PrincipalPropertySearch($server, SearchableProperty::standard()))(...),
        );
        $report->register();

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/alice'),
        );

        $server->onMethod('PROPFIND', (new PropFind($server))(...));

        return $server;
    }
}
