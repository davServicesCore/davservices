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

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TestShards;

require_once __DIR__ . '/../../../bin/lib/TestShards.php';

/**
 * Test list for the split of the coverage run into shards.
 *
 * Xdebug's branch check makes every call slower the more calls the process
 * has already made, so one process for the whole suite costs time that grows
 * with the square of the suite. Shards are separate processes, and the split
 * has to keep up with the suite on its own:
 *
 * - every test file lands in exactly one shard, so a new test cannot be left
 *   out of the coverage run or counted twice;
 * - the number of shards follows the size of the suite, so a growing suite
 *   gets more shards instead of slower ones;
 * - shards come out about equally heavy, because the slowest one sets the
 *   pace;
 * - the split is the same on every machine, because each shard works it out
 *   for itself and they have to agree.
 *
 * And the collector's crash is recognised by its signature rather than by any
 * failure, which is **two** numbers: a POSIX shell reports a child killed by
 * SIGSEGV as 128 + 11, and Windows, having no signals, hands back the access
 * violation itself.
 */
final class TestShardsTest extends TestCase
{
    /**
     * **A crash is recognised, a failure is not.** The retry exists for the
     * collector falling over, and for nothing else: a shard whose tests fail
     * exits 1 or 2, fails on the first attempt and stays failed, because a
     * real failure repeats.
     *
     * @param int $status What `passthru` gave back
     */
    #[DataProvider('theWaysAProcessComesBack')]
    public function testACrashIsToldApartFromAFailure(int $status, bool $crashed): void
    {
        self::assertSame($crashed, TestShards::crashed($status));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function theWaysAProcessComesBack(): iterable
    {
        // **The five faults that dump core**, as a shell reports a child
        // killed by one: 128 plus the signal's number. Heap corruption inside
        // an extension can surface as any of them, and this rule was written
        // three times before it said so — SIGSEGV on 23.10.2026, SIGABRT the
        // same day after `double free or corruption (out)`, SIGBUS on
        // 25.10.2026 in the nightly. Each time the identical crash came back
        // as an ordinary failure because the number was not on the list.
        yield 'killed by SIGILL' => [132, true];
        yield 'killed by SIGABRT' => [134, true];
        yield 'killed by SIGBUS' => [135, true];
        yield 'killed by SIGFPE' => [136, true];
        yield 'killed by SIGSEGV' => [139, true];

        // Windows has no signals: the process ends with the fault itself,
        // which comes back as a signed int. Both are faults this bug has
        // produced — an access violation and heap corruption.
        yield 'an access violation, as Windows reports it' => [-1073741819, true];
        yield 'heap corruption, as Windows reports it' => [-1073740940, true];

        yield 'nothing wrong' => [0, false];
        yield 'a test that failed' => [1, false];
        yield 'a run that could not start' => [2, false];

        // **A process somebody stopped is no crash**, and that distinction has
        // teeth: a stopped run stops part way, and running it again would
        // fight whoever stopped it.
        yield 'killed by SIGINT' => [130, false];
        yield 'killed by SIGKILL' => [137, false];
        yield 'killed by SIGTERM' => [143, false];
    }

    /**
     * **A shard that crashed on the way out has still done its work**, and
     * this is how that is told apart from one that crashed on the way in.
     *
     * The run above wrote `Generating code coverage report in PHP format ...
     * done` before it aborted: the tests had passed and the report was on
     * disc. Running it again would measure the same thing a second time and
     * stand the same chance of crashing again — which is what happened the
     * first time, when the retry fired and the collector fell over once more.
     *
     * So the report decides. It has to be **this attempt's**: the file is
     * written at the end of a run, so one left by an earlier attempt would
     * otherwise vouch for a run that never finished.
     *
     * @param bool $write Whether the report is there at all
     * @param int $age How many seconds before the attempt began it was written
     * @param bool $survived Whether it speaks for this attempt
     */
    #[DataProvider('reportsAndWhetherTheySpeakForTheAttempt')]
    public function testAReportIsOnlyTakenWhereThisAttemptWroteIt(
        bool $write,
        int $age,
        bool $survived,
    ): void {
        $path = sys_get_temp_dir() . '/davservices-shard-' . bin2hex(random_bytes(8)) . '.cov';
        $startedAt = time();

        if ($write) {
            file_put_contents($path, '<?php return 1;');
            touch($path, $startedAt - $age);
        }

        try {
            self::assertSame($survived, TestShards::reportSurvived($path, $startedAt));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @return iterable<string, array{bool, int, bool}>
     */
    public static function reportsAndWhetherTheySpeakForTheAttempt(): iterable
    {
        yield 'written as the attempt ended' => [true, 0, true];

        // The attempt is what wrote it, and a clock that ticked over during
        // the run must not make its own report look stale.
        yield 'written a moment after it began' => [true, -2, true];

        yield 'left by an earlier attempt' => [true, 5, false];

        yield 'never written at all' => [false, 0, false];
    }

    /**
     * **A report written after somebody looked is still seen.** PHP keeps the
     * result of one `stat` and hands it out again, so a shard asked twice —
     * once before its report was there and once after — would be told the
     * second time what was true the first.
     *
     * That is not hypothetical here: the retry asks exactly that question
     * twice about the same path. Without the cache being cleared the second
     * answer is the first one, and a shard that did write its report would be
     * run again.
     */
    public function testAReportWrittenAfterSomebodyLookedIsStillSeen(): void
    {
        $path = sys_get_temp_dir() . '/davservices-shard-' . bin2hex(random_bytes(8)) . '.cov';
        $startedAt = time();

        file_put_contents($path, '');

        try {
            self::assertFalse(TestShards::reportSurvived($path, $startedAt));

            file_put_contents($path, '<?php return 1;');

            self::assertTrue(TestShards::reportSurvived($path, $startedAt));
        } finally {
            unlink($path);
        }
    }

    /**
     * **A crash that is a coin toss needs more than one retry**, and the
     * number is measured rather than picked. Over six attempts at one shard on
     * 23. and 24.10.2026 the collector crashed three times and survived three,
     * both outcomes twice in a row — so a single retry leaves a job red on
     * about a quarter of pushes, and five attempts on about one in thirty.
     *
     * The case is here so that lowering the number is a decision somebody
     * makes rather than a line somebody edits: at two attempts the arithmetic
     * above is what goes wrong, and nothing else would complain.
     */
    public function testAShardIsTriedOftenEnoughForACoinToss(): void
    {
        self::assertGreaterThanOrEqual(5, TestShards::ATTEMPTS);
    }

    /**
     * And an empty file is no report. A crash while the report was being
     * written leaves one, and taking it would hand the merge something it
     * cannot read — `bin/merge-coverage.php` refuses anything that is not a
     * `CodeCoverage` by name, so the worst case is a loud failure rather than
     * a quiet gap, but there is no reason to walk into it.
     */
    public function testAnEmptyFileIsNoReport(): void
    {
        $path = sys_get_temp_dir() . '/davservices-shard-' . bin2hex(random_bytes(8)) . '.cov';

        file_put_contents($path, '');

        try {
            self::assertFalse(TestShards::reportSurvived($path, time()));
        } finally {
            unlink($path);
        }
    }

    public function testEveryTestFileLandsInExactlyOneShard(): void
    {
        $sizes = ['a/OneTest.php' => 5, 'b/TwoTest.php' => 3, 'c/ThreeTest.php' => 8, 'd/FourTest.php' => 1, 'e/FiveTest.php' => 4];

        $shards = TestShards::split($sizes, 3);
        $assigned = array_merge(...$shards);
        sort($assigned);

        $expected = array_keys($sizes);
        sort($expected);

        self::assertSame($expected, $assigned);
    }

    /**
     * **Weight is the whole of the packing, and the file that used to be kept
     * apart is packed like any other.**
     *
     * `CalDav/Report/FreeBusyQueryTest.php` had a shard to itself, because the
     * collector crashed on it as soon as anything shared its process: measured
     * on 24.11.2026 it went 0 of 20 runs on its own, 13 of 20 beside
     * `SchedulingCancelTest` and 10 of 20 in a shard of thirteen, while every
     * process it was not in went 0 of 20.
     *
     * **A shard no longer is a process.** Each of its test files runs in one
     * of its own, so every file is already alone in the state that table
     * measured at 0 of 20, and a shard kept empty for one file would buy a
     * wasted job and nothing else. The retry is what is left to carry Xdebug
     * bug 2252 — {@see TestShards::ATTEMPTS} — and it now repeats one file
     * rather than twelve.
     */
    public function testWeightIsTheWholeOfThePacking(): void
    {
        $shards = TestShards::split([
            'zHeavyTest.php' => 100,
            'CalDav/Report/FreeBusyQueryTest.php' => 10,
            'a/OneTest.php' => 10,
        ], 2);

        self::assertSame(['zHeavyTest.php'], $shards[0] ?? self::fail('No first shard.'));
        self::assertSame(
            ['CalDav/Report/FreeBusyQueryTest.php', 'a/OneTest.php'],
            $shards[1] ?? self::fail('No second shard.'),
        );
    }

    /**
     * **And the count is the division and nothing added to it**, there being
     * no file left out of the load the rest is divided by.
     */
    public function testTheCountIsTheDivisionAndNothingElse(): void
    {
        $sizes = ['ATest.php' => 400, 'BTest.php' => 100, 'CTest.php' => 100, 'DTest.php' => 100];
        $andOne = $sizes + ['CalDav/Report/FreeBusyQueryTest.php' => 100];

        self::assertSame(3, TestShards::countFor($sizes, 250));

        // 800 bytes over a budget of 250 is four, that file's hundred counted
        // in with everybody else's.
        self::assertSame(4, TestShards::countFor($andOne, 250));
    }

    /**
     * **And it has company in the split this suite actually produces**, which
     * is what makes this a fact about the shards that run rather than about
     * made-up sizes.
     */
    public function testTheFileThatUsedToBeKeptApartHasCompanyNow(): void
    {
        $weights = TestShards::weightsOf(__DIR__ . '/../../..');
        $shards = TestShards::split($weights, TestShards::countFor($weights));

        self::assertNotContains(
            ['CalDav/Report/FreeBusyQueryTest.php'],
            $shards,
            'That file still has a shard to itself.',
        );
    }

    public function testShardsComeOutAboutEquallyHeavy(): void
    {
        $sizes = ['ATest.php' => 9, 'BTest.php' => 7, 'CTest.php' => 6, 'DTest.php' => 5, 'ETest.php' => 4, 'FTest.php' => 3];

        $weights = array_map(
            static fn (array $shard): int => array_sum(array_intersect_key($sizes, array_flip($shard))),
            TestShards::split($sizes, 2),
        );

        self::assertSame([17, 17], $weights);
    }

    public function testTheSplitDoesNotDependOnTheOrderTheFilesWereFoundIn(): void
    {
        $sizes = ['xTest.php' => 4, 'yTest.php' => 4, 'zTest.php' => 4, 'wTest.php' => 2];
        $reversed = array_reverse($sizes, true);

        self::assertSame(TestShards::split($sizes, 2), TestShards::split($reversed, 2));
    }

    public function testNoShardIsLeftEmptyWhenThereAreFilesEnough(): void
    {
        $shards = TestShards::split(['ATest.php' => 100, 'BTest.php' => 1, 'CTest.php' => 1], 3);

        self::assertCount(3, $shards);
        self::assertNotContains([], $shards);
    }

    public function testASplitIntoNoShardsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TestShards::split(['ATest.php' => 1], 0);
    }

    /**
     * **And one shard is a split, not a refusal.** Everything in a single
     * process is what the shards were cut away from, so asking for one shard
     * has to answer with one shard that holds every file — the edge is what
     * decides whether the rule reads "below one" or "at one".
     *
     * **It was unwatched between the 25.11.2026 and the 01.12.2026.** The only
     * case that asked for a single shard was about the one file that was kept
     * in a process of its own, and it asked because a lone shard has nowhere
     * to keep anything apart. Taking that case out with the rule took the
     * edge with it, and a mutation run found the gap rather than a reader.
     */
    public function testASplitIntoOneShardIsAllowed(): void
    {
        self::assertSame(
            [['ATest.php', 'CTest.php', 'BTest.php']],
            TestShards::split(['BTest.php' => 1, 'ATest.php' => 3, 'CTest.php' => 2], 1),
        );
    }

    public function testTheNumberOfShardsGrowsWithTheSuite(): void
    {
        self::assertSame(1, TestShards::countFor(['ATest.php' => 100], 250));
        self::assertSame(1, TestShards::countFor(['ATest.php' => 150, 'BTest.php' => 100], 250));
        self::assertSame(2, TestShards::countFor(['ATest.php' => 150, 'BTest.php' => 101], 250));
        self::assertSame(4, TestShards::countFor(['ATest.php' => 300, 'BTest.php' => 300, 'CTest.php' => 300, 'DTest.php' => 100], 250));
    }

    public function testAnEmptySuiteStillHasOneShard(): void
    {
        self::assertSame(1, TestShards::countFor([], 250));
    }

    public function testThereAreNeverMoreShardsThanFiles(): void
    {
        self::assertSame(2, TestShards::countFor(['ATest.php' => 5000, 'BTest.php' => 5000], 250));
    }

    public function testABudgetBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TestShards::countFor(['ATest.php' => 1], 0);
    }

    /**
     * **And one byte apiece is a budget, not a refusal.** The smallest shard
     * anybody could ask for is the edge of that rule, and it is the edge that
     * decides whether the rule reads "below one" or "at one".
     */
    public function testABudgetOfOneByteIsAllowed(): void
    {
        self::assertSame(1, TestShards::countFor(['ATest.php' => 1], 1));
        self::assertSame(2, TestShards::countFor(['ATest.php' => 1, 'BTest.php' => 1], 1));
    }

    /**
     * **A shard number names the files of that shard**, which is the whole
     * point of resolving a target here rather than where it is measured: a
     * number is a name only together with the tree it was counted in.
     */
    public function testAShardNumberNamesTheFilesOfThatShard(): void
    {
        $sizes = ['aTest.php' => 200_000, 'bTest.php' => 200_000];

        self::assertSame(['aTest.php'], TestShards::filesFor('1', $sizes));
        self::assertSame(['bTest.php'], TestShards::filesFor('2', $sizes));
    }

    /**
     * **And a range names a slice of one, in the order the shard runs them**,
     * because narrowing a crash means halving a shard and the halves have to
     * be the halves that shard had.
     */
    public function testARangeNamesASliceOfThatShard(): void
    {
        $sizes = self::fourFiles();

        self::assertSame(['aTest.php', 'dTest.php'], TestShards::filesFor('1', $sizes));
        self::assertSame(['dTest.php'], TestShards::filesFor('1:2-2', $sizes));
        self::assertSame(['bTest.php', 'cTest.php'], TestShards::filesFor('2:1-2', $sizes));

        // **One file is one file**, and a slice that began at the first and
        // took one has to stop there: a length counted a step too long reads
        // the rest of the shard, which is the whole of what was being narrowed
        // away.
        self::assertSame(['aTest.php'], TestShards::filesFor('1:1-1', $sizes));
    }

    /**
     * **Paths name themselves, in the order they were given**, which is the
     * order one process runs them in — and what lets a measurement be repeated
     * by name after the packing has moved.
     */
    public function testPathsNameThemselvesInTheOrderGiven(): void
    {
        $sizes = ['a/OneTest.php' => 10, 'b/TwoTest.php' => 10];

        self::assertSame(
            ['b/TwoTest.php', 'a/OneTest.php'],
            TestShards::filesFor('b/TwoTest.php,a/OneTest.php', $sizes),
        );
    }

    /**
     * **A path may arrive with spaces round it or a leading slash**, because
     * one is copied out of a log and the other out of a URL, and neither is a
     * different file.
     */
    public function testAPathIsReadWithoutItsDecoration(): void
    {
        $sizes = ['a/OneTest.php' => 10, 'b/TwoTest.php' => 10];

        self::assertSame(
            ['a/OneTest.php', 'b/TwoTest.php'],
            TestShards::filesFor(' /a/OneTest.php , b/TwoTest.php ', $sizes),
        );
    }

    /**
     * **A shard beyond the split is refused, and the refusal says how many
     * there are**, which is the one thing somebody who typed the wrong number
     * needs to know.
     */
    public function testAShardBeyondTheSplitIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There are 2 shards.');

        TestShards::filesFor('3', ['aTest.php' => 200_000, 'bTest.php' => 200_000]);
    }

    /**
     * **And a range outside the shard says how many files the shard holds.**
     */
    public function testARangeOutsideTheShardIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Shard 1 holds 2 test files.');

        TestShards::filesFor('1:1-9', self::fourFiles());
    }

    /**
     * **A range that runs backwards is no range.** Taken as a slice it would
     * come back empty, and a measurement of no files would report no crashes —
     * an answer, and a wrong one.
     */
    public function testARangeThatRunsBackwardsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Shard 1 holds 2 test files.');

        TestShards::filesFor('1:2-1', self::fourFiles());
    }

    /**
     * **A range that starts before the first file is refused**, and this one
     * is worth a case of its own: the files are numbered from one, so a `0`
     * becomes an offset of `-1`, and `array_slice()` counts that from the
     * **end**. Unguarded, `1:0-2` would quietly measure the last file of the
     * shard rather than refusing a range the shard has not got.
     */
    public function testARangeStartingBeforeTheFirstFileIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Shard 1 holds 2 test files.');

        TestShards::filesFor('1:0-2', self::fourFiles());
    }

    /**
     * **Half a range is no range, and is read as a path**, which is a decision
     * rather than an accident: `1:2` names no slice this could take, and
     * refusing it as a file nobody has says so by name.
     */
    public function testHalfARangeIsReadAsAPathAndRefusedAsOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no 1:2');

        TestShards::filesFor('1:2', ['aTest.php' => 200_000, 'bTest.php' => 200_000]);
    }

    /**
     * **A path this suite does not hold is refused by name**, and it is the
     * suite that decides rather than the file system: a file that is there but
     * is no `*Test.php` is in no shard either, so measuring it would measure
     * something no shard ever runs.
     */
    public function testAPathThisSuiteDoesNotHoldIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no Sub/GoneTest.php');

        TestShards::filesFor('Sub/GoneTest.php', ['aTest.php' => 10]);
    }

    /**
     * **And nothing at all names nothing.**
     */
    public function testAnEmptyTargetIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A target is a shard, a slice of one, or paths');

        TestShards::filesFor('', ['aTest.php' => 10]);
    }

    /**
     * **And a target of nothing but space is nothing too**, which is what a
     * workflow input arrives as when somebody fills it in and takes it out
     * again.
     */
    public function testATargetOfNothingButSpaceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A target is a shard, a slice of one, or paths');

        TestShards::filesFor('   ', ['aTest.php' => 10]);
    }

    /**
     * Four files that pack into two shards of two, so that a range has
     * something to slice and a refusal something to count.
     *
     * In milliseconds, like the budget: 34 000 of them over
     * {@see TestShards::MILLISECONDS_PER_SHARD} is two shards.
     *
     * @return array<string, int>
     */
    private static function fourFiles(): array
    {
        return [
            'aTest.php' => 10_000,
            'bTest.php' => 9_000,
            'cTest.php' => 8_000,
            'dTest.php' => 7_000,
        ];
    }

    public function testFindsTestFilesOnlyAndNamesThemRelativeToTheDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/davservices-shards-' . bin2hex(random_bytes(4));
        mkdir($dir . '/Sub', 0o777, true);
        file_put_contents($dir . '/Sub/ThingTest.php', '12345');
        file_put_contents($dir . '/Sub/ThingContract.php', 'abc');
        file_put_contents($dir . '/OtherTest.php', '123');

        try {
            self::assertSame(
                ['OtherTest.php' => 3, 'Sub/ThingTest.php' => 5],
                TestShards::testFiles($dir),
            );
        } finally {
            unlink($dir . '/Sub/ThingTest.php');
            unlink($dir . '/Sub/ThingContract.php');
            unlink($dir . '/OtherTest.php');
            rmdir($dir . '/Sub');
            rmdir($dir);
        }
    }

    /**
     * **The names come back sorted, whatever order the walk found them in.**
     *
     * Each shard works the split out for itself, so every machine has to
     * arrive at the same one — and a directory walk answers in the order of
     * the file system rather than of this project. The fixture below is built
     * so the two differ: `B/` sorts before `aTest.php` by byte, and after it
     * in the case-insensitive index NTFS keeps.
     */
    public function testTheNamesComeBackSortedWhateverTheWalkFound(): void
    {
        $dir = sys_get_temp_dir() . '/davservices-shards-' . bin2hex(random_bytes(4));
        mkdir($dir . '/B', 0o777, true);
        file_put_contents($dir . '/aTest.php', '12345');
        file_put_contents($dir . '/B/cTest.php', '123');

        try {
            self::assertSame(
                ['B/cTest.php' => 3, 'aTest.php' => 5],
                TestShards::testFiles($dir),
            );
        } finally {
            unlink($dir . '/aTest.php');
            unlink($dir . '/B/cTest.php');
            rmdir($dir . '/B');
            rmdir($dir);
        }
    }

    /**
     * **A directory that is not there holds no test files**, and that is an
     * answer rather than a failure: the count then asks for one shard of
     * nothing, and a run says so instead of refusing to start.
     */
    public function testADirectoryThatIsNotThereHoldsNoTestFiles(): void
    {
        $nowhere = sys_get_temp_dir() . '/davservices-nowhere-' . bin2hex(random_bytes(4));

        self::assertSame([], TestShards::testFiles($nowhere));
        self::assertSame(1, TestShards::countFor(TestShards::testFiles($nowhere)));
    }

    /**
     * **A part report goes below the shard reports, never beside them.**
     * bin/merge-coverage.php counts the `*.cov` files of the coverage
     * directory against the number of shards, so a part that landed there
     * would be merged as a shard of its own — or make up for one whose report
     * went missing, which is the very thing that count is there to catch.
     */
    public function testAPartGoesBelowTheShardReportsRatherThanBesideThem(): void
    {
        $part = TestShards::partOf('build/coverage', 13, 'CalDav/Filter/CompFilterTest.php');

        self::assertStringStartsWith('build/coverage/parts/', $part);
        self::assertStringEndsWith('.cov', $part);
        self::assertSame('build/coverage/parts', dirname(TestShards::partsOf('build/coverage', 13)));
    }

    /**
     * **And each shard keeps its own parts**, because `coverage-shard.php all`
     * runs every shard in the one checkout and folds each shard's parts into
     * that shard's report.
     */
    public function testTwoShardsKeepTheirPartsApart(): void
    {
        self::assertNotSame(
            TestShards::partOf('build/coverage', 13, 'aTest.php'),
            TestShards::partOf('build/coverage', 14, 'aTest.php'),
        );
    }

    /**
     * **A part is named after the test file that wrote it**, not after its
     * place in the shard. Packing is by file size, so a place moves whenever
     * any test file grows — {@see TestShards::filesFor()} carries the
     * afternoon that cost.
     */
    public function testAPartSaysWhichTestFileWroteIt(): void
    {
        self::assertSame(
            'build/coverage/parts/shard-13/CalDav-Filter-CompFilterTest.php.cov',
            TestShards::partOf('build/coverage', 13, 'CalDav/Filter/CompFilterTest.php'),
        );
    }

    /**
     * **And no two test files of this suite can be handed the same part.**
     * The name is the file's own path with the separators flattened, which two
     * different paths could in principle collide on; what settles it is the
     * suite that actually runs, because a rule that held only for made-up
     * names would prove nothing about the reports that get folded.
     */
    public function testEveryTestFileOfThisSuiteGetsAPartOfItsOwn(): void
    {
        $files = array_keys(TestShards::testFiles(__DIR__ . '/../../../tests/unit'));
        $parts = [];

        foreach ($files as $file) {
            $parts[] = TestShards::partOf('build/coverage', 1, $file);
        }

        self::assertGreaterThan(200, count($files), 'The suite should have more test files than this.');
        self::assertCount(count($files), array_unique($parts));
    }

    /**
     * **What a shard measured sits beside its report, and is no report.**
     * That is where it has to be: a CI job hands on one file per shard, and
     * the measurement travels with the report it was taken alongside.
     *
     * And it must not end in `.cov`, because bin/merge-coverage.php counts
     * the `*.cov` files of that directory against the number of shards —
     * anything else there that looked like a report would be merged as a
     * shard of its own, or make up for one that went missing.
     */
    public function testWhatAShardMeasuredSitsBesideItsReportAndIsNoReport(): void
    {
        $costs = TestShards::costsOf('build/coverage', 9);

        self::assertSame('build/coverage/costs-9.json', $costs);
        self::assertStringEndsNotWith('.cov', $costs);
        self::assertSame('build/coverage', dirname($costs));
    }

    /**
     * **And two shards write what they measured apart**, because a CI job
     * measures one shard and never sees another: putting them together is the
     * fold's work, afterwards and in one place.
     */
    public function testTwoShardsWriteWhatTheyMeasuredApart(): void
    {
        self::assertNotSame(
            TestShards::costsOf('build/coverage', 9),
            TestShards::costsOf('build/coverage', 10),
        );
    }

    /**
     * **What is written comes back keyed by the test file that paid it.**
     *
     * A part is named after its test file with the separators flattened, and
     * that name cannot be turned back into a path: a directory or file
     * holding a `-` would come back as two. So the measurement carries the
     * path itself rather than leaving the fold to guess it.
     */
    public function testWhatIsWrittenComesBackKeyedByTheTestFile(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            TestShards::writeCosts($directory, 9, [
                'VObject/TimeZone/DefinitionTest.php' => 13_986,
                'Acl/GroupResolverTest.php' => 768,
            ]);

            self::assertSame(
                [
                    'Acl/GroupResolverTest.php' => 768,
                    'VObject/TimeZone/DefinitionTest.php' => 13_986,
                ],
                TestShards::costsIn($directory),
            );
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **Written sorted by path, whatever order the shard ran its files in.**
     *
     * This is a file somebody reads and compares with the last one, and the
     * order a shard runs its files in follows the packing: it moves whenever
     * any test file changes size. A measurement written in that order would
     * show a different diff every time the split reshuffled, saying nothing
     * about what actually got slower.
     */
    public function testATableIsSortedByPathWhateverOrderItWasHandedIn(): void
    {
        $table = TestShards::asTable(['bTest.php' => 2, 'aTest.php' => 1]);

        self::assertSame(
            ['{', '    "aTest.php": 1,', '    "bTest.php": 2', '}'],
            explode("\n", rtrim($table, "\n")),
        );
    }

    /**
     * **A path is printed as a path.** JSON escapes the forward slash by
     * default, so without a word to the contrary every separator in this
     * table would arrive with an escape in front of it — in a file whose
     * whole purpose is to be read and compared with the last one.
     */
    public function testATablePrintsAPathAsAPath(): void
    {
        self::assertStringContainsString(
            '"VObject/TimeZone/DefinitionTest.php": 13986',
            TestShards::asTable(['VObject/TimeZone/DefinitionTest.php' => 13_986]),
        );
    }

    /**
     * **A table of nothing is still a table**, and an object rather than an
     * empty list: the fold hands on what it found, and the first run after
     * this was written found nothing.
     */
    public function testATableOfNothingMeasuredIsStillATable(): void
    {
        self::assertSame("{}\n", TestShards::asTable([]));
    }

    /**
     * **Every shard's measurements fold into one**, because the packing needs
     * the whole suite in front of it and a job only ever sees its own shard.
     */
    public function testEveryShardsMeasurementsFoldIntoOne(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            TestShards::writeCosts($directory, 1, ['aTest.php' => 1]);
            TestShards::writeCosts($directory, 2, ['bTest.php' => 2]);

            self::assertSame(
                ['aTest.php' => 1, 'bTest.php' => 2],
                TestShards::costsIn($directory),
            );
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **The fold sorts what it folded, and not merely what each shard
     * wrote.**
     *
     * A shard writes its own figures in order, but a shard holds the files
     * the packing gave it — and the packing gives the heaviest file to the
     * lightest shard, so the first shard can hold the last path of the suite.
     * Folded in the order the files were found, the table would be sorted
     * inside each shard and shuffled between them.
     *
     * The mutation round found this: with the fold's own sort taken out,
     * every case here still passed, because each of their shards happened to
     * hold the earlier path.
     */
    public function testTheFoldSortsAcrossShardsAndNotOnlyInsideThem(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            TestShards::writeCosts($directory, 1, ['bTest.php' => 2]);
            TestShards::writeCosts($directory, 2, ['aTest.php' => 1]);

            self::assertSame(
                ['aTest.php' => 1, 'bTest.php' => 2],
                TestShards::costsIn($directory),
            );
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **A test file two shards both measured is refused.**
     *
     * Every test file lands in exactly one shard, so a path that turns up
     * twice means two measurements of different splits were mixed — and then
     * neither of the two figures belongs to the split that is being packed.
     * Keeping one of them quietly would hand the packing a suite that is part
     * one run and part another.
     */
    public function testATestFileTwoShardsBothMeasuredIsRefused(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            TestShards::writeCosts($directory, 1, ['aTest.php' => 1]);
            TestShards::writeCosts($directory, 2, ['aTest.php' => 2]);

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('aTest.php');

            TestShards::costsIn($directory);
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **And a test file one shard measured is taken**, which is the ordinary
     * case the refusal above has to leave alone.
     */
    public function testATestFileOnlyOneShardMeasuredIsTaken(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            TestShards::writeCosts($directory, 1, ['aTest.php' => 1]);
            TestShards::writeCosts($directory, 2, ['bTest.php' => 1]);

            self::assertSame(['aTest.php' => 1, 'bTest.php' => 1], TestShards::costsIn($directory));
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **A measurement that is no whole number of milliseconds is refused, by
     * name.**
     *
     * The packing adds these figures up and divides by a budget, so a value
     * that is not a number is not a cheap file but a broken sum. Naming the
     * file says which shard to measure again; bin/merge-coverage.php refuses
     * a report that is not a report for the same reason.
     */
    public function testAMeasurementThatIsNoNumberOfMillisecondsIsRefused(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            file_put_contents(TestShards::costsOf($directory, 7), '{"aTest.php": "soon"}');

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('costs-7.json');

            TestShards::costsIn($directory);
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **A measurement below nothing is refused too.** A clock that ran
     * backwards would make a file look free and put it on a shard that is
     * already the slowest.
     */
    public function testAMeasurementBelowNothingIsRefused(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            file_put_contents(TestShards::costsOf($directory, 7), '{"aTest.php": -1}');

            $this->expectException(InvalidArgumentException::class);

            TestShards::costsIn($directory);
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **A measurement longer than a whole CI run is refused, by name.**
     *
     * {@see TestShards::MILLISECONDS_PER_RUN} carries the clock that made this
     * case necessary. What matters here is that the refusal names the file, so
     * that the shard to measure again can be found.
     */
    public function testAMeasurementLongerThanAWholeRunIsRefused(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            TestShards::writeCosts($directory, 7, ['aTest.php' => TestShards::MILLISECONDS_PER_RUN]);

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('costs-7.json');

            TestShards::costsIn($directory);
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **And one millisecond under it is still a measurement.** The bound
     * holds a run to *under* fifteen minutes, so that is where the refusal
     * starts and not a millisecond earlier.
     */
    public function testAMeasurementJustUnderAWholeRunIsTaken(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            $spent = TestShards::MILLISECONDS_PER_RUN - 1;
            TestShards::writeCosts($directory, 7, ['aTest.php' => $spent]);

            self::assertSame(['aTest.php' => $spent], TestShards::costsIn($directory));
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **But no milliseconds at all is a measurement**, and that is the case
     * the two refusals above must not swallow: a test file can finish inside
     * the millisecond the clock is read in, and the smallest ones here do.
     */
    public function testAMeasurementOfNoMillisecondsAtAllIsTaken(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            TestShards::writeCosts($directory, 7, ['aTest.php' => 0]);

            self::assertSame(['aTest.php' => 0], TestShards::costsIn($directory));
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **Something that is no measurement at all is refused by name as well.**
     * A crash part way through the write leaves a file, and handing the
     * packing half a JSON object would be a suite with a hole in it.
     */
    public function testSomethingThatIsNoMeasurementIsRefusedByName(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            file_put_contents(TestShards::costsOf($directory, 7), '{"aTest.php": 1');

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('costs-7.json');

            TestShards::costsIn($directory);
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **A directory with nothing measured folds to nothing**, and that is an
     * answer rather than a failure: the first run after a change like this
     * has measured nothing yet, and a packing that refused to start would
     * leave no way to take the first measurement.
     */
    public function testADirectoryWithNothingMeasuredFoldsToNothing(): void
    {
        $directory = self::anEmptyDirectory();

        try {
            self::assertSame([], TestShards::costsIn($directory));
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **A test file weighs what it was measured at.** That is the whole point
     * of the table: the packing gives the heaviest file to the lightest
     * shard, and until now "heavy" meant bytes of test code — a proxy that
     * predicts the real cost at +0.61 and is wrong by up to a factor of 66.
     */
    public function testAMeasuredTestFileWeighsWhatItWasMeasuredAt(): void
    {
        $weights = TestShards::weightsFor(
            ['aTest.php' => 10_000, 'bTest.php' => 20_000],
            ['aTest.php' => 4_000, 'bTest.php' => 500],
        );

        self::assertSame(['aTest.php' => 4_000, 'bTest.php' => 500], $weights);
    }

    /**
     * **A test file nobody has measured weighs what the dearest tenth
     * weighs**, and the asymmetry is the argument rather than the typical
     * case.
     *
     * Guessing low puts an expensive newcomer onto a shard that is already
     * the slowest — which is the very failure this packing exists to fix.
     * Guessing high costs only that one shard a little other work. So the
     * guess is the figure nine files in ten come in under, and not the
     * median.
     *
     * **Not the dearest file either**: that is 17.7 s on this suite, and one
     * unmeasured file would then fill a shard on its own. The table is
     * rewritten by every coverage run, so a guess is temporary by
     * construction.
     */
    public function testATestFileNobodyMeasuredWeighsWhatTheDearestTenthWeighs(): void
    {
        // A tenth of nineteen files is one, so exactly one measured file is
        // dearer than the guess — and of twenty-one it is two.
        self::assertSame(1_800, self::guessAmong(19));
        self::assertSame(1_900, self::guessAmong(21));
    }

    /**
     * **With nothing measured at all the weights come from the sizes**, and
     * that is not a second packing but a worse estimate of the same quantity:
     * bytes times the measured median of 81 ms per 1000 bytes.
     *
     * It is here for the one case that would otherwise have no way out. The
     * table is written **by** a coverage run, so a tree whose table has gone
     * missing has to be able to run one in order to get it back — a split
     * that refused to start would be a deadlock.
     */
    public function testWithNothingMeasuredTheWeightsComeFromTheSizes(): void
    {
        $weights = TestShards::weightsFor(['aTest.php' => 1_000, 'bTest.php' => 100_000], []);

        // A thousand bytes weigh the rate itself, and a hundred thousand weigh
        // it a hundred times — which is what says the rate is per thousand.
        self::assertSame(['aTest.php' => 81, 'bTest.php' => 8_100], $weights);
        self::assertSame(81, TestShards::MILLISECONDS_PER_KILOBYTE);
    }

    /**
     * **Every test file of the suite gets a weight, measured or not**, which
     * is what keeps a new test out of the hands of chance: it lands in a
     * shard on the day it is written, before anybody has timed it.
     */
    public function testEveryTestFileGetsAWeightWhetherItWasMeasuredOrNot(): void
    {
        $weights = TestShards::weightsFor(
            ['aTest.php' => 1_000, 'bTest.php' => 1_000, 'cTest.php' => 1_000, 'dTest.php' => 1_000],
            ['bTest.php' => 2_000, 'dTest.php' => 5_000],
        );

        // The two that were measured weigh their measurement, the two that
        // were not weigh the guess, and all four are there.
        self::assertSame(
            ['aTest.php' => 5_000, 'bTest.php' => 2_000, 'cTest.php' => 5_000, 'dTest.php' => 5_000],
            $weights,
        );
    }

    /**
     * **A measurement for a test file the suite no longer holds is ignored.**
     * It is this suite that decides what there is, not a table written on an
     * older tree — a weight for a file no shard runs would buy a shard a
     * budget it never spends.
     */
    public function testAMeasurementForATestFileTheSuiteNoLongerHasIsIgnored(): void
    {
        $weights = TestShards::weightsFor(
            ['aTest.php' => 1_000],
            ['aTest.php' => 2_000, 'goneTest.php' => 9_000],
        );

        self::assertSame(['aTest.php' => 2_000], $weights);
    }

    /**
     * **A table that is not there is no measurement**, rather than a
     * failure: see {@see TestShards::weightsFor()} for why that case has to
     * stay open.
     */
    public function testATableThatIsNotThereIsNoMeasurement(): void
    {
        $nowhere = sys_get_temp_dir() . '/davservices-nowhere-' . bin2hex(random_bytes(4)) . '.json';

        self::assertSame([], TestShards::costsRecorded($nowhere));
    }

    /**
     * **And a table that is there is read**, which is the case the answer
     * above must not swallow.
     */
    public function testATableThatIsThereIsRead(): void
    {
        $directory = self::anEmptyDirectory();
        $table = $directory . '/costs-1.json';

        try {
            file_put_contents($table, TestShards::asTable(['aTest.php' => 7]));

            self::assertSame(['aTest.php' => 7], TestShards::costsRecorded($table));
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **A table that holds something else is refused by name**, by the same
     * rule that refuses a shard's own figures: the packing adds these up and
     * divides by a budget, so a value that is no number of milliseconds is a
     * broken sum rather than a cheap test file.
     */
    public function testATableThatHoldsSomethingElseIsRefusedByName(): void
    {
        $directory = self::anEmptyDirectory();
        $table = $directory . '/costs-1.json';

        try {
            file_put_contents($table, '{"aTest.php": "soon"}');

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('costs-1.json');

            TestShards::costsRecorded($table);
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * **The budget is milliseconds now, and it is a target rather than a
     * bound.** A test file cannot be split, so where one costs more than the
     * budget the shard holding it costs more than the budget — on this suite
     * `VObject/TimeZone/DefinitionTest.php` alone was measured at 17.7 s in
     * CI against a budget of 17 s.
     *
     * The floor of any packing whatever is therefore
     * `max(dearest file, sum / shards)`, and no arrangement can beat it.
     */
    public function testADearTestFileOutweighsTheBudgetAndStillGetsAShard(): void
    {
        $weights = ['dearTest.php' => 30_000, 'aTest.php' => 1_000, 'bTest.php' => 1_000];

        self::assertSame(2, TestShards::countFor($weights, 17_000));

        $shards = TestShards::split($weights, TestShards::countFor($weights, 17_000));

        self::assertSame([['dearTest.php'], ['aTest.php', 'bTest.php']], $shards);
    }

    /**
     * **And the weights of this suite come from the table this project
     * commits**, which is the seam the whole packing hangs on: a shard works
     * the split out for itself, so every job has to read the same figures.
     */
    public function testTheSuiteIsWeighedByTheCommittedTable(): void
    {
        $weights = TestShards::weightsOf(__DIR__ . '/../../..');

        self::assertGreaterThan(200, count($weights));

        // The dearest file of the suite, and the reason the slowest shard is
        // the slowest. If this ever stops being true, the figure to look at
        // is in the table rather than here.
        arsort($weights);

        self::assertSame('VObject/TimeZone/DefinitionTest.php', (string) array_key_first($weights));
        self::assertGreaterThan(10_000, reset($weights));
    }

    /**
     * What a test file nobody measured weighs beside `$count` measured ones.
     *
     * The measured files cost 100 ms, 200 ms and so on, so the figure that
     * comes back says which of them the guess landed on.
     */
    private static function guessAmong(int $count): int
    {
        $sizes = ['zTest.php' => 1];
        $costs = [];

        for ($at = 1; $at <= $count; $at++) {
            $sizes['file' . $at . 'Test.php'] = 1;
            $costs['file' . $at . 'Test.php'] = $at * 100;
        }

        return TestShards::weightsFor($sizes, $costs)['zTest.php'] ?? 0;
    }

    /**
     * A directory of this run's own, so two cases cannot read each other's
     * measurements.
     */
    private static function anEmptyDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/davservices-costs-' . bin2hex(random_bytes(4));

        mkdir($directory, 0o777, true);

        return $directory;
    }

    private static function removeDirectory(string $directory): void
    {
        foreach ((array) glob($directory . '/*') as $file) {
            unlink((string) $file);
        }

        rmdir($directory);
    }
}
