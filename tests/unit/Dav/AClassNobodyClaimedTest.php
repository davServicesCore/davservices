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

use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Exception\Forbidden;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Plugin\CardDav;
use DavServices\Plugin\Locks;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Acl\RecordingAclWriter;
use DavServices\Tests\Unit\Backend\MemoryLockBackend;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 4918 §18.3 and RFC 6352 §3.
 *
 * **The class this library kept and never claimed.** §18.3: "A resource can
 * explicitly advertise its support for the revisions to [RFC2518] made in this
 * document. Class 1 MUST be supported as well." Nothing here said `3` — the
 * server named `1` and `extended-mkcol`, the lock plugin `2`, and access
 * control stopped naming `3` on 24.12.2026, where it never belonged, since
 * switching access control on is not what makes a server keep RFC 4918.
 *
 * **What the token means is the memo's own sentence, and it has two forms.**
 * "Advertising class 3 support in addition to class 1 and 2 means that the
 * server supports all the requirements in this specification. Advertising
 * class 3 and class 1 support, but not class 2, means that the server supports
 * all the requirements in this specification except possibly those that
 * involve locking support." So `1, 3` is the honest header of a deployment
 * that registered no lock plugin, and `1, 2, 3` of one that did — the second
 * class is what widens the claim to locking, and this library makes neither
 * claim larger than the plugins registered.
 *
 * **Why it may be claimed at all.** §18.1 already asks more of the `1` this
 * server has always sent — "A class 1 compliant resource MUST meet all 'MUST'
 * requirements in all sections of this document" — and the matrix recorded two
 * MUSTs open against that claim until yesterday, §13.2 and §14.9, both closed
 * by PR #265. What §18.3 adds is which document is kept: this one, rather than
 * the [RFC2518] it revises.
 *
 * **And a second memo makes it a MUST of its own.** RFC 6352 §3 lists what is
 * "required of a CardDAV server": "MUST support WebDAV Class 3 [RFC4918]". A
 * server that withholds the token does not support the class, whatever else it
 * keeps, so `Plugin\CardDav` could not be run compliantly before this.
 *
 * **The strict reading of "all the requirements" is rejected at the text.**
 * Taken to include every SHOULD, no server with access control could ever
 * advertise class 3 — a principal here refuses every `PROPPATCH`, which
 * departs from §15.2's "SHOULD NOT be protected" on RFC 3744's authority. RFC
 * 6352 §3 requires class 3 *and* WebDAV ACL of the same server in the same
 * list, so a reading on which the two cannot be held together is the wrong
 * reading. §18.3's first sentence is what the class is about: the revisions.
 *
 * 📌 **The numbers go first and in order**, which no memo requires and every
 * one of them shows: RFC 6352 §6.1.1's example answer is "DAV: 1, 2, 3,
 * access-control, addressbook", RFC 5689 §3.1.1's "DAV: 1, 2, 3,
 * access-control, extended-mkcol", RFC 4791 §5.1.1's "DAV: 1, 2,
 * access-control, calendar-access".
 * It also makes the header a fact about the server rather than about the order
 * a deployment happened to register its plugins in.
 */
#[CoversClass(Server::class)]
#[CoversClass(OptionsRequested::class)]
final class AClassNobodyClaimedTest extends TestCase
{
    public function testTheServerNamesTheClassItKeeps(): void
    {
        self::assertSame('1, 3', $this->davHeaderOf($this->server()));
    }

    /**
     * §18: "A resource that is class 2 or class 3 compliant must also be class
     * 1 compliant", and §18.3 says it again of this one: "Class 1 MUST be
     * supported as well."
     */
    public function testClassOneStandsBesideItAlways(): void
    {
        $classes = explode(', ', $this->davHeaderOf($this->server()) ?? '');

        self::assertContains('1', $classes);
        self::assertContains('3', $classes);
    }

    /**
     * **And class 2 is not claimed by it.** §18.3 reads the pair as the wider
     * promise, so a server with no lock plugin says `1, 3` and means "all the
     * requirements […] except possibly those that involve locking support".
     */
    public function testAServerThatDoesNotLockDoesNotSayTwo(): void
    {
        self::assertStringNotContainsString('2', $this->davHeaderOf($this->server()) ?? '');
    }

    public function testAServerThatLocksSaysAllThree(): void
    {
        $server = $this->server();

        (new Locks($server, new MemoryLockBackend()))->register();

        self::assertSame('1, 2, 3', $this->davHeaderOf($server));
    }

    /**
     * RFC 6352 §6.1.1's own example answer, token for token.
     */
    public function testTheNumbersComeFirstAndInOrder(): void
    {
        $events = new EventEmitter();
        $events->on(OptionsRequested::class, static function (OptionsRequested $event): void {
            $event->addCompliance('access-control');
            $event->addCompliance('addressbook', '2');
        });

        self::assertSame('1, 2, 3, access-control, addressbook', $this->davHeaderOf($this->server($events)));
    }

    public function testAClassTheServerAndAPluginBothNameIsListedOnce(): void
    {
        $events = new EventEmitter();
        $events->on(OptionsRequested::class, static function (OptionsRequested $event): void {
            $event->addCompliance('3');
        });

        self::assertSame('1, 3', $this->davHeaderOf($this->server($events)));
    }

    /**
     * RFC 6352 §3: "MUST support WebDAV Class 3 [RFC4918]" — of the same
     * server that advertises `addressbook`.
     */
    public function testACardDavServerAdvertisesTheClassItsMemoRequires(): void
    {
        $server = $this->server();

        (new CardDav($server))->register(new Report($server));

        $classes = explode(', ', $this->davHeaderOf($server) ?? '');

        self::assertContains('3', $classes);
        self::assertContains('addressbook', $classes);
    }

    /**
     * **RFC 6352 §6.1.1's example answer, token for token.** The memo prints
     * `DAV: 1, 2, 3, access-control, addressbook` for a CardDAV server, and
     * that is what this library sends once the three plugins its list names
     * are registered — the locks of class 2, the access control of §3, and
     * the address books themselves. The access control is handed a writer,
     * because RFC 3744 §7.2's token is a promise about the `ACL` method and
     * this library makes it only where a deployment can carry one out.
     */
    public function testTheHeaderOfACardDavServerIsTheOneItsMemoPrints(): void
    {
        $server = $this->server();

        (new Locks($server, new MemoryLockBackend()))->register();
        (new Acl($server, ArrayPrivilegeResolver::asTheContractExpects(), aclWriter: new RecordingAclWriter()))
            ->register(new Report($server));
        (new CardDav($server))->register(new Report($server));

        self::assertSame('1, 2, 3, access-control, addressbook', $this->davHeaderOf($server));
    }

    /**
     * §18.1: the value goes out "on all responses to the OPTIONS method", so
     * an `OPTIONS` a plugin refused before the method ran carries it too.
     */
    public function testAnOptionsNobodyAnsweredCarriesItAsWell(): void
    {
        $events = new EventEmitter();
        $events->on(\DavServices\Dav\Event\BeforeMethod::class, static function (): void {
            throw new Forbidden('Not for you.');
        });

        $response = $this->answerOf($this->server($events));

        self::assertSame(403, $response->status());
        self::assertSame('1, 3', $response->headers()->first('DAV'));
    }

    private function davHeaderOf(Server $server): ?string
    {
        return $this->answerOf($server)->headers()->first('DAV');
    }

    private function answerOf(Server $server): Response
    {
        $server->onMethod('OPTIONS', (new Options($server))(...));

        return $server->handle(new Request('OPTIONS', '/'));
    }

    private function server(?EventEmitter $events = null): Server
    {
        return new Server(new Tree(new MemoryCollection('')), $events);
    }
}
