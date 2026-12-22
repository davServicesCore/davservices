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

use DavServices\Acl\Report\AclPrincipalPropSet;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §3.6, §3.7, §9.2 and §12.2.
 *
 * **Two privileges were offered and guarded nothing.** The tree this server
 * reports in `DAV:supported-privilege-set` has held `DAV:read-acl` and
 * `DAV:read-current-user-privilege-set` since P3-07, as children of
 * `DAV:all` beside `DAV:read`, and a deployment could
 * grant or withhold either — and whichever it did, both properties were
 * handed to every reader. The memo gives each privilege one sentence and
 * neither is conditional:
 *
 * > The DAV:read-acl privilege controls the use of PROPFIND to retrieve the
 * > DAV:acl property of the resource.
 *
 * > The DAV:read-current-user-privilege-set privilege controls the use of
 * > PROPFIND to retrieve the DAV:current-user-privilege-set property of the
 * > resource.
 *
 * **§12.2 is a security section about exactly the first of them.** A
 * world-readable `DAV:acl` lets anybody mount "an exhaustive search for those
 * resources that have inadvertently left themselves in a vulnerable state",
 * and the advice it gives — "read-acl privileges should not be granted to
 * unauthenticated principals" — could not be followed where the privilege was
 * never asked for.
 *
 * **The refusal is `403` and never `404`.** §3 has "Servers MUST report a 403
 * 'Forbidden' error if access is denied, except in the case where the
 * privilege restricts the ability to know the resource exists, in which case
 * 404 'Not Found' may be returned" — and neither of these two restricts that:
 * the client is holding the resource already. A `404` would say the property
 * is not there, against §5's "HTTP resources that support the WebDAV Access
 * Control Protocol MUST contain the following properties".
 *
 * **It is the property that is refused, not the request.** §3.6 controls "the
 * use of PROPFIND to retrieve the DAV:acl property", not the use of PROPFIND,
 * so the other properties of the same request are answered as before and the
 * refusal rides in the `207` as a `propstat` of its own — which RFC 4918
 * §14.22 is shaped for and this library already documents in
 * {@see \DavServices\Dav\PropFindResult::set()}.
 *
 * **The two are separate, and the memo says why.** §3.7: "This privilege is
 * separate from DAV:read-acl because there is a need to allow most users
 * access to the privileges permitted the current user (due to its use in
 * creating the UI), while the full ACL contains information that may not be
 * appropriate for the current authenticated user." So a deployment that gives
 * out one and not the other is the expected case rather than an odd one, and
 * a guard that asked once for both would defeat the reason they are two.
 *
 * What is **not** guarded here matters as much: §3.6 and §3.7 name one
 * property each, so `DAV:supported-privilege-set`, `DAV:acl-restrictions` and
 * `DAV:inherited-acl-set` stay answered to whoever may read the resource.
 */
#[CoversClass(Acl::class)]
#[CoversClass(AclPrincipalPropSet::class)]
final class APrivilegeThatGuardedNothingTest extends TestCase
{
    private const ALICE = 'principals/alice';

    private const BOB = '/principals/bob';

    private const WORK = 'calendars/work';

    private const READ = '{DAV:}read';

    private const READ_ACL = '{DAV:}read-acl';

    private const READ_CURRENT_USER = '{DAV:}read-current-user-privilege-set';

    /**
     * **§3.6, the whole sentence.** Alice may read this collection and holds
     * nothing else; the list of who may do what is not hers to see.
     */
    public function testTheListIsRefusedToWhoeverMayNotReadIt(): void
    {
        $body = $this->propFind([self::WORK => [self::READ]], ['acl']);

        self::assertStringContainsString('<d:acl/>', $body);
        self::assertStringContainsString('<d:status>HTTP/1.1 403 Forbidden</d:status>', $body);
    }

    /**
     * **And nothing of what it would have said.** A refusal that still
     * carried the entries would be §12.2's "exhaustive search" with an extra
     * step, so the value is never worked out at all.
     */
    public function testAndNotOneOfTheEntriesItWouldHaveCarried(): void
    {
        $body = $this->propFind([self::WORK => [self::READ]], ['acl']);

        self::assertStringNotContainsString(self::BOB, $body);
        self::assertStringNotContainsString('<d:grant>', $body);
    }

    /**
     * **§3.7, the whole sentence.** The set a client greys its buttons out
     * from is its own privilege, and holding `DAV:read` is not holding it.
     */
    public function testWhatTheAskerMayDoIsRefusedOnItsOwnPrivilege(): void
    {
        $body = $this->propFind([self::WORK => [self::READ]], ['current-user-privilege-set']);

        self::assertStringContainsString('<d:current-user-privilege-set/>', $body);
        self::assertStringContainsString('<d:status>HTTP/1.1 403 Forbidden</d:status>', $body);
        self::assertStringNotContainsString('<d:privilege>', $body);
    }

    /**
     * **And the other half of each guard**: where the privilege is held, the
     * answer is the one RFC 3744 §5.5 asks for, as before.
     */
    public function testTheListIsHandedOverWhereThatPrivilegeIsHeld(): void
    {
        $body = $this->propFind([self::WORK => [self::READ, self::READ_ACL]], ['acl']);

        self::assertStringContainsString('<d:status>HTTP/1.1 200 OK</d:status>', $body);
        self::assertStringContainsString(self::BOB, $body);
    }

    /**
     * The same for §5.4's set, aggregates and all.
     */
    public function testWhatTheAskerMayDoIsHandedOverWhereItsPrivilegeIsHeld(): void
    {
        $body = $this->propFind(
            [self::WORK => [self::READ, self::READ_CURRENT_USER]],
            ['current-user-privilege-set'],
        );

        self::assertStringContainsString('<d:privilege><d:read/></d:privilege>', $body);
        self::assertStringNotContainsString('403', $body);
    }

    /**
     * **§3.7's own reason, measured.** "This privilege is separate from
     * DAV:read-acl" — so one request asking for both, from a principal
     * holding one of the two, comes back with one answer and one refusal.
     */
    public function testTheTwoAreAskedSeparately(): void
    {
        $body = $this->propFind(
            [self::WORK => [self::READ, self::READ_ACL]],
            ['acl', 'current-user-privilege-set'],
        );

        self::assertStringContainsString('<d:status>HTTP/1.1 200 OK</d:status>', $body);
        self::assertStringContainsString(self::BOB, $body);
        self::assertStringContainsString('<d:current-user-privilege-set/>', $body);
        self::assertStringContainsString('<d:status>HTTP/1.1 403 Forbidden</d:status>', $body);
    }

    /**
     * **And the three properties these two sentences do not name are not
     * swept up with them.** §3.6 and §3.7 each control one property; a guard
     * that took the section as being about access control properties in
     * general would refuse a reader the tree it is meant to discover the
     * privileges from.
     */
    public function testTheOtherThreePropertiesAreNotTouched(): void
    {
        $body = $this->propFind(
            [self::WORK => [self::READ]],
            ['supported-privilege-set', 'acl-restrictions', 'inherited-acl-set'],
        );

        self::assertStringContainsString('<d:supported-privilege-set>', $body);
        self::assertStringContainsString('<d:acl-restrictions>', $body);
        self::assertStringContainsString('<d:inherited-acl-set/>', $body);
        self::assertStringNotContainsString('403', $body);
    }

    /**
     * **§3's aggregation, not the names somebody wrote.** "If a principal is
     * granted or denied an aggregate privilege, it is semantically equivalent
     * to granting or denying each of the aggregated privileges individually"
     * — and `DAV:all` aggregates both of these, so one grant answers both
     * questions.
     */
    public function testAnAggregateThatContainsThemIsEnough(): void
    {
        $body = $this->propFind([self::WORK => ['{DAV:}all']], ['acl', 'current-user-privilege-set']);

        self::assertStringContainsString(self::BOB, $body);
        self::assertStringContainsString('<d:privilege><d:all/></d:privilege>', $body);
        self::assertStringNotContainsString('403', $body);
    }

    /**
     * **The question is asked of each resource, not of the request.** §3.6
     * controls retrieval of "the DAV:acl property **of the resource**", and
     * a listing is many resources: alice may read the list on one member of
     * this collection and not on the other.
     */
    public function testTheQuestionIsAskedOfEachResource(): void
    {
        $body = $this->propFind(
            [
                'calendars' => [self::READ],
                self::WORK => [self::READ, self::READ_ACL],
                'calendars/private' => [self::READ],
            ],
            ['acl'],
            target: '/calendars',
            depth: '1',
        );

        self::assertStringContainsString('HTTP/1.1 200 OK', $this->responseFor($body, '/calendars/work/'));
        self::assertStringContainsString(
            'HTTP/1.1 403 Forbidden',
            $this->responseFor($body, '/calendars/private/'),
        );
    }

    /**
     * **§12.2's advice, now followable.** "read-acl privileges should not be
     * granted to unauthenticated principals" — an entry for
     * `DAV:unauthenticated` (§5.5.1) that grants reading and nothing else now
     * means what it says, where before it handed the whole list to anybody.
     */
    public function testNobodySignedInIsRefusedTheListTheyMayStillReadAround(): void
    {
        $body = $this->propFind(
            [],
            ['acl'],
            who: null,
            rules: ['{DAV:}unauthenticated' => [self::WORK => [self::READ]]],
        );

        self::assertStringContainsString('<d:status>HTTP/1.1 403 Forbidden</d:status>', $body);
        self::assertStringNotContainsString(self::BOB, $body);
    }

    /**
     * **Concealment does not reach this refusal.** R-ACL-06 lets a deployment
     * answer `404` where `DAV:read` is missing, because §3 allows that "in
     * the case where the privilege restricts the ability to know the resource
     * exists". `DAV:read-acl` restricts no such thing — the resource is in
     * the client's hands — and a `404` on the property would deny that it
     * exists, against §5's "MUST contain the following properties".
     */
    public function testConcealmentDoesNotTurnTheRefusalIntoAMissingProperty(): void
    {
        $body = $this->propFind([self::WORK => [self::READ]], ['acl'], concealing: true);

        self::assertStringContainsString('<d:status>HTTP/1.1 403 Forbidden</d:status>', $body);
        self::assertStringNotContainsString('404', $body);
    }

    /**
     * **§9.2's report is the same information by another door.** The
     * `DAV:acl-principal-prop-set` report "returns, for all principals in the
     * DAV:acl property (of the Request-URI) […] the value of the properties
     * specified in the REPORT request body" — so a client that may not read
     * the list would need one more request and nothing else to mount §12.2's
     * "exhaustive search for those resources that have inadvertently left
     * themselves in a vulnerable state".
     *
     * **§3's first sentence is what shuts it**: "Ability to perform a given
     * method on a resource MUST be controlled by one or more privileges." The
     * ability is the same ability, and `DAV:read-acl` is the privilege this
     * memo defines for it.
     */
    public function testTheListIsNotReachableThroughTheReportEither(): void
    {
        $response = $this->report([self::WORK => [self::READ]]);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('<d:need-privileges>', (string) $response->body());
        self::assertStringContainsString('<d:read-acl/>', (string) $response->body());
    }

    /**
     * **And the report still runs for whoever may read the list**, which is
     * what §9.2's "Support for this report is REQUIRED" asks of this server.
     */
    public function testTheReportStillRunsForWhoeverMayReadTheList(): void
    {
        $response = $this->report([self::WORK => [self::READ, self::READ_ACL]]);

        self::assertSame(207, $response->status());
        self::assertStringContainsString(self::BOB, (string) $response->body());
    }

    /**
     * One `DAV:acl-principal-prop-set` report on the collection.
     *
     * @param array<string, list<string>> $granted What alice holds, by path
     */
    private function report(array $granted): Response
    {
        $server = new Server(new Tree($this->tree()));
        $report = new Report($server);

        (new Acl($server, new ArrayPrivilegeResolver($this->rules($granted))))->register($report);
        $report->register();

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith(self::ALICE),
        );

        return $server->handle(new Request(
            'REPORT',
            '/calendars/work',
            headers: new Headers(['Depth' => '0']),
            body: new Body('<D:acl-principal-prop-set xmlns:D="DAV:"><D:prop><D:displayname/></D:prop>'
                . '</D:acl-principal-prop-set>'),
        ));
    }

    /**
     * One `PROPFIND`, as a client would send it.
     *
     * @param array<string, list<string>> $granted What alice holds, by path
     * @param list<string> $properties The names asked for, without their
     *                                 namespace prefix
     * @param array<string, array<string, list<string>>>|null $rules The whole
     *                                                               rule set, where the case is not about alice — which is how
     *                                                               an entry for `DAV:unauthenticated` (§5.5.1) is written
     */
    private function propFind(
        array $granted,
        array $properties,
        string $target = '/calendars/work',
        string $depth = '0',
        ?string $who = self::ALICE,
        bool $concealing = false,
        ?array $rules = null,
    ): string {
        $server = new Server(new Tree($this->tree()));

        (new Acl(
            $server,
            new ArrayPrivilegeResolver($rules ?? $this->rules($granted)),
            null,
            $concealing,
        ))->register(new Report($server));

        if ($who !== null) {
            $server->events()->on(
                CurrentPrincipalRequested::class,
                static fn (CurrentPrincipalRequested $event) => $event->answerWith($who),
            );
        }

        $propFind = new PropFind($server);

        $server->onMethod('PROPFIND', $propFind(...));

        $asked = '';

        foreach ($properties as $property) {
            $asked .= sprintf('<D:%s/>', $property);
        }

        return (string) $server->handle(new Request(
            'PROPFIND',
            $target,
            headers: new Headers(['Depth' => $depth]),
            body: new Body(sprintf('<D:propfind xmlns:D="DAV:"><D:prop>%s</D:prop></D:propfind>', $asked)),
        ))->body();
    }

    /**
     * What alice holds, with bob holding the read that puts him in the list.
     *
     * @param array<string, list<string>> $granted Alice's holding, by path
     *
     * @return array<string, array<string, list<string>>>
     */
    private function rules(array $granted): array
    {
        return [
            '/' . self::ALICE => $granted,
            self::BOB => [self::WORK => [self::READ]],
        ];
    }

    /**
     * The one `DAV:response` block of a listing that is about a given URL.
     */
    private function responseFor(string $body, string $href): string
    {
        foreach (explode('<d:response>', $body) as $block) {
            if (str_contains($block, sprintf('<d:href>%s</d:href>', $href))) {
                return $block;
            }
        }

        self::fail(sprintf('No response for "%s" in: %s', $href, $body));
    }

    private function tree(): MemoryCollection
    {
        $root = new MemoryCollection('');
        $calendars = new MemoryCollection('calendars');

        $calendars->add(new MemoryCollection('work'));
        $calendars->add(new MemoryCollection('private'));
        $root->add($calendars);

        return $root;
    }
}
