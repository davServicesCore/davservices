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

namespace DavServices\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use ShardedCoverage;

require_once __DIR__ . '/../../../bin/lib/ShardedCoverage.php';

/**
 * Test list for what a shard may say about a file's branches.
 *
 * ## The measurement this is about
 *
 * The suite runs in shards and the reports are merged. Branch coverage is
 * recorded per *opcode*, and **PHP compiles the same function differently
 * depending on which classes happen to be loaded already**: a `match` whose
 * arms name constants of other classes comes out with one opcode more where
 * those classes are not yet in memory, which shifts every branch id after it.
 *
 * Measured on 14.10.2026, `Dav\Collation\Collations::named()` came out in
 * three layouts across nine shards:
 *
 *     shard 4  ids 0,4,6,8,11,14,15,19,23,27,33   none hit
 *     shard 5  ids 0,4,6,9,12,15,16,20,24,28,34   all hit
 *     shard 6  ids 0,4,6,8,10,12,13,17,21,25,31   all hit
 *     shard 9  ids 0,4,6,9,12,15,16,20,24,28,34   none hit
 *
 * Shards 4 and 9 never tested that class — they merely *loaded* it, because a
 * `CARDDAV:text-match` resolves its collation through it. Merging all four
 * unions the ids, so six of shard 4's land in the report having never been
 * reachable by any test, and a floor of 100 % can never be met again.
 *
 * ## The rule, and why it cannot hide a gap
 *
 * **A shard that measured nothing in a file has nothing to say about that
 * file's branches**, so its layout is left out — unless no shard measured the
 * file at all, in which case it is the only thing there is to say, and an
 * untested class must keep counting against the floor.
 *
 * It cannot hide a real gap: an uncovered branch is uncovered in the layout of
 * the shard that *did* run the tests, and that layout stays. What goes is a
 * second numbering of the same source, which measures the compiler rather than
 * the tests.
 *
 * Where two shards both measured a file, both layouts stay. That case is
 * genuinely ambiguous — each has tested part of the function — and keeping
 * both is the strict reading.
 */
final class ShardedCoverageTest extends TestCase
{
    private const FILE = 'src/davservices/Dav/Collation/Collations.php';

    private const OTHER = 'src/davservices/Dav/Collation/Octet.php';

    /**
     * **The whole point**: the shard that ran the tests keeps its layout, and
     * the shard that only loaded the class loses its own.
     */
    public function testAShardThatMeasuredNothingSaysNothingAboutTheBranches(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            self::shard(measured: false, ids: [0, 4, 8]),
            self::shard(measured: true, ids: [0, 4, 9]),
        ]);

        self::assertSame([], self::filesIn($kept, 0), 'the shard that only loaded it');
        self::assertSame([self::FILE], self::filesIn($kept, 1), 'the shard that tested it');
    }

    /**
     * **A file nobody measured keeps every record**, because dropping them all
     * would take the file out of the report, and a class no test touches is
     * exactly what a coverage floor is for.
     */
    public function testAFileNobodyMeasuredIsStillReported(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            self::shard(measured: false, ids: [0, 4, 8]),
            self::shard(measured: false, ids: [0, 4, 9]),
        ]);

        self::assertSame([self::FILE], self::filesIn($kept, 0));
        self::assertSame([self::FILE], self::filesIn($kept, 1));
    }

    /**
     * Two shards that each tested part of a file both keep their layouts: each
     * has something to say, and which of the two numberings is the "real" one
     * is not a question this can answer.
     */
    public function testTwoShardsThatBothMeasuredItBothKeepTheirLayout(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            self::shard(measured: true, ids: [0, 4, 8]),
            self::shard(measured: true, ids: [0, 4, 9]),
        ]);

        self::assertSame([self::FILE], self::filesIn($kept, 0));
        self::assertSame([self::FILE], self::filesIn($kept, 1));
    }

    /**
     * What a shard measured in one file says nothing about another: the rule is
     * per file, because that is where the layouts are.
     */
    public function testTheRuleIsAppliedPerFile(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            [
                'lines' => [self::FILE => [90 => []], self::OTHER => [20 => ['a test']]],
                'functions' => [self::FILE => ['named' => []], self::OTHER => ['prepare' => []]],
            ],
            self::shard(measured: true, ids: [0, 4, 9]),
        ]);

        self::assertSame([self::OTHER], self::filesIn($kept, 0), 'it kept the file it measured');
    }

    /**
     * A shard with no record for the file at all is left exactly as it was —
     * there is nothing to drop, and inventing an empty record would add a file
     * to the report that this shard never saw.
     */
    public function testAShardWithoutTheFileIsLeftAlone(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            ['lines' => [], 'functions' => []],
            self::shard(measured: true, ids: [0, 4, 9]),
        ]);

        self::assertSame([], self::filesIn($kept, 0));
    }

    /**
     * A file whose lines were measured but which has no function record at all
     * — a script rather than a class — is no special case and no crash.
     */
    public function testAMeasuredFileWithoutFunctionsIsNoTrouble(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            ['lines' => [self::FILE => [90 => ['a test']]], 'functions' => []],
        ]);

        self::assertSame([], self::filesIn($kept, 0));
    }

    /**
     * One line hit anywhere in the file is enough to have measured it: the
     * question is whether this shard ran any of that code, not how much.
     */
    public function testOneLineHitIsEnoughToHaveMeasuredIt(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            [
                'lines' => [self::FILE => [90 => [], 91 => [], 92 => ['a test']]],
                'functions' => [self::FILE => ['named' => []]],
            ],
            self::shard(measured: true, ids: [0, 4, 9]),
        ]);

        self::assertSame([self::FILE], self::filesIn($kept, 0));
    }

    /**
     * **A record that is no list of lines is no answer either.** The reports
     * come from another library, whose own types promise nothing about their
     * shape, so a shard that handed over something else is passed over rather
     * than read — and it has said nothing about that file's branches, which is
     * exactly what being passed over means here.
     */
    public function testARecordThatIsNoListOfLinesSaysNothing(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            ['lines' => [self::FILE => 'not a list of lines'], 'functions' => [self::FILE => ['named' => []]]],
            self::shard(measured: true, ids: [0, 4, 9]),
        ]);

        self::assertSame([], self::filesIn($kept, 0));
    }

    /**
     * **The same rule one level down.** Two shards that each ran part of a
     * file both keep their layouts, and then disagree about a function only
     * one of them ran.
     *
     * Measured on 08.11.2026 on `Plugin\Scheduling::guardTheCollections()`,
     * once a second test file of that plugin had landed in a shard of its own:
     *
     *     shard 7  ids 0,13,14,20,25,26  all hit
     *     shard 8  ids 0,16,17,23,28,29  none hit
     *
     * The source is one `foreach` over two constants of another class, and
     * shard 8 — which runs the delivery and never a `DELETE` — compiled it
     * three opcodes longer. Unioned, the function came out with eleven
     * branches of which five no test could ever reach, and a floor of 100 %
     * stopped being meetable.
     */
    public function testAFunctionBelongsToTheShardThatRanIt(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => ['named' => self::record([0 => true, 13 => true])]],
            [self::FILE => ['named' => self::record([0 => false, 16 => false])]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame([], self::functionsIn($kept, 1), 'the numbering of a shard that never ran it is gone');
    }

    /**
     * **A function no shard ran keeps every layout it has.** Then there is
     * nothing to prefer, and code no test reaches must go on counting against
     * the floor — which is the whole point of measuring.
     */
    public function testAFunctionNobodyRanIsStillReported(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => ['named' => self::record([0 => false, 13 => false])]],
            [self::FILE => ['named' => self::record([0 => false, 16 => false])]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame(['named'], self::functionsIn($kept, 1));
    }

    /**
     * **And where both shards ran it, both layouts stay.** Each has tested
     * part of it, which of the two numberings is the real one is not a
     * question this can answer, and keeping both is the strict reading — the
     * same answer {@see ShardedCoverage::layoutsWorthKeeping()} gives one
     * level up.
     */
    public function testWhereBothRanItBothLayoutsStay(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => ['named' => self::record([0 => true, 13 => true])]],
            [self::FILE => ['named' => self::record([0 => true, 16 => true])]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame(['named'], self::functionsIn($kept, 1));
    }

    /**
     * **Per function, not per file.** A shard keeps what it ran and loses what
     * it did not, in the same file — which is what makes this worth doing: a
     * plugin's listeners and its own methods are one file and two shards.
     */
    public function testTheRuleIsAppliedPerFunction(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => [
                'named' => self::record([0 => true, 13 => true]),
                'other' => self::record([0 => false, 13 => false]),
            ]],
            [self::FILE => [
                'named' => self::record([0 => false, 16 => false]),
                'other' => self::record([0 => true, 16 => true]),
            ]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame(['other'], self::functionsIn($kept, 1));
    }

    /**
     * **And what it says about one file it does not say about another.** Two
     * files can hold a function of the same name, and a shard that ran one of
     * them has said nothing about the other.
     */
    public function testTheSameNameInAnotherFileIsAnotherFunction(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => ['named' => self::record([0 => true, 13 => true])]],
            [self::OTHER => ['named' => self::record([0 => false, 16 => false])]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame(['named'], self::functionsIn($kept, 1, self::OTHER));
    }

    /**
     * A file whose record is not a list of functions is passed through, for
     * the reason every other guard here exists: the reports come from another
     * library, and its types promise nothing about their shape.
     */
    public function testAFileThatIsNoListOfFunctionsIsPassedThrough(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => 'not a list of functions'],
            [self::FILE => ['named' => self::record([0 => true])]],
        ]);

        $mine = $kept[0][self::FILE] ?? null;

        self::assertSame('not a list of functions', $mine);
    }

    /**
     * And a record that carries no branches at all has run nothing, so it
     * stands where nothing else ran that function and goes where something
     * did.
     */
    public function testARecordWithoutBranchesHasRunNothing(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => ['named' => 'not a function record']],
            [self::FILE => ['named' => self::record([0 => true])]],
        ]);

        self::assertSame([], self::functionsIn($kept, 0));
        self::assertSame(['named'], self::functionsIn($kept, 1));
    }

    /**
     * **Two shards that both ran one function report two numberings of it, and
     * they are the same function.** Measured on 08.11.2026 on
     * `Plugin\Scheduling::guardTheCollections()`, in the two shards that each
     * run a test file of that plugin:
     *
     *     shard 7   ids 0,13,14,20,25,26   lines 1100-1104 1104 1105 1106-1107 1104 1104-1113
     *     shard 13  ids 0,14,15,21,26,27   lines 1100-1104 1104 1105 1106-1107 1104 1104-1113
     *
     * **The line spans are identical, in the same order**, because it is the
     * same source compiled twice; only the opcode offsets the ids are differ.
     * Unioned by id that came out as eleven branches of which one was unhit —
     * the `throw` that only the shard running the `DELETE` cases takes.
     *
     * So the hits are folded into the first numbering **by position**, and the
     * other is dropped. {@see ShardedCoverage::recordsWorthKeeping()} cannot
     * answer this one: both shards ran the function, so both have something to
     * say about it.
     */
    public function testTwoNumberingsOfOneFunctionBecomeOne(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => self::shaped([0, 13, 20], [true, true, false])]],
            [self::FILE => ['named' => self::shaped([0, 14, 21], [true, false, true])]],
        ]);

        self::assertSame([true, true, true], self::hitsIn(self::recordIn($kept, 0, 'named')));
        self::assertSame([], self::functionsIn($kept, 1), 'the second numbering is gone');
    }

    /**
     * **A numbering nobody ran folds in as nothing**, which is what makes this
     * safe: it can only add hits, never take one away, so a branch no test
     * reaches stays unhit and goes on counting against the floor.
     */
    public function testANumberingNobodyRanAddsNothing(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => self::shaped([0, 13, 20], [true, true, false])]],
            [self::FILE => ['named' => self::shaped([0, 14, 21], [false, false, false])]],
        ]);

        self::assertSame([true, true, false], self::hitsIn(self::recordIn($kept, 0, 'named')));
    }

    /**
     * **Where the line spans differ, the records are left where they are.**
     * Then they are not two numberings of one shape, and folding by position
     * would be folding two different things together — which no measurement
     * supports.
     */
    public function testRecordsOfAnotherShapeAreLeftAlone(): void
    {
        $theirs = self::shaped([0, 14, 21], [true, false, true]);
        $theirs['branches'][21]['line_start'] = 500;

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => self::shaped([0, 13, 20], [true, true, false])]],
            [self::FILE => ['named' => $theirs]],
        ]);

        self::assertSame([true, true, false], self::hitsIn(self::recordIn($kept, 0, 'named')));
        self::assertSame(['named'], self::functionsIn($kept, 1), 'and the other shape stays');
    }

    /**
     * And a function only one shard has at all is left exactly as it was.
     */
    public function testAFunctionOnlyOneShardHasIsLeftAlone(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => self::shaped([0, 13], [true, false])]],
            [self::OTHER => ['other' => self::shaped([0, 13], [true, true])]],
        ]);

        self::assertSame([true, false], self::hitsIn(self::recordIn($kept, 0, 'named')));
        self::assertSame([true, true], self::hitsIn(self::recordIn($kept, 1, 'other', self::OTHER)));
    }

    /**
     * **What is no record is passed through**, for the reason every other
     * guard here exists: these reports come from another library, and its types
     * promise nothing about their shape.
     */
    public function testWhatIsNoRecordIsPassedThroughByTheNumbering(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => 'not a list of functions'],
            [self::FILE => ['named' => 'not a record']],
            [self::FILE => ['named' => self::shaped([0], [true])]],
        ]);

        $files = $kept[0] ?? null;

        self::assertIsArray($files);
        self::assertSame('not a list of functions', $files[self::FILE] ?? null);
        self::assertSame(['named'], self::functionsIn($kept, 1));
        self::assertSame([true], self::hitsIn(self::recordIn($kept, 2, 'named')));
    }

    /**
     * **A method reached two ways is recorded twice**, and the second record
     * carries no class name. Measured on 15.10.2026 on
     * `Plugin\CalDav::refuseNesting`, which an event reaches through
     * `$this->refuseNesting(...)` and a test reaches as a method:
     *
     *     DavServices\Plugin\CalDav->refuseNesting   0* 11* 13  21  23
     *     refuseNesting                              0* 11  13* 21* 23*
     *
     * The branch ids are **the same**, because it is the same compiled
     * function; only the hits differ, and between them they cover all five.
     * Unioned, the function is fully covered — which is the truth about the
     * source. Left as two, a floor of 100 % would demand that every case of
     * every listener be written twice, once through the event and once as a
     * direct call.
     */
    public function testAFunctionRecordedTwiceIsOneFunction(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction([
            'DavServices\Plugin\CalDav->refuseNesting' => self::record([0 => true, 11 => true, 13 => false]),
            'refuseNesting' => self::record([0 => true, 11 => false, 13 => true]),
        ]);

        self::assertSame(['DavServices\Plugin\CalDav->refuseNesting'], array_keys($folded));
        self::assertSame([true, true, true], self::hitsIn($folded['DavServices\Plugin\CalDav->refuseNesting'] ?? []));
    }

    /**
     * **Same ids is not enough, and this is the case that says why.** Two
     * trivial methods in one file can both compile to one branch at id 0, and
     * folding those together would union the hits of two different functions —
     * hiding a gap rather than measuring one. The line span is what tells them
     * apart, so it is part of the question.
     */
    public function testTwoFunctionsThatMerelyLookAlikeAreLeftAlone(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction([
            'first' => self::record([0 => true], 10),
            'second' => self::record([0 => false], 20),
        ]);

        self::assertCount(2, $folded);
        self::assertSame([false], self::hitsIn($folded['second'] ?? []));
    }

    /**
     * Where neither name is the qualified one, the first stands — there is
     * nothing to choose between them, and keeping the first keeps the order
     * the report was written in.
     */
    public function testWhereNeitherNameIsQualifiedTheFirstStands(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction([
            'closure' => self::record([0 => true]),
            'closure again' => self::record([0 => false]),
        ]);

        self::assertSame(['closure'], array_keys($folded));
    }

    /**
     * One record is one record: nothing to fold, and nothing changed.
     */
    public function testASingleRecordIsLeftAsItIs(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction(['only' => self::record([0 => false])]);

        self::assertSame(['only'], array_keys($folded));
        self::assertSame([false], self::hitsIn($folded['only'] ?? []));
    }

    /**
     * A record that is no function record — anything but the two keys
     * php-code-coverage writes — is passed through rather than read: this
     * walks data from another library, and what it cannot recognise it leaves
     * alone.
     */
    public function testSomethingThatIsNoFunctionRecordIsPassedThrough(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction(['odd' => 'not a record', 'other' => ['branches' => 'odd']]);

        self::assertSame(['odd', 'other'], array_keys($folded));
    }

    /**
     * The paths that go with a function travel with it, so that the merge
     * hands on a whole record rather than half of one.
     */
    public function testThePathsTravelWithTheBranches(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction([
            'Thing->doIt' => ['branches' => self::branches([0 => true]), 'paths' => [['hit' => ['a test']]]],
            'doIt' => ['branches' => self::branches([0 => false]), 'paths' => [['hit' => []]]],
        ]);
        $kept = $folded['Thing->doIt'] ?? [];

        self::assertIsArray($kept);
        self::assertSame([['hit' => ['a test']]], $kept['paths'] ?? null);
    }

    /**
     * **A function that ran was entered at the top.** Control enters a
     * function at its first opcode, which is the branch at id 0, so a record
     * whose later branches were hit and whose entry was not is describing
     * something that cannot happen — and it is the entry that is wrong.
     *
     * ## The measurement this is about
     *
     * Measured on 20.10.2026 on `VObject\Recur\ObjectSet::instances()`, a
     * generator, in the shard that ran its tests:
     *
     *     branch 0  ops 0-6    lines 183-187  hit: []           out_hit: [0, 0]
     *     branch 7  ops 7-12   lines 193-195  hit: [1 test]     out_hit: [0]
     *     branch 13 ops 13-21  lines 198-201  hit: [13 tests]   out_hit: [1]
     *
     * Branch 7 is the body of the `if` that branch 0 evaluates: there is no
     * way into it but through branch 0. The same process reported the entry
     * hit when the file's own test ran alone, and unhit with two unrelated
     * test files in the process beside it — so what the entry says depends on
     * the company it keeps, which is a property of the collector rather than
     * of the suite.
     *
     * ## Why this cannot hide a gap
     *
     * An entry branch is unreachable only where the function is never called,
     * and then no branch of it is hit — so nothing is claimed, and an untested
     * function keeps counting against the floor.
     */
    public function testAFunctionWhoseBodyRanWasEnteredAtTheTop(): void
    {
        $repaired = ShardedCoverage::withTheEntryOfEveryFunctionThatRan([
            'DavServices\VObject\Recur\ObjectSet->instances' => self::record([0 => false, 7 => true, 13 => true]),
        ]);

        self::assertSame(
            [true, true, true],
            self::hitsIn($repaired['DavServices\VObject\Recur\ObjectSet->instances'] ?? []),
        );
    }

    /**
     * **And a function that never ran is left alone**, which is the half that
     * keeps the floor honest: nothing was entered, so nothing was entered at
     * the top either.
     */
    public function testAFunctionThatNeverRanKeepsItsUnhitEntry(): void
    {
        $repaired = ShardedCoverage::withTheEntryOfEveryFunctionThatRan([
            'Thing->neverCalled' => self::record([0 => false, 7 => false]),
        ]);

        self::assertSame([false, false], self::hitsIn($repaired['Thing->neverCalled'] ?? []));
    }

    /**
     * An entry already hit is left as it is, hits and all: there is nothing to
     * repair, and rewriting the list would lose which tests entered it.
     */
    public function testAnEntryAlreadyHitIsLeftAsItWas(): void
    {
        $repaired = ShardedCoverage::withTheEntryOfEveryFunctionThatRan([
            'Thing->doIt' => ['branches' => [
                0 => ['hit' => ['the one test'], 'line_start' => 90, 'line_end' => 90],
                7 => ['hit' => ['another test'], 'line_start' => 91, 'line_end' => 91],
            ]],
        ]);
        self::assertSame(['the one test'], self::entryHitsIn($repaired['Thing->doIt'] ?? null));
    }

    /**
     * The tests named are the ones that ran the function, because they are the
     * ones that entered it: a report that claimed a hit by nobody would say a
     * branch was reached and leave no way to ask which case reached it.
     */
    public function testTheEntryNamesTheTestsThatRanTheFunction(): void
    {
        $repaired = ShardedCoverage::withTheEntryOfEveryFunctionThatRan([
            'Thing->doIt' => ['branches' => [
                0 => ['hit' => [], 'line_start' => 90, 'line_end' => 90],
                7 => ['hit' => ['one case', 'another case'], 'line_start' => 91, 'line_end' => 91],
                9 => ['hit' => ['another case'], 'line_start' => 92, 'line_end' => 92],
            ]],
        ]);
        self::assertSame(['one case', 'another case'], self::entryHitsIn($repaired['Thing->doIt'] ?? null));
    }

    /**
     * A record with no branch at id 0 is no function record this knows, and a
     * record that is no record at all is passed through — the same care the
     * folding above takes with data from another library.
     */
    public function testWhatItCannotRecogniseIsPassedThrough(): void
    {
        $repaired = ShardedCoverage::withTheEntryOfEveryFunctionThatRan([
            'odd' => 'not a record',
            'no branches' => ['branches' => 'odd'],
            'no entry' => ['branches' => [7 => ['hit' => ['a test'], 'line_start' => 90, 'line_end' => 90]]],
            'odd entry' => ['branches' => [0 => 'not a branch', 7 => ['hit' => ['a test']]]],
        ]);

        self::assertSame(['odd', 'no branches', 'no entry', 'odd entry'], array_keys($repaired));
        self::assertSame('not a record', $repaired['odd'] ?? null);
    }

    /**
     * The tests the entry branch of a record names.
     *
     * Read a step at a time, because these are records from another library:
     * what the shape is said to be is checked rather than assumed.
     *
     * @return list<string>
     */
    private static function entryHitsIn(mixed $record): array
    {
        self::assertIsArray($record);

        $branches = $record['branches'] ?? null;

        self::assertIsArray($branches);

        $entry = $branches[0] ?? null;

        self::assertIsArray($entry);

        $hit = $entry['hit'] ?? null;

        self::assertIsArray($hit);

        $tests = [];

        foreach ($hit as $test) {
            self::assertIsString($test);

            $tests[] = $test;
        }

        return $tests;
    }

    /**
     * One shard's record for one function, read through the layers the way the
     * static analysis this project runs insists on.
     *
     * @param list<array<array-key, mixed>> $kept
     */
    private static function recordIn(array $kept, int $shard, string $name, string $file = self::FILE): mixed
    {
        $files = $kept[$shard] ?? null;

        self::assertIsArray($files);

        $functions = $files[$file] ?? null;

        self::assertIsArray($functions);

        return $functions[$name] ?? null;
    }

    /**
     * One function record whose branches carry those ids, with one line span
     * per **position** rather than per id — which is what two numberings of
     * one compiled function look like.
     *
     * @param list<int> $ids The opcode offsets the branches came out at
     * @param list<bool> $hit Whether each of them was hit, in that order
     *
     * @return array{branches: array<int, array{hit: list<string>, line_start: int, line_end: int}>, paths: list<array{hit: list<string>}>}
     */
    private static function shaped(array $ids, array $hit): array
    {
        $branches = [];

        foreach ($ids as $at => $id) {
            $branches[$id] = [
                'hit' => ($hit[$at] ?? false) ? ['a test'] : [],
                'line_start' => 90 + $at,
                'line_end' => 90 + $at,
            ];
        }

        return ['branches' => $branches, 'paths' => []];
    }

    /**
     * One function record, with a hit or no hit per branch id.
     *
     * @param array<int, bool> $hits
     *
     * @return array{branches: array<int, array{hit: list<string>, line_start: int, line_end: int}>, paths: list<array{hit: list<string>}>}
     */
    private static function record(array $hits, int $from = 90): array
    {
        return ['branches' => self::branches($hits, $from), 'paths' => []];
    }

    /**
     * @param array<int, bool> $hits
     *
     * @return array<int, array{hit: list<string>, line_start: int, line_end: int}>
     */
    private static function branches(array $hits, int $from = 90): array
    {
        $branches = [];

        foreach ($hits as $id => $hit) {
            $branches[$id] = ['hit' => $hit ? ['a test'] : [], 'line_start' => $from + $id, 'line_end' => $from + $id];
        }

        return $branches;
    }

    /**
     *
     * @return list<bool>
     */
    private static function hitsIn(mixed $record): array
    {
        self::assertIsArray($record);
        $branches = $record['branches'] ?? null;
        self::assertIsArray($branches);

        $hits = [];

        foreach ($branches as $branch) {
            self::assertIsArray($branch);

            $hit = $branch['hit'] ?? null;

            self::assertIsArray($hit);

            $hits[] = $hit !== [];
        }

        return $hits;
    }

    /**
     * The files one shard kept a layout for.
     *
     * Indexed through here rather than in each case, because the result is a
     * list, and the static analysis this project runs is right that a list has
     * no promised length.
     *
     * @param list<array<array-key, mixed>> $kept
     *
     * @return list<array-key>
     */
    private static function filesIn(array $kept, int $shard): array
    {
        $files = $kept[$shard] ?? null;

        self::assertIsArray($files);

        return array_keys($files);
    }

    /**
     * The functions one shard kept a layout for, in one file.
     *
     * @param list<array<array-key, mixed>> $kept
     *
     * @return list<array-key>
     */
    private static function functionsIn(array $kept, int $shard, string $file = self::FILE): array
    {
        $files = $kept[$shard] ?? null;

        self::assertIsArray($files);

        $functions = $files[$file] ?? null;

        self::assertIsArray($functions);

        return array_keys($functions);
    }

    /**
     * **The qualified name wins whichever of the two arrived first.** The
     * order the shards are read in is nobody's decision, so a report must not
     * depend on it: the name that says which class the function belongs to is
     * the one a person can look up.
     */
    public function testTheQualifiedNameWinsEvenWhenItArrivesSecond(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction([
            'refuseNesting' => self::record([0 => true, 11 => false]),
            'DavServices\Plugin\CalDav->refuseNesting' => self::record([0 => false, 11 => true]),
        ]);

        self::assertSame(['DavServices\Plugin\CalDav->refuseNesting'], array_keys($folded));
        self::assertSame(
            [true, true],
            self::hitsIn($folded['DavServices\Plugin\CalDav->refuseNesting'] ?? []),
        );
    }

    /**
     * **A function no shard could shape is left exactly as it came.** Nothing
     * is known about where it belongs, so there is nothing to fold it into —
     * and a report that dropped it would lose a record this library never
     * understood rather than one it decided about.
     */
    public function testAFunctionNoShardCouldShapeIsLeftAlone(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => 'not a record']],
        ]);

        self::assertSame('not a record', self::recordIn($kept, 0, 'named'));
    }

    /**
     * **A branch that is no record leaves the function unshaped**, which is
     * what keeps the shape a statement about the whole function: half a shape
     * would match another half and fold two functions that were never one.
     */
    public function testABranchThatIsNoRecordLeavesTheFunctionUnshaped(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => ['branches' => ['not a branch'], 'paths' => []]]],
            [self::FILE => ['named' => self::shaped([0], [true])]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame([true], self::hitsIn(self::recordIn($kept, 1, 'named')));
    }

    /**
     * **A line span that is no number is read as unknown**, and `x` is that
     * answer written down.
     *
     * Two records whose spans are unknown in the same places are still the
     * same shape, so they fold as any other pair would — the shape says what
     * is known about them, and `x` is part of it. What this must not do is
     * guess a number nobody wrote, because a guess that happened to match
     * would fold two functions that were never one.
     */
    public function testALineSpanThatIsNoNumberIsReadAsUnknown(): void
    {
        $odd = ['branches' => [0 => ['hit' => ['a test'], 'line_start' => 'ninety']], 'paths' => []];
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => $odd]],
            [self::FILE => ['named' => $odd]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame([], self::functionsIn($kept, 1));
    }

    /**
     * **Paths that do not line up are left as they are.** The branches say the
     * two records are one compiled function; the paths are folded by position
     * on the strength of that, so a different number of them means the
     * assumption does not hold and the hits are not moved.
     */
    public function testPathsThatDoNotLineUpAreLeftAlone(): void
    {
        $first = self::shaped([0], [true]);
        $second = self::shaped([0], [false]);
        $second['paths'] = [['hit' => ['a test']]];

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => $first]],
            [self::FILE => ['named' => $second]],
        ]);
        $record = self::recordIn($kept, 0, 'named');

        self::assertIsArray($record);
        self::assertSame([], $record['paths'] ?? null);
    }

    /**
     * **And a path that is no record is stepped over**, one position at a
     * time, so the rest of them are still folded.
     */
    public function testAPathThatIsNoRecordIsSteppedOver(): void
    {
        $first = self::shaped([0], [false]);
        $second = self::shaped([0], [true]);
        $first['paths'] = ['not a path'];
        $second['paths'] = ['not a path either'];

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => $first]],
            [self::FILE => ['named' => $second]],
        ]);

        self::assertSame([true], self::hitsIn(self::recordIn($kept, 0, 'named')));
    }

    /**
     * **Hits that are no list are replaced by the ones that are.** A record
     * that says it was entered by something unreadable says nothing; the other
     * record's tests are the whole of what is known, and keeping the
     * unreadable half would lose them.
     */
    public function testHitsThatAreNoListGiveWayToTheOnesThatAre(): void
    {
        $first = self::shaped([0], [false]);
        $second = self::shaped([0], [false]);
        $first['paths'] = [['hit' => 'not a list of tests']];
        $second['paths'] = [['hit' => ['a test']]];

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => $first]],
            [self::FILE => ['named' => $second]],
        ]);
        $record = self::recordIn($kept, 0, 'named');

        self::assertIsArray($record);

        $paths = $record['paths'] ?? null;

        self::assertIsArray($paths);
        self::assertSame(['a test'], self::hitOf($paths, 0));
    }

    /**
     * **A branch id that is no number is read as unknown**, and `x` stands in
     * for it in the signature — the same answer the line spans get, for the
     * same reason: what php-code-coverage wrote is read, and what cannot be
     * read is said to be unknown rather than guessed at.
     */
    public function testABranchIdThatIsNoNumberIsReadAsUnknown(): void
    {
        $branch = ['hit' => ['a test'], 'line_start' => 90, 'line_end' => 90];
        $folded = ShardedCoverage::oneRecordPerFunction([
            'named' => ['branches' => ['zero' => $branch], 'paths' => []],
            'DavServices\Thing->named' => ['branches' => ['zero' => $branch], 'paths' => []],
        ]);

        self::assertSame(['DavServices\Thing->named'], array_keys($folded));
    }

    /**
     * **And the same where the record kept is the one with the unreadable
     * hits**, which is the other way round from the folding by position: here
     * the two records are one function under two names, and the hits of the
     * one that can be read are the ones there are.
     */
    public function testTheKeptRecordTakesTheHitsItCouldNotRead(): void
    {
        $branch = ['line_start' => 90, 'line_end' => 90];
        $folded = ShardedCoverage::oneRecordPerFunction([
            'named' => ['branches' => [0 => $branch + ['hit' => 'not a list']], 'paths' => []],
            'DavServices\Thing->named' => ['branches' => [0 => $branch + ['hit' => ['a test']]], 'paths' => []],
        ]);
        $record = $folded['DavServices\Thing->named'] ?? null;

        self::assertIsArray($record);

        $branches = $record['branches'] ?? null;

        self::assertIsArray($branches);
        self::assertSame(['a test'], self::hitOf($branches, 0));
    }

    /**
     * **A branch whose hits are no list names no test**, and the others still
     * do: the entry is repaired from whoever entered any branch, so one
     * unreadable branch must not take the repair down with it.
     */
    public function testABranchWhoseHitsAreNoListNamesNoTest(): void
    {
        $functions = ShardedCoverage::withTheEntryOfEveryFunctionThatRan([
            'named' => ['branches' => [
                0 => ['hit' => [], 'line_start' => 90, 'line_end' => 90],
                1 => ['hit' => 'not a list of tests'],
                2 => ['hit' => ['a test'], 'line_start' => 92, 'line_end' => 92],
            ]],
        ]);
        $record = $functions['named'] ?? null;

        self::assertIsArray($record);

        $branches = $record['branches'] ?? null;

        self::assertIsArray($branches);
        self::assertSame(['a test'], self::hitOf($branches, 0));
    }

    /**
     * **A signature needs every branch to be a record**, for the same reason a
     * shape does: what cannot be read whole is not compared at all, and the
     * record is passed through rather than folded with something it may not
     * be.
     */
    public function testASignatureNeedsEveryBranchToBeARecord(): void
    {
        $odd = ['branches' => ['not a branch'], 'paths' => []];
        $folded = ShardedCoverage::oneRecordPerFunction([
            'named' => $odd,
            'DavServices\Thing->named' => $odd,
        ]);

        self::assertSame(['named', 'DavServices\Thing->named'], array_keys($folded));
    }

    /**
     * **The order the shards arrive in is no part of the rule.** Which shard
     * of twenty runs a file's tests is nobody's decision, so the one that
     * tested it keeps its layout whether it was read first or last — and what
     * an earlier shard measured is still known when a later one is asked.
     */
    public function testTheOrderTheShardsArriveInIsNoPartOfTheRule(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            self::shard(measured: true, ids: [0, 4, 9]),
            self::shard(measured: false, ids: [0, 4, 8]),
        ]);

        self::assertSame([self::FILE], self::filesIn($kept, 0), 'the shard that tested it');
        self::assertSame([], self::filesIn($kept, 1), 'the shard that only loaded it');
    }

    /**
     * **A line record that is no list stops nothing after it.** One file the
     * reports cannot be read for says nothing about the next file in the same
     * shard, and a shard that gave up at the first of them would lose every
     * layout it had earned.
     */
    public function testALineRecordThatIsNoListStopsNothingAfterIt(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            [
                'lines' => [self::FILE => 'not a list of lines', self::OTHER => [20 => ['a test']]],
                'functions' => [self::OTHER => ['prepare' => []]],
            ],
            [
                'lines' => [self::OTHER => [20 => ['a test']]],
                'functions' => [self::OTHER => ['prepare' => []]],
            ],
        ]);

        self::assertSame([self::OTHER], self::filesIn($kept, 0));
    }

    /**
     * **A shard that measured two files has measured both of them.** The
     * answer is one file at a time and every file is in it, which is what
     * makes the rule a statement about a shard rather than about the first
     * file it happened to run.
     */
    public function testTwoFilesMeasuredInOneShardBothKeepTheirLayout(): void
    {
        $kept = ShardedCoverage::layoutsWorthKeeping([
            [
                'lines' => [self::FILE => [90 => ['a test']], self::OTHER => [20 => ['a test']]],
                'functions' => [self::FILE => ['named' => []], self::OTHER => ['prepare' => []]],
            ],
            [
                'lines' => [self::OTHER => [20 => ['a test']]],
                'functions' => [self::OTHER => ['prepare' => []]],
            ],
        ]);

        self::assertSame([self::FILE, self::OTHER], self::filesIn($kept, 0));
    }

    /**
     * **A file that is no list of functions stops nothing after it either**,
     * in both passes: what ran anywhere is still collected from the files
     * behind it, and the layout still keeps them.
     */
    public function testAFileThatIsNoListOfFunctionsStopsNothingAfterIt(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::OTHER => 'not a list of functions', self::FILE => ['named' => self::record([0 => true])]],
            [self::FILE => ['named' => self::record([0 => false])]],
        ]);

        self::assertSame([self::OTHER, self::FILE], self::filesIn($kept, 0));
        self::assertSame([], self::functionsIn($kept, 1), 'the shard that never ran it');
    }

    /**
     * A record whose branches are no list has run nothing — the second half
     * of the same care the record itself gets, and a different question: a
     * thing that is no array carries no branches at all, where this one
     * carries something that cannot be read.
     */
    public function testARecordWhoseBranchesAreNoListHasRunNothing(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => ['named' => ['branches' => 'not a list of branches']]],
            [self::FILE => ['named' => self::record([0 => true])]],
        ]);

        self::assertSame([], self::functionsIn($kept, 0));
        self::assertSame(['named'], self::functionsIn($kept, 1));
    }

    /**
     * **And a branch whose hits are no list has entered nothing.** A record
     * that says it was reached by something unreadable has said nothing, so
     * the shard that really ran the function is still the one with something
     * to say about it.
     */
    public function testABranchWhoseHitsAreNoListHasRunNothing(): void
    {
        $kept = ShardedCoverage::recordsWorthKeeping([
            [self::FILE => ['named' => ['branches' => [0 => ['hit' => 'not a list of tests']]]]],
            [self::FILE => ['named' => self::record([0 => true])]],
        ]);

        self::assertSame([], self::functionsIn($kept, 0));
        self::assertSame(['named'], self::functionsIn($kept, 1));
    }

    /**
     * **A file that is no list of functions stops no fold after it.** Both
     * passes of the numbering walk every file of a shard: the one that finds
     * where each function belongs, and the one that moves the hits there.
     */
    public function testAFileThatIsNoListOfFunctionsStopsNoFoldAfterIt(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::OTHER => 'not a list of functions', self::FILE => ['named' => self::shaped([0, 13], [true, false])]],
            [self::OTHER => 'not a list of functions', self::FILE => ['named' => self::shaped([0, 14], [false, true])]],
        ]);

        self::assertSame([true, true], self::hitsIn(self::recordIn($kept, 0, 'named')));
        self::assertSame([], self::functionsIn($kept, 1), 'the second numbering is gone');
    }

    /**
     * **A function already at home stops no fold after it.** One shard holds
     * the first numbering of one function and a second numbering of the next,
     * and the two answers are given one function at a time.
     */
    public function testTheFunctionAtHomeStopsNoFoldAfterIt(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['second' => self::shaped([0, 13], [true, false])]],
            [self::FILE => [
                'first' => self::shaped([0, 20], [true, false]),
                'second' => self::shaped([0, 14], [false, true]),
            ]],
        ]);

        self::assertSame([true, true], self::hitsIn(self::recordIn($kept, 0, 'second')));
        self::assertSame(['first'], self::functionsIn($kept, 1));
    }

    /**
     * **And a shape of its own stops no fold after it.** A function the
     * numbering must leave alone is one answer about one function, not a
     * reason to stop asking about the rest of the file.
     */
    public function testAShapeOfItsOwnStopsNoFoldAfterIt(): void
    {
        $theirs = self::shaped([0, 14], [true, false]);
        $theirs['branches'][14]['line_start'] = 500;

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => [
                'first' => self::shaped([0, 13], [true, false]),
                'second' => self::shaped([0, 13], [true, false]),
            ]],
            [self::FILE => [
                'first' => $theirs,
                'second' => self::shaped([0, 14], [false, true]),
            ]],
        ]);

        self::assertSame([true, true], self::hitsIn(self::recordIn($kept, 0, 'second')));
        self::assertSame(['first'], self::functionsIn($kept, 1));
    }

    /**
     * **And what is no record stops no fold after it.** A record the
     * numbering cannot read is one answer about one function; the function
     * behind it in the same file is still asked.
     */
    public function testWhatIsNoRecordStopsNoFoldAfterIt(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => [
                'first' => self::shaped([0, 13], [true, false]),
                'second' => self::shaped([0, 13], [true, false]),
            ]],
            [self::FILE => [
                'first' => 'not a record',
                'second' => self::shaped([0, 14], [false, true]),
            ]],
        ]);

        self::assertSame([true, true], self::hitsIn(self::recordIn($kept, 0, 'second')));
        self::assertSame(['first'], self::functionsIn($kept, 1));
    }

    /**
     * **Two spans that would run together are still two shapes.** A function
     * spanning lines 1 to 234 and one spanning 12 to 34 write the same digits
     * in the same order, and what tells them apart is the mark between them —
     * so folding them would fold two functions that were never one.
     */
    public function testTwoSpansThatWouldRunTogetherAreTwoShapes(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => ['branches' => [0 => ['hit' => ['a test'], 'line_start' => 1, 'line_end' => 234]]]]],
            [self::FILE => ['named' => ['branches' => [0 => ['hit' => [], 'line_start' => 12, 'line_end' => 34]]]]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 1), 'and the second shape stays');
    }

    /**
     * **Where a span ends is part of the shape**, as much as where it begins:
     * two functions that start on one line and end on different ones are two
     * compiled functions, whatever the ids say.
     */
    public function testWhereASpanEndsIsPartOfTheShape(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => ['branches' => [0 => ['hit' => ['a test'], 'line_start' => 90, 'line_end' => 96]]]]],
            [self::FILE => ['named' => ['branches' => [0 => ['hit' => [], 'line_start' => 90, 'line_end' => 101]]]]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 1), 'and the second shape stays');
    }

    /**
     * A record whose branches are no list has no shape, which is the second
     * half of being no record of branches at all — and the shard that could
     * be read is still the one the hits go to.
     */
    public function testARecordWhoseBranchesAreNoListIsLeftUnshaped(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => ['branches' => 'not a list of branches']]],
            [self::FILE => ['named' => self::shaped([0], [true])]],
        ]);

        self::assertSame(['named'], self::functionsIn($kept, 0));
        self::assertSame([true], self::hitsIn(self::recordIn($kept, 1, 'named')));
    }

    /**
     * **Three numberings of one function become one, and none of the three is
     * lost on the way.** Twenty shards can compile one function more than two
     * ways — measured on 14.10.2026, `Collations::named()` came out in three
     * layouts across nine — so each arrival folds into what the ones before
     * it already left, not into the numbering as it first arrived.
     */
    public function testThreeNumberingsOfOneFunctionBecomeOne(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => self::shaped([0, 13, 20], [true, false, false])]],
            [self::FILE => ['named' => self::shaped([0, 14, 21], [false, true, false])]],
            [self::FILE => ['named' => self::shaped([0, 15, 22], [false, false, true])]],
        ]);

        self::assertSame([true, true, true], self::hitsIn(self::recordIn($kept, 0, 'named')));
        self::assertSame([], self::functionsIn($kept, 1));
        self::assertSame([], self::functionsIn($kept, 2));
    }

    /**
     * **A part only one of the two records has is left as it is.** The
     * branches say the two are one compiled function; the paths are folded on
     * the strength of that, and where one of them says nothing about the
     * paths at all there is nothing to fold either way.
     */
    public function testAPartOnlyOneRecordHasIsLeftAlone(): void
    {
        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => [
                'noPaths' => ['branches' => self::branches([0 => false])],
                'withPaths' => ['branches' => self::branches([0 => false]), 'paths' => [['hit' => ['a test']]]],
            ]],
            [self::FILE => [
                'noPaths' => ['branches' => self::branches([0 => true]), 'paths' => [['hit' => ['a test']]]],
                'withPaths' => ['branches' => self::branches([0 => true])],
            ]],
        ]);
        $folded = self::recordIn($kept, 0, 'noPaths');
        $theirs = self::recordIn($kept, 0, 'withPaths');

        self::assertIsArray($folded);
        self::assertSame(
            ['branches' => [0 => ['hit' => ['a test'], 'line_start' => 90, 'line_end' => 90]], 'paths' => null],
            $folded,
            'nothing to fold into',
        );
        self::assertIsArray($theirs);
        self::assertSame([['hit' => ['a test']]], $theirs['paths'] ?? null, 'nothing to fold in');
    }

    /**
     * **A path of the kept record that is no record is stepped over**, one
     * position at a time and from either side: the record that is folded into
     * is read as carefully as the one that arrives, and the positions behind
     * it are still folded.
     */
    public function testAPathOfTheKeptRecordThatIsNoRecordIsSteppedOver(): void
    {
        $first = self::shaped([0, 13], [false, false]);
        $second = self::shaped([0, 14], [false, false]);
        $first['paths'] = [null, ['hit' => []]];
        $second['paths'] = [['hit' => ['a test']], ['hit' => ['another test']]];

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => $first]],
            [self::FILE => ['named' => $second]],
        ]);
        $record = self::recordIn($kept, 0, 'named');

        self::assertIsArray($record);
        self::assertSame([null, ['hit' => ['another test']]], $record['paths'] ?? null);
    }

    /**
     * **A path the other side says nothing about is left as it stands.** A
     * record that names no test at a position has nothing to add there, and
     * writing an empty list over it would claim the other side had been asked
     * and had answered.
     */
    public function testAPathTheOtherSideSaysNothingAboutIsLeftAlone(): void
    {
        $first = self::shaped([0], [false]);
        $second = self::shaped([0], [true]);
        $first['paths'] = [['path' => [0]]];
        $second['paths'] = [['path' => [0], 'hit' => []]];

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => $first]],
            [self::FILE => ['named' => $second]],
        ]);
        $record = self::recordIn($kept, 0, 'named');

        self::assertIsArray($record);
        self::assertSame([['path' => [0]]], $record['paths'] ?? null);
    }

    /**
     * **Every test of both paths is named, and all of them.** The two records
     * are one compiled function, so the tests that took a path are the ones
     * either of them saw take it — not the first of them, and not one side's
     * list instead of the other's.
     */
    public function testEveryTestOfBothPathsIsNamed(): void
    {
        $first = self::shaped([0], [false]);
        $second = self::shaped([0], [false]);
        $first['paths'] = [['hit' => ['a test']]];
        $second['paths'] = [['hit' => ['another test', 'a third test']]];

        $kept = ShardedCoverage::oneNumberingPerFunction([
            [self::FILE => ['named' => $first]],
            [self::FILE => ['named' => $second]],
        ]);
        $record = self::recordIn($kept, 0, 'named');

        self::assertIsArray($record);

        $paths = $record['paths'] ?? null;

        self::assertIsArray($paths);
        self::assertSame(['a test', 'another test', 'a third test'], self::hitOf($paths, 0));
    }

    /**
     * **Every function is asked, whatever the one before it said.** A record
     * that is no record, one whose branches are no list, an entry already hit
     * and a function that ran nothing are four answers about four functions —
     * and none of them is a reason to stop repairing the rest of the file.
     */
    public function testEveryFunctionIsAskedWhateverTheOneBeforeItSaid(): void
    {
        $repaired = ShardedCoverage::withTheEntryOfEveryFunctionThatRan([
            'no record' => 'not a record',
            'no branches' => ['branches' => 'not a list of branches'],
            'entry already hit' => self::record([0 => true, 7 => true]),
            'ran nothing' => self::record([0 => false, 7 => false]),
            'Thing->doIt' => self::record([0 => false, 7 => true]),
        ]);

        self::assertSame([true, true], self::hitsIn($repaired['Thing->doIt'] ?? []));
    }

    /**
     * **A branch the other side says nothing about is left as it stands**, and
     * the branches behind it are still folded. A record that names no test at
     * a branch has nothing to add there, and writing an empty list over it
     * would say the branch had been reached by nobody rather than that nobody
     * had been asked.
     */
    public function testABranchTheOtherSideSaysNothingAboutIsLeftAlone(): void
    {
        $folded = ShardedCoverage::oneRecordPerFunction([
            'doIt' => ['branches' => [
                0 => ['line_start' => 90, 'line_end' => 90],
                7 => ['hit' => [], 'line_start' => 91, 'line_end' => 91],
            ]],
            'Thing->doIt' => ['branches' => [
                0 => ['hit' => [], 'line_start' => 90, 'line_end' => 90],
                7 => ['hit' => ['a test'], 'line_start' => 91, 'line_end' => 91],
            ]],
        ]);
        $record = $folded['Thing->doIt'] ?? null;

        self::assertIsArray($record);
        self::assertSame(
            [
                0 => ['line_start' => 90, 'line_end' => 90],
                7 => ['hit' => ['a test'], 'line_start' => 91, 'line_end' => 91],
            ],
            $record['branches'] ?? null,
        );
    }

    /**
     * **Every test of both records is named, and all of them.** The two
     * records are one function under two names, so the tests that reached a
     * branch are the ones either of them saw reach it.
     */
    public function testEveryTestOfBothRecordsIsNamed(): void
    {
        $branch = ['line_start' => 90, 'line_end' => 90];
        $folded = ShardedCoverage::oneRecordPerFunction([
            'doIt' => ['branches' => [0 => $branch + ['hit' => ['a test']]]],
            'Thing->doIt' => ['branches' => [0 => $branch + ['hit' => ['another test', 'a third test']]]],
        ]);
        $record = $folded['Thing->doIt'] ?? null;

        self::assertIsArray($record);

        $branches = $record['branches'] ?? null;

        self::assertIsArray($branches);
        self::assertSame(['a test', 'another test', 'a third test'], self::hitOf($branches, 0));
    }

    /**
     * **What kind of thing a branch id is belongs to the signature.** An id
     * of 0 and an id nobody could read are different answers about the same
     * position, and `x` is the second of them written down — so a record
     * numbered from zero is not the same function as one whose ids could not
     * be read, however alike their line spans are.
     */
    public function testABranchIdOfAnotherKindIsAnotherSignature(): void
    {
        $branch = ['hit' => ['a test'], 'line_start' => 90, 'line_end' => 90];
        $folded = ShardedCoverage::oneRecordPerFunction([
            'named' => ['branches' => [0 => $branch], 'paths' => []],
            'DavServices\Thing->named' => ['branches' => ['x' => $branch], 'paths' => []],
        ]);

        self::assertSame(['named', 'DavServices\Thing->named'], array_keys($folded));
    }

    /**
     * **Every rule above, in the one order that works** — and the first of
     * them is that a report which measured nothing in a file says nothing
     * about its branches.
     *
     * **There are two merges now.** A shard runs each of its test files in a
     * process of its own, so a shard report is itself a fold of a dozen
     * numberings, and the shard reports are then folded together. Spelled out
     * in two scripts, a rule could be applied at one level and skipped at the
     * other, which is how the numbering of a process that merely *loaded* a
     * class would reach the report after all.
     */
    public function testTheWholeLeavesOutAReportThatMeasuredNothing(): void
    {
        $kept = ShardedCoverage::whatEachReportMaySay([
            self::shard(true, [0, 4, 6]),
            self::shard(false, [0, 4, 8]),
        ]);

        self::assertSame([self::FILE], self::filesIn($kept, 0));
        self::assertSame([], self::filesIn($kept, 1));
    }

    /**
     * **And the entry of every function that ran is marked**, which has to
     * happen before {@see ShardedCoverage::recordsWorthKeeping()} asks whether
     * a record ran at all.
     */
    public function testTheWholeMarksTheEntryOfAFunctionThatRan(): void
    {
        $kept = ShardedCoverage::whatEachReportMaySay([[
            'lines' => [self::FILE => [90 => ['a test']]],
            'functions' => [self::FILE => ['named' => self::record([0 => false, 1 => true])]],
        ]]);

        self::assertSame(['a test'], self::entryHitsIn(self::recordIn($kept, 0, 'named')));
    }

    /**
     * **And two numberings of one shape are lined up**, the hits of the second
     * folding into the first by position.
     */
    public function testTheWholeLinesUpTwoNumberingsOfOneShape(): void
    {
        $kept = ShardedCoverage::whatEachReportMaySay([
            [
                'lines' => [self::FILE => [90 => ['a test']]],
                'functions' => [self::FILE => ['named' => self::shaped([0, 4, 6], [true, true, false])]],
            ],
            [
                'lines' => [self::FILE => [90 => ['another test']]],
                'functions' => [self::FILE => ['named' => self::shaped([0, 5, 7], [true, false, true])]],
            ],
        ]);

        self::assertSame([true, true, true], self::hitsIn(self::recordIn($kept, 0, 'named')));
    }

    /**
     * **And a record split in two is folded before it is judged.** A method
     * reached through an event and as a method call is recorded twice, the
     * second time without its class name and with the hits divided between the
     * two — so a whole that judged first and folded afterwards would be asking
     * {@see ShardedCoverage::recordsWorthKeeping()} about half a record.
     */
    public function testTheWholeFoldsASplitRecordBeforeItIsJudged(): void
    {
        $kept = ShardedCoverage::whatEachReportMaySay([[
            'lines' => [self::FILE => [90 => ['a test']]],
            'functions' => [self::FILE => [
                'DavServices\Thing->named' => self::record([0 => true, 1 => false]),
                'named' => self::record([0 => false, 1 => true]),
            ]],
        ]]);

        self::assertSame(['DavServices\Thing->named'], self::functionsIn($kept, 0));
        self::assertSame(
            [true, true],
            self::hitsIn(self::recordIn($kept, 0, 'DavServices\Thing->named')),
        );
    }

    /**
     * **And what is no list of functions is handed on untouched**, these being
     * records from another library whose types promise nothing.
     */
    public function testTheWholePassesOnWhatIsNoListOfFunctions(): void
    {
        $kept = ShardedCoverage::whatEachReportMaySay([[
            'lines' => [self::FILE => [90 => ['a test']]],
            'functions' => [self::FILE => 'no list of functions'],
        ]]);

        $files = $kept[0] ?? null;

        self::assertIsArray($files);
        self::assertSame('no list of functions', $files[self::FILE] ?? null);
    }

    /**
     * What one record of a list says about who entered it.
     *
     * Read through here rather than in each case, because the records come
     * from another library and its types promise nothing: the assertion is
     * what turns `mixed` into something a case can ask a question of.
     *
     * @param array<array-key, mixed> $records
     */
    private static function hitOf(array $records, int|string $at): mixed
    {
        $record = $records[$at] ?? null;

        self::assertIsArray($record);

        return $record['hit'] ?? null;
    }

    /**
     * One shard's record of one file, with the branch ids it compiled to.
     *
     * @param bool $measured Whether any of its lines were run here
     * @param list<int> $ids The opcodes the branches came out at
     *
     * @return array{lines: array<array-key, mixed>, functions: array<array-key, mixed>}
     */
    private static function shard(bool $measured, array $ids): array
    {
        $branches = [];

        foreach ($ids as $id) {
            $branches[$id] = ['hit' => $measured ? ['a test'] : [], 'line_start' => 90, 'line_end' => 96];
        }

        return [
            'lines' => [self::FILE => [90 => $measured ? ['a test'] : []]],
            'functions' => [self::FILE => ['named' => ['branches' => $branches, 'paths' => []]]],
        ];
    }
}
