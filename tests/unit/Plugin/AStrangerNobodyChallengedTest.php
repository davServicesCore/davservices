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

use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\PropFindForm;
use DavServices\Dav\PropFindResult;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\Forbidden;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Auth\Basic;
use DavServices\Plugin\Principals;
use DavServices\Tests\Unit\Backend\MemoryAuthBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Element;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 6764 §6 step 5 and §7's second bullet, against
 * RFC 5397 §3.
 *
 * **Two MUSTs that read like a contradiction.** RFC 6764 §7: "Servers MUST
 * force authentication for "PROPFIND" requests that retrieve the
 * DAV:current-user-principal property to ensure that the value of the
 * DAV:current-user-principal property returned corresponds to the
 * principal-URL of the user making the request." RFC 5397 §3, of the same
 * property: "When authentication has not been done or has failed, this
 * property MUST contain the DAV:unauthenticated pseudo-principal." One says
 * do not answer a stranger, the other says what to answer a stranger with.
 *
 * **The scope of the first settles it, and §6 is where the scope is
 * written.** Step 5 of the bootstrapping procedure: "The client does a
 * "PROPFIND" [RFC4918] request with the request URI set to the initial
 * "context path". The body of the request SHOULD include the
 * DAV:current-user-principal [RFC5397] property as one of the properties to
 * return. … The server will use the HTTP authentication procedure outlined in
 * [RFC2617] or use some other appropriate authentication schemes to
 * authenticate the user." That last sentence is §7's bullet seen from the
 * client's side: on **that one request** the server authenticates. So the
 * forcing reaches a `PROPFIND` that would carry the value, and nothing else —
 * and everywhere else RFC 5397 §3's answer stands, unchanged and still
 * required.
 *
 * 📌 **The wider reading is rejected**, that any request which would return
 * the value must authenticate. A `REPORT` can ask for the property too, and
 * forcing there would refuse a request neither memo asks to refuse while
 * taking away the answer RFC 5397 §3 requires. §7 names the method in quotes,
 * §6 names the request it belongs to, and the purpose clause is kept all the
 * same: a client is never handed somebody else's principal-URL, because
 * `DAV:unauthenticated` names nobody.
 *
 * 📌 **And the forcing is not the default.** §7 opens on "Service providers
 * wanting to offer CalDAV or CardDAV services that can be configured by
 * clients using SRV records", so the duty attaches to a deployment that
 * offers such a service, and this library builds plain WebDAV servers too. A
 * default that forced it would break RFC 5397 §3 for every server that bears
 * no §7 duty at all.
 *
 * **A refusal, not a `401` raised here.** RFC 9110 §15.5.2 will not have a
 * `401` without "at least one challenge applicable to the target resource",
 * and this plugin writes no challenge: it does not know what schemes are on
 * offer. So it refuses, and {@see Basic} turns the refusal met by a stranger
 * into the challenge — which is the seam that plugin was written for, and
 * which keeps the MUST in every configuration, including the one where there
 * is no challenge to make.
 */
#[CoversClass(Principals::class)]
final class AStrangerNobodyChallengedTest extends TestCase
{
    private const REALM = 'davServices test';

    /**
     * §7's bullet, in the shape §6 step 5 asks it in: a stranger asking who
     * they are is not answered.
     */
    public function testRefusesAPropfindThatAsksAStrangerWhoTheyAre(): void
    {
        $answer = $this->ask($this->serverForcingIt());

        self::assertSame(403, $answer->status());
        self::assertStringNotContainsString('unauthenticated', (string) $answer->body());
    }

    /**
     * And the refusal is what a client can act on, once there is a scheme to
     * name: RFC 7235 §3.1's challenge, put there by the plugin that knows the
     * realm.
     */
    public function testTheRefusalBecomesTheChallengeAClientCanActOn(): void
    {
        $server = $this->serverForcingIt();

        (new Basic($server, $this->backend(), self::REALM))->register();

        $answer = $this->ask($server, secured: true);

        self::assertSame(401, $answer->status());
        self::assertSame(
            'Basic realm="davServices test", charset="UTF-8"',
            $answer->headers()->first('WWW-Authenticate'),
        );
    }

    /**
     * **The forcing is over once somebody is there.** §7 wants the value to
     * correspond "to the principal-URL of the user making the request", and
     * that is exactly what it is once the credentials name somebody.
     */
    public function testAnswersTheIdentityOnceSomebodyHasSignedIn(): void
    {
        $server = $this->serverForcingIt();

        (new Basic($server, $this->backend(), self::REALM))->register();

        $answer = $this->ask($server, secured: true, credentials: 'alice:open sesame');

        self::assertSame(207, $answer->status());
        self::assertStringContainsString(
            '<d:current-user-principal><d:href>/principals/alice</d:href></d:current-user-principal>',
            (string) $answer->body(),
        );
    }

    /**
     * **And it was never switched on for most servers**, which is RFC 5397
     * §3's sentence kept where no §7 duty reaches: a stranger is told, truly,
     * that they are nobody.
     */
    public function testLeavesTheAnswerRfc5397RequiresWhereNothingIsForced(): void
    {
        $answer = $this->ask($this->server());

        self::assertSame(207, $answer->status());
        self::assertStringContainsString(
            '<d:current-user-principal><d:unauthenticated/></d:current-user-principal>',
            (string) $answer->body(),
        );
    }

    /**
     * A `PROPFIND` for something else is a `PROPFIND` that retrieves none of
     * it, so §7's bullet does not reach it — and a server that refused one
     * would have made the whole tree unreadable to a stranger over a property
     * nobody asked for.
     */
    public function testForcesNothingOnAPropfindThatDoesNotAskWhoYouAre(): void
    {
        $answer = $this->ask($this->serverForcingIt(), property: 'principal-collection-set');

        self::assertSame(207, $answer->status());
        self::assertStringContainsString('<d:href>/principals</d:href>', (string) $answer->body());
    }

    /**
     * **An `allprop` request retrieves it on this server**, which is a
     * decision argued where it is made, so §7's "retrieve" reaches that form
     * too. A client naming nothing still gets the value, and a stranger
     * naming nothing is still a stranger.
     */
    public function testForcesItOnAnAllpropRequestThatWouldCarryTheValue(): void
    {
        $this->expectException(Forbidden::class);

        $this->describeTo($this->pluginForcingIt(), PropFindForm::Everything);
    }

    /**
     * **A `propname` request retrieves the name and no value**, and §7's
     * purpose clause is about the value: there is none to correspond to
     * anybody. RFC 4918 §9.1 makes that form how a client discovers the
     * expensive properties at all, so refusing it would take away the remedy
     * the memo offers for withholding a value.
     */
    public function testLeavesAPropnameRequestAlone(): void
    {
        $result = $this->describeTo($this->pluginForcingIt(), PropFindForm::NamesOnly);

        self::assertArrayHasKey('{DAV:}current-user-principal', $result->byStatus()[200] ?? []);
    }

    /**
     * **And it leaves every other method alone**, because §6 step 5 is where
     * §7's request is described and it is a `PROPFIND`. A `REPORT` that asks
     * for the property is owed RFC 5397 §3's answer, which is the answer it
     * gets.
     */
    public function testLeavesEveryMethodButPropfindAlone(): void
    {
        $result = $this->describeTo($this->pluginForcingIt(), method: 'REPORT');

        self::assertSame('{DAV:}unauthenticated', self::whoItNames($result));
    }

    /**
     * **And a round of property gathering outside a request altogether is
     * left alone**, on the same reading: §7's duty is shown by a `PROPFIND`,
     * and where there is no request there is none to show it. RFC 5397 §3's
     * MUST is what remains, so refusing here would be a breach rather than
     * extra care.
     */
    public function testLeavesTheAnswerRfc5397RequiresWhereNoRequestWasEverSeen(): void
    {
        $result = new PropFindResult('calendars/work.ics', PropFindForm::Named, ['{DAV:}current-user-principal']);

        $this->pluginForcingIt()->describe(new PropertiesRequested($result, new MemoryFile('work.ics', '')));

        self::assertSame('{DAV:}unauthenticated', self::whoItNames($result));
    }

    /**
     * **The refusal names no privilege**, because nobody lacks one. RFC 3744
     * §7.1.1 makes a `DAV:error` a MUST where "an HTTP method fails due to
     * insufficient privileges", and this one failed for want of a password:
     * the element wants "which resource had insufficient privileges, and what
     * the lacking privileges were", and there is no such resource and no such
     * privilege. A client told it needed `DAV:read` would go looking for an
     * access control entry that was never the matter.
     */
    public function testRefusesWithoutNamingAPrivilegeNobodyLacks(): void
    {
        $answer = $this->ask($this->serverForcingIt());

        self::assertSame('', (string) $answer->body());
        self::assertNull($answer->headers()->first('Content-Type'));
    }

    /**
     * **A stranger over a connection nobody secured is refused and not
     * challenged**, and the forcing holds all the same: RFC 3744 §13 keeps
     * Basic off an unsecured connection, so there is no challenge to make,
     * and RFC 9110 §15.5.2 will not have a `401` without one. What §7 asks
     * for is that the value does not go out, and it does not.
     */
    public function testAStrangerOverAnUnsecuredConnectionIsRefusedWithoutAChallenge(): void
    {
        $server = $this->serverForcingIt();

        (new Basic($server, $this->backend(), self::REALM))->register();

        $answer = $this->ask($server, credentials: 'alice:open sesame');

        self::assertSame(403, $answer->status());
        self::assertNull($answer->headers()->first('WWW-Authenticate'));
    }

    /**
     * Whom the property names, as the name of the one element it carries —
     * `{DAV:}unauthenticated` or `{DAV:}href` — and null where the property
     * was not answered at all or carries nothing.
     */
    private static function whoItNames(PropFindResult $result): ?string
    {
        $answer = $result->byStatus()[200]['{DAV:}current-user-principal'] ?? null;

        if (!$answer instanceof Element) {
            return null;
        }

        return ($answer->children()[0] ?? null)?->name();
    }

    /**
     * The plugin on a server of its own, switched to force authentication and
     * registered — because what it knows about who is signed in it says on
     * the one event everything asks.
     */
    private function pluginForcingIt(): Principals
    {
        $plugin = new Principals(
            new Server(new Tree($this->tree())),
            'principals',
            null,
            authenticationIsForced: true,
        );

        $plugin->register();

        return $plugin;
    }

    /**
     * One round of property gathering, as a method other than the one that
     * gathered them would have it.
     */
    private function describeTo(
        Principals $plugin,
        PropFindForm $form = PropFindForm::Named,
        string $method = 'PROPFIND',
    ): PropFindResult {
        $plugin->rememberTheRequest(new BeforeMethod(new Request($method, '/calendars/work.ics')));

        $result = new PropFindResult(
            'calendars/work.ics',
            $form,
            $form === PropFindForm::Named ? ['{DAV:}current-user-principal'] : [],
        );

        $plugin->describe(new PropertiesRequested($result, new MemoryFile('work.ics', '')));

        return $result;
    }

    private function server(bool $forced = false): Server
    {
        $server = new Server(new Tree($this->tree()));
        $propFind = new PropFind($server);

        $server->onMethod('PROPFIND', $propFind(...));

        (new Principals($server, 'principals', null, authenticationIsForced: $forced))->register();

        return $server;
    }

    private function serverForcingIt(): Server
    {
        return $this->server(true);
    }

    private function backend(): MemoryAuthBackend
    {
        return new MemoryAuthBackend(['alice' => ['open sesame', 'alice']]);
    }

    private function tree(): MemoryCollection
    {
        $root = new MemoryCollection('');
        $calendars = new MemoryCollection('calendars');

        $calendars->add(new MemoryFile('work.ics', 'BEGIN:VCALENDAR'));
        $root->add($calendars);

        return $root;
    }

    private function ask(
        Server $server,
        string $property = 'current-user-principal',
        bool $secured = false,
        ?string $credentials = null,
    ): Response {
        $headers = ['Depth' => '0'];

        if ($credentials !== null) {
            $headers['Authorization'] = 'Basic ' . base64_encode($credentials);
        }

        return $server->handle(new Request(
            'PROPFIND',
            '/calendars/work.ics',
            headers: new Headers($headers),
            body: new Body(sprintf('<D:propfind xmlns:D="DAV:"><D:prop><D:%s/></D:prop></D:propfind>', $property)),
            secured: $secured,
        ));
    }
}
