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

namespace DavServices\Tests\Unit\Dav\Method;

use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Copy;
use DavServices\Dav\Method\Move;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Method\Transfer;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for what a `COPY` over something that is already there needs.
 * P3-52.
 *
 * **RFC 3744's Appendix B is marked "(Normative)" in its own title**, and it
 * is a table of methods against the privileges each needs. Two of its rows
 * are about carrying a resource onto one that exists:
 *
 * | METHOD | PRIVILEGES |
 * |---|---|
 * | `COPY (target exists)` | `<D:read>`, `<D:write-content>` and `<D:write-properties>` on target resource |
 * | `MOVE (target exists)` | As above, plus `<D:unbind>` on the target collection |
 *
 * where "as above" is the `MOVE (no target exists)` row, "`<D:unbind>` on
 * source collection and `<D:bind>` on target collection". And the appendix
 * says what a row of it comes to: "Note that the privileges listed, if
 * denied, MUST cause access to be denied."
 *
 * **Measured on 29.12.2026.** A client holding `DAV:bind` and `DAV:unbind` on
 * the collection, `DAV:read` on the source, and nothing at all on the
 * resource it lands on, copied over that resource and was answered `204`.
 *
 * ## 📌 Why the matrix had nothing to say about it
 *
 * `docs/rfc-sections/rfc3744.txt` named neither appendix, because
 * {@see \RfcSections} read a heading only where a full stop was followed by
 * two spaces and RFC 3744 prints "Appendix A. WebDAV XML Document Type
 * Definition Addendum" with one. So `bin/check-rfc-matrix.php` asked for no
 * row, and a table that reads as a statement about every section of a memo
 * was silent about the one section of it that is a list of MUSTs.
 *
 * ## 📌 What a `MOVE` needs, which is less
 *
 * The `MOVE` rows ask for no `write-content` anywhere: a move is an `unbind`
 * where the resource came from and a `bind` where it lands, plus one more
 * `unbind` where something had to go first. **That asymmetry is the
 * appendix's own** and is kept as written — at every contradiction the memo
 * decides, including against what would read more evenly.
 *
 * ## 📌 On which resource `DAV:read` is asked
 *
 * The `COPY` row writes "`<D:read>`, `<D:write-content>` and
 * `<D:write-properties>` on target resource", which could be read as asking
 * to *read* the resource one is about to overwrite. §3.1 settles it: the read
 * privilege "controls methods that return information about the state of the
 * resource", and the resource a `COPY` returns information about is its
 * request-URI. So the trailing phrase governs the two writing privileges, and
 * `read` stays where {@see Acl}'s own table has always asked it: on the
 * source.
 *
 * ## 📌 Asking more is allowed, asking less is not
 *
 * The `bind` and `unbind` this server asks for at the destination are not in
 * the `COPY (target exists)` row, and they stay. The appendix's preamble
 * admits exactly that: "having all of the indicated privileges does not mean
 * that access will be granted", and "a particular implementation may use a
 * sub-privilege aggregated under the indicated privilege to control access".
 * What it does not admit is a listed privilege that is denied and does not
 * refuse. 📌 **The row reads an overwrite as a write in place**, and RFC 4918
 * §9.8.4 leaves that open: "the server could delete the target resource
 * before doing the copy, or could do an in-place overwrite to preserve live
 * properties". This server takes the first, which the appendix pairs with
 * `unbind` and `bind`. Both pairs are therefore asked — the union of the two
 * readings, not a choice between them.
 */
#[CoversClass(Transfer::class)]
#[CoversClass(Copy::class)]
#[CoversClass(Move::class)]
final class ACopyNoPrivilegeStoppedTest extends TestCase
{
    private const ALICE = '/principals/alice';

    /**
     * **A `COPY` onto something that is there is refused without both of the
     * writing privileges**, whichever of the two is missing.
     *
     * @param list<string> $atTheDestination What the asker holds on the
     *                                       resource the copy lands on
     */
    #[DataProvider('whatIsMissingAtTheDestination')]
    public function testACopyOntoSomethingNeedsBothWritingPrivileges(array $atTheDestination): void
    {
        $response = self::server([
            '' => ['{DAV:}bind', '{DAV:}unbind'],
            'work.ics' => ['{DAV:}read'],
            'file.txt' => $atTheDestination,
        ])->handle(self::carry('COPY', '/work.ics', '/file.txt', 'T'));

        self::assertSame(403, $response->status());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function whatIsMissingAtTheDestination(): iterable
    {
        yield 'neither of them' => [[]];
        yield 'the content alone' => [['{DAV:}write-content']];
        yield 'the properties alone' => [['{DAV:}write-properties']];
    }

    /**
     * **And it goes through with both.** The "not" of the rule above: a
     * refusal that refused everybody would be no rule.
     */
    public function testACopyOntoSomethingGoesThroughWithBoth(): void
    {
        $response = self::server([
            '' => ['{DAV:}bind', '{DAV:}unbind'],
            'work.ics' => ['{DAV:}read'],
            'file.txt' => ['{DAV:}write-content', '{DAV:}write-properties'],
        ])->handle(self::carry('COPY', '/work.ics', '/file.txt', 'T'));

        self::assertSame(204, $response->status());
    }

    /**
     * **A `COPY` onto nothing is asked for neither of them**, which is the
     * appendix's other row: "COPY (no target exists) | `<D:read>`,
     * `<D:bind>` on target collection".
     */
    public function testACopyOntoNothingNeedsOnlyReadAndBind(): void
    {
        $response = self::server([
            '' => ['{DAV:}bind'],
            'work.ics' => ['{DAV:}read'],
        ])->handle(self::carry('COPY', '/work.ics', '/fresh.ics', 'T'));

        self::assertSame(201, $response->status());
    }

    /**
     * **And a `MOVE` onto something is asked for neither either.** The
     * appendix's `MOVE` rows name `unbind` and `bind` and nothing else, and
     * the asymmetry is the appendix's to make.
     */
    public function testAMoveOntoSomethingNeedsNoWritingPrivilege(): void
    {
        $response = self::server([
            '' => ['{DAV:}bind', '{DAV:}unbind'],
            'work.ics' => ['{DAV:}read'],
        ])->handle(self::carry('MOVE', '/work.ics', '/file.txt', 'T'));

        self::assertSame(204, $response->status());
    }

    /**
     * **The refusal comes before the `412`.** RFC 4918 §10.6: "If a COPY or
     * MOVE is not performed due to the value of the Overwrite header, the
     * method MUST fail with a 412 (Precondition Failed) status code. The
     * server MUST do authorization checks before checking this or any
     * conditional header."
     */
    public function testTheRefusalComesBeforeThePreconditionFailed(): void
    {
        $response = self::server([
            '' => ['{DAV:}bind', '{DAV:}unbind'],
            'work.ics' => ['{DAV:}read'],
        ])->handle(self::carry('COPY', '/work.ics', '/file.txt', 'F'));

        self::assertSame(403, $response->status());
    }

    /**
     * **And whoever may write it still hears the `412`**, which is the half
     * of that order saying the precondition did not go away.
     */
    public function testWhoeverMayWriteItStillHearsThePreconditionFailed(): void
    {
        $response = self::server([
            '' => ['{DAV:}bind', '{DAV:}unbind'],
            'work.ics' => ['{DAV:}read'],
            'file.txt' => ['{DAV:}write-content', '{DAV:}write-properties'],
        ])->handle(self::carry('COPY', '/work.ics', '/file.txt', 'F'));

        self::assertSame(412, $response->status());
    }

    /**
     * @param array<string, list<string>> $granted What Alice holds, by path
     */
    private static function server(array $granted): Server
    {
        $root = (new MemoryCollection(''))
            ->add(new MemoryFile('file.txt', 'what is there now'))
            ->add(new MemoryFile('work.ics', 'a meeting'));

        $server = new Server(new Tree($root));
        $server->onMethod('MOVE', (new Move($server))(...));
        $server->onMethod('COPY', (new Copy($server))(...));

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static function (CurrentPrincipalRequested $event): void {
                $event->answerWith(ltrim(self::ALICE, '/'));
            },
        );

        (new Acl($server, new ArrayPrivilegeResolver([self::ALICE => $granted])))
            ->register(new Report($server));

        return $server;
    }

    private static function carry(string $method, string $target, string $destination, string $overwrite): Request
    {
        return new Request($method, $target, new Headers([
            'Destination' => $destination,
            'Overwrite' => $overwrite,
        ]));
    }
}
