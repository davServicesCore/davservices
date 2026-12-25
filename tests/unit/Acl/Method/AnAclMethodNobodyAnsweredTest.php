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

use DavServices\Acl\Ace;
use DavServices\Acl\IAclWriter;
use DavServices\Acl\Method\Acl as AclMethod;
use DavServices\Acl\PrincipalCollection;
use DavServices\Acl\Privilege;
use DavServices\Acl\PrivilegesDefinedHere;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\Options;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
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
 * Test list, derived from RFC 3744 §8.1, §8.1.1, §8.1.5 and §3.8.
 *
 * **The one method this memo adds, and this server did not have it.** §8.1:
 *
 * > The ACL method modifies the access control list (which can be read via
 * > the DAV:acl property) of a resource. Specifically, the ACL method only
 * > permits modification to ACEs that are not inherited, and are not
 * > protected. An ACL method invocation modifies all non-inherited and
 * > non-protected ACEs in a resource's access control list to exactly match
 * > the ACEs contained within in the DAV:acl XML element (specified in
 * > Section 5.5) of the request body. An ACL request body MUST contain only
 * > one DAV:acl XML element. Unless the non-inherited and non-protected ACEs
 * > of the DAV:acl property of the resource can be updated to be exactly the
 * > value specified in the ACL request, the ACL request MUST fail.
 *
 * Measured on 23.12.2026 against `2fd7dc9`, on a collection whose `DAV:acl`
 * the asker holds `DAV:all` over:
 *
 * | asked | answered |
 * |---|---|
 * | `ACL /container` with §8.1.2's body | `501 Not Implemented`, no body |
 * | `OPTIONS /container` | `DAV: 1, 3, access-control`, `Allow: OPTIONS, PROPFIND` |
 * | `PROPFIND` of `DAV:acl-restrictions` | `DAV:grant-only` and `DAV:no-invert` |
 *
 * So the server told a client it supports access control, declared what it
 * would refuse in an `ACL` request, reported the list a client was to edit —
 * and had nothing to send the edit to.
 *
 * ## Three kinds of refusal, and they are not the same kind
 *
 * **Poor syntax is `400`, and §8.1.5 prints it.** Its example sends one ACE
 * carrying two principals and both a grant and a deny: "it is illegal to have
 * multiple principal elements, as well as both a grant and deny element in
 * the same ACE, so the request fails due to poor syntax", answered
 * `400 Bad Request` with `Content-Length: 0` — no `DAV:error` at all.
 *
 * **A precondition is `403` with the element named.** §8.1.1: "If the
 * constraint is violated, a 403 (Forbidden) or 409 (Conflict) response MUST
 * be returned and the indicated XML element MUST be returned as a child of a
 * top level DAV:error element in an XML response body." Which of the two is
 * decided by RFC 4918 §16, whose rule §8.1.1 leaves unsaid: "The most common
 * response status codes are 403 (Forbidden) if the request should not be
 * repeated because it will always fail, and 409 (Conflict) if it is expected
 * that the user might be able to resolve the conflict and resubmit the
 * request." Every precondition this slice answers is of the first kind — the
 * restrictions and the privilege tree are the server's, and resubmitting the
 * same body cannot change either.
 *
 * **A missing privilege is §7.1.1's `403` with `DAV:need-privileges`**, and
 * §3.8 says which: "The DAV:write-acl privilege controls use of the ACL
 * method to modify the DAV:acl property of the resource." It is asked at the
 * seam every other check of this server hangs on, not inside the method.
 *
 * ## Which of §8.1.1's twelve this slice answers
 *
 * Four, and they are the four decided from the body alone against what this
 * server has already declared:
 *
 * - **`DAV:grant-only`** — "The ACEs submitted in the ACL request MUST NOT
 *   include a deny ACE. This precondition applies only when the ACL
 *   restrictions of the resource include the DAV:grant-only constraint". This
 *   server's `DAV:acl-restrictions` include it, so the condition applies.
 * - **`DAV:no-invert`** — "The ACL request MUST NOT include a DAV:invert
 *   element", likewise declared.
 * - **`DAV:no-abstract`** — "The ACL request MUST NOT attempt to grant or
 *   deny an abstract privilege (see Section 5.3)."
 * - **`DAV:not-supported-privilege`** — "The ACEs submitted in the ACL
 *   request MUST be supported by the resource."
 *
 * 📌 **A `DAV:property` principal is refused as `DAV:allowed-principal`**,
 * not as poor syntax: §5.5.1 has the form, so a body carrying it is well
 * formed, and §8.1.1's `DAV:allowed-principal` is the condition for a
 * principal that "MUST be allowed as principals for the resource". This
 * server cannot store one — {@see \DavServices\Acl\IPrivilegeResolver} says
 * so of the read side in as many words — and a form it cannot store is not
 * one it allows.
 *
 * 📌 **The other seven wait**, each for a reason of its own rather than for
 * lack of time. `DAV:recognized-principal` needs the principal backend asked
 * whether a URL "identif[ies] a principal resource", which is the next slice.
 * `DAV:limited-number-of-aces` is a **lower** bound on the server — "ACL-
 * compliant servers MUST support at least one ACE granting privileges to a
 * single principal, and one ACE granting privileges to a group" — so this
 * library imposes no ceiling and a deployment that wants one reports it
 * itself. `DAV:no-ace-conflict` is "a catchall error code indicating that an
 * implementation-specific ACL restriction has been violated", so it belongs
 * to the writer rather than to the parser. And four cannot fire here at all:
 * nothing this server reports is `DAV:protected` or `DAV:inherited`, no
 * `DAV:required-principal` is declared, and with no deny there is no order
 * for `DAV:deny-before-grant` to be wrong about — the inherited one being
 * expressly permitted to go unreported, "Implementations MUST either report
 * this error or allow the ACE to be set".
 */
#[CoversClass(AclMethod::class)]
#[CoversClass(Ace::class)]
#[CoversClass(PrivilegesDefinedHere::class)]
#[CoversClass(Acl::class)]
final class AnAclMethodNobodyAnsweredTest extends TestCase
{
    private const FIELDING = '/principals/fielding';

    /**
     * The four §5.5.1 makes a name and nothing else, which this server stores
     * as that name — the same four `Plugin\Acl` reports in an entry.
     *
     * @return iterable<string, array{string}>
     */
    public static function theFourThatAreOnlyAName(): iterable
    {
        yield 'all' => ['all'];

        yield 'authenticated' => ['authenticated'];

        yield 'unauthenticated' => ['unauthenticated'];

        yield 'self' => ['self'];
    }

    /**
     * Each way the DTDs of §5.5 leave open to be ill formed: the two §8.1.5
     * prints, and the ones that follow from the same models — a `DAV:grant`
     * with no privilege in it, which `<!ELEMENT grant (privilege+)>` has none
     * of, and a `DAV:privilege` naming none or two, which §5.4 has identify
     * "a non-abstract privilege", singular.
     *
     * @return iterable<string, array{string}>
     */
    public static function bodiesThatAreNotRequests(): iterable
    {
        yield 'two principals in one ace' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:principal><D:href>/principals/b</D:href></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
        ];

        yield 'a grant and a deny in one ace' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant>'
            . '<D:deny><D:privilege><D:read/></D:privilege></D:deny></D:ace>',
        ];

        yield 'no principal at all' => [
            '<D:ace><D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
        ];

        yield 'neither a grant nor a deny' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal></D:ace>',
        ];

        yield 'a grant holding no privilege' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant/></D:ace>',
        ];

        yield 'a privilege element with nothing in it' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant><D:privilege/></D:grant></D:ace>',
        ];

        // And two in one, which `ANY` would take and §5.4 would not: "each
        // element in the DAV:current-user-privilege-set property MUST identify
        // a non-abstract privilege from the DAV:supported-privilege-set
        // property" — a privilege, singular, per element.
        yield 'two privileges in one element' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant><D:privilege><D:read/><D:write/></D:privilege></D:grant></D:ace>',
        ];

        // And a privilege named without the element around it, which
        // `<!ELEMENT grant (privilege+)>` has no room for — the mistake a
        // client makes that read §5.3's tree, where a privilege does stand
        // one level further in.
        yield 'a privilege without its element' => [
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant><D:read/></D:grant></D:ace>',
        ];

        yield 'an empty principal' => [
            '<D:ace><D:principal/><D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
        ];

        // **Something other than an `ace` in the list used to stand here** and
        // was refused until 25.12.2026, where `(ace*)` is one of the content
        // models RFC 4918 §17 lets a client add an element to. What is left
        // after the striking is the empty list of §5.5, and
        // {@see AChildNobodyIgnoredTest} is where that case lives now.
    }

    /**
     * §8.1.2's own request, as far as this server can be asked it.
     */
    public function testTheMethodAnswersWhereItUsedToSayItWasNotImplemented(): void
    {
        self::assertSame(200, $this->ask($this->oneGrantTo('/principals/esedlar', 'read', 'write'))->status());
    }

    /**
     * And the whole list reaches the writer, which is what §8.1 asks of it.
     */
    public function testAndTheWholeListReachesTheWriter(): void
    {
        $writer = new RecordingAclWriter();

        $this->ask($this->oneGrantTo('/principals/esedlar', 'read', 'write'), writer: $writer);

        self::assertSame([['/principals/esedlar', ['{DAV:}read', '{DAV:}write']]], $writer->asPairs());
    }

    /**
     * **In href form, which is the form the read side reports.** `Plugin\Acl`
     * hands the resolver URLs "because that is what an access control entry
     * names; the tree deals in paths" — so a writer handed a path would be
     * storing a key the property would never report back.
     */
    public function testAnAbsoluteUrlArrivesAsTheHrefThePropertyWouldReport(): void
    {
        $writer = new RecordingAclWriter();

        $this->ask(
            $this->oneGrantTo('http://localhost/principals/esedlar', 'read'),
            writer: $writer,
        );

        self::assertSame([['/principals/esedlar', ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * §5.5: "If the DAV:acl property is empty, no principal is granted any
     * privilege." So a body with no entry is a request to grant nobody
     * anything, not a request that asks for nothing.
     */
    public function testAnEmptyListTakesEveryEntryAway(): void
    {
        $writer = new RecordingAclWriter();

        self::assertSame(200, $this->ask('', writer: $writer)->status());
        self::assertSame([], $writer->theOneList());
        self::assertCount(1, $writer->written);
    }

    #[DataProvider('theFourThatAreOnlyAName')]
    public function testEachPrincipalThatIsOnlyANameArrivesAsThatName(string $name): void
    {
        $writer = new RecordingAclWriter();

        $this->ask(
            '<D:ace><D:principal><D:' . $name . '/></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
            writer: $writer,
        );

        self::assertSame([['{DAV:}' . $name, ['{DAV:}read']]], $writer->asPairs());
    }

    /**
     * Two entries for one principal stay two: §8.1 replaces the list with
     * "exactly" what the body names, and a list keyed by principal would have
     * answered a client with one entry it never sent.
     */
    public function testTwoEntriesForOnePrincipalStayTwo(): void
    {
        $writer = new RecordingAclWriter();

        $this->ask(
            $this->oneGrantTo('/principals/esedlar', 'read') . $this->oneGrantTo('/principals/esedlar', 'write'),
            writer: $writer,
        );

        self::assertSame(
            [['/principals/esedlar', ['{DAV:}read']], ['/principals/esedlar', ['{DAV:}write']]],
            $writer->asPairs(),
        );
    }

    /**
     * And the method is in the `Allow` of a refusal, because RFC 9110 §10.2.1
     * has that field list "the set of methods advertised as supported by the
     * target resource".
     */
    public function testTheMethodIsAmongWhatTheResourceAdvertises(): void
    {
        $answer = $this->server(new RecordingAclWriter())->handle(new Request('OPTIONS', '/container'));

        self::assertStringContainsString('ACL', implode(', ', $answer->headers()->all('Allow')));
    }

    /**
     * §3.8: "The DAV:write-acl privilege controls use of the ACL method to
     * modify the DAV:acl property of the resource."
     */
    public function testWhoeverMayNotWriteTheListIsRefused(): void
    {
        $answer = $this->ask($this->oneGrantTo('/principals/esedlar', 'read'), holding: ['{DAV:}read']);

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:need-privileges>', (string) $answer->body());
        self::assertStringContainsString('<d:write-acl/>', (string) $answer->body());
    }

    /**
     * And nothing was written, because the refusal comes at the seam before
     * the method runs at all.
     */
    public function testAndNothingWasWrittenForThem(): void
    {
        $writer = new RecordingAclWriter();

        $this->ask($this->oneGrantTo('/principals/esedlar', 'read'), holding: ['{DAV:}read'], writer: $writer);

        self::assertSame([], $writer->written);
    }

    /**
     * Whereas whoever holds it is not refused — the privilege is asked for by
     * name rather than taken from whoever happens to be signed in.
     */
    public function testWhereasWhoeverHoldsItIsNot(): void
    {
        self::assertSame(
            200,
            $this->ask($this->oneGrantTo('/principals/esedlar', 'read'), holding: ['{DAV:}write-acl'])->status(),
        );
    }

    /**
     * **And a deployment that hides what may not be read still says
     * `403`.** R-ACL-06's choice is about a refusal *to read*; a client
     * writing a list plainly knows the resource is there.
     */
    public function testAndADeploymentThatHidesWhatMayNotBeReadStillSaysForbidden(): void
    {
        self::assertSame(
            403,
            $this->ask(
                $this->oneGrantTo('/principals/esedlar', 'read'),
                holding: ['{DAV:}read'],
                hidden: true,
            )->status(),
        );
    }

    #[DataProvider('bodiesThatAreNotRequests')]
    public function testPoorSyntaxIsRefusedWithoutAPrecondition(string $ace): void
    {
        $answer = $this->ask($ace);

        self::assertSame(400, $answer->status());
        self::assertStringNotContainsString('<d:error', (string) $answer->body());
    }

    public function testABodyThatIsNoAclIsNoRequestEither(): void
    {
        self::assertSame(400, $this->askWith('<D:propfind xmlns:D="DAV:"><D:allprop/></D:propfind>')->status());
    }

    public function testAndNeitherIsNoBodyAtAll(): void
    {
        self::assertSame(400, $this->askWith('')->status());
    }

    /**
     * Each refusal of a body, and the reason it gives for itself.
     *
     * Two of the three have another guard behind them that would refuse the
     * same body with the same `400`: an empty body falls to the reader, and a
     * `DAV:grant` left holding nothing falls to whatever reads an entry out of
     * it. §8.1.5 prints `400 Bad Request` with `Content-Length: 0`, so the
     * reason never reaches the client either way — which leaves the status
     * unable to say which guard spoke, and what it says able to.
     *
     * **A fourth set stood here until 25.12.2026**, a `DAV:acl` holding
     * something else, and so did the `DAV:grant` set's own reason: both named
     * the stranger they had found. Neither does now — the stranger is struck
     * and the grant is refused for what it is left with. See
     * {@see AChildNobodyIgnoredTest}.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function bodiesAndTheReasonTheyAreRefused(): iterable
    {
        yield 'no body at all' => [
            '',
            'An ACL request with no body names no list.',
        ];

        yield 'a body that is no DAV:acl' => [
            '<?xml version="1.0" encoding="utf-8" ?><D:propertyupdate xmlns:D="DAV:"/>',
            'The body of an ACL request is a DAV:acl.',
        ];

        yield 'a DAV:grant holding nothing the production names' => [
            '<?xml version="1.0" encoding="utf-8" ?><D:acl xmlns:D="DAV:"><D:ace>'
            . '<D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant><D:read/></D:grant></D:ace></D:acl>',
            'A DAV:grant that grants nothing is not an entry.',
        ];
    }

    /**
     * Three bodies, three reasons, one status: the reason is the only thing
     * that tells a deployment's log which of the guards refused.
     */
    #[DataProvider('bodiesAndTheReasonTheyAreRefused')]
    public function testAskedAsAMethodEachRefusalSaysWhichGuardSpoke(string $body, string $reason): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage($reason);

        ($this->theMethod())(new Request(
            'ACL',
            '/container',
            headers: new Headers(['Host' => 'localhost']),
            body: new Body($body),
        ));
    }

    /**
     * §8.1.1: "The ACEs submitted in the ACL request MUST NOT include a deny
     * ACE", which applies because this server's `DAV:acl-restrictions`
     * include `DAV:grant-only`.
     */
    public function testADenyIsRefusedBecauseTheRestrictionsSayGrantOnly(): void
    {
        $answer = $this->ask(
            '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:deny><D:privilege><D:read/></D:privilege></D:deny></D:ace>',
        );

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:error', (string) $answer->body());
        self::assertStringContainsString('<d:grant-only/>', (string) $answer->body());
    }

    /**
     * §8.1.1: "The ACL request MUST NOT include a DAV:invert element",
     * likewise declared in the restrictions.
     */
    public function testAnInvertedPrincipalIsRefusedTheSameWay(): void
    {
        $answer = $this->ask(
            '<D:ace><D:invert><D:principal><D:href>/principals/a</D:href></D:principal></D:invert>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
        );

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:no-invert/>', (string) $answer->body());
    }

    /**
     * §8.1.1: "The ACL request MUST NOT attempt to grant or deny an abstract
     * privilege (see Section 5.3)."
     */
    public function testAnAbstractPrivilegeIsRefusedByItsOwnPrecondition(): void
    {
        // The asker holds `DAV:write-acl` by name rather than `DAV:all`: in
        // this tree that aggregate is abstract, and since PR #233 a set
        // cannot be built from an abstract name at all.
        $answer = $this->ask(
            $this->oneGrantTo('/principals/a', 'all'),
            holding: ['{DAV:}write-acl'],
            privileges: $this->treeWithAnAbstractAll(),
        );

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:no-abstract/>', (string) $answer->body());
    }

    /**
     * §8.1.1: "The ACEs submitted in the ACL request MUST be supported by the
     * resource."
     */
    public function testAPrivilegeNoTreeHasIsRefusedByAnother(): void
    {
        $answer = $this->ask($this->oneGrantTo('/principals/a', 'write-everything'));

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:not-supported-privilege/>', (string) $answer->body());
    }

    /**
     * **And the resource's own tree decides**, not the server's: §5.5.2 asks
     * for privileges "specified in the DAV:supported-privilege-set **of that
     * resource**", and RFC 6638 §6 hangs the scheduling privileges on the
     * collections "on which they are defined".
     */
    public function testWhatTheNodeItselfDefinesIsSupportedThere(): void
    {
        $granting = '<D:ace><D:principal><D:href>/principals/a</D:href></D:principal>'
            . '<D:grant><D:privilege><X:own-one xmlns:X="https://dav.services/test"/></D:privilege></D:grant>'
            . '</D:ace>';

        $writer = new RecordingAclWriter();

        self::assertSame(200, $this->ask($granting, writer: $writer, onANodeOfItsOwn: true)->status());
        self::assertSame([['/principals/a', ['{https://dav.services/test}own-one']]], $writer->asPairs());

        // And nowhere else, which is the half that makes it the resource's
        // tree rather than the server's.
        self::assertSame(403, $this->ask($granting)->status());
    }

    /**
     * 📌 §5.5.1 has `DAV:property`, and this server cannot store one.
     */
    public function testAPrincipalFormThisServerCannotStoreIsNotAllowed(): void
    {
        $answer = $this->ask(
            '<D:ace><D:principal><D:property><D:owner/></D:property></D:principal>'
            . '<D:grant><D:privilege><D:read/></D:privilege></D:grant></D:ace>',
        );

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:allowed-principal/>', (string) $answer->body());
    }

    /**
     * A refused request writes nothing at all, whichever of the five refused
     * it: §8.1 has the list updated "to exactly match" the body or the
     * request fail, and a partial list is neither.
     */
    public function testARefusedRequestWritesNothing(): void
    {
        $writer = new RecordingAclWriter();

        $this->ask(
            $this->oneGrantTo('/principals/a', 'read')
            . '<D:ace><D:principal><D:href>/principals/b</D:href></D:principal>'
            . '<D:deny><D:privilege><D:read/></D:privilege></D:deny></D:ace>',
            writer: $writer,
        );

        self::assertSame([], $writer->written);
    }

    /**
     * And a server with no writer answers as it always did, because §7.2 ties
     * `access-control` to supporting what the memo requires and a deployment
     * that cannot store a list does not.
     */
    public function testAServerWithNoWriterStillSaysItIsNotImplemented(): void
    {
        $answer = $this->server(null)->handle(new Request(
            'ACL',
            '/container',
            body: new Body($this->bodyAround($this->oneGrantTo('/principals/a', 'read'))),
        ));

        self::assertSame(501, $answer->status());
    }

    /**
     * **And a refusal the deployment raises reaches the client as it
     * stands.** §8.1.1 gives the shape for a restriction only a deployment
     * knows — `DAV:no-ace-conflict`, "a catchall error code indicating that
     * an implementation-specific ACL restriction has been violated" — and
     * {@see \DavServices\Acl\IAclWriter} promises that a `Forbidden` raised
     * there arrives whole. The method neither translates it nor wraps it.
     */
    public function testARestrictionOfTheDeploymentsOwnArrivesAsItWasRaised(): void
    {
        $server = $this->server(new class () implements IAclWriter {
            public function setAcl(string $path, array $aces): void
            {
                throw new Forbidden(
                    'This deployment keeps one entry for the owner.',
                    '{DAV:}no-ace-conflict',
                );
            }
        });

        $answer = $server->handle(new Request(
            'ACL',
            '/container',
            headers: new Headers(['Host' => 'localhost']),
            body: new Body($this->bodyAround($this->oneGrantTo('/principals/a', 'read'))),
        ));

        self::assertSame(403, $answer->status());
        self::assertStringContainsString('<d:no-ace-conflict/>', (string) $answer->body());
    }

    /**
     * One `DAV:ace` granting those privileges to that principal.
     */
    private function oneGrantTo(string $principal, string ...$privileges): string
    {
        $granted = '';

        foreach ($privileges as $privilege) {
            $granted .= '<D:privilege><D:' . $privilege . '/></D:privilege>';
        }

        return '<D:ace><D:principal><D:href>' . $principal . '</D:href></D:principal>'
            . '<D:grant>' . $granted . '</D:grant></D:ace>';
    }

    private function bodyAround(string $entries): string
    {
        return '<?xml version="1.0" encoding="utf-8" ?><D:acl xmlns:D="DAV:">' . $entries . '</D:acl>';
    }

    /**
     * The tree of §5.3.1, whose `DAV:all` is abstract.
     */
    private function treeWithAnAbstractAll(): Privilege
    {
        return new Privilege('{DAV:}all', 'Any operation', [
            new Privilege('{DAV:}read', 'Read any object'),
            new Privilege('{DAV:}write', 'Write any object'),
            new Privilege('{DAV:}write-acl', 'Write ACL'),
        ], true);
    }

    /**
     * @param list<string> $holding
     */
    private function ask(
        string $entries,
        array $holding = ['{DAV:}all'],
        ?IAclWriter $writer = null,
        bool $hidden = false,
        ?Privilege $privileges = null,
        bool $onANodeOfItsOwn = false,
    ): Response {
        return $this->askWith($this->bodyAround($entries), $holding, $writer, $hidden, $privileges, $onANodeOfItsOwn);
    }

    /**
     * @param list<string> $holding
     */
    private function askWith(
        string $body,
        array $holding = ['{DAV:}all'],
        ?IAclWriter $writer = null,
        bool $hidden = false,
        ?Privilege $privileges = null,
        bool $onANodeOfItsOwn = false,
    ): Response {
        $server = $this->server($writer ?? new RecordingAclWriter(), $holding, $hidden, $privileges, $onANodeOfItsOwn);

        return $server->handle(new Request(
            'ACL',
            '/container',
            headers: new Headers(['Host' => 'localhost']),
            body: new Body($body),
        ));
    }

    /**
     * The method on its own, which is the only way a refusal's reason can be
     * read at all: `Server::handle()` turns it into a status and drops the
     * text.
     */
    private function theMethod(): AclMethod
    {
        $writer = new RecordingAclWriter();

        return new AclMethod($this->server($writer), $writer);
    }

    /**
     * @param list<string> $holding
     */
    private function server(
        ?IAclWriter $writer,
        array $holding = ['{DAV:}all'],
        bool $hidden = false,
        ?Privilege $privileges = null,
        bool $onANodeOfItsOwn = false,
    ): Server {
        $root = new MemoryCollection('');
        $container = $onANodeOfItsOwn
            ? new PrivilegedCollection('container')
            : new MemoryCollection('container');

        $container->add(new MemoryFile('index.html', 'nothing'));
        $root->add($container);

        // **The principals these bodies name have to be in the tree**, since
        // §8.1.1's `DAV:recognized-principal` is held — see
        // {@see APrincipalNobodyLookedForTest}. While this file was written
        // there were none here and every href went through unexamined, which
        // is exactly what that slice found and measured.
        $root->add(new PrincipalCollection('principals', new MemoryPrincipalBackend(
            new PrincipalInfo('a', 'Principal A'),
            new PrincipalInfo('b', 'Principal B'),
            new PrincipalInfo('esedlar', 'Eric Sedlar'),
            new PrincipalInfo('fielding', 'Roy Fielding'),
        )));

        $server = new Server(new Tree($root));
        $propFind = new PropFind($server);
        $options = new Options($server);

        $server->onMethod('PROPFIND', $propFind(...));
        $server->onMethod('OPTIONS', $options(...));
        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/fielding'),
        );

        (new Acl(
            $server,
            new ArrayPrivilegeResolver(
                [self::FIELDING => ['container' => $holding]],
                $privileges ?? Privilege::standard(),
            ),
            $privileges,
            $hidden,
            null,
            $writer,
        ))->register(new Report($server));

        return $server;
    }
}
