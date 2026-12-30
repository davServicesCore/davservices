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
 * Fails if the tree cites a requirement identifier the shipped document cannot resolve.
 *
 * **An identifier a reader cannot look up is worse than none.** It reads as a
 * citation and answers nothing, and whoever goes looking for it spends their
 * time proving a negative. This repository shipped two such identifiers at
 * eleven places until 30.12.2026, three of those places in `src/`: `R-QS-32`
 * was called "that requirement" at nine of them while `docs/requirements.md`
 * has no such row — its `R-QS` list ends at `R-QS-31`, and the identifier
 * register of 12.11.2026 counts fifteen `R-QS` requirements, which is exactly
 * the fifteen that document holds — and `R-ACL-09` sat at the other two,
 * beside the RFC section that carried the whole of it anyway.
 *
 * ## Why resolvable means "in the shipped document"
 *
 * Because that is what somebody holding the package has. The working
 * requirement files under `.TODO/` are not shipped and are outside version
 * control, and the one for davServices says in its own header that it was
 * rebuilt from a session log after a patch script emptied it. A gate that
 * accepted those would be answering "does this identifier exist somewhere on
 * the author's machine", which is not the question a reader is asking.
 *
 * So an identifier resolves two ways, both of them the document's own words:
 * a row of its tables, or a line of its "Kennungen außerhalb dieser Fassung"
 * section. The second is what lets this be green honestly — the document has
 * the state of 25.08.2026 while the register of 12.11.2026 counts more
 * identifiers, so some citations are correct and simply answered elsewhere.
 * Naming them in that section is what tells a reader where to go, and costs
 * one line.
 *
 * {@see RequirementIds::citationsIn()} holds why `git grep` is asked rather
 * than a directory walk with a list of extensions.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

require __DIR__ . '/lib/Scanner.php';
require __DIR__ . '/lib/RequirementIds.php';

$root = dirname(__DIR__);
$spec = $root . '/' . RequirementIds::SPEC;
$check = sprintf('every cited requirement identifier resolves in %s', RequirementIds::SPEC);

// ---------------------------------------------------------------------------
// The document exists at all.
//
// Asked first and alone, because without it no citation in this tree can be
// resolved and a hundred violations would be one fault reported a hundred
// times.
// ---------------------------------------------------------------------------
if (!is_file($spec)) {
    exit(Scanner::report($check, [
        sprintf('%s does not exist, so nothing in this tree can be resolved', RequirementIds::SPEC),
    ]));
}

// ---------------------------------------------------------------------------
// What the tree cites.
//
// The pattern given to git is deliberately looser than the shape applied in
// PHP: git finds the candidate lines, and the shape decides what on them is
// an identifier. Word boundaries differ between regular-expression dialects,
// and the one that matters is the one this repository's own reading uses.
//
// `-I` passes over binary files instead of announcing them, and the pathspec
// takes out the requirement document itself. That document defines
// identifiers rather than citing them, and "docs/requirements.md:475 cites
// R-CAL-42" is a message with nothing in it for a reader: the identifier
// stands there because that is where it is explained. A hand probe showed
// that reading it as a citer leaves the gate green as things stand, so this
// is about what the question means rather than about the answer it gives.
//
// That pathspec is written `:(exclude)` rather than the shorter `:!`, because
// `escapeshellarg()` on Windows replaces `!` with a space. The short form
// reached git as `": docs/requirements.md"`, which matches nothing, so git
// searched nothing and answered nothing — caught only by the guard below that
// refuses an empty result.
// ---------------------------------------------------------------------------
$command = sprintf(
    'git -C %s grep -n -I -E %s -- %s',
    escapeshellarg($root),
    escapeshellarg('R-[A-Z]+-[0-9]+'),
    escapeshellarg(':(exclude)' . RequirementIds::SPEC),
);

$lines = [];
$status = 0;

exec($command . ' 2>&1', $lines, $status);

// git grep answers 1 when it found nothing and 0 when it found something.
// Anything above that is git refusing to look — no repository, no git, a
// pathspec it would not take — and a gate that read a refusal as "all clear"
// would be green exactly where it matters least.
if ($status > 1) {
    exit(Scanner::report($check, [
        sprintf('git grep answered %d instead of looking: %s', $status, implode(' ', $lines)),
    ]));
}

$citations = RequirementIds::citationsIn(implode("\n", $lines));

// A tree that cites no identifier at all is not a clean tree; it is a search
// that did not work. This one holds hundreds, and a check that passes loudest
// when it has nothing to check is worse than no check.
if ($citations === []) {
    exit(Scanner::report($check, [
        'no identifier was found anywhere in the tree, which this tree cannot be',
    ]));
}

// ---------------------------------------------------------------------------
// What the document answers.
// ---------------------------------------------------------------------------
$document = (string) file_get_contents($spec);

$resolvable = array_merge(
    RequirementIds::definedIn($document),
    RequirementIds::excusedIn($document),
);

$violations = [];

foreach ($citations as $identifier => $places) {
    if (in_array($identifier, $resolvable, true)) {
        continue;
    }

    // Three places and a count of the rest. Naming every one of thirty turns
    // the message into the search it was meant to save; naming none leaves
    // the reader to do that search.
    $named = array_slice($places, 0, 3);

    $violations[] = sprintf(
        '%s — neither a row nor named under "%s"; cited at %s%s',
        $identifier,
        trim(RequirementIds::EXCUSED_UNDER, '# '),
        implode(', ', $named),
        count($places) > count($named)
            ? sprintf(' and %d more', count($places) - count($named))
            : '',
    );
}

exit(Scanner::report($check, $violations));
