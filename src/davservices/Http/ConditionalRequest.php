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

namespace DavServices\Http;

use DateTimeInterface;

/**
 * The conditions a request carries, evaluated in the order RFC 9110 §13.2.2
 * lays down:
 *
 * 1. `If-Match` — does not hold: `412`
 * 2. otherwise `If-Unmodified-Since` — does not hold: `412`
 * 3. `If-None-Match` — holds: `304` for `GET` and `HEAD`, `412` for the rest
 * 4. otherwise, and only for `GET` and `HEAD`, `If-Modified-Since` — `304`
 * 5. `If-Range`, where a `Range` was attached — does not hold: the range is
 *    ignored and the whole representation goes out
 *
 * The order is normative, and the "otherwise" in steps 2 and 4 is the part
 * that gets lost: a request carrying both an entity tag and a date is decided
 * by the tag alone. A server that consulted the date as well would refuse
 * updates that are perfectly in order, because a modification time has a
 * resolution of one second and an entity tag has none.
 *
 * The first four are weighed together in {@see evaluate()}, because each of
 * them can refuse the request and only the first that speaks decides. The
 * fifth is asked on its own in {@see rangeStillApplies()}, because it refuses
 * nothing: it decides how much of the resource is sent, not whether it is.
 */
final class ConditionalRequest
{
    /** The methods that may be answered with `304` (RFC 9110 §13.1.3). */
    private const READ_METHODS = ['GET', 'HEAD'];

    /**
     * The four fields of §13.1 that can refuse a request, each in its own step
     * below. `If-Range` is deliberately not among them — see
     * {@see rangeStillApplies()} for what it is instead.
     */
    private const FIELDS = ['If-Match', 'If-Unmodified-Since', 'If-None-Match', 'If-Modified-Since'];

    public function __construct(private readonly Request $request)
    {
    }

    /**
     * Whether the request carries any of the four fields at all.
     *
     * **RFC 4918 §12.1 is why this is asked before anything is weighed**: "if
     * the client did not include a conditional header in the request, then the
     * server MUST NOT use this status code." A request that attached no
     * condition is not one a `412` may be answered to, and a server that
     * worked out a verdict for it would be deciding something nobody asked.
     * It also keeps an unconditional request from costing the backend an
     * entity tag it was never asked for.
     */
    public function isConditional(): bool
    {
        foreach (self::FIELDS as $field) {
            if ($this->request->headers()->has($field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the conditions come to for the resource as it stands.
     *
     * @param string|null $etag Its current entity tag, if it has one
     * @param DateTimeInterface|null $modified When it last changed, if that is known
     * @param bool $exists Whether anything is bound to the path
     *                     at all — which is the whole of what
     *                     the wildcard `*` asks about
     */
    public function evaluate(?string $etag, ?DateTimeInterface $modified = null, bool $exists = true): Precondition
    {
        $current = self::tagOf($etag);

        $failed = $this->entityTagFails($current, $exists) ?? $this->modificationDateFails($modified);

        if ($failed === true) {
            return Precondition::Failed;
        }

        return $this->alreadyHeld($current, $exists) ?? $this->unchangedSince($modified);
    }

    /**
     * Step 5: whether a `Range` this request attached still stands.
     *
     * §13.2.2: "When the method is GET and both Range and If-Range are
     * present, evaluate the If-Range precondition: * if true and the Range is
     * applicable to the selected representation, respond 206 (Partial
     * Content) * otherwise, ignore the Range header field and respond 200
     * (OK)". §13.1.5 says the same as a duty: "A recipient of an If-Range
     * header field MUST ignore the Range header field if the If-Range
     * condition evaluates to false. Otherwise, the recipient SHOULD process
     * the Range header field as requested."
     *
     * **Why it is asked apart from the four above.** This field yields no
     * `412` at all — it "instructs the recipient to ignore the Range header
     * field if the validator doesn't match, resulting in transfer of the new
     * selected representation instead of a 412 (Precondition Failed)
     * response." So it is no part of {@see isConditional()}, and the request
     * that carries nothing else is answered as an unconditional one: "A server
     * MUST ignore an If-Range header field received in a request that does not
     * contain a Range header field."
     *
     * **A tag is compared strongly**, which is this step's own first rule:
     * "If the entity-tag validator provided exactly matches the ETag field
     * value for the selected representation using the strong comparison
     * function (Section 8.8.3.2), the condition is true." A weak tag therefore
     * never holds, which is the server side of "A client MUST NOT generate an
     * If-Range header field containing an entity tag that is marked as weak."
     *
     * **A date never holds here**, and that is the one decision of this step.
     * §13.1.5 again: "If the HTTP-date validator provided is not a strong
     * validator in the sense defined by Section 8.8.2.2, the condition is
     * false." §8.8.2.2 leaves an origin server a single way to deduce
     * strength, and it is one a library over a backend cannot take: "That
     * origin server reliably knows that the associated representation did not
     * change twice during the second covered by the presented validator". Two
     * changes inside one second leave one timestamp, and the partial copy the
     * client holds may be the first of them.
     *
     * That is also why the three characters §13.1.5 offers go unexamined — "A
     * valid entity-tag can be distinguished from a valid HTTP-date by
     * examining the first three characters for a DQUOTE." The distinction is a
     * means, and both branches it leads to end in the same place: a date is
     * false for want of strength, and a date is no entity tag either, so the
     * one question {@see ETag::parse()} answers settles both.
     *
     * @param string|null $etag The current entity tag of the selected
     *                          representation, if it has one
     */
    public function rangeStillApplies(?string $etag): bool
    {
        $given = $this->header('If-Range');

        if ($given === null) {
            return true;
        }

        // The field names one validator and never a list — its grammar is
        // `entity-tag / HTTP-date` — and one that cannot be read names none.
        $named = ETag::parse($given);

        return $named !== null && self::anyMatches([$named], self::tagOf($etag), strongly: true);
    }

    /**
     * Step 1: `If-Match`, compared strongly. Null where the field is absent
     * and step 2 is to be consulted instead.
     */
    private function entityTagFails(?ETag $current, bool $exists): ?bool
    {
        $given = $this->header('If-Match');

        if ($given === null) {
            return null;
        }

        if ($given === '*') {
            return !$exists;
        }

        return !self::anyMatches(ETag::parseList($given), $current, strongly: true);
    }

    /**
     * Step 2: `If-Unmodified-Since`, reached only when `If-Match` was absent.
     */
    private function modificationDateFails(?DateTimeInterface $modified): bool
    {
        $given = self::timestampOf($this->header('If-Unmodified-Since'));

        if ($given === null || $modified === null) {
            return false;
        }

        return $modified->getTimestamp() > $given;
    }

    /**
     * Step 3: `If-None-Match`, compared weakly. A match means the client
     * already holds this version — `304` where it was only reading, `412`
     * where it was about to change something.
     */
    private function alreadyHeld(?ETag $current, bool $exists): ?Precondition
    {
        $given = $this->header('If-None-Match');

        if ($given === null) {
            return null;
        }

        $matches = $given === '*'
            ? $exists
            : self::anyMatches(ETag::parseList($given), $current, strongly: false);

        if (!$matches) {
            return Precondition::Met;
        }

        return $this->isRead() ? Precondition::NotModified : Precondition::Failed;
    }

    /**
     * Step 4: `If-Modified-Since`, reached only when `If-None-Match` was
     * absent, and only for a method that could be answered with `304`.
     */
    private function unchangedSince(?DateTimeInterface $modified): Precondition
    {
        $given = self::timestampOf($this->header('If-Modified-Since'));

        if ($given === null || $modified === null || !$this->isRead()) {
            return Precondition::Met;
        }

        return $modified->getTimestamp() <= $given ? Precondition::NotModified : Precondition::Met;
    }

    /**
     * The tag of what is there, where the backend named one that can be read.
     */
    private static function tagOf(?string $etag): ?ETag
    {
        return $etag === null ? null : ETag::parse($etag);
    }

    /**
     * @param list<ETag> $given
     */
    private static function anyMatches(array $given, ?ETag $current, bool $strongly): bool
    {
        if ($current === null) {
            return false;
        }

        foreach ($given as $tag) {
            if ($strongly ? $tag->matchesStrongly($current) : $tag->matchesWeakly($current)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A date in any of the three formats of RFC 9110 §5.6.7, or null where the
     * field is absent or cannot be read — §13.1.3 says such a field is to be
     * ignored rather than refused.
     */
    private static function timestampOf(?string $date): ?int
    {
        if ($date === null) {
            return null;
        }

        $timestamp = strtotime($date);

        return $timestamp === false ? null : $timestamp;
    }

    private function header(string $name): ?string
    {
        return $this->request->headers()->first($name);
    }

    private function isRead(): bool
    {
        return in_array($this->request->method(), self::READ_METHODS, true);
    }
}
