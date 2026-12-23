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

use DavServices\Acl\Privilege;
use DavServices\Acl\PrivilegeSet;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Method\Report;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Plugin\Acl;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list, derived from RFC 3744 §5.3, §5.4 and §5.5.2.
 *
 * **An abstract privilege is one nobody may be granted, and this server
 * granted it.** §5.3 says it twice over, in consecutive sentences:
 *
 * > An abstract privilege MUST NOT be used in an ACE for that resource.
 * > Servers MUST fail an attempt to set an abstract privilege.
 *
 * §5.5.2 says the same of the property this server writes the entries into:
 *
 * > A DAV:grant or DAV:deny element of the DAV:acl of a resource MUST only
 * > contain non-abstract elements specified in the DAV:supported-privilege-set
 * > of that resource.
 *
 * And §8.1.1 carries it as a precondition for the method that is yet to come:
 * "(DAV:no-abstract): The ACL request MUST NOT attempt to grant or deny an
 * abstract privilege (see Section 5.3)."
 *
 * Until now `Acl\PrivilegeSet::of()` refused only a name that is in no tree.
 * A deployment that marked one abstract — which §3 invites, "Abstract
 * privileges are useful for modeling privileges that otherwise would not be
 * exposed via the protocol" — could still hand it over, and
 * `Plugin\Acl::entry()` wrote it into a `DAV:grant`.
 *
 * ## The second half: reached is not the same as settable
 *
 * §5.4 draws a line this server did not have:
 *
 * > If the current user is granted a specific privilege, that privilege must
 * > belong to the set of privileges that may be set on this resource.
 * > Therefore, each element in the DAV:current-user-privilege-set property
 * > MUST identify a non-abstract privilege from the
 * > DAV:supported-privilege-set property.
 *
 * §5.4.1 then prints both halves of it in one paragraph. The abstract ones
 * **are** held — "Since the DAV:read privilege contains the DAV:read-acl and
 * DAV:read-current-user-privilege-set privileges (see Section 5.3.1), the
 * principal with username "khare" can read the ACL property, and the
 * DAV:current-user-privilege-set property" — and they are **not** reported:
 *
 * > However, the DAV:all, DAV:read-acl, DAV:write-acl and
 * > DAV:read-current-user-privilege-set privileges are not listed in the
 * > value of DAV:current-user-privilege-set, since (for this example) they
 * > are abstract privileges.
 *
 * So the check and the report part company, and a set has to carry both: what
 * holding a privilege **comes to**, which is what every guard asks, and what
 * of that **may be written down**, which is what §5.4 and §5.5.2 allow. This
 * server answered the first to both questions, and so printed as its
 * `DAV:current-user-privilege-set` the very answer §5.4.1 prints as wrong.
 *
 * Measured on 23.12.2026, on the tree of §5.3.1 with `DAV:read` granted:
 *
 *     <d:current-user-privilege-set>
 *       <d:privilege><d:read/></d:privilege>
 *       <d:privilege><d:read-acl/></d:privilege>
 *       <d:privilege><d:read-current-user-privilege-set/></d:privilege>
 *     </d:current-user-privilege-set>
 *
 * against §5.4.1's own response, which carries `DAV:read` and nothing else.
 *
 * ## What is not here
 *
 * 📌 `DAV:need-privileges` is left alone. §7.1.1 asks it to say "what the
 * lacking privileges were" and says nothing about abstractness, and a
 * privilege that is wanting is wanting whether or not anybody could have been
 * granted it by name — telling a client it lacks `DAV:read-acl` is true even
 * where only an aggregate could have given it.
 *
 * 📌 Nothing here marks anything in this server's own trees abstract.
 * {@see Privilege::isAbstract()} explains why the standard tree does not, and
 * RFC 6638 §6 forbids it outright for the scheduling privileges — "All the
 * scheduling privileges MUST be non-abstract". The flag is a deployment's,
 * and until now it was a flag that reported itself and changed nothing.
 */
#[CoversClass(Privilege::class)]
#[CoversClass(PrivilegeSet::class)]
#[CoversClass(Acl::class)]
final class AnAbstractPrivilegeNobodyRefusedTest extends TestCase
{
    /**
     * The four §5.3.1 marks abstract, which §5.4.1 then names one by one.
     *
     * @return iterable<string, array{string}>
     */
    public static function theFourThatAreAbstract(): iterable
    {
        yield 'all' => ['{DAV:}all'];

        yield 'read-acl' => ['{DAV:}read-acl'];

        yield 'read-current-user-privilege-set' => ['{DAV:}read-current-user-privilege-set'];

        yield 'write-acl' => ['{DAV:}write-acl'];
    }

    /**
     * The four it leaves alone, so that the refusal is shown to be about
     * abstractness rather than about the tree.
     *
     * @return iterable<string, array{string}>
     */
    public static function theFourThatAreNot(): iterable
    {
        yield 'read' => ['{DAV:}read'];

        yield 'write' => ['{DAV:}write'];

        yield 'write-content' => ['{DAV:}write-content'];

        yield 'unlock' => ['{DAV:}unlock'];
    }

    /**
     * §5.3: "Servers MUST fail an attempt to set an abstract privilege."
     */
    public function testAnAbstractPrivilegeCannotBeGranted(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PrivilegeSet::of($this->theTreeOfSectionFiveThreeOne(), '{DAV:}all');
    }

    /**
     * And it says which one, because a deployment that wrote four names into
     * a rule has four to look through.
     */
    public function testAndTheRefusalSaysWhichOne(): void
    {
        $this->expectExceptionMessage('{DAV:}read-acl');

        PrivilegeSet::of($this->theTreeOfSectionFiveThreeOne(), '{DAV:}read-acl');
    }

    #[DataProvider('theFourThatAreAbstract')]
    public function testEachOfTheFourMarkedAbstractIsRefused(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        PrivilegeSet::of($this->theTreeOfSectionFiveThreeOne(), $name);
    }

    /**
     * And the other four go through untouched: the refusal is about the
     * modifier, not about the tree it was read from.
     */
    #[DataProvider('theFourThatAreNot')]
    public function testWhereasTheOnesThatAreNotGoThrough(string $name): void
    {
        self::assertSame([$name], PrivilegeSet::of($this->theTreeOfSectionFiveThreeOne(), $name)->granted());
    }

    /**
     * **A good name before it does not carry it in.** `of()` takes a list, and
     * a guard that stopped looking once something was accepted would let the
     * second name through.
     */
    public function testNorDoesAGrantableOneBesideItCarryItIn(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PrivilegeSet::of($this->theTreeOfSectionFiveThreeOne(), '{DAV:}read', '{DAV:}write-acl');
    }

    /**
     * §5.4.1's first half: khare, who was granted `DAV:read` alone, "can read
     * the ACL property" — so what an aggregate reaches is held, abstract or
     * not, and the guards go on asking the same question they always asked.
     */
    public function testWhatAnAggregateReachesIsHeldEvenWhereItIsAbstract(): void
    {
        $read = PrivilegeSet::of($this->theTreeOfSectionFiveThreeOne(), '{DAV:}read');

        self::assertTrue($read->has('{DAV:}read-acl'));
        self::assertTrue($read->has('{DAV:}read-current-user-privilege-set'));
    }

    /**
     * §5.4.1's second half: neither of the two is "listed in the value of
     * DAV:current-user-privilege-set, since (for this example) they are
     * abstract privileges".
     */
    public function testButNeitherIsAmongWhatMayBeSetHere(): void
    {
        $read = PrivilegeSet::of($this->theTreeOfSectionFiveThreeOne(), '{DAV:}read');

        self::assertSame(['{DAV:}read'], $read->settable());
    }

    /**
     * An aggregate that is itself abstract hands over its children and keeps
     * itself out — §3's own example, where `read-all` is "a non-abstract
     * aggregate privilege … that holds DAV:read, and DAV:read-acl" and the two
     * it holds are abstract. Asked of the privilege rather than of a set,
     * because a set can no longer be made from an abstract name at all.
     */
    public function testAnAbstractAggregateKeepsItsChildrenAndNotItself(): void
    {
        $settable = $this->theTreeOfSectionFiveThreeOne()->settable();

        self::assertSame(
            ['{DAV:}read', '{DAV:}write', '{DAV:}write-properties', '{DAV:}write-content', '{DAV:}unlock'],
            $settable,
        );
    }

    /**
     * And where nothing is abstract — which is every tree this server ships —
     * nothing is left out, so the line §5.4 draws costs a deployment that drew
     * none of its own exactly nothing.
     */
    public function testWhereNothingIsAbstractNothingIsLeftOut(): void
    {
        $set = PrivilegeSet::of(Privilege::standard(), '{DAV:}write');

        self::assertSame($set->flattened(), $set->settable());
    }

    /**
     * Nobody in particular holds nothing, and may therefore set nothing
     * (R-PRIV-03).
     */
    public function testNobodyInParticularMaySetNothing(): void
    {
        self::assertSame([], PrivilegeSet::nothing()->settable());
    }

    /**
     * A principal may be in two groups, and what the two may set together is
     * what either may.
     */
    public function testTwoSetsTogetherKeepWhatEachMaySet(): void
    {
        $tree = $this->theTreeOfSectionFiveThreeOne();
        $merged = PrivilegeSet::of($tree, '{DAV:}read')->merged(PrivilegeSet::of($tree, '{DAV:}unlock'));

        self::assertSame(['{DAV:}read', '{DAV:}unlock'], $merged->settable());
    }

    /**
     * And each name once, because the property would otherwise say it twice.
     */
    public function testAndNameEachOfThemOnlyOnce(): void
    {
        $tree = $this->theTreeOfSectionFiveThreeOne();
        $merged = PrivilegeSet::of($tree, '{DAV:}write')->merged(PrivilegeSet::of($tree, '{DAV:}write-content'));

        self::assertSame(['{DAV:}write', '{DAV:}write-properties', '{DAV:}write-content'], $merged->settable());
    }

    /**
     * §5.4 through the protocol: the property names what was granted and
     * leaves out what is only reached.
     */
    public function testThePropertyDoesNotNameAnAbstractPrivilege(): void
    {
        $body = $this->ask('current-user-privilege-set');

        self::assertStringContainsString('<d:privilege><d:read/></d:privilege>', $body);
        self::assertStringNotContainsString('read-acl', $body);
        self::assertStringNotContainsString('read-current-user-privilege-set', $body);
    }

    /**
     * Which is, element for element, the answer §5.4.1 prints.
     */
    public function testWhichIsTheAnswerTheExampleInFiveFourOnePrints(): void
    {
        self::assertStringContainsString(
            '<d:current-user-privilege-set><d:privilege><d:read/></d:privilege></d:current-user-privilege-set>',
            $this->ask('current-user-privilege-set'),
        );
    }

    /**
     * And khare still reads the list at all, which is what §3.6's guard would
     * have refused had the abstract `DAV:read-acl` stopped being held along
     * the way: the report is narrower than the check, and only the report.
     */
    public function testAndTheListItselfIsStillReadable(): void
    {
        $body = $this->ask('acl');

        self::assertStringNotContainsString('403', $body);
        self::assertStringContainsString('<d:grant><d:privilege><d:read/></d:privilege></d:grant>', $body);
    }

    /**
     * The tree of §5.3.1, abstract markings and all — not normative, as the
     * memo says, "except that it reflects the normative aggregation rules
     * given in Section 3.12", which is what makes it the right tree to ask
     * these questions of.
     */
    private function theTreeOfSectionFiveThreeOne(): Privilege
    {
        return new Privilege('{DAV:}all', 'Any operation', [
            new Privilege('{DAV:}read', 'Read any object', [
                new Privilege('{DAV:}read-acl', 'Read ACL', [], true),
                new Privilege(
                    '{DAV:}read-current-user-privilege-set',
                    'Read current user privilege set property',
                    [],
                    true,
                ),
            ]),
            new Privilege('{DAV:}write', 'Write any object', [
                new Privilege('{DAV:}write-acl', 'Write ACL', [], true),
                new Privilege('{DAV:}write-properties', 'Write properties'),
                new Privilege('{DAV:}write-content', 'Write resource content'),
            ]),
            new Privilege('{DAV:}unlock', 'Unlock resource'),
        ], true);
    }

    /**
     * §5.4.1's request, as far as this server can be asked it: khare holds
     * `DAV:read` on `/papers/`, and nothing else.
     */
    private function ask(string $property): string
    {
        $root = new MemoryCollection('');

        $root->add(new MemoryFile('papers', 'nothing in particular'));

        $server = new Server(new Tree($root));
        $propFind = new PropFind($server);

        $server->onMethod('PROPFIND', $propFind(...));
        $server->events()->on(
            CurrentPrincipalRequested::class,
            static fn (CurrentPrincipalRequested $event) => $event->answerWith('principals/khare'),
        );

        $tree = $this->theTreeOfSectionFiveThreeOne();

        (new Acl(
            $server,
            new ArrayPrivilegeResolver(['/principals/khare' => ['papers' => ['{DAV:}read']]], $tree),
            $tree,
        ))->register(new Report($server));

        return (string) $server->handle(new Request(
            'PROPFIND',
            '/papers',
            headers: new Headers(['Depth' => '0']),
            body: new Body('<D:propfind xmlns:D="DAV:"><D:prop><D:' . $property . '/></D:prop></D:propfind>'),
        ))->body();
    }
}
