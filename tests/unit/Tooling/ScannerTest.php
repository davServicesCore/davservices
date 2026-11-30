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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Scanner;

require_once __DIR__ . '/../../../bin/lib/Scanner.php';

/**
 * Test list for the DocBlock that describes nothing.
 *
 * PHP attaches the **last** DocBlock before a declaration. So when something
 * lands between a DocBlock and the element it was written for — an insertion
 * anchored on the signature or on an attribute, say — the words of the first
 * are gone, and the element carries somebody else's.
 *
 * The gate that asks a declaration for its DocBlock cannot see this: it walks
 * backwards from the declaration to the nearest DocBlock and finds one every
 * time. Asked the other way round the answer is plain, and it needs no
 * exceptions: **a DocBlock immediately followed by another DocBlock describes
 * nothing.**
 *
 * That is a statement about any PHP file rather than about what ships, so it
 * is asked of every file the repository owns — which is where it matters,
 * since four of the seven strandings found here were in tests.
 */
final class ScannerTest extends TestCase
{
    /**
     * **Asked the other way round**: not "has this declaration a DocBlock?"
     * but "has this DocBlock anything to describe?".
     *
     * @param string $code The file's source
     * @param list<int> $stranded Lines of the DocBlocks that describe nothing
     */
    #[DataProvider('filesWithAndWithoutAStrandedDocBlock')]
    public function testADocBlockFollowedByAnotherDocBlockDescribesNothing(
        string $code,
        array $stranded,
    ): void {
        self::assertSame($stranded, Scanner::strandedDocBlocks($code));
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function filesWithAndWithoutAStrandedDocBlock(): iterable
    {
        // The accident itself, and the shape of all seven found in this
        // repository: the first DocBlock keeps its words and loses its
        // element.
        yield 'a DocBlock stranded above another' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /**
                     * The words that get lost.
                     */
                    /**
                     * The DocBlock PHP attaches instead.
                     */
                    public function doIt(): void {}
                }
                PHP,
            [5],
        ];

        // **An attribute by itself strands nothing**, and must not be
        // refused: nothing has taken the words off the method, which still
        // carries them across the attribute.
        yield 'a DocBlock above an attribute' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /**
                     * Describes the method below, across the attribute.
                     */
                    #[DataProvider('cases')]
                    public function doIt(): void {}
                }
                PHP,
            [],
        ];

        // **But an attribute between the two does not rescue the first
        // either** — and this is the shape an insertion anchored on the
        // signature leaves behind, rather than on the attribute. PHP attaches
        // the last DocBlock here as anywhere else, so the words above the
        // attribute describe nothing.
        yield 'an attribute between the two' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /**
                     * The words that get lost.
                     */
                    #[DataProvider('cases')]
                    /**
                     * The DocBlock PHP attaches instead.
                     */
                    public function doIt(): void {}
                }
                PHP,
            [5],
        ];

        // **An argument may bring brackets of its own.** Stepping over the
        // attribute by its first `]` would stop inside this one and read the
        // rest of it as code, which would reset the search and lose the
        // stranding.
        yield 'an attribute carrying a bracket' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /**
                     * The words that get lost.
                     */
                    #[Of([1, 2])]
                    /**
                     * The DocBlock PHP attaches instead.
                     */
                    public function doIt(): void {}
                }
                PHP,
            [5],
        ];

        // Two DocBlocks with their own elements between them are two
        // documented methods, not a pair.
        yield 'two DocBlocks that each have an element' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /** Describes doIt(). */
                    public function doIt(): void {}

                    /** Describes doItAgain(). */
                    public function doItAgain(): void {}
                }
                PHP,
            [],
        ];

        // Three in a row are two accidents, not one: each of the first two
        // has lost its element.
        yield 'three DocBlocks in a row' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /** First. */
                    /** Second. */
                    /** Third. */
                    public function doIt(): void {}
                }
                PHP,
            [5, 6],
        ];

        // **An ordinary comment does not rescue the first.** PHP attaches the
        // last DocBlock either way, so a note left between the two changes
        // nothing about what the words above it describe — which is nothing.
        yield 'a comment between the two' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /** The words that get lost. */
                    // A note somebody left between them.
                    /** The DocBlock PHP attaches instead. */
                    public function doIt(): void {}
                }
                PHP,
            [5],
        ];

        // A file DocBlock above a `declare` is the shape this repository's own
        // tooling uses, and nothing but code follows it.
        yield 'a file DocBlock above a declaration' => [
            <<<'PHP'
                <?php

                /**
                 * What this file is for.
                 */
                declare(strict_types=1);

                class Something
                {
                    /** Describes doIt(). */
                    public function doIt(): void {}
                }
                PHP,
            [],
        ];

        // **A DocBlock with nothing at all after it is a different question**,
        // and this guard does not answer it: what it is here for is the pair,
        // where words were taken off an element that still exists. A trailing
        // one is dead text, and refusing it would be a second rule wearing
        // the first one's name.
        yield 'a DocBlock at the end of the file' => [
            <<<'PHP'
                <?php

                class Something
                {
                    /** Describes doIt(). */
                    public function doIt(): void {}
                }

                /** Nothing follows this. */
                PHP,
            [],
        ];

        yield 'a file with no DocBlock at all' => [
            <<<'PHP'
                <?php

                class Something
                {
                    public function doIt(): void {}
                }
                PHP,
            [],
        ];
    }

    /**
     * **The question is asked of every file the repository owns**, not only of
     * what ships: "needs documenting" is a rule about the package, while "this
     * DocBlock describes nothing" is true of any PHP file — and the accident
     * happens most often in a test.
     */
    public function testEveryOwnFileIsLookedAt(): void
    {
        $files = self::ownFilesFromTheRoot();

        self::assertContains('src/davservices/Dav/Server.php', $files);
        self::assertContains('tests/unit/Tooling/ScannerTest.php', $files);
        self::assertContains('bin/check-docblocks.php', $files);
        self::assertContains('autoload.php', $files);
    }

    /**
     * **And of nothing else.** `vendor/` is somebody else's code and `build/`
     * is output; a gate that walked into either would report findings nobody
     * in this repository can fix.
     */
    public function testNothingBorrowedOrBuiltIsLookedAt(): void
    {
        foreach (self::ownFilesFromTheRoot() as $file) {
            self::assertStringStartsNotWith('vendor/', $file);
            self::assertStringStartsNotWith('build/', $file);
        }
    }

    /**
     * Whatever ships is among them, so broadening the question cannot narrow
     * it by accident.
     */
    public function testWhatShipsIsAmongThem(): void
    {
        self::assertSame(
            [],
            array_diff(Scanner::productionFiles(), Scanner::repositoryFiles()),
        );
    }

    /**
     * **What ships is `src/` and the autoloader at the root**, and both are
     * named here because each arrives by its own line of code.
     *
     * The Composer-free autoloader is distributed and hashed into
     * `MANIFEST.json`, so the production rules apply to it; leaving it out
     * would exempt the one file that embodies the no-runtime-dependencies
     * promise from the check that enforces it.
     */
    public function testWhatShipsIsTheLibraryAndItsAutoloader(): void
    {
        $ships = self::fromTheRoot(Scanner::productionFiles());

        self::assertContains('src/davservices/Dav/Server.php', $ships);
        self::assertContains('autoload.php', $ships);
    }

    /**
     * **And every list comes back in one order**, whatever order the walk
     * found them in — the autoloader is appended last and sorts first, so a
     * list that was merely built would not be in this one.
     */
    public function testEveryListComesBackSorted(): void
    {
        foreach ([Scanner::productionFiles(), Scanner::repositoryFiles()] as $files) {
            $sorted = $files;

            sort($sorted);

            self::assertSame($sorted, $files);
            self::assertGreaterThan(1, count($files));
        }
    }

    /**
     * **Every import is read, and nothing that merely spells itself `use`.**
     *
     * The three things that are not imports each fail differently if they are
     * read as one: `use function` and `use const` bring a symbol rather than a
     * class, a closure's `use ($var)` brings a variable, and a trait's
     * `use Thing;` names something the file already has. Each would arrive at
     * {@see Scanner::isCoreSymbol()} as a class nobody can find, and the gate
     * for runtime dependencies would report a file that imports nothing.
     *
     * @param string $code The file's source
     * @param array<int, string> $imports What it imports, by line
     */
    #[DataProvider('filesAndWhatTheyImport')]
    public function testEveryImportIsReadAndNothingElseIs(string $code, array $imports): void
    {
        $file = self::aFileHolding($code);

        try {
            self::assertSame($imports, Scanner::useStatements($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * @return iterable<string, array{string, array<int, string>}>
     */
    public static function filesAndWhatTheyImport(): iterable
    {
        yield 'an ordinary import' => ["<?php\n\nuse App\\Thing;\n", [3 => 'App\\Thing']];

        // **An alias is not part of the name.** `use App\Thing as Other`
        // imports `App\Thing`; running the alias into it would hand the gates
        // `App\ThingOther`, which is nobody's class — so a file that imports
        // one third-party class under a short name would be reported as
        // importing something that does not exist, and a layer it belongs to
        // would go unseen.
        yield 'an alias stops the name' => [
            "<?php\n\nuse App\\Thing as Other;\n",
            [3 => 'App\\Thing'],
        ];

        yield 'a fully qualified import' => ["<?php\n\nuse \\Vendor\\Root;\n", [3 => 'Vendor\\Root']];

        // A function and a constant import bring symbols rather than classes,
        // which is why the name comes back empty and the line is left out.
        yield 'a function import is no class' => ["<?php\n\nuse function App\\helper;\n", []];
        yield 'a constant import is no class' => ["<?php\n\nuse const App\\LIMIT;\n", []];

        // **A closure carries its own `use`**, and at the top of a script it
        // sits exactly where an import would.
        yield "a closure's use is no import" => [
            "<?php\n\n\$kept = 1;\n\n\$f = function () use (\$kept): int {\n    return \$kept;\n};\n",
            [],
        ];

        // **And a trait's `use` is inside a class**, where an import cannot be:
        // the file already has the trait, and reading it as an import would
        // name a class the gate then cannot find.
        yield "a trait's use is no import" => [
            "<?php\n\nuse App\\Thing;\n\nfinal class Example\n{\n    use SomeTrait;\n}\n",
            [3 => 'App\\Thing'],
        ];

        yield 'a file that imports nothing' => ["<?php\n\necho 1;\n", []];

        // **Each import is read where it stands**, which is what the line
        // number is for: a report names the line, and a second import read
        // from the first one's place would name the wrong one.
        yield 'two imports, each on its own line' => [
            "<?php\n\nuse App\\One;\nuse App\\Two;\n",
            [3 => 'App\\One', 4 => 'App\\Two'],
        ];

        // **An import below a body has to be found again**, which is what
        // asks the count to come back to nought and not merely to leave
        // nought: PHP takes a `use` at file scope wherever it stands, and a
        // count that went the other way at either brace would never reach
        // nought again.
        yield 'an import below a class' => [
            "<?php\n\nfinal class Example\n{\n    public function run(string \$name): string\n    {\n"
            . "        return \"{\$name}!\";\n    }\n}\n\nuse App\\Thing;\n",
            [11 => 'App\\Thing'],
        ];

        // **A brace inside a string is still a brace.** `"{$name}"` opens one
        // that closes with an ordinary `}`, so a count that passed it over
        // would leave the method one too low — and read the trait's `use`
        // below as an import of a class nobody has.
        yield "a trait's use below an interpolated string" => [
            "<?php\n\nuse App\\Thing;\n\nfinal class Example\n{\n"
            . "    public function run(string \$name): string\n    {\n"
            . "        return \"{\$name}!\";\n    }\n\n    use SomeTrait;\n}\n",
            [3 => 'App\\Thing'],
        ];
    }

    /**
     * **Only PHP files, and in one order whatever order they were found in.**
     *
     * The fixture is built so the two orders differ: `B/` sorts before
     * `a.php` by byte and after it in the case-insensitive index NTFS keeps.
     * It matters because the gates print what they find, and a list that
     * came out in the order of the file system would read as a different
     * list on every machine.
     */
    public function testOnlyPhpFilesComeBackAndTheyComeBackSorted(): void
    {
        $dir = sys_get_temp_dir() . '/davservices-scanner-' . bin2hex(random_bytes(4));
        mkdir($dir . '/B', 0o777, true);
        file_put_contents($dir . '/a.php', '<?php');
        file_put_contents($dir . '/notes.md', 'not php');
        file_put_contents($dir . '/B/c.php', '<?php');

        // Named from `realpath()` rather than from the path that was built,
        // because the walk answers in the host's own spelling and a temporary
        // directory is reached by another.
        $root = realpath($dir);

        try {
            self::assertSame(
                [$root . DIRECTORY_SEPARATOR . 'B' . DIRECTORY_SEPARATOR . 'c.php',
                    $root . DIRECTORY_SEPARATOR . 'a.php'],
                Scanner::phpFiles($dir),
            );
        } finally {
            unlink($dir . '/a.php');
            unlink($dir . '/notes.md');
            unlink($dir . '/B/c.php');
            rmdir($dir . '/B');
            rmdir($dir);
        }
    }

    /**
     * **A directory that is not there holds no PHP files**, which is an answer
     * rather than a failure: a tree the repository does not have — `examples/`
     * in a checkout that left it out — leaves the gates with nothing to say
     * instead of nothing to run.
     */
    public function testADirectoryThatIsNotThereHoldsNoPhpFiles(): void
    {
        self::assertSame(
            [],
            Scanner::phpFiles(sys_get_temp_dir() . '/davservices-nowhere-' . bin2hex(random_bytes(4))),
        );
    }

    /**
     * **The namespace a file declares, and null where it declares none.** The
     * layer check asks this of every production file first: without a
     * namespace there is no layer, and a file with no layer is not held to
     * the direction rule.
     *
     * @param string $code The file's source
     */
    #[DataProvider('filesAndTheirNamespace')]
    public function testTheDeclaredNamespaceIsRead(string $code, ?string $namespace): void
    {
        $file = self::aFileHolding($code);

        try {
            self::assertSame($namespace, Scanner::declaredNamespace($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function filesAndTheirNamespace(): iterable
    {
        yield 'a namespace' => ["<?php\n\nnamespace DavServices\\Dav;\n", 'DavServices\\Dav'];
        yield 'one segment' => ["<?php\n\nnamespace DavServices;\n", 'DavServices'];

        // **After a `declare`, which is where every file here has it.** The
        // name is read from the word `namespace` onwards rather than from the
        // top of the file: read from the top, the first thing that looks like
        // a name is `declare`, and what follows it is a `(` — so such a file
        // would report no namespace at all and the layer check would pass
        // over it.
        yield 'after a declare, as every file here has it' => [
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace DavServices\\Dav;\n",
            'DavServices\\Dav',
        ];
        yield 'none at all' => ["<?php\n\necho 1;\n", null];

        // **A file that imports and declares no namespace has none**, which
        // is a file in the global namespace: the layer check asks this first
        // and holds such a file to no direction. Read as a namespace, the
        // first thing that merely looks like a name — an import — would make
        // one up.
        yield 'imports, and no namespace' => ["<?php\n\nuse App\\Thing;\n", null];

        // **The global namespace is no namespace**, and `namespace { … }` is
        // how a file says so. Read as a namespace named nothing, the layer
        // check would ask which layer the empty string belongs to; read as
        // none, the file is outside the layers, which is what it is.
        yield 'the global namespace in a block' => ["<?php\n\nnamespace {\n    echo 1;\n}\n", null];

        // The first one wins, and there is never a second in this repository:
        // one namespace per file is what the style enforces.
        yield 'the first of two' => [
            "<?php\n\nnamespace One;\n\nnamespace Two;\n",
            'One',
        ];
    }

    /**
     * **What ships with PHP, and what only looks as though it does.**
     *
     * The gate for runtime dependencies asks this of every import that is not
     * `DavServices\`: an answer of false is a violation, so a wrong yes would
     * let a third-party class through the one check that exists to keep them
     * out.
     *
     * @param string $symbol The name as a file imports it
     */
    #[DataProvider('symbolsAndWhetherTheyShipWithPhp')]
    public function testASymbolIsCoreOrItIsNot(string $symbol, bool $core): void
    {
        self::assertSame($core, Scanner::isCoreSymbol($symbol));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function symbolsAndWhetherTheyShipWithPhp(): iterable
    {
        yield 'an interface of the language' => ['Countable', true];
        yield 'a class of the language' => ['ArrayObject', true];
        yield 'one the engine declares without an extension' => ['SplStack', true];
        yield 'a name nothing declares' => ['NotAClassAnybodyHas', false];

        // **Namespaced is third party by definition**, and that is the rule
        // rather than a lookup: the callers have already taken `DavServices\`
        // out, so whatever is left with a namespace came from somewhere else.
        yield 'something namespaced' => ['Vendor\\Thing', false];

        // Even this library's own classes, because the callers ask about them
        // before they ask here — the answer is about what ships with PHP.
        yield "even this library's own" => ['DavServices\\Dav\\Server', false];

        // The one namespaced exception: PhpStorm's attributes are stubs that
        // exist only in an IDE, so a file naming one depends on nothing at run
        // time.
        yield "the IDE's own attributes" => ['JetBrains\\PhpStorm\\Pure', true];
    }

    /**
     * **Which layer a name belongs to, and null for a name outside them all.**
     *
     * @param list<string> $layers
     */
    #[DataProvider('namesAndTheirLayer')]
    public function testALayerIsFoundByItsPrefix(?string $name, array $layers, ?string $layer): void
    {
        self::assertSame($layer, Scanner::layerOf($name, $layers));
    }

    /**
     * @return iterable<string, array{string|null, list<string>, string|null}>
     */
    public static function namesAndTheirLayer(): iterable
    {
        yield 'a class inside a layer' => ['DavServices\\Dav\\Server', ['Dav', 'CalDav'], 'Dav'];

        // **The layer itself counts as being in it**, which is what a class
        // directly in `DavServices\Dav` is.
        yield 'the layer itself' => ['DavServices\\Dav', ['Dav'], 'Dav'];

        // And a prefix that only looks like one: `DavServices\DavSomething`
        // starts with the same letters and is a different layer.
        yield 'a longer name that merely starts the same' => ['DavServices\\DavOther\\X', ['Dav'], null];

        yield 'a class outside every layer' => ['DavServices\\Uri\\Path', ['Dav'], null];
        yield 'no name at all' => [null, ['Dav'], null];
    }

    /**
     * **A path this repository does not hold is named as it arrived.** The
     * gates print `rel()`'s answer beside every violation, so a path that
     * cannot be resolved has to come back readable rather than empty — an
     * empty one would name no file at all.
     */
    public function testAPathOutsideTheRepositoryIsNamedAsItCame(): void
    {
        $nowhere = sys_get_temp_dir() . '/davservices-nowhere-' . bin2hex(random_bytes(4)) . '.php';

        self::assertSame($nowhere, Scanner::rel($nowhere));
    }

    /**
     * **A gate that passed says so in one line and answers 0.**
     *
     * The code is returned rather than handed to `exit()`, because a function
     * that exits cannot be tried: every call site is `exit(Scanner::report(…))`
     * and the decision is here, where it has cases.
     */
    public function testAPassingCheckSaysSoAndAnswersNothingWrong(): void
    {
        $out = self::aStreamInMemory();
        $err = self::aStreamInMemory();

        self::assertSame(0, Scanner::report('the thing that was checked', [], $out, $err));
        self::assertSame("  OK   the thing that was checked\n", self::readBack($out));
        self::assertSame('', self::readBack($err));
    }

    /**
     * **And a gate that failed answers 1, on the error stream, with every
     * violation named.**
     *
     * Named rather than counted: a count tells somebody that something is
     * wrong and leaves them to find it, and the gates run where nobody is
     * watching.
     */
    public function testAFailingCheckNamesEveryViolationAndAnswersOne(): void
    {
        $out = self::aStreamInMemory();
        $err = self::aStreamInMemory();

        self::assertSame(1, Scanner::report('layer direction', ['a.php:1  up', 'b.php:2  up'], $out, $err));
        self::assertSame('', self::readBack($out));

        // Word for word, because every piece of it is read by somebody: the
        // name of the check, how many there are, and one violation a line
        // under an indent that sets them apart from the heading.
        self::assertSame(
            "  FAIL layer direction \u{2014} 2 violation(s)\n"
            . "       a.php:1  up\n"
            . "       b.php:2  up\n",
            self::readBack($err),
        );
    }

    /**
     * A file holding that source, for the two readers that take a path.
     */
    private static function aFileHolding(string $code): string
    {
        $file = sys_get_temp_dir() . '/davservices-scanner-' . bin2hex(random_bytes(4)) . '.php';

        file_put_contents($file, $code);

        return $file;
    }

    /**
     * A stream in memory, so that what a check says can be read back instead
     * of landing on the terminal of whoever is running the tests.
     *
     * @return resource
     */
    private static function aStreamInMemory()
    {
        $stream = fopen('php://memory', 'w+');

        if ($stream === false) {
            self::fail('No stream to write to.');
        }

        return $stream;
    }

    /**
     * What was written to that stream.
     *
     * @param resource $stream
     */
    private static function readBack($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * The repository's own files, named the way the root names them.
     *
     * @return list<string>
     */
    private static function ownFilesFromTheRoot(): array
    {
        return self::fromTheRoot(Scanner::repositoryFiles());
    }

    /**
     * Those files, named the way the root names them.
     *
     * `Scanner::rel()` answers in the separator of the host, so the paths are
     * laid on one spelling here — otherwise this test would read Windows'
     * answer as a different file from the one CI sees.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private static function fromTheRoot(array $files): array
    {
        return array_map(
            static fn (string $file): string => str_replace('\\', '/', Scanner::rel($file)),
            $files,
        );
    }
}
