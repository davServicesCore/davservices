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
 * Shared helpers for the repository's own quality gates.
 *
 * Deliberately dependency-free and deliberately simple: these checks run before anything else in the pipeline, so they must work on a bare checkout without vendor/.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

final class Scanner
{
    /**
     * Classes and interfaces that ship with PHP but may not be autoloaded at
     * the moment a check runs, so class_exists() alone would not find them.
     *
     * @var list<string>
     */
    private const ALWAYS_CORE = [
        'ArrayAccess', 'Countable', 'IteratorAggregate', 'Iterator', 'JsonSerializable',
        'Stringable', 'Traversable', 'Throwable', 'DateTimeInterface', 'DateTimeImmutable',
        'DateTimeZone', 'DateInterval', 'DatePeriod', 'DOMDocument', 'DOMElement',
        'XMLReader', 'XMLWriter', 'SplFileInfo', 'SplObjectStorage', 'SplQueue',
        'ArrayIterator', 'ArrayObject', 'Generator', 'Closure', 'WeakMap',
        'PDO', 'PDOStatement', 'PDOException', 'InvalidArgumentException',
        'RuntimeException', 'LogicException', 'UnexpectedValueException',
        'OutOfBoundsException', 'RangeException', 'DomainException', 'Exception',
        'Error', 'TypeError', 'ValueError', 'JsonException',
    ];

    /**
     * @return list<string> Absolute paths of every .php file below $dir.
     */
    public static function phpFiles(string $dir): array
    {
        $real = realpath($dir);

        if ($real === false || !is_dir($real)) {
            return [];
        }

        $files = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        );

        // **The key is the path**, and asking whether that is a string is a
        // question with an answer. Taking the value instead meant proving to
        // the analyser that it is an `SplFileInfo` — a line of code no test
        // could ever tell apart from `true`, because the walk hands over
        // nothing else.
        foreach ($it as $path => $entry) {
            if (is_string($path) && str_ends_with($path, '.php')) {
                $files[] = $path;
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every PHP file that is shipped inside the package: src/ plus the root
     * autoload.php.
     *
     * The Composer-free autoloader is distributed and is hashed into MANIFEST.json, so it is production code and the production rules apply to it. Leaving it out would exempt the one file that embodies the no-runtime-dependencies promise from the check that enforces it.
     *
     * @return list<string>
     */
    public static function productionFiles(): array
    {
        $files = self::phpFiles(__DIR__ . '/../../src');
        $autoload = realpath(__DIR__ . '/../../autoload.php');

        if ($autoload !== false) {
            $files[] = $autoload;
        }

        sort($files);

        return $files;
    }

    /**
     * Every PHP file the repository owns: the five trees it writes, and the
     * two files at its root.
     *
     * Wider than productionFiles() on purpose. "This needs documenting" is a
     * rule about what ships, so it is asked of the package; "this DocBlock
     * describes nothing" is true of any PHP file, and the accident that
     * strands one happens most often in a test.
     *
     * `contract/` is one of the five although it ships, because it is the
     * one tree that is both: {@see ContractSuite} explains why the contract
     * test suite is delivered and why the runtime rules still do not reach
     * it. Leaving it out here would have taken 3,261 lines out of every
     * DocBlock check the day they moved.
     *
     * @return list<string>
     */
    public static function repositoryFiles(): array
    {
        $root = __DIR__ . '/../..';
        $files = [];

        foreach (['src', 'contract', 'tests', 'bin', 'examples'] as $tree) {
            $files = array_merge($files, self::phpFiles($root . '/' . $tree));
        }

        foreach (['autoload.php', '.php-cs-fixer.dist.php'] as $atTheRoot) {
            $path = realpath($root . '/' . $atTheRoot);

            if ($path !== false) {
                $files[] = $path;
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The lines of DocBlocks that describe nothing, because another DocBlock
     * follows them.
     *
     * PHP attaches the **last** DocBlock before a declaration, so a DocBlock
     * with another behind it has lost its element — while a check that walks
     * backwards from the declaration to the nearest DocBlock still finds one.
     * That is why such a pair reads as documented from the only side the
     * other check looks from.
     *
     * Whitespace, ordinary comments and attributes between the two change
     * nothing and are stepped over. An attribute is itself written above the
     * element it belongs to, so it settles nothing about what a DocBlock
     * above *it* describes — and an insertion anchored on a signature rather
     * than on the attribute lands exactly there.
     *
     * @return list<int>
     */
    public static function strandedDocBlocks(string $code): array
    {
        $stranded = [];
        $pending = null;
        $attribute = 0;

        foreach (token_get_all($code) as $token) {
            // An attribute is stepped over whole. Its brackets are counted,
            // because an argument may bring its own: `#[Of([1, 2])]` would
            // otherwise look as though it ended at the inner one.
            //
            // **Only plain brackets**: an attribute cannot stand inside
            // another one's arguments, which are constant expressions, so a
            // second `#[` while this one is open is not something PHP will
            // tokenise.
            if ($attribute > 0) {
                if ($token === '[') {
                    $attribute++;
                } elseif ($token === ']') {
                    $attribute--;
                }

                continue;
            }

            if (is_array($token) && $token[0] === T_ATTRIBUTE) {
                $attribute = 1;

                continue;
            }

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT], true)) {
                continue;
            }

            if (is_array($token) && $token[0] === T_DOC_COMMENT) {
                if ($pending !== null) {
                    $stranded[] = $pending;
                }

                $pending = $token[2];

                continue;
            }

            $pending = null;
        }

        return $stranded;
    }

    /**
     * Extracts `use` imports without executing or including the file.
     *
     * **Three things spell themselves `use` and are not imports**, and each
     * would arrive at {@see self::isCoreSymbol()} as a class nobody can find,
     * so the gate for runtime dependencies would report a file for depending
     * on something it does not:
     *
     * - `use function` and `use const` bring a symbol rather than a class,
     *   which {@see self::readQualifiedName()} answers with an empty name;
     * - a trait's `use Thing;` stands **inside** a body, where an import
     *   cannot, so the depth tells them apart;
     * - a closure's `use ($var)` brings a variable, and at the top of a script
     *   it stands exactly where an import would — so what is in front of it
     *   answers with an empty name for the same reason it does for a function:
 *   what follows the word is a `(` and not a name.
     *
     * **A grouped import reads as its prefix alone**, because the name stops
     * at the `{`. Nothing here uses one: `@PSR12` splits them into a statement
     * apiece, so the style gate keeps this honest.
     *
     * @return array<int, string> Line number => fully qualified name.
     */
    public static function useStatements(string $file): array
    {
        $imports = [];
        $tokens = token_get_all((string) file_get_contents($file));
        $depth = 0;

        foreach ($tokens as $i => $token) {
            // `T_CURLY_OPEN` and `T_DOLLAR_OPEN_CURLY_BRACES` are the braces
            // that open inside a string. Both close with an ordinary `}`, so
            // counting them keeps the balance.
            if ($token === '{'
                || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                ++$depth;
            } elseif ($token === '}') {
                --$depth;
            } elseif (is_array($token) && $token[0] === T_USE && $depth === 0) {
                $name = self::readQualifiedName(array_slice($tokens, $i + 1));

                if ($name !== '') {
                    $imports[$token[2]] = $name;
                }
            }
        }

        return $imports;
    }

    /**
     * Reads the qualified name at the start of a token run, up to the end of
     * the statement.
     *
     * Returns an empty string for `use function` and `use const`, which import
     * symbols rather than classes and are outside what the checks care about.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function readQualifiedName(array $tokens): string
    {
        $name = '';

        foreach ($tokens as $token) {
            // **Any single character ends the name**: the `;` that closes the
            // statement, the `{` of a group or of a namespace block, the `,`
            // of a list. A name is made of word tokens, so whatever is not one
            // is not part of it — and asking it that way leaves no case that
            // cannot happen.
            if (!is_array($token)) {
                break;
            }
            // **An alias ends the name.** `use App\\Thing as Other` imports
            // `App\\Thing`; running the alias on would hand the gates
            // `App\\ThingOther`, which is nobody's class — so the one check
            // that keeps third-party classes out would report a name that
            // does not exist, and the layer the real one belongs to would go
            // unseen.
            if ($token[0] === T_AS) {
                break;
            }
            if (in_array($token[0], [T_FUNCTION, T_CONST], true)) {
                return '';
            }
            if (in_array($token[0], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $name .= $token[1];
            }
        }

        return trim($name, '\\');
    }

    public static function declaredNamespace(string $file): ?string
    {
        $tokens = token_get_all((string) file_get_contents($file));

        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_NAMESPACE) {
                continue;
            }

            $name = self::readQualifiedName(array_slice($tokens, $i + 1));

            return $name === '' ? null : $name;
        }

        return null;
    }

    /**
     * A symbol counts as "core" when it ships with PHP itself.
     */
    public static function isCoreSymbol(string $fqcn): bool
    {
        // Anything namespaced that is not DavServices\ is by definition third party, except the PHP-internal namespaces.
        if (str_contains($fqcn, '\\')) {
            return str_starts_with($fqcn, 'JetBrains\\PhpStorm\\');
        }

        // **The list is only for what is not declared yet.** Whether a name
        // is declared is what the three questions above answer, so holding a
        // copy of `get_declared_classes()` beside them said the same thing a
        // second time — and said it as it was at the moment somebody first
        // asked, which is worse than not saying it at all.
        return class_exists($fqcn, false)
            || interface_exists($fqcn, false)
            || enum_exists($fqcn, false)
            || in_array($fqcn, self::ALWAYS_CORE, true);
    }

    /**
     * @param list<string> $layers
     */
    public static function layerOf(?string $name, array $layers): ?string
    {
        if ($name === null) {
            return null;
        }

        foreach ($layers as $layer) {
            if (str_starts_with($name, 'DavServices\\' . $layer . '\\')
                || $name === 'DavServices\\' . $layer) {
                return $layer;
            }
        }

        return null;
    }

    public static function rel(string $path): string
    {
        $root = realpath(__DIR__ . '/../..');
        $real = realpath($path);

        return $root !== false && $real !== false
            ? ltrim(str_replace($root, '', $real), DIRECTORY_SEPARATOR)
            : $path;
    }

    /**
     * Says how a check went, and answers the code the script is to exit with.
     *
     * **The code is answered rather than taken**, which is what makes this
     * testable at all: a function that calls `exit()` ends whatever is trying
     * it, so every call site reads `exit(Scanner::report(…))` and the decision
     * stays here, where it has cases.
     *
     * The streams are arguments for the same reason. A test hands it two in
     * memory and reads back what was written; nothing else passes them.
     *
     * @param list<string> $violations
     * @param resource $out Where a pass is said
     * @param resource $err Where a failure is said, with every violation
     *
     * @return int The exit code: 0 where the check passed
     */
    public static function report(string $check, array $violations, $out = STDOUT, $err = STDERR): int
    {
        if ($violations === []) {
            fwrite($out, sprintf("  OK   %s\n", $check));

            return 0;
        }

        fwrite($err, sprintf("  FAIL %s — %d violation(s)\n", $check, count($violations)));

        // **Named rather than counted.** A count says that something is wrong
        // and leaves somebody to find it, and these run where nobody is
        // watching.
        foreach ($violations as $violation) {
            fwrite($err, '       ' . $violation . "\n");
        }

        return 1;
    }
}
