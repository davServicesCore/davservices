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
 * Counter-tests for `bin/check-coverage.php`.
 *
 * > R-CODE-10: **Zielwert der Testabdeckung für davServices ist 100 %
 * > Zeilen- und Zweigabdeckung.** [...] Die CI MUSS bei Unterschreitung
 * > eines konfigurierten Schwellwerts fehlschlagen.
 *
 * The one gate that is handed what it checks rather than going to look for
 * it, so the violation is built into a report instead of into a tree. Three
 * of the cases below are about reports that are not coverage at all — an
 * absent one, an unreadable one, an empty one — because each of those used
 * to read as "nothing is uncovered".
 */
final class CoverageFloorTest extends GateTestCase
{
    /**
     * Where the report is written, as the gate is called with it.
     */
    private const REPORT = 'build/logs/clover.xml';

    protected function gate(): string
    {
        return 'check-coverage.php';
    }

    /**
     * **A report that is not there is refused, and named.**
     */
    public function testAMissingReportIsRefused(): void
    {
        self::assertRefused($this->ranOver([], self::REPORT, '100'), 'report not found: build/logs/clover.xml');
    }

    /**
     * **A report that is no XML is refused.**
     */
    public function testAReportThatIsNoXmlIsRefused(): void
    {
        $answer = $this->ranOver([self::REPORT => "not a report\n"], self::REPORT, '100');

        self::assertRefused($answer, 'unreadable report');
    }

    /**
     * **XML without the metrics the report is read from is refused.**
     *
     * A well-formed file is not a coverage report. This is the shape a
     * truncated or half-written report has, and the one a reader is most
     * likely to call "the run finished".
     */
    public function testAReportWithoutMetricsIsRefused(): void
    {
        $answer = $this->ranOver(
            [self::REPORT => "<?xml version=\"1.0\"?>\n<coverage><project/></coverage>\n"],
            self::REPORT,
            '100',
        );

        self::assertRefused($answer, 'unreadable report');
    }

    /**
     * **A report with nothing in it is refused.**
     *
     * It used to satisfy a 100 % floor, because zero statements was divided
     * into zero covered ones and called full coverage. An empty report means
     * the run went wrong, not that everything is covered.
     */
    public function testAnEmptyReportIsRefused(): void
    {
        $answer = $this->ranOver([self::REPORT => self::report(0, 0, 0, 0)], self::REPORT, '100');

        self::assertRefused($answer, 'report contains no executable statements');
    }

    /**
     * **A line short of the floor is refused.**
     */
    public function testALineShortOfTheFloorIsRefused(): void
    {
        $answer = $this->ranOver([self::REPORT => self::report(100, 99, 50, 50)], self::REPORT, '100');

        self::assertRefused($answer, 'FAIL coverage — floor is 100.00%');
        self::assertStringContainsString('lines     99.00% (99/100)', $answer[1]);
    }

    /**
     * **A branch short of the floor is refused, with every line covered.**
     *
     * The half that a line-coverage figure cannot show: every statement runs
     * and one way through them never does.
     */
    public function testABranchShortOfTheFloorIsRefused(): void
    {
        $answer = $this->ranOver([self::REPORT => self::report(100, 100, 50, 45)], self::REPORT, '100');

        self::assertRefused($answer, 'FAIL coverage — floor is 100.00%');
        self::assertStringContainsString('branches  90.00% (45/50)', $answer[1]);
    }

    /**
     * **A figure that prints as 100.00 % and is not is refused.**
     *
     * 99 999 of 100 000 statements rounds to 100.00 % in two decimal places,
     * which is what the report above the verdict says. **This case was red
     * when it was written**: the margin in the comparison was a thousandth of
     * a percent, exactly the shortfall, so the gate printed 100.00 % and
     * accepted it. R-CODE-10 asks the CI to fail "bei Unterschreitung eines
     * konfigurierten Schwellwerts", and this is one. The margin is now float
     * noise, which is all it was ever for.
     *
     * Nothing visible from inside this repository: at 11 766 statements one
     * uncovered statement is 99.9915 %, which the old margin refused too. It
     * took a report built for the occasion.
     */
    public function testAFigureThatRoundsToFullIsRefused(): void
    {
        $answer = $this->ranOver([self::REPORT => self::report(100000, 99999, 50, 50)], self::REPORT, '100');

        self::assertRefused($answer, 'FAIL coverage — floor is 100.00%');
        self::assertStringContainsString('lines    100.00% (99999/100000)', $answer[1]);
    }

    /**
     * **A report without branch data says so and does not claim the floor.**
     *
     * Clover always writes the `conditionals` attribute, so zero is
     * ambiguous: either the code genuinely has no branches, or the run
     * collected line coverage only. Neither is 100 % branch coverage, and
     * printing it as such is how a silently degraded driver stays invisible.
     */
    public function testAReportWithoutBranchDataSaysWhatWasMeasured(): void
    {
        $answer = $this->ranOver([self::REPORT => self::report(100, 100, 0, 0)], self::REPORT, '100');

        self::assertAccepted($answer);
        self::assertStringContainsString('branches      n/a (report contains no branch data — floor not applied)', $answer[1]);
    }

    /**
     * **A report that meets the floor is accepted.**
     */
    public function testAReportThatMeetsTheFloorIsAccepted(): void
    {
        self::assertAccepted($this->ranOver([self::REPORT => self::report(100, 100, 50, 50)], self::REPORT, '100'));
    }

    /**
     * **The floor is the one it is called with.**
     *
     * 95 % is refused at 100 and accepted at 90, from the same report — so
     * the gate is reading its argument rather than carrying a number of its
     * own. The lanes read a lower floor per shard, and a gate that ignored
     * the argument would hold each of them to the whole suite's figure.
     */
    public function testTheFloorIsTheArgument(): void
    {
        $report = [self::REPORT => self::report(100, 95, 50, 50)];

        self::assertRefused($this->ranOver($report, self::REPORT, '100'), 'floor is 100.00%');
        self::assertAccepted($this->ranOver($report, self::REPORT, '90'));
    }

    /**
     * A clover report saying exactly this much was covered.
     */
    private static function report(int $statements, int $covered, int $branches, int $coveredBranches): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<coverage generated=\"1\">\n  <project timestamp=\"1\">\n"
            . sprintf(
                '    <metrics statements="%d" coveredstatements="%d" conditionals="%d" coveredconditionals="%d"/>',
                $statements,
                $covered,
                $branches,
                $coveredBranches,
            )
            . "\n  </project>\n</coverage>\n";
    }
}
