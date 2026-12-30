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
 * Fails if the reusable contract suite would not reach a consumer.
 *
 * > R-PROD-12: davServices MUSS eine wiederverwendbare Testsuite mitliefern,
 * > gegen die jede Backend-Implementierung von davCore ihre
 * > Vertragskonformität nachweist. Sie ist die Nahtstelle zwischen den
 * > beiden Bausteinen.
 *
 * Every other gate in this repository asks about the repository. This one
 * asks about the package, because that is what "mitliefern" is a claim
 * about, and the difference is not visible from inside: the suite can be
 * written, reviewed, and run green on every push while being absent from
 * every download. It was, for months — `/tests export-ignore` kept it out of
 * the tarball and `autoload-dev` kept it out of the autoloader, and both
 * states look identical from here.
 *
 * {@see ContractSuite} holds the two questions and why git is asked rather
 * than imitated.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

require __DIR__ . '/lib/Scanner.php';
require __DIR__ . '/lib/ContractSuite.php';

$root = dirname(__DIR__);
$tree = $root . '/' . ContractSuite::TREE;
$violations = [];

// ---------------------------------------------------------------------------
// The suite exists at all.
//
// Checked first and separately, because every question below is vacuously
// satisfied by an empty tree: no file is misnamed, no file is concrete, and
// `git archive` leaves nothing out. A gate that passes loudest when there is
// nothing to check is worse than no gate.
// ---------------------------------------------------------------------------
$files = is_dir($tree) ? Scanner::phpFiles($tree) : [];

if ($files === []) {
    fwrite(STDERR, sprintf(
        "  FAIL shipped contract suite — %s/ holds no PHP file\n",
        ContractSuite::TREE,
    ));

    exit(1);
}

// ---------------------------------------------------------------------------
// Each file is where its name says, and is a contract rather than a test.
//
// PSR-4 is what makes the suite loadable by somebody who never reads this
// repository's layout, so a file whose namespace and directory disagree is
// one a consumer's autoloader will not find. And a concrete class here would
// be collected and run by that consumer's PHPUnit as a test of nothing: the
// suite describes what an implementation has to do, and without one to point
// it at there is nothing to describe.
// ---------------------------------------------------------------------------
$classes = [];

foreach ($files as $file) {
    $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($tree) + 1));
    $expected = rtrim(ContractSuite::PREFIX, '\\')
        . '\\' . str_replace('/', '\\', dirname($relative));
    $expected = rtrim($expected, '\\.');

    $declared = Scanner::declaredNamespace($file);

    if ($declared !== $expected) {
        $violations[] = sprintf(
            '%s  declares namespace %s, PSR-4 wants %s',
            Scanner::rel($file),
            $declared ?? '(none)',
            $expected,
        );
    }

    $source = (string) file_get_contents($file);

    if (preg_match('/^abstract class /m', $source) !== 1) {
        $violations[] = sprintf(
            '%s  is not an abstract class — a consumer\'s PHPUnit would run it on nothing',
            Scanner::rel($file),
        );
    }

    $classes[] = $expected . '\\' . basename($relative, '.php');
}

// ---------------------------------------------------------------------------
// Composer maps the prefix for a consumer, not only for this repository.
// ---------------------------------------------------------------------------
$composer = json_decode(
    (string) file_get_contents($root . '/composer.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);

$mapped = ContractSuite::consumerPathsFor($composer, ContractSuite::PREFIX);

if ($mapped === []) {
    $violations[] = sprintf(
        'composer.json  "autoload" maps %s nowhere — a consumer cannot load the suite',
        ContractSuite::PREFIX,
    );
} elseif (!in_array(ContractSuite::TREE . '/', $mapped, true)) {
    $violations[] = sprintf(
        'composer.json  "autoload" maps %s to %s rather than %s/',
        ContractSuite::PREFIX,
        implode(', ', $mapped),
        ContractSuite::TREE,
    );
}

// ---------------------------------------------------------------------------
// And `git archive` carries every file of it.
//
// Asked of git itself, one call for the whole list — about each file and each
// directory above it, because `git archive` drops a whole subtree when the
// directory entry carries the attribute and a directory pattern never matches
// the files inside it. {@see ContractSuite::pathsDownTo()}.
//
// A repository without git on the path is not one this question can be
// answered in, and answering it wrongly would be worse than saying so.
// ---------------------------------------------------------------------------
$asked = array_map(
    static fn (string $file): string => str_replace(DIRECTORY_SEPARATOR, '/', Scanner::rel($file)),
    $files,
);

$walked = [];

foreach ($asked as $path) {
    foreach (ContractSuite::pathsDownTo($path) as $step) {
        $walked[$step] = true;
    }
}

$command = 'git -C ' . escapeshellarg($root) . ' check-attr export-ignore --';

foreach (array_keys($walked) as $path) {
    $command .= ' ' . escapeshellarg($path);
}

$output = [];
$status = 0;
exec($command . ' 2>&1', $output, $status);

if ($status !== 0) {
    $violations[] = sprintf(
        'git check-attr exited %d — the archive cannot be inspected: %s',
        $status,
        implode(' ', $output),
    );
} else {
    foreach (ContractSuite::missingFromTheArchive(implode("\n", $output), $asked) as $path) {
        $violations[] = sprintf('%s  is excluded from `git archive` — it is in no download', $path);
    }
}

exit(Scanner::report(
    sprintf('shipped contract suite — %d contract(s)', count($classes)),
    $violations,
));
