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
 * Fails if the published compatibility matrix has stopped describing what is run.
 *
 * R-REL-02 asks for a matrix of *davServices, PHP-Versionen und die mitgelieferten Referenz-Backends* to be published. **A matrix that has drifted is worse than no matrix at all**: somebody who finds no table knows to go and ask, and somebody who finds one believes it. So the page is not prose kept up by hand — it is held against the files that decide what is really supported.
 *
 * ## The direction that catches real mistakes
 *
 * Both directions are asked, and the second is the one that goes wrong by accident. A version the table names and nothing runs is support this project never checked. A version a workflow runs and the table does not name is the one that happens quietly: adding `8.5` to a matrix is one line, and the documentation that should have grown with it is in another file nobody opens in the same change.
 *
 * ## Why the axes are asked about by name, and why there are five of them
 *
 * **The requirement exists in two wordings.** The normative `docs/requirements.md` names davServices, the PHP versions and the reference backends. The working copy under `.TODO/` names the application, davServices, the PHP version and the database dialect — and says in its own header that it was reconstructed from a session log on 14.12.2026 after a patch script emptied it. The normative document governs, but the difference is a salvage artefact rather than a decision, so this gate asks for the union: five sections, and the question of which wording governs never has to be answered by a reader.
 *
 * Asked as *headings* rather than mentions, because a mention is how an axis goes missing. The dialect can be told as part of the backends, which do speak it, and a page doing that says everything true about it while giving a reader checking the axes nothing to find.
 *
 * ## What else it holds
 *
 * `require` is read twice over. Once for the constraint, because a version in the table that `require` forbids is a published contradiction. Once for `ext-`, because an extension added to the manifest and not to the page is a prerequisite nobody was warned about — and this found two, `libxml` and `ctype`, on the page's first day.
 *
 * Only matrices are read out of the workflows, never a pinned `php-version:`. Pinning one version for a single job — the gates, the Litmus run — is a choice about where a check runs cheaply. A matrix is the file saying which versions the library is held to, which is what a compatibility table is about.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

require __DIR__ . '/lib/Scanner.php';
require __DIR__ . '/lib/CompatibilityMatrix.php';

$root = dirname(__DIR__);
$page = $root . '/' . CompatibilityMatrix::PAGE;
$check = 'the published compatibility matrix';

// **Asked first and alone.** Every other question below would be answered
// vacuously by an absent page — no axis is missing from a file with no
// headings, and no version contradicts a table with no rows — so a missing
// page would be reported as a dozen small faults instead of the one it is.
if (!is_file($page)) {
    exit(Scanner::report($check, [
        sprintf('%s does not exist, and R-REL-02 asks for that matrix to be published', CompatibilityMatrix::PAGE),
    ]));
}

$markdown = (string) file_get_contents($page);
$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);

$violations = [];

foreach (CompatibilityMatrix::axesMissingFrom($markdown) as $axis) {
    $violations[] = sprintf('%s gives no heading to %s, which R-REL-02 names as an axis', CompatibilityMatrix::PAGE, $axis);
}

/** @var array<string, list<string>> $run */
$run = [];

$workflows = glob($root . '/.github/workflows/*.yml');

// `glob()` answers false only when the directory itself cannot be read, which
// here would mean the workflows are gone. That needs no branch of its own: it
// comes out below as every documented version being run by nothing, which is
// exactly what would then be true.
foreach ($workflows === false ? [] : $workflows as $workflow) {
    foreach (CompatibilityMatrix::phpVersionsInWorkflow((string) file_get_contents($workflow)) as $version) {
        $run[$version][] = basename($workflow);
    }
}

$documented = CompatibilityMatrix::phpVersionsInMatrix($markdown);

foreach ($run as $version => $workflows) {
    if (!in_array($version, $documented, true)) {
        $violations[] = sprintf('PHP %s is run by %s and the table does not name it', $version, implode(' and ', $workflows));
    }
}

foreach ($documented as $version) {
    if (!array_key_exists($version, $run)) {
        $violations[] = sprintf('PHP %s is in the table and no workflow matrix runs it', $version);
    }
}

// `require` is mixed all the way down, because `json_decode()` promises
// nothing about the shape it returns.
$require = is_array($composer) ? ($composer['require'] ?? null) : null;
$php = is_array($require) ? ($require['php'] ?? null) : null;
$constraint = is_string($php) ? $php : '';

$unreadable = false;

foreach ($documented as $version) {
    $allowed = CompatibilityMatrix::allows($constraint, $version);

    // Null is not "no" — it is "ask a person". Reported once below rather
    // than once per row, because the fault is the constraint and not the
    // rows, and a gate that says the same thing four times reads as four
    // faults.
    if ($allowed === null) {
        $unreadable = true;

        continue;
    }

    if (!$allowed) {
        $violations[] = sprintf('PHP %s is in the table and `require` ("%s") does not allow it', $version, $constraint);
    }
}

if ($unreadable) {
    $violations[] = sprintf('`require` says "%s", which this gate does not read, so the table cannot be held to it', $constraint);
}

foreach (CompatibilityMatrix::extensionsRequired($composer) as $extension) {
    if (!str_contains($markdown, '`' . $extension . '`')) {
        $violations[] = sprintf('`require` names ext-%s and the page does not mention `%s`', $extension, $extension);
    }
}

exit(Scanner::report($check, $violations));
