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

use DavServices\CardDav\AddressBook;
use DavServices\CardDav\AddressObject;
use DavServices\CardDav\Report\AddressBookMultiGet;
use DavServices\CardDav\Report\AddressBookQuery;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\CardDav;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * **RFC 6352 §8.2, the CardDAV half of what #260 asked of calendars.**
 *
 * > Servers MAY support the reports defined in this document on ordinary
 * > collections (collections that are not address book collections) in addition
 * > to address book collections or address object resources. In computing
 * > responses to the reports on ordinary collections, servers MUST only
 * > consider address object resources contained in address book collections
 * > that are targeted by the REPORT based on the value of the Depth request
 * > header.
 *
 * The MAY is taken here — the reports answer on any collection — and that is
 * precisely what puts the MUST in force. `CardDav\Report\AddressBookQuery`
 * yielded any member whose body read as one vCard, whatever collection it lay
 * in, and `AddressBookMultiGet` read one at any href below the Request-URI. A
 * `.vcf` dropped beside an address book rather than in it was therefore
 * reported as an address object resource — and §4 says it is none of the kind:
 * an address book collection "contains a number of resources representing
 * address objects as their direct child resources. Each resource representing
 * an address object is called an "address object resource"."
 *
 * §8.6 says the same from the other side, searching "for all address object
 * resources that match a specified filter": a file loose in a folder is not a
 * match that a filter threw out, it was never a candidate.
 *
 * 📌 **Asked of everything above the file, not of its own collection alone.**
 * §5.2 restriction (a) allows "collections that are not address book
 * collections" inside a book, and restriction (b) then says of them: "This
 * specification does not define how collections contained in an address book
 * collection are used or how they relate to any address object resources
 * contained in the address book collection." A memo that says in as many words
 * that it defines nothing leaves nothing to obey, so the narrower reading would
 * be this library inventing a restriction and dropping what deployments
 * already store. §8.7 points the same way, its hrefs needing to be "members
 * (not necessarily internal members) of the resource identified by the
 * Request-URI".
 *
 * 📌 **And nesting cannot save the narrow reading either**: (b) forbids an
 * address book "at any depth" inside another, so a card under a folder inside a
 * book has exactly one book above it and no question of which.
 *
 * The same answer as #260 in both shape and status, because the two memos write
 * the same sentence.
 */
#[CoversClass(AddressObject::class)]
#[CoversClass(AddressBookQuery::class)]
#[CoversClass(AddressBookMultiGet::class)]
final class AVcfFileLooseInAFolderTest extends TestCase
{
    private const A_QUERY = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<C:addressbook-query xmlns:C="urn:ietf:params:xml:ns:carddav" xmlns:D="DAV:">'
        . '<D:prop><D:getetag/></D:prop>'
        . '<C:filter><C:prop-filter name="FN"/></C:filter>'
        . '</C:addressbook-query>';

    private const A_MULTIGET = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<C:addressbook-multiget xmlns:C="urn:ietf:params:xml:ns:carddav" xmlns:D="DAV:">'
        . '<D:prop><D:getetag/></D:prop>'
        . '<D:href>/folders/loose.vcf</D:href>'
        . '<D:href>/folders/work/simon.vcf</D:href>'
        . '</C:addressbook-multiget>';

    /**
     * **The card in the book is reported**, which is the half this library
     * always kept.
     */
    public function testReportsTheCardInsideTheAddressBook(): void
    {
        self::assertStringContainsString(
            '/folders/work/simon.vcf',
            (string) $this->reporting(self::A_QUERY)->body(),
        );
    }

    /**
     * **And the one loose in the folder is not.** It reads as one vCard and
     * carries everything §5.1 asks of a card, but no address book holds it, so
     * §8.2 forbids considering it.
     */
    public function testLeavesTheCardLooseInTheFolderOutOfTheQuery(): void
    {
        self::assertStringNotContainsString(
            '/folders/loose.vcf',
            (string) $this->reporting(self::A_QUERY)->body(),
        );
    }

    /**
     * **`addressbook-multiget` answers the loose href `404`.**
     *
     * §8.2 names "the reports defined in this document", so a href a client
     * wrote is no licence to consider what §4 says is not there. §8.7 decides
     * the shape: "In the case of an error accessing any of the provided DAV:
     * href resources, the server MUST return the appropriate error status code
     * in the DAV:status element of the corresponding DAV:response element." The
     * appropriate code is `404`, the same as #260 chose for the identical
     * sentence: a client that may read the folder plainly sees the file, and
     * what is absent is an address object resource at that URL.
     *
     * 📌 **Dropping the href from the answer is rejected**: a client that sent
     * five hrefs and got four responses would have to work out which one went
     * missing, and the sentence above is there to spare it that.
     */
    public function testAnswersTheLooseHrefNotFound(): void
    {
        $body = (string) $this->reporting(self::A_MULTIGET)->body();

        self::assertStringContainsString(
            '<d:href>/folders/loose.vcf</d:href><d:status>HTTP/1.1 404 Not Found</d:status>',
            $body,
        );

        // **And the card in the book is not answered that way**, which the
        // assertion above does not say on its own: a href appears in a `404`
        // response as surely as in a `207` one, so a guard that refused
        // everything would pass this case without it.
        self::assertStringNotContainsString(
            '<d:href>/folders/work/simon.vcf</d:href><d:status>HTTP/1.1 404 Not Found</d:status>',
            $body,
        );

        // **And it is answered once**, §8.7 asking for "a DAV:response element
        // for each address object resource" and not for two: a guard that said
        // its piece and then read the body anyway would answer the same href
        // twice, and the two assertions above would both still hold. The hand
        // probe round found exactly that.
        self::assertSame(1, substr_count($body, '/folders/loose.vcf'));
    }

    /**
     * **And what lies under a folder inside the book is still reported**, which
     * is the other side of the same question: §5.2 (b) leaves that relation
     * undefined, so nothing here may refuse it.
     */
    public function testReportsACardUnderAFolderInsideTheAddressBook(): void
    {
        self::assertStringContainsString(
            '/folders/work/inner/deep.vcf',
            (string) $this->reporting(self::A_QUERY)->body(),
        );
    }

    /**
     * **A path a book holds stands in a collection of them**, which is the
     * affirmative the walk needs beside the refusal below.
     */
    public function testAPathInsideTheAddressBookStandsInACollectionOfThem(): void
    {
        self::assertTrue(AddressObject::standsInACollectionOfThem(
            new Tree($this->tree()),
            '/folders/work/simon.vcf',
        ));
    }

    /**
     * **A path whose collections are not in the tree stands in none**, which is
     * the answer rather than an error: the method is public, and a caller
     * asking about a path the tree never had should get an answer.
     */
    public function testAPathThatIsNowhereStandsInNoCollectionOfThem(): void
    {
        self::assertFalse(AddressObject::standsInACollectionOfThem(
            new Tree($this->tree()),
            '/nowhere/at/all.vcf',
        ));
    }

    private function reporting(string $report): Response
    {
        $server = new Server(new Tree($this->tree()));
        $handler = new Report($server);

        (new CardDav($server, addressBooksAt: 'folders'))->register($handler);

        $server->onMethod('REPORT', $handler(...));

        return $server->handle(new Request(
            'REPORT',
            '/folders',
            headers: new Headers(['Depth' => 'infinity']),
            body: new Body($report),
        ));
    }

    /**
     * An ordinary collection with an address book inside it and a card beside
     * that book rather than in it.
     */
    private function tree(): MemoryCollection
    {
        $inner = (new MemoryCollection('inner'))
            ->add(new MemoryFile('deep.vcf', self::card('3@example.com', 'Deep Diver')));

        $work = (new MemoryCollection('work'))
            ->add(new MemoryFile('simon.vcf', self::card('1@example.com', 'Simon Perreault')))
            ->add($inner);

        $folders = (new MemoryCollection('folders'))
            ->add(AddressBook::of($work))
            ->add(new MemoryFile('loose.vcf', self::card('2@example.com', 'Loose Leaf')));

        return (new MemoryCollection(''))->add($folders);
    }

    private static function card(string $uid, string $name): string
    {
        return "BEGIN:VCARD\r\nVERSION:4.0\r\nFN:{$name}\r\nUID:{$uid}\r\nEND:VCARD\r\n";
    }
}
