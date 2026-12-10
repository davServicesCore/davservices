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
 * **All three names are checked, and the third took four memos to read.**
 * §15.3 gives `DAV:getcontentlanguage` the value "language-tag (language-tag
 * is defined in Section 3.10 of [RFC2616])" and says what the property holds:
 * "Contains the Content-Language header value (from Section 14.12 of
 * [RFC2616]) as it would be returned by a GET without accept headers." That
 * header's definition has moved twice — RFC 7231 says "Obsoletes: 2616",
 * RFC 9110 says "Obsoletes: 2818, 7230, 7231, ..." — and RFC 9110 §8.5.1
 * writes the production out: `language-tag = <Language-Tag, see [RFC5646],
 * Section 2.1>`.
 *
 * So the grammar followed here is RFC 5646 §2.1's, and the difference is not
 * academic: RFC 2616 §3.10 wrote `primary-tag = 1*8ALPHA` and `subtag =
 * 1*8ALPHA`, letters only, which refuses `es-419` — a tag RFC 9110 §8.5.1
 * prints as an example of the very header this property contains. The obsolete
 * grammar is also wider where it should not be, taking a single letter as a
 * whole tag where RFC 5646 allows that only for `x`.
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

    /** §15.3: "Contains the Content-Language header value". */
    private const CONTENT_LANGUAGE = '{DAV:}getcontentlanguage';

    /**
     * RFC 5646 §2.1's `Language-Tag`, as Figure 1 writes it — `langtag`
     * first, then `privateuse` on its own, then the `irregular`
     * grandfathered tags §2.1 calls "a fixed list that can never change".
     *
     * Each line is one production of that figure, in its order:
     * `language = 2*3ALPHA ["-" extlang] / 4ALPHA / 5*8ALPHA` with
     * `extlang = 3ALPHA *2("-" 3ALPHA)`, `script = 4ALPHA`,
     * `region = 2ALPHA / 3DIGIT`, `variant = 5*8alphanum / (DIGIT
     * 3alphanum)`, `extension = singleton 1*("-" (2*8alphanum))` whose
     * `singleton` is every alphanumeric but `x`, and
     * `privateuse = "x" 1*("-" (1*8alphanum))`.
     */
    private const LANGUAGE_TAG = '~^(?:'
        . '(?:[a-z]{2,3}(?:-[a-z]{3}){0,3}|[a-z]{4}|[a-z]{5,8})' // language, with extlang
        . '(?:-[a-z]{4})?'                                      // script
        . '(?:-(?:[a-z]{2}|\d{3}))?'                            // region
        . '(?:-(?:[a-z\d]{5,8}|\d[a-z\d]{3}))*'                 // variant
        . '(?:-[0-9a-wy-z](?:-[a-z\d]{2,8})+)*'                 // extension
        . '(?:-x(?:-[a-z\d]{1,8})+)?'                           // privateuse
        . '|x(?:-[a-z\d]{1,8})+'                                // privateuse alone
        . '|en-gb-oed|i-ami|i-bnn|i-default|i-enochian|i-hak'   // irregular
        . '|i-klingon|i-lux|i-mingo|i-navajo|i-pwn|i-tao|i-tay'
        . '|i-tsu|sgn-be-fr|sgn-be-nl|sgn-ch-de'
        . ')$~i';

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

        if ($name === self::CONTENT_LANGUAGE) {
            return self::isALanguageTag(self::textOf($value)) && !self::carriesElements($value);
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
     * Whether the text is well-formed under RFC 5646 §2.1.
     *
     * **Well-formed, and no further**, which §2.2.9 draws the line for: "A tag
     * is considered 'well-formed' if it conforms to the ABNF (Section 2.1).
     * Language tags may be well-formed in terms of syntax but not valid in
     * terms of content." Validity would need the IANA Language Subtag Registry,
     * and the same section says why a server must not reach for it: "Note that
     * a tag's validity depends on the date of the registry used to validate the
     * tag. A more recent copy of the registry might contain a subtag that an
     * older version does not." §4.1 asks for syntax checking; a server that
     * checked content would refuse tomorrow's tag today, and refuse it as
     * though the client had got the syntax wrong.
     *
     * **The `regular` grandfathered tags are deliberately absent** from the
     * pattern, because §2.1's own comment on that production says they need no
     * place of their own: "these tags match the 'langtag' production, but their
     * subtags are not extended language or variant subtags: their meaning is
     * defined by their registration". Meaning is not what is asked here.
     * Spelled out, those nine alternatives would be unreachable. The
     * `irregular` ones are spelled out, because §2.1 says the opposite of them:
     * they "do not match the 'langtag' production and would not otherwise be
     * considered 'well-formed'".
     *
     * **Case is nothing**, per §2.1.1: "At all times, language tags and their
     * subtags, including private use and extensions, are to be treated as case
     * insensitive: there exist conventions for the capitalization of some of
     * the subtags, but these MUST NOT be taken to carry meaning."
     *
     * **And the value is recorded as it came**, rather than canonicalised.
     * §4.5 puts that duty on whoever makes a tag — "language tags SHOULD
     * always be created or generated in canonical form" — and the form needs
     * what a syntax check must not depend on: it is reached "by applying each
     * of the following steps in order, using data from the IANA registry".
     * §15.3 asks for no canonical form either, and §4.1's clause (b) says the
     * client maintains the value.
     */
    private static function isALanguageTag(string $value): bool
    {
        return preg_match(self::LANGUAGE_TAG, $value) === 1;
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
