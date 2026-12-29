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
 * Runs a shard of the suite with path coverage, each of its test files in a
 * process of its own.
 *
 * **A shard is what one CI job takes on; a process is one test file.** Xdebug
 * makes every call of a measured function slower the more calls the process
 * has made before, and that does not stop at the shard: measured on
 * 01.12.2026, the twelve files of the slowest shard took 54 s with a process
 * each and 113 s in one. bin/lib/TestShards.php carries the measurement and
 * what else it settled.
 *
 * So each file writes a part below build/coverage/parts/, the shard folds its
 * own parts into build/coverage/shard-<n>.cov, and bin/merge-coverage.php puts
 * those together as before.
 *
 * ## And it writes down what each file cost
 *
 * A process to a test file is also a clock on a test file, so this run can say
 * what the next one needs in order to pack the shards by what they actually
 * cost rather than by how many bytes of test code they hold. The figures go to
 * build/coverage/costs-<n>.json beside the shard's report, so a CI job hands
 * them on with it; bin/test-costs.php folds them into one table.
 *
 * **Measured rather than assumed, because the proxy is weak.** Over all 229
 * test files on 01.12.2026 the size of a file predicted what it costs to
 * measure at +0.58, and its run time without coverage at +0.14.
 * TestShards::costsOf() carries that measurement.
 *
 * **The fold applies the same rules as the merge across shards**, because a
 * part of a shard is in the same position as a shard of the suite: eleven of
 * the twelve merely *loaded* most classes, and a numbering nothing of theirs
 * could hit must not reach the report. ShardedCoverage::whatEachReportMaySay()
 * is that rule, named once and used by both.
 *
 * `--order-by=default` because this is the run that **measures**, and a
 * measurement has to be reproducible. The suite runs in random order
 * everywhere else, which is where an order dependence between tests actually
 * shows itself. Here it only shows itself in Xdebug: a generator's branch map
 * is attached the first time that function runs in the process, and for a
 * class driven by another class's tests the map can land on a test that does
 * not cover it and be thrown away. Naming the class in a second `CoversClass`
 * cures each case (#72), and a fixed order cures the kind.
 *
 * Xdebug's coverage collector crashes on this suite under branch coverage —
 * Xdebug bug 2252, open since March 2024, with no fixed version. So a crash
 * is answered rather than reported, and only a crash — recognised by the
 * closed set of POSIX fault signals rather than by a list of the ones that
 * have happened, which was wrong three times running: see
 * TestShards::crashed().
 *
 * **It is answered in two ways, because the collector falls over in two
 * places.**
 *
 * *After* writing the report: on 23.10.2026 shard 4 printed `OK (329 tests,
 * 695 assertions)`, wrote its report, and then aborted on a double free. The
 * work was done, so the report is taken — see TestShards::reportSurvived().
 *
 * *Part way through*, with nothing written: then that one file is run again,
 * up to TestShards::ATTEMPTS times. One retry is not enough, and that is
 * measured rather than assumed — over six attempts at shard 4 the collector
 * crashed three times and survived three, twice in a row each way, which
 * leaves a single retry red on about a quarter of pushes.
 *
 * **That rate was too kind, and twenty runs say so.** Measured on 24.11.2026
 * with bin/measure-crash-rate.php on Linux, shard 4 crashed **18 of 20** runs
 * on Xdebug 3.4.7. Four of the eighteen crashed after all 258 tests had run
 * and are taken as reports that survived, so a usable attempt is about 30%,
 * not about 50% — and five of those failing is about one push in six. The
 * figures and what they rule out are in TestShards::ATTEMPTS.
 *
 * **Those figures were measured on shards that were processes**, and the one
 * file the collector crashed on measured 0 of 20 on its own, which is the
 * state every file is in now. The retry stays because the bug is upstream and
 * unfixed, and it now repeats one file rather than twelve.
 *
 * **A file on its own is no guarantee**, and on 25.12.2026 one of them found a
 * trigger inside its own process: five attempts of five, three runs over, and
 * no report written. See TestShards for how it was narrowed down and what
 * cured it — the retry did not.
 *
 * A file whose **tests** fail exits 1 or 2, is no crash, and is not run again:
 * a real failure repeats.
 *
 * ## And on several lanes, where it is asked for them
 *
 * `all` on its own stays one shard after another: that is what every
 * measurement of this run was taken on, and CI gives each shard a job of its
 * own in any case. `--lanes=auto` gives each shard a child of this script
 * instead, as many of them at once as bin/lib/Lanes.php allows, heaviest shard
 * first. A child writes to a log of its own and the parent prints that log in
 * one piece when the child finishes, because the output of 23 runs woven
 * together is no output at all.
 *
 * **Measured on 29.12.2026** on a machine that answers 24 cores: 1090 s in a
 * row against **233 s and 179 s** on 23 lanes, over the same 32 shards and 319
 * test files. **The two ways answer the same thing**: of the 317 files the
 * report covers, 316 came out with the same statements and the same branches
 * either way, and the odd one out is bin/lib/Lanes.php itself, which was
 * rewritten between the two runs. Two figures rather than one
 * because this machine's own load moves them: what a run of this suite costs
 * has come out anywhere between 607 s and 996 s over eleven runs in a row, so
 * the gain is a factor of five or six and not a number to a decimal place.
 *
 * **A lane does not run for free.** In a row the 32 shards measured 20.6 s to
 * 98.0 s, 33.7 s on average; on 23 lanes the same shards measured 46.0 s to
 * 109.9 s, 85.7 s on average. So 23 lanes buy about a fifth of the time and not
 * a twenty-third: the cores are shared, and so is everything behind them.
 *
 * **The children are told to write no cost table.** A clock under load is not
 * a clock: with every lane measuring at once, what a test file costs says what
 * the machine was doing beside it. So `composer test:coverage` stays in a row —
 * it is the run whose figures the next split is packed by — and
 * `composer test:coverage:lanes` is the quick one for the floor.
 *
 * Usage:
 *   php bin/coverage-shard.php 3            runs shard 3 (CI runs the shards side by side)
 *   php bin/coverage-shard.php all          runs every shard, one after the other
 *   php bin/coverage-shard.php all --lanes=auto  runs them beside one another
 *   php bin/coverage-shard.php 3 --no-costs runs shard 3 and writes no costs
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Report\PHP;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/Lanes.php';
require __DIR__ . '/lib/ShardedCoverage.php';
require __DIR__ . '/lib/TestShards.php';

$weights = TestShards::weightsOf(__DIR__ . '/..');
$count = TestShards::countFor($weights);

$wanted = $argv[1] ?? '';
$number = (int) $wanted;

// A run on several lanes measures every shard at once, and what a test file
// costs under that is a figure about the machine. See the note above.
$keepsCosts = !in_array('--no-costs', $argv, true);

if ($wanted !== 'all' && ($number < 1 || $number > $count)) {
    fwrite(STDERR, "Usage: php bin/coverage-shard.php <1..{$count}> | all\n");
    exit(1);
}

if (!is_dir('build/coverage')) {
    mkdir('build/coverage', 0o777, true);
}

// A report left over from an earlier split would be merged as a shard of its
// own, or make up for one that is missing — and a measurement left over would
// be folded as though this run had taken it.
$stale = array_merge(
    (array) glob('build/coverage/*.cov'),
    (array) glob('build/coverage/costs-*.json'),
    (array) glob('build/coverage/lane-*.log'),
);

// `glob` answers `false` where it cannot read the directory, and `(array)
// false` is a list holding `false` rather than an empty one.
if ($wanted === 'all') {
    array_map('unlink', array_filter($stale, 'is_string'));
}

// `shell_exec` is asked whether it is there, because `disable_functions`
// takes a function out of the table altogether and calling it would write a
// warning into the log of every shard job in CI, which asks for no lanes at
// all.
$nproc = PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec')
    ? (string) shell_exec('nproc')
    : null;

$lanes = Lanes::howMany(Lanes::asked($argv), $count, Lanes::coresFrom(
    getenv('NUMBER_OF_PROCESSORS') === false ? null : (string) getenv('NUMBER_OF_PROCESSORS'),
    $nproc,
));

// Each lane is a child of this script asked for one shard, so a lane does
// exactly what a CI job does and everything below is left alone.
if ($wanted === 'all' && $lanes > 1) {
    fwrite(STDOUT, "== {$count} shards on {$lanes} lanes, the heaviest first\n");

    // **What a lane holds stays here and a handle is the shard number.** The
    // schedule has no use for a process, and a number is what both sides of it
    // can say out loud.
    /** @var array<int, array{process: resource, log: string, began: float}> $started */
    $started = [];

    exit(Lanes::run(
        Lanes::heaviestFirst(TestShards::split($weights, $count), $weights),
        $lanes,
        static function (int $number) use ($count, &$started): int {
            $log = "build/coverage/lane-{$number}.log";

            // The environment is handed on as it stands, XDEBUG_MODE and all:
            // a child given an environment of its own has no TEMP to write to.
            $process = proc_open(
                [PHP_BINARY, __FILE__, (string) $number, '--no-costs'],
                [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
                $pipes,
            );

            if (!is_resource($process)) {
                fwrite(STDERR, "::error::Could not start shard {$number} of {$count}.\n");

                exit(1);
            }

            fwrite(STDOUT, "-- Shard {$number} of {$count} started\n");

            $started[$number] = [
                'process' => $process,
                'log' => $log,
                'began' => (float) hrtime(true),
            ];

            return $number;
        },
        static function (array $running) use (&$started): array {
            while (true) {
                foreach ($started as $number => $job) {
                    // A shard this wait was not given has been harvested
                    // already, and its process has been closed.
                    if (!in_array($number, $running, true)) {
                        continue;
                    }

                    // Asked once and kept: the call that sees a process end is
                    // the only one that answers its exit code, and every call
                    // after it answers -1.
                    $status = proc_get_status($job['process']);

                    if ($status['running']) {
                        continue;
                    }

                    proc_close($job['process']);

                    fwrite(STDOUT, sprintf(
                        "\n==== Shard %d left its lane after %.1f s with exit code %d ====\n%s",
                        $number,
                        ((float) hrtime(true) - $job['began']) / 1_000_000_000,
                        $status['exitcode'],
                        (string) file_get_contents($job['log']),
                    ));

                    return [$number, $status['exitcode']];
                }

                // A fifth of a second against shards that take minutes: often
                // enough that a lane never stands empty for long, seldom
                // enough that the watching costs a core.
                usleep(200_000);
            }
        },
    ));
}

foreach (TestShards::split($weights, $count) as $index => $shard) {
    $number = $index + 1;

    if ($wanted !== 'all' && $wanted !== (string) $number) {
        continue;
    }

    $parts = TestShards::partsOf('build/coverage', $number);

    // A part left over from an earlier split belongs to a shard this one is
    // not, and would be folded in as if it had just been measured.
    foreach ((array) glob($parts . '/*.cov') as $stalePart) {
        unlink((string) $stalePart);
    }

    if (!is_dir($parts)) {
        mkdir($parts, 0o777, true);
    }

    fwrite(STDOUT, "== Shard {$number} of {$count}: " . count($shard) . " test files, a process each\n");

    $place = 0;
    $costs = [];

    foreach ($shard as $file) {
        ++$place;
        $report = TestShards::partOf('build/coverage', $number, $file);

        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            'vendor/phpunit/phpunit/phpunit',
            '--configuration=tests/.config/phpunit.xml.dist',
            '--order-by=default',
            '--coverage-php=' . $report,
            'tests/unit/' . $file,
        ]));

        fwrite(STDOUT, sprintf("-- %d of %d: %s\n", $place, count($shard), $file));

        $status = 0;
        $spent = 0;

        for ($attempt = 1; $attempt <= TestShards::ATTEMPTS; $attempt++) {
            $startedAt = time();
            $began = hrtime(true);

            passthru($command, $status);

            // The attempt that gets out of this loop is the one that measured
            // the file, so this is the cost of measuring it once — a retry is
            // the collector's fault and not the file's.
            $spent = (int) ((hrtime(true) - $began) / 1_000_000);

            if (!TestShards::crashed($status)) {
                break;
            }

            // **A crash on the way out is not a measurement lost.** The
            // collector falls over after writing the report as well as before
            // it, so the report is asked rather than assumed: where this
            // attempt wrote one, the file did what it was asked and there is
            // nothing to repeat.
            if (TestShards::reportSurvived($report, $startedAt)) {
                fwrite(STDOUT, "::warning::Xdebug's coverage collector crashed on the way out of "
                    . "{$file} (exit {$status}), after writing its report. Taking the report.\n");
                $status = 0;

                break;
            }

            fwrite(STDOUT, sprintf(
                "::warning::Xdebug's coverage collector crashed in %s (exit %d) with no report "
                . "written, on attempt %d of %d.\n",
                $file,
                $status,
                $attempt,
                TestShards::ATTEMPTS,
            ));
        }

        if ($status !== 0) {
            fwrite(STDERR, "::error::{$file} failed with exit code {$status}.\n");
            exit($status);
        }

        // **Written after every file rather than once at the end**, so a shard
        // the collector finally falls over in keeps what it had measured.
        $costs[$file] = $spent;

        if ($keepsCosts) {
            TestShards::writeCosts('build/coverage', $number, $costs);
        }

        fwrite(STDOUT, sprintf("   %s cost %d ms to measure\n", $file, $spent));
    }

    $reports = [];

    foreach ($shard as $file) {
        $part = TestShards::partOf('build/coverage', $number, $file);
        $coverage = is_file($part) ? include $part : null;

        // **Asked for rather than counted.** A part that went missing would
        // otherwise leave its test file out of the fold without a word, and
        // the floor would be measured on part of the shard.
        if (!$coverage instanceof CodeCoverage) {
            fwrite(STDERR, "::error::No coverage report for {$file} in shard {$number}.\n");
            exit(1);
        }

        $reports[] = $coverage;
    }

    $merged = null;

    foreach (ShardedCoverage::whatEachReportMaySay(array_map(
        /**
         * @return array{
         *     lines: array<string, array<int, list<string>|null>>,
         *     functions: array<string, array<string, mixed>>
         * }
         */
        static fn (CodeCoverage $coverage): array => [
            'lines' => $coverage->getData(true)->lineCoverage(),
            'functions' => $coverage->getData(true)->functionCoverage(),
        ],
        $reports,
    )) as $at => $layout) {
        $coverage = $reports[$at] ?? null;

        if ($coverage === null) {
            fwrite(STDERR, "::error::Nothing came back for part {$at} of shard {$number}.\n");
            exit(1);
        }

        $coverage->getData(true)->setFunctionCoverage($layout);

        if ($merged === null) {
            $merged = $coverage;

            continue;
        }

        $merged->merge($coverage);
    }

    if ($merged === null) {
        fwrite(STDERR, "::error::Shard {$number} has no parts to fold.\n");
        exit(1);
    }

    (new PHP())->process($merged, "build/coverage/shard-{$number}.cov");

    fwrite(STDOUT, sprintf(
        "== Shard %d: folded %d reports into build/coverage/shard-%d.cov, %.1f s measured\n",
        $number,
        count($reports),
        $number,
        array_sum($costs) / 1000,
    ));
}
