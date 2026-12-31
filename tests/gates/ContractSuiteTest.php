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

/**
 * Counter-tests for `bin/check-contract-suite.php`.
 *
 * > R-PROD-12: davServices MUSS eine wiederverwendbare Testsuite mitliefern,
 * > gegen die jede Backend-Implementierung von davCore ihre
 * > Vertragskonformität nachweist.
 *
 * This is the gate the counter-tests were most owed, because it is the one
 * whose fault is invisible from inside: the suite can be written, reviewed
 * and run green on every push while being absent from every download. It
 * was, for months. A case that only ran the gate over this repository would
 * have been green through all of them.
 *
 * The tree is made a git repository, because the gate asks `git check-attr`
 * what `git archive` would leave out rather than imitating the attribute
 * rules — and a second implementation of those rules is the thing most
 * likely to be wrong.
 */
final class ContractSuiteTest extends GateTestCase
{
    /**
     * One contract, where the suite's own layout puts it.
     */
    private const FILE = 'contract/Backend/ThingContract.php';

    protected function gate(): string
    {
        return 'check-contract-suite.php';
    }

    /**
     * **A tree with no suite in it is refused, and that alone.**
     *
     * Every question below is vacuously satisfied by an empty tree: no file
     * is misnamed, no file is concrete, and `git archive` leaves nothing
     * out. A gate that passed loudest when there was nothing to check would
     * be worse than no gate.
     */
    public function testATreeWithNoSuiteIsRefused(): void
    {
        $files = self::files();
        unset($files[self::FILE]);

        self::assertRefused($this->ranOverRepository($files), 'contract/ holds no PHP file');
    }

    /**
     * **A namespace that disagrees with its directory is refused.**
     *
     * PSR-4 is what makes the suite loadable by somebody who never reads
     * this repository's layout, so a file whose namespace and directory
     * disagree is one a consumer's autoloader will not find — and the
     * autoloader here finds it anyway, because `autoload-dev` maps the tree
     * a second time.
     */
    public function testANamespaceThatDisagreesWithItsDirectoryIsRefused(): void
    {
        $files = self::files();
        $files[self::FILE] = self::contract('DavServices\\Contract');

        self::assertRefused(
            $this->ranOverRepository($files),
            'declares namespace DavServices\\Contract, PSR-4 wants DavServices\\Contract\\Backend',
        );
    }

    /**
     * **A concrete class in the suite is refused.**
     *
     * It would be collected and run by a consumer's PHPUnit as a test of
     * nothing: the suite describes what an implementation has to do, and
     * without one to point it at there is nothing to describe.
     */
    public function testAConcreteClassIsRefused(): void
    {
        $files = self::files();
        $files[self::FILE] = str_replace('abstract class', 'final class', self::contract());

        self::assertRefused(
            $this->ranOverRepository($files),
            "is not an abstract class — a consumer's PHPUnit would run it on nothing",
        );
    }

    /**
     * **A prefix the manifest maps nowhere is refused.**
     *
     * The second half of the fault that hid for months: `autoload-dev` loads
     * the suite here and nothing loads it there.
     */
    public function testAPrefixTheManifestMapsNowhereIsRefused(): void
    {
        $files = self::files();
        $files['composer.json'] = json_encode(
            ['autoload-dev' => ['psr-4' => ['DavServices\\Contract\\' => 'contract/']]],
            JSON_THROW_ON_ERROR,
        );

        self::assertRefused(
            $this->ranOverRepository($files),
            '"autoload" maps DavServices\\Contract\\ nowhere — a consumer cannot load the suite',
        );
    }

    /**
     * **A prefix mapped to another tree is refused, and the map is quoted.**
     */
    public function testAPrefixMappedElsewhereIsRefused(): void
    {
        $files = self::files();
        $files['composer.json'] = self::manifest('src/contract/');

        self::assertRefused(
            $this->ranOverRepository($files),
            'maps DavServices\\Contract\\ to src/contract/ rather than contract/',
        );
    }

    /**
     * **A file `git archive` drops is refused.**
     *
     * The exact state the suite was in: written, green, and in no download.
     */
    public function testAFileExcludedFromTheArchiveIsRefused(): void
    {
        $files = self::files();
        $files['.gitattributes'] = "contract/Backend/ThingContract.php export-ignore\n";

        self::assertRefused(
            $this->ranOverRepository($files),
            'contract/Backend/ThingContract.php  is excluded from `git archive` — it is in no download',
        );
    }

    /**
     * **A directory `git archive` drops takes its files with it.**
     *
     * The shape a gate asking only about files would miss: `git archive`
     * drops a whole subtree when the directory entry carries the attribute,
     * and a directory pattern never matches the files inside it. The file is
     * named in the report, because the file is what is missing.
     */
    public function testADirectoryExcludedFromTheArchiveIsRefused(): void
    {
        $files = self::files();
        $files['.gitattributes'] = "/contract export-ignore\n";

        self::assertRefused(
            $this->ranOverRepository($files),
            'contract/Backend/ThingContract.php  is excluded from `git archive` — it is in no download',
        );
    }

    /**
     * **A tree git cannot answer about is refused, not assumed.**
     *
     * A repository without git on the path is not one this question can be
     * answered in, and answering it wrongly would be worse than saying so.
     * Run over a tree that is no repository, which is the same answer from
     * git's side — and rests on the one thing about the machine these cases
     * assume: that the temporary directory is not itself inside a
     * repository. Where it were, git would answer about that one and this
     * case would fail saying the gate did not refuse, which is the right
     * thing for it to say.
     */
    public function testATreeGitCannotAnswerAboutIsRefused(): void
    {
        self::assertRefused($this->ranOver(self::files()), 'the archive cannot be inspected');
    }

    /**
     * **A suite that would reach a consumer is accepted.**
     */
    public function testASuiteThatWouldReachAConsumerIsAccepted(): void
    {
        self::assertAccepted($this->ranOverRepository(self::files()));
    }

    /**
     * **An export-ignore on something else is not this gate's business.**
     *
     * `/tests export-ignore` is what keeps a download from carrying this
     * repository's own suite, which is deliberate and is not what R-PROD-12
     * is about. A gate that refused any `export-ignore` would be a gate
     * against the attribute rather than against the promise.
     */
    public function testAnExportIgnoreOnAnotherTreeIsAccepted(): void
    {
        $files = self::files();
        $files['.gitattributes'] = "/tests export-ignore\n/.github export-ignore\n";

        self::assertAccepted($this->ranOverRepository($files));
    }

    /**
     * What the gate says about a tree that is a git repository.
     *
     * @param array<string, string> $files
     *
     * @return array{int, string}
     */
    private function ranOverRepository(array $files): array
    {
        $root = $this->treeWith($files);

        self::asARepository($root);

        return $this->ranIn($root);
    }

    /**
     * A tree the gate accepts.
     *
     * @return array<string, string>
     */
    private static function files(): array
    {
        return [
            self::FILE => self::contract(),
            'composer.json' => self::manifest('contract/'),
        ];
    }

    /**
     * One abstract contract, in the namespace its directory asks for unless
     * told otherwise.
     */
    private static function contract(string $namespace = 'DavServices\\Contract\\Backend'): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . $namespace . ";\n\n"
            . "abstract class ThingContract\n{\n}\n";
    }

    /**
     * A manifest mapping the suite's prefix to this path.
     */
    private static function manifest(string $path): string
    {
        return json_encode(
            ['autoload' => ['psr-4' => ['DavServices\\Contract\\' => $path]]],
            JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
        );
    }
}
