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
 * Counter-tests for `bin/check-compatibility-matrix.php`.
 *
 * > R-REL-02: Eine Kompatibilitätsmatrix für davServices, PHP-Versionen und
 * > die mitgelieferten Referenz-Backends MUSS veröffentlicht werden.
 *
 * That is the shipped document's wording. The working copy under `.TODO/`
 * names the application, davServices, the PHP version and the database
 * dialect instead, and the gate asks for the union of the two — five axes —
 * so that nobody reading the page has to decide which wording governs.
 *
 * A matrix that has drifted is worse than no matrix at all: whoever finds no
 * table knows to go and ask, and whoever finds one believes it. So the page
 * is held against the files that decide what is really supported — and the
 * drift this gate is for happens in the *tree*, one file at a time: a version
 * added to a workflow matrix, an extension added to `require`, a heading
 * demoted to a mention.
 */
final class CompatibilityMatrixTest extends GateTestCase
{
    /**
     * Where the page lives, as the gate reaches it.
     */
    private const PAGE = 'docs/compatibility.md';

    /**
     * Where the workflow lives that decides what is run.
     */
    private const WORKFLOW = '.github/workflows/ci.yml';

    protected function gate(): string
    {
        return 'check-compatibility-matrix.php';
    }

    /**
     * **A tree with no page at all is refused, once.**
     *
     * Every other question the gate asks would be answered vacuously by an
     * absent page — no axis is missing from a file with no headings — so the
     * one fault has to be reported as one.
     */
    public function testAMissingPageIsRefused(): void
    {
        $files = self::files();
        unset($files[self::PAGE]);

        self::assertRefused(
            $this->ranOver($files),
            'docs/compatibility.md does not exist, and R-REL-02 asks for that matrix to be published',
        );
    }

    /**
     * **An axis demoted to a mention is refused.**
     *
     * The dialect can be told as part of the backends, which do speak it, and
     * a page doing that says everything true about it while giving a reader
     * checking the axes nothing to find.
     */
    public function testAnAxisWithNoHeadingIsRefused(): void
    {
        $files = self::files();
        $files[self::PAGE] = str_replace(
            "## The database dialect\n",
            "The backends below speak SQLite, MySQL and PostgreSQL.\n",
            self::page(),
        );

        self::assertRefused(
            $this->ranOver($files),
            'gives no heading to the database dialect, which R-REL-02 names as an axis',
        );
    }

    /**
     * **A version a workflow runs and the table does not name is refused.**
     *
     * The direction that goes wrong by accident: adding `8.5` to a matrix is
     * one line, and the page that should have grown with it is in another
     * file nobody opens in the same change.
     */
    public function testAVersionRunByAWorkflowAndNotDocumentedIsRefused(): void
    {
        $files = self::files();
        $files[self::WORKFLOW] = self::workflow(['8.2', '8.3', '8.5']);

        self::assertRefused($this->ranOver($files), 'PHP 8.5 is run by ci.yml and the table does not name it');
    }

    /**
     * **A version in the table that nothing runs is refused.**
     *
     * Support this project never checked, which is the half a reader cannot
     * tell from the half that was checked.
     */
    public function testAVersionInTheTableThatNothingRunsIsRefused(): void
    {
        $files = self::files();
        $files[self::WORKFLOW] = self::workflow(['8.2']);

        self::assertRefused($this->ranOver($files), 'PHP 8.3 is in the table and no workflow matrix runs it');
    }

    /**
     * **A version `require` forbids is refused.**
     *
     * A published contradiction: the page says it is supported and the
     * manifest refuses to install there.
     */
    public function testAVersionRequireForbidsIsRefused(): void
    {
        $files = self::files();
        $files['composer.json'] = self::manifest('^8.3');

        self::assertRefused(
            $this->ranOver($files),
            'PHP 8.2 is in the table and `require` ("^8.3") does not allow it',
        );
    }

    /**
     * **A constraint the gate cannot read is refused, and says so.**
     *
     * Null is not "no" — it is "ask a person". A half-built parser that
     * quietly answered "yes" to a form it had not understood would make the
     * gate agree with everything.
     */
    public function testAConstraintTheGateCannotReadIsRefused(): void
    {
        $files = self::files();
        $files['composer.json'] = self::manifest('>=8.2 <9.0');

        self::assertRefused($this->ranOver($files), 'which this gate does not read, so the table cannot be held to it');
    }

    /**
     * **An extension in `require` that the page never mentions is refused.**
     *
     * A prerequisite nobody was warned about. This found two on the page's
     * first day.
     */
    public function testAnExtensionThePageNeverMentionsIsRefused(): void
    {
        $files = self::files();
        $files['composer.json'] = self::manifest('^8.2', ['ext-libxml', 'ext-dom']);

        self::assertRefused($this->ranOver($files), '`require` names ext-dom and the page does not mention `dom`');
    }

    /**
     * **A page that says what is run is accepted.**
     */
    public function testAPageThatMatchesTheTreeIsAccepted(): void
    {
        self::assertAccepted($this->ranOver(self::files()));
    }

    /**
     * **A pinned version is not support, and is not asked about.**
     *
     * Pinning one version for a single job — the gates, the Litmus run — is
     * a choice about where a check runs cheaply. A gate that read it would
     * demand a row for a version nothing is held to.
     */
    public function testAPinnedVersionIsNotReadAsSupport(): void
    {
        $files = self::files();
        $files['.github/workflows/litmus.yml'] = "jobs:\n  litmus:\n    steps:\n      - with:\n          php-version: '8.4'\n";

        self::assertAccepted($this->ranOver($files));
    }

    /**
     * **An extension only `require-dev` names is not a prerequisite.**
     *
     * What a contributor's machine needs to run the suite is not what a
     * consumer's machine needs to run the library, and a page that conflated
     * the two would turn a development tool into a published prerequisite.
     */
    public function testAnExtensionOnlyRequiredForDevelopmentIsNotAskedAbout(): void
    {
        $files = self::files();
        $files['composer.json'] = self::manifest('^8.2', dev: ['ext-sodium']);

        self::assertAccepted($this->ranOver($files));
    }

    /**
     * A tree the gate accepts.
     *
     * @return array<string, string>
     */
    private static function files(): array
    {
        return [
            self::PAGE => self::page(),
            self::WORKFLOW => self::workflow(['8.2', '8.3']),
            'composer.json' => self::manifest('^8.2'),
        ];
    }

    /**
     * The page, carrying all five axes as headings and both versions as rows.
     */
    private static function page(): string
    {
        return "# Compatibility\n\n"
            . "## The application\n\nAny client that speaks WebDAV.\n\n"
            . "## davServices itself\n\nThis release.\n\n"
            . "## PHP\n\n"
            . "| PHP | State |\n|---|---|\n| 8.2 | kept |\n| 8.3 | kept |\n\n"
            . "## The database dialect\n\nSQLite, MySQL, PostgreSQL.\n\n"
            . "## The reference backends\n\nThey need `libxml`.\n";
    }

    /**
     * A workflow whose matrix runs these versions.
     *
     * @param list<string> $versions
     */
    private static function workflow(array $versions): string
    {
        return "jobs:\n  test:\n    strategy:\n      matrix:\n        php: ['" . implode("', '", $versions) . "']\n";
    }

    /**
     * A manifest with this constraint and these extensions.
     *
     * @param list<string> $extensions what a consumer's machine needs
     * @param list<string> $dev what only this suite needs
     */
    private static function manifest(string $constraint, array $extensions = ['ext-libxml'], array $dev = []): string
    {
        $require = ['php' => $constraint];

        foreach ($extensions as $extension) {
            $require[$extension] = '*';
        }

        return json_encode(
            ['require' => $require, 'require-dev' => array_fill_keys($dev, '*')],
            JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
        );
    }
}
