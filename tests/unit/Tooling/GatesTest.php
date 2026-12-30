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

use Gates;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../bin/lib/Gates.php';

/**
 * Test list for what is checked before a commit and before a push.
 *
 * **The point of running the gates locally is to learn the answer before
 * GitHub does.** The point of splitting them in two is that a check nobody
 * waits for is a check somebody turns off: `git commit --no-verify` is one
 * flag away, and a hook that costs minutes teaches people to reach for it.
 *
 * The requirements already draw that line for the slowest gate of all —
 * R-QS-26: „Der Mutationslauf ist zu langsam für jeden Commit und läuft
 * nächtlich sowie vor jedem Release." The same reasoning puts the sharded
 * coverage run and the fuzz sweep before a **push** rather than before every
 * commit, and leaves the gates that cost seconds where a mistake is made.
 *
 * ## What these tests hold it to
 *
 * - **a commit is checked by gates CI also runs**, so passing here cannot
 *   mean something different from passing there;
 * - **a push runs `composer check` itself**, rather than a list beside it
 *   that somebody has to remember to keep in step;
 * - **the slow gates are named and excluded on purpose**, not forgotten;
 * - **every gate named exists**, because a typo in a hook is a hook that
 *   fails for the wrong reason;
 * - **a version tag runs every check the pipeline runs**, which is
 *   R-REL-08's second sentence and the one thing on this list that was
 *   false when it was written.
 */
final class GatesTest extends TestCase
{
    /**
     * **A push runs the gates that fit inside the push.**
     *
     * The first version of this ran the whole of `composer check`, and a
     * measurement killed it: git opens the connection to the remote *before*
     * the `pre-push` hook, because it has to tell the hook what would be
     * pushed. Five minutes of coverage shards later the server had given up —
     * "Connection to github.com closed by remote host" — and the push failed
     * **after** every gate passed.
     *
     * **A hook that can make a good push fail is worse than a hook that
     * checks less.** So the push stage holds what answers in about a minute,
     * and the full `check` stays what CI runs and what a developer runs by
     * hand.
     */
    public function testAPushRunsTheGatesThatFitInsideThePush(): void
    {
        $gates = Gates::before('push', self::manifest());

        self::assertSame('gates:push', Gates::scriptFor('push'));
        self::assertContains('test', $gates);
        self::assertContains('check:fuzz', $gates);
        self::assertContains('check:autoload', $gates);
    }

    /**
     * **And it does not run the coverage shards**, for the reason above: they
     * take minutes, and the minutes are spent on a connection that is already
     * open and waiting.
     */
    public function testAPushDoesNotRunTheCoverageShards(): void
    {
        $gates = Gates::before('push', self::manifest());

        self::assertNotContains('test:coverage', $gates);
        self::assertNotContains('check', $gates);
        self::assertNotContains('mutation', $gates);
    }

    /**
     * **A push checks everything a commit checks, and more.** A commit may
     * have been made with `--no-verify`, so the push cannot assume the quick
     * gates have run.
     */
    public function testAPushChecksEverythingACommitChecksAndMore(): void
    {
        $commit = Gates::before('commit', self::manifest());
        $push = Gates::before('push', self::manifest());

        foreach ($commit as $gate) {
            // The closing notice names its own stage, so it is the one step
            // that differs on purpose.
            if (str_starts_with($gate, 'php ')) {
                continue;
            }

            self::assertContains($gate, $push, $gate);
        }

        self::assertGreaterThan(count($commit), count($push));
    }

    /**
     * **A commit is checked by the gates that cost seconds.**
     */
    public function testACommitIsCheckedByTheGatesThatCostSeconds(): void
    {
        $gates = Gates::before('commit', self::manifest());

        self::assertNotSame([], $gates);
        self::assertSame($gates, array_values(array_unique($gates)));
        self::assertSame('gates:commit', Gates::scriptFor('commit'));
    }

    /**
     * **Every gate either stage runs is one `composer check` runs too.** A
     * local check that enforced something CI does not would refuse work that
     * is perfectly good; one that enforced less would be a false green. This
     * is what keeps the two stages honest now that neither of them is simply
     * `check` itself.
     *
     * @param non-empty-string $stage
     */
    #[DataProvider('everyStage')]
    public function testEveryGateAStageRunsIsOneTheWholeCheckRunsToo(string $stage): void
    {
        $check = self::scripts()['check'] ?? null;

        self::assertIsArray($check);

        $inCheck = [];

        foreach ($check as $entry) {
            self::assertIsString($entry);

            $inCheck[] = ltrim($entry, '@');
        }

        foreach (Gates::before($stage, self::manifest()) as $gate) {
            if (str_starts_with($gate, 'php ')) {
                continue;
            }

            self::assertContains(self::AS_CHECK_HAS_IT[$gate] ?? $gate, $inCheck, $gate);
        }
    }

    /**
     * The one gate a stage runs under a different name than `check` does, and
     * it is named here rather than waved through.
     *
     * `check` runs the suite **with** coverage, because the 100% floor is one
     * of the things R-QS-30 makes break the build. A push runs the same suite
     * without it, which is the same tests and a tenth of the time: the floor
     * is what cannot be had in a minute, not the tests. Anything else that
     * stopped matching would fail the test above, which is the point of
     * spelling this out instead of loosening the comparison.
     *
     * @var array<string, string>
     */
    private const AS_CHECK_HAS_IT = ['test' => 'test:coverage'];

    /**
     * **And every gate named is a script that exists.** A typo would make the
     * hook fail for a reason that has nothing to do with the code.
     *
     * @param non-empty-string $stage
     */
    #[DataProvider('everyStage')]
    public function testEveryGateNamedIsAScriptThatExists(string $stage): void
    {
        $scripts = self::scripts();

        foreach (Gates::before($stage, self::manifest()) as $gate) {
            if (str_starts_with($gate, 'php ')) {
                continue;
            }

            self::assertArrayHasKey($gate, $scripts, $gate);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function everyStage(): iterable
    {
        foreach (Gates::STAGES as $stage) {
            yield $stage => [$stage];
        }
    }

    /**
     * **The slow gates are left out of a commit on purpose.**
     *
     * R-QS-26 draws this line for the mutation run, and the same reasoning
     * reaches the sharded coverage run — minutes, because Xdebug's branch
     * check makes every call slower than the last — and the fuzz sweep, which
     * spends tens of thousands of runs. Both belong to a push, where they are
     * paid for once per claim rather than once per save point.
     */
    public function testTheSlowGatesAreLeftOutOfACommitOnPurpose(): void
    {
        $gates = Gates::before('commit', self::manifest());

        self::assertNotContains('test:coverage', $gates);
        self::assertNotContains('check:coverage', $gates);
        self::assertNotContains('check:fuzz', $gates);
        self::assertNotContains('mutation', $gates);
    }

    /**
     * **The mutation gate gives PHP more memory than the default, because its
     * own report needs it.**
     *
     * Measured on 23.11.2026: a full run over `src/` generates 8951 mutants,
     * finishes them all, prints its figures — 97% MSI and 98% covered, both
     * over the thresholds this gate sets — and then dies writing a report:
     *
     * > PHP Fatal error: Allowed memory size of 536870912 bytes exhausted
     * > (tried to allocate 12587008 bytes) in
     * > vendor/thecodingmachine/safe/generated/8.1/json.php
     *
     * The run exits 255 all the same, so **a gate that had passed reported
     * failure**, which is worse than one that does not run: the figures were
     * there to read and the exit code said to ignore them.
     *
     * **The figure is measured rather than guessed.** The same run with the
     * limit raised finishes and reports `Memory: 0.54GB` — so the gate wants
     * about 540 MB and the default offers 512, and it was failing by some
     * twenty-eight. `1G` is not quite twice what was measured, which is
     * headroom for a tree that grows rather than a number chosen to look
     * generous.
     *
     * The limit belongs on the invocation rather than in `php.ini`, because a
     * gate that needs an environment nobody can see from the repository is a
     * gate that works on one machine.
     */
    public function testTheMutationGateRaisesTheMemoryLimit(): void
    {
        $mutation = self::scripts()['mutation'] ?? null;

        self::assertIsArray($mutation);

        $running = array_values(array_filter(
            $mutation,
            static fn (mixed $step): bool => is_string($step) && str_contains($step, 'infection '),
        ));

        $step = $running[0] ?? self::fail('One step of the mutation gate runs Infection.');

        self::assertCount(1, $running, 'Only one step of it runs Infection.');
        self::assertStringContainsString('-d memory_limit=', $step);
    }

    /**
     * **An unknown stage is refused**, so that a hook named after something
     * nobody wrote is an error rather than a hook that checks nothing.
     */
    public function testAnUnknownStageIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no gates/');

        Gates::scriptFor('merge');
    }

    /**
     * **A stage the manifest does not define is refused**, and the message
     * names the script that is missing. Somebody renaming a Composer script
     * would otherwise get a hook that quietly checked nothing.
     */
    public function testAStageTheManifestDoesNotDefineIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/gates:commit/');

        Gates::before('commit', ['scripts' => ['check' => []]]);
    }

    /**
     * **It says what only CI can try**, because a green run here is not a
     * green run there and a hook that implied otherwise would be the most
     * expensive kind of wrong.
     *
     * The other PHP versions and Litmus are out of reach on any one machine.
     * `intl` is the interesting one: R-ENV-03 asks that the library work
     * without it, and CI proves both sides — so whichever side this machine
     * is on, the other is the one it cannot speak for.
     */
    public function testItSaysWhatOnlyTheCiCanTry(): void
    {
        $withIntl = implode(' | ', Gates::whatOnlyTheCiCanTry(true));
        $without = implode(' | ', Gates::whatOnlyTheCiCanTry(false));

        self::assertStringContainsString('8.3', $withIntl);
        self::assertStringContainsString('8.4', $withIntl);
        self::assertStringContainsString('Litmus', $withIntl);

        self::assertStringContainsString('without intl', $withIntl);
        self::assertStringContainsString('with intl', $without);
        self::assertStringNotContainsString('without intl', $without);
    }

    /**
     * **A manifest whose `scripts` are no list defines no gates**, and the
     * refusal names the stage. This reads a file somebody can edit, so what it
     * cannot read it says so about rather than running the empty list it would
     * otherwise come to.
     */
    public function testAManifestWithoutScriptsDefinesNoGates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The manifest defines no "gates:commit".');

        Gates::before('commit', ['scripts' => 'not a list of scripts']);
    }

    /**
     * **And a step that is no command is refused rather than read as none.**
     * An entry that is not a string used to come back as the empty name, which
     * is a gate nobody can run and a hook that would print a blank line where
     * a check should be.
     */
    public function testAStepThatIsNoCommandIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('holds a step that is no command');

        Gates::before('commit', ['scripts' => ['gates:commit' => [['not a command']]]]);
    }

    /**
     * `composer.json`, decoded. The one source of truth for what a stage
     * runs, which is why these tests read it rather than a list of their own.
     *
     * @return array<array-key, mixed>
     */
    private static function manifest(): array
    {
        $json = file_get_contents(__DIR__ . '/../../../composer.json');

        self::assertIsString($json);

        $manifest = json_decode($json, true);

        self::assertIsArray($manifest);

        return $manifest;
    }

    /**
     * Its `scripts` block.
     *
     * @return array<array-key, mixed>
     */
    private static function scripts(): array
    {
        $scripts = self::manifest()['scripts'] ?? null;

        self::assertIsArray($scripts);

        return $scripts;
    }

    /**
     * **Every file a script runs is found.**
     *
     * The files are what a workflow can be held to. A workflow names the
     * command it runs, and `php bin/check-layers.php` in a YAML file is the
     * same string as in `composer.json` — whereas a Composer script name may
     * or may not appear, depending on whether the workflow calls the script
     * or the command behind it.
     */
    public function testEveryFileAScriptRunsIsFound(): void
    {
        $manifest = ['scripts' => ['check' => ['@php bin/one.php', '@php bin/two.php']]];

        self::assertSame(['bin/one.php', 'bin/two.php'], Gates::filesRunBy('check', $manifest));
    }

    /**
     * **A reference to another script is followed.**
     *
     * `composer check` is almost nothing but references, so a reading that
     * stopped at the first one would find no files at all and hold every
     * workflow to nothing.
     */
    public function testAReferenceToAnotherScriptIsFollowed(): void
    {
        $manifest = ['scripts' => [
            'check' => ['@check:deps', '@php bin/direct.php'],
            'check:deps' => 'php bin/deps.php',
        ]];

        self::assertSame(['bin/deps.php', 'bin/direct.php'], Gates::filesRunBy('check', $manifest));
    }

    /**
     * **A file reached two ways is named once.**
     */
    public function testAFileReachedTwoWaysIsNamedOnce(): void
    {
        $manifest = ['scripts' => [
            'check' => ['@check:deps', '@check:again'],
            'check:deps' => 'php bin/deps.php',
            'check:again' => 'php bin/deps.php',
        ]];

        self::assertSame(['bin/deps.php'], Gates::filesRunBy('check', $manifest));
    }

    /**
     * **A step that runs no file is stepped over.**
     *
     * `composer validate`, `php-cs-fixer` and `@putenv` are all steps of
     * `check` and none of them names a file of this repository. Stepped
     * over, not broken off: `@putenv XDEBUG_MODE=coverage` is the *first*
     * step of `test:coverage`, so a reading that stopped there would lose
     * the whole coverage run.
     *
     * @param list<string> $steps what the script holds
     */
    #[DataProvider('stepsThatRunNoFile')]
    public function testAStepThatRunsNoFileIsSteppedOver(array $steps): void
    {
        $manifest = ['scripts' => ['check' => $steps]];

        self::assertSame(['bin/after.php'], Gates::filesRunBy('check', $manifest));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function stepsThatRunNoFile(): iterable
    {
        yield 'an environment variable' => [['@putenv XDEBUG_MODE=off', '@php bin/after.php']];
        yield 'a Composer command' => [['composer validate --strict', '@php bin/after.php']];
        yield 'a vendor tool' => [['php-cs-fixer fix --dry-run --diff', '@php bin/after.php']];
        yield 'a reference to nothing' => [['@nobody:defined', '@php bin/after.php']];
    }

    /**
     * **A script that refers to itself does not loop.**
     *
     * Nothing in this manifest does, and nothing should have to check before
     * adding a reference.
     */
    public function testAScriptThatRefersToItselfDoesNotLoop(): void
    {
        $manifest = ['scripts' => [
            'check' => ['@check', '@php bin/one.php'],
        ]];

        self::assertSame(['bin/one.php'], Gates::filesRunBy('check', $manifest));
    }

    /**
     * **A script the manifest does not define is refused.**
     *
     * Refused rather than answered with nothing: a caller that asked after
     * the wrong name would otherwise be told that script runs no files, and
     * hold every workflow to an empty list.
     */
    public function testAScriptTheManifestDoesNotDefineRunsNothing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The manifest defines no "check".');

        Gates::filesRunBy('check', ['scripts' => []]);
    }

    /**
     * **A step that is no command is refused here too.**
     *
     * The same answer {@see Gates::before()} gives, for the same reason: a
     * step with no command in it is a gate nobody can run, and stepping over
     * it would take a check out of the list while still reporting the list
     * complete. That is the one wrong answer this reading must not give,
     * because a release is what hangs on it.
     */
    public function testAStepThatIsNoCommandIsRefusedWhenFollowed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"check" holds a step that is no command.');

        Gates::filesRunBy('check', ['scripts' => ['check' => [null, '@php bin/one.php']]]);
    }

    /**
     * **A workflow that names every file misses none.**
     */
    public function testAWorkflowThatNamesEveryFileMissesNone(): void
    {
        $workflow = "steps:\n  - run: php bin/one.php\n  - run: php bin/two.php\n";

        self::assertSame([], Gates::filesMissingFrom($workflow, ['bin/one.php', 'bin/two.php'], []));
    }

    /**
     * **A workflow names what it does not run.**
     *
     * In the order asked after, so a message reads down the list of checks
     * rather than down the workflow.
     */
    public function testAWorkflowNamesWhatItDoesNotRun(): void
    {
        $workflow = "steps:\n  - run: php bin/two.php\n";

        self::assertSame(
            ['bin/one.php', 'bin/three.php'],
            Gates::filesMissingFrom($workflow, ['bin/one.php', 'bin/two.php', 'bin/three.php'], []),
        );
    }

    /**
     * **A file named in a comment does not count as run.**
     *
     * `docs.yml` mentions `bin/check-docblocks.php` in its header comment to
     * say where the API documentation comes from, and a reading that took
     * that for a step would call that workflow a gate run.
     */
    public function testAFileNamedOnlyInACommentIsNotRun(): void
    {
        $workflow = "# built from what php bin/one.php enforces\nsteps:\n  - run: php bin/two.php\n";

        self::assertSame(
            ['bin/one.php'],
            Gates::filesMissingFrom($workflow, ['bin/one.php', 'bin/two.php'], []),
        );
    }

    /**
     * **A workflow that calls a Composer script runs everything it runs.**
     *
     * This is the form that takes the list out of the workflow altogether.
     * A workflow naming `php bin/check-layers.php` has copied one line of
     * `composer.json`; a workflow naming `composer check` has copied none,
     * and cannot fall behind. Reading only the file paths would have called
     * that second workflow empty and reported every check as missing — the
     * most misleading answer available, because it is wrong about the one
     * arrangement that cannot drift.
     */
    public function testAWorkflowThatCallsAComposerScriptRunsWhatItRuns(): void
    {
        $manifest = ['scripts' => [
            'check' => ['@check:deps', '@php bin/two.php'],
            'check:deps' => 'php bin/one.php',
        ]];

        self::assertSame(
            [],
            Gates::filesMissingFrom("steps:\n  - run: composer check\n", ['bin/one.php', 'bin/two.php'], $manifest),
        );
    }

    /**
     * **And only what that script runs.**
     *
     * `ci.yml` calls `composer check:fuzz` and not `composer check`, so a
     * reading that took any Composer call for the whole of `check` would
     * declare the pipeline complete whatever it left out.
     */
    public function testAComposerScriptCoversOnlyItsOwnFiles(): void
    {
        $manifest = ['scripts' => [
            'check' => ['@check:deps', '@php bin/two.php'],
            'check:deps' => 'php bin/one.php',
        ]];

        self::assertSame(
            ['bin/two.php'],
            Gates::filesMissingFrom(
                "steps:\n  - run: composer check:deps\n",
                ['bin/one.php', 'bin/two.php'],
                $manifest,
            ),
        );
    }

    /**
     * **A Composer script the manifest does not define covers nothing.**
     *
     * Stepped over rather than refused: a workflow may call any script it
     * likes, including `composer install`, and a reading that threw on the
     * first one it did not recognise would hold no workflow to anything.
     */
    public function testAnUnknownComposerScriptCoversNothing(): void
    {
        self::assertSame(
            ['bin/one.php'],
            Gates::filesMissingFrom("steps:\n  - run: composer install\n", ['bin/one.php'], ['scripts' => []]),
        );
    }

    /**
     * **An indented comment does not count either.**
     *
     * Every comment in these workflows is indented — they sit inside a
     * `steps:` list — so a reading that only recognised a comment at column
     * zero would recognise none of them. `ci.yml` carries
     * `# R-QS-19: fuzzing the iCalendar and vCard parsers.` six spaces in.
     */
    public function testAnIndentedCommentIsNotRun(): void
    {
        $workflow = "steps:\n      # php bin/one.php would do it\n      - run: php bin/two.php\n";

        self::assertSame(
            ['bin/one.php'],
            Gates::filesMissingFrom($workflow, ['bin/one.php', 'bin/two.php'], []),
        );
    }

    /**
     * **A script whose name holds a pattern character is matched as a name.**
     *
     * Composer puts no restriction on a script's name, and these are built
     * into a pattern. Unescaped, `check.all` would match `checkXall` — so a
     * workflow calling one script would be credited with another's files.
     * Found by mutation, not by a name this manifest actually has.
     */
    public function testAScriptNameIsNotReadAsAPattern(): void
    {
        $manifest = ['scripts' => [
            'check.all' => 'php bin/one.php',
        ]];

        self::assertSame(
            ['bin/one.php'],
            Gates::filesMissingFrom("steps:\n  - run: composer checkXall\n", ['bin/one.php'], $manifest),
        );
    }

    /**
     * **A circle through two scripts does not loop either.**
     *
     * The one-step circle is the easy half. What the followed scripts are
     * kept in has to be *added to* on the way down, and a case that only
     * ever goes one step deep cannot tell that from starting the list over
     * at each step — which loops for ever on `a` → `b` → `a`.
     *
     * **This case kills its mutants by exhaustion, and the figure says so.**
     * Infection reports the two that drop the list — `[$script]` and
     * `[$seen, $script]` — as *errored* rather than killed, and counts an
     * errored mutant as detected. Probed by hand on 30.12.2026: both end at
     * "Allowed memory size exhausted", exit 255, because the mutation makes
     * the recursion endless. They do not get through, so the count is not
     * wrong — but an errored mutant is weaker evidence than a failing
     * assertion, and the only thing there is to assert about an endless
     * recursion is that it ends, which is what this case does by answering
     * at all.
     */
    public function testACircleThroughTwoScriptsDoesNotLoop(): void
    {
        $manifest = ['scripts' => [
            'check' => ['@check:a', '@php bin/one.php'],
            'check:a' => ['@check:b'],
            'check:b' => ['@check:a', '@php bin/two.php'],
        ]];

        self::assertSame(['bin/two.php', 'bin/one.php'], Gates::filesRunBy('check', $manifest));
    }

    /**
     * **A version tag runs every check the pipeline runs.**
     *
     * > R-REL-08: Bei jedem Versions-Tag MUSS die Pipeline sämtliche
     * > Prüfungen erneut ausführen […] Ein Tag DARF NICHT etwas
     * > veröffentlichen, das die Pipeline zurückgewiesen hätte.
     *
     * The second sentence is the measurable one, and it names the standard:
     * **the pipeline**, which is `ci.yml` — what runs on every push and
     * every pull request. Whatever that would refuse, a tag must refuse too.
     *
     * This was false when written. `release.yml` ran four of the nine gate
     * scripts and left out the DocBlock check, the RFC matrix, the shipped
     * contract suite, the compatibility matrix, the fuzz sweep and the
     * Composer-free autoloader — six checks, under a step named "Re-run
     * every gate". A tag could therefore publish a package whose contract
     * suite does not reach a consumer, which is exactly what
     * `bin/check-contract-suite.php` exists to refuse.
     *
     * **The list asked after is `composer check`, and `ci.yml` is measured
     * against it too.** The first sentence of the requirement is absolute —
     * "sämtliche" means all of them, not all of them that one workflow
     * happens to call — and the manifest names that list itself: `check` is
     * described as "Runs every gate the CI pipeline enforces". Taking
     * `ci.yml` for the list instead missed the fuzz sweep in the first
     * draft, because `ci.yml` calls it as `composer check:fuzz` rather than
     * by path: six missing checks were reported where there were seven.
     *
     * **`quality.yml` is deliberately not asked.** It leaves out
     * `bin/test-costs.php`, and that stands: R-REL-08 binds a version tag,
     * R-QS-30 binds the checks "die den Build brechen", and the weekly run
     * breaks no build. No line carries a duty for it, and the fold refuses
     * nothing there that `bin/merge-coverage.php` and
     * `bin/check-coverage.php` do not refuse already.
     */
    public function testAVersionTagRunsEveryCheckThePipelineRuns(): void
    {
        $root = __DIR__ . '/../../../';
        $manifest = json_decode((string) file_get_contents($root . 'composer.json'), true);

        self::assertIsArray($manifest);

        $pipeline = (string) file_get_contents($root . '.github/workflows/ci.yml');
        $release = (string) file_get_contents($root . '.github/workflows/release.yml');

        $checks = Gates::filesRunBy('check', $manifest);

        self::assertNotSame([], $checks, 'check runs something');
        self::assertSame(
            [],
            Gates::filesMissingFrom($pipeline, $checks, $manifest),
            'the pipeline runs every check',
        );
        self::assertSame(
            [],
            Gates::filesMissingFrom($release, $checks, $manifest),
            'a tag publishes nothing the pipeline would have refused',
        );
    }
}
