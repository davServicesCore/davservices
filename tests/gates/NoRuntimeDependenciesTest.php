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
 * Counter-tests for `bin/check-no-runtime-deps.php`.
 *
 * > R-ENV-06: Die Bibliothek MUSS zur Laufzeit **ohne jedes Paket Dritter**
 * > auskommen. Fremdpakete DÜRFEN ausschließlich unter `require-dev`
 * > verwendet werden und NICHT in Produktivpfaden referenziert sein.
 *
 * > R-REL-05: […] und unter `require` ausschließlich `php` und
 * > `ext-*`-Einträgen. Ein Fremdpaket unter `require` MUSS den Build brechen.
 *
 * Two halves, and the gate checks both: what shipped code imports, and what
 * the manifest requires. Either one alone would miss the other — a `use` of
 * a package nobody declared, or a declared package nobody imports yet.
 */
final class NoRuntimeDependenciesTest extends GateTestCase
{
    protected function gate(): string
    {
        return 'check-no-runtime-deps.php';
    }

    /**
     * **Shipped code importing something outside the library is refused.**
     */
    public function testAnImportFromOutsideTheLibraryIsRefused(): void
    {
        $answer = $this->ranOver([
            'composer.json' => self::manifestRequiring([]),
            'src/davservices/Dav/Thing.php' => self::fileImporting('Sabre\\DAV\\Server'),
        ]);

        self::assertRefused($answer, 'use Sabre\\DAV\\Server');
    }

    /**
     * **A third-party package under `require` is refused.**
     *
     * The other half, and the one R-REL-05 puts in so many words. It fires
     * even when no file imports anything: a package declared is a package
     * installed, and `require` is what a consumer's `composer install` reads.
     */
    public function testAThirdPartyPackageUnderRequireIsRefused(): void
    {
        $answer = $this->ranOver([
            'composer.json' => self::manifestRequiring(['sabre/dav' => '^4.0']),
            'src/davservices/Dav/Thing.php' => self::fileImporting(null),
        ]);

        self::assertRefused($answer, 'third-party package "sabre/dav"');
    }

    /**
     * **What `require` is allowed to hold is accepted.**
     *
     * `php` and `ext-*` and nothing else, which is R-REL-05's own wording.
     *
     * @param array<string, string> $require what the manifest requires
     */
    #[DataProvider('requirementsThatAreAllowed')]
    public function testWhatRequireMayHoldIsAccepted(array $require): void
    {
        $answer = $this->ranOver([
            'composer.json' => self::manifestRequiring($require),
            'src/davservices/Dav/Thing.php' => self::fileImporting(null),
        ]);

        self::assertAccepted($answer);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function requirementsThatAreAllowed(): iterable
    {
        yield 'nothing' => [[]];
        yield 'the language' => [['php' => '>=8.2']];
        yield 'an extension' => [['ext-dom' => '*']];
        yield 'the language and four extensions' => [[
            'php' => '>=8.2',
            'ext-dom' => '*',
            'ext-libxml' => '*',
            'ext-mbstring' => '*',
            'ext-json' => '*',
        ]];
    }

    /**
     * **An import of a core symbol is accepted.**
     *
     * The library imports `DateTimeImmutable` and `InvalidArgumentException`
     * in hundreds of places. A gate that refused those would refuse the
     * library it is there to protect.
     *
     * @param string $fqcn what the file imports
     */
    #[DataProvider('importsThatAreCore')]
    public function testAnImportOfACoreSymbolIsAccepted(string $fqcn): void
    {
        $answer = $this->ranOver([
            'composer.json' => self::manifestRequiring(['php' => '>=8.2']),
            'src/davservices/Dav/Thing.php' => self::fileImporting($fqcn),
        ]);

        self::assertAccepted($answer);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function importsThatAreCore(): iterable
    {
        yield 'a date class' => ['DateTimeImmutable'];
        yield 'an exception' => ['InvalidArgumentException'];
        yield 'the library itself' => ['DavServices\\Xml\\Writer'];
    }

    /**
     * **A tree with nothing shipped and nothing required is accepted.**
     *
     * The answer a gate that stopped looking gives for every tree, kept
     * beside the refusals so the pair cannot both pass for the wrong reason.
     */
    public function testAnEmptyTreeIsAccepted(): void
    {
        self::assertAccepted($this->ranOver(['composer.json' => self::manifestRequiring([])]));
    }

    /**
     * @param array<string, string> $require
     */
    private static function manifestRequiring(array $require): string
    {
        return (string) json_encode(
            ['name' => 'davservices/davservices', 'require' => (object) $require],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        );
    }

    private static function fileImporting(?string $fqcn): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace DavServices\\Dav;\n\n"
            . ($fqcn === null ? '' : "use {$fqcn};\n\n")
            . "final class Thing\n{\n}\n";
    }
}
