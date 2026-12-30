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

use CompatibilityMatrix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../bin/lib/CompatibilityMatrix.php';

/**
 * Test list for keeping the published compatibility matrix true.
 *
 * > R-REL-02: Eine Kompatibilitätsmatrix für davServices, PHP-Versionen und
 * > die mitgelieferten Referenz-Backends MUSS veröffentlicht werden.
 *
 * **This requirement exists in two wordings, and the one above is the
 * normative one.** `docs/requirements.md` carries "Status: normativ" and
 * names those three axes. The working copy under `.TODO/` names four — "die
 * Anwendung × davServices × PHP-Version × Datenbankdialekt" — and its own
 * header records that it was reconstructed from a session log on 14.12.2026
 * after a patch script emptied it, so the difference is a salvage artefact
 * and not a decision anybody took.
 *
 * The page therefore answers both, and
 * {@see CompatibilityMatrix::axesMissingFrom()} asks about the union of the
 * five axes. A gate that asked about one wording would pass a page that the
 * other wording's reader cannot use, over a difference nobody meant.
 *
 * **A matrix that has drifted is worse than no matrix at all.** Somebody who
 * finds no table knows to go and ask; somebody who finds one believes it, and
 * a version it names but nothing runs is a promise this project cannot keep.
 * So the table is held against the two places that decide what is really
 * supported: the workflow matrices, and `require` in `composer.json`.
 *
 * ## Which direction matters
 *
 * Both, and the second is the one that catches real mistakes:
 *
 * - **A version the matrix names must be run somewhere.** Otherwise the
 *   project claims support it never checked.
 * - **A version a workflow runs must be in the matrix.** This is the one that
 *   goes wrong by accident: adding `8.5` to a workflow is one line, and the
 *   documentation that should have grown with it is in another file nobody
 *   opens in the same change.
 *
 * ## Why the constraint is read rather than imitated in full
 *
 * {@see CompatibilityMatrix::allows()} understands `^X.Y` and says so when it
 * is handed anything else, instead of guessing. Composer's own constraint
 * language is large, this repository uses one shape of it, and a half-built
 * parser that quietly answered "yes" to a form it had not understood would
 * make the gate agree with everything.
 */
final class CompatibilityMatrixTest extends TestCase
{
    /**
     * **The versions a workflow runs are the ones in its matrix.**
     */
    public function testTheVersionsAWorkflowRunsComeFromItsMatrix(): void
    {
        $yaml = <<<'YAML'
            jobs:
              tests:
                strategy:
                  matrix:
                    php: ['8.2', '8.3', '8.4']
            YAML;

        self::assertSame(['8.2', '8.3', '8.4'], CompatibilityMatrix::phpVersionsInWorkflow($yaml));
    }

    /**
     * **Two matrices in one file are read as one set.**
     *
     * A workflow may run the suite over one list and something slower over
     * another. What the gate is asking is which versions the file runs at
     * all, so the lists are joined — and a version named twice is named
     * once, because the matrix documents support rather than job count.
     */
    public function testTwoMatricesInOneFileAreReadAsOneSet(): void
    {
        $yaml = <<<'YAML'
            jobs:
              tests:
                strategy:
                  matrix:
                    php: ['8.2', '8.3']
              slower:
                strategy:
                  matrix:
                    php: ['8.3', '8.5']
            YAML;

        self::assertSame(['8.2', '8.3', '8.5'], CompatibilityMatrix::phpVersionsInWorkflow($yaml));
    }

    /**
     * **A workflow with no version matrix runs no version of its own.**
     *
     * Most jobs pin one version directly with `php-version: '8.3'`, which is
     * a choice about where a single check runs rather than a statement about
     * what the library supports. Only a matrix says the latter, so only a
     * matrix is read.
     *
     * @param string $yaml a workflow with nothing to find
     */
    #[DataProvider('workflowsWithNoMatrix')]
    public function testAWorkflowWithNoVersionMatrixRunsNoneOfItsOwn(string $yaml): void
    {
        self::assertSame([], CompatibilityMatrix::phpVersionsInWorkflow($yaml));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function workflowsWithNoMatrix(): iterable
    {
        yield 'empty file'          => [''];
        yield 'a pinned version'    => ["jobs:\n  gates:\n    steps:\n      - php-version: '8.3'\n"];
        yield 'another matrix axis' => ["    matrix:\n      shard: ['1', '2']\n"];
        yield 'an empty list'       => ["    matrix:\n      php: []\n"];
    }

    /**
     * **Double quotes are read as readily as single ones**, because YAML
     * allows both and a gate that understood one would go quiet the day
     * somebody reformatted the file.
     */
    public function testDoubleQuotedVersionsAreReadToo(): void
    {
        self::assertSame(
            ['8.2', '8.4'],
            CompatibilityMatrix::phpVersionsInWorkflow("    matrix:\n      php: [\"8.2\", \"8.4\"]\n"),
        );
    }

    /**
     * **The versions the matrix names come from the table under its own
     * heading.**
     *
     * Anchored on the heading rather than on the shape of a version, so that
     * a second table on the same page — the reference backends, say — cannot
     * be mistaken for the first.
     */
    public function testTheMatrixNamesTheVersionsUnderItsOwnHeading(): void
    {
        $markdown = <<<'MARKDOWN'
            # Compatibility

            ## PHP

            | PHP | Checked by |
            |---|---|
            | 8.2 | every pull request |
            | 8.3 | every pull request |

            ## Reference backends

            | Backend | Storage |
            |---|---|
            | 8.9 | not a PHP version at all |
            MARKDOWN;

        self::assertSame(['8.2', '8.3'], CompatibilityMatrix::phpVersionsInMatrix($markdown));
    }

    /**
     * **A page without the heading names nothing**, which the gate reports
     * rather than passing: a matrix whose PHP section has been renamed away
     * is one nobody is holding to anything.
     *
     * @param string $markdown a page with nothing to find
     */
    #[DataProvider('pagesWithNoPhpSection')]
    public function testAPageWithoutTheHeadingNamesNothing(string $markdown): void
    {
        self::assertSame([], CompatibilityMatrix::phpVersionsInMatrix($markdown));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesWithNoPhpSection(): iterable
    {
        yield 'empty page'        => [''];
        yield 'no PHP heading'    => ["# Compatibility\n\n## Backends\n\n| 8.2 | x |\n"];
        yield 'heading, no table' => ["## PHP\n\nNothing has been measured yet.\n"];
        yield 'a deeper heading'  => ["### PHP\n\n| 8.2 | x |\n"];
    }

    /**
     * **The table's own header and rule are not versions.**
     *
     * They are the two rows every Markdown table starts with, and a reader
     * that counted them would report `PHP` and `---` as unsupported
     * versions — which is the kind of noise that gets a gate switched off.
     */
    public function testTheTableHeaderAndRuleAreNotVersions(): void
    {
        $markdown = "## PHP\n\n| PHP | Checked by |\n|---|---|\n| 8.2 | every pull request |\n";

        self::assertSame(['8.2'], CompatibilityMatrix::phpVersionsInMatrix($markdown));
    }

    /**
     * **A caret constraint allows its own minor and every one above it**,
     * within the same major.
     *
     * @param string $constraint as `composer.json` writes it
     * @param string $version the version asked about
     * @param bool|null $allowed or null where the constraint is a shape
     *                           this does not read
     */
    #[DataProvider('constraintsAndVersions')]
    public function testACaretConstraintAllowsItsMinorAndEveryOneAbove(
        string $constraint,
        string $version,
        ?bool $allowed,
    ): void {
        self::assertSame($allowed, CompatibilityMatrix::allows($constraint, $version));
    }

    /**
     * @return iterable<string, array{string, string, bool|null}>
     */
    public static function constraintsAndVersions(): iterable
    {
        yield 'its own minor'        => ['^8.2', '8.2', true];
        yield 'a later minor'        => ['^8.2', '8.4', true];
        yield 'a much later minor'   => ['^8.2', '8.10', true];
        yield 'an earlier minor'     => ['^8.2', '8.1', false];
        yield 'the next major'       => ['^8.2', '9.0', false];
        yield 'an earlier major'     => ['^8.2', '7.4', false];

        // Shapes this deliberately does not read, rather than guess at.
        yield 'a range'              => ['>=8.2 <9.0', '8.3', null];
        yield 'a tilde'              => ['~8.2', '8.3', null];
        yield 'a caret with a patch' => ['^8.2.1', '8.3', null];
        yield 'nothing at all'       => ['', '8.3', null];
        yield 'a version that is no version' => ['^8.2', 'nightly', null];

        // Versions, not constraints, and both ends of the pattern matter:
        // without the anchors "8.2.1" would be read as 8.2 and "v8.2"
        // would be read at all, and this would answer for a string it had
        // not understood.
        yield 'a version with a patch'  => ['^8.2', '8.2.1', null];
        yield 'a version with a prefix' => ['^8.2', 'v8.2', null];
    }

    /**
     * **A cell quoted in a sentence is not a row.**
     *
     * The row has to start the line. Prose about the table — and this page
     * has some — can carry what looks like a cell, and a version read out of
     * a sentence would be published as supported.
     */
    public function testACellInsideASentenceIsNotARow(): void
    {
        $markdown = <<<'MD'
            ## PHP

            | PHP | Checked by |
            |---|---|
            | 8.2 | ci.yml |

            An earlier draft had | 8.9 | in it, which nothing ever ran.
            MD;

        self::assertSame(['8.2'], CompatibilityMatrix::phpVersionsInMatrix($markdown));
    }

    /**
     * **Ascending means numerically ascending, not alphabetically.**
     *
     * A workflow naming 8.10 before 8.2 is the case the ordering exists for:
     * compared as text, "8.10" comes first and the gate would list the
     * versions wrongly in its own failure message.
     */
    public function testVersionsComeBackInNumericOrder(): void
    {
        $yaml = <<<'YAML'
            jobs:
              test:
                strategy:
                  matrix:
                    php: ['8.10', '8.2', '8.9']
            YAML;

        self::assertSame(
            ['8.2', '8.9', '8.10'],
            CompatibilityMatrix::phpVersionsInWorkflow($yaml),
        );
    }

    /**
     * **A page written with CRLF line endings reads the same.**
     *
     * This repository is worked on under Windows, and a page saved there
     * carries `\r\n`. Without the carriage return being taken off, the
     * heading never equals itself and the gate reports every version as
     * undocumented — on the one platform the author is using.
     */
    public function testACarriageReturnDoesNotHideTheTable(): void
    {
        $markdown = "## PHP\r\n\r\n| PHP | Checked by |\r\n|---|---|\r\n| 8.2 | ci.yml |\r\n";

        self::assertSame(['8.2'], CompatibilityMatrix::phpVersionsInMatrix($markdown));
    }

    /**
     * **A page carrying all four axes is missing none.**
     */
    public function testAPageCarryingEveryAxisIsMissingNone(): void
    {
        $markdown = <<<'MD'
            # Compatibility

            ## The application
            ## davServices itself
            ## PHP
            ## Database dialect
            ## The reference backends
            MD;

        self::assertSame([], CompatibilityMatrix::axesMissingFrom($markdown));
    }

    /**
     * **An axis with no heading of its own is reported, under its own name.**
     *
     * This is the case the gate exists for. The dialect is the axis most
     * easily told as part of something else — the backends speak it — and a
     * page that mentions it only there cannot be read against the
     * requirement by anyone checking whether the axis is covered at all.
     */
    public function testAnAxisWithNoHeadingIsReportedByName(): void
    {
        $markdown = <<<'MD'
            # Compatibility

            ## The application
            ## davServices itself
            ## PHP
            ## Reference backends

            The Pdo backends run on SQLite, MySQL and PostgreSQL.
            MD;

        self::assertSame(
            ['the database dialect'],
            CompatibilityMatrix::axesMissingFrom($markdown),
        );
    }

    /**
     * **The reference backends are an axis too, and the normative one.**
     *
     * They are the third axis of the shipped wording, where the working copy
     * reconstructed "Datenbankdialekt" instead. Both are asked for, so the
     * page answers whichever of the two a reader holds it to.
     */
    public function testTheReferenceBackendsAreAskedAboutAsAnAxis(): void
    {
        $markdown = <<<'MD'
            # Compatibility

            ## The application
            ## davServices itself
            ## PHP
            ## Database dialect
            MD;

        self::assertSame(
            ['the reference backends'],
            CompatibilityMatrix::axesMissingFrom($markdown),
        );
    }

    /**
     * **A page with no headings at all is missing every axis.**
     */
    public function testAPageWithoutHeadingsIsMissingEveryAxis(): void
    {
        self::assertSame(
            array_keys(CompatibilityMatrix::AXES),
            CompatibilityMatrix::axesMissingFrom('nothing here'),
        );
    }

    /**
     * **Any depth of heading carries an axis.**
     *
     * The requirement asks for the axes to be published, not for a page
     * shaped a particular way, so a sub-heading is an answer as much as a
     * top-level one is.
     */
    public function testAnAxisUnderASubHeadingCounts(): void
    {
        $markdown = <<<'MD'
            # Compatibility

            ## Runtime
            ### The application
            ### davServices itself
            ### PHP
            #### Database dialect
            ##### The reference backends
            MD;

        self::assertSame([], CompatibilityMatrix::axesMissingFrom($markdown));
    }

    /**
     * **Prose is not a heading.**
     *
     * Every axis name appears in the page's own sentences; if those counted,
     * the gate would pass on a page that is all introduction.
     */
    public function testAnAxisNamedOnlyInProseDoesNotCount(): void
    {
        $markdown = <<<'MD'
            # Compatibility

            This page is about the application, davServices, the PHP version,
            the database dialect and the reference backends.
            MD;

        self::assertSame(
            array_keys(CompatibilityMatrix::AXES),
            CompatibilityMatrix::axesMissingFrom($markdown),
        );
    }

    /**
     * **Every `ext-` in `require` is an extension the page owes a mention.**
     *
     * This is the axis's small print: a library that needs an extension and
     * does not say so is incompatible with a machine nobody warned. The
     * prefix is dropped because that is how the page, and everyone else,
     * writes them.
     */
    public function testTheRequiredExtensionsComeFromRequire(): void
    {
        $composer = [
            'require' => [
                'php'         => '^8.2',
                'ext-dom'     => '*',
                'ext-json'    => '*',
                'ext-mbstring' => '*',
            ],
            'require-dev' => ['ext-xdebug' => '*'],
        ];

        self::assertSame(
            ['dom', 'json', 'mbstring'],
            CompatibilityMatrix::extensionsRequired($composer),
        );
    }

    /**
     * **Anything that is not a `require` block names no extension.**
     *
     * `json_decode()` promises nothing about its shape, so each step down
     * is checked rather than assumed.
     *
     * @param mixed $composer a manifest of some other shape
     */
    #[DataProvider('manifestsWithoutExtensions')]
    public function testAManifestWithoutARequireBlockNamesNoExtension(mixed $composer): void
    {
        self::assertSame([], CompatibilityMatrix::extensionsRequired($composer));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function manifestsWithoutExtensions(): iterable
    {
        yield 'no require at all' => [['name' => 'davservices/davservices']];
        yield 'require is a string' => [['require' => 'php']];
        yield 'require holds only php' => [['require' => ['php' => '^8.2']]];
        yield 'the manifest is not an array' => ['{'];
        yield 'the manifest is null' => [null];
    }

    /**
     * **A manifest key that is no string is stepped over, not stopped at.**
     *
     * PHP turns the JSON key `"0"` into the integer `0`, so a manifest can
     * hand this an array whose key is not a string at all. The usable entry
     * sits *after* it on purpose: with nothing behind the unreadable one,
     * stepping over it and giving up on it produce the same answer, and the
     * case would prove neither.
     */
    public function testAManifestKeyThatIsNoStringIsSteppedOver(): void
    {
        $composer = ['require' => ['0' => '*', 'ext-dom' => '*']];

        self::assertSame(['dom'], CompatibilityMatrix::extensionsRequired($composer));
    }

    /**
     * **The shipped page mentions every extension the manifest requires.**
     *
     * The claim itself, and it was false when first written: `require`
     * names `ext-libxml` and `ext-ctype`, and the page listed neither.
     */
    public function testTheShippedPageMentionsEveryRequiredExtension(): void
    {
        $root = __DIR__ . '/../../../';
        $page = (string) file_get_contents($root . CompatibilityMatrix::PAGE);
        $composer = json_decode((string) file_get_contents($root . 'composer.json'), true);

        $extensions = CompatibilityMatrix::extensionsRequired($composer);

        self::assertNotSame([], $extensions, 'the manifest requires extensions');

        foreach ($extensions as $extension) {
            self::assertStringContainsString(
                '`' . $extension . '`',
                $page,
                sprintf('docs/compatibility.md names ext-%s', $extension),
            );
        }
    }

    /**
     * **The shipped page carries all four.**
     *
     * The cases above prove the reading; this one is the claim itself, and
     * it is the reason the gate can be trusted to mean something.
     */
    public function testTheShippedPageCarriesEveryAxis(): void
    {
        $page = __DIR__ . '/../../../' . CompatibilityMatrix::PAGE;

        self::assertFileExists($page);
        self::assertSame(
            [],
            CompatibilityMatrix::axesMissingFrom((string) file_get_contents($page)),
        );
    }
}
