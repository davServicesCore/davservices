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

namespace DavServices\Tests\Unit\Acl\Method;

use DavServices\Acl\IAclWriter;
use DavServices\Acl\Method\Acl as AclMethod;
use DavServices\Acl\PrincipalCollection;
use DavServices\Acl\Privilege;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\BadRequest;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Acl\ArrayPrivilegeResolver;
use DavServices\Tests\Unit\Acl\RecordingAclWriter;
use DavServices\Tests\Unit\Backend\MemoryPrincipalBackend;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Tests\Unit\Dav\PrivilegedCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * **This memo asks for the ignore rule by its section number, and its own
 * method broke it.** RFC 3744 §10:
 *
 * > Implementations of this specification MUST support the XML element ignore
 * > rule, as specified in Section 23.3.2 of [RFC2518], and the XML Namespace
 * > recommendation [REC-XML-NAMES].
 *
 * RFC 4918 §17 carries the same duty in the form this library reads it
 * elsewhere: "clients and servers MUST process received XML documents as if
 * unexpected elements and attributes (and all children of unrecognized
 * elements) were not there. An unexpected element or attribute includes one
 * that may be used in another context but is not expected here."
 *
 * **Measured on 25.12.2026** against `67b79de`:
 *
 * | reader | what it was handed | answer |
 * |---|---|---|
 * | `DAV:acl` (§5.5) | a `DAV:ace` beside an extension | `400` |
 * | `DAV:grant` (§5.5.3) | a `DAV:privilege` beside an extension | `400` |
 *
 * **Which element type definition it is decides whether anything is struck.**
 * §17 does not hand the rule to every element alike:
 *
 * > *  For element type definitions of "ANY", the normative text definition
 * >    for that element defines what can be in it and what that means.
 * >
 * > *  For other element type definitions, including "EMPTY", extension
 * >    elements MAY be added.
 *
 * `<!ELEMENT acl (ace*) >` and `<!ELEMENT grant (privilege+)>` are of the
 * second kind, so a client may add an element to either and this server must
 * read past it. `<!ELEMENT privilege ANY>` is of the first, and the normative
 * text names one privilege per element — so nothing inside a `DAV:privilege`
 * is unexpected, and nothing there is struck.
 *
 * **What is left is judged as strictly as before.** The fragments stay
 * normative — §17: "With DTD validation relaxed by the rules above, the
 * constraints described by the DTD fragments are normative" — so `(ace*)`
 * still admits none and `(privilege+)` still demands one. The difference is
 * what the count is taken of: what the production names, not what arrived.
 *
 * 📌 **An `acl` of nothing but an extension is a request, not an error.**
 * §5.5: "If the DAV:acl property is empty, no principal is granted any
 * privilege" — so the striking leaves §8.1's own instruction to take every
 * non-protected entry away, which is the answer an empty body already gets.
 */
#[CoversClass(AclMethod::class)]
final class AChildNobodyIgnoredTest extends TestCase
{
    private const FIELDING = '/principals/fielding';

    private const EXTENSION = '<E:leave-out xmlns:E="http://www.example.com/ns/"/>';

    /**
     * §5.5, `<!ELEMENT acl (ace*) >`: an element this production does not name
     * cannot change which entries the list holds.
     */
    public function testAnAclIsReadPastAnElementNobodyKnows(): void
    {
        $writer = new RecordingAclWriter();

        $answer = $this->ask(self::EXTENSION . $this->oneGrantTo('/principals/a', 'read'), $writer);

        self::assertSame(200, $answer->status());
        self::assertSame([['/principals/a', ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * **And a list of nothing but an extension takes every entry away**, which
     * is what §5.5 says of an empty one and what an empty body is already
     * answered with.
     */
    public function testAnAclOfNothingButAnExtensionTakesEveryEntryAway(): void
    {
        $writer = new RecordingAclWriter();

        self::assertSame(200, $this->ask(self::EXTENSION, $writer)->status());
        self::assertSame([], $writer->theOneList());
        self::assertCount(1, $writer->written);
    }

    /**
     * §5.5.3, `<!ELEMENT grant (privilege+)>`: the same for what an entry
     * grants.
     */
    public function testAGrantIsReadPastAnElementNobodyKnows(): void
    {
        $writer = new RecordingAclWriter();

        $answer = $this->ask(
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal><D:grant>'
            . self::EXTENSION . '<D:privilege><D:read/></D:privilege>'
            . '</D:grant></D:ace>',
            $writer,
        );

        self::assertSame(200, $answer->status());
        self::assertSame([['/principals/a', ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * **And a `DAV:privilege` named without its element is struck as well**,
     * because §17 counts "one that may be used in another context but is not
     * expected here" among the unexpected — and inside a `DAV:privilege` is
     * that other context. The grant beside it stands.
     */
    public function testAPrivilegeNamedWithoutItsElementIsStruckBesideOneThatHasIt(): void
    {
        $writer = new RecordingAclWriter();

        $answer = $this->ask(
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal><D:grant>'
            . '<D:read/><D:privilege><D:write/></D:privilege>'
            . '</D:grant></D:ace>',
            $writer,
        );

        self::assertSame(200, $answer->status());
        self::assertSame([['/principals/a', ['{DAV:}write']]], $writer->asPairs());
    }

    /**
     * **But a grant left with nothing is still no entry**, `(privilege+)`
     * demanding one and the fragments staying normative. The refusal is the
     * one a grant with no privilege in it always got.
     */
    public function testAGrantOfNothingButAnExtensionIsStillNoEntry(): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('A DAV:grant that grants nothing is not an entry.');

        $this->askTheMethod(
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant>' . self::EXTENSION . '</D:grant></D:ace>',
        );
    }

    /**
     * **And to every "read past" belongs a "refused".** What the striking
     * leaves is an illegal combination as often as it was before, and RFC
     * 2518 §23.3.2 will have no kindness for one: "There is no kindness in
     * accepting illegal combinations of XML elements."
     *
     * @param string $entries What a client asked with
     */
    #[DataProvider('bodiesStillRefused')]
    public function testWhatTheStrikingLeavesIsJudgedAsBefore(string $entries): void
    {
        self::assertSame(400, $this->ask($entries, new RecordingAclWriter())->status());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodiesStillRefused(): iterable
    {
        yield 'two principals beside an extension' => [
            self::EXTENSION
            . '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:principal><D:href>/principals/b</D:href></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
        ];

        yield 'an entry that grants nothing, beside an extension' => [
            self::EXTENSION
            . '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal></D:ace>',
        ];

        yield 'two privileges in one element, beside an extension' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal><D:grant>'
            . self::EXTENSION . '<D:privilege><D:read/><D:write/></D:privilege>'
            . '</D:grant></D:ace>',
        ];
    }

    /**
     * **Inside a `DAV:privilege` nothing is struck**, which is where this
     * chunk stops. §17 hands an `ANY` element to "the normative text
     * definition for that element", and the text names a privilege — so an
     * element from a namespace this server never heard of is read there as the
     * name of a privilege, and answered with §8.1.1's own condition for one
     * the resource has not. Striking it would answer a client's extension
     * privilege with silence instead.
     */
    public function testAnElementInsideAPrivilegeIsReadAsAPrivilegeName(): void
    {
        $answer = $this->ask(
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant><D:privilege>' . self::EXTENSION . '</D:privilege></D:grant></D:ace>',
            new RecordingAclWriter(),
        );

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:not-supported-privilege/>', (string) $answer->body());
    }

    /**
     * **And where the resource defines it, that same element is granted.**
     * This is the half that shows the `ANY` reading is no formality: a node
     * with a tree of its own takes the extension privilege, so a reader that
     * struck what it did not know would be striking what this server grants.
     */
    public function testAndWhereTheResourceDefinesItTheSameElementIsGranted(): void
    {
        $writer = new RecordingAclWriter();

        $answer = $this->ask(
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal><D:grant>'
            . '<D:privilege><X:own-one xmlns:X="https://dav.services/test"/></D:privilege>'
            . '</D:grant></D:ace>',
            $writer,
            onANodeOfItsOwn: true,
        );

        self::assertSame(200, $answer->status());
        self::assertSame([['/principals/a', ['{https://dav.services/test}own-one']]], $writer->asPairs());
    }

    private function oneGrantTo(string $principal, string ...$privileges): string
    {
        $granted = '';

        foreach ($privileges as $privilege) {
            $granted .= '<D:privilege><D:' . $privilege . '/></D:privilege>';
        }

        return '<D:ace><D:principal><D:href>' . $principal . '</D:href></D:principal>'
            . '<D:grant>' . $granted . '</D:grant></D:ace>';
    }

    private function ask(
        string $entries,
        IAclWriter $writer,
        bool $onANodeOfItsOwn = false,
    ): Response {
        return $this->server($writer, $onANodeOfItsOwn)->handle(new Request(
            'ACL',
            '/container',
            headers: new Headers(['Host' => 'localhost']),
            body: new Body($this->bodyAround($entries)),
        ));
    }

    /**
     * The method on its own, which is the only way a refusal's reason can be
     * read: `Server::handle()` turns it into a status and drops the text,
     * §8.1.5 printing `400 Bad Request` with `Content-Length: 0`.
     */
    private function askTheMethod(string $entries): Response
    {
        $writer = new RecordingAclWriter();

        return (new AclMethod($this->server($writer), $writer))(new Request(
            'ACL',
            '/container',
            headers: new Headers(['Host' => 'localhost']),
            body: new Body($this->bodyAround($entries)),
        ));
    }

    private function bodyAround(string $entries): string
    {
        return '<?xml version="1.0" encoding="utf-8" ?><D:acl xmlns:D="DAV:">' . $entries . '</D:acl>';
    }

    private function server(IAclWriter $writer, bool $onANodeOfItsOwn = false): Server
    {
        $root = new MemoryCollection('');
        $container = $onANodeOfItsOwn
            ? new PrivilegedCollection('container')
            : new MemoryCollection('container');

        $container->add(new MemoryFile('index.html', 'nothing'));
        $root->add($container);
        $root->add(new PrincipalCollection('principals', new MemoryPrincipalBackend(
            new PrincipalInfo('a', 'Principal A'),
            new PrincipalInfo('b', 'Principal B'),
            new PrincipalInfo('fielding', 'Roy Fielding'),
        )));

        $server = new Server(new Tree($root));

        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/fielding'),
        );

        (new Acl(
            $server,
            new ArrayPrivilegeResolver(
                [self::FIELDING => ['container' => ['{DAV:}all']]],
                Privilege::standard(),
            ),
            null,
            false,
            null,
            $writer,
        ))->register(new Report($server));

        return $server;
    }
}
