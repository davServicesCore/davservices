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
 * Folds what every shard of a coverage run measured into one table.
 *
 * A CI job measures one shard and never sees another, so the figures arrive in
 * as many files as there are shards — `build/coverage/costs-<n>.json`, written
 * by bin/coverage-shard.php beside each shard's report and handed on with it.
 * This puts them together.
 *
 * **What the table is for**: packing the shards by what a test file actually
 * costs to measure rather than by how many bytes of test code it holds. Over
 * all 229 test files on 01.12.2026 the size of a file predicted its coverage
 * cost at +0.58 and its run time without coverage at +0.14, so the size is a
 * weak proxy and the plain run time is none at all. The only figure that is
 * not a proxy is the one a coverage run takes while making the measurement.
 * bin/lib/TestShards.php carries that measurement and the rules of the fold.
 *
 * **And it has to be measured where it is paid.** The budget this feeds is a
 * CI job's, and a table written on a developer's machine would describe
 * another machine's work. So this runs in the job that merges the shards, and
 * what it prints is this run's own figures.
 *
 * Usage:
 *   php bin/test-costs.php build/coverage
 *   php bin/test-costs.php build/coverage build/logs/coverage-cost.json
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

require __DIR__ . '/lib/TestShards.php';

$directory = $argv[1] ?? '';
$table = $argv[2] ?? '';

if ($directory === '') {
    fwrite(STDERR, "Usage: php bin/test-costs.php <shard dir> [table.json]\n");
    exit(1);
}

$costs = TestShards::costsIn($directory);

// **Nothing measured is an answer for the fold and a failure for this
// command.** TestShards::costsIn() answers an empty table because the first
// run after the measurement was written has taken none; a command asked for
// the table of a run that just finished is looking at a run that wrote none.
if ($costs === []) {
    fwrite(STDERR, "  FAIL costs — no shard of {$directory} wrote what it measured.\n");
    exit(1);
}

if ($table !== '') {
    $folder = dirname($table);

    if (!is_dir($folder)) {
        mkdir($folder, 0o777, true);
    }

    file_put_contents($table, TestShards::asTable($costs));
    fwrite(STDOUT, "  OK   costs — " . count($costs) . " test files written to {$table}\n");
}

// Printed as well as written, so the figures can be read off the log of the
// job that took them without downloading anything.
fwrite(STDOUT, TestShards::asTable($costs));

$sorted = $costs;
arsort($sorted);

fwrite(STDOUT, sprintf(
    "  OK   costs — %d test files, %.1f s measured in all, dearest: %s\n",
    count($costs),
    array_sum($costs) / 1000,
    implode(', ', array_map(
        static fn (string $file, int $spent): string => sprintf('%s %.1f s', $file, $spent / 1000),
        array_keys(array_slice($sorted, 0, 5, true)),
        array_values(array_slice($sorted, 0, 5, true)),
    )),
));
