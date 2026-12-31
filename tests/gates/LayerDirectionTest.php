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
 * Counter-tests for `bin/check-layers.php`.
 *
 * > R-ARC-01: Schichtung: (1) HTTP, (2) XML, (3) DAV-Kern, (4)
 * > Protokoll-Plugins, (5) Backend-Abstraktion, (6) Referenz-Backends.
 * > Zugriff ausschließlich auf tiefer liegende Schichten.
 *
 * The gate ranks twelve layers and refuses a `use` that points upwards. Each
 * case here builds a tree of two classes and asks the gate about it.
 */
final class LayerDirectionTest extends GateTestCase
{
    protected function gate(): string
    {
        return 'check-layers.php';
    }

    /**
     * **A lower layer that uses a higher one is refused.**
     *
     * `Xml` sits below `CalDav` in the gate's own list, so this `use` points
     * the wrong way.
     */
    public function testALowerLayerDependingOnAHigherOneIsRefused(): void
    {
        $answer = $this->ranOver([
            'src/davservices/Xml/Writer.php' => self::classFile('Xml', 'Writer', 'DavServices\CalDav\Limits'),
            'src/davservices/CalDav/Limits.php' => self::classFile('CalDav', 'Limits', null),
        ]);

        self::assertRefused($answer, 'Xml must not depend on CalDav');
    }

    /**
     * **And a higher layer using a lower one is not.**
     *
     * The other half of the same rule, and the half that makes the first one
     * mean anything: a gate that refused every cross-layer `use` would refuse
     * the whole library.
     */
    public function testAHigherLayerDependingOnALowerOneIsAccepted(): void
    {
        $answer = $this->ranOver([
            'src/davservices/CalDav/Limits.php' => self::classFile('CalDav', 'Limits', 'DavServices\Xml\Writer'),
            'src/davservices/Xml/Writer.php' => self::classFile('Xml', 'Writer', null),
        ]);

        self::assertAccepted($answer);
    }

    /**
     * **A `use` inside one layer is not a direction at all.**
     */
    public function testAUseWithinOneLayerIsAccepted(): void
    {
        $answer = $this->ranOver([
            'src/davservices/Xml/Writer.php' => self::classFile('Xml', 'Writer', 'DavServices\Xml\Reader'),
            'src/davservices/Xml/Reader.php' => self::classFile('Xml', 'Reader', null),
        ]);

        self::assertAccepted($answer);
    }

    /**
     * **A tree with nothing in it is accepted, and says so.**
     *
     * Worth a case because it is the answer a broken gate gives for every
     * tree: if the file walk ever stopped finding anything, this is the only
     * case that would still pass, and the ones above would start failing.
     * Keeping it here means the pair cannot both be green for the wrong
     * reason.
     */
    public function testATreeWithNoProductionFilesIsAccepted(): void
    {
        self::assertAccepted($this->ranOver([]));
    }

    /**
     * One class in one layer, optionally using one other.
     */
    private static function classFile(string $layer, string $name, ?string $uses): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace DavServices\\{$layer};\n\n"
            . ($uses === null ? '' : "use {$uses};\n\n")
            . "final class {$name}\n{\n}\n";
    }
}
