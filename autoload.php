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
 * davServices — Composer-free PSR-4 autoloader.
 *
 * The library has no runtime dependencies, so it must be usable without Composer. Include this file and you are done:
 *
 *     require __DIR__ . '/vendor/davservices/autoload.php';
 *
 * If you do use Composer, ignore this file — the generated autoloader already maps DavServices\ to src/davservices/.
 *
 * ## Two trees, and why the suite is in the second
 *
 * The library is `DavServices\` in `src/davservices/`. The reusable contract test suite is `DavServices\Contract\` in
 * `contract/`, and it is mapped here rather than only in composer.json because R-PROD-12 makes it the seam between
 * davServices and davCore: a backend implementor proves conformance against it, and an implementor who installed this
 * library without Composer would otherwise have the suite on disk and no way to load it.
 *
 * Its classes extend PHPUnit's TestCase, so loading one needs PHPUnit on the include path. That is no contradiction of
 * the no-runtime-dependencies promise — nothing in `src/` refers to them, and a deployment never loads a contract. Only
 * somebody running the suite does, and they are running tests.
 *
 * The longer prefix is matched first, because `DavServices\Contract\` is a subtree of `DavServices\` and the general
 * rule would otherwise send every contract to a file under src/davservices/Contract/ that does not exist.
 *
 * @license Apache-2.0
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $trees = [
        'DavServices\\Contract\\' => __DIR__ . '/contract/',
        'DavServices\\'           => __DIR__ . '/src/davservices/',
    ];

    foreach ($trees as $prefix => $directory) {
        $length = strlen($prefix);

        if (strncmp($class, $prefix, $length) !== 0) {
            continue;
        }

        $relative = substr($class, $length);
        $file = $directory . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';

        if (is_file($file)) {
            require $file;
        }

        return;
    }
});
