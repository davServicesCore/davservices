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
 * So a shard is what one CI job takes on, and the file size of a test stands
 * in for its cost in order to balance those jobs. It is not exact, but it
 * needs nothing but the checkout, and it grows with the suite on its own. A
 * shard's cost is now the sum of its files and nothing besides, so a slow job
 * is a job with slow files in it.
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
     * How many bytes of test code one shard takes on.
     *
     * Measured on 05.10.2026: a shard of this size runs in well under a minute
     * with path coverage, where the whole suite of 1.3 MB in one process took
     * nine. Raising it makes fewer, longer jobs and lowering it makes more,
     * shorter ones.
     *
     * **It no longer decides how much a process accumulates**, which it used
     * to: a shard was a process, so halving the budget halved the squaring as
     * well as the work. A shard's cost is the sum of its files now, so what is
     * left to this number is the trade between how many CI jobs there are and
     * how long the slowest one takes.
     */
    public const BYTES_PER_SHARD = 200_000;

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
     * @param array<string, int> $sizes
     */
    public static function countFor(array $sizes, int $bytesPerShard = self::BYTES_PER_SHARD): int
    {
        if ($bytesPerShard < 1) {
            throw new InvalidArgumentException('A shard has to take on at least one byte.');
        }

        return max(1, min((int) ceil(array_sum($sizes) / $bytesPerShard), count($sizes)));
    }

    /**
     * Hands out the heaviest file first, always to the lightest shard so far.
     *
     * Ties are broken by path and by shard number, so every machine arrives at
     * the same split — each shard works it out for itself.
     *
     * @param array<string, int> $sizes
     *
     * @return list<list<string>>
     */
    public static function split(array $sizes, int $count): array
    {
        if ($count < 1) {
            throw new InvalidArgumentException('There has to be at least one shard.');
        }

        $files = [];

        foreach ($sizes as $file => $size) {
            $files[] = ['file' => $file, 'size' => $size];
        }

        usort($files, static fn (array $a, array $b): int => [$b['size'], $a['file']] <=> [$a['size'], $b['file']]);

        $shards = array_fill(0, $count, []);
        $weights = array_fill(0, $count, 0);

        foreach ($files as $file) {
            $lightest = self::lightest($weights);
            $shards[$lightest][] = $file['file'];
            $weights[$lightest] = ($weights[$lightest] ?? 0) + $file['size'];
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
     * Packing is by file size, so a place moves whenever any test file grows —
     * {@see self::filesFor()} carries the afternoon that cost — and a part
     * that says which file wrote it is a part somebody can read.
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
     * time without coverage at +0.14 — so {@see self::BYTES_PER_SHARD} packs
     * by a weak proxy, and the plain run time is no proxy at all.
     *
     * The one figure that is not a proxy is the one a coverage run takes
     * while it is making the measurement, and this run already gives every
     * test file a process of its own. So it writes down what each cost, and
     * the next run packs by it.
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
     * test files had grown in the meantime. Packing is by file size, so any
     * such change reshuffles every shard: the names that went on record were
     * two files that had never crashed together, and the mitigation built from
     * them moved a file that was never in the way.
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
     * @param array<string, int> $sizes
     *
     * @throws InvalidArgumentException If the target names nothing this suite
     *                                  holds
     *
     * @return list<string>
     */
    public static function filesFor(string $target, array $sizes): array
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
            return self::pathsIn($target, $sizes);
        }

        $count = self::countFor($sizes);
        $number = (int) $asked[1];
        $shard = self::split($sizes, $count)[$number - 1]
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
     * @param array<string, int> $sizes
     *
     * @throws InvalidArgumentException If one of them is in no shard
     *
     * @return list<string>
     */
    private static function pathsIn(string $target, array $sizes): array
    {
        $files = [];

        foreach (explode(',', $target) as $path) {
            // Trimmed and unrooted, because one path is copied out of a log and
            // the next out of a URL, and neither is a different file.
            $file = ltrim(trim($path), '/');

            if (!array_key_exists($file, $sizes)) {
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
