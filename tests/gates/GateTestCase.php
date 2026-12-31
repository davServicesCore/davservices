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

namespace DavServices\Tests\Gates;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Runs a gate script over a tree built for the occasion.
 *
 * > R-QS-31: Für jede Prüfung MUSS ein Gegentest existieren, der einen
 * > absichtlichen Verstoß einbaut und nachweist, dass die Prüfung anschlägt.
 * > Eine Prüfung, die nie fehlschlägt, ist wertlos.
 *
 * ## Why the unit tests of `bin/lib` are not this
 *
 * They mutate the **checker**; this sentence asks for a violation built into
 * the **checked**. Mutation on `bin/lib` answers "if the reading were wrong, a
 * case would fall"; R-QS-31 asks "if the tree were wrong, would the gate
 * say so". Those are different questions, and the difference is where the
 * faults have actually been: `bin/check-requirement-ids.php` reached git with
 * a pathspec that matched nothing, because `escapeshellarg()` on Windows
 * replaces `!` with a space. Every unit test of its reading passed. The gate
 * searched an empty set and reported a clean tree.
 *
 * So a counter-test has to start the script, and the script has to look at
 * something other than this repository.
 *
 * ## How the tree is built
 *
 * Every gate here finds what it checks relative to its own file — `$root =
 * dirname(__DIR__)`, or `Scanner`'s `__DIR__ . '/../../src'`. So a copy of
 * `bin/` somewhere else is a gate pointed somewhere else, with nothing about
 * the scripts changed. {@see self::ranOver()} makes that copy in a directory
 * of its own, writes the files the case is about, and runs `php` on it.
 *
 * **Nothing in this repository is touched.** A test that edited `src/` to
 * build its violation would be editing a tree that the other shards of a
 * coverage run are reading at the same moment, which is a way to lose an
 * afternoon rather than a way to test a gate.
 *
 * Only `bin/` is copied, not the whole repository: a gate that finds no
 * `src/` and no `composer.json` is a gate asked about a tree that has none,
 * and that is itself one of the cases worth having.
 */
abstract class GateTestCase extends TestCase
{
    /** @var list<string> every directory made, cleared when the case ends */
    private array $made = [];

    protected function tearDown(): void
    {
        foreach ($this->made as $directory) {
            self::removeTree($directory);
        }

        $this->made = [];

        parent::tearDown();
    }

    /**
     * The gate this list is about, as `check-layers.php`.
     */
    abstract protected function gate(): string;

    /**
     * What the gate says about a tree holding exactly these files.
     *
     * @param array<string, string> $files repository-relative path => contents
     * @param string ...$arguments what the gate is called with
     *
     * @return array{int, string} the exit code, and everything it wrote
     */
    protected function ranOver(array $files, string ...$arguments): array
    {
        return $this->ranIn($this->treeWith($files), ...$arguments);
    }

    /**
     * What the gate says about a tree that is already standing.
     *
     * Split from {@see self::ranOver()} for the two gates that ask git rather
     * than imitate it: their tree has to become a repository between being
     * written and being looked at.
     *
     * @param string ...$arguments what the gate is called with
     *
     * @return array{int, string} the exit code, and everything it wrote
     */
    protected function ranIn(string $root, string ...$arguments): array
    {
        $pipes = [];
        $process = proc_open(
            array_values([PHP_BINARY, $root . '/bin/' . $this->gate(), ...$arguments]),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );

        // The pipes are asked after as well as the process. They are the two
        // that were requested, every time — and saying so is what lets the
        // two reads below stand without a cast apiece.
        if (!is_resource($process) || !isset($pipes[1], $pipes[2])) {
            self::fail('php would not start');
        }

        $said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $said];
    }

    /**
     * A directory holding a copy of `bin/` and the given files.
     *
     * Handed back so that a case which needs more than files — a git
     * repository, say — can prepare it and run the gate itself.
     *
     * @param array<string, string> $files repository-relative path => contents
     */
    protected function treeWith(array $files): string
    {
        $root = sys_get_temp_dir() . '/davservices-gate-' . bin2hex(random_bytes(8));

        mkdir($root . '/bin/lib', 0o777, true);
        $this->made[] = $root;

        copy(self::repository() . '/bin/' . $this->gate(), $root . '/bin/' . $this->gate());

        foreach ((array) glob(self::repository() . '/bin/lib/*.php') as $library) {
            copy((string) $library, $root . '/bin/lib/' . basename((string) $library));
        }

        foreach ($files as $path => $contents) {
            $where = $root . '/' . $path;
            $directory = dirname($where);

            if (!is_dir($directory)) {
                mkdir($directory, 0o777, true);
            }

            file_put_contents($where, $contents);
        }

        return $root;
    }

    /**
     * This repository's root.
     */
    protected static function repository(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * **Asserts on the code first and the message second.**
     *
     * A gate that refuses for the wrong reason is still a gate that refuses,
     * and a case that only read the code would call that a pass. So every
     * case here names a phrase it expects to see, and a message is an
     * assertion about what a reader is told.
     *
     * @param array{int, string} $answer what {@see self::ranOver()} gave back
     */
    protected static function assertRefused(array $answer, string $saying): void
    {
        [$code, $said] = $answer;

        self::assertSame(1, $code, 'the gate did not refuse: ' . $said);
        self::assertStringContainsString($saying, $said);
    }

    /**
     * @param array{int, string} $answer what {@see self::ranOver()} gave back
     */
    protected static function assertAccepted(array $answer): void
    {
        [$code, $said] = $answer;

        self::assertSame(0, $code, 'the gate did not accept: ' . $said);
        self::assertStringContainsString('OK', $said);
    }

    /**
     * Makes the tree a git repository.
     *
     * Two gates ask git itself — `git check-attr` for what `git archive`
     * would leave out, `git grep` for where an identifier is cited — and
     * {@see ContractSuite} says why: a question about the archive answered by
     * imitating git would be answered by a second implementation of the
     * attribute rules, which is the thing most likely to be wrong.
     *
     * @param string ...$tracking the paths handed to the index, which
     *                            `git grep` looks at and `git check-attr`
     *                            does not need
     */
    protected static function asARepository(string $root, string ...$tracking): void
    {
        self::git(['init', '-q'], $root);

        if ($tracking !== []) {
            self::git(array_values(['add', '--', ...$tracking]), $root);
        }
    }

    /**
     * One git call in the made tree, which has to work.
     *
     * A case whose preparation failed would go on to measure the gate's
     * answer to a tree that is not what it says it is, and would most often
     * come out green.
     *
     * @param list<string> $arguments
     */
    private static function git(array $arguments, string $root): void
    {
        $pipes = [];
        $process = proc_open(
            ['git', '-C', $root, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!is_resource($process) || !isset($pipes[1], $pipes[2])) {
            self::fail('git would not start');
        }

        $said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), 'git ' . implode(' ', $arguments) . ': ' . $said);
    }

    /**
     * Everything under a directory, and the directory.
     *
     * **A file is made writable before it is removed.** git writes its loose
     * objects read-only, and on Windows a read-only file cannot be unlinked —
     * so a tree that became a repository would be left behind, with fifty
     * warnings about directories that are not empty.
     */
    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $inside = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($inside as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            if ($entry->isDir()) {
                rmdir($entry->getPathname());

                continue;
            }

            chmod($entry->getPathname(), 0o666);
            unlink($entry->getPathname());
        }

        rmdir($directory);
    }
}
