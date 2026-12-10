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

namespace DavServices\Dav\Property;

use DavServices\Dav\PropPatchResult;
use DavServices\Xml\Element;

/**
 * The syntax a live property's value must have, for the names a client may set
 * (RFC 4918 §4.1, R-PROP-01).
 *
 * §4.1 sorts properties by name and puts the obligation on the server:
 *
 * > A live property has its syntax and semantics enforced by the server. Live
 * > properties include cases where a) the value of a property is protected and
 * > maintained by the server, and b) the value of the property is maintained by
 * > the client, but **the server performs syntax checking on submitted
 * > values**. All instances of a given live property **MUST** comply with the
 * > definition associated with that property name.
 *
 * Clause (b) is the arrangement this library has for the three names
 * {@see ProtectedProperties} leaves open, so the MUST is this class's to keep.
 * A name §15 never defined is a dead property, and of those the same section
 * says the opposite — "the server merely records the value of the property
 * verbatim" — so nothing here judges one.
 *
 * The status is §9.2.1's, which gives this case a line of its own: "409
 * (Conflict) - The client has provided a value whose semantics are not
 * appropriate for the property." §16 names no precondition element for it, so
 * none is given.
 *
 * **Two names are checked and the third is named instead.**
 * `DAV:getcontentlanguage` is left alone on purpose: §15.3 gives it the value
 * "language-tag (language-tag is defined in Section 3.10 of [RFC2616])",
 * RFC 2616 is obsolete, and its successor RFC 9110 §8.5.1 defines the
 * production as "<Language-Tag, see [RFC5646], Section 2.1>". Neither of those
 * two memos is in `docs/referenzen/rfc/`, and a grammar guessed at from memory
 * would be worse than an unchecked value.
 */
final class LivePropertyValues
{
    /**
     * `DAV:creationdate`, whose value §15.1 defines as "date-time (defined in
     * [RFC3339], see the ABNF in Section 5.6.)".
     */
    private const CREATION_DATE = '{DAV:}creationdate';

    /**
     * `DAV:displayname`, whose value §15.2 defines as "Any text."
     */
    private const DISPLAY_NAME = '{DAV:}displayname';

    /**
     * RFC 3339 §5.6's `date-time`, as its ABNF spells it — and with the ranges
     * its comments give, because the ABNF counts digits and not what they say:
     *
     * > date-time       = full-date "T" full-time
     * > full-date       = date-fullyear "-" date-month "-" date-mday
     * > full-time       = partial-time time-offset
     * > partial-time    = time-hour ":" time-minute ":" time-second
     * >                   [time-secfrac]
     * > time-secfrac    = "." 1*DIGIT
     * > time-offset     = "Z" / time-numoffset
     * > time-numoffset  = ("+" / "-") time-hour ":" time-minute
     *
     * `time-hour` carries "00-23", `time-minute` "00-59", and `time-second`
     * "00-58, 00-59, 00-60 based on leap second rules" — so sixty is a second
     * that exists and is not the client's mistake. Each of those is in the
     * pattern rather than in a comparison afterwards, so that the memo's range
     * and the code's are one thing.
     *
     * **Only the year, month and day are captured**, because only they need an
     * answer no pattern can give: `date-mday` carries "01-28, 01-29, 01-30,
     * 01-31 **based on month/year**", which is `checkdate()` — and which
     * settles the leap day with it. `checkdate()` judges the month too, so the
     * pattern counts its digits and leaves the rest to it.
     *
     * **The lower case is the memo's own, not a kindness.** §5.6: "the 'T' and
     * 'Z' characters in this syntax may alternatively be lower case 't' or 'z'
     * respectively", and a specification using the format "MAY further limit"
     * that — §15.1 does not, so both spellings comply here.
     */
    private const DATE_TIME = '~^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})[Tt](?:[01]\d|2[0-3]):[0-5]\d:(?:[0-5]\d|60)(?:\.\d+)?(?:[Zz]|[+-](?:[01]\d|2[0-3]):[0-5]\d)$~';

    /**
     * Settles every name whose submitted value its own definition does not
     * allow, and touches nothing else.
     *
     * **A removal is not a value.** §14.23's `DAV:remove` names a property
     * without giving it one, so there is nothing to check and a `409` about
     * semantics would answer a question nobody asked.
     *
     * One `409` is enough to take the request down: §9.2 wants all of the
     * instructions or none, and {@see PropPatchResult::byStatus()} turns every
     * other answer into the `424` that says so.
     *
     * **Asked about what is still open, not about every instruction.** No
     * answer turns on it today: the names checked here are free ones, and the
     * names {@see ProtectedProperties} settles before this have no definition
     * checked here, so the two lists do not meet and no case can tell the
     * difference. It is the order §9.2.1 asks for the day they do meet — a
     * client that may not write a property at all is told "403 (Forbidden):
     * The client has attempted to set a protected property", not that the
     * value it sent was inappropriate.
     */
    public static function refuseWhatDoesNotComplyIn(PropPatchResult $result): void
    {
        foreach ($result->open() as $name => $value) {
            if ($value !== null && !self::complies($name, $value)) {
                $result->set($name, 409);
            }
        }
    }

    /**
     * Whether this name's definition allows the value that came with it.
     *
     * A name with no definition of its own is a dead property, and §4.1 leaves
     * those to the client.
     */
    private static function complies(string $name, Element|string $value): bool
    {
        if ($name === self::CREATION_DATE) {
            return self::isADateTime(self::textOf($value)) && !self::carriesElements($value);
        }

        if ($name === self::DISPLAY_NAME) {
            return !self::carriesElements($value);
        }

        return true;
    }

    /**
     * Whether the text reads as RFC 3339 §5.6's `date-time`.
     *
     * **Every range §5.6 gives is in the pattern but one.** The memo writes
     * them as comments on its own productions — `date-month` "01-12",
     * `time-hour` "00-23", `time-minute` "00-59", `time-second` "00-58, 00-59,
     * 00-60 based on leap second rules" — and leaves exactly one open to the
     * rest of the value: "date-mday = 2DIGIT ; 01-28, 01-29, 01-30, 01-31
     * based on month/year". That one is `checkdate()`'s, which is what it is
     * for.
     */
    private static function isADateTime(string $value): bool
    {
        if (preg_match(self::DATE_TIME, $value, $found) !== 1) {
            return false;
        }

        return checkdate((int) $found['month'], (int) $found['day'], (int) $found['year']);
    }

    /**
     * Whether the value carries elements where its definition wants text.
     *
     * A value a test or another listener handed over as a plain string carries
     * none by construction.
     */
    private static function carriesElements(Element|string $value): bool
    {
        return $value instanceof Element && $value->children() !== [];
    }

    private static function textOf(Element|string $value): string
    {
        return $value instanceof Element ? $value->text() : $value;
    }
}
