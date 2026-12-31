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
 * Counter-tests for `bin/check-requirement-ids.php`.
 *
 * > R-QS-31: Für jede Prüfung MUSS ein Gegentest existieren, der einen
 * > absichtlichen Verstoß einbaut und nachweist, dass die Prüfung anschlägt.
 *
 * The gate rests on no row of its own: an identifier a reader cannot look up
 * is worse than none, which is an argument its own DocBlock makes and the
 * requirement document does not. It is a check all the same, so R-QS-31 asks
 * for this file.
 *
 * And it is the gate whose fault made the whole suite necessary. It reached
 * git with a pathspec written `:!docs/requirements.md`, `escapeshellarg()` on
 * Windows replaced the `!` with a space, git matched nothing, searched
 * nothing and answered "found nothing" — and every unit test of its reading
 * passed. Only a case that runs the script over a tree can see that.
 *
 * ## Why two identifiers here are assembled rather than written
 *
 * A case about a citation that resolves nowhere has to put such a citation in
 * a file, and this file is in the tree the gate searches. Written out, the
 * fixtures would be violations of the very gate they are about — which has
 * happened once already, with an invented identifier in a gate's own test
 * list. So the two that must not resolve are built from two pieces, and the
 * prose here names them by what they are for. **Joining them into one string
 * literal makes this gate red**, and rightly: from the outside there is no
 * telling a fixture from a citation.
 *
 * ## Why the copied `bin/` is left untracked
 *
 * `git grep` sees tracked files and nothing else, so an index holding only
 * what the case wrote is a tree that cites exactly what the case says it
 * cites. Handing `bin/` to the index instead would import eleven citations
 * out of the library files that travel with every gate — a fixture that
 * would then have to list them, and would go red the day somebody quotes a
 * twelfth identifier in a DocBlock.
 */
final class RequirementIdentifiersTest extends GateTestCase
{
    /**
     * An identifier the fixture document answers with a row.
     *
     * A real one, so that this file cites nothing the shipped document
     * cannot resolve.
     */
    private const WITH_A_ROW = 'R-QS-31';

    /**
     * An identifier the fixture document answers in its notice section.
     *
     * Really answered there, for the same reason.
     */
    private const EXCUSED = 'R-PROD-12';

    /**
     * An identifier nothing answers. Assembled; see the class DocBlock.
     */
    private const UNRESOLVED = 'R-' . 'GONE-01';

    /**
     * An identifier the document mentions and gives no row. Likewise.
     */
    private const ONLY_IN_PROSE = 'R-' . 'PROSE-01';

    /**
     * The document, where the gate reaches it.
     */
    private const SPEC = 'docs/requirements.md';

    /**
     * The file that does the citing.
     */
    private const CITER = 'src/davservices/Dav/Thing.php';

    protected function gate(): string
    {
        return 'check-requirement-ids.php';
    }

    /**
     * **A tree with no document is refused, and that alone.**
     *
     * Without it no citation in this tree can be resolved, and a hundred
     * violations would be one fault reported a hundred times.
     */
    public function testATreeWithNoDocumentIsRefused(): void
    {
        $files = self::files();
        unset($files[self::SPEC]);

        self::assertRefused(
            $this->ranOverRepository($files, 'src'),
            'docs/requirements.md does not exist, so nothing in this tree can be resolved',
        );
    }

    /**
     * **A citation the document does not answer is refused, with its place.**
     */
    public function testACitationTheDocumentDoesNotAnswerIsRefused(): void
    {
        $files = self::files();
        $files[self::CITER] = self::citing(self::UNRESOLVED);

        self::assertRefused(
            $this->ranOverRepository($files),
            self::UNRESOLVED . ' — neither a row nor named under "Kennungen außerhalb dieser Fassung"; '
            . 'cited at src/davservices/Dav/Thing.php:5',
        );
    }

    /**
     * **Three places are named and the rest are counted.**
     *
     * Naming every one of thirty turns the message into the search it was
     * meant to save; naming none leaves the reader to do that search.
     */
    public function testManyPlacesAreNamedThreeAtATime(): void
    {
        $files = self::files();

        foreach (range(1, 5) as $number) {
            $files['src/davservices/Dav/Thing' . $number . '.php'] = self::citing(self::UNRESOLVED);
        }

        self::assertRefused($this->ranOverRepository($files), 'and 2 more');
    }

    /**
     * **A mention in the document's prose is not a definition.**
     *
     * An identifier resolves two ways, both of them the document's own words:
     * a row of its tables, or a line of its notice section. A sentence
     * somewhere else is a reader being told that something exists, which is
     * not being told where to read it.
     */
    public function testAMentionInProseDoesNotResolveACitation(): void
    {
        $files = self::files(mentioning: self::ONLY_IN_PROSE);
        $files[self::CITER] = self::citing(self::ONLY_IN_PROSE);

        self::assertRefused($this->ranOverRepository($files), self::ONLY_IN_PROSE . ' — neither a row nor named under');
    }

    /**
     * **A tree git will not look at is refused, not assumed clean.**
     *
     * git grep answers 1 when it found nothing and 0 when it found
     * something. Anything above that is git refusing to look, and a gate
     * that read a refusal as "all clear" would be green exactly where it
     * matters least. Run over a tree that is no repository, which assumes
     * the temporary directory is not inside one; where it were, this case
     * would fail saying the gate did not refuse.
     */
    public function testATreeGitWillNotLookAtIsRefused(): void
    {
        self::assertRefused($this->ranOver(self::files()), 'instead of looking');
    }

    /**
     * **A tree that cites nothing at all is refused.**
     *
     * Not a clean tree — a search that did not work. This is the guard that
     * caught the `escapeshellarg()` fault, and the only one that could have:
     * every question after it was being asked of an empty answer.
     */
    public function testATreeThatCitesNothingIsRefused(): void
    {
        $files = self::files();
        unset($files[self::CITER]);

        self::assertRefused(
            $this->ranOverRepository($files, 'docs'),
            'no identifier was found anywhere in the tree, which this tree cannot be',
        );
    }

    /**
     * **A citation with a row of its own is accepted.**
     */
    public function testACitationWithARowIsAccepted(): void
    {
        self::assertAccepted($this->ranOverRepository(self::files()));
    }

    /**
     * **A citation named in the notice section is accepted.**
     *
     * What lets this gate be green honestly: the document has the state of
     * 25.08.2026 while the register of 12.11.2026 counts more identifiers, so
     * some citations are correct and simply answered elsewhere.
     */
    public function testACitationNamedInTheNoticeSectionIsAccepted(): void
    {
        $files = self::files();
        $files[self::CITER] = self::citing(self::EXCUSED);

        self::assertAccepted($this->ranOverRepository($files));
    }

    /**
     * **The document is not read as a citer of its own identifiers.**
     *
     * It defines them rather than citing them, and
     * "docs/requirements.md:475 cites R-CAL-42" is a message with nothing in
     * it for a reader. Here the document names an identifier it gives no row
     * to: with the pathspec, that is the document explaining something; read
     * as a citation it would be a violation of the document against itself.
     */
    public function testTheDocumentIsNotReadAsACiter(): void
    {
        self::assertAccepted($this->ranOverRepository(self::files(mentioning: self::ONLY_IN_PROSE)));
    }

    /**
     * What the gate says about a tree that is a git repository.
     *
     * Only the named paths are handed to the index, because the index is
     * what `git grep` looks at.
     *
     * @param array<string, string> $files
     *
     * @return array{int, string}
     */
    private function ranOverRepository(array $files, string ...$tracking): array
    {
        $root = $this->treeWith($files);

        self::asARepository($root, ...($tracking === [] ? ['docs', 'src'] : $tracking));

        return $this->ranIn($root);
    }

    /**
     * A tree the gate accepts, with an optional mention in the document's
     * prose that no row answers.
     *
     * @return array<string, string>
     */
    private static function files(string $mentioning = ''): array
    {
        return [
            self::SPEC => self::document($mentioning),
            self::CITER => self::citing(self::WITH_A_ROW),
        ];
    }

    /**
     * The document: one row, one excused identifier, and whatever prose the
     * case asked for.
     */
    private static function document(string $mentioning): string
    {
        return "# Anforderungen\n\n## Geltungsbereich\n\nWas hier steht, gilt."
            . ($mentioning === '' ? '' : ' Zu ' . $mentioning . ' siehe das Grundlagendokument.')
            . "\n\n## Kennungen außerhalb dieser Fassung\n\n"
            . "| Kennung | Wo sie steht |\n|---|---|\n| " . self::EXCUSED . " | im Grundlagendokument |\n\n"
            . "## Qualität\n\n| Kennung | Anforderung |\n|---|---|\n| " . self::WITH_A_ROW . " | Etwas MUSS gelten. |\n";
    }

    /**
     * A source file whose DocBlock cites one identifier, on line 5.
     */
    private static function citing(string $identifier): string
    {
        return "<?php\n\n/**\n * Why this exists.\n * " . $identifier . " asks for it.\n */\nfinal class Thing\n{\n}\n";
    }
}
