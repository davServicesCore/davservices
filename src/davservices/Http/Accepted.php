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

/**
 * What a request said it would take, and how willingly (RFC 2616 §14.1).
 *
 * A media range is a type and a subtype, for either of which §14.1's grammar
 * lets an asterisk stand in, followed by the range's own parameters; after
 * those comes what the memo calls the accept-params:
 *
 * > accept-params  = ";" "q" "=" qvalue *( accept-extension )
 *
 * **RFC 2616 rather than RFC 9110**, because RFC 6352 §5.1.1 names that section
 * for the header it tells clients to use: "clients can use standard HTTP
 * content negotiation behavior (the Accept request header defined in Section
 * 14.1 of [RFC2616])". The two memos say the same thing about this field; where
 * the older one is cited, the older one is quoted.
 *
 * **The whole of the rule is the precedence rule**: "If more than one media
 * range applies to a given type, the most specific reference has precedence",
 * and "The media type quality factor associated with a given type is determined
 * by finding the media range with the highest precedence which matches that
 * type." So this class does not sort by quality at all — it is asked about one
 * media type at a time and answers with that type's quality.
 *
 * 📌 **A quoted-pair inside a parameter value is not read specially.** RFC 2616
 * §2.2 lets a `quoted-string` carry `\"`, and nothing that quotes a parameter
 * here would need it: the parameters these memos define are versions and
 * charsets. A value that holds a backslash keeps it, rather than this class
 * inventing an escape the caller never asked for.
 */
final class Accepted
{
    /** §14.1: "The default value is q=1." */
    private const DEFAULT_QUALITY = 1.0;

    /**
     * @param list<array{string, string, array<string, string>, float}> $ranges Each
     *                                                                          range's
     *                                                                          type,
     *                                                                          subtype,
     *                                                                          parameters
     *                                                                          and
     *                                                                          quality
     */
    private function __construct(private readonly array $ranges)
    {
    }

    /**
     * The field as it arrived, or null where the request carried none.
     *
     * **No ranges means everything is acceptable**, which covers both the
     * missing field — "If no Accept header field is present, then it is assumed
     * that the client accepts all media types" — and a field that named
     * nothing this class could read. §14.1's `#(media-range …)` admits an empty
     * list, and a client that listed nothing has ruled nothing out.
     */
    public static function of(?string $header): self
    {
        if ($header === null) {
            return new self([]);
        }

        $ranges = [];

        foreach (self::pieces($header, ',') as $element) {
            $range = self::rangeIn($element);

            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return new self($ranges);
    }

    /**
     * How willingly this media type would be taken, from 1 down to 0, where 0
     * is RFC 2616 §3.9's refusal: "If a parameter has a quality value of 0,
     * then content with this parameter is `not acceptable' for the client."
     *
     * @param array<string, string> $parameters The media type's own parameters,
     *                                          such as a vCard `version`
     */
    public function qualityOf(string $type, array $parameters = []): float
    {
        if ($this->ranges === []) {
            return self::DEFAULT_QUALITY;
        }

        [$wantedType, $wantedSubtype] = self::split($type);
        $precedence = -1;
        $quality = 0.0;

        foreach ($this->ranges as [$rangeType, $rangeSubtype, $rangeParameters, $rangeQuality]) {
            if (!self::applies($rangeType, $rangeSubtype, $rangeParameters, $wantedType, $wantedSubtype, $parameters)) {
                continue;
            }

            $howSpecific = self::precedenceOf($rangeType, $rangeSubtype, $rangeParameters);

            // The *first* of two equally specific ranges stands: §14.1 orders
            // them by precedence alone and says nothing of a tie, a client
            // naming one range twice having not said which it meant.
            if ($howSpecific > $precedence) {
                $precedence = $howSpecific;
                $quality = $rangeQuality;
            }
        }

        return $quality;
    }

    /**
     * One element of the list, or null where it is no media range.
     *
     * @return array{string, string, array<string, string>, float}|null
     */
    private static function rangeIn(string $element): ?array
    {
        $pieces = self::pieces($element, ';');
        $range = strtolower(trim(array_shift($pieces) ?? ''));

        if (!str_contains($range, '/')) {
            return null;
        }

        [$type, $subtype] = self::split($range);
        $parameters = [];
        $quality = self::DEFAULT_QUALITY;

        foreach ($pieces as $piece) {
            $parameter = self::parameterIn($piece);

            // 📌 **A piece that is no `attribute "=" value` is no parameter**
            // (§3.6's grammar) and is passed over rather than read as one with
            // an empty value: a stray token would otherwise narrow the range to
            // a media type carrying that very token, which is to say to
            // nothing. Being lenient here is the same choice as for a `q` that
            // is no `qvalue` — a refusal is a hard answer to a typo.
            if ($parameter === null) {
                continue;
            }

            [$name, $value] = $parameter;

            // §14.1: "The first "q" parameter (if any) separates the
            // media-range parameter(s) from the accept-params." So the `q` ends
            // the media type, and whatever follows it is an accept-extension
            // and no part of what was asked for.
            if ($name === 'q') {
                $quality = self::qualityIn($value);

                break;
            }

            $parameters[$name] = $value;
        }

        return [$type, $subtype, $parameters, $quality];
    }

    /**
     * A parameter's name, folded to lower case, and its value as it stands —
     * or null where this piece is no parameter at all.
     *
     * RFC 2616 §3.7 makes "the type, subtype, and parameter attribute names"
     * case-insensitive and leaves the value to the parameter's own semantics,
     * which is why only the name is folded here.
     *
     * @return array{string, string}|null
     */
    private static function parameterIn(string $piece): ?array
    {
        $at = strpos($piece, '=');

        if ($at === false) {
            return null;
        }

        return [
            strtolower(trim(substr($piece, 0, $at))),
            trim(trim(substr($piece, $at + 1)), '"'),
        ];
    }

    /**
     * The weight this `q` carries, or §14.1's default where it is no `qvalue`.
     *
     * §3.9 writes the grammar — `qvalue = ( "0" [ "." 0*3DIGIT ] ) | ( "1" [
     * "." 0*3("0") ] )` — and a value outside it says what the client meant by
     * nothing. Reading it as the default is the lenient half of that: a `406`
     * for a mistyped weight would answer a typo with a refusal.
     */
    private static function qualityIn(string $value): float
    {
        return preg_match('/^(?:0(?:\.\d{1,3})?|1(?:\.0{1,3})?)$/', $value) === 1
            ? (float) $value
            : self::DEFAULT_QUALITY;
    }

    /**
     * Whether a range is one of those that apply to this media type.
     *
     * A range's own parameters narrow it: `text/html;level=1` applies to that
     * and to nothing else, which is what makes it the most specific reference
     * in §14.1's table.
     *
     * @param array<string, string> $rangeParameters
     * @param array<string, string> $parameters
     */
    private static function applies(
        string $rangeType,
        string $rangeSubtype,
        array $rangeParameters,
        string $type,
        string $subtype,
        array $parameters,
    ): bool {
        if ($rangeType !== '*' && $rangeType !== strtolower($type)) {
            return false;
        }

        if ($rangeSubtype !== '*' && $rangeSubtype !== strtolower($subtype)) {
            return false;
        }

        foreach ($rangeParameters as $name => $value) {
            if (($parameters[$name] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * How specific a range is, in the order §14.1 lists: `text/html;level=1`
     * before `text/html`, before `text` and any subtype, before any type at all.
     *
     * **Presence of parameters, not how many**, because that is as far as the
     * memo's own example goes: it ranks a range with one parameter above the
     * same range without, and names no rule for two against three.
     *
     * @param array<string, string> $parameters
     */
    private static function precedenceOf(string $type, string $subtype, array $parameters): int
    {
        if ($type === '*') {
            return 0;
        }

        if ($subtype === '*') {
            return 1;
        }

        return $parameters === [] ? 2 : 3;
    }

    /**
     * A media type's two halves. Anything after a second `/` belongs to the
     * subtype, which is the reading `explode()` with a limit gives.
     *
     * @return array{string, string}
     */
    private static function split(string $type): array
    {
        $halves = explode('/', $type, 2);

        return [$halves[0], $halves[1] ?? ''];
    }

    /**
     * The field split on a separator that is not inside a quoted string.
     *
     * A `quoted-string` (RFC 2616 §2.2) may carry the separator itself, so a
     * plain `explode()` would cut `version="3,0"` in half.
     *
     * @return list<string>
     */
    private static function pieces(string $text, string $separator): array
    {
        $pieces = [];
        $piece = '';
        $quoted = false;

        foreach (str_split($text) as $character) {
            if ($character === '"') {
                $quoted = !$quoted;
            }

            if ($character === $separator && !$quoted) {
                $pieces[] = $piece;
                $piece = '';

                continue;
            }

            $piece .= $character;
        }

        $pieces[] = $piece;

        return $pieces;
    }
}
