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
 * Counter-tests for `bin/check-docblocks.php`.
 *
 * > R-CODE-04: Jede öffentliche Klasse, jedes Interface und jede
 * > öffentliche Methode MUSS einen DocBlock mit **Fließtext** besitzen […]
 * > Ein DocBlock, der ausschließlich aus Annotationen besteht, erfüllt diese
 * > Anforderung NICHT. Ausgenommen ist `__construct`: er wird vom DocBlock
 * > seiner Klasse abgedeckt […] Erzwungen durch `bin/check-docblocks.php`.
 *
 * The gate asks that twice over and from opposite directions: whether a
 * public declaration has a DocBlock, and whether a DocBlock has a
 * declaration. The second is the one no backwards walk can answer — PHP
 * attaches the *last* DocBlock before a declaration, so an insertion that
 * strands one leaves both of them looking documented.
 */
final class DocBlocksTest extends GateTestCase
{
    protected function gate(): string
    {
        return 'check-docblocks.php';
    }

    /**
     * **A public declaration with no DocBlock is refused.**
     *
     * @param string $code what the file holds
     * @param string $named what the gate must say about it
     */
    #[DataProvider('codeMissingADocBlock')]
    public function testAPublicDeclarationWithoutADocBlockIsRefused(string $code, string $named): void
    {
        self::assertRefused($this->ranOver(['src/davservices/Dav/Thing.php' => $code]), $named);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function codeMissingADocBlock(): iterable
    {
        yield 'a class' => [
            self::file("final class Thing\n{\n}\n", documented: false),
            'Thing has no DocBlock',
        ];

        yield 'a public method' => [
            self::file("final class Thing\n{\n    public function doIt(): void {}\n}\n"),
            'doIt() has no DocBlock',
        ];

        yield 'a method with no visibility, which is public' => [
            self::file("final class Thing\n{\n    function doIt(): void {}\n}\n"),
            'doIt() has no DocBlock',
        ];
    }

    /**
     * **A DocBlock holding only annotations is refused.**
     *
     * `@return list<string>` says what comes back and nothing about why the
     * method exists, which is what the requirement asks for.
     */
    public function testADocBlockWithoutProseIsRefused(): void
    {
        $code = self::file(
            "final class Thing\n{\n    /**\n     * @return list<string>\n     */\n"
            . "    public function doIt(): array { return []; }\n}\n",
        );

        self::assertRefused($this->ranOver(['src/davservices/Dav/Thing.php' => $code]), 'without prose');
    }

    /**
     * **A stranded DocBlock is refused, and that is the other direction.**
     *
     * Two DocBlocks above one method: PHP attaches the second, and the first
     * describes nothing. A check that walked backwards from the declaration
     * would find a DocBlock and be satisfied — which is exactly how this
     * fault survives review.
     */
    public function testAStrandedDocBlockIsRefused(): void
    {
        $code = self::file(
            "final class Thing\n{\n"
            . "    /**\n     * What this used to describe.\n     */\n"
            . "    /**\n     * What PHP attaches.\n     */\n"
            . "    public function doIt(): void {}\n}\n",
        );

        self::assertRefused($this->ranOver(['src/davservices/Dav/Thing.php' => $code]), 'describes nothing');
    }

    /**
     * **A stranded DocBlock in a test is refused too.**
     *
     * The second half of the gate asks every file the repository owns, not
     * only what ships — the insertion that strands a DocBlock happens most
     * often in a test, where an anchor on a signature rather than on the
     * DocBlock above it lands precisely there.
     */
    public function testAStrandedDocBlockOutsideTheShippedTreeIsRefused(): void
    {
        $code = self::file(
            "final class ThingTest\n{\n"
            . "    /**\n     * What this used to describe.\n     */\n"
            . "    /**\n     * What PHP attaches.\n     */\n"
            . "    public function testIt(): void {}\n}\n",
        );

        self::assertRefused($this->ranOver(['tests/unit/ThingTest.php' => $code]), 'describes nothing');
    }

    /**
     * **A documented class with a documented method is accepted.**
     */
    public function testADocumentedClassAndMethodAreAccepted(): void
    {
        $code = self::file(
            "final class Thing\n{\n    /**\n     * Why this exists.\n     */\n"
            . "    public function doIt(): void {}\n}\n",
        );

        self::assertAccepted($this->ranOver(['src/davservices/Dav/Thing.php' => $code]));
    }

    /**
     * **A private method needs none.**
     *
     * The requirement is about the public API, and a gate that asked after
     * every private helper would make the rule about volume rather than
     * about what a caller has to understand.
     */
    public function testAPrivateMethodNeedsNoDocBlock(): void
    {
        $code = self::file(
            "final class Thing\n{\n    private function helper(): void {}\n}\n",
        );

        self::assertAccepted($this->ranOver(['src/davservices/Dav/Thing.php' => $code]));
    }

    /**
     * **A constructor is documented by its class.**
     *
     * Named in the gate's own exemption list, so a case has to hold it: a
     * constructor's reason for existing is the class's reason, and repeating
     * it would say nothing twice.
     */
    public function testAConstructorNeedsNoDocBlockOfItsOwn(): void
    {
        $code = self::file(
            "final class Thing\n{\n    public function __construct(private readonly int \$a) {}\n}\n",
        );

        self::assertAccepted($this->ranOver(['src/davservices/Dav/Thing.php' => $code]));
    }

    /**
     * **A tree with nothing in it is accepted.**
     */
    public function testAnEmptyTreeIsAccepted(): void
    {
        self::assertAccepted($this->ranOver([]));
    }

    /**
     * One file, with a DocBlock on the class unless asked otherwise.
     */
    private static function file(string $body, bool $documented = true): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace DavServices\\Dav;\n\n"
            . ($documented ? "/**\n * Why this exists.\n */\n" : '')
            . $body;
    }
}
