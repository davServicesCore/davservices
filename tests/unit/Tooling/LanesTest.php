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
use Lanes;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../bin/lib/Lanes.php';

/**
 * Test list for running the shards of the coverage run beside one another.
 *
 * ## The measurement this is about
 *
 * Measured on 29.12.2026: the local coverage run took **1090 s** over 319 test
 * files, a process each, of which 1077.4 s is the sum of the clock each file
 * carries — and that clock is taken around the whole process, so it counts the
 * process starting as well. All of it runs **in a row**, on a machine that
 * answers 24 cores, while CI gives the same 32 shards a job each and is done in
 * a little over three minutes. **Thirteen seconds of the 1090 are not
 * measuring**, so there is nothing else to win here: what costs the time is the
 * row.
 *
 * **A process to a test file is not what costs the time**, and that part is
 * kept exactly as it is: `bin/coverage-shard.php` carries the measurement of
 * 01.12.2026 that Xdebug slows down the longer a process has been measuring,
 * 54 s with a process each against 113 s in one. What is missing is a lane
 * beside it, and a lane is a **shard** rather than a file, so the whole of a
 * shard's own way — the retry after Xdebug's collector crashes, the fold of
 * its parts, the costs written after each file — stays untouched and runs in a
 * child that a CI job would have run.
 *
 * ## Why the scheduler is here and not in the script
 *
 * `bin/lib` is measured like `src` (see this suite's `<source>`), and a
 * schedule nobody measures hands out what it happens to hand out. So the
 * deciding is here, driven by two callables, and **no case of this file starts
 * a process**: `$start` answers a handle of any kind, `$harvest` waits for the
 * first of the handles it is given to finish. The script's `$harvest` polls
 * and sleeps; this file's answers in the order a case wants to read.
 *
 * ## What is kept back on purpose
 *
 * 📌 **`all` without a lane count stays in a row.** CI runs one shard a job
 * and nothing there asks for lanes, and a run that quietly became parallel
 * would change what every measurement here means. `--lanes=auto` is the word
 * for "as many as this machine can", and `composer test:coverage:lanes` says
 * it — `composer test:coverage` stays in a row, because it is the run the cost
 * table comes from and a clock under load is not a clock.
 *
 * 📌 **A lane count that cannot be read is refused rather than rounded.** A
 * typo in a measuring run would otherwise answer a number nobody asked for,
 * and the run would be a measurement of something else.
 */
#[CoversClass(Lanes::class)]
final class LanesTest extends TestCase
{
    public function testTheLaneCountIsReadFromTheArguments(): void
    {
        self::assertSame('8', Lanes::asked(['bin/coverage-shard.php', 'all', '--lanes=8']));
    }

    public function testTheWordForAsManyAsThisMachineCanIsReadAsItStands(): void
    {
        self::assertSame('auto', Lanes::asked(['bin/coverage-shard.php', 'all', '--lanes=auto']));
    }

    public function testNoLaneCountIsAskedWhereTheArgumentIsAbsent(): void
    {
        self::assertNull(Lanes::asked(['bin/coverage-shard.php', 'all']));
    }

    /**
     * An empty one is asked for rather than absent, so {@see Lanes::howMany()}
     * refuses it instead of this answering the count of a run nobody asked for.
     */
    public function testAnEmptyLaneCountIsStillOneThatWasAsked(): void
    {
        self::assertSame('', Lanes::asked(['bin/coverage-shard.php', 'all', '--lanes=']));
    }

    public function testTheLastLaneCountOfSeveralIsTheOneThatCounts(): void
    {
        self::assertSame('4', Lanes::asked(['all', '--lanes=8', '--lanes=4']));
    }

    public function testNothingAskedIsOneLane(): void
    {
        self::assertSame(1, Lanes::howMany(null, 32, 24));
    }

    public function testAsManyAsThisMachineCanKeepsOneCoreForTheShell(): void
    {
        self::assertSame(23, Lanes::howMany('auto', 32, 24));
    }

    public function testAsManyAsThisMachineCanIsNeverMoreThanTheShards(): void
    {
        self::assertSame(4, Lanes::howMany('auto', 4, 24));
    }

    public function testOneCoreIsOneLane(): void
    {
        self::assertSame(1, Lanes::howMany('auto', 32, 1));
    }

    public function testACountThatWasAskedForIsTheCount(): void
    {
        self::assertSame(8, Lanes::howMany('8', 32, 24));
    }

    /**
     * **More lanes than shards is a lane with nothing to do**, and the cores
     * are not the ceiling here: whoever names a number knows their machine,
     * and oversubscribing it is their business rather than this one's.
     */
    public function testMoreLanesThanShardsIsAsManyAsThereAreShards(): void
    {
        self::assertSame(32, Lanes::howMany('99', 32, 24));
    }

    public function testACountOverTheCoresIsLeftAsItWasAsked(): void
    {
        self::assertSame(30, Lanes::howMany('30', 32, 24));
    }

    /**
     * @param non-empty-string $written
     */
    #[DataProvider('whatIsNoLaneCount')]
    public function testALaneCountThatCannotBeReadIsRefused(string $written): void
    {
        $this->expectException(InvalidArgumentException::class);

        Lanes::howMany($written, 32, 24);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whatIsNoLaneCount(): iterable
    {
        yield 'nothing at all' => [''];
        yield 'no lane' => ['0'];
        yield 'fewer than none' => ['-3'];
        yield 'a word' => ['abc'];
        yield 'a number with something after it' => ['8x'];
        yield 'a fraction' => ['2.5'];
    }

    public function testTheCoresComeFromTheOneThisSystemAnswers(): void
    {
        self::assertSame(24, Lanes::coresFrom('24', null));
        self::assertSame(24, Lanes::coresFrom(null, "24\n"));
    }

    public function testWhereBothAnswerTheFirstIsTaken(): void
    {
        self::assertSame(24, Lanes::coresFrom('24', '8'));
    }

    /**
     * **Two is the fallback and not one**, because a machine that cannot say
     * how many cores it has still has more than one in every case this run has
     * ever met — and a lane count that was asked for is never derived from
     * this.
     */
    public function testAnAnswerThatIsNoCountIsTwoCores(): void
    {
        self::assertSame(2, Lanes::coresFrom(null, null));
        self::assertSame(2, Lanes::coresFrom('0', null));
        self::assertSame(2, Lanes::coresFrom('plenty', null));
        self::assertSame(2, Lanes::coresFrom('', ''));
    }

    public function testWhereTheFirstCannotBeReadTheSecondIsTaken(): void
    {
        self::assertSame(8, Lanes::coresFrom('plenty', '8'));
    }

    /**
     * **The heaviest shard starts first**, or it starts in the last wave and
     * adds its whole length to the run: measured on 29.12.2026 the dearest
     * test file alone cost 61.5 s of a run whose shards averaged 33.7 s.
     */
    public function testTheHeaviestShardComesFirst(): void
    {
        self::assertSame([2, 1, 3], Lanes::heaviestFirst(
            [['a.php'], ['b.php', 'c.php'], ['d.php']],
            ['a.php' => 100, 'b.php' => 90, 'c.php' => 90, 'd.php' => 50],
        ));
    }

    /**
     * Ties by number, so that two machines hand out the same order.
     */
    public function testShardsOfOneWeightKeepTheirOrder(): void
    {
        self::assertSame([1, 2, 3], Lanes::heaviestFirst(
            [['a.php'], ['b.php'], ['c.php']],
            ['a.php' => 10, 'b.php' => 10, 'c.php' => 10],
        ));
    }

    /**
     * A file no weight knows counts as nothing rather than as a guess: the
     * weights are what {@see \TestShards::weightsOf()} answers, and a shard
     * holding a file it does not know is a split from another table.
     *
     * **Nothing rather than one**, and the second shape is what says so: with
     * a file apiece, a shard of two unknown files outweighs a shard of one
     * known second. Found on 29.12.2026 in the probe round, where the first
     * shape alone let `?? 1` live.
     */
    public function testAFileNoWeightKnowsWeighsNothing(): void
    {
        self::assertSame([2, 1], Lanes::heaviestFirst(
            [['a.php'], ['b.php']],
            ['b.php' => 10],
        ));

        self::assertSame([2, 1], Lanes::heaviestFirst(
            [['a.php', 'b.php'], ['c.php']],
            ['c.php' => 1],
        ), 'Two files nobody knows weigh nothing, not one apiece.');

        // Nothing is also what a shard with no files at all weighs, and that
        // pair is what says nothing rather than less than nothing: a split
        // with fewer test files than shards hands one over empty.
        self::assertSame([1, 2], Lanes::heaviestFirst([['a.php'], []], []));
    }

    public function testOnOneLaneTheJobsRunOneAfterAnother(): void
    {
        $started = [];
        $status = Lanes::run(
            [3, 1, 2],
            1,
            static function (int $job) use (&$started): string {
                $started[] = $job;

                return 'handle-' . $job;
            },
            static function (array $handles): array {
                self::assertCount(1, $handles, 'One lane runs one job at a time.');

                return [array_shift($handles), 0];
            },
        );

        self::assertSame(0, $status);
        self::assertSame([3, 1, 2], $started);
    }

    /**
     * **And every one of them is waited for.** Found on 29.12.2026 in the probe
     * round: with the lanes left out of the condition that keeps the rounds
     * going, a run ends as soon as its queue is empty and leaves whatever is
     * still running to itself — green in every case here, and in the script a
     * parent that walks away while its children are still measuring, so the
     * shard reports would be folded half written.
     */
    public function testMoreLanesThanJobsStartsEveryJobAtOnce(): void
    {
        $running = 0;
        $most = 0;

        $status = Lanes::run(
            [1, 2, 3],
            8,
            static function (int $job) use (&$running, &$most): string {
                ++$running;
                $most = max($most, $running);

                return 'handle-' . $job;
            },
            static function (array $handles) use (&$running): array {
                --$running;

                // **A list, not what is left of one.** The handles still in
                // their lanes are numbered from nothing again after each
                // wait, because this run promises a list and a caller may
                // read the first of it.
                self::assertArrayHasKey(0, $handles, 'The handles arrive as a list.');

                return [array_shift($handles), 0];
            },
        );

        self::assertSame(0, $status);
        self::assertSame(3, $most);
        self::assertSame(0, $running, 'No lane is left running when the run answers.');
    }

    /**
     * **A failure starts nothing more and still waits for what is running.** A
     * shard that is already measuring has written parts a later run would
     * otherwise have to clean up, and the first code that was not zero is the
     * one the run answers — the one a reader will look for.
     */
    public function testAFailureStartsNothingMoreAndIsTheAnswer(): void
    {
        $started = [];

        $status = Lanes::run(
            [1, 2, 3, 4],
            2,
            static function (int $job) use (&$started): int {
                $started[] = $job;

                return $job;
            },
            static function (array $handles): array {
                // **Never asked about nothing**, and that is what keeps the
                // list of handles a list with something in it: a failure stops
                // the filling, so the round after the lanes empty is a round
                // this run does not take.
                self::assertNotSame([], $handles, 'A wait is never asked about nothing.');

                $first = array_shift($handles);

                return [$first, $first === 1 ? 7 : 0];
            },
        );

        self::assertSame(7, $status);
        self::assertSame([1, 2], $started, 'The two that were running, and nothing after them.');
    }

    public function testTheFirstFailureIsTheOneAnswered(): void
    {
        $status = Lanes::run(
            [1, 2],
            2,
            static fn (int $job): int => $job,
            static function (array $handles): array {
                $first = array_shift($handles);

                return [$first, $first === 1 ? 7 : 9];
            },
        );

        self::assertSame(7, $status);
    }

    public function testNoJobsIsNothingStartedAndNothingWrong(): void
    {
        $status = Lanes::run(
            [],
            4,
            static fn (int $job): int => self::fail('Nothing is started where there is no job.'),
            static fn (array $handles): array => self::fail('Nothing is waited for either.'),
        );

        self::assertSame(0, $status);
    }

    public function testThereHasToBeALaneToRunOn(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Lanes::run([1], 0, static fn (int $job): int => $job, static fn (array $handles): array => [1, 0]);
    }

    /**
     * **A wait has to take a job out of the lanes, and this case is here
     * because nothing else could see it.** Found on 29.12.2026 in the probe
     * round: a wait that answers a handle the lanes do not hold leaves every
     * lane as full as it was, and the schedule then asks again, for ever. A
     * run that never ends is a run no assertion can tell from a run that is
     * merely slow — so it is refused at the first round that took nothing out,
     * rather than left to a timeout somewhere above.
     */
    public function testAWaitThatAnswersAHandleItWasNeverGivenIsRefused(): void
    {
        $waits = 0;

        $this->expectException(LogicException::class);

        Lanes::run(
            [1],
            1,
            static fn (int $job): int => $job,
            static function (array $handles) use (&$waits): array {
                // **Counted, because the refusal is what keeps this case
                // finite.** Without it the lanes stay as full as they were and
                // the schedule asks again for ever; a case that hangs says
                // nothing, so the second round fails this one outright. An
                // assertion of PHPUnit's is a `RuntimeException` and is not
                // caught by the expectation above.
                self::assertLessThan(2, $waits++, 'The first round that took nothing out is refused.');

                return [99, 0];
            },
        );
    }
}
