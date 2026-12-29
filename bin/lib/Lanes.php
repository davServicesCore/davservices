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

/**
 * How many shards of the coverage run go beside one another, in which order,
 * and what happens when one of them fails.
 *
 * **Measured on 29.12.2026** on the tree this was written for: 319 test
 * files, a process each, **1090 s on the wall** and 1077.4 s added up from the
 * clock each file carries. The two are the same clock — a file's figure is
 * taken around its whole process and counts that process starting — so the
 * thirteen seconds between them are the folding of the parts and nothing else.
 * All of it ran in a row, on a machine that answers 24 cores, while CI gives
 * the same 32 shards a job each and is done in a little over three minutes.
 *
 * 📌 **An earlier reading of the same run was wrong and is corrected here**: it
 * put six of the eighteen minutes down to starting processes, on the assumption
 * that the per-file clock measured only the measuring. It does not, and a sum
 * that comes within thirteen seconds of the wall says so.
 *
 * **A lane is a shard and not a test file.** A process to a test file is
 * already there for a measured reason — Xdebug slows down the longer a process
 * has been measuring, 54 s with a process each against 113 s in one, see
 * bin/coverage-shard.php — and everything a shard does for itself stays as it
 * is: the retry after Xdebug's collector crashes, the fold of its parts, the
 * costs written after each file. A lane runs a child that does exactly what a
 * CI job does.
 *
 * **The deciding lives here rather than in the script** because bin/lib is
 * measured like src, and a schedule nobody measures hands out what it happens
 * to hand out. The two callables of {@see self::run()} keep every process in
 * the script: `$start` answers a handle of any kind, and `$harvest` waits for
 * the first of the handles it is given to finish.
 *
 * @license Apache-2.0
 */
final class Lanes
{
    /**
     * One core is left to the shell that watches the run.
     *
     * A machine with every core measuring answers nothing while it does, and
     * the run has to be readable as it goes.
     */
    public const KEPT_FOR_THE_SHELL = 1;

    /** The word for as many lanes as this machine can give. */
    public const AS_MANY_AS_IT_CAN = 'auto';

    /**
     * What to assume where nothing says how many cores there are.
     *
     * **Two rather than one**, because a machine that cannot say still has
     * more than one in every case this run has met — and a count that was
     * asked for is never derived from this.
     */
    public const CORES_WHERE_NOBODY_SAYS = 2;

    private const ARGUMENT = '--lanes=';

    /**
     * The lane count an argument list asks for, or nothing where none does.
     *
     * **An empty one is asked rather than absent**, so that `--lanes=` is
     * refused by {@see self::howMany()} instead of quietly becoming the count
     * of a run nobody asked for.
     *
     * @param list<string> $arguments
     */
    public static function asked(array $arguments): ?string
    {
        $asked = null;

        foreach ($arguments as $argument) {
            if (str_starts_with($argument, self::ARGUMENT)) {
                $asked = substr($argument, strlen(self::ARGUMENT));
            }
        }

        return $asked;
    }

    /**
     * How many lanes to run on.
     *
     * 📌 **Nothing asked is one lane.** CI runs one shard to a job and asks
     * for no lanes, and a run that quietly became parallel would change what
     * every measurement of it means.
     *
     * 📌 **A count that cannot be read is refused rather than rounded**, a
     * typo in a measuring run being the one thing a measuring run must not
     * answer.
     *
     * 📌 **More lanes than shards is a lane with nothing to do**, so the shard
     * count is the ceiling. The cores are not: whoever names a number knows
     * their machine.
     *
     * @throws InvalidArgumentException If the count cannot be read
     */
    public static function howMany(?string $asked, int $shards, int $cores): int
    {
        if ($asked === null) {
            return 1;
        }

        if ($asked === self::AS_MANY_AS_IT_CAN) {
            return max(1, min($shards, $cores - self::KEPT_FOR_THE_SHELL));
        }

        if (!self::isACount($asked)) {
            throw new InvalidArgumentException(sprintf(
                'A lane count is a whole number above zero or "%s", and "%s" is neither.',
                self::AS_MANY_AS_IT_CAN,
                $asked,
            ));
        }

        return min((int) $asked, $shards);
    }

    /**
     * How many cores this machine answers, out of what two systems say.
     *
     * Windows answers `NUMBER_OF_PROCESSORS` in the environment and the others
     * answer `nproc`, with a line break after it. The first of the two that
     * reads as a count is taken, so a machine that answers both is not asked
     * twice.
     */
    public static function coresFrom(?string $first, ?string $second): int
    {
        foreach ([$first, $second] as $answer) {
            $written = trim((string) $answer);

            if (self::isACount($written)) {
                return (int) $written;
            }
        }

        return self::CORES_WHERE_NOBODY_SAYS;
    }

    /**
     * The shard numbers with the heaviest first.
     *
     * **Or the heaviest starts in the last wave and adds its whole length to
     * the run**: measured on 29.12.2026 the dearest test file alone cost
     * 61.5 s where a shard averaged 33.7 s.
     *
     * Ties go by number, so that two machines hand out the same order. A file
     * no weight knows weighs nothing rather than a guess — the weights are
     * what {@see TestShards::weightsOf()} answers, and a shard holding a file
     * it does not know came out of another table.
     *
     * @param list<list<string>> $shards
     * @param array<string, int> $weights
     *
     * @return list<int>
     */
    public static function heaviestFirst(array $shards, array $weights): array
    {
        $carried = [];

        // **Added up in one go rather than piece by piece**, because a sum
        // that starts somewhere can start one lower and shift every shard
        // alike: measured on 29.12.2026, `$weight = 0` to `$weight = -1` is a
        // mutant no order can tell from the real thing.
        foreach ($shards as $index => $files) {
            $carried[] = [
                'number' => $index + 1,
                'weight' => array_sum(array_map(
                    static fn (string $file): int => $weights[$file] ?? 0,
                    $files,
                )),
            ];
        }

        usort(
            $carried,
            static fn (array $a, array $b): int => [$b['weight'], $a['number']] <=> [$a['weight'], $b['number']],
        );

        return array_map(static fn (array $shard): int => $shard['number'], $carried);
    }

    /**
     * Runs the jobs on at most that many lanes, and answers the first exit
     * code that was not zero.
     *
     * 📌 **A failure starts nothing more and still waits for what is
     * running.** A shard that is already measuring has written parts that a
     * later run would otherwise have to clean up, and the first code that was
     * not zero is the one a reader will look for.
     *
     * **A handle is of whatever kind the caller keeps** — a number, a resource,
     * an object — because nothing here looks inside one. It is only ever handed
     * back to `$harvest` and compared with the handles that came out of it, so
     * two handles that compare equal leave their lanes together: a caller gives
     * each job a handle of its own. `$harvest` is given at least one handle,
     * since a round that has none running is a round this never takes, and it
     * has to answer one of them.
     *
     * **The loop asks whether there is anything to do**, rather than running
     * for ever and leaving by the middle. Measured on 29.12.2026: with
     * `while (true)` the line after the loop is a branch nothing can reach, and
     * the coverage floor is 100 % of branches — the same trap as a `match` with
     * no `default`. Both ways out are taken now: the queue runs dry, or a
     * failure stops the filling and the lanes empty with jobs still queued.
     *
     * @param list<int> $jobs
     * @param callable(int): mixed $start Starts a job and answers its handle
     * @param callable(list<mixed>): array{mixed, int} $harvest Waits for the first of these to finish, never asked about nothing
     *
     * @throws InvalidArgumentException If there is no lane to run on
     * @throws LogicException If a wait answers a handle it was not given
     */
    public static function run(array $jobs, int $lanes, callable $start, callable $harvest): int
    {
        if ($lanes < 1) {
            throw new InvalidArgumentException('There has to be at least one lane to run on.');
        }

        $queue = $jobs;
        $running = [];
        $failed = 0;

        while ($running !== [] || ($failed === 0 && $queue !== [])) {
            while ($failed === 0 && count($running) < $lanes && $queue !== []) {
                $running[] = $start(array_shift($queue));
            }

            [$finished, $status] = $harvest($running);

            $left = array_values(array_filter(
                $running,
                static fn (mixed $handle): bool => $handle !== $finished,
            ));

            // **A wait has to take a job out of the lanes.** One that answers a
            // handle the lanes do not hold leaves every lane as full as it was,
            // and this loop would ask again, for ever — and a run that never
            // ends is a run nothing can tell from a run that is merely slow.
            if (count($left) === count($running)) {
                throw new LogicException('A wait has to answer one of the handles it was given.');
            }

            $running = $left;

            // The first code that was not zero stays: a later zero cannot talk
            // it away, and a later failure is a second finding and not this
            // one.
            if ($failed === 0) {
                $failed = $status;
            }
        }

        return $failed;
    }

    /**
     * Whether a written answer is a whole number above zero.
     */
    private static function isACount(string $written): bool
    {
        return ctype_digit($written) && (int) $written > 0;
    }
}
