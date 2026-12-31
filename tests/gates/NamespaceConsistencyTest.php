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
 * Counter-tests for `bin/check-namespace.php`.
 *
 * > R-ENV-09: Der PHP-Namensraum der Bibliothek lautet `DavServices\`.
 *
 * > R-ENV-07: Die Bibliothek MUSS einen eigenen PSR-4-Autoloader mitbringen
 * > und ohne Composer einbindbar sein.
 *
 * The second one is why the gate checks more than the prefix: a namespace
 * that does not match its directory is a class the bundled autoloader cannot
 * find, however correct the prefix is.
 */
final class NamespaceConsistencyTest extends GateTestCase
{
    protected function gate(): string
    {
        return 'check-namespace.php';
    }

    /**
     * **A namespace that does not match its directory is refused.**
     */
    public function testANamespaceThatDoesNotMatchItsDirectoryIsRefused(): void
    {
        $answer = $this->ranOver([
            'src/davservices/Xml/Writer.php' => self::fileDeclaring('DavServices\Dav', 'Writer'),
        ]);

        self::assertRefused($answer, 'PSR-4 requires DavServices\\Xml');
    }

    /**
     * **A namespace outside the library's own is refused.**
     *
     * A separate arm of the gate, and a separate failure: `Acme\Thing` is
     * not a mismatched directory, it is somebody else's prefix.
     */
    public function testANamespaceOutsideTheLibrarysOwnIsRefused(): void
    {
        $answer = $this->ranOver([
            'src/davservices/Xml/Writer.php' => self::fileDeclaring('Acme\Xml', 'Writer'),
        ]);

        self::assertRefused($answer, 'declares Acme\\Xml');
    }

    /**
     * **A file with no namespace at all is refused.**
     */
    public function testAFileWithNoNamespaceIsRefused(): void
    {
        $answer = $this->ranOver([
            'src/davservices/Xml/Writer.php' => "<?php\n\ndeclare(strict_types=1);\n\nfinal class Writer\n{\n}\n",
        ]);

        self::assertRefused($answer, 'no namespace declared');
    }

    /**
     * **A prefix that only begins like the library's own is refused.**
     *
     * `DavServicesExtra` starts with the same eleven characters as
     * `DavServices`, so a check written with `str_starts_with` and no
     * separator would take it for a namespace of this library — and then
     * complain about the directory instead, which sends a reader looking in
     * the wrong place.
     */
    public function testAPrefixThatMerelyBeginsLikeTheLibrarysIsRefusedAsForeign(): void
    {
        $answer = $this->ranOver([
            'src/davservices/Xml/Writer.php' => self::fileDeclaring('DavServicesExtra\Xml', 'Writer'),
        ]);

        self::assertRefused($answer, 'declares DavServicesExtra\\Xml');
    }

    /**
     * **A namespace that matches its directory is accepted.**
     *
     * Including a file directly under `src/davservices`, whose expected
     * namespace is `DavServices` with nothing after it — the one case where
     * the gate's own path arithmetic has to trim a trailing separator.
     *
     * @param array<string, string> $files the tree
     */
    #[DataProvider('treesThatMatch')]
    public function testANamespaceThatMatchesItsDirectoryIsAccepted(array $files): void
    {
        self::assertAccepted($this->ranOver($files));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function treesThatMatch(): iterable
    {
        yield 'one level down' => [[
            'src/davservices/Xml/Writer.php' => self::fileDeclaring('DavServices\Xml', 'Writer'),
        ]];

        yield 'two levels down' => [[
            'src/davservices/CalDav/Method/Put.php' => self::fileDeclaring('DavServices\CalDav\Method', 'Put'),
        ]];

        yield 'at the root of the tree' => [[
            'src/davservices/Server.php' => self::fileDeclaring('DavServices', 'Server'),
        ]];

        yield 'nothing at all' => [[
            'src/davservices/.keep' => '',
        ]];
    }

    /**
     * **A tree without `src/davservices` is refused, and refused alone.**
     *
     * Asked before anything else by the gate, because without that directory
     * every file in the tree is unresolvable and the answer would otherwise
     * be one fault reported as many.
     */
    public function testATreeWithoutTheSourceDirectoryIsRefused(): void
    {
        $answer = $this->ranOver(['composer.json' => '{}']);

        self::assertRefused($answer, 'src/davservices does not exist');
    }

    private static function fileDeclaring(string $namespace, string $name): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nfinal class {$name}\n{\n}\n";
    }
}
