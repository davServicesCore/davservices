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
 * Counts how often Xdebug's coverage collector falls over on a shard, or on one test file.
 *
 *     php bin/measure-crash-rate.php 4 20                 shard 4, twenty times
 *     php bin/measure-crash-rate.php CalDav/FooTest.php 20  one file, twenty times
 *     php bin/measure-crash-rate.php 4:1-6 20               the first six files of shard 4
 *     php bin/measure-crash-rate.php A.php,B.php 20         those two files together
 *
 * **Why the project needs this and did not have it.** Xdebug bug 2252 has been open since March 2024 and is answered here by retries (`TestShards::ATTEMPTS`) and, twice, by a cure: a generator that both yielded and delegated with `yield from` in one frame, written as a worklist instead. Both cures were earned the same way — narrow the crashing shard to one test file that falls over on its own, then **measure** twenty runs before and twenty after.
 *
 * `TestShards` says what happens without that: "A flaky crash is not bisectable, which cost a wrong answer first. One run of each of five commits read like a clean bisect and meant nothing." The first step is to measure the rate; this is the thing that measures it.
 *
 * **And narrowing means halving, so a subset has to be measurable too.** On 24.11.2026 shard 4 crashed 18 of 20 runs on Xdebug 3.4.7 and 13 of 20 on 3.4.0 — and neither of its two heaviest files crashed once in twenty runs on its own. A crash that needs the *combination* has no single guilty file to find, and the only way to say which part of a shard carries it is to measure parts of it. `4:1-6` is the first six files of shard 4, in the order the shard runs them.
 *
 * **And it has to run where the crash does.** The collector's rate depends on the version — 3.4.7 crashes as 3.5.3 did, only less often — and on the platform: a shard that crashes in CI on Linux has gone twelve runs on Windows with Xdebug 3.4.0 without a murmur. So this is written to be run from a workflow as well as by hand.
 *
 * It writes no coverage report and gates nothing. Its answer is a count.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

require __DIR__ . '/lib/TestShards.php';

$what = $argv[1] ?? '';
$runs = (int) ($argv[2] ?? 20);

if ($what === '' || $runs < 1) {
    fwrite(
        STDERR,
        "Usage: php bin/measure-crash-rate.php <shard | shard:from-to | paths under tests/unit> [runs]\n",
    );

    exit(1);
}

$sizes = TestShards::testFiles(__DIR__ . '/../tests/unit');

// **A place is resolved to names before anything is measured**, and
// {@see TestShards::filesFor()} is where that happens so that it can have
// cases. What is printed below is what was actually run.
try {
    $files = TestShards::filesFor($what, $sizes);
} catch (InvalidArgumentException $refused) {
    fwrite(STDERR, $refused->getMessage() . "\n");

    exit(1);
}

$arguments = array_map(static fn (string $file): string => 'tests/unit/' . $file, $files);

// The same command the shards are measured with, minus the report: what is
// counted here is whether the process survives, and a report written to be
// thrown away would only make each run slower.
$command = implode(' ', array_map('escapeshellarg', [
    PHP_BINARY,
    'vendor/phpunit/phpunit/phpunit',
    '--configuration=tests/.config/phpunit.xml.dist',
    '--order-by=default',
    '--coverage-php=' . sys_get_temp_dir() . '/crash-rate.cov',
    ...$arguments,
]));

fwrite(STDOUT, sprintf("== %s, %d runs\n", $what, $runs));

// **The target as it was given, and then the files it came to.** A log that
// said `4:2-3` and nothing more is how a measurement came to be written down
// against the wrong two files on 24.11.2026 — see
// {@see TestShards::filesFor()}. Names cost three lines and outlive a
// reshuffle.
foreach ($files as $file) {
    fwrite(STDOUT, '   ' . $file . "\n");
}

$crashes = 0;
$failures = 0;
$statuses = [];

for ($run = 1; $run <= $runs; $run++) {
    $status = 0;

    exec($command . ' 2>&1', $output, $status);

    if (TestShards::crashed($status)) {
        ++$crashes;
        $statuses[] = $status;

        // Where it fell over says which test was running, and a crash point
        // that moves is the signature `TestShards` describes: it rules out a
        // fixed test and points at the code they all drive.
        $dots = '';

        foreach ($output as $line) {
            if (preg_match('/\(\s*\d+%\)$/', $line) === 1) {
                $dots = trim($line);
            }
        }

        fwrite(STDOUT, sprintf("  run %2d: crashed (%d) %s\n", $run, $status, $dots));
    } elseif ($status !== 0) {
        ++$failures;

        fwrite(STDOUT, sprintf("  run %2d: tests failed (%d) — no crash\n", $run, $status));
    }

    $output = [];
}

fwrite(STDOUT, sprintf(
    "\n== %d of %d runs crashed (%.0f%%)%s\n",
    $crashes,
    $runs,
    $crashes / $runs * 100,
    $failures === 0 ? '' : sprintf(', and %d failed without crashing', $failures),
));

if ($statuses !== []) {
    fwrite(STDOUT, '   exit codes: ' . implode(', ', array_unique($statuses)) . "\n");
}

@unlink(sys_get_temp_dir() . '/crash-rate.cov');
