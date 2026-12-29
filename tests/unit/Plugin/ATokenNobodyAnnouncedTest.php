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

use DavServices\CalDav\Calendar;
use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Request;
use DavServices\Plugin\CalDav;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for the compliance class nobody announced. P3-43.
 *
 * **One field, and a promise about a whole memo.** RFC 4791 §5.1, both its
 * sentences:
 *
 * > A server supporting the features described in this document MUST include
 * > "calendar-access" as a field in the DAV response header from an OPTIONS
 * > request on any resource that supports any calendar properties, reports,
 * > method, or privilege. A value of "calendar-access" in the DAV response
 * > header MUST indicate that the server supports all MUST level requirements
 * > specified in this document.
 *
 * The field was withheld from the first day of this library, and the second
 * sentence is why: it makes the word a claim about **every** MUST of the memo,
 * and 📌 announcing it for the ones that were kept was rejected — a client
 * that reads the field stops asking, so a field meaning "most of it" means
 * nothing.
 *
 * ## The audit the second sentence asks for
 *
 * Taken from the memo's own text: **173 sentences carrying a MUST-level key
 * word, spread over 54 sections**, and every one of those sections has a row
 * of its own in `docs/rfc-compliance.md`. All 54 rows stand on ✔ but five:
 *
 * * **§5.1** itself, which is this chunk;
 * * **§1.1**, which is RFC 2119's key words and nothing a server does;
 * * **§3.1**, whose MUST binds a client — "clients MUST be prepared for
 *   calendar data on the server to change between the time of last
 *   synchronization and when attempting an update";
 * * **§5.3**, one sentence of prose pointing at §5.3.1 to §5.3.4 — "This
 *   specification defines restrictions and a data model that both clients and
 *   servers MUST adhere to";
 * * **§8.6**, two sentences about synchronising alarm data, one naming "the
 *   client" and the other "Clients that allow changes to calendar object
 *   resources".
 *
 * 📌 **And the field waits for the last of them.** The audit was taken on
 * `ed06986`, where §5.3.2.1's row carried an open item of its own: the
 * `CALDAV:valid-calendar-data` precondition read every part of a submitted
 * object but the value of a `RRULE`, so a rule the RECUR grammar does not
 * admit went in unremarked. A field announcing "all MUST level requirements"
 * over that tree would be the false statement the second sentence forbids, so
 * this chunk stands on the commit that closed the hole rather than on the one
 * the audit was taken on.
 *
 * 📌 **A duty somebody else carries is kept by keeping out of its way**, which
 * is the reading these four rest on: §5.1's promise is about what a *server*
 * owes, and a memo's sentence to clients is no part of it.
 *
 * 📌 **And the transport is the deployment's.** §2 lists seven MUSTs for a
 * CalDAV server, and one of them — "MUST support transport over TLS" — names
 * something no library can keep or break: this one is handed a request and
 * hands back an answer. The same reading already carries RFC 6352 §3's secure
 * transport and `addressbook`, announced since that plugin was written, so
 * `calendar-access` goes out on the same ground rather than on a new one.
 *
 * ## Where the field goes
 *
 * 📌 **On every resource of a server with this plugin**, and the sentence is
 * a floor rather than a ceiling: it asks for the field "on any resource that
 * supports any calendar properties, reports, method, or privilege", and a
 * server with CalDAV switched on answers the three reports of §7 and the
 * `MKCALENDAR` method of §5.3.1 wherever a collection may be made. §5.1.1's
 * own example asks `OPTIONS` of a calendar **home** rather than of a calendar,
 * so even the memo's example names a resource that is no calendar collection.
 */
#[CoversClass(CalDav::class)]
final class ATokenNobodyAnnouncedTest extends TestCase
{
    private const FIELD = 'calendar-access';

    /**
     * **It says the server speaks CalDAV**, which is §5.1's first sentence and
     * what every client reads before it offers a calendar at all.
     *
     * @param string $path The resource the `OPTIONS` request names
     */
    #[DataProvider('whereTheFieldIsOwed')]
    public function testItSaysTheServerSpeaksCalDav(string $path): void
    {
        self::assertContains(self::FIELD, self::classesOf($this->serverSpeakingCalDav(), $path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whereTheFieldIsOwed(): iterable
    {
        yield 'the root of the tree' => ['/'];

        yield 'a calendar collection itself' => ['/work'];

        yield 'a collection that is no calendar, as in §5.1.1' => ['/papers'];
    }

    /**
     * **And asked of the listener itself**, because a listener registered as a
     * first-class callable is a compiled variant of its own as far as the
     * coverage driver is concerned, and a claim exercised only one way leaves
     * the other half unmeasured.
     */
    public function testTheListenerNamesTheFieldAndNothingElse(): void
    {
        $event = new OptionsRequested(new Request('OPTIONS', '/'));

        (new CalDav(new Server(new Tree(self::tree()))))->announce($event);

        self::assertSame([self::FIELD], $event->compliance());
    }

    /**
     * **A server without the plugin names none of it** (R-HTTP-11), without
     * which every case above would hold on a server that said `calendar-access`
     * whatever it could do.
     */
    public function testAServerWithoutThePluginNamesNoneOfIt(): void
    {
        $server = new Server(new Tree(self::tree()));

        $server->onMethod('OPTIONS', (new Options($server))(...));

        self::assertNotContains(self::FIELD, self::classesOf($server, '/'));
    }

    /**
     * **The field stands behind the numbered classes**, which is the shape of
     * §5.1.1's example — `DAV: 1, 2, access-control, calendar-access` — and of
     * every other memo's. This server has neither locks nor access control, so
     * what stands in front are the two numbered classes
     * {@see \DavServices\Dav\Server::whatIsSupported()} names of itself; which
     * class sorts where is
     * {@see \DavServices\Dav\Event\OptionsRequested::compliance()}'s own case.
     */
    public function testTheFieldStandsBehindTheNumberedClasses(): void
    {
        self::assertSame(['1', '3', self::FIELD], self::classesOf($this->serverSpeakingCalDav(), '/'));
    }

    /**
     * The compliance classes a server names for that resource.
     *
     * @return list<string>
     */
    private static function classesOf(Server $server, string $path): array
    {
        $header = $server->handle(new Request('OPTIONS', $path))->headers()->first('DAV') ?? '';

        return $header === '' ? [] : explode(', ', $header);
    }

    /**
     * A server with CalDAV switched on and `OPTIONS` answered.
     */
    private function serverSpeakingCalDav(): Server
    {
        $server = new Server(new Tree(self::tree()));

        (new CalDav($server))->register(new Report($server));
        $server->onMethod('OPTIONS', (new Options($server))(...));

        return $server;
    }

    /**
     * A calendar, a collection that is none, and the root over both.
     */
    private static function tree(): MemoryCollection
    {
        return (new MemoryCollection(''))
            ->add(Calendar::of(new MemoryCollection('work')))
            ->add(new MemoryCollection('papers'));
    }
}
