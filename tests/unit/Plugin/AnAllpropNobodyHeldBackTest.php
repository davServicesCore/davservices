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

use DavServices\Acl\PrincipalCollection;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\PropPatch;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Property\LiveProperties;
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
use DavServices\Tests\Unit\Backend\MemoryPrincipalBackend;
use DavServices\Tests\Unit\Backend\MemoryPropertyStorage;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §4 and §5, and RFC 4918 §9.1.
 *
 * **Twelve properties ask to be left out of an `allprop` answer, and ten were
 * handed over anyway.** RFC 3744 says it twice, once per section, and gives
 * the same reason both times. §4, after naming `DAV:displayname` and
 * `DAV:resourcetype` and before its own four:
 *
 * > This protocol defines the following additional properties for a
 * > principal. Since it can be expensive for a server to retrieve access
 * > control information, the name and value of these properties SHOULD NOT be
 * > returned by a PROPFIND allprop request (as defined in Section 12.14.1 of
 * > [RFC2518]).
 *
 * And §5, of its eight:
 *
 * > Since it is expensive, for many servers, to retrieve access control
 * > information, a PROPFIND allprop request (as defined in Section 12.14.1 of
 * > [RFC2518]) SHOULD NOT return the names and values of the properties
 * > defined in this section.
 *
 * Two of the twelve were held back from #230 onwards. Measured on 23.12.2026
 * against `5f0a499`, as alice holding `DAV:all` everywhere:
 *
 * | `allprop` on | handed over |
 * |---|---|
 * | `/calendars/work` | the five of §5.3–§5.7, and §5.8 |
 * | `/principals/alice` | those six, and §4.1, §4.2, §4.4 |
 * | `/principals/staff` | those nine, and §4.3 |
 *
 * **And a `propname` request paid for all of it.** That form carries names and
 * no values (RFC 4918 §9.1), which is what makes it the cheap question — and
 * the access control information both sentences call expensive was worked out
 * for it in full: the privilege tree built, the resolver asked what the asker
 * holds, and `DAV:acl` asked the resolver who holds anything here at all.
 * Nothing of that reaches the client, because `byStatus()` drops every value
 * under that form.
 *
 * **What is not held back matters as much.** §4's sentence begins "the
 * following additional properties", so `DAV:displayname` and
 * `DAV:resourcetype` — named in the paragraph above it, and RFC 4918's, not
 * this protocol's — are owed to an `allprop` request like any other, as is
 * every dead property (§9.1 has an `allprop` request ask for that memo's
 * own properties "plus dead properties"). So is
 * `DAV:current-user-principal`: it is RFC 5397's and neither sentence reaches
 * it, nor does the reason either sentence gives — who is signed in is one
 * href the server already has.
 *
 * **And `propname` is owed every name**, both sentences naming "a PROPFIND
 * allprop request" and nothing else. That is the one thing
 * {@see \DavServices\Dav\PropFindResult::wasNamed()} is shaped around, and
 * RFC 4918 §9.1 describes the whole arrangement — naming this memo as it
 * does so:
 *
 * > Note that 'allprop' does not return values for all live properties.
 * > WebDAV servers increasingly have expensively-calculated or lengthy
 * > properties (see [RFC3253] and [RFC3744]) and do not return all properties
 * > already. Instead, WebDAV clients can use propname requests to discover
 * > what live properties exist, and request named properties when retrieving
 * > values.
 *
 * So the names are the remedy for the withheld values, which is why holding a
 * *name* back would be the one thing that makes the withholding cost a client
 * anything at all.
 */
#[CoversClass(Acl::class)]
#[CoversClass(Principals::class)]
#[CoversClass(\DavServices\Acl\Principal::class)]
final class AnAllpropNobodyHeldBackTest extends TestCase
{
    private const ALICE = 'principals/alice';

    /** The five of §5.3 to §5.7, as a client writes them. */
    private const COMPUTED = [
        'supported-privilege-set',
        'current-user-privilege-set',
        'acl',
        'acl-restrictions',
        'inherited-acl-set',
    ];

    /** §4.1, §4.2, §4.3 and §4.4. */
    private const OF_A_PRINCIPAL = [
        'alternate-URI-set',
        'principal-URL',
        'group-member-set',
        'group-membership',
    ];

    /**
     * **§5's sentence, for the five this plugin computes.**
     */
    public function testAnAllpropRequestIsOfferedNoneOfTheFiveTheServerComputes(): void
    {
        $body = $this->ask('/calendars/work', null);

        foreach (self::COMPUTED as $name) {
            self::assertFalse($this->offers($body, $name), $name);
        }
    }

    /**
     * **Nor §5.8's**, which is the eighth of the same section and answered by
     * the other plugin.
     */
    public function testNorTheCollectionOfPrincipals(): void
    {
        self::assertFalse($this->offers($this->ask('/calendars/work', null), 'principal-collection-set'));
    }

    /**
     * **Nor any of the four a principal carries** (§4.1 to §4.4), which is
     * §4's own sentence about "the following additional properties for a
     * principal". The group is asked about rather than alice, because §4.3 is
     * the one of the four a server answers only where it has members to name.
     */
    public function testNorAnyOfTheFourAPrincipalCarries(): void
    {
        $body = $this->ask('/principals/staff', null);

        foreach (self::OF_A_PRINCIPAL as $name) {
            self::assertFalse($this->offers($body, $name), $name);
        }
    }

    /**
     * **But the two named above that sentence still come.** §4 opens on
     * "A principal MUST have a non-empty DAV:displayname property (defined in
     * Section 13.2 of [RFC2518]), and a DAV:resourcetype property", and only
     * then says "This protocol defines the following **additional**
     * properties". Those two are RFC 4918's and not this protocol's, so the
     * sentence does not reach them — and a principal that withheld its own
     * name from an `allprop` request would be unusable.
     */
    public function testButTheTwoNamedAboveThatSentenceStillCome(): void
    {
        $body = $this->ask('/principals/staff', null);

        self::assertTrue($this->offers($body, 'displayname'));
        self::assertTrue($this->offers($body, 'resourcetype'));
    }

    /**
     * **And so does a dead property**, which is what an `allprop` request is
     * mostly for: RFC 4918 §9.1 has that form ask for the properties of that
     * memo "plus dead properties", and
     * {@see \DavServices\Dav\IProperties::propertyNames()} is the only way a
     * server can learn of one.
     */
    public function testAndSoDoesADeadProperty(): void
    {
        $server = $this->server();

        $this->change($server, '/calendars/work', '<X:note xmlns:X="http://example.com/ns">mine</X:note>');

        self::assertStringContainsString('note', (string) $this->askOf($server, '/calendars/work', null)->body());
    }

    /**
     * **And so does who is signed in.** `DAV:current-user-principal` is
     * RFC 5397's, so neither sentence of this memo reaches it — and neither
     * does the reason both give, "expensive […] to retrieve access control
     * information": it is one href the server is holding already.
     */
    public function testAndSoDoesWhoIsSignedIn(): void
    {
        self::assertTrue($this->offers($this->ask('/calendars/work', null), 'current-user-principal'));
    }

    /**
     * **Each of the ten is still answered to whoever names it**, which is the
     * whole of what either sentence withholds: the `allprop` form, and no
     * other.
     */
    #[DataProvider('theTenThatWereHandedOver')]
    public function testEachIsStillAnsweredToWhoeverNamesIt(string $target, string $name): void
    {
        $body = $this->ask($target, sprintf('<D:%s/>', $name));

        self::assertTrue($this->offers($body, $name), $name);
        self::assertStringContainsString('<d:status>HTTP/1.1 200 OK</d:status>', $body);
    }

    /**
     * **And to an `allprop` request that includes it by name.** RFC 4918 §9.1
     * gives a client `DAV:include` "to define the properties to be returned in
     * addition to those defined by DAV:allprop", so one of these can still be
     * had without a second round trip.
     */
    #[DataProvider('theTenThatWereHandedOver')]
    public function testAndToAnAllpropRequestThatIncludesIt(string $target, string $name): void
    {
        $body = (string) $this->askOf($this->server(), $target, null, sprintf(
            '<D:allprop/><D:include><D:%s/></D:include>',
            $name,
        ))->body();

        self::assertTrue($this->offers($body, $name), $name);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function theTenThatWereHandedOver(): iterable
    {
        foreach (self::COMPUTED as $name) {
            yield $name => ['/calendars/work', $name];
        }

        yield 'principal-collection-set' => ['/calendars/work', 'principal-collection-set'];

        foreach (self::OF_A_PRINCIPAL as $name) {
            yield $name => ['/principals/staff', $name];
        }
    }

    /**
     * **And the one a principal really has arrives with its value**, not
     * merely as an element. §4.1 has the property contain "the URIs of
     * network resources with additional descriptive information about the
     * principal", and reserves the empty element for the other case: "the
     * value is empty if no alternate URI exists for the principal". The node
     * is what holds those URIs, so `Plugin\Principals` asks it for *that*
     * name and hands through what comes back — and a case that only looked
     * for the element would pass on an empty one, which says the opposite.
     */
    public function testAndTheOneTheNodeReallyHoldsArrivesWithItsValue(): void
    {
        self::assertStringContainsString(
            'mailto:alice@example.test',
            $this->ask('/' . self::ALICE, '<D:alternate-URI-set/>'),
        );
    }

    /**
     * **A `propname` request is owed every name**, both sentences naming the
     * `allprop` form alone.
     */
    public function testAPropnameRequestNamesThemAll(): void
    {
        $body = $this->ask('/principals/staff', null, '<D:propname/>');

        foreach ([...self::COMPUTED, 'principal-collection-set', ...self::OF_A_PRINCIPAL] as $name) {
            self::assertTrue($this->offers($body, $name), $name);
        }
    }

    /**
     * **Even to somebody who may not read what they say.** §3.6 and §3.7 give
     * `DAV:read-acl` and `DAV:read-current-user-privilege-set` control over
     * "the use of PROPFIND to retrieve the DAV:acl property of the resource"
     * and its fellow — over the *value*. What a `propname` request asks is
     * whether the resource has them at all, and §5 has already answered that
     * for every resource of this protocol: it "MUST contain the following
     * properties". RFC 4918 §9.1 names the exception this is not, and names
     * its shape: where "a principal does not have the right to know whether a
     * particular property exists, then the property MAY be silently excluded
     * from the response" — left out, never refused.
     *
     * Measured on 23.12.2026 against `5f0a499`, this server answered such a
     * request `403 Forbidden` for both names, which is neither reading.
     */
    public function testEvenToSomebodyWhoMayNotReadWhatTheySay(): void
    {
        $body = (string) $this->askOf(
            $this->server(new ArrayPrivilegeResolver([
                '/' . self::ALICE => ['calendars/work' => ['{DAV:}read']],
            ])),
            '/calendars/work',
            null,
            '<D:propname/>',
        )->body();

        foreach (self::COMPUTED as $name) {
            self::assertTrue($this->offers($body, $name), $name);
        }

        self::assertStringNotContainsString('403', $body);
    }

    /**
     * **And pays nothing for them.** That form carries no values (RFC 4918
     * §9.1), so working out what both sentences call expensive is work thrown
     * away — the resolver is not asked once more than the guard on the method
     * asks.
     */
    public function testAndPaysNothingForThem(): void
    {
        self::assertSame($this->guardAlone(), $this->lookupsFor('/calendars/work', null, '<D:propname/>'));
    }

    /**
     * **Nor does an `allprop` request**, which is the point of withholding
     * them: a listing of two hundred members would otherwise ask the resolver
     * about each.
     */
    public function testNorDoesAnAllpropRequest(): void
    {
        self::assertSame($this->guardAlone(), $this->lookupsFor('/calendars/work', null));
    }

    /**
     * **Whereas naming them costs what it costs**, which is the "not" to both
     * of those: a client that asks is answered, and the work is done then.
     */
    public function testWhereasNamingThemCostsWhatItCosts(): void
    {
        self::assertGreaterThan(
            $this->guardAlone(),
            $this->lookupsFor('/calendars/work', '<D:acl/><D:current-user-privilege-set/>'),
        );
    }

    /**
     * **And the report that reads the list still reads it** (§9.2), because
     * every reader inside this library asks by name.
     */
    public function testTheReportThatReadsTheListStillReadsIt(): void
    {
        $server = $this->server(withReport: true);

        $response = $server->handle(new Request(
            'REPORT',
            '/calendars/work',
            headers: new Headers(['Depth' => '0']),
            body: new Body('<D:acl-principal-prop-set xmlns:D="DAV:"><D:prop><D:displayname/></D:prop>'
                . '</D:acl-principal-prop-set>'),
        ));

        self::assertSame(207, $response->status());
        self::assertStringContainsString('/principals/alice', (string) $response->body());
    }

    /**
     * How many questions the resolver is asked for a `PROPFIND` that names one
     * property no plugin here answers — which is the guard on the method and
     * nothing else.
     */
    private function guardAlone(): int
    {
        return $this->lookupsFor('/calendars/work', '<D:displayname/>');
    }

    private function lookupsFor(string $target, ?string $asked, string $form = '<D:allprop/>'): int
    {
        $resolver = new ArrayPrivilegeResolver($this->rules());

        $this->askOf($this->server($resolver), $target, $asked, $form);

        return $resolver->lookups;
    }

    private function ask(string $target, ?string $asked, string $form = '<D:allprop/>'): string
    {
        return (string) $this->askOf($this->server(), $target, $asked, $form)->body();
    }

    private function askOf(Server $server, string $target, ?string $asked, string $form = '<D:allprop/>'): Response
    {
        $body = $asked === null
            ? sprintf('<D:propfind xmlns:D="DAV:">%s</D:propfind>', $form)
            : sprintf('<D:propfind xmlns:D="DAV:"><D:prop>%s</D:prop></D:propfind>', $asked);

        return $server->handle(new Request(
            'PROPFIND',
            $target,
            headers: new Headers(['Depth' => '0']),
            body: new Body($body),
        ));
    }

    private function change(Server $server, string $target, string $instructions): Response
    {
        return $server->handle(new Request('PROPPATCH', $target, body: new Body(sprintf(
            '<D:propertyupdate xmlns:D="DAV:"><D:set><D:prop>%s</D:prop></D:set></D:propertyupdate>',
            $instructions,
        ))));
    }

    /**
     * Whether the answer carries this property at all, under either spelling —
     * `<d:acl/>` where it is empty or valueless, `<d:acl>` where it holds
     * something.
     */
    private function offers(string $body, string $local): bool
    {
        return str_contains($body, sprintf('<d:%s/>', $local))
            || str_contains($body, sprintf('<d:%s>', $local));
    }

    private function server(?ArrayPrivilegeResolver $resolver = null, bool $withReport = false): Server
    {
        $root = new MemoryCollection('');
        $calendars = new MemoryCollection('calendars');

        $calendars->add(new MemoryCollection('work'));
        $root->add($calendars);
        $root->add(new PrincipalCollection('principals', new MemoryPrincipalBackend(
            new PrincipalInfo('alice', 'Alice Ashton', ['mailto:alice@example.test'], ['staff']),
            new PrincipalInfo('staff', 'The staff', [], [], ['alice']),
        )));

        $server = new Server(new Tree($root));
        $report = new Report($server);

        (new Acl($server, $resolver ?? new ArrayPrivilegeResolver($this->rules())))->register($report);
        (new Principals($server))->register();
        (new DeadProperties(new MemoryPropertyStorage()))->registerOn($server->events());

        // The live properties every server answers, `DAV:resourcetype` among
        // them — which §4 makes a principal report `DAV:principal` in.
        $server->events()->on(PropertiesRequested::class, (new LiveProperties())(...));

        if ($withReport) {
            $report->register();
        }

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith(self::ALICE),
        );

        $server->onMethod('PROPFIND', (new PropFind($server))(...));
        $server->onMethod('PROPPATCH', (new PropPatch($server))(...));

        return $server;
    }

    /**
     * Alice holds everything everywhere, so that nothing here is withheld for
     * want of a privilege and the only reason a property is missing is the
     * form of the question.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function rules(): array
    {
        return [
            '/' . self::ALICE => [
                'calendars/work' => ['{DAV:}all'],
                self::ALICE => ['{DAV:}all'],
                'principals/staff' => ['{DAV:}all'],
            ],
        ];
    }
}
