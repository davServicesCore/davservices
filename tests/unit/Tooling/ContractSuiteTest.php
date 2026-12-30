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

use ContractSuite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../bin/lib/ContractSuite.php';

/**
 * Test list for the two things that decide whether the contract suite is
 * delivered at all.
 *
 * > R-PROD-12: davServices MUSS eine wiederverwendbare Testsuite mitliefern,
 * > gegen die jede Backend-Implementierung von davCore ihre
 * > Vertragskonformität nachweist.
 *
 * **"Mitliefern" is a claim about the package, not about the repository.**
 * The suite can be written, reviewed and run on every push and still reach
 * nobody, because two unrelated mechanisms each remove it on their own:
 *
 * - **`export-ignore`** keeps a tree out of `git archive`, which is the
 *   tarball packagist.org serves. A suite under such a tree is not in the
 *   download at all, so no amount of autoloading will find it.
 * - **`autoload-dev`** is applied by Composer to the root package only. A
 *   suite mapped there is loadable by its own repository and by nobody who
 *   requires it — the one audience the requirement names.
 *
 * Both are invisible from inside the repository: every local gate passes,
 * the suite runs green, and the consumer gets nothing. So the gate asks the
 * two questions a consumer would ask, and this list holds the asking to what
 * it has to get right.
 *
 * ## Why git is asked rather than imitated
 *
 * {@see ContractSuite::missingFromTheArchive()} reads the output of
 * `git check-attr export-ignore`. Matching `.gitattributes` patterns is
 * git's own job — the file in this repository already depends on one of its
 * subtler rules, that the last matching pattern for an attribute wins — and
 * a second implementation of that matching would be a second thing to get
 * wrong. The gate therefore asks git and interprets the answer, and what is
 * tested here is the interpretation.
 *
 * **A path git said nothing about counts as missing.** An unanswered
 * question is not a pass: if `check-attr` is handed a path it does not
 * report on, the gate knows nothing about that path, and knowing nothing is
 * exactly the state the requirement is there to prevent.
 *
 * ## And why the question is asked about every directory on the way
 *
 * The first version of this gate asked `check-attr` about each contract file
 * and nothing else. It passed with `/contract export-ignore` in place — the
 * exact fault it exists to catch — because **a directory pattern does not
 * match the files inside it**, which gitattributes(5) states of its own
 * syntax:
 *
 * > patterns that match a directory do not recursively match paths inside
 * > that directory
 *
 * So `/tests` matches the directory `tests` and git reports `unspecified`
 * for `tests/unit/Backend/MemoryAuthBackend.php`, which is in no archive at
 * all. The exclusion is real all the same: `git archive` walks down the tree
 * and drops any entry carrying the attribute, directory entries included —
 * "files and directories with the attribute `export-ignore` won't be added
 * to archive files" — and everything under a dropped directory goes with it.
 *
 * So a file is in the archive only if nothing on the way down to it is
 * excluded, and the gate asks about every one of those paths. It was checked
 * the other way round too, by building the archive: `contract/` arrives with
 * 16 entries and `tests/` with none.
 */
final class ContractSuiteTest extends TestCase
{
    /**
     * **A path git reports as `set` is not in the archive.**
     *
     * This is the state the suite was in: present in every checkout, absent
     * from every download.
     */
    public function testAPathMarkedExportIgnoreIsMissingFromTheArchive(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "contract/X.php: export-ignore: set\n",
            ['contract/X.php'],
        );

        self::assertSame(['contract/X.php'], $missing);
    }

    /**
     * **A file under an excluded directory is missing, though nothing is set
     * on the file itself.**
     *
     * This is `/contract export-ignore` — the one fault the gate exists to
     * catch, and the one its first version passed. git reports the directory
     * as `set` and the file as `unspecified`, because a pattern is matched
     * against one path at a time and `/contract` is not a pattern for
     * anything below it. `git archive` never reaches the file: it drops the
     * directory entry and everything under it goes with it.
     */
    public function testAFileUnderAnExcludedDirectoryIsMissing(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "contract: export-ignore: set\n"
            . "contract/Backend: export-ignore: unspecified\n"
            . "contract/Backend/X.php: export-ignore: unspecified\n",
            ['contract/Backend/X.php'],
        );

        self::assertSame(['contract/Backend/X.php'], $missing);
    }

    /**
     * **And so is one whose intermediate directory is excluded**, which is
     * the same rule one level down and the reason the walk cannot stop at
     * the top of the tree.
     */
    public function testAFileUnderAnExcludedSubdirectoryIsMissing(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "contract: export-ignore: unspecified\n"
            . "contract/Backend: export-ignore: set\n"
            . "contract/Backend/X.php: export-ignore: unspecified\n",
            ['contract/Backend/X.php'],
        );

        self::assertSame(['contract/Backend/X.php'], $missing);
    }

    /**
     * **A file ships when nothing on the way down to it is excluded**, which
     * is the state this repository is in and the only state that counts as
     * delivered.
     */
    public function testAFileShipsWhenNothingOnTheWayDownIsExcluded(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "contract: export-ignore: unspecified\n"
            . "contract/Backend: export-ignore: unspecified\n"
            . "contract/Backend/X.php: export-ignore: unspecified\n",
            ['contract/Backend/X.php'],
        );

        self::assertSame([], $missing);
    }

    /**
     * **A directory git was not asked about leaves its files unanswered.**
     *
     * The gate builds the list of paths to ask about from the files it
     * found. If that list were built wrongly — a missing parent, a path
     * spelled with the platform's separator — the answer would be silent
     * about the very directory that excludes everything, so silence has to
     * count against the file rather than for it.
     */
    public function testAFileWhoseParentWentUnansweredIsMissing(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "contract/Backend/X.php: export-ignore: unspecified\n",
            ['contract/Backend/X.php'],
        );

        self::assertSame(['contract/Backend/X.php'], $missing);
    }

    /**
     * **The paths to ask git about are the file and every directory above
     * it**, named from the top down so that a failure reads the way the
     * archive is walked.
     *
     * @param string $file as the gate found it
     * @param list<string> $wanted what has to be asked about
     */
    #[DataProvider('filesAndTheirWayDown')]
    public function testThePathsToAskAboutAreTheFileAndEveryDirectoryAboveIt(
        string $file,
        array $wanted,
    ): void {
        self::assertSame($wanted, ContractSuite::pathsDownTo($file));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function filesAndTheirWayDown(): iterable
    {
        yield 'at the root' => ['X.php', ['X.php']];

        yield 'one directory deep' => [
            'contract/X.php',
            ['contract', 'contract/X.php'],
        ];

        yield 'three directories deep' => [
            'contract/Dav/Collation/CollationContract.php',
            [
                'contract',
                'contract/Dav',
                'contract/Dav/Collation',
                'contract/Dav/Collation/CollationContract.php',
            ],
        ];
    }

    /**
     * **And a path with no opinion on it ships.**
     *
     * `unspecified` is what git says about a path no pattern matches, which
     * is the normal state of a tree nobody excluded.
     */
    public function testAPathNoPatternMatchesIsInTheArchive(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "X.php: export-ignore: unspecified\n",
            ['X.php'],
        );

        self::assertSame([], $missing);
    }

    /**
     * **So does a path an explicit `-export-ignore` won back.**
     *
     * A later `-export-ignore` line is how a single tree is carved out of a
     * wider exclusion, and git reports the result as `unset` rather than as
     * no opinion at all. Treating that as missing would forbid the one
     * arrangement that keeps the exclusion list short.
     */
    public function testAPathWonBackByAnUnsetIsInTheArchive(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "X.php: export-ignore: unset\n",
            ['X.php'],
        );

        self::assertSame([], $missing);
    }

    /**
     * **And so does a path git attached a value to.**
     *
     * `.gitattributes` may write `export-ignore=yes`, and git then reports
     * the value rather than `set`. `export-ignore` is read by git as a flag,
     * so any value at all excludes the path — which means the gate must not
     * read "anything other than `set`" as "ships".
     */
    public function testAPathWithAnAttributeValueIsMissingFromTheArchive(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "X.php: export-ignore: yes\n",
            ['X.php'],
        );

        self::assertSame(['X.php'], $missing);
    }

    /**
     * **A line that is not an answer does not end the reading.**
     *
     * `check-attr` writes one path per line, but a shell that folded a
     * warning into the same pipe puts that warning first. A reader that
     * stopped at the first unreadable line would then learn nothing about
     * any path — and because an unanswered path counts as missing, the gate
     * would fail with every contract named, which reads as a broken package
     * rather than as a broken pipe.
     */
    public function testALineThatIsNotAnAnswerDoesNotEndTheReading(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "warning: something on the same pipe\n"
            . "a.php: export-ignore: unspecified\n",
            ['a.php'],
        );

        self::assertSame([], $missing);
    }

    /**
     * **The state is read from the right-hand end of the line.**
     *
     * A file name may contain a colon, so the text `git check-attr` puts
     * between a path and its state can occur inside the path as well. Read
     * from the left, this line would be split at the first occurrence: the
     * path would come back as `odd` and the state as
     * `set: export-ignore: unspecified`, which is no state at all — so a
     * file that ships would be reported as missing, and the one below, which
     * does not, as shipping.
     */
    public function testTheStateIsReadFromTheRightHandEndOfTheLine(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "odd: export-ignore: set: export-ignore: unspecified\n",
            ['odd: export-ignore: set'],
        );

        self::assertSame([], $missing);
    }

    /**
     * **A carriage return is not part of the verdict.**
     *
     * The gate runs on Windows as readily as on CI, where the same pipe
     * arrives with `\r\n` line endings. Without trimming, every state would
     * read as `unspecified\r`, every path would count as shipping, and the
     * gate would pass on a package that contains nothing.
     */
    public function testACarriageReturnDoesNotChangeTheVerdict(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "a.php: export-ignore: set\r\nb.php: export-ignore: unspecified\r\n",
            ['a.php', 'b.php'],
        );

        self::assertSame(['a.php'], $missing);
    }

    /**
     * **A path git did not report on counts as missing.**
     *
     * The gate hands `check-attr` a list and reads the answer back. If an
     * entry of that list is not in the answer — a misspelling, a path git
     * skipped, a truncated pipe — the gate has learned nothing about it, and
     * silence must not be the same as success.
     */
    public function testAPathGitDidNotAnswerAboutCountsAsMissing(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "One.php: export-ignore: unspecified\n",
            ['One.php', 'Two.php'],
        );

        self::assertSame(['Two.php'], $missing);
    }

    /**
     * **Nothing asked about is nothing missing.**
     *
     * The empty case is here because the gate's own failure mode would
     * otherwise be silence: a run that found no contract files at all would
     * report a clean archive, which is true and useless. The gate counts the
     * files it found separately, and this pins the half that belongs here.
     */
    public function testAskingAboutNothingFindsNothingMissing(): void
    {
        self::assertSame([], ContractSuite::missingFromTheArchive('', []));
    }

    /**
     * **The answer is in the order it was asked**, so a failure reads as the
     * list the caller handed over rather than as whatever order git chose.
     */
    public function testTheMissingPathsComeBackInTheOrderTheyWereAsked(): void
    {
        $missing = ContractSuite::missingFromTheArchive(
            "b.php: export-ignore: set\na.php: export-ignore: set\n",
            ['a.php', 'b.php'],
        );

        self::assertSame(['a.php', 'b.php'], $missing);
    }

    /**
     * **A line that is not an answer is not read as one.**
     *
     * `check-attr` writes one path per line and nothing else, but a shell
     * that folded a warning into the same pipe would hand this function a
     * line with no attribute on it. Such a line says nothing about any path,
     * so it must leave the verdict alone rather than register as an answer
     * for the path whose name it happens to contain.
     *
     * @param string $output what arrived on the pipe
     */
    #[DataProvider('linesThatAreNotAnswers')]
    public function testALineThatIsNotAnAnswerLeavesThePathUnanswered(string $output): void
    {
        self::assertSame(
            ['a.php'],
            ContractSuite::missingFromTheArchive($output, ['a.php']),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linesThatAreNotAnswers(): iterable
    {
        yield 'a bare path'            => ["a.php\n"];
        yield 'another attribute'      => ["a.php: text: set\n"];
        yield 'a warning on the pipe'  => ["warning: a.php is outside the work tree\n"];
        yield 'nothing at all'         => [''];
    }

    /**
     * **A prefix under `autoload` is one a consumer can load.**
     *
     * This is the mapping Composer writes into the vendor autoloader of
     * every project that requires the package, which is what makes the suite
     * reusable rather than merely public.
     */
    public function testAPrefixUnderAutoloadIsLoadableByAConsumer(): void
    {
        $paths = ContractSuite::consumerPathsFor(
            ['autoload' => ['psr-4' => ['DavServices\\Contract\\' => 'contract/']]],
            'DavServices\\Contract\\',
        );

        self::assertSame(['contract/'], $paths);
    }

    /**
     * **A prefix under `autoload-dev` is one a consumer cannot load.**
     *
     * Composer applies `autoload-dev` to the root package only. This was the
     * second half of the fault: the suite was mapped as a development
     * namespace, so it loaded in its own repository — where every test runs
     * and every gate is green — and in no project that required it.
     */
    public function testAPrefixUnderAutoloadDevIsNotLoadableByAConsumer(): void
    {
        $paths = ContractSuite::consumerPathsFor(
            ['autoload-dev' => ['psr-4' => ['DavServices\\Tests\\Unit\\' => 'tests/unit/']]],
            'DavServices\\Tests\\Unit\\',
        );

        self::assertSame([], $paths);
    }

    /**
     * **Several directories behind one prefix all come back.**
     *
     * PSR-4 in `composer.json` takes either a string or a list, and a gate
     * that understood only the string form would report a correctly mapped
     * suite as unmapped the day somebody split it in two.
     */
    public function testAPrefixMappedToSeveralDirectoriesKeepsThemAll(): void
    {
        $paths = ContractSuite::consumerPathsFor(
            ['autoload' => ['psr-4' => ['DavServices\\Contract\\' => ['contract/', 'extra/']]]],
            'DavServices\\Contract\\',
        );

        self::assertSame(['contract/', 'extra/'], $paths);
    }

    /**
     * **A list with something unusable in the middle comes back as a list.**
     *
     * `array_filter()` keeps the keys of what it keeps, so dropping entry 1
     * of three leaves keys 0 and 2 — and a caller that printed that as "the
     * directories this prefix maps to" would be naming positions nobody
     * wrote. The gap only shows when the unusable entry is between two good
     * ones, which is why the case above it, with nothing good at all, could
     * not find this.
     */
    public function testAListWithSomethingUnusableInTheMiddleComesBackAsAList(): void
    {
        $paths = ContractSuite::consumerPathsFor(
            ['autoload' => ['psr-4' => ['DavServices\\Contract\\' => ['contract/', 7, 'extra/']]]],
            'DavServices\\Contract\\',
        );

        self::assertSame(['contract/', 'extra/'], $paths);
    }

    /**
     * **And a prefix nobody mapped comes back as nothing.**
     *
     * Each shape below is a `composer.json` that maps the prefix nowhere a
     * consumer could reach, including the three ways the key can be absent
     * and a manifest that is not even an object — `json_decode()` promises
     * nothing, and a gate that assumed otherwise would fail by crashing
     * rather than by saying what is wrong.
     *
     * @param mixed $composer the decoded manifest
     */
    #[DataProvider('manifestsThatMapNothing')]
    public function testAPrefixNobodyMappedComesBackAsNothing(mixed $composer): void
    {
        self::assertSame([], ContractSuite::consumerPathsFor($composer, 'DavServices\\Contract\\'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function manifestsThatMapNothing(): iterable
    {
        yield 'not an object at all' => ['composer.json'];
        yield 'no autoload key'   => [[]];
        yield 'no psr-4 key'      => [['autoload' => ['classmap' => ['contract/']]]];
        yield 'another prefix'    => [['autoload' => ['psr-4' => ['DavServices\\' => 'src/davservices/']]]];
        yield 'autoload not a map' => [['autoload' => 'contract/']];
        yield 'psr-4 not a map'   => [['autoload' => ['psr-4' => 'contract/']]];
        yield 'a path that is not a string' => [['autoload' => ['psr-4' => ['DavServices\\Contract\\' => [7]]]]];
        yield 'a mapping that is neither a directory nor a list' => [['autoload' => ['psr-4' => ['DavServices\\Contract\\' => 7]]]];
    }
}
