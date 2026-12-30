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
 * Proves that the library loads and works without Composer.
 *
 * The CI job "Composer-free autoloader" runs this file on a bare checkout.
 * If it exits non-zero, the standalone autoloader is broken — which would
 * only be noticed by users who do not use Composer, i.e. late.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/autoload.php';

/**
 * What a consumer brings and a bare checkout does not.
 *
 * The contract test suite ships as well (R-PROD-12) and is the one delivered
 * tree that cannot be loaded on its own, because every class in it extends
 * PHPUnit's `TestCase` — which whoever runs the suite has installed and this
 * job deliberately has not. Without a stand-in the suite's half of
 * `autoload.php` would be the only mapping in the package that nothing ever
 * exercises, and a typo in it would reach a backend implementor before it
 * reached anybody here.
 *
 * Standing in for the parent is enough, because loading is all that is being
 * proven: that the bundled autoloader turns `DavServices\Contract\…` into the
 * file that holds it. Nothing below calls a single assertion.
 *
 * The alias is set unconditionally rather than behind a `class_exists()`
 * guard. This file requires `autoload.php` and never Composer's, so the real
 * `TestCase` cannot be present — a guard here could not fire, and the day
 * somebody added `vendor/autoload.php` above it the alias failing loudly is
 * the right outcome: the job would have stopped proving what it is named for.
 */
abstract class WhatTheConsumerBrings
{
}

class_alias(WhatTheConsumerBrings::class, 'PHPUnit\Framework\TestCase');

$failures = [];
$loaded = 0;

// Every shipped class must be loadable through the bundled autoloader alone:
// the library under its own prefix, and the contract suite under its.
$trees = [
    dirname(__DIR__, 2) . '/src/davservices' => 'DavServices\\',
    dirname(__DIR__, 2) . '/contract'        => 'DavServices\\Contract\\',
];

foreach ($trees as $root => $prefix) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($it as $entry) {
        if (!$entry instanceof SplFileInfo || $entry->getExtension() !== 'php') {
            continue;
        }

        $relative = trim(str_replace($root, '', $entry->getPathname()), DIRECTORY_SEPARATOR);
        $class = $prefix . str_replace(
            [DIRECTORY_SEPARATOR, '.php'],
            ['\\', ''],
            $relative,
        );

        if (class_exists($class) || interface_exists($class) || enum_exists($class) || trait_exists($class)) {
            $loaded++;
            continue;
        }

        $failures[] = $class;
    }
}

if ($failures !== []) {
    fwrite(STDERR, "  FAIL standalone autoloader — could not load:\n");
    foreach ($failures as $class) {
        fwrite(STDERR, '       ' . $class . "\n");
    }
    exit(1);
}

printf("  OK   standalone autoloader — %d class(es) loaded without Composer\n", $loaded);
