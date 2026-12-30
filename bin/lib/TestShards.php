<?php

/*
 * This file is part of davServices.
 *
 * (c) Felix Böck <https://dav.services>
 *
 * Licensed under the Apache License, Version 2.0.
 * For the full copyright and license information, see the LICENSE file.
 */

/**
 * Splits the test suite into shards for the coverage run, each of a shard's
 * test files in a process of its own.
 *
 * Xdebug's branch check makes every call of a measured function slower the
 * more calls the process has made before, and stopping the coverage does not
 * reset it. One process for the whole suite therefore costs time that grows
 * with the square of the suite: on 05.10.2026 the same 263 tests took 7.7 s on
 * their own and 62.7 s at the end of the full run. A process starts from zero,
 * so what is measured in one is kept small.
 *
 * ## A shard is a job, and a process is one test file
 *
 * **The accumulation does not stop at the shard**, and that was measured
 * rather than reasoned. On 01.12.2026 the twelve test files of the slowest
 * shard took 54 s with a process each and **113 s** in one, and the order only
 * decided who paid for it: the file that ran first cost what it costs on its
 * own, while the same case cost 1.55 s in first place and 15.4 s in fifth.
 * Over the whole suite the slowest shard fell from 108 s to 58 s and the
 * twenty together from 672 s to 533 s.
 *
 * So a shard is what one CI job takes on, and a shard's cost is the sum of its
 * files and nothing besides — measured on the run of 07.12.2026, a place costs
 * what its files cost to within +0.995 over nineteen places, with the totals
 * 1.6% apart. A slow job is therefore a job with slow files in it.
 *
 * **And what a file costs is measured rather than guessed at.** The file size
 * of a test used to stand in for it, on the grounds that it needs nothing but
 * the checkout. It needed nothing and said little: it predicts the real cost
 * at +0.61 and is wrong by up to a factor of 66. Every coverage run now writes
 * down what each test file cost it ({@see self::costsOf()}), those figures are
 * kept in tests/.config/coverage-cost.json, and {@see self::weightsFor()}
 * packs by them. Measured on the CI table of 07.12.2026, the slowest place
 * falls from 29.1 s to 17.7 s and the spread of the nineteen from 2.4-fold to
 * 1.1-fold.
 *
 * ## And the collector's crash had company for a trigger
 *
 * Xdebug bug 2252, open since March 2024, segfaults the branch collector on
 * this suite. One test file was measured to crash as soon as anything shared
 * its process, and used to be given a shard to itself. Twenty runs each on
 * Linux with Xdebug 3.4.7 on 24.11.2026:
 *
 * | One process held | Crashed |
 * |---|---|
 * | `FreeBusyQueryTest` alone | **0 of 20** |
 * | it + `SchedulingMessageTest` | 1 of 20 |
 * | it + `SchedulingCancelTest` | **13 of 20** |
 * | it + six others | **6 of 20** |
 * | it + twelve others | **10 of 20** |
 * | `SchedulingCancelTest` alone | 0 of 20 |
 * | every process it was not in | 0 of 20 |
 *
 * **Alone is the state every test file is in now**, so the rule that kept that
 * one apart went with the process it was about: a shard held open for one file
 * would buy a wasted job and nothing else. {@see self::ATTEMPTS} is what is
 * left to carry the bug, and it repeats one file rather than twelve.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

final class TestShards
{
    /**
     * How many milliseconds of measuring one shard takes on.
     *
     * This is the trade between how many CI jobs there are and how long the
     * slowest one takes, and since 07.12.2026 it is stated in the unit it is
     * about. It used to be 200 000 bytes of test code, which was the same
     * trade through a proxy: measured over all 230 files, a file's size
     * predicts what it costs to measure at +0.61, and the conversion spans a
     * factor of 66 — from 27.5 to 1801.3 ms per 1000 bytes.
     *
     * **It is a target and not a bound.** A test file cannot be split, so a
     * shard holding one that costs more than this costs more than this: in CI
     * on 07.12.2026 `VObject/TimeZone/DefinitionTest.php` alone measured
     * 17.679 s. The floor of any packing whatever is
     * `max(dearest file, sum / shards)`, and 17 000 is chosen so that the
     * suite of that day falls into nineteen shards, which is where it was.
     */
    public const MILLISECONDS_PER_SHARD = 17_000;

    /**
     * What a kilobyte of test code costs to measure, for want of a
     * measurement.
     *
     * The median over all 230 test files of the coverage run of 07.12.2026 was
     * 81 ms per 1000 bytes. It is used only where there is no table at all —
     * {@see self::weightsFor()} says why that case has to stay open — and it
     * is a poor estimate by construction: the same measurement puts the tenth
     * percentile at 48.6 and the ninetieth at 182.7.
     */
    public const MILLISECONDS_PER_KILOBYTE = 81;

    /**
     * How many milliseconds a whole CI run may take.
     *
     * **Fifteen minutes, and this constant is where that comes from.** It is
     * a standing instruction for this repository, given on 19.11.2026 after a
     * run had grown to 1 h 16 m: a whole run stays under fifteen minutes, as
     * a ceiling rather than a target, and for the run as a whole rather than
     * the average of its jobs.
     *
     * It is **not** a numbered requirement, and was written as "R-QS-32" in
     * nine places until 30.12.2026. `docs/requirements.md` carries "Status:
     * normativ" and its R-QS list ends at R-QS-31; the identifier register of
     * 12.11.2026 counts fifteen `R-QS` requirements, which is what that
     * document holds. An identifier a reader cannot resolve in the document
     * they were shipped is worse than no identifier: it reads as a citation
     * and answers nothing. So the bound is cited from here, where it can be
     * read.
     *
     * **A single test file recorded at this or more was not measured, it was
     * mis-timed.** On 08.12.2026 `hrtime()` on a Windows machine put
     * `CardDav/Filter/PropFilterTest.php` at 61 122 259 ms — seventeen hours —
     * for a process the run visibly left behind within seconds, and PHPUnit's
     * own clock agreed with it, so the jump is the platform counter's and not
     * one reader's.
     *
     * **Such a figure cannot be packed by.** {@see self::countFor()} asks for
     * `ceil(sum / budget)` shards, so that one entry turned nineteen CI jobs
     * into two hundred and thirty: as many as there are test files, which is
     * where the count is capped. The number of jobs is not the kind of thing
     * that may go wrong quietly.
     *
     * **The bound is the whole run's own rather than a guess at a slow file.**
     * A run stays *under* fifteen minutes, so this much for one test file is
     * refused whichever way it came about: a broken clock is not a
     * measurement, and a test file that honestly cost this much would break
     * the bound on its own and has to be read about rather than packed
     * around.
     *
     * It is checked where the table is read rather than where it is written,
     * because the committed table is pasted in by hand from a run's artefact,
     * and because bin/coverage-shard.php lies outside both the coverage floor
     * and the mutation scope, where a guard is a guard nobody has tested.
     */
    public const MILLISECONDS_PER_RUN = 900_000;

    /**
     * How many times a shard whose collector crashed is tried.
     *
     * **Not because the crash is a coin toss** — that was measured and found
     * wrong. Over eight jobs between 23. and 25.10.2026 the attempts read 0 of
     * 1, 2 of 2, 1 of 2, 0, 2 of 2, 0, 1 of 1 and **5 of 5**: a job that
     * crashes tends to crash every time, so retrying inside one buys only the
     * rare mixed job. It is kept because that job happened once and an attempt
     * costs well under half a minute, not because it makes a crashing job
     * pass.
     *
     * **What a crashing job needed was the trigger gone.** Xdebug's branch
     * coverage segfaulted inside one report's tests at a different test each
     * time — 74, 104, 104, 102, 102 of the same shard — which ruled out a
     * fixed test and pointed at the code every one of them drives.
     * {@see \DavServices\Sync\Report\SyncCollection::membersUnder()} was a
     * generator that both yielded and delegated with `yield from` in one
     * frame; written as a worklist it stopped. Two hypotheses fell on the way:
     * the version (3.4.7 crashes as 3.5.3 did, only less often) and the
     * closure seam the bug report pointed at (an interface changed nothing).
     *
     * **The same shape turned up a second time**, and this is what it looks
     * like from the outside: on 18.11.2026 shard 14 crashed five attempts of
     * five, and narrowing it down left one test file that crashes on its own
     * in a second.
     * {@see \DavServices\Plugin\Scheduling::objectsUnder()} was a generator
     * that yielded and delegated to itself in one frame, exactly as
     * `membersUnder()` had been. Measured on that one file rather than argued:
     * nine crashes in twenty runs before, none in twenty after.
     *
     * **A flaky crash is not bisectable, which cost a wrong answer first.**
     * One run of each of five commits read like a clean bisect and meant
     * nothing — at that rate a single pass is a coin, and the branch head
     * passed while the merge of the same content crashed. The first step with
     * a crash like this is to measure its rate, not to halve the history.
     *
     * **And the shape alone is not enough to fall over.** Three generators
     * carry it and were cleared — `CalendarQuery::matchesUnder()`,
     * `FreeBusyQuery::objectsUnder()` and `AddressBookQuery::matchesUnder()`,
     * none of which crashed in twelve runs each, so they were left alone. A
     * resemblance is not a reproducer.
     *
     * `Serializer::lines()` was on that list and is not on this one: it
     * delegates and no longer yields in the same frame, so it does not carry
     * the shape at all.
     *
     * ## What twenty runs each said on 24.11.2026
     *
     * Measured with `bin/measure-crash-rate.php` on Linux, which exists
     * because none of this can be measured on Windows: the pair below went
     * twelve runs there without a murmur.
     *
     * | Target | Xdebug | Crashed |
     * |---|---|---|
     * | shard 4, all 13 files | 3.4.7 | 18 of 20 |
     * | shard 4, all 13 files | 3.4.0 | 13 of 20 |
     * | files 1-6 | 3.4.7 | 16 of 20 |
     * | files 7-13 | 3.4.7 | **0 of 20** |
     * | files 1-3 | 3.4.7 | 18 of 20 |
     * | file 1, `SchedulingMessageTest` | 3.4.7 | **0 of 20** |
     * | file 2, `CompFilterTest` | 3.4.7 | **0 of 20** |
     * | file 3, `FreeBusyQueryTest` | 3.4.7 | **0 of 20** |
     * | files 1+2 | 3.4.7 | **0 of 20** |
     * | files 1+3 | 3.4.7 | 1 of 20 |
     * | **files 2+3** | 3.4.7 | **14 of 20** |
     *
     * **So there is a reproducer, and it is a pair rather than a file.**
     * `4:2-3` crashes about seven runs in ten in some three minutes, and
     * fourteen of the eighteen whole-shard crashes were SIGSEGV at exactly 63
     * of 258 tests — the same point every time, which is the opposite of the
     * moving point that ruled out a fixed test above.
     *
     * ## Three explanations fell against it
     *
     * **More attempts.** See ATTEMPTS: measured not to help, and the new rate
     * makes it worse rather than better.
     *
     * **A smaller shard.** Two files crash as often as thirteen, so splitting
     * would move the pair rather than break it. The file-size cost model is
     * still wrong, and still about how long a measurement takes.
     *
     * **Two carriers of the shape in one process.** The pair drives
     * {@see \DavServices\VObject\Recur\ObjectSet::instances()} and
     * `FreeBusyQuery::objectsUnder()`, one carrier each, which read like an
     * answer. Taking the shape out of the first left the pair at 15 of 20 and
     * the whole shard at 14 of 20 — no cure, and the experiment was taken
     * back rather than kept as a false explanation.
     *
     * **What is still the list to try**, now against a reproducer rather than
     * a resemblance: the other carrier of the pair, the two that remain
     * untested at all ({@see \DavServices\CalDav\Expander::instancesIn()}
     * and `CalendarQuery::matchesUnder()`), and halving the tests inside the
     * two files.
     *
     * **This is a flaky instrument, not a flaky measurement.** Every attempt
     * that finishes gives the same figures, and a shard whose *tests* fail
     * exits 1 or 2, is no crash, and is not tried again. The cure is upstream:
     * Xdebug bug 2252, open since March 2024.
     *
     * **Raising it was weighed again on 24.11.2026 and rejected.** Shard 4
     * crashed five of five on main while the same tree's pull request run
     * crashed once and passed, which looks like a coin and is not one: the
     * eight jobs above were measured, and a job that crashes tends to crash
     * every time. More attempts buy the rare mixed job a second time over,
     * not a crashing job. What a crashing job needs is still the trigger
     * gone, and what that needs is a reproducer — which is what
     * `bin/measure-crash-rate.php` is for.
     *
     * **And on 01.12.2026 the trigger went**, every test file having a process
     * to itself: the pair that reproduced the crash can no longer share one,
     * and `4:2-3` is now two processes rather than a target. An attempt
     * accordingly repeats one file rather than twelve. The retry stays because
     * the bug is upstream and unfixed, not because anything here cures it.
     *
     * ## And on 25.12.2026 a file found a trigger on its own
     *
     * `CalDav/Report/FreeBusyQueryTest.php`, which crashed **0 of 20** runs
     * alone in the table above, crashed **5 of 5** on two runs of one commit
     * and 5 of 5 again on the chunk after it — fifteen attempts, not one
     * report written. Eleven pushes before it were green.
     *
     * **It was narrowed down by taking one file of that commit back at a
     * time**, which is what this bug allows and bisecting the history does
     * not: with `Xml\Reader` as it stood before the commit, the file
     * measured; with `Xml\Writer` as it stood before it, the file measured;
     * with both as the commit left them, it crashed. So the trigger is a pair
     * again — and this time the two halves are not both generators. One is a
     * reader that began carrying a prefix off the document, the other a writer
     * that began folding those prefixes together while walking the tree.
     *
     * **The cure was the shape a third time.**
     * {@see \DavServices\CalDav\Report\FreeBusyQuery::objectsUnder()} is
     * the carrier that pair drives, and it is one of the three the table above
     * cleared on twelve runs each. Written as a worklist it measured in
     * 2389 ms where the same tree had crashed ten of ten. Taking the recursion
     * out of the writer's own walk instead was measured first and left the
     * file crashing 5 of 5, so what matters is the carrier rather than
     * whatever else is in the process with it.
     *
     * **What that costs in confidence is worth saying.** The cure rests on
     * one clean measurement against fifteen crashes, not on twenty of each:
     * `bin/measure-crash-rate.php` is what would make it twenty, and the runs
     * since have been taken as the rest. **A clearance is not a cure** — the
     * shape sat dormant in that generator for five weeks and three live
     * carriers are left, so the next crash is likely to be the next one of
     * them rather than something new.
     */
    public const ATTEMPTS = 5;

    /**
     * Whether a shard's process crashed rather than failed.
     *
     * **This is for the collector falling over and for nothing else.** A shard
     * whose tests fail exits 1 or 2, fails on the first attempt and stays
     * failed, because a real failure repeats.
     *
     * ## Why a set of signals rather than a list of the ones seen
     *
     * This rule was written three times, and each time a run brought a
     * signature it did not know: SIGSEGV on 23.10.2026, SIGABRT the same day
     * after `double free or corruption (out)`, and SIGBUS on 25.10.2026 in the
     * nightly. Each time the identical crash came back as an ordinary failure
     * because the number was not on the list. Keeping a list of what has
     * happened is a rule that is wrong until the next time.
     *
     * So the rule is the **closed** set POSIX already defines: the signals
     * that say a process was killed by a fault **in itself**, each of which
     * dumps core. There are five — SIGILL, SIGABRT, SIGBUS, SIGFPE and
     * SIGSEGV — and a shell reports a child killed by one as 128 plus its
     * number. Heap corruption inside an extension can surface as any of them,
     * which is exactly what has been seen.
     *
     * **A process somebody stopped is still not a crash.** SIGTERM, SIGINT and
     * SIGKILL are deliberately outside the set: a stopped run stops part way
     * and running it again would fight whoever stopped it.
     *
     * **And Windows has no signals**, so the equivalents are the status codes
     * for the two faults this bug produces — an access violation and heap
     * corruption — which `passthru` hands back as signed ints. This project is
     * measured in CI on Linux and written on Windows, so a rule that knew only
     * the POSIX side would be dead exactly where somebody is watching it
     * happen.
     *
     * @param int $status What `passthru` gave back
     */
    public static function crashed(int $status): bool
    {
        // SIGILL, SIGABRT, SIGBUS, SIGFPE, SIGSEGV — the faults that dump
        // core, as a shell reports them.
        if (in_array($status, [128 + 4, 128 + 6, 128 + 7, 128 + 8, 128 + 11], true)) {
            return true;
        }

        // 0xC0000005 and 0xC0000374: the access violation and heap corruption
        // Windows reports in place of them.
        return $status === -1073741819 || $status === -1073740940;
    }

    /**
     * Whether a crashed attempt nonetheless left the report it was asked for.
     *
     * **A shard that crashed on the way out has still done its work.** The run
     * named above wrote `Generating code coverage report in PHP format ...
     * done` before it aborted: the tests had passed and the measurement was on
     * disc. Running it again would measure the same thing a second time and
     * stand the same chance of crashing again — which is what happened on the
     * attempt before, where the retry fired and the collector fell over once
     * more.
     *
     * So the report decides, and it has to be **this attempt's**. PHPUnit
     * writes it at the end of a run, so a file left by an earlier attempt would
     * otherwise vouch for a run that never finished.
     *
     * **An empty file is no report.** A crash *during* the write leaves one,
     * and taking it would hand the merge something it cannot read.
     * bin/merge-coverage.php refuses anything that is not a
     * `CodeCoverage` by name, so the worst case is a loud failure rather than a
     * quiet gap — but there is no reason to walk into it.
     *
     * @param string $report Where the shard was told to write it
     * @param int $startedAt When the attempt began, as `time()` gives it
     */
    public static function reportSurvived(string $report, int $startedAt): bool
    {
        if (!is_file($report)) {
            return false;
        }

        clearstatcache(true, $report);

        // At or after the second the attempt began: a run that takes under a
        // second would otherwise look as though somebody else had written its
        // report.
        return filesize($report) > 0 && filemtime($report) >= $startedAt;
    }

    /**
     * @return array<string, int> Size in bytes of every *Test.php below $dir,
     *                            keyed by its path relative to $dir, sorted.
     */
    public static function testFiles(string $dir): array
    {
        $root = realpath($dir);

        if ($root === false) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        // **The key is the path, so nothing here has to ask what the walk
        // handed over.** `RecursiveDirectoryIterator` keys every entry by its
        // pathname, and asking whether that is a string is a question with an
        // answer. Taking the value instead meant proving to the analyser that
        // it is an `SplFileInfo` — a line of code no test could ever tell
        // apart from `true`, because the walk hands over nothing else.
        foreach ($iterator as $path => $entry) {
            if (!is_string($path) || !str_ends_with($path, 'Test.php')) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
            $files[$relative] = (int) filesize($path);
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * What this project's suite weighs, file by file, as every job must see it.
     *
     * **Named in one place, because every job has to agree.** A shard works
     * the split out for itself from the checkout alone, so where the suite is
     * and where its measurements are kept are facts about this project rather
     * than about a caller — five commands used to repeat the first of them.
     *
     * @param string $root The project's own directory
     *
     * @return array<string, int> Milliseconds, keyed by each test file's path
     *                            below tests/unit, sorted
     */
    public static function weightsOf(string $root): array
    {
        return self::weightsFor(
            self::testFiles($root . '/tests/unit'),
            self::costsRecorded($root . '/tests/.config/coverage-cost.json'),
        );
    }

    /**
     * What each test file weighs: what it was measured at, where that is known.
     *
     * **This is the whole of the packing's knowledge.** {@see self::split()}
     * gives the heaviest file to the lightest shard, and until 07.12.2026
     * "heaviest" meant bytes of test code. Measured on the run of that day,
     * that proxy predicts the real cost at +0.61 and is wrong by up to a
     * factor of 66 — and the error is structural rather than noise:
     * `Backend/MemoryPropertyStorageTest.php` is 604 bytes and costs 1.088 s,
     * because it inherits twenty cases from a contract, and a file's size
     * cannot see an inherited case.
     *
     * **A test file nobody has measured weighs what all but the dearest tenth
     * come in under**, and the asymmetry is the argument rather than the
     * typical case: guessing low puts an expensive newcomer onto the shard
     * that is already the slowest, which is the failure this packing exists to
     * fix, while guessing high costs that one shard a little other work. Not
     * the dearest file either — that is 17.7 s here, and one unmeasured file
     * would fill a shard on its own. Every coverage run rewrites the table, so
     * a guess is temporary by construction.
     *
     * **With no table at all the sizes are used**, at
     * {@see self::MILLISECONDS_PER_KILOBYTE}. That is not a second packing but
     * a worse estimate of the same quantity, and it is here for the one case
     * that would otherwise have no way out: the table is written **by** a
     * coverage run, so a tree that has lost it has to be able to run one in
     * order to get it back. A split that refused to start would be a deadlock.
     *
     * **And it is this suite that decides what there is.** A measurement for a
     * file the suite no longer holds is passed over: a weight for a file no
     * shard runs would buy a shard a budget it never spends.
     *
     * @param array<string, int> $sizes Bytes, keyed by path
     * @param array<string, int> $costs Milliseconds, keyed by path
     *
     * @return array<string, int>
     */
    public static function weightsFor(array $sizes, array $costs): array
    {
        $weights = [];

        if ($costs === []) {
            foreach ($sizes as $file => $size) {
                $weights[$file] = intdiv($size * self::MILLISECONDS_PER_KILOBYTE, 1000);
            }

            return $weights;
        }

        $guess = self::dearerThanATenth($costs);

        foreach (array_keys($sizes) as $file) {
            $weights[$file] = $costs[$file] ?? $guess;
        }

        return $weights;
    }

    /**
     * The figure that all but the dearest tenth of the measured files come in
     * under.
     *
     * @param non-empty-array<string, int> $costs
     */
    private static function dearerThanATenth(array $costs): int
    {
        // `rsort` discards the keys itself, so there is nothing to take the
        // values of first.
        rsort($costs);

        // **A slice of one, summed, is that one** — and a sum needs no proof
        // that the slice is not empty, where an index would need one that no
        // test could tell from `true`. As many files are dearer than this
        // figure as a tenth of the suite, and there is always at least one
        // left to take, because a tenth of a list is shorter than the list.
        return array_sum(array_slice($costs, intdiv(count($costs), 10), 1));
    }

    /**
     * The measurements this project has recorded, where it has recorded any.
     *
     * **Nothing recorded is an answer rather than a failure**, for the reason
     * {@see self::weightsFor()} gives. Anything else in the file is refused by
     * the rule that refuses a shard's own figures, and by name.
     *
     * @throws InvalidArgumentException If the file holds something that is no
     *                                  measurement
     *
     * @return array<string, int>
     */
    public static function costsRecorded(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }

        return self::measurementsIn($file);
    }

    /**
     * @param array<string, int> $weights
     */
    public static function countFor(array $weights, int $millisecondsPerShard = self::MILLISECONDS_PER_SHARD): int
    {
        if ($millisecondsPerShard < 1) {
            throw new InvalidArgumentException('A shard has to take on at least one millisecond.');
        }

        return max(1, min((int) ceil(array_sum($weights) / $millisecondsPerShard), count($weights)));
    }

    /**
     * Hands out the heaviest file first, always to the lightest shard so far.
     *
     * Ties are broken by path and by shard number, so every machine arrives at
     * the same split — each shard works it out for itself.
     *
     * @param array<string, int> $weights
     *
     * @return list<list<string>>
     */
    public static function split(array $weights, int $count): array
    {
        if ($count < 1) {
            throw new InvalidArgumentException('There has to be at least one shard.');
        }

        $files = [];

        foreach ($weights as $file => $weight) {
            $files[] = ['file' => $file, 'weight' => $weight];
        }

        usort($files, static fn (array $a, array $b): int => [$b['weight'], $a['file']] <=> [$a['weight'], $b['file']]);

        $shards = array_fill(0, $count, []);
        $carried = array_fill(0, $count, 0);

        foreach ($files as $file) {
            $lightest = self::lightest($carried);
            $shards[$lightest][] = $file['file'];
            $carried[$lightest] = ($carried[$lightest] ?? 0) + $file['weight'];
        }

        return $shards;
    }

    /**
     * Where a shard keeps the reports of its own test files.
     *
     * **Below the shard reports, never beside them.** bin/merge-coverage.php
     * counts the `*.cov` files of the coverage directory against the number of
     * shards, so a part that landed there would be merged as a shard of its
     * own — or make up for one whose report went missing, which is the very
     * thing that count is there to catch.
     */
    public static function partsOf(string $directory, int $shard): string
    {
        return $directory . '/parts/shard-' . $shard;
    }

    /**
     * Where the report of one test file of a shard goes.
     *
     * **Named after the test file rather than after its place in the shard.**
     * A place moves whenever the packing changes — {@see self::filesFor()}
     * carries the afternoon that cost — and a part that says which file wrote
     * it is a part somebody can read.
     *
     * Since 07.12.2026 the packing is by measured cost rather than by file
     * size, so a DocBlock no longer moves anything; what moves a place now is
     * a fresh table of measurements, which is rarer and visible in a diff.
     *
     * Only the forward slash is flattened, because that is the only separator
     * a name here can carry: {@see self::testFiles()} turns the walk's
     * backslashes into forward ones before anything else sees them.
     */
    public static function partOf(string $directory, int $shard, string $file): string
    {
        return self::partsOf($directory, $shard) . '/' . str_replace('/', '-', $file) . '.cov';
    }

    /**
     * Where a shard writes what each of its test files cost to measure.
     *
     * **Beside the shard's report, because that is what travels.** A CI job
     * hands on an artefact per shard, and a figure that stayed in the job's
     * log would have to be read out of nineteen logs by hand.
     *
     * **And deliberately not a `*.cov`.** bin/merge-coverage.php counts the
     * reports of this directory against the number of shards, so a second
     * file per shard that looked like a report would be merged as a shard of
     * its own — or make up for one whose report went missing, which is the
     * very thing that count is there to catch.
     *
     * ## Why the run has to measure this at all
     *
     * What a test file costs under path coverage is neither its size nor its
     * plain run time. Measured over all 229 files of the suite on
     * 01.12.2026, its bytes predict its coverage cost at +0.58 and its run
     * time without coverage at +0.14 — so packing by size packed by a weak
     * proxy, and the plain run time is no proxy at all.
     *
     * The one figure that is not a proxy is the one a coverage run takes
     * while it is making the measurement, and this run already gives every
     * test file a process of its own. So it writes down what each cost, and
     * {@see self::weightsFor()} has packed by it since 07.12.2026.
     */
    public static function costsOf(string $directory, int $shard): string
    {
        return $directory . '/costs-' . $shard . '.json';
    }

    /**
     * Writes what a shard measured, keyed by test file and sorted by path.
     *
     * **Sorted because this is a file somebody reads and compares with the
     * last one.** The order a shard runs its files in follows the packing,
     * which moves whenever any test file changes size — written in that
     * order, the figures would show a fresh diff on every reshuffle and say
     * nothing about what actually got slower.
     *
     * **Keyed by the path rather than by the part's name.** A part is named
     * after its test file with the separators flattened
     * ({@see self::partOf()}), and that name cannot be turned back into a
     * path: a directory or file holding a `-` would come back as two.
     *
     * @param array<string, int> $costs Milliseconds, keyed by each test
     *                                  file's path below tests/unit
     */
    public static function writeCosts(string $directory, int $shard, array $costs): void
    {
        file_put_contents(self::costsOf($directory, $shard), self::asTable($costs));
    }

    /**
     * The table a shard writes and the fold hands on, as text.
     *
     * **Named once, because two commands write it**: a shard writes its own
     * and bin/test-costs.php writes the whole suite's. Two places encoding
     * the same thing is two places for the flags below to differ.
     *
     * **Sorted by path**, for the reason {@see self::writeCosts()} gives.
     * **One entry to a line**, so a line of the diff is one test file.
     * **And the separators unescaped**, because JSON escapes a forward slash
     * by default and every key here is a path: a table nobody can read is a
     * table nobody will compare with the last one.
     *
     * Nothing measured still gives a table, and an object rather than an
     * empty list — the shape does not depend on how much was measured.
     *
     * @param array<string, int> $costs Milliseconds, keyed by each test
     *                                  file's path below tests/unit
     */
    public static function asTable(array $costs): string
    {
        ksort($costs, SORT_STRING);

        $flags = JSON_PRETTY_PRINT | JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        return json_encode($costs, $flags) . "\n";
    }

    /**
     * What every shard of this directory measured, folded into one.
     *
     * A job measures one shard and never sees another, so the figures arrive
     * in as many files as there are shards and the packing needs the whole
     * suite in front of it.
     *
     * **Nothing measured is an answer, not a failure.** The first run after
     * this was written has measured nothing yet, and a fold that refused to
     * start would leave no way to take the first measurement.
     *
     * @throws InvalidArgumentException If two shards measured one test file,
     *                                  or a file holds something that is no
     *                                  measurement
     *
     * @return array<string, int>
     */
    public static function costsIn(string $directory): array
    {
        $costs = [];

        // **`glob` answers `false` where it cannot read the directory**, and
        // `(array) false` is a list holding `false` rather than an empty one.
        // It is filtered out rather than asked about: a guard that the branch
        // floor can never reach is a guard no test can tell from `true`.
        //
        // Two mutants of this line escape and are meant to: taking the cast
        // out and taking the filter out both differ only when `glob` fails,
        // which no test on this suite can make it do. The long ternary that
        // would say the same thing costs a branch nothing can reach, and a
        // suppression is not allowed here — so this is the form the two hard
        // gates leave, and the two mutants are its price.
        foreach (array_filter((array) glob($directory . '/costs-*.json'), 'is_string') as $file) {
            foreach (self::measurementsIn($file) as $path => $milliseconds) {
                // **Every test file lands in exactly one shard**, so a path
                // that turns up twice is two measurements of two different
                // splits. Keeping either quietly would hand the packing a
                // suite that is part one run and part another.
                if (array_key_exists($path, $costs)) {
                    throw new InvalidArgumentException(sprintf(
                        'Two shards both measured %s, so these are two splits rather than one.',
                        $path,
                    ));
                }

                $costs[$path] = $milliseconds;
            }
        }

        ksort($costs, SORT_STRING);

        return $costs;
    }

    /**
     * What one shard wrote, read back and taken at its word only if it is a
     * measurement.
     *
     * The packing adds these figures up and divides by a budget, so a value
     * that is no number of milliseconds is not a cheap test file but a broken
     * sum — and a crash part way through the write leaves a file that holds
     * half an object. The file is named in the refusal, because that says
     * which shard to measure again; bin/merge-coverage.php refuses a report
     * that is no report for the same reason.
     *
     * **A cost of nothing is a measurement.** A test file can finish inside
     * the millisecond the clock is read in, and the smallest ones here do.
     *
     * Two further mutants escape here, both casts the analyser asks for and
     * no behaviour can tell apart: `file_get_contents` answers `false` only
     * for a file `glob` found and cannot read, and an array key of `'123'` is
     * normalised back to `123` whether it was cast or not.
     *
     * @throws InvalidArgumentException If it holds anything else
     *
     * @return array<string, int>
     */
    private static function measurementsIn(string $file): array
    {
        $read = json_decode((string) file_get_contents($file), true);

        if (!is_array($read)) {
            throw new InvalidArgumentException(sprintf('%s holds no measurements.', $file));
        }

        $measurements = [];

        foreach ($read as $path => $milliseconds) {
            if (!is_int($milliseconds) || $milliseconds < 0) {
                throw new InvalidArgumentException(sprintf(
                    '%s gives %s no whole number of milliseconds.',
                    $file,
                    $path,
                ));
            }

            if ($milliseconds >= self::MILLISECONDS_PER_RUN) {
                throw new InvalidArgumentException(sprintf(
                    '%s gives %s %d ms, longer than a whole CI run may take.',
                    $file,
                    $path,
                    $milliseconds,
                ));
            }

            $measurements[(string) $path] = $milliseconds;
        }

        return $measurements;
    }

    /**
     * The test files a target names: a whole shard, a slice of one, or paths.
     *
     * **This is where a place becomes a name, and it is here because it once
     * was not.** On 24.11.2026 a crash was narrowed to `4:2-3` and then
     * written down by reading those two places off a working tree whose own
     * test files had grown in the meantime. Packing was by file size then, so
     * any such change reshuffled every shard: the names that went on record
     * were two files that had never crashed together, and the mitigation built
     * from them moved a file that was never in the way.
     *
     * Packing is by measured cost since 07.12.2026, so a place is steadier
     * than it was — but it still moves with every fresh table, and a number is
     * still a name only together with the tree it was counted in.
     *
     * **A number is a name only together with the tree it was counted in**, so
     * the resolution belongs beside the split rather than inside whatever is
     * measuring — and beside the split it can have cases.
     *
     * `4` is a whole shard, `4:2-3` its second and third files in the order
     * the shard runs them, and `A.php,B.php` those two files and nothing else.
     * **A measurement is worth writing down by path**: paths survive a
     * reshuffle and places do not.
     *
     * **It is this suite that decides what there is**, not the file system: a
     * file that exists but is no `*Test.php` is in no shard either, so
     * measuring it would measure something no shard ever runs.
     *
     * @param array<string, int> $weights
     *
     * @throws InvalidArgumentException If the target names nothing this suite
     *                                  holds
     *
     * @return list<string>
     */
    public static function filesFor(string $target, array $weights): array
    {
        if (trim($target) === '') {
            throw new InvalidArgumentException(
                'A target is a shard, a slice of one, or paths under tests/unit.',
            );
        }

        // **Half a range is no range**, and falls through to be read as a
        // path: `4:2` names no slice this could take, and refusing it by name
        // says so more plainly than guessing which half was meant.
        if (preg_match('/^(\d+)(?::(\d+)-(\d+))?$/', $target, $asked) !== 1) {
            return self::pathsIn($target, $weights);
        }

        $count = self::countFor($weights);
        $number = (int) $asked[1];
        $shard = self::split($weights, $count)[$number - 1]
            ?? throw new InvalidArgumentException(sprintf('There are %d shards.', $count));

        $from = (int) ($asked[2] ?? 1);
        $until = (int) ($asked[3] ?? count($shard));

        // One guard for all three ways a range can be wrong, because all three
        // need the same thing said: how many files there are to slice.
        if ($from < 1 || $until > count($shard) || $from > $until) {
            throw new InvalidArgumentException(
                sprintf('Shard %d holds %d test files.', $number, count($shard)),
            );
        }

        return array_slice($shard, $from - 1, $until - $from + 1);
    }

    /**
     * The files a comma-separated list of paths names, in the order given.
     *
     * That order is the order one process will run them in, which is part of
     * what is being measured: two files crash in one process, and a report
     * that reordered them would not be the measurement that was made.
     *
     * @param array<string, int> $weights
     *
     * @throws InvalidArgumentException If one of them is in no shard
     *
     * @return list<string>
     */
    private static function pathsIn(string $target, array $weights): array
    {
        $files = [];

        foreach (explode(',', $target) as $path) {
            // Trimmed and unrooted, because one path is copied out of a log and
            // the next out of a URL, and neither is a different file.
            $file = ltrim(trim($path), '/');

            if (!array_key_exists($file, $weights)) {
                throw new InvalidArgumentException(sprintf('There is no %s under tests/unit.', $file));
            }

            $files[] = $file;
        }

        return $files;
    }

    /**
     * The number of the first shard that carries the least so far.
     *
     * @param array<int, int> $weights
     */
    private static function lightest(array $weights): int
    {
        $lightest = 0;
        $least = PHP_INT_MAX;

        foreach ($weights as $index => $weight) {
            if ($weight < $least) {
                $lightest = $index;
                $least = $weight;
            }
        }

        return $lightest;
    }
}
