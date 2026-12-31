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

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Counter-tests for `bin/check-forbidden-terms.php`.
 *
 * > R-QS-30: Automatisierte Prüfungen, die den Build brechen: null
 * > Laufzeitabhängigkeiten, Namensraumkonsistenz, **Begriffssperre**,
 * > Schichtenrichtung, Abdeckungsuntergrenze, Ladbarkeit ohne Composer,
 * > Lauffähigkeit ohne `intl`.
 *
 * What a term lock is for is written in the gate rather than in a row:
 * davServices knows about principals and privileges, and must never learn
 * about spaces, roles or memberships. The requirement above says that such a
 * check breaks the build, which is the half a counter-test can measure.
 *
 * The gate reads shipped code as tokens and refuses an application-layer word
 * used as an identifier. Its interesting half is what it lets through: a
 * property name out of a specification is not a concept of an application,
 * and renaming `DAV:group-membership` would mean answering a property no
 * client ever asks for.
 */
final class ForbiddenTermsTest extends GateTestCase
{
    protected function gate(): string
    {
        return 'check-forbidden-terms.php';
    }

    /**
     * **An application-layer word used as an identifier is refused.**
     *
     * @param string $code what the file holds
     * @param string $term the word the gate must name
     */
    #[DataProvider('codeHoldingAForbiddenTerm')]
    public function testAnApplicationLayerTermIsRefused(string $code, string $term): void
    {
        $answer = $this->ranOver(['src/davservices/Dav/Thing.php' => self::fileWith($code)]);

        self::assertRefused($answer, sprintf('application-layer term "%s"', $term));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function codeHoldingAForbiddenTerm(): iterable
    {
        yield 'a method name' => ['    public function tenantOf(): void {}', 'tenant'];
        yield 'a variable' => ['    public function a(): void { $spaceAdmin = 1; }', 'space'];
        yield 'a string' => ["    public const A = 'superadmin';", 'superadmin'];
        yield 'a word in the middle' => ['    public function theRoleOf(): void {}', 'role'];
        yield 'a membership of its own invention' => ['    public function spaceMembership(): void {}', 'membership'];
    }

    /**
     * **A name a specification itself writes is accepted.**
     *
     * `group-membership` is RFC 3744 §4.4 and support for it is REQUIRED, so
     * the word is allowed in that company and nowhere else.
     *
     * @param string $code what the file holds
     */
    #[DataProvider('codeASpecificationPutThere')]
    public function testANameOutOfASpecificationIsAccepted(string $code): void
    {
        self::assertAccepted($this->ranOver(['src/davservices/Dav/Thing.php' => self::fileWith($code)]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codeASpecificationPutThere(): iterable
    {
        yield 'the RFC 3744 property' => ['    public function groupMembership(): void {}'];
        yield 'as a string' => ["    public const A = 'group-membership';"];
        yield 'nothing forbidden at all' => ['    public function privilegesOf(): void {}'];
    }

    /**
     * **A comment may say the word.**
     *
     * The rule is about what this library *knows*, and the clearest way to
     * record that it deliberately knows nothing about tenants is to write
     * the word down. A gate that refused that would make its own reasoning
     * unwritable.
     */
    public function testAForbiddenWordInAComment(): void
    {
        $answer = $this->ranOver([
            'src/davservices/Dav/Thing.php' => self::fileWith(
                "    /** Knows nothing of a tenant, a space or a role. */\n"
                . "    // and neither of a membership\n"
                . '    public function privilegesOf(): void {}',
            ),
        ]);

        self::assertAccepted($answer);
    }

    /**
     * **A tree with nothing shipped in it is accepted.**
     *
     * The answer a gate whose file walk found nothing gives for every tree.
     * Kept beside the cases above so the two cannot both be green for the
     * wrong reason.
     */
    public function testATreeWithNoShippedCodeIsAccepted(): void
    {
        self::assertAccepted($this->ranOver([]));
    }

    private static function fileWith(string $body): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace DavServices\\Dav;\n\n"
            . "final class Thing\n{\n" . $body . "\n}\n";
    }
}
