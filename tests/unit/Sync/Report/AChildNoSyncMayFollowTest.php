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

namespace DavServices\Tests\Unit\Sync\Report;

use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\Property\LiveProperties;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Event\EventEmitter;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Sync\IRevisions;
use DavServices\Sync\Journal;
use DavServices\Sync\Report\SyncCollection;
use DavServices\Sync\Token;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Tests\Unit\Sync\FixedRevisions;
use DavServices\Tests\Unit\Sync\MemoryJournalBackend;
use DavServices\Tests\Unit\Sync\PatchyRevisions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Test list for a child collection a `DAV:sync-collection` report may not
 * follow. RFC 6578 §3.2 and §3.3, R-SYNC-01, P3-24.
 *
 * > §3.3: Note that when a server supports a DAV:sync-level XML element with a
 * > value of "infinite", it might not be possible to synchronize some child
 * > collections within the collection targeted by the report. When this
 * > occurs, the server MUST include a DAV:response element for the child
 * > collection with status 403 (Forbidden). The 403 response MUST be sent
 * > once, when the collection is first reported to the client.
 *
 * > §3.2: For members that are collections and are unable to support the
 * > DAV:sync-collection report, the DAV:response MUST contain one DAV:status
 * > with a value set to '403 Forbidden', a DAV:error containing
 * > DAV:supported-report or DAV:sync-traversal-supported (see Section 3.3 for
 * > which is appropriate) and MUST NOT contain any DAV:propstat element.
 *
 * ## Which of the two elements this server sends
 *
 * §3.3 names two causes, and this library can only ever have the first: "The
 * DAV:sync-collection report is not supported at all on the child collection.
 * The DAV:error element MUST contain the DAV:supported-report element."
 * {@see IRevisions::revisionOf()} answering null is what makes a collection
 * unsynchronisable here, and it answers the same wherever it is asked — a
 * report sent straight at that child is refused with that very element, which
 * is what `SyncCollection::__invoke()` has done since the report was written.
 *
 * 📌 **`DAV:sync-traversal-supported` is the other cause and not this
 * server's**: "The server is unwilling to report results for the child
 * collection when a DAV:sync-collection report with the DAV:sync-level XML
 * element set to 'infinite' is executed on a parent resource. This might
 * happen when, for example, the synchronization state of the collection
 * resource is controlled by another subsystem. In such cases clients can
 * perform the DAV:sync-collection report directly on the child collection
 * instead." Sending it would tell a client to try the child directly, where
 * it would meet the same refusal — a server with such a subsystem is the one
 * §3.13's example prints, and this library has one seam that is asked one
 * question.
 *
 * ## And only where the report would have gone in
 *
 * §3.3 writes the proviso into one of its two levels: `infinite` reports every
 * member "provided child collections themselves also support the
 * DAV:sync-collection report", where `1` reports "only appropriate internal
 * member URLs (immediate children)" with no proviso at all. 📌 **So a level of
 * `1` names a child collection the way it names any other member**, with the
 * properties the body asked for: the report never goes into it, so there is
 * nothing it was unable to do. §3.2's sentence is unqualified and hands the
 * question on — "see Section 3.3 for which is appropriate" — and §3.3 is where
 * the circumstance is defined: "within the collection targeted by the report".
 *
 * 📌 **The "once" is kept by not repeating a member and not by remembering a
 * client**: §3.3 has the `403` "sent once, when the collection is first
 * reported", and a server that kept per-client records of what it had already
 * said is one this memo nowhere asks for — its tokens are opaque and name no
 * client. So the refusal is sent wherever the report names that child, which
 * on a subsequent synchronisation is only when something about it changed, and
 * §3.2's "A given member URL MUST appear only once in the response" is what
 * keeps it to one.
 */
#[CoversClass(SyncCollection::class)]
final class AChildNoSyncMayFollowTest extends TestCase
{
    private const HOME = '/home';

    /** The child this server keeps no synchronisation state for. */
    private const INNER = 'home/inner';

    /**
     * §3.13's own shape for such a child: the href, the status, the error —
     * and nothing else.
     */
    private const REFUSED = '<d:href>/home/inner/</d:href><d:status>HTTP/1.1 403 Forbidden</d:status>'
        . '<d:error><d:supported-report/></d:error>';

    /**
     * **§3.3's `403`, as §3.13 prints one**:
     *
     *     <D:response>
     *       <D:href>/home/cyrusdaboo/shared/</D:href>
     *       <D:status>HTTP/1.1 403 Forbidden</D:status>
     *       <D:error><D:sync-traversal-supported/></D:error>
     *     </D:response>
     *
     * with the element the cause decides — `DAV:supported-report` here, the
     * report being "not supported at all on the child collection".
     *
     * The collection is named with its trailing slash, RFC 4918 §5.2 asking
     * for one wherever a server produces the URL of a collection.
     */
    public function testAChildThisServerKeepsNoStateForIsNamedWithThat403(): void
    {
        $answer = $this->sync();

        self::assertSame(207, $answer->status());
        self::assertStringContainsString(self::REFUSED, (string) $answer->body());
    }

    /**
     * **And carries no `propstat`**, which §3.2 says in as many words: such a
     * response "MUST NOT contain any DAV:propstat element". A client reading
     * one would have properties for a collection it has just been told it
     * cannot synchronise.
     */
    public function testThatChildCarriesNoPropertiesOfItsOwn(): void
    {
        $body = (string) $this->sync()->body();

        self::assertStringNotContainsString('<d:href>/home/inner/</d:href><d:propstat>', $body);

        // Three members are described and the fourth is refused, so the
        // `propstat`s are one fewer than the responses rather than equal to
        // them, which is what every other answer of this report has.
        self::assertSame(4, substr_count($body, '<d:response>'));
        self::assertSame(3, substr_count($body, '<d:propstat>'));
    }

    /**
     * **The report does not go into it.** §3.3 reports every member at every
     * depth "provided child collections themselves also support the
     * DAV:sync-collection report", so a child that does not is where the walk
     * stops: its own members are no part of this answer, however deep they
     * lie.
     */
    public function testTheReportDoesNotGoIntoThatChild(): void
    {
        $body = (string) $this->sync()->body();

        self::assertStringNotContainsString('/home/inner/deep.ics', $body);
        self::assertStringNotContainsString('/home/inner/deeper/', $body);
        self::assertStringNotContainsString('/home/inner/deeper/bottom.ics', $body);
    }

    /**
     * **Everything beside it is answered as before**, and the answer still
     * carries the state it stands for: one child this server cannot follow is
     * not a report it cannot give. §3.2 asks for "one DAV:sync-token element
     * in addition to one DAV:response element for each member URL".
     *
     * **Including the members that come after it**, which is the same
     * sentence read to the end: a refusal is one response and not the end of
     * the answer.
     */
    public function testTheMembersBesideItAreAnsweredAsBefore(): void
    {
        $body = (string) $this->sync()->body();

        self::assertStringContainsString('<d:href>/home/one.ics</d:href><d:propstat>', $body);
        self::assertStringContainsString('<d:href>/home/two.ics</d:href><d:propstat>', $body);
        self::assertStringContainsString('<d:href>/home/three.ics</d:href><d:propstat>', $body);
        self::assertStringContainsString('<d:sync-token>https://dav.services/sync/', $body);
    }

    /**
     * **And a child this server does keep state for is walked into**, which is
     * the whole of §3.3's `infinite`: "all appropriate member URLs of the
     * collection specified as the request-URI are reported". Nothing is
     * refused that was not asked about.
     */
    public function testAChildThisServerKeepsStateForIsStillWalkedInto(): void
    {
        $body = (string) $this->sync(revisions: FixedRevisions::at(7))->body();

        self::assertStringContainsString('/home/inner/deep.ics', $body);
        self::assertStringContainsString('/home/inner/deeper/bottom.ics', $body);
        self::assertStringNotContainsString('403 Forbidden', $body);
    }

    /**
     * **At a level of `1` that same child is a member like any other.** §3.3
     * puts the proviso in the `infinite` bullet alone, and this level's says
     * only that "only appropriate internal member URLs (immediate children) of
     * the collection specified as the request-URI are reported" — the report
     * goes into nothing, so there is nothing it was unable to synchronise.
     *
     * §3.4's "All types of member (collection or non-collection) MUST be
     * reported" is what it is reported as.
     */
    public function testAtALevelOfOneThatChildIsAMemberLikeAnyOther(): void
    {
        $body = (string) $this->sync(level: '1')->body();

        self::assertStringContainsString('<d:href>/home/inner/</d:href><d:propstat>', $body);
        self::assertStringNotContainsString('403 Forbidden', $body);
        self::assertStringNotContainsString('<d:supported-report/>', $body);
    }

    /**
     * **A member that is no collection is never refused**, whatever this
     * server knows about its path: §3.2's sentence is about "members that are
     * collections", and a file supports no report of its own to be unable to
     * support.
     */
    public function testAFileIsNeverRefusedHoweverLittleIsKnownOfItsPath(): void
    {
        $body = (string) $this->sync(
            revisions: PatchyRevisions::of(FixedRevisions::at(7), 'home/one.ics'),
        )->body();

        self::assertStringContainsString('<d:href>/home/one.ics</d:href><d:propstat>', $body);
        self::assertStringNotContainsString('403 Forbidden', $body);
    }

    /**
     * **And no more so where the history named it**: a changed member that is
     * no collection carries its properties whatever this server knows of its
     * path, §3.2 giving that shape to "members that have changed (i.e., are
     * new or have had their mapped resource modified)" and the other to
     * "members that are collections".
     */
    public function testAChangedFileIsNeverRefusedEither(): void
    {
        $journal = new Journal(new MemoryJournalBackend());
        $held = $this->tokenOf($journal);

        $journal->recordAChange('home/one.ics');

        $body = (string) $this->sync(
            token: $held,
            revisions: PatchyRevisions::of($journal, 'home/one.ics'),
        )->body();

        self::assertStringContainsString('<d:href>/home/one.ics</d:href><d:propstat>', $body);
        self::assertStringNotContainsString('403 Forbidden', $body);
    }

    /**
     * **The same `403` on a subsequent synchronisation**, where the child comes
     * out of the history rather than out of the tree: §3.2's three response
     * shapes are what each member gets whichever way it was reached, and this
     * one is the shape for "members that are collections and are unable to
     * support the DAV:sync-collection report".
     *
     * This is also §3.3's own moment for it — "when the collection is first
     * reported to the client" — a child newly mapped since the client's token
     * being reported here for the first time.
     *
     * **And what changed after it is still answered**: the history is read in
     * order, so a member that changed later stands behind the refused child,
     * and §3.2 asks for "one DAV:response element for each member URL" of
     * them both.
     */
    public function testAChangedChildThatCannotBeFollowedIsNamedTheSameWay(): void
    {
        $body = (string) $this->afterAChangeTo(self::INNER, 'home/two.ics')->body();

        self::assertStringContainsString(self::REFUSED, $body);
        self::assertStringNotContainsString('<d:href>/home/inner/</d:href><d:propstat>', $body);
        self::assertStringContainsString('<d:href>/home/two.ics</d:href><d:propstat>', $body);
    }

    /**
     * **And a changed child this server does keep state for keeps its
     * properties**: §3.2 has a changed member carry "at least one DAV:propstat
     * element and MUST NOT contain any DAV:status element", and a collection
     * is a member like another where the report can follow it.
     */
    public function testAChangedChildThisServerKeepsStateForKeepsItsProperties(): void
    {
        $journal = new Journal(new MemoryJournalBackend());
        $held = $this->tokenOf($journal);

        $journal->recordAChange(self::INNER);

        $body = (string) $this->sync(token: $held, revisions: $journal)->body();

        self::assertStringContainsString('<d:href>/home/inner/</d:href><d:propstat>', $body);
        self::assertStringNotContainsString('403 Forbidden', $body);
    }

    /**
     * **And it is named once**, §3.2: "A given member URL MUST appear only
     * once in the response." A refusal written beside the description rather
     * than in its place would be the one member a client saw twice.
     */
    public function testThatChildIsNamedOnlyOnce(): void
    {
        self::assertSame(1, substr_count((string) $this->sync()->body(), '<d:href>/home/inner/</d:href>'));
        self::assertSame(
            1,
            substr_count((string) $this->afterAChangeTo(self::INNER)->body(), '<d:href>/home/inner/</d:href>'),
        );
    }

    /**
     * A subsequent synchronisation of a home whose child collection is one no
     * state is kept for, after those members changed in that order.
     */
    private function afterAChangeTo(string ...$members): Response
    {
        $journal = new Journal(new MemoryJournalBackend());
        $held = $this->tokenOf($journal);

        foreach ($members as $member) {
            $journal->recordAChange($member);
        }

        return $this->sync(token: $held, revisions: PatchyRevisions::of($journal, self::INNER));
    }

    /**
     * Runs the report over a server that keeps no state for `/home/inner/`.
     *
     * @param string $token What the `DAV:sync-token` carries
     * @param string $level What the `DAV:sync-level` says
     * @param IRevisions|null $revisions What knows where each collection
     *                                   stands, the patchy store by default
     */
    private function sync(
        string $token = '',
        string $level = 'infinite',
        ?IRevisions $revisions = null,
    ): Response {
        $server = $this->server();
        $body = sprintf(
            '<sync-collection xmlns="DAV:"><sync-token>%s</sync-token><sync-level>%s</sync-level>'
            . '<prop><getetag/></prop></sync-collection>',
            htmlspecialchars($token, ENT_XML1),
            $level,
        );
        $report = new SyncCollection(
            $server,
            $revisions ?? PatchyRevisions::of(FixedRevisions::at(7), self::INNER),
        );

        return $report(
            new Request(
                'REPORT',
                self::HOME,
                headers: new Headers(['Depth' => '0']),
                body: new Body($body),
            ),
            $server->reader()->parse($body),
        );
    }

    /**
     * A home with three files and a collection holding two more, the
     * collection standing **between** the files rather than last: a refusal
     * that ended the answer would otherwise look like one that did not.
     */
    private function server(): Server
    {
        $deeper = (new MemoryCollection('deeper'))->add(new MemoryFile('bottom.ics', 'BEGIN:VCALENDAR'));
        $inner = (new MemoryCollection('inner'))
            ->add(new MemoryFile('deep.ics', 'BEGIN:VCALENDAR'))
            ->add($deeper);
        $home = (new MemoryCollection('home'))
            ->add(new MemoryFile('one.ics', 'BEGIN:VCALENDAR'))
            ->add(new MemoryFile('two.ics', 'BEGIN:VCALENDAR'))
            ->add($inner)
            ->add(new MemoryFile('three.ics', 'BEGIN:VCALENDAR'));
        $events = new EventEmitter();

        $events->on(PropertiesRequested::class, (new LiveProperties())(...));

        return new Server(new Tree((new MemoryCollection(''))->add($home)), $events);
    }

    /**
     * The token the home stands at now, as a client would have been handed it.
     */
    private function tokenOf(Journal $journal): string
    {
        return (string) Token::for('home', $journal->revisionOf('home'));
    }
}
