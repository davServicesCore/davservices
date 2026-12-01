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

/**
 * What a shard may say about a file's branches when the reports are merged.
 *
 * **Branch coverage is recorded per opcode, and the opcodes are not the same in
 * every process.** PHP compiles a function differently depending on what is
 * already in memory: a `match` whose arms name constants of other classes comes
 * out one opcode longer where those classes have not been loaded yet, and that
 * shifts every branch id after it. A merge that simply unions the reports
 * therefore unions *numberings* rather than branches — and the ids of a process
 * that ran no test of that file arrive with nothing able to hit them.
 *
 * Measured on 14.10.2026, `Dav\Collation\Collations::named()` came out in three
 * layouts across nine shards:
 *
 *     shard 4  ids 0,4,6,8,11,14,15,19,23,27,33   none hit
 *     shard 5  ids 0,4,6,9,12,15,16,20,24,28,34   all hit
 *     shard 6  ids 0,4,6,8,10,12,13,17,21,25,31   all hit
 *     shard 9  ids 0,4,6,9,12,15,16,20,24,28,34   none hit
 *
 * Shards 4 and 9 hold no test of that class. They **load** it, because a
 * `CARDDAV:text-match` resolves its collation through it, and that is enough
 * for the process to record a numbering of its own. Six of shard 4's ids exist
 * in no other layout, so the merged report counted six branches no test could
 * ever reach, and a floor of 100 % stopped being meetable — because of tests
 * added elsewhere in the suite.
 *
 * ## The rule
 *
 * **A shard that measured nothing in a file has nothing to say about that
 * file's branches.** Its layout is left out, unless no shard measured the file
 * at all — then it is the only thing there is to say, and a class no test
 * touches must keep counting against the floor.
 *
 * It cannot hide a gap. A branch no test reaches is unhit in the layout of the
 * shard that *did* run the tests, and that layout stays. What goes is a second
 * numbering of the same source, which measures the compiler rather than the
 * suite.
 *
 * Where two shards both measured a file, both layouts stay. Each has tested
 * part of it, which of the two numberings is the real one is not a question
 * this can answer, and keeping both is the strict reading.
 *
 * ## And one thing a collector gets wrong
 *
 * A function whose body was run was entered at the top, whatever the report
 * says — see {@see withTheEntryOfEveryFunctionThatRan()} for the measurement
 * and why repairing it cannot hide a gap.
 *
 * ## Why the types here say so little
 *
 * The records come from `php-code-coverage`, whose `lineCoverage()` and
 * `functionCoverage()` are declared as plain arrays. Claiming a shape they do
 * not promise would be this file asserting something nobody checked, so it
 * takes what it is given and looks before it reads.
 *
 * Line coverage is keyed by source line, which is the same in every process,
 * and it is what says whether a shard measured a file at all. A function
 * record is only ever moved from one place to another, never read into.
 *
 * @license Apache-2.0
 */
final class ShardedCoverage
{
    /**
     * What every report of a merge may say, with each rule below applied in
     * the one order that works.
     *
     * **There are two merges, and the rules belong to both.** A shard runs
     * each of its test files in a process of its own — bin/lib/TestShards.php
     * says why — so a shard report is itself a fold of a dozen numberings, and
     * the shard reports are then folded together. Spelled out in each script
     * that merges, a rule could be applied at one level and skipped at the
     * other, and that is exactly how the numbering of a process which merely
     * *loaded* a class would reach the report after all.
     *
     * **The order is not a matter of taste.**
     * {@see self::layoutsWorthKeeping()} goes first, because it reads line
     * coverage to find which reports measured a file at all and nothing below
     * touches lines. Then each report's own split records are folded together
     * and the entry of every function that ran is marked, because
     * {@see self::recordsWorthKeeping()} asks whether a record ran and half a
     * record can hide it. {@see self::oneNumberingPerFunction()} lines up what
     * is left, and recordsWorthKeeping has the last word on the numberings it
     * could not line up.
     *
     * @param list<array{lines: array<array-key, mixed>, functions: array<array-key, mixed>}> $reports In
     *                                                                                                 the order they will be merged
     *
     * @return list<array<array-key, mixed>> What each may say, in that same order
     */
    public static function whatEachReportMaySay(array $reports): array
    {
        $folded = [];

        foreach (self::layoutsWorthKeeping($reports) as $layout) {
            foreach ($layout as $file => $functions) {
                $layout[$file] = is_array($functions)
                    ? self::withTheEntryOfEveryFunctionThatRan(self::oneRecordPerFunction($functions))
                    : $functions;
            }

            $folded[] = $layout;
        }

        return self::recordsWorthKeeping(self::oneNumberingPerFunction($folded));
    }

    /**
     * The function records each shard should contribute to the merge.
     *
     * @param list<array{lines: array<array-key, mixed>, functions: array<array-key, mixed>}> $shards In
     *                                                                                                the order they will be merged
     *
     * @return list<array<array-key, mixed>> What to keep, in that same order
     */
    public static function layoutsWorthKeeping(array $shards): array
    {
        $measuredHere = [];
        $measuredAnywhere = [];

        foreach ($shards as $at => $shard) {
            $measured = self::filesItMeasured($shard['lines']);
            $measuredHere[$at] = $measured;
            $measuredAnywhere = [...$measuredAnywhere, ...$measured];
        }

        $kept = [];

        foreach ($shards as $at => $shard) {
            $keep = [];

            foreach ($shard['functions'] as $file => $functions) {
                // **What was written down is read, not merely asked after.**
                // `isset()` answers the same for a `true` as for a `false`, so
                // what {@see self::filesItMeasured()} answered would go unread.
                if (($measuredHere[$at][$file] ?? false) || !($measuredAnywhere[$file] ?? false)) {
                    $keep[$file] = $functions;
                }
            }

            $kept[] = $keep;
        }

        return $kept;
    }

    /**
     * The same rule one level down: each function's branches are left to the
     * shards that ran it.
     *
     * **Two shards can both have measured a file and still disagree about a
     * function only one of them ran.** Measured on 08.11.2026 on
     * `Plugin\Scheduling::guardTheCollections()`, once a second test file of
     * that plugin had landed in a shard of its own:
     *
     *     shard 7  ids 0,13,14,20,25,26  all hit
     *     shard 8  ids 0,16,17,23,28,29  none hit
     *
     * The source is one `foreach` over two constants of another class, and
     * shard 8 — which runs the delivery and never a `DELETE` — compiled it
     * three opcodes longer. Unioned, the function came out with eleven
     * branches of which five no test could ever reach.
     *
     * {@see layoutsWorthKeeping()} cannot answer that: both shards *measured*
     * the file, so both layouts are worth keeping, and that is the right answer
     * about a file. About a **function**, the shard that ran none of it is in
     * exactly the position of a shard that merely loaded the class: it recorded
     * a numbering nothing of its own could hit.
     *
     * **It cannot hide a gap**, for the reason the file-level rule cannot: a
     * branch no test reaches is unhit in the layout of the shard that did run
     * the function, and that layout stays. And a function no shard ran keeps
     * every layout it has, so code no test touches goes on counting against
     * the floor.
     *
     * Where two shards both ran it, both stay — which of the two numberings is
     * the real one is not a question this can answer either.
     *
     * Applied after {@see oneRecordPerFunction()}, whose folding is what makes
     * a listener's record say that its shard ran it.
     *
     * @param list<array<array-key, mixed>> $layouts One file-to-functions map
     *                                               per shard, in the order
     *                                               they will be merged
     *
     * @return list<array<array-key, mixed>> What to keep, in that same order
     */
    public static function recordsWorthKeeping(array $layouts): array
    {
        $ranAnywhere = [];

        foreach ($layouts as $layout) {
            foreach ($layout as $file => $functions) {
                if (!is_array($functions)) {
                    continue;
                }

                foreach ($functions as $name => $record) {
                    if (self::ranHere($record)) {
                        $ranAnywhere[$file . "\0" . $name] = true;
                    }
                }
            }
        }

        $kept = [];

        foreach ($layouts as $layout) {
            $mine = [];

            foreach ($layout as $file => $functions) {
                if (!is_array($functions)) {
                    $mine[$file] = $functions;

                    continue;
                }

                $records = [];

                foreach ($functions as $name => $record) {
                    // **What was written down is read, not merely asked
                    // after**, for the reason
                    // {@see self::layoutsWorthKeeping()} reads it: `isset()`
                    // answers the same whatever is there.
                    if (self::ranHere($record) || !($ranAnywhere[$file . "\0" . $name] ?? false)) {
                        $records[$name] = $record;
                    }
                }

                $mine[$file] = $records;
            }

            $kept[] = $mine;
        }

        return $kept;
    }

    /**
     * The same layouts, with each function numbered one way.
     *
     * **Two shards that both ran one function report two numberings of it.**
     * Measured on 08.11.2026 on `Plugin\Scheduling::guardTheCollections()`, in
     * the two shards that each run a test file of that plugin:
     *
     *     shard 7   ids 0,13,14,20,25,26
     *     shard 13  ids 0,14,15,21,26,27
     *
     * The line spans are identical and in the same order — it is the same
     * source compiled twice, and only the opcode offsets the ids are differ.
     * Unioned by id that came out as eleven branches of which one was unhit:
     * the `throw` that only the shard running the `DELETE` cases takes.
     *
     * {@see layoutsWorthKeeping()} and {@see recordsWorthKeeping()} cannot
     * answer that one, because both shards really did run the function and
     * both have something to say about it. **What lines them up is the
     * shape**: a sequence of line spans is the fingerprint of a compiled
     * function, so where two records agree on it they are the same branches in
     * the same order, and the hits of the second fold into the first by
     * position.
     *
     * **It can only add hits, never take one away**, so a branch no test
     * reaches stays unhit and goes on counting against the floor. And where
     * the spans disagree the records are left alone: then they are not two
     * numberings of one shape, and folding them would be folding two different
     * things together.
     *
     * @param list<array<array-key, mixed>> $layouts One file-to-functions map
     *                                               per shard, in the order
     *                                               they will be merged
     *
     * @return list<array<array-key, mixed>> What to keep, in that same order
     */
    public static function oneNumberingPerFunction(array $layouts): array
    {
        $home = [];

        foreach ($layouts as $at => $layout) {
            foreach ($layout as $file => $functions) {
                if (!is_array($functions)) {
                    continue;
                }

                foreach ($functions as $name => $record) {
                    $shaped = self::shapedRecord($record);
                    $key = $file . "\0" . $name;

                    if ($shaped !== null && !isset($home[$key])) {
                        $home[$key] = [$at, $shaped[0], $shaped[1]];
                    }
                }
            }
        }

        $kept = $layouts;

        foreach ($layouts as $at => $layout) {
            foreach ($layout as $file => $functions) {
                if (!is_array($functions)) {
                    continue;
                }

                $mine = $functions;

                foreach ($functions as $name => $record) {
                    $key = $file . "\0" . $name;

                    // **What is folded into travels with the shape**, read in
                    // the pass above and handed on from there. The alternative
                    // is looking that record up again and asking whether it is
                    // one — a guard no caller can trip, and an unreachable
                    // guard is a line no case can ever reach.
                    [$where, $shape, $into] = $home[$key] ?? [null, null, []];
                    $theirs = $where === null ? null : ($kept[$where][$file] ?? null);

                    if (!is_array($theirs) || $where === $at) {
                        continue;
                    }

                    $arrived = self::shapedRecord($record);

                    if ($arrived === null) {
                        continue;
                    }

                    if ($arrived[0] !== $shape) {
                        continue;
                    }

                    $folded = self::withTheHitsByPosition($into, $arrived[1]);
                    $theirs[$name] = $folded;
                    $kept[$where][$file] = $theirs;

                    // **And every arrival folds into what the one before it
                    // left.** Twenty shards can hold more than two numberings
                    // of one function — measured on 14.10.2026, three of them
                    // across nine shards — and folding each into the record as
                    // it first arrived would keep the last of them only.
                    $home[$key] = [$where, $shape, $folded];

                    unset($mine[$name]);
                }

                $kept[$at][$file] = $mine;
            }
        }

        return $kept;
    }

    /**
     * The line spans of this record's branches, in order, together with the
     * record they were read from. Null where it is no record of branches.
     *
     * **The lines and not the opcodes**, because the opcodes are the thing
     * that differs between two processes. Two records that agree on this are
     * the same compiled function, numbered twice.
     *
     * **The record comes back with the spans**, for the reason
     * {@see self::signedBranches()} hands its branches back: reading them is
     * what proves there is a record here at all, so the caller is handed
     * something it need not doubt — and {@see self::withTheHitsByPosition()}
     * is spared a guard no caller could trip.
     *
     * **And the two halves of that proof are asked apart.** Joined by `||`
     * they could not be told from an `&&`: a thing that is no array carries no
     * `['branches']` either, so which of the two failed would never show.
     *
     * @return array{list<string>, array<array-key, mixed>}|null
     */
    private static function shapedRecord(mixed $record): ?array
    {
        if (!is_array($record)) {
            return null;
        }

        $branches = $record['branches'] ?? null;

        if (!is_array($branches)) {
            return null;
        }

        $spans = [];

        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return null;
            }

            $spans[] = self::numberIn($branch, 'line_start') . '-' . self::numberIn($branch, 'line_end');
        }

        return [$spans, $record];
    }

    /**
     * The first record with every branch hit either of them saw, matched by
     * position rather than by id.
     *
     * The paths travel with the record that is kept, and their hits are folded
     * the same way: one path per position, the two records being one compiled
     * function.
     *
     * **Both arguments are records, and the caller says so.**
     * {@see self::oneNumberingPerFunction()} asks whether each of them is one
     * before it folds, which is the same question it already asked about the
     * shape — so there is no guard here that no caller can trip, and no line
     * that no case can reach.
     *
     * @param array<array-key, mixed> $kept The record already in hand
     * @param array<array-key, mixed> $arrived The one that is the same function
     *
     * @return array<array-key, mixed>
     */
    private static function withTheHitsByPosition(array $kept, array $arrived): array
    {
        foreach (['branches', 'paths'] as $part) {
            $kept[$part] = self::foldedByPosition($kept[$part] ?? null, $arrived[$part] ?? null);
        }

        return $kept;
    }

    /**
     * Two lists of records, folded one position at a time.
     *
     * **Three reasons to fold nothing, asked one at a time.** A part the
     * record kept has not got, a part the arriving one has not got, and two
     * lists of different lengths are three different answers — and written as
     * one condition, `count()` would be asked of whatever the first two let
     * through.
     */
    private static function foldedByPosition(mixed $kept, mixed $arrived): mixed
    {
        if (!is_array($kept)) {
            return $kept;
        }

        if (!is_array($arrived)) {
            return $kept;
        }

        if (count($kept) !== count($arrived)) {
            return $kept;
        }

        $theirs = array_values($arrived);
        $at = 0;

        foreach ($kept as $id => $mine) {
            $other = $theirs[$at] ?? null;
            ++$at;

            if (!is_array($mine) || !is_array($other)) {
                continue;
            }

            $hit = $other['hit'] ?? null;

            if (!is_array($hit) || $hit === []) {
                continue;
            }

            $mine['hit'] = [...(is_array($mine['hit'] ?? null) ? $mine['hit'] : []), ...$hit];
            $kept[$id] = $mine;
        }

        return $kept;
    }

    /**
     * Whether this record says the shard it came from ran the function.
     *
     * One branch hit anywhere is enough, and the entry branch is not asked for
     * on its own: a collector that denies the entry of a function whose body
     * ran is the thing {@see withTheEntryOfEveryFunctionThatRan()} exists for.
     *
     * **Being no record and carrying no list of branches are asked apart**,
     * for the reason {@see self::shapedRecord()} asks them apart: joined by
     * `||` the pair could not be told from an `&&`.
     */
    private static function ranHere(mixed $record): bool
    {
        if (!is_array($record)) {
            return false;
        }

        $branches = $record['branches'] ?? null;

        if (!is_array($branches)) {
            return false;
        }

        foreach ($branches as $branch) {
            if (is_array($branch) && is_array($branch['hit'] ?? null) && $branch['hit'] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * One record per function, for the records of one file.
     *
     * **A method reached two ways is recorded twice, and the second record
     * carries no class name.** Measured on 15.10.2026 on
     * `Plugin\CalDav::refuseNesting`, which an event reaches through
     * `$this->refuseNesting(...)` and a test reaches as a method:
     *
     *     DavServices\Plugin\CalDav->refuseNesting   0* 11* 13  21  23
     *     refuseNesting                              0* 11  13* 21* 23*
     *
     * The branch ids are **the same** — it is the same compiled function — and
     * only the hits differ. Unioned, the function is fully covered, which is
     * the truth about the source. Left as two records, a floor of 100 % would
     * demand that every case of every listener be written twice: once through
     * the event it is wired to and once as a direct call. That measures the
     * mechanism rather than the tests.
     *
     * **Two records are the same function only where their branch ids *and*
     * the lines each one spans agree.** Ids alone would not do: two trivial
     * methods in one file can both compile to a single branch at id 0, and
     * folding those together would union the hits of two different functions —
     * hiding a gap instead of measuring one.
     *
     * The qualified name is the one kept, because it is the one a reader can
     * find; where neither is qualified the first stands.
     *
     * @param array<array-key, mixed> $functions The function records of one
     *                                           file
     *
     * @return array<array-key, mixed> The same records, folded
     */
    public static function oneRecordPerFunction(array $functions): array
    {
        $folded = [];
        $seen = [];
        $running = [];
        $skeleton = [];

        foreach ($functions as $name => $record) {
            $signed = self::signedBranches($record);

            if ($signed === null || !is_array($record)) {
                $folded[$name] = $record;

                continue;
            }

            [$signature, $branches] = $signed;
            $already = $seen[$signature] ?? null;

            if ($already === null) {
                $seen[$signature] = $name;
                $running[$signature] = $branches;
                $skeleton[$signature] = $record;
                $folded[$name] = $record;

                continue;
            }

            // **What is carried on is what was read, not what is looked up
            // again.** The branches folded so far and the record the other
            // keys come from are both kept beside the signature, so this hands
            // the fold two lists it has already been through rather than two
            // maybes it would have to doubt.
            $kept = self::qualified($name) && !self::qualified($already) ? $name : $already;
            $running[$signature] = self::withTheHitsOfBoth($running[$signature] ?? $branches, $branches);
            $whole = $kept === $name ? $record : ($skeleton[$signature] ?? $record);
            $whole['branches'] = $running[$signature];
            $skeleton[$signature] = $whole;
            $folded[$kept] = $whole;

            if ($kept !== $already) {
                unset($folded[$already]);
                $seen[$signature] = $kept;
            }
        }

        return $folded;
    }

    /**
     * The same records, with the entry of every function that ran marked as
     * entered.
     *
     * **Control enters a function at its first opcode**, which is the branch
     * at id 0, so a record whose later branches were hit and whose entry was
     * not is describing something that cannot happen. A generator is no
     * exception: creating one runs the prologue, and resuming one continues
     * inside the body.
     *
     * Measured on 20.10.2026 on `VObject\Recur\ObjectSet::instances()`, in the
     * shard that ran its tests:
     *
     *     branch 0  ops 0-6    lines 183-187  hit: []          out_hit: [0, 0]
     *     branch 7  ops 7-12   lines 193-195  hit: [1 test]    out_hit: [0]
     *     branch 13 ops 13-21  lines 198-201  hit: [13 tests]  out_hit: [1]
     *
     * Branch 7 is the body of the `if` that branch 0 evaluates, and there is
     * no way into it but through branch 0. The same test file reported the
     * entry hit when it ran alone and unhit with two unrelated test files
     * beside it in the process, so what the entry says depends on the company
     * it keeps — a property of the collector rather than of the suite.
     *
     * **It cannot hide a gap.** An entry branch is unreachable only where the
     * function is never called, and then no branch of it is hit, so nothing is
     * claimed and an untested function keeps counting against the floor.
     *
     * The tests named are the ones that ran the function, because they are the
     * ones that entered it: a hit by nobody would say a branch was reached and
     * leave no way to ask which case reached it.
     *
     * **Being no record and carrying no list of branches are asked apart**,
     * for the reason {@see self::shapedRecord()} asks them apart: joined by
     * `||` the pair could not be told from an `&&`.
     *
     * @param array<array-key, mixed> $functions The function records of one
     *                                           file
     *
     * @return array<array-key, mixed> The same records, repaired
     */
    public static function withTheEntryOfEveryFunctionThatRan(array $functions): array
    {
        foreach ($functions as $name => $record) {
            if (!is_array($record)) {
                continue;
            }

            $branches = $record['branches'] ?? null;

            if (!is_array($branches)) {
                continue;
            }

            $entry = $branches[0] ?? null;

            if (!is_array($entry) || ($entry['hit'] ?? null) !== []) {
                continue;
            }

            $ran = self::theTestsThatRanIt($branches);

            if ($ran === []) {
                continue;
            }

            $entry['hit'] = $ran;
            $branches[0] = $entry;
            $record['branches'] = $branches;
            $functions[$name] = $record;
        }

        return $functions;
    }

    /**
     * Every test that entered any branch of this function, each once, in the
     * order they turn up.
     *
     * @param array<array-key, mixed> $branches
     *
     * @return list<string>
     */
    private static function theTestsThatRanIt(array $branches): array
    {
        $tests = [];

        foreach ($branches as $branch) {
            if (!is_array($branch) || !is_array($branch['hit'] ?? null)) {
                continue;
            }

            foreach ($branch['hit'] as $test) {
                if (is_string($test) && !in_array($test, $tests, true)) {
                    $tests[] = $test;
                }
            }
        }

        return $tests;
    }

    /**
     * What tells one compiled function from another, together with the
     * branches it was read from. Null where this is no function record.
     *
     * The signature is the branch ids and the lines each one spans. **The
     * branches come back with it** because reading them is what proves they
     * are records at all: handing them on spares the caller a second look and
     * {@see self::withTheHitsOfBoth()} a guard that no caller could trip.
     *
     * @return array{string, array<array-key, array<array-key, mixed>>}|null
     */
    private static function signedBranches(mixed $record): ?array
    {
        if (!is_array($record) || !is_array($record['branches'] ?? null)) {
            return null;
        }

        $spans = [];
        $branches = [];

        foreach ($record['branches'] as $id => $branch) {
            if (!is_array($branch)) {
                return null;
            }

            $branches[$id] = $branch;
            $spans[] = sprintf(
                '%s:%s-%s',
                is_int($id) ? $id : 'x',
                self::numberIn($branch, 'line_start'),
                self::numberIn($branch, 'line_end'),
            );
        }

        return [implode(' ', $spans), $branches];
    }

    /**
     * @param array<array-key, mixed> $branch
     */
    private static function numberIn(array $branch, string $key): string
    {
        $value = $branch[$key] ?? null;

        return is_int($value) ? (string) $value : 'x';
    }

    /**
     * Whether a name says which class the function belongs to.
     */
    private static function qualified(string|int $name): bool
    {
        return is_string($name) && (str_contains($name, '->') || str_contains($name, '::'));
    }

    /**
     * The branches of both, each hit by whoever hit it in either.
     *
     * **Branches rather than whole records**, because that is what the two
     * have in common: which record's other keys survive is the caller's
     * choice, and asking it here needed a flag that said the same thing twice.
     * Both lists come from {@see self::signedBranches()}, so every branch in
     * them is a record and nothing here has to ask again.
     *
     * **And the branches walked are the kept ones.** The signature those two
     * records share is the branch ids and the lines each one spans, so neither
     * list holds an id the other has not got — which leaves nothing here to
     * ask about a branch that is not there, and a guard no caller can trip is
     * a line no case can reach. What the other side says nothing about at a
     * position it does hold is a hit by nobody, and that is answered below.
     *
     * @param array<array-key, array<array-key, mixed>> $kept
     * @param array<array-key, array<array-key, mixed>> $arrived
     *
     * @return array<array-key, array<array-key, mixed>>
     */
    private static function withTheHitsOfBoth(array $kept, array $arrived): array
    {
        foreach ($kept as $id => $mine) {
            $hit = $arrived[$id]['hit'] ?? [];

            // Hits that are no list and no hits at all: nothing to fold in,
            // and one question for both.
            if (!is_array($hit) || $hit === []) {
                continue;
            }

            $mine['hit'] = [...(is_array($mine['hit'] ?? null) ? $mine['hit'] : []), ...$hit];
            $kept[$id] = $mine;
        }

        return $kept;
    }

    /**
     * The files this shard ran any line of.
     *
     * One line is enough: the question is whether the shard ran that code at
     * all, not how much of it. A line that was never run arrives as an empty
     * list of tests, and one that is no statement arrives as null.
     *
     * @param array<array-key, mixed> $lines
     *
     * @return array<array-key, true>
     */
    private static function filesItMeasured(array $lines): array
    {
        $measured = [];

        foreach ($lines as $file => $byLine) {
            if (!is_array($byLine)) {
                continue;
            }

            if (self::anyLineRan($byLine)) {
                $measured[$file] = true;
            }
        }

        return $measured;
    }

    /**
     * Whether any line of one file was run here.
     *
     * **A question of its own, so that the first answer is the answer.** Asked
     * inside the loop above, the hit was written down and the rest of the
     * file's lines left with a `break` — which says exactly what walking them
     * and writing the same thing down again says, so nothing could hold that
     * saving to its word. Here the first hit *is* the answer.
     *
     * @param array<array-key, mixed> $byLine
     */
    private static function anyLineRan(array $byLine): bool
    {
        foreach ($byLine as $tests) {
            if (is_array($tests) && $tests !== []) {
                return true;
            }
        }

        return false;
    }
}
