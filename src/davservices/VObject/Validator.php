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

namespace DavServices\VObject;

use DateTimeImmutable;
use DateTimeZone;
use DavServices\VObject\Recur\ExpandedSet;
use DavServices\VObject\Recur\Rule;
use DavServices\VObject\Recur\TooManyIterations;
use DavServices\VObject\Recur\Zone;
use DavServices\VObject\TimeZone\Zones;
use DavServices\VObject\Value\Date;
use DavServices\VObject\Value\DateTime;
use DavServices\VObject\Value\Duration;
use DavServices\VObject\Value\Integer;
use DavServices\VObject\Value\Period;
use DavServices\VObject\Value\Real;

/**
 * Says what is wrong with an object, and where (R-VOBJ-04).
 *
 *     foreach ((new Validator())->check($calendar) as $finding) {
 *         printf("%s %s: %s\n", $finding->severity()->value, $finding->where(), $finding->message());
 *     }
 *
 * **This is where the debts of the reading chunks come due.** Reading an
 * object and judging it are two different jobs, and P4-01, P4-02b, P4-03 and
 * P4-04 each said so where they left a rule alone: a reader that refused what
 * it could still read would take the evidence away from whoever has to repair
 * the file.
 *
 * **Which rules apply is decided by the outermost name.** The reader could not
 * tell an iCalendar file from a vCard one — RFC 5545 §3.4 names `VCALENDAR`
 * and RFC 6350 §6.1.1 names `VCARD`, and a reader serving both cannot hold
 * both rules at once. A validator sees the whole object, so here it can.
 *
 * **Everything wrong is reported, not the first thing.** Somebody repairing a
 * file wants the list; a validator that stopped at the first fault would have
 * them come back once per fault.
 *
 * ## What is not checked here, and why
 *
 * `BEGIN-param = 0" "` (RFC 6350 §6.1.1) cannot be checked from an object at
 * all: the reader turns `BEGIN` and `END` into structure, so whatever
 * parameters they carried are no longer there to look at. That rule belongs
 * to the reader, and {@see Reader::plainDelimiter()} has held it since
 * 29.12.2026 — in strict mode by refusing the object, in lenient by dropping
 * the parameter and saying so.
 *
 * **A component's name is read whatever its spelling.** An object written
 * `BEGIN:vevent` — which the reader accepts, matching its `END` with
 * `strcasecmp` — is an event here too, and is asked everything RFC 5545
 * §3.6.1 asks of one. The prose answers the question three times and not with
 * the same answer: §3.1 has "All names of properties, property parameters,
 * enumerated property values and property parameter values are
 * case-insensitive", §2 the same a comma apart, while §3.5 has "Property
 * names, parameter names, and enumerated parameter values are
 * case-insensitive" and leaves the property values out. **§1 says which of them settles it**, and it is neither: the
 * grammar "is required for the implementation of parsers and to serve as the
 * definitive reference when ambiguities or questions arise in interpreting
 * the descriptive prose definition of the memo". {@see self::nameOf()} reads
 * it there.
 *
 * 📌 **A name is read in any case and written back in none.** A finding's
 * path carries the spelling the file used, because it says where in that file
 * to look — so the same fault in `BEGIN:vevent` and in `BEGIN:VEVENT` is
 * reported in the same words at two paths, each quoting its own file.
 */
final class Validator
{
    private const CALENDAR = 'VCALENDAR';

    private const CARD = 'VCARD';

    private const ALARM = 'VALARM';

    private const FREE_BUSY = 'VFREEBUSY';

    /**
     * RFC 5545 §3.1: `name = iana-token / x-name` and `param-name =
     * iana-token / x-name`, and both of those are built from
     * `1*(ALPHA / DIGIT / "-")` — so the whole of that character set, and
     * nothing outside it, is a name.
     */
    private const NAME = '/^[A-Za-z0-9-]+$/';

    /**
     * RFC 5545 §3.6, component by component, as its grammar comments give
     * them. Three of the four kinds of rule are worth a finding and the
     * fourth is silence. **Each comment is a pair of ABNF lines rather than a
     * sentence**, and they are quoted here as the memo writes them:
     *
     * - `required` — "; The following are REQUIRED," and "; but MUST NOT
     *   occur more than once."
     * - `once` — "; The following are OPTIONAL," and "; but MUST NOT occur
     *   more than once."
     * - `preferablyOnce` — "; The following is OPTIONAL," and "; but SHOULD
     *   NOT occur more than once."
     *
     * **A property on none of these lists may appear as often as it likes**,
     * because every one of §3.6's lists ends in `x-prop / iana-prop`, so any
     * name at all matches the component's grammar. Where a property may
     * stand is written in the property's own Conformance clause rather than
     * here — §3.8.2.2 says `DTEND` belongs to a `VEVENT` or a `VFREEBUSY` —
     * and reading all forty of those is a chunk of its own.
     *
     * **The lists differ from component to component**, which is why each
     * has its own: `CONTACT` may appear as often as it likes in a `VEVENT`
     * and once in a `VFREEBUSY`, and `DESCRIPTION` the other way about
     * between a `VEVENT` and a `VJOURNAL`.
     *
     * **`VCALENDAR` is not here**, although `calprops` is a table of the same
     * shape: its `VERSION` is a repair when missing rather than an error, and
     * this table knows only errors. {@see self::calendarRules()} holds that
     * one, and the two entries of `calprops` that belong here — `calscale /
     * method`, under "; The following are OPTIONAL," and "; but MUST NOT
     * occur more than once." — are checked there beside it.
     *
     * **`VALARM` is here with what every alarm holds**, and no more: §3.6.6
     * gives the component three grammars rather than one, and which of them
     * applies is decided by the **value** of its `ACTION` rather than by the
     * component's name. What that value adds is in {@see self::ALARMS}.
     *
     * @var array<string, array{required: list<string>, once: list<string>, preferablyOnce: list<string>}>
     */
    private const COMPONENTS = [
        'VEVENT' => [
            'required' => ['DTSTAMP', 'UID'],
            'once' => [
                'CLASS', 'CREATED', 'DESCRIPTION', 'DTEND', 'DTSTART', 'DURATION', 'GEO',
                'LAST-MODIFIED', 'LOCATION', 'ORGANIZER', 'PRIORITY', 'RECURRENCE-ID',
                'SEQUENCE', 'STATUS', 'SUMMARY', 'TRANSP', 'URL',
            ],
            'preferablyOnce' => ['RRULE'],
        ],
        'VTODO' => [
            'required' => ['DTSTAMP', 'UID'],
            'once' => [
                'CLASS', 'COMPLETED', 'CREATED', 'DESCRIPTION', 'DTSTART', 'DUE', 'DURATION',
                'GEO', 'LAST-MODIFIED', 'LOCATION', 'ORGANIZER', 'PERCENT-COMPLETE',
                'PRIORITY', 'RECURRENCE-ID', 'SEQUENCE', 'STATUS', 'SUMMARY', 'URL',
            ],
            'preferablyOnce' => ['RRULE'],
        ],
        'VJOURNAL' => [
            'required' => ['DTSTAMP', 'UID'],
            'once' => [
                'CLASS', 'CREATED', 'DTSTART', 'LAST-MODIFIED', 'ORGANIZER',
                'RECURRENCE-ID', 'SEQUENCE', 'STATUS', 'SUMMARY', 'URL',
            ],
            'preferablyOnce' => ['RRULE'],
        ],
        'VFREEBUSY' => [
            'required' => ['DTSTAMP', 'UID'],
            'once' => ['CONTACT', 'DTEND', 'DTSTART', 'ORGANIZER', 'URL'],
            'preferablyOnce' => [],
        ],
        'VTIMEZONE' => [
            'required' => ['TZID'],
            'once' => ['LAST-MODIFIED', 'TZURL'],
            'preferablyOnce' => [],
        ],
        'STANDARD' => [
            'required' => ['DTSTART', 'TZOFFSETTO', 'TZOFFSETFROM'],
            'once' => [],
            'preferablyOnce' => ['RRULE'],
        ],
        'DAYLIGHT' => [
            'required' => ['DTSTART', 'TZOFFSETTO', 'TZOFFSETFROM'],
            'once' => [],
            'preferablyOnce' => ['RRULE'],
        ],
        'VALARM' => [
            'required' => ['ACTION', 'TRIGGER'],
            'once' => ['DURATION', 'REPEAT'],
            'preferablyOnce' => [],
        ],
    ];

    /**
     * What the value of an alarm's `ACTION` asks for beyond those two, from
     * §3.6.6's Description.
     *
     * **The three grammars cannot be told apart, so the prose decides.**
     * `alarmc = "BEGIN" ":" "VALARM" CRLF (audioprop / dispprop / emailprop)`,
     * and all three of those end in `x-prop / iana-prop`, so every property
     * this memo defines matches every one of them: a `DISPLAY` alarm with no
     * `DESCRIPTION` satisfies `audioprop` as written. What an alarm must hold
     * is in the Description instead, which keys it to the action — "When the
     * action is "DISPLAY", the alarm MUST also include a "DESCRIPTION"
     * property", and "When the action is "EMAIL", the alarm MUST include a
     * "DESCRIPTION" property, …, a "SUMMARY" property, …, and one or more
     * "ATTENDEE" properties", and "When the action is "AUDIO", the alarm can
     * also include one and only one "ATTACH" property".
     *
     * **An `ATTENDEE` is not here** although an email alarm must have one,
     * because this table counts properties that may appear at most once and
     * `emailprop` has that one under "REQUIRED, and MAY occur more than
     * once". {@see self::anEmailAlarmWithNobodyToMailIt()} asks for it.
     *
     * @var array<string, array{required: list<string>, once: list<string>, preferablyOnce: list<string>}>
     */
    private const ALARMS = [
        'AUDIO' => ['required' => [], 'once' => ['ATTACH'], 'preferablyOnce' => []],
        'DISPLAY' => ['required' => ['DESCRIPTION'], 'once' => [], 'preferablyOnce' => []],
        'EMAIL' => ['required' => ['DESCRIPTION', 'SUMMARY'], 'once' => [], 'preferablyOnce' => []],
    ];

    /**
     * What is asked of an alarm whose action this memo does not define, and
     * of every component that is no alarm at all: nothing beyond §3.6.6's
     * own two.
     *
     * §3.8.6.1 admits such an action — `actionvalue = "AUDIO" / "DISPLAY" /
     * "EMAIL" / iana-token / x-name` — and none of the three sentences in
     * {@see self::ALARMS} speaks about it, so none of them is asked of it.
     *
     * 📌 **The stricter reading is rejected**, that an alarm must match one
     * of the three grammars whole and an `X-SMS` alarm must therefore hold
     * what `audioprop` holds. It would tell an extension this memo admits
     * that it may carry only one `ATTACH`, on the strength of a grammar whose
     * other properties the same alarm is free to leave out.
     *
     * @var array{required: list<string>, once: list<string>, preferablyOnce: list<string>}
     */
    private const UNRECOGNISED = ['required' => [], 'once' => [], 'preferablyOnce' => []];

    /**
     * §3.6.6: "The "VALARM" calendar component MUST only appear within either
     * a "VEVENT" or "VTODO" calendar component."
     *
     * @var list<string>
     */
    private const HOLDS_AN_ALARM = ['VEVENT', 'VTODO'];

    /**
     * What a property's own section says its value MUST be, wherever that
     * property stands, and in that section's own words.
     *
     * **Two wordings and one form.** §3.8.2.1 and §3.8.7.1 ask for "a date
     * with UTC time", §3.8.7.2 and §3.8.7.3 for "the UTC time format", and
     * both name the same one of §3.3.5's three: "FORM #2: DATE WITH UTC TIME",
     * the value with a `Z` on the end. So the message quotes the section it
     * comes from rather than levelling the two.
     *
     * @var array<string, string>
     */
    private const IN_UTC = [
        'COMPLETED' => 'A COMPLETED is specified as a date with UTC time (RFC 5545 §3.8.2.1).',
        'CREATED' => 'A CREATED is specified as a date with UTC time (RFC 5545 §3.8.7.1).',
        'DTSTAMP' => 'A DTSTAMP is specified in the UTC time format (RFC 5545 §3.8.7.2).',
        'LAST-MODIFIED' => 'A LAST-MODIFIED is specified in the UTC time format (RFC 5545 §3.8.7.3).',
    ];

    /**
     * The same, said of a property within a free/busy component alone.
     *
     * §3.8.2.2 and §3.8.2.4 say it where they describe what these two mean
     * "Within the 'VFREEBUSY' calendar component" and nowhere else: within an
     * event the very same properties are a wall clock, which is what a `TZID`
     * and a floating value are for, and §3.8.2.4 says so in the sentence
     * before — "Within the 'VEVENT' calendar component, this property defines
     * the start date and time for the event."
     *
     * @var array<string, string>
     */
    private const IN_UTC_IN_FREE_BUSY = [
        'DTEND' => 'A DTEND in a VFREEBUSY is specified in the UTC time format (RFC 5545 §3.8.2.2).',
        'DTSTART' => 'A DTSTART in a VFREEBUSY is specified in UTC time (RFC 5545 §3.8.2.4).',
    ];

    /**
     * §3.3.8: "The valid range for 'integer' is -2147483648 to 2147483647."
     *
     * **Which is a range this library reads nowhere else.** `Value\Integer`
     * leaves it alone on purpose, because RFC 6350 §4.5 gives the very same
     * grammar sixty-four bits and no class can hold both: which of them
     * applies depends on which kind of file is in front of it, and that is
     * known here.
     */
    private const LEAST = -2147483648;

    /** The other end of the same sentence. */
    private const MOST = 2147483647;

    /**
     * The range a property's own section states for its value, and what to
     * say about a value outside it.
     *
     * **Two of the four sections state one and two state none.** §3.8.1.8 and
     * §3.8.1.9 name their own ends; §3.8.6.2 and §3.8.7.4 name the value type
     * and nothing more, which leaves them the range the value type carries,
     * and so the finding for those two cites §3.3.8, where that range stands.
     *
     * 📌 **Zero is a percentage.** §3.8.1.8 writes "a positive integer between
     * 0 and 100" and then "A value of '0' indicates the to-do has not yet been
     * started": the section contradicts itself, and its own later sentence is
     * what decides.
     *
     * @var array<string, array{int, int, string}>
     */
    private const IN_RANGE = [
        'PERCENT-COMPLETE' => [
            0,
            100,
            'A PERCENT-COMPLETE is an integer between 0 and 100 (RFC 5545 §3.8.1.8).',
        ],
        'PRIORITY' => [
            0,
            9,
            'A PRIORITY is an integer in the range 0 to 9 (RFC 5545 §3.8.1.9).',
        ],
        'REPEAT' => [
            self::LEAST,
            self::MOST,
            'A REPEAT is an integer in the range -2147483648 to 2147483647 (RFC 5545 §3.3.8).',
        ],
        'SEQUENCE' => [
            self::LEAST,
            self::MOST,
            'A SEQUENCE is an integer in the range -2147483648 to 2147483647 (RFC 5545 §3.3.8).',
        ],
    ];

    /**
     * §3.2.19, written again in §3.3.5: "The 'TZID' property parameter MUST NOT
     * be applied to DATE properties and DATE-TIME or TIME properties whose time
     * values are specified in UTC."
     */
    private const NO_ZONE_BELONGS_HERE = 'A TZID is applied to no DATE value and to no value in UTC (RFC 5545 §3.2.19).';

    /**
     * The properties whose own section gives their value as a date or as a date
     * and time, which is as far as that prohibition reaches.
     *
     * **It reaches further than the five the parameter is asked *of*.** §3.2.19
     * requires a `TZID` on "the 'DTSTART', 'DTEND', 'DUE', 'EXDATE', and
     * 'RDATE' properties" where the value is neither UTC nor floating, and then
     * forbids it on any "DATE properties and DATE-TIME or TIME properties whose
     * time values are specified in UTC" — so §3.8.7.2's stamp, §3.8.7.1's
     * creation, §3.8.7.3's last change and §3.8.2.1's completion are asked as
     * well, each of them a value this memo puts in UTC itself, and so is an
     * absolute `TRIGGER` (§3.8.6.3).
     *
     * 📌 **A `FREEBUSY` is outside this sentence.** §3.8.2.6 does put its
     * periods in UTC, but its value type is `PERIOD` and the sentence names a
     * date, a date and time or a time. A zone beside one breaks `fbparam`,
     * which admits `fbtypeparam` and `other-param` and nothing else, and that
     * is §3.8.2.6's grammar rather than this prohibition.
     *
     * 📌 **The "TIME properties" half reaches nothing here**, because no
     * property of this memo gives its value as a `TIME`: the value type is
     * defined (§3.3.12) and used by none of the sections of §3.8.
     *
     * @var list<string>
     */
    private const CARRIES_A_MOMENT = [
        'COMPLETED',
        'CREATED',
        'DTEND',
        'DTSTAMP',
        'DTSTART',
        'DUE',
        'EXDATE',
        'LAST-MODIFIED',
        'RDATE',
        'RECURRENCE-ID',
        'TRIGGER',
    ];

    /** §3.7.1: `calvalue = "GREGORIAN"`, and that is the whole of it. */
    private const GREGORIAN = 'GREGORIAN';

    /** §3.8.2.2: "The default value type is DATE-TIME." */
    private const DATE_TIME = 'DATE-TIME';

    /** §3.8.2.2: "The value type can be set to a DATE value type." */
    private const DATE = 'DATE';

    /** §3.8.5.2: `rdtval = date-time / date / period`, the third of them. */
    private const PERIOD = 'PERIOD';

    /** §3.8.6.3: "The default value type is DURATION." */
    private const DURATION = 'DURATION';

    /**
     * The properties whose value is one out of a closed list, the section that
     * gives the list, what the finding says, and the list itself — by the kind
     * of component, because §3.8.1.11 gives three lists and says whose each
     * is: ";Status values for a 'VEVENT'", ";Status values for 'VTODO'." and
     * ";Status values for 'VJOURNAL'.".
     *
     * **A kind with no list of its own is not asked**, and that is not a gap:
     * where a section names the components its property may stand in, a
     * property outside them is §3.6's question, and {@see self::COMPONENTS}
     * answers it. One finding, not two.
     *
     * 📌 **Case is no defect here.** §2 and §3.1 write the same sentence
     * twice: "All names of properties, property parameters, enumerated
     * property values, and property parameter values are case-insensitive."
     * These two are enumerated property values, so the comparison is made in
     * one case.
     *
     * @var array<string, array{string, string, array<string, list<string>>}>
     */
    private const OUT_OF_ITS_OWN_LIST = [
        'STATUS' => [
            '3.8.1.11',
            'A STATUS value is one this kind of component names',
            [
                'VEVENT' => ['TENTATIVE', 'CONFIRMED', 'CANCELLED'],
                'VTODO' => ['NEEDS-ACTION', 'COMPLETED', 'IN-PROCESS', 'CANCELLED'],
                'VJOURNAL' => ['DRAFT', 'FINAL', 'CANCELLED'],
            ],
        ],
        'TRANSP' => [
            '3.8.2.7',
            'A TRANSP value is OPAQUE or TRANSPARENT',
            ['VEVENT' => ['OPAQUE', 'TRANSPARENT']],
        ],
    ];

    /**
     * The properties that may be written in more than one value type, the
     * section that says so, and the types it gives.
     *
     * **Each of these six sections writes the same line under its grammar**,
     * because each of them lets the property choose: ";Value MUST match value
     * type". Five of them give `date-time / date` and §3.8.5.2 gives a period
     * as well.
     *
     * **Where a section gives one type only there is nothing to *match*, and
     * that is not nothing to ask**: §3.8.7.2's `dtstamp` is `date-time` and
     * nothing else, and its form is {@see self::IN_UTC}'s question. Four
     * sections fix one type that is no moment at all, and since 29.12.2026
     * each is held to the form or the closed list it names: a position
     * (§3.8.1.6), a length (§3.8.2.5), a transparency (§3.8.2.7) and a status
     * (§3.8.1.11). **A trigger is a fifth question and not this one**: §3.8.6.3
     * gives two types and names which by the parameter rather than by this
     * line — see {@see self::aTriggerThatIsNoDuration()}.
     *
     * @var array<string, array{string, list<string>}>
     */
    private const MATCHES_ITS_TYPE = [
        'DTEND' => ['3.8.2.2', [self::DATE_TIME, self::DATE]],
        'DTSTART' => ['3.8.2.4', [self::DATE_TIME, self::DATE]],
        'DUE' => ['3.8.2.3', [self::DATE_TIME, self::DATE]],
        'EXDATE' => ['3.8.5.1', [self::DATE_TIME, self::DATE]],
        'RDATE' => ['3.8.5.2', [self::DATE_TIME, self::DATE, self::PERIOD]],
        'RECURRENCE-ID' => ['3.8.4.4', [self::DATE_TIME, self::DATE]],
    ];

    /**
     * The two properties whose value is a `RECUR` (§3.3.10).
     *
     * §3.8.5.3 gives `RRULE` that type, and `EXRULE` had it until §A.3
     * withdrew the property — R-RRULE-02 reads one where it is found, so its
     * value is a value this library acts on and §3.3.10 governs.
     *
     * @var list<string>
     */
    private const IN_THE_RECUR_GRAMMAR = ['RRULE', 'EXRULE'];

    /**
     * §3.3.6: `dur-day = 1*DIGIT "D"` and `dur-week = 1*DIGIT "W"`, the two
     * productions §3.8.2.5 names by name, behind the sign `dur-value` allows
     * in front of any of them.
     */
    private const IN_WHOLE_DAYS = '/^[+-]?P[0-9]+[DW]$/';

    /**
     * The property that says when a component ends, and the section that says
     * it MUST end after it began.
     *
     * §3.8.2.2 says it twice, once of an event — "its value MUST be later in
     * time than the value of the 'DTSTART' property" — and once more where it
     * describes the same property "Within the 'VFREEBUSY' calendar
     * component": "The value MUST be later in time than the value of the
     * 'DTSTART' property." §3.8.2.3 says it of a `DUE`.
     *
     * @var array<string, array{string, string}>
     */
    private const ENDS_AFTER_ITS_START = [
        'VEVENT' => ['DTEND', '3.8.2.2'],
        'VFREEBUSY' => ['DTEND', '3.8.2.2'],
        'VTODO' => ['DUE', '3.8.2.3'],
    ];

    /**
     * The same two properties where their section asks them to be written the
     * way the start is: "The value type of this property MUST be the same as
     * the 'DTSTART' property" and "this property MUST be specified as a date
     * with local time if and only if the 'DTSTART' property is also specified
     * as a date with local time."
     *
     * **A free/busy component is not here**, although its `DTEND` is in the
     * table above: §3.8.2.2 writes those two sentences where it describes the
     * property "Within the 'VEVENT' calendar component", and the paragraph
     * about a free/busy component says the one about the order instead. There
     * both bounds MUST be UTC anyway ({@see self::IN_UTC_IN_FREE_BUSY}), so
     * saying more would be this library legislating rather than reading.
     *
     * @var array<string, array{string, string}>
     */
    private const ENDS_AS_ITS_START_DOES = [
        'VEVENT' => ['DTEND', '3.8.2.2'],
        'VTODO' => ['DUE', '3.8.2.3'],
    ];

    /**
     * **What a card must hold is not the same from version to version**, and
     * this server keeps two of them — see
     * {@see \DavServices\CardDav\AddressData::KEPT}.
     *
     * RFC 2426 §4 writes 3.0's grammar with the body open and the duty in a
     * comment —
     *
     * > vcard        = [group "."] "BEGIN" ":" "VCARD" 1*CRLF
     * >                1*(contentline)
     * >      ;A vCard object MUST include the VERSION, FN and N types.
     * >                [group "."] "END" ":" "VCARD" 1*CRLF
     *
     * — and §1 says the same in its registration: "The vCard object MUST
     * contain the FN, N and VERSION types." RFC 6350 §3.3 writes 4.0's with the
     * version nailed to the front and **no `N`**:
     *
     * > vcard = "BEGIN:VCARD" CRLF
     * >         "VERSION:4.0" CRLF
     * >         1*contentline
     * >         "END:VCARD" CRLF
     * >   ; A vCard object MUST include the VERSION and FN properties.
     * >   ; VERSION MUST come immediately after BEGIN:VCARD.
     *
     * So 3.0 asks for an `N` that 4.0 dropped, and 4.0 asks for a placement
     * that 3.0 never had. A card held to the other one's list is refused for
     * breaking a rule its own memo does not make.
     *
     * **`versionIsPinned` is everything RFC 6350 §6.7.9 pins about a
     * `VERSION`** — one instance of it, immediately after `BEGIN:VCARD` —
     * because that section says both in one breath and RFC 2426 says neither:
     * its §4 comment line reads ";A vCard object MUST include the VERSION, FN
     * and N types.", and "include" is a floor rather than a count.
     *
     * 📌 **A version not named here is asked neither**, which is the same
     * silence {@see self::UNRECOGNISED} gives a component this memo never
     * defined: a card cannot be held to a memo this library has not read. `FN`
     * is asked of every card all the same, because both memos read in here
     * make it mandatory and nothing in here can know what a third one would
     * say — and so is the one rule neither of them leaves room to doubt, that
     * a card's body is content lines.
     *
     * **`countedBy` is RFC 6350 §3.3's cardinality table**, and it is 4.0's
     * alone for the same reason: RFC 2426 writes no such notation anywhere,
     * and its one statement about how many is the `include` above.
     *
     * **`kindGovernsMember` is RFC 6350 §6.6.5's one sentence**, and 4.0's
     * alone again: RFC 2426 defines neither `MEMBER` nor `KIND`, so it has
     * nothing to hold the one against the other. **`mapsPidSources` is
     * §6.7.7's and `placesPid` is §5.5's**, and 4.0's both for the same
     * reason — RFC 2426 has neither `CLIENTPIDMAP` nor `PID`.
     *
     * **`profileIsVcard` is RFC 2426 §2.1.3's one sentence**, and it is the
     * only entry here that is **3.0's** alone: "If the PROFILE type is
     * present, then its value MUST be "VCARD"." RFC 6350 defines no `PROFILE`
     * at all. A.1 says what became of the property — "[RFC2425] and [RFC2426]
     * have been merged" — and what came out of that merge names its
     * properties in §6 and takes new ones from the registry, A.1 again: "New
     * vCard elements can be registered from IANA".
     *
     * 📌 **A.2 does not say so**, and that is the reading this rejects. Its
     * list of what 4.0 dropped — "The NAME, MAILER, LABEL, and CLASS
     * properties are no more" — leaves `PROFILE` out, which read alone would
     * carry §2.1.3's duty into 4.0. The merge in A.1 is what answers for it: a
     * property that neither §6 nor the registry defines is an extension on a
     * 4.0 card, and RFC 6350 hands this library no sentence to judge an
     * extension's value by.
     *
     * @var array<string, array{required: list<string>, versionIsPinned: bool, countedBy: array<string, string>, kindGovernsMember: bool, mapsPidSources: bool, placesPid: bool, profileIsVcard: bool}>
     */
    private const CARDS = [
        '3.0' => [
            'required' => ['N'],
            'versionIsPinned' => false,
            'countedBy' => [],
            'kindGovernsMember' => false,
            'mapsPidSources' => false,
            'placesPid' => false,
            'profileIsVcard' => true,
        ],
        '4.0' => [
            'required' => [],
            'versionIsPinned' => true,
            'countedBy' => self::ONCE_AT_MOST,
            'kindGovernsMember' => true,
            'mapsPidSources' => true,
            'placesPid' => true,
            'profileIsVcard' => false,
        ],
    ];

    /**
     * The four kinds of card RFC 6350 §6.1.4 defines.
     *
     * **Matched whatever their spelling.** §6.1.4 writes them as ABNF
     * literals — `KIND-value = "individual" / "group" / "org" / "location"
     * / iana-token / x-name` — and §3.3 says what notation that is: "The
     * following ABNF uses the notation of [RFC5234]". RFC 5234 §2.3 then
     * says what a literal means: "ABNF strings are case insensitive and the
     * character set for these strings is US-ASCII."
     *
     * 📌 **A value that is not one of these is not an error.** The same
     * production allows an `iana-token` or an `x-name`, §10.3.4 exists to
     * register new ones, and §6.1.4 says what to do with one it has not
     * read: "the implementation SHOULD act in a neutral way". No value of
     * `KIND` decides anything else here — a card is stored as the octets it
     * arrived in — so the one thing that hangs on these four is
     * {@see self::memberOnlyInAGroup()}.
     *
     * @var list<string>
     */
    private const KINDS = ['individual', 'group', 'org', 'location'];

    /**
     * Every property RFC 6350 gives cardinality `*1`, and the section that
     * gives it.
     *
     * **§3.3 writes the notation out in a table of four rows**, and this is
     * the row that says `MAY` and `exactly one` in one sentence:
     *
     *     | Cardinality | Meaning                                          |
     *     |      1      | Exactly one instance per vCard MUST be present.  |
     *     |      *1     | Exactly one instance per vCard MAY be present.   |
     *     |      1*     | One or more instances per vCard MUST be present. |
     *     |      *      | One or more instances per vCard MAY be present.  |
     *
     * The `MAY` governs whether the property is there at all; `exactly one`
     * governs how many there may be once it is. §5.4 leaves no doubt which
     * way to read that, calling a second instance **illegal** in so many
     * words: "(The last line should probably have ALTID=2. But that would be
     * illegal because N has cardinality *1.)"
     *
     * 📌 **`BEGIN`, `END` and `VERSION` are not here**, though §§6.1.1,
     * 6.1.2 and 6.7.9 give each of them cardinality `1`. The first two are
     * structure by the time anything here could count them, and
     * {@see Reader::plainDelimiter()} holds what can still be held of them;
     * the third is {@see self::versionOf()}'s, where §6.7.9 says the count
     * and the placement in one breath. `FN` is `1*`, which is a floor rather
     * than a ceiling, and is asked of every card in {@see self::MANDATORY}.
     *
     * 📌 **§5.5 asks about `1` and `*1` in one breath**, and for that one
     * question {@see self::ONE_INSTANCE_ONLY} is this list with `VERSION`
     * put back: a property that must be there once and one that may be
     * there once are alike in whether a `PID` can tell its instances apart.
     *
     * @var array<string, string>
     */
    private const ONCE_AT_MOST = [
        'KIND' => '6.1.4',
        'N' => '6.2.2',
        'BDAY' => '6.2.5',
        'ANNIVERSARY' => '6.2.6',
        'GENDER' => '6.2.7',
        'PRODID' => '6.7.3',
        'REV' => '6.7.4',
        'UID' => '6.7.6',
    ];

    /**
     * Every property a vCard may have only one instance of, and the section
     * that says so.
     *
     * **This is {@see self::ONCE_AT_MOST} with `VERSION` put back.** §3.3's
     * table gives two cardinalities that mean one instance — `1` for
     * "Exactly one instance per vCard MUST be present" and `*1` for "Exactly
     * one instance per vCard MAY be present" — and §5.5 asks about both at
     * once: "It MUST NOT appear on properties that may have only one
     * instance per vCard." A property that must be there once and one that
     * may be there once are alike in the only thing that question turns on.
     *
     * 📌 **`BEGIN` and `END` have cardinality `1` as well and are still not
     * here.** They are delimiters by the time a validator looks, and what
     * can be held of them is held where they are read: a parameter on either
     * of them is refused outright by {@see Reader::plainDelimiter()}, `PID`
     * among the rest, so naming them here would be a second answer to a
     * question already answered.
     *
     * @var array<string, string>
     */
    private const ONE_INSTANCE_ONLY = self::ONCE_AT_MOST + ['VERSION' => '6.7.9'];

    /**
     * The parameter that makes two content lines one logical property.
     */
    private const ALTID = 'ALTID';

    /**
     * What is asked of a card whose version {@see self::CARDS} does not name.
     *
     * 📌 **A card with no `VERSION` at all lands here too, and cannot tell
     * this entry from the `4.0` one**: they ask for the same properties, and
     * {@see self::versionOf()} answers an absent `VERSION` before it ever
     * looks at `versionIsPinned`. A hand probe swapping the two is therefore
     * equivalent rather than an untested branch — the branch itself is
     * reached by every card of a version this library has not read.
     */
    private const ANY_CARD = [
        'required' => [],
        'versionIsPinned' => false,
        'countedBy' => [],
        'kindGovernsMember' => false,
        'mapsPidSources' => false,
        'placesPid' => false,
        'profileIsVcard' => false,
    ];

    /**
     * Why each mandatory property is mandatory, in the words of the memo that
     * makes it so.
     *
     * @var array<string, string>
     */
    private const MANDATORY = [
        'FN' => 'A vCard MUST have an FN (RFC 6350 §6.2.1, RFC 2426 §1), '
            . 'and what it should say is nobody else to supply.',
        'N' => 'A vCard 3.0 MUST have an N (RFC 2426 §1 and §4), '
            . 'which RFC 6350 no longer asks of a 4.0 card.',
    ];

    /**
     * Everything wrong with this object.
     *
     * @return list<Finding>
     */
    public function check(Component $object): array
    {
        $findings = self::structureOf($object, $object->name());

        if (self::nameOf($object) === self::CALENDAR) {
            return [...$findings, ...self::calendarRules($object)];
        }

        if (self::nameOf($object) === self::CARD) {
            return [...$findings, ...self::cardRules($object)];
        }

        return [
            new Finding(
                Severity::Error,
                $object->name(),
                sprintf(
                    'An object is a VCALENDAR (RFC 5545 §3.4) or a VCARD (RFC 6350 §6.1.1), not a "%s".',
                    $object->name(),
                ),
            ),
            ...$findings,
        ];
    }

    /**
     * A component's name in the one spelling the tables in here are written
     * in.
     *
     * RFC 5234 §2.3: "ABNF strings are case insensitive and the character set
     * for these strings is US-ASCII." Every component name in both memos is
     * written as one of those literals — `icalobject = "BEGIN" ":" "VCALENDAR"
     * CRLF` (RFC 5545 §3.4), `eventc = "BEGIN" ":" "VEVENT" CRLF` (§3.6.1),
     * `alarmc = "BEGIN" ":" "VALARM" CRLF` (§3.6.6), `vcard = "BEGIN:VCARD"
     * CRLF` (RFC 6350 §3.3, whose notation is RFC 5234's as well) — and
     * RFC 5234 spells the consequence out: `rulename = "abc"` "will match
     * "abc", "Abc", "aBc", "abC", "ABc", "aBC", "AbC", and "ABC"".
     *
     * **Upper case rather than lower**, because that is the case both memos
     * write their literals in, so every table, constant and message in here
     * is in it already.
     *
     * **This was the one class that did not read a name this way.** Sixteen
     * others do — `Reader` pairing a `BEGIN` with its `END`, `Component`
     * looking a child up, `CalDav\TimeRange::overlaps()` choosing RFC 4791
     * §9.9's table by `strtoupper($component->name())`, and
     * {@see \DavServices\VObject\VCard\Converter::refuseAnythingElse()} asking
     * the same of a card, quoting the file's own spelling back when it refuses
     * one — so this is the validator catching up rather than a new reading.
     */
    private static function nameOf(Component $component): string
    {
        return strtoupper($component->name());
    }

    /**
     * The rules that hold whatever the object is: every component holds
     * something, and every name is a name.
     *
     * @return list<Finding>
     */
    private static function structureOf(Component $component, string $where): array
    {
        $findings = [];

        if ($component->children() === []) {
            $findings[] = new Finding(
                Severity::Error,
                $where,
                'A component holds at least one content line (RFC 5545 §3.6: "1*contentline").',
            );
        }

        foreach ($component->children() as $child) {
            $findings = [
                ...$findings,
                ...($child instanceof Component
                    ? self::structureOf($child, $where . '/' . $child->name())
                    : self::namesOf($child, $where . '/' . $child->name())),
            ];
        }

        return $findings;
    }

    /**
     * RFC 5545 §3.1: a property name and a parameter name are both built from
     * `1*(ALPHA / DIGIT / "-")`. The lexer let anything through so that
     * somebody could be told where it is; this is where they are told.
     *
     * @return list<Finding>
     */
    private static function namesOf(Property $property, string $where): array
    {
        $findings = [];

        if (preg_match(self::NAME, $property->name()) !== 1) {
            $findings[] = new Finding(
                Severity::Error,
                $where,
                sprintf('"%s" is no name: RFC 5545 §3.1 has 1*(ALPHA / DIGIT / "-").', $property->name()),
            );
        }

        foreach ($property->parameters() as $parameter) {
            if (preg_match(self::NAME, $parameter->name()) === 1) {
                continue;
            }

            $findings[] = new Finding(
                Severity::Error,
                $where . ';' . $parameter->name(),
                sprintf(
                    '"%s" is no parameter name: RFC 5545 §3.1 has 1*(ALPHA / DIGIT / "-").',
                    $parameter->name(),
                ),
            );
        }

        return $findings;
    }

    /**
     * RFC 5545 §3.6: "An iCalendar object MUST include the 'PRODID' and
     * 'VERSION' calendar properties. In addition, it MUST include at least
     * one calendar component."
     *
     * A missing `PRODID` is an error rather than a repair, although §3.7.3
     * leaves the value open: a product identifier says who produced the file,
     * and putting this library's name on somebody else's work would be a lie
     * written into the file itself.
     *
     * @return list<Finding>
     */
    private static function calendarRules(Component $calendar): array
    {
        $where = $calendar->name();
        $findings = [
            ...self::exactlyOnce($calendar, 'PRODID', Severity::Error, $where),
            ...self::exactlyOnce($calendar, 'VERSION', Severity::Repair, $where),
        ];

        $version = $calendar->property('VERSION');

        // §3.7.4: "A value of '2.0' corresponds to this memo." A file saying
        // it needs another one is saying it needs something that is not here,
        // and reading past that would be reading it as what it says it is not.
        //
        // **But the version may be written as a range**: `vervalue = "2.0" /
        // maxver / (minver ";" maxver)`, so `2.0;2.0` says the same thing the
        // long way round, and a range naming 2.0 is one this library is
        // inside. The ends are IANA-registered identifiers rather than
        // numbers, and 2.0 is the only one registered, so there is nothing to
        // compare for order.
        if ($version !== null && !in_array('2.0', explode(';', $version->value()), true)) {
            $findings[] = new Finding(
                Severity::Error,
                $where . '/VERSION',
                sprintf('This library reads VERSION:2.0 (RFC 5545 §3.7.4), and this says "%s".', $version->value()),
            );
        }

        if ($calendar->components() === []) {
            $findings[] = new Finding(
                Severity::Error,
                $where,
                'A calendar MUST include at least one calendar component (RFC 5545 §3.6).',
            );
        }

        // The rest of `calprops`: `calscale / method`, under "; The
        // following are OPTIONAL," and "; but MUST NOT occur more than once."
        foreach (['CALSCALE', 'METHOD'] as $name) {
            $findings = [...$findings, ...self::atMostOnce($calendar, $name, Severity::Error, $where)];
        }

        $scale = $calendar->property('CALSCALE');

        // §3.7.1 admits one name and this library computes in one calendar:
        // every date here is counted in the proleptic Gregorian one PHP gives
        // it, which is also the assumption this section licenses where the
        // property is absent. A file naming another scale would be expanded,
        // matched and reported as though it had named this one.
        //
        // **Read whatever its spelling**: a `calvalue` is an enumerated
        // property value, which §3.1 reads case-insensitively, and §3.7.1
        // writes it as an ABNF literal, which RFC 5234 §2.3 reads the same way
        // — as {@see self::whatItsActionAsksFor()} reads an `ACTION`.
        if ($scale !== null && strtoupper($scale->value()) !== self::GREGORIAN) {
            $findings[] = new Finding(
                Severity::Error,
                $where . '/CALSCALE',
                sprintf(
                    'The one calendar scale RFC 5545 §3.7.1 admits is GREGORIAN, and this says "%s".',
                    $scale->value(),
                ),
            );
        }

        // "The following is REQUIRED if the component appears in an iCalendar
        // object that doesn't specify the 'METHOD' property" — the one rule of
        // §3.6 that depends on the object around the component, which is why
        // it can be checked here at all.
        $namesAMethod = $calendar->property('METHOD') !== null;

        foreach ($calendar->components() as $component) {
            $findings = [
                ...$findings,
                ...self::componentRules(
                    $component,
                    $where . '/' . $component->name(),
                    $namesAMethod,
                    $calendar,
                ),
            ];
        }

        return $findings;
    }

    /**
     * What §3.6 asks of one calendar component, and of everything inside it.
     *
     * A component this memo has never heard of is left alone, which §3.6 says
     * in prose as well: "Applications MUST ignore x-comp and iana-comp values
     * they don't recognize."
     *
     * **The component around it is carried along**, because §3.6.6 asks two
     * questions that cannot be answered from an alarm alone: where it stands,
     * and whether what it hangs in says when it starts or ends.
     *
     * @return list<Finding>
     */
    private static function componentRules(
        Component $component,
        string $where,
        bool $namesAMethod,
        Component $within,
    ): array {
        $rules = self::COMPONENTS[self::nameOf($component)] ?? null;
        $findings = $rules === null ? [] : [
            ...self::countsIn($component, $rules, $where),
            ...self::countsIn($component, self::whatItsActionAsksFor($component), $where),
            ...self::whatIsWrongOf(self::whatWouldBeWrong($component, $namesAMethod, $within), $where),
        ];

        foreach ($component->components() as $inside) {
            $findings = [
                ...$findings,
                ...self::componentRules($inside, $where . '/' . $inside->name(), $namesAMethod, $component),
            ];
        }

        return $findings;
    }

    /**
     * The table {@see self::ALARMS} holds for this component's action, and
     * {@see self::UNRECOGNISED} for anything that is no alarm or whose action
     * this memo does not define.
     *
     * The value is read whatever its spelling, which §3.1 asks for: "All
     * names of properties, property parameters, enumerated property values
     * and property parameter values are case-insensitive." An `actionvalue`
     * is an enumerated property value — and §3.8.6.1 writes the three it
     * defines as ABNF literals, which {@see self::nameOf()} reads as the
     * same answer arrived at twice.
     *
     * @return array{required: list<string>, once: list<string>, preferablyOnce: list<string>}
     */
    private static function whatItsActionAsksFor(Component $component): array
    {
        $action = self::nameOf($component) === self::ALARM
            ? strtoupper($component->property('ACTION')?->value() ?? '')
            : '';

        return self::ALARMS[$action] ?? self::UNRECOGNISED;
    }

    /**
     * The three kinds of counting rule, in the order the grammar lists them.
     *
     * @param array{required: list<string>, once: list<string>, preferablyOnce: list<string>} $rules
     *
     * @return list<Finding>
     */
    private static function countsIn(Component $component, array $rules, string $where): array
    {
        $findings = [];

        foreach ($rules['required'] as $name) {
            $findings = [...$findings, ...self::exactlyOnce($component, $name, Severity::Error, $where)];
        }

        foreach ($rules['once'] as $name) {
            $findings = [...$findings, ...self::atMostOnce($component, $name, Severity::Error, $where)];
        }

        foreach ($rules['preferablyOnce'] as $name) {
            $findings = [...$findings, ...self::atMostOnce($component, $name, Severity::Warning, $where)];
        }

        return $findings;
    }

    /**
     * The findings for the rules a specification writes out in prose beside a
     * component's lists.
     *
     * **Each one is a named predicate and there is one finding made**, for the
     * reason P4-07 measured: sequential independent branches multiply into
     * paths, and a dozen copies of `if (…) { $findings[] = … }` would say the
     * same thing a dozen times while hiding which of them a reader is looking
     * at.
     *
     * @param list<array{bool, string, string}> $couldBeWrong
     *
     * @return list<Finding>
     */
    private static function whatIsWrongOf(array $couldBeWrong, string $where): array
    {
        $findings = [];

        foreach ($couldBeWrong as [$wrong, $at, $because]) {
            if ($wrong) {
                $findings[] = new Finding(Severity::Error, $where . $at, $because);
            }
        }

        return $findings;
    }

    /**
     * What would be wrong with this component, where to say it, and what to
     * say.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatWouldBeWrong(Component $component, bool $namesAMethod, Component $within): array
    {
        return [
            [
                self::anEventThatEndsTwice($component),
                '',
                'An event says when it ends with a DTEND or a DURATION, not both (RFC 5545 §3.6.1).',
            ],
            [
                self::aTodoThatEndsTwice($component),
                '',
                'A to-do says when it is due with a DUE or a DURATION, not both (RFC 5545 §3.6.2).',
            ],
            [
                self::aLengthWithNothingToMeasureFrom($component),
                '/DURATION',
                'A to-do with a DURATION MUST also have a DTSTART to measure it from (RFC 5545 §3.6.2).',
            ],
            [
                self::aTimeZoneWithNoTimes($component),
                '',
                'A time zone MUST have one STANDARD or DAYLIGHT at least (RFC 5545 §3.6.5).',
            ],
            [
                self::anEventWithNoStart($component, $namesAMethod),
                '/DTSTART',
                'An event in an object that names no METHOD MUST have a DTSTART (RFC 5545 §3.6.1).',
            ],
            [
                self::anAlarmWhereItMayNotStand($component, $within),
                '',
                'A VALARM MUST only appear within a VEVENT or a VTODO (RFC 5545 §3.6.6).',
            ],
            [
                self::anEmailAlarmWithNobodyToMailIt($component),
                '/ATTENDEE',
                'An EMAIL alarm MUST include one or more ATTENDEE properties (RFC 5545 §3.6.6).',
            ],
            [
                self::anAlarmThatRepeatsByHalves($component),
                '',
                'An alarm with a DURATION MUST have a REPEAT, and one with a REPEAT a DURATION (RFC 5545 §3.6.6).',
            ],
            [
                self::aTriggerWithNoStartToCountFrom($component, $within),
                '/TRIGGER',
                'A trigger relative to the START MUST have a DTSTART to count from (RFC 5545 §3.8.6.3).',
            ],
            [
                self::anEventTriggerWithNoEndToCountFrom($component, $within),
                '/TRIGGER',
                'A trigger relative to the END MUST have a DTEND, or a DTSTART and a DURATION (RFC 5545 §3.8.6.3).',
            ],
            [
                self::aTodoTriggerWithNoEndToCountFrom($component, $within),
                '/TRIGGER',
                'A trigger relative to the END MUST have a DUE, or a DTSTART and a DURATION (RFC 5545 §3.8.6.3).',
            ],
            [
                self::aRelationOnAnAbsoluteTrigger($component),
                '/TRIGGER',
                'RELATED is specified only on a trigger whose value is a DURATION (RFC 5545 §3.8.6.3).',
            ],
            ...self::whatIsNoUtcTime($component),
            ...self::whatMatchesNoType($component),
            ...self::whatIsNoRecurrenceRule($component),
            ...self::whatIsOutsideItsRange($component),
            ...self::whatIsOutOfItsOwnList($component),
            ...self::whatCarriesAZoneItMayNot($component),
            [
                self::aPositionThatIsNoPairOfFloats($component),
                '/GEO',
                'A GEO value is two semicolon-separated FLOAT values (RFC 5545 §3.8.1.6).',
            ],
            [
                self::aLengthThatIsNoPositiveDuration($component),
                '/DURATION',
                'A DURATION value is a positive duration of time (RFC 5545 §3.8.2.5).',
            ],
            [
                self::aTriggerThatIsNoDuration($component),
                '/TRIGGER',
                'A TRIGGER value under the default type is a duration of time (RFC 5545 §3.8.6.3).',
            ],
            ...self::whatTheEndOwesItsStart($component, $within),
            ...self::whatTheIdentifierOwesTheSeries($component, $within),
            [
                self::aDurationFinerThanTheDateItMeasures($component),
                '/DURATION',
                'A DURATION beside a DTSTART of value type DATE is a dur-day or a dur-week value '
                . '(RFC 5545 §3.8.2.5).',
            ],
        ];
    }

    /**
     * §3.6.1: "Either 'dtend' or 'duration' MAY appear in a 'eventprop', but
     * 'dtend' and 'duration' MUST NOT occur in the same 'eventprop'."
     */
    private static function anEventThatEndsTwice(Component $component): bool
    {
        return self::nameOf($component) === 'VEVENT'
            && $component->property('DTEND') !== null
            && $component->property('DURATION') !== null;
    }

    /**
     * §3.6.2, in the same words with the other two names: "Either 'due' or
     * 'duration' MAY appear in a 'todoprop', but 'due' and 'duration' MUST
     * NOT occur in the same 'todoprop'."
     */
    private static function aTodoThatEndsTwice(Component $component): bool
    {
        return self::nameOf($component) === 'VTODO'
            && $component->property('DUE') !== null
            && $component->property('DURATION') !== null;
    }

    /**
     * §3.6.2, the rule an event has not: "If 'duration' appear in a
     * 'todoprop', then 'dtstart' MUST also appear in the same 'todoprop'."
     */
    private static function aLengthWithNothingToMeasureFrom(Component $component): bool
    {
        return self::nameOf($component) === 'VTODO'
            && $component->property('DURATION') !== null
            && $component->property('DTSTART') === null;
    }

    /**
     * §3.6.5: "One of 'standardc' or 'daylightc' MUST occur and each MAY
     * occur more than once."
     */
    private static function aTimeZoneWithNoTimes(Component $component): bool
    {
        return self::nameOf($component) === 'VTIMEZONE'
            && $component->components('STANDARD') === []
            && $component->components('DAYLIGHT') === [];
    }

    /**
     * §3.6.1: "The following is REQUIRED if the component appears in an
     * iCalendar object that doesn't specify the 'METHOD' property; otherwise,
     * it is OPTIONAL; in any case, it MUST NOT occur more than once."
     *
     * The cardinality is in the table; this is the half that needs the object.
     */
    private static function anEventWithNoStart(Component $component, bool $namesAMethod): bool
    {
        return self::nameOf($component) === 'VEVENT'
            && !$namesAMethod
            && $component->property('DTSTART') === null;
    }

    /**
     * §3.6.6: "The "VALARM" calendar component MUST only appear within either
     * a "VEVENT" or "VTODO" calendar component."
     *
     * **""VALARM" calendar components cannot be nested"** is the next
     * sentence, and it needs no rule of its own: an alarm inside an alarm is
     * an alarm inside something that is neither of the two.
     */
    private static function anAlarmWhereItMayNotStand(Component $component, Component $within): bool
    {
        return self::nameOf($component) === self::ALARM
            && !in_array(self::nameOf($within), self::HOLDS_AN_ALARM, true);
    }

    /**
     * §3.6.6: "When the action is "EMAIL", the alarm MUST include … one or
     * more "ATTENDEE" properties, which contain the email address of
     * attendees to receive the message."
     *
     * Not in {@see self::ALARMS} with the rest of what an email alarm asks
     * for, because that table counts what may appear at most once and
     * `emailprop` has this one under "REQUIRED, and MAY occur more than
     * once".
     */
    private static function anEmailAlarmWithNobodyToMailIt(Component $component): bool
    {
        return self::nameOf($component) === self::ALARM
            && strtoupper($component->property('ACTION')?->value() ?? '') === 'EMAIL'
            && $component->property('ATTENDEE') === null;
    }

    /**
     * §3.6.6, in three ABNF comment lines: "; 'duration' and 'repeat' are
     * both OPTIONAL,", "; and MUST NOT occur more than once each;" and "; but
     * if one occurs, so MUST the other."
     *
     * A delay with no count repeats nothing, and a count with no delay puts
     * every repeat where the first trigger already was.
     *
     * 📌 **The other reading is rejected**, that one of them alone is merely
     * without effect. §3.6.6's Description does say "If one of these two
     * properties is absent, then the alarm will not repeat beyond the initial
     * trigger", and §3.8.6.2 "If the alarm triggers more than once, then this
     * property MUST be specified along with the "DURATION" property" — but
     * neither of those speaks about a file in which exactly one of them
     * stands, and the grammar's sentence does, with no condition in it. The
     * two live together once a finding is read for what it is: the file is
     * wrong, and an application meeting it still triggers the alarm the once.
     */
    private static function anAlarmThatRepeatsByHalves(Component $component): bool
    {
        return self::nameOf($component) === self::ALARM
            && ($component->property('DURATION') === null) !== ($component->property('REPEAT') === null);
    }

    /**
     * §3.8.6.3: "If the trigger is set relative to START, then the "DTSTART"
     * property MUST be present in the associated "VEVENT" or "VTODO" calendar
     * component."
     *
     * **Asked only of a component that may hold an alarm at all**, so that an
     * alarm somewhere it may not stand is told the one thing that is wrong
     * with it rather than that and what follows from it.
     */
    private static function aTriggerWithNoStartToCountFrom(Component $component, Component $within): bool
    {
        return self::aTriggerCountingFrom($component, 'START')
            && in_array(self::nameOf($within), self::HOLDS_AN_ALARM, true)
            && $within->property('DTSTART') === null;
    }

    /**
     * §3.8.6.3: "If an alarm is specified for an event with the trigger set
     * relative to the END, then the "DTEND" property or the "DTSTART" and
     * "DURATION " properties MUST be present in the associated "VEVENT"
     * calendar component."
     */
    private static function anEventTriggerWithNoEndToCountFrom(Component $component, Component $within): bool
    {
        return self::aTriggerCountingFrom($component, 'END')
            && self::nameOf($within) === 'VEVENT'
            && $within->property('DTEND') === null
            && !self::saysHowLongItLasts($within);
    }

    /**
     * §3.8.6.3, the same sentence with the names a to-do says it in: "If the
     * alarm is specified for a to-do with a trigger set relative to the END,
     * then either the "DUE" property or the "DTSTART" and "DURATION "
     * properties MUST be present in the associated "VTODO" calendar
     * component."
     */
    private static function aTodoTriggerWithNoEndToCountFrom(Component $component, Component $within): bool
    {
        return self::aTriggerCountingFrom($component, 'END')
            && self::nameOf($within) === 'VTODO'
            && $within->property('DUE') === null
            && !self::saysHowLongItLasts($within);
    }

    /**
     * Whether a component says when it ends by saying how long it lasts,
     * which is the second half of both of those sentences.
     */
    private static function saysHowLongItLasts(Component $within): bool
    {
        return $within->property('DTSTART') !== null && $within->property('DURATION') !== null;
    }

    /**
     * Whether this is an alarm whose trigger is measured from the start or
     * the end of what it hangs in, rather than being a moment of its own.
     *
     * §3.8.6.3: "The default value type is DURATION", and "The default
     * duration is relative to the start of an event or to-do with which the
     * alarm is associated", so an absent `VALUE` is a duration and an absent
     * `RELATED` is the start. Both are read whatever their spelling, which
     * §3.1 asks for of a parameter value.
     */
    private static function aTriggerCountingFrom(Component $component, string $from): bool
    {
        $trigger = $component->property('TRIGGER');

        return self::nameOf($component) === self::ALARM
            && $trigger !== null
            && strtoupper($trigger->parameter('VALUE')?->value() ?? '') !== 'DATE-TIME'
            && strtoupper($trigger->parameter('RELATED')?->value() ?? 'START') === $from;
    }

    /**
     * §3.8.6.3: "The trigger relationship property parameter MUST only be
     * specified when the value type is "DURATION"." The Description says it
     * again: "The "RELATED" property parameter is not valid if the value type
     * of the property is set to DATE-TIME (i.e., for an absolute date and
     * time alarm trigger)."
     */
    private static function aRelationOnAnAbsoluteTrigger(Component $component): bool
    {
        $trigger = $component->property('TRIGGER');

        return self::nameOf($component) === self::ALARM
            && $trigger !== null
            && strtoupper($trigger->parameter('VALUE')?->value() ?? '') === 'DATE-TIME'
            && $trigger->parameter('RELATED') !== null;
    }

    /**
     * What is not the date with UTC time its own section asks for.
     *
     * **One duty in eight places, said to bind in three different ways.**
     * Four sections say it of a property wherever that property stands
     * ({@see self::IN_UTC}); two say it of one within a free/busy component
     * ({@see self::IN_UTC_IN_FREE_BUSY}); §3.8.2.6 says it of the periods a
     * `FREEBUSY` carries rather than of one value; and §3.8.6.3 says it of a
     * value type instead of a property — "If a value type of DATE-TIME is
     * specified, then the property value MUST be specified in the UTC time
     * format." Each of the four shapes asks its own question, and each
     * question carries the kind it binds to, so that nothing here depends on
     * the order they are asked in.
     *
     * **Asked once per name**, however many values a component carries under
     * it: a second value in the wrong form breaks the same sentence in the
     * same place, and the second property itself is what §3.6's counting
     * rules answer for.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatIsNoUtcTime(Component $component): array
    {
        $asked = self::nameOf($component) === self::FREE_BUSY
            ? [...self::IN_UTC, ...self::IN_UTC_IN_FREE_BUSY]
            : self::IN_UTC;

        $couldBeWrong = [];

        foreach ($asked as $name => $because) {
            $couldBeWrong[] = [self::aValueThatIsNoUtcTime($component, $name), '/' . $name, $because];
        }

        return [
            ...$couldBeWrong,
            [
                self::aFreeBusyPeriodThatIsNoUtcTime($component),
                '/FREEBUSY',
                'Every date and time of a FREEBUSY is a UTC time format (RFC 5545 §3.8.2.6).',
            ],
            [
                self::anAbsoluteTriggerThatIsNoUtcTime($component),
                '/TRIGGER',
                'A TRIGGER of value type DATE-TIME is specified in the UTC time format (RFC 5545 §3.8.6.3).',
            ],
        ];
    }

    /**
     * What is in no value type at all, or in one its property did not declare.
     *
     * **Two things break the one sentence.** A value may be in no type this
     * memo gives — `DTSTART:garbage` — or in one the property did not choose:
     * a date where the type says `DATE-TIME`, a date and time beside a
     * `VALUE=DATE`, a period where no `VALUE=PERIOD` stands. The memo asks for
     * a match, so neither matches.
     *
     * 📌 **A type this sentence does not know is left alone.** Each section's
     * own `*param` grammar says which types its property may declare, and a
     * `VALUE` naming another one breaks that grammar rather than this
     * sentence.
     *
     * 📌 **One finding, not two.** Within a free/busy component the two bounds
     * are asked for §3.3.5's second form by their own sections, and a value in
     * no form at all draws that finding — so the very list that makes it,
     * {@see self::IN_UTC_IN_FREE_BUSY}, is the list this rule steps back from
     * there.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatMatchesNoType(Component $component): array
    {
        $asked = self::nameOf($component) === self::FREE_BUSY
            ? array_diff_key(self::MATCHES_ITS_TYPE, self::IN_UTC_IN_FREE_BUSY)
            : self::MATCHES_ITS_TYPE;

        $couldBeWrong = [];

        foreach ($asked as $name => [$section, $types]) {
            $couldBeWrong[] = [
                self::aValueThatMatchesNoType($component, $name, $types),
                '/' . $name,
                sprintf(
                    'Every %s value matches the type it declares (RFC 5545 §%s).',
                    $name,
                    $section,
                ),
            ];
        }

        return $couldBeWrong;
    }

    /**
     * What stands under a name whose value type is `RECUR` and is in no form
     * §3.3.10's grammar admits.
     *
     * **`recur` is closed on both sides.** `freq` is seven words and
     * `recur-rule-part` fourteen productions, and the comments inside that
     * grammar carry the rest — "The FREQ rule part is REQUIRED, but MUST NOT
     * occur more than once", the two that may not stand together, which
     * `BYxxx` part suits which frequency — which §2 makes normative in as many
     * words: "Comments with normative statements should be treated as such."
     *
     * 📌 **Asked through {@see Rule::decode()} rather than through a grammar
     * of its own.** That reader answers every sentence of the section already,
     * and a grammar written twice is a grammar that drifts. What this rule
     * adds is the asking: until 29.12.2026 nothing read a `RECUR` value where
     * the object is written, so `RRULE:FREQ=NEVER` was valid calendar data to
     * a server whose own reader refuses it — which RFC 4791 §5.3.2.1 does not
     * admit, a PUT owing "valid data for the media type being specified (i.e.,
     * MUST contain valid iCalendar data)".
     *
     * 📌 **One finding for a property, not one for each sentence it breaks.**
     * The reader stops at the first thing it cannot read, and a finding says
     * where to look rather than carrying that reader's own words.
     *
     * 📌 **A parameter is not part of the value.** §A.3 takes the `x-name`
     * rule part away and names where it may go instead — "x-param can be used
     * on RECUR value type properties instead" — so a property carrying one is
     * asked about its value alone.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatIsNoRecurrenceRule(Component $component): array
    {
        $couldBeWrong = [];

        foreach (self::IN_THE_RECUR_GRAMMAR as $name) {
            $couldBeWrong[] = [
                self::aRuleTheGrammarDoesNotAdmit($component, $name),
                '/' . $name,
                sprintf('Every %s value matches the RECUR grammar (RFC 5545 §3.3.10).', $name),
            ];
        }

        return $couldBeWrong;
    }

    /**
     * Whether any value a component carries under that name is in no form
     * §3.3.10's grammar gives.
     *
     * **Every one of them is asked.** §3.8.5.3 has the property "SHOULD NOT
     * occur more than once" and §3.6.5's `tzprop` says the same of an
     * observance's, which is advice to whoever writes one and no licence to
     * pass over a second — the reading {@see ExpandedSet} already makes of the
     * plural in §3.8.5.1's paragraph.
     */
    private static function aRuleTheGrammarDoesNotAdmit(Component $component, string $name): bool
    {
        foreach ($component->properties($name) as $property) {
            try {
                Rule::decode($property->value());
            } catch (ParseError) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any value a component carries under that name is in no form its
     * own declared type gives.
     *
     * **A value may be a list**, which §3.8.5.1 and §3.8.5.2 write into their
     * grammar — `exdtval *("," exdtval)` — and the sentence is about a value,
     * so each of them is asked for itself.
     *
     * @param list<string> $types The value types that property's own section
     *                            gives it
     */
    private static function aValueThatMatchesNoType(
        Component $component,
        string $name,
        array $types,
    ): bool {
        foreach ($component->properties($name) as $property) {
            $type = self::typeOf($property);

            if (!in_array($type, $types, true)) {
                continue;
            }

            foreach (explode(',', $property->value()) as $raw) {
                if (self::inTheFormOf($type, $raw) === null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A written value in the one spelling the named type has, or nothing where
     * it is in no spelling of that type at all.
     */
    private static function inTheFormOf(string $type, string $raw): ?string
    {
        try {
            return match ($type) {
                self::DATE => Date::decode($raw)->encode(),
                self::PERIOD => Period::decode($raw)->encode(),
                default => DateTime::decode($raw)->encode(),
            };
        } catch (ParseError) {
            return null;
        }
    }

    /**
     * Whether any value a component carries under that name is no date with
     * UTC time.
     */
    private static function aValueThatIsNoUtcTime(Component $component, string $name): bool
    {
        foreach ($component->properties($name) as $property) {
            if (!self::isAUtcTime($property->value())) {
                return true;
            }
        }

        return false;
    }

    /**
     * §3.8.2.6: "The date and time MUST be a UTC time format." A `FREEBUSY`
     * carries `fbvalue = period *("," period)`, and a period is two of those
     * or one and a length (§3.3.9), so every one of them is asked and a
     * length is nothing to ask about.
     */
    private static function aFreeBusyPeriodThatIsNoUtcTime(Component $component): bool
    {
        if (self::nameOf($component) !== self::FREE_BUSY) {
            return false;
        }

        foreach ($component->properties('FREEBUSY') as $property) {
            foreach (explode(',', $property->value()) as $raw) {
                if (!self::isAUtcPeriod($raw)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * §3.8.6.3: "If a value type of DATE-TIME is specified, then the property
     * value MUST be specified in the UTC time format." The default type is a
     * `DURATION`, which this says nothing about, so what is asked is decided
     * by the `VALUE` parameter — "property parameter values are
     * case-insensitive" (§3.1), as {@see self::aRelationOnAnAbsoluteTrigger()}
     * reads it too.
     */
    private static function anAbsoluteTriggerThatIsNoUtcTime(Component $component): bool
    {
        if (self::nameOf($component) !== self::ALARM) {
            return false;
        }

        foreach ($component->properties('TRIGGER') as $trigger) {
            $type = strtoupper($trigger->parameter('VALUE')?->value() ?? '');

            if ($type === 'DATE-TIME' && !self::isAUtcTime($trigger->value())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a written value is §3.3.5's second form.
     *
     * 📌 **A value that is no date-time at all is no date with UTC time
     * either**, and that is the whole of what these sections ask: they name
     * one form of one value type, so a `DATE`, a duration and a word are each
     * outside it. Saying so in a finding of its own would tell a client
     * nothing it could act on differently.
     */
    private static function isAUtcTime(string $value): bool
    {
        try {
            return DateTime::decode($value)->isUtc();
        } catch (ParseError) {
            return false;
        }
    }

    /**
     * Whether both ends of a written period are §3.3.5's second form, a
     * period written as a start and a length having only the one end to ask
     * about.
     */
    private static function isAUtcPeriod(string $value): bool
    {
        try {
            $period = Period::decode($value);
        } catch (ParseError) {
            return false;
        }

        $end = $period->end();

        return $period->start()->isUtc() && ($end === null || $end->isUtc());
    }

    /**
     * What {@see self::OUT_OF_ITS_OWN_LIST} says of every value a component
     * carries under those names, asked once per name as
     * {@see self::whatIsOutsideItsRange()} is.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatIsOutOfItsOwnList(Component $component): array
    {
        $couldBeWrong = [];

        foreach (self::OUT_OF_ITS_OWN_LIST as $name => [$section, $because, $lists]) {
            $couldBeWrong[] = [
                self::aValueOutOfItsOwnList($component, $name, $lists[self::nameOf($component)] ?? null),
                '/' . $name,
                sprintf('%s (RFC 5545 §%s).', $because, $section),
            ];
        }

        return $couldBeWrong;
    }

    /**
     * Whether any value a component carries under that name stands outside the
     * list its kind of component gives.
     *
     * A kind with no list of its own asks nothing: the sections that give
     * these lists also name the components their property may stand in, so a
     * property outside them is already answered by {@see self::COMPONENTS}.
     *
     * @param list<string>|null $list
     */
    private static function aValueOutOfItsOwnList(
        Component $component,
        string $name,
        ?array $list,
    ): bool {
        if ($list === null) {
            return false;
        }

        foreach ($component->properties($name) as $property) {
            if (!in_array(strtoupper($property->value()), $list, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What §3.2.19's prohibition says of every property a component carries
     * that holds a moment, asked once per name as
     * {@see self::whatIsOutOfItsOwnList()} is.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatCarriesAZoneItMayNot(Component $component): array
    {
        $couldBeWrong = [];

        foreach (self::CARRIES_A_MOMENT as $name) {
            $couldBeWrong[] = [
                self::aZoneOnAValueThatNeedsNone($component, $name),
                '/' . $name,
                self::NO_ZONE_BELONGS_HERE,
            ];
        }

        return $couldBeWrong;
    }

    /**
     * Whether any value a component carries under that name names a zone it
     * may not: one whose declared type is a `DATE`, or one already in UTC.
     *
     * **A value in no form at all is specified in no UTC either**, so a value
     * this library cannot read is left to the sentence about its own type
     * ({@see self::whatMatchesNoType()}) or to the one about its UTC form
     * ({@see self::whatIsNoUtcTime()}). One sentence, one finding.
     *
     * **Every value of a list is asked**, because §3.8.5.1 and §3.8.5.2 write
     * the list into their grammar while the parameter stands on the property:
     * one value in UTC is enough to break the sentence.
     */
    private static function aZoneOnAValueThatNeedsNone(Component $component, string $name): bool
    {
        foreach ($component->properties($name) as $property) {
            if ($property->parameter('TZID') === null) {
                continue;
            }

            if (self::typeOf($property) === self::DATE) {
                return true;
            }

            foreach (explode(',', $property->value()) as $raw) {
                try {
                    if (DateTime::decode($raw)->isUtc()) {
                        return true;
                    }
                } catch (ParseError) {
                    continue;
                }
            }
        }

        return false;
    }

    /**
     * Whether any `GEO` a component carries is no pair of floats.
     *
     * §3.8.1.6: "The value MUST be two SEMICOLON-separated FLOAT values", and
     * `geovalue = float ";" float` says the same in the notation. Two halves,
     * each one `float` by §3.3.7 — `(["+"] / "-") 1*DIGIT ["." 1*DIGIT]`,
     * which {@see Real::decode()} reads.
     *
     * 📌 **The degrees this section describes are not a gate.** It says whole
     * degrees of latitude "shall be represented by a two-digit decimal number
     * ranging from 0 through 90" in lower case, where §2 lists this memo's key
     * words in capitals and this very section writes MUST twice that way. The
     * one exception it names is about a sign and not a bound: "One exception to
     * this last convention is permitted", the convention being that "A point on
     * the 180th meridian shall be assigned to the Western Hemisphere", and the
     * exception admitting "+180 (180) degrees" instead. So a position outside
     * those degrees is a position this library carries unchanged, which is what
     * the MUST about precision asks of it: "Receiving applications MUST accept
     * values of this precision and MAY truncate values of greater precision."
     */
    private static function aPositionThatIsNoPairOfFloats(Component $component): bool
    {
        foreach ($component->properties('GEO') as $property) {
            $halves = explode(';', $property->value());

            if (count($halves) !== 2) {
                return true;
            }

            foreach ($halves as $half) {
                try {
                    Real::decode($half);
                } catch (ParseError) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether any `DURATION` a component carries is no positive length of
     * time.
     *
     * §3.8.2.5 writes it twice, once in prose — "This property specifies a
     * positive duration of time" — and once in the notation, as a comment
     * under the production: ";consisting of a positive duration of time". **An
     * ABNF comment counts**, because §2 says so of this memo's own notation:
     * "Comments with normative statements should be treated as such."
     *
     * 📌 **A trigger is not asked this**, although its default type is the
     * same: §3.8.6.3 writes "Either a positive or negative duration may be
     * specified for the 'TRIGGER' property", so the sign is the one thing the
     * two properties do not share. See {@see self::aTriggerThatIsNoDuration()}.
     */
    private static function aLengthThatIsNoPositiveDuration(Component $component): bool
    {
        foreach ($component->properties('DURATION') as $property) {
            try {
                if (Duration::decode($property->value())->isNegative()) {
                    return true;
                }
            } catch (ParseError) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any `TRIGGER` under its default value type is no length of time.
     *
     * §3.8.6.3: "The default value type is DURATION. The value type can be set
     * to a DATE-TIME value type, in which case the value MUST specify a
     * UTC-formatted DATE-TIME value."
     *
     * **The grammar writes that as a fork**: `trigger = "TRIGGER" (trigrel /
     * trigabs)`, where `trigrel` ends in `":" dur-value` and carries an
     * OPTIONAL `VALUE=DURATION`, and `trigabs` ends in `":" date-time` and
     * carries a REQUIRED `VALUE=DATE-TIME`. So a trigger that declares nothing
     * stands on the first branch and its value is a length of time; one that
     * declares `DATE-TIME` stands on the second, where
     * {@see self::anAbsoluteTriggerThatIsNoUtcTime()} asks for the UTC form;
     * and one that declares some third type stands on neither, which is that
     * parameter's own grammar to answer (§3.2.20) and not this sentence —
     * nothing here answers for it twice.
     *
     * Either sign is a trigger: see {@see self::aLengthThatIsNoPositiveDuration()}.
     */
    private static function aTriggerThatIsNoDuration(Component $component): bool
    {
        foreach ($component->properties('TRIGGER') as $property) {
            if (self::typeOf($property, self::DURATION) !== self::DURATION) {
                continue;
            }

            try {
                Duration::decode($property->value());
            } catch (ParseError) {
                return true;
            }
        }

        return false;
    }

    /**
     * What {@see self::IN_RANGE} says of every number a component carries,
     * asked once per name however many values stand under it, as
     * {@see self::whatIsNoUtcTime()} is.
     *
     * **The range is asked of the property and not of the kind it stands in.**
     * §3.8.1.8 and §3.8.1.9 state theirs of "the property value", and what
     * §3.3.8 states it states of the value type: where a property may stand at
     * all is a different sentence, and §3.6's lists are what answer it.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatIsOutsideItsRange(Component $component): array
    {
        $couldBeWrong = [];

        foreach (self::IN_RANGE as $name => [$least, $most, $because]) {
            $couldBeWrong[] = [
                self::aValueOutsideItsRange($component, $name, $least, $most),
                '/' . $name,
                $because,
            ];
        }

        return $couldBeWrong;
    }

    /**
     * Whether any value a component carries under that name is outside the
     * range, both ends being inside it.
     *
     * 📌 **A value that is no integer at all is outside the range too**, as
     * a value that is no date-time is in no UTC form ({@see self::isAUtcTime()}):
     * these sections name one range of one value type, and a word is in
     * neither. A finding of its own saying so would tell a client nothing it
     * could act on differently.
     */
    private static function aValueOutsideItsRange(
        Component $component,
        string $name,
        int $least,
        int $most,
    ): bool {
        foreach ($component->properties($name) as $property) {
            $number = self::numberOf($property->value());

            if ($number === null || $number < $least || $number > $most) {
                return true;
            }
        }

        return false;
    }

    /**
     * The number a written value carries, or nothing where it carries none:
     * §3.3.8's grammar, a list where the grammar of a single value admits
     * none, and a number too large for this machine to hold are each a value
     * no range can be measured against.
     */
    private static function numberOf(string $value): ?int
    {
        try {
            return Integer::decode($value);
        } catch (ParseError) {
            return null;
        }
    }

    /**
     * What the property that ends a component owes the one that begins it:
     * three sentences, two of which only an event and a to-do are asked.
     *
     * §A.1 lists the first of them among the restrictions this memo added —
     * "The value type of the 'DTEND' or 'DUE' properties MUST match the value
     * type of 'DTSTART' property." — and §3.6.1 says it of the component:
     * "If such a 'VEVENT' has a 'DTEND' property, it MUST be specified as a
     * DATE value also." Three statements of one duty, and the finding cites
     * the property section, which is where the duty is written out in full.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatTheEndOwesItsStart(Component $component, Component $within): array
    {
        $kind = self::nameOf($component);
        $couldBeWrong = [];

        if (isset(self::ENDS_AFTER_ITS_START[$kind])) {
            [$name, $section] = self::ENDS_AFTER_ITS_START[$kind];
            $couldBeWrong[] = [
                self::anEndNoLaterThanItsStart($component, $name, $within),
                '/' . $name,
                sprintf('A %s is later in time than its DTSTART (RFC 5545 §%s).', $name, $section),
            ];
        }

        if (isset(self::ENDS_AS_ITS_START_DOES[$kind])) {
            [$name, $section] = self::ENDS_AS_ITS_START_DOES[$kind];
            $couldBeWrong[] = [
                self::anEndOfAnotherTypeThanItsStart($component, $name),
                '/' . $name,
                sprintf(
                    'A %s has the same value type as its DTSTART (RFC 5545 §%s).',
                    $name,
                    $section,
                ),
            ];
            $couldBeWrong[] = [
                self::anEndThatFloatsUnlikeItsStart($component, $name),
                '/' . $name,
                sprintf(
                    'A %s is a date with local time if and only if its DTSTART is '
                    . '(RFC 5545 §%s).',
                    $name,
                    $section,
                ),
            ];
        }

        return $couldBeWrong;
    }

    /**
     * Whether the two bounds declare two different value types.
     *
     * 📌 **The type compared is the one the file declares**, which is what a
     * `VALUE` parameter says (§3.2.20) and otherwise the default the property's
     * own section gives. {@see \DavServices\CalDav\Moments::isADate()} reads an
     * eight-digit value with no parameter as a date because it has to
     * **compute** a moment from whatever a client wrote; a validator judges
     * what is written, and a value that does not match its own declared type is
     * what `dtendval = date-time / date ;Value MUST match value type` says — a
     * sentence of its own.
     */
    private static function anEndOfAnotherTypeThanItsStart(Component $component, string $name): bool
    {
        $start = $component->property('DTSTART');
        $end = $component->property($name);

        return $start !== null && $end !== null && self::typeOf($start) !== self::typeOf($end);
    }

    /**
     * Whether one bound is a date with local time and the other is not:
     * §3.3.5's first form, which the memo asks for on both or on neither.
     */
    private static function anEndThatFloatsUnlikeItsStart(Component $component, string $name): bool
    {
        $bounds = self::theTwoBoundsOf($component, $name);

        return $bounds !== null && self::isALocalTime($bounds[0]) !== self::isALocalTime($bounds[1]);
    }

    /**
     * Whether the end is at or before the start.
     *
     * 📌 **Equal is not later**: "MUST be later in time" admits no tie, and
     * §3.6.1 reads the same way from the component's side, the anniversary type
     * spanning more than one date where it spans several.
     *
     * 📌 **Two values in different zones are compared as the moments they
     * name.** "Later in time" is a moment and not a wall clock, and §3.2.19
     * puts the parameter that turns one into the other on each property for
     * itself: it "specifies a text value that uniquely identifies the
     * "VTIMEZONE" calendar component to be used when evaluating the time
     * portion of the property". So a `DTEND` in `America/New_York` beside a
     * `DTSTART` in `Europe/Berlin` is read in both zones and then held against
     * it — which is what {@see self::theMomentOf()} answers. Where the two
     * stand in one frame the written values settle it without any zone at all,
     * and that is the comparison still made: two dates, two UTC values, two
     * floating values, or two naming one zone. In a free/busy component that
     * is every case, both bounds being UTC there.
     */
    private static function anEndNoLaterThanItsStart(
        Component $component,
        string $name,
        Component $within,
    ): bool {
        $bounds = self::theTwoBoundsOf($component, $name);

        if ($bounds === null) {
            return false;
        }

        if (self::standInOneFrame($bounds[0], $bounds[1])) {
            return self::canonically($bounds[1]) <= self::canonically($bounds[0]);
        }

        $start = self::theMomentOf($within, $bounds[0]);
        $end = self::theMomentOf($within, $bounds[1]);

        return $start !== null && $end !== null && $end <= $start;
    }

    /**
     * The moment a bound names, or null where this object does not say which.
     *
     * **Four answers are no moment**, and each of them is a sentence of its
     * own rather than this one's:
     *
     * - a value that is no `DATE-TIME` — a `DATE` names a day and R-TZ-04
     *   forbids making an instant of one, and two days are compared as
     *   written anyway;
     * - a floating value, which §3.3.5 binds to no zone at all: "DATE-TIME
     *   values of this type are said to be "floating" and are not bound to any
     *   time zone in particular", and §3.8.2.2 asks the two bounds to float
     *   together or not at all, which is
     *   {@see self::anEndThatFloatsUnlikeItsStart()}'s finding to make;
     * - a zone this object does not define and this library cannot name,
     *   §3.2.19 asking the file for one — "An individual "VTIMEZONE" calendar
     *   component MUST be specified for each unique "TZID" parameter value
     *   specified in the iCalendar object.";
     * - a definition that cannot be read, which is §3.6.5's finding and comes
     *   from {@see Zones::ofProperty()} as a {@see ParseError}.
     *
     * And a local time its own zone does not have is a fifth: {@see Zone}
     * answers null for the hour a zone skips, and so does this.
     *
     * **A value in no form at all never arrives**, because
     * {@see self::theTwoBoundsOf()} answers nothing where either bound is in
     * none — so reading the value here needs no guard of its own.
     */
    private static function theMomentOf(Component $within, Property $property): ?DateTimeImmutable
    {
        if (self::typeOf($property) !== self::DATE_TIME) {
            return null;
        }

        $value = DateTime::decode($property->value());

        if ($value->isUtc()) {
            return new DateTimeImmutable($value->asRead(), new DateTimeZone('UTC'));
        }

        try {
            $zone = Zones::ofProperty($within, $property);
        } catch (ParseError) {
            return null;
        }

        return $zone?->momentOf($value);
    }

    /**
     * §3.8.2.5: "When the 'DURATION' property relates to a 'DTSTART' property
     * that is specified as a DATE value, then the 'DURATION' property MUST be
     * specified as a 'dur-day' or 'dur-week' value." §3.6.1 says it of an
     * all-day event in the same words.
     *
     * **The relation is the condition.** A `DURATION` in a `VALARM` relates to
     * a `REPEAT` rather than to a start (§3.6.6), and an alarm carries no
     * `DTSTART` of its own, so this asks nothing of it.
     */
    private static function aDurationFinerThanTheDateItMeasures(Component $component): bool
    {
        $start = $component->property('DTSTART');
        $length = $component->property('DURATION');

        return $start !== null
            && $length !== null
            && self::typeOf($start) === self::DATE
            && preg_match(self::IN_WHOLE_DAYS, $length->value()) !== 1;
    }

    /**
     * What a recurrence identifier owes the series it names: two of the three
     * sentences §3.8.2.2 says of an end, about a `DTSTART` in **another**
     * component.
     *
     * > This property MUST have the same value type as the "DTSTART" property
     * > contained within the recurring component. Furthermore, this property
     * > MUST be specified as a date with local time if and only if the
     * > "DTSTART" property contained within the recurring component is
     * > specified as a date with local time.
     *
     * **And the third sentence is asked where that start is a `DATE`**: "If
     * the value of the 'DTSTART' property is a DATE type value, then the value
     * MUST be the calendar date for the recurrence instance."
     * {@see self::namesNoDayOfTheSeries()} is where the series is expanded to
     * find out, and the condition in front of it is the sentence's own.
     *
     * @return list<array{bool, string, string}>
     */
    private static function whatTheIdentifierOwesTheSeries(
        Component $component,
        Component $within,
    ): array {
        $identifier = $component->property('RECURRENCE-ID');

        if ($identifier === null) {
            return [];
        }

        $series = self::theSeriesOf($component, $within);
        $start = $series?->property('DTSTART');

        if ($series === null || $start === null) {
            return [];
        }

        return [
            [
                self::typeOf($identifier) !== self::typeOf($start),
                '/RECURRENCE-ID',
                'A RECURRENCE-ID has the same value type as the DTSTART it identifies (RFC 5545 §3.8.4.4).',
            ],
            [
                self::isALocalTime($identifier) !== self::isALocalTime($start),
                '/RECURRENCE-ID',
                'A RECURRENCE-ID is a date with local time if and only if the DTSTART it identifies is '
                . '(RFC 5545 §3.8.4.4).',
            ],
            [
                self::typeOf($start) === self::DATE && self::namesNoDayOfTheSeries($series, $identifier),
                '/RECURRENCE-ID',
                'A RECURRENCE-ID on a series of dates is the calendar date of one of its instances '
                . '(RFC 5545 §3.8.4.4).',
            ],
        ];
    }

    /**
     * Whether an identifier names a day its series never had, which is what
     * §3.8.4.4's third sentence asks of the value where the series is counted
     * in days.
     *
     * **The sentence says which day, not which form.** A reading that takes it
     * for *a* calendar date makes it repeat what the `Value Type` paragraph
     * has already said, and the memo's own next sentence stands in parallel —
     * "The DATE-TIME value is set to the time when the original recurrence
     * instance would occur" — each of the two naming which moment the value is
     * for one of the two value types. The Purpose paragraph says it a third
     * time: "The property value is the original value of the 'DTSTART'
     * property of the recurrence instance."
     *
     * **So the recurrence set is walked**, which is §3.8.5.1's paragraph and
     * {@see ExpandedSet}'s answer: the start, the rules and the `RDATE`s
     * gathered, and the `EXDATE`s taken out again. The set arrives in order,
     * so the first instance standing on the day asked about or past it
     * settles the question — what the walk costs is the instances before that
     * day, and a day before the first of them costs one.
     *
     * **And the day of an instance is the day it is written on**, whatever
     * type it was written in: an `RDATE` may name a moment where the series'
     * own start names a day, and the sentence asks for "the calendar date for
     * the recurrence instance" rather than for its own writing of it.
     *
     * 📌 **The condition is on the series' start and not on the identifier.**
     * The sentence names one value type and it is the `DTSTART`'s, so a
     * `RECURRENCE-ID:20261217` that forgot its `VALUE=DATE` is asked which day
     * it names as well — it is a calendar date in writing, whatever it
     * declares, and the three sentences such a value breaks about its form are
     * reported beside this one. Where its day is one the series has, this
     * sentence says nothing of it.
     *
     * 📌 **And nothing is said where the set cannot be had.** A value in no
     * form at all is the grammar's finding, a rule in none is §3.3.10's, and
     * a rule that does not go with its start has a set §3.8.5.3 calls
     * "undefined" — there is no day to be missing from any of the three.
     * R-CAL-08's hard limit is the fourth: a walk stopped short of the day has
     * seen nothing to report.
     */
    private static function namesNoDayOfTheSeries(Component $series, Property $identifier): bool
    {
        try {
            $day = Date::decode($identifier->value())->encode();
        } catch (ParseError) {
            return false;
        }

        try {
            foreach (ExpandedSet::of($series)->instances() as $instance) {
                // A written value begins with the calendar date it is on,
                // §3.3.5's grammar being `date-time  = date "T" time`.
                $reached = substr($instance->encode(), 0, 8);

                // The set arrives in order, so the first instance standing on
                // the day or past it settles the question.
                if ($reached >= $day) {
                    return $reached !== $day;
                }
            }
        } catch (ParseError | TooManyIterations) {
            return false;
        }

        return true;
    }

    /**
     * The component this one is an instance of: the one beside it carrying the
     * same `UID` and no identifier of its own.
     *
     * RFC 4791 §4.1 gives the two words — a "master" recurring component
     * "does not contain any RECURRENCE-ID property" where an overridden
     * instance does — and §3.8.4.4 pairs the two by the `UID`, the property
     * being "used in conjunction with the "UID" and "SEQUENCE" properties to
     * identify a specific instance of a recurring "VEVENT", "VTODO", or
     * "VJOURNAL" calendar component".
     *
     * 📌 **A component with no `UID` is paired with nothing.** A missing
     * `UID` is §3.6.1's finding, and reading every component without one as
     * an instance of every other would make a second fault out of the first.
     */
    private static function theSeriesOf(Component $component, Component $within): ?Component
    {
        $uid = $component->property('UID')?->value();

        if ($uid === null) {
            return null;
        }

        foreach ($within->components() as $beside) {
            if ($beside->property('UID')?->value() === $uid && $beside->property('RECURRENCE-ID') === null) {
                return $beside;
            }
        }

        return null;
    }

    /**
     * The two bounds of a component where both are there and both can be read,
     * and nothing where one of them is missing or in no form this memo gives:
     * a comparison needs two values to compare, and what a `DATE-TIME` looks
     * like is §3.3.5's sentence rather than one of these.
     *
     * @return array{Property, Property}|null
     */
    private static function theTwoBoundsOf(Component $component, string $name): ?array
    {
        $start = $component->property('DTSTART');
        $end = $component->property($name);

        if ($start === null || $end === null) {
            return null;
        }

        if (self::canonically($start) === null || self::canonically($end) === null) {
            return null;
        }

        return [$start, $end];
    }

    /**
     * Whether two written values stand in one frame, so that which is later
     * needs nothing from outside the file: the same value type, and the same
     * answer to where they stand.
     */
    private static function standInOneFrame(Property $start, Property $end): bool
    {
        return self::typeOf($start) === self::typeOf($end)
            && self::frameOf($start) === self::frameOf($end);
    }

    /**
     * Whether a property is specified as a date with local time: §3.3.5's first
     * form, a `DATE-TIME` with neither a `Z` nor a zone to read it in.
     */
    private static function isALocalTime(Property $property): bool
    {
        return self::typeOf($property) === self::DATE_TIME && self::frameOf($property) === '';
    }

    /**
     * Where a written value says it stands: `Z` where the value fixes itself to
     * UTC, otherwise the zone a `TZID` names, and nothing at all where it names
     * none — which for a `DATE-TIME` is §3.3.5's first form.
     *
     * **The `Z` is asked first and the parameter second**, because §3.3.5 says
     * the parameter may not be there at all beside one: "The 'TZID' property
     * parameter MUST NOT be applied to DATE-TIME properties whose time values
     * are specified in UTC." A value that carries both says where it stands
     * twice, and the half the memo admits is the half that is read.
     */
    private static function frameOf(Property $property): string
    {
        return str_ends_with($property->value(), 'Z')
            ? 'Z'
            : $property->parameter('TZID')?->value() ?? '';
    }

    /**
     * The value type a property declares: what its `VALUE` parameter says
     * (§3.2.20), read whatever its spelling because §3.1 has it that "property
     * parameter values are case-insensitive", and otherwise the default.
     *
     * **Which default is the caller's to name**, because the memo gives each
     * property its own: §3.8.2.2's "The default value type is DATE-TIME." for
     * the properties that carry a moment, which is the one asked for here
     * where nobody says otherwise, and §3.8.6.3's "The default value type is
     * DURATION." for a trigger.
     */
    private static function typeOf(Property $property, string $byDefault = self::DATE_TIME): string
    {
        return strtoupper($property->parameter('VALUE')?->value() ?? $byDefault);
    }

    /**
     * A written value in the one spelling its declared type has, so that two of
     * them in one frame can be compared as they stand — both forms count
     * upwards from the year — or nothing where it is in no spelling at all.
     */
    private static function canonically(Property $property): ?string
    {
        try {
            return self::typeOf($property) === self::DATE
                ? Date::decode($property->value())->encode()
                : DateTime::decode($property->value())->encode();
        } catch (ParseError) {
            return null;
        }
    }

    /**
     * RFC 6350 §6.2.1 and §6.7.9, and §3.3's grammar for what a vCard holds.
     *
     * @return list<Finding>
     */
    private static function cardRules(Component $card): array
    {
        $rules = self::CARDS[$card->property('VERSION')?->value() ?? ''] ?? self::ANY_CARD;
        $findings = [];

        foreach (['FN', ...$rules['required']] as $name) {
            if ($card->property($name) !== null) {
                continue;
            }

            $findings[] = new Finding(Severity::Error, $card->name() . '/' . $name, self::MANDATORY[$name]);
        }

        $findings = [...$findings, ...self::versionOf($card, $rules['versionIsPinned'])];

        foreach ($rules['countedBy'] as $name => $section) {
            $findings = [...$findings, ...self::onceAtMostInACard($card, $name, $section)];
        }

        if ($rules['kindGovernsMember']) {
            $findings = [...$findings, ...self::memberOnlyInAGroup($card)];
        }

        if ($rules['placesPid']) {
            $findings = [...$findings, ...self::identifiersArePlaced($card)];
        }

        if ($rules['mapsPidSources']) {
            $findings = [...$findings, ...self::pidSourcesAreMapped($card)];
        }

        if ($rules['profileIsVcard']) {
            $findings = [...$findings, ...self::profileSaysVcard($card)];
        }

        foreach ($card->components() as $component) {
            $findings[] = new Finding(
                Severity::Error,
                $card->name() . '/' . $component->name(),
                'A vCard holds content lines and no components (RFC 6350 §3.3).',
            );
        }

        return $findings;
    }

    /**
     * RFC 2426 §2.1.3: "If the PROFILE type is present, then its value MUST be
     * "VCARD"."
     *
     * **Matched whatever its spelling**, which three places say and none of
     * them contradicts. §4's grammar says it outright under `;For
     * name="PROFILE"` — "; Value MUST be the case insensitive value "VCARD" —
     * quoted here with the memo's own missing closing quote and all, because
     * that is where the line stops. RFC 2425 §6.3 says what kind of value it
     * is, "Type valuetype: A profile name", and §5.4 says how one of those is
     * matched: "Profile names are case insensitive (i.e., the profile name
     * "vCard" is the same as "VCARD" and "vcard" and "vcArD")." And §6.3's own
     * example prints one of those four: `PROFILE:vCard`.
     *
     * 📌 **Whitespace is not spelling.** §5.4 writes a profile name as
     * `x-name / iana-token` and neither production admits a `WSP`, while §4's
     * `value = *VALUE-CHAR` with `VALUE-CHAR = WSP / VCHAR / NON-ASCII` makes
     * the space part of the value rather than something to drop. So ` VCARD`
     * is a value with room in it and not a spelling of this one.
     *
     * **The literal is the one {@see self::CARD} already holds**, and the memo
     * is why rather than the coincidence of two strings: RFC 2425 gives
     * `PROFILE` (§6.3), `BEGIN` (§6.4) and `END` (§6.5) the same kind of value,
     * a profile name, and `BEGIN:VCARD` carries this very one.
     *
     * **The property is found whatever its name is spelled like**, which
     * {@see Component::properties()} answers for with `strcasecmp`; the path a
     * finding carries spells the property as this rule names it, because the
     * rule is what the reader has to look up, and spells the card as the file
     * did.
     *
     * 📌 **Each line is judged on its own**, the sentence being about a value
     * rather than about the card: where two of them name something else, two
     * lines have to change, and each finding names the value it found. How
     * many there may be is not asked, RFC 2426 writing no cardinality
     * notation anywhere.
     *
     * @return list<Finding>
     */
    private static function profileSaysVcard(Component $card): array
    {
        $findings = [];

        foreach ($card->properties('PROFILE') as $profile) {
            if (strcasecmp($profile->value(), self::CARD) === 0) {
                continue;
            }

            $findings[] = new Finding(
                Severity::Error,
                $card->name() . '/PROFILE',
                sprintf(
                    'A PROFILE on a vCard names "%s" (RFC 2426 §2.1.3), and this one names "%s".',
                    self::CARD,
                    $profile->value(),
                ),
            );
        }

        return $findings;
    }

    /**
     * RFC 6350 §6.7.9: "This property MUST be present in the vCard object,
     * and it must appear immediately after BEGIN:VCARD."
     *
     * **And the same section says how hard to be about it**: "Note that
     * earlier versions of vCard allowed this property to be placed anywhere
     * in the vCard object, or even to be absent." A card without one is an
     * old card rather than a broken one — and which version it was written in
     * is exactly what nobody else can supply. Out of place, though, has one
     * right place to go.
     *
     * **The value is not judged here**, because §6.7.9 makes that conditional
     * on the very thing it would be judging: "The value MUST be '4.0' **if
     * the vCard corresponds to this specification**." A card saying `3.0` is
     * an RFC 2426 card, and telling it to be a 4.0 one would be telling it to
     * be a different document.
     *
     * 📌 **Both of those are asked only where §6.7.9 is the memo in
     * force**, which {@see self::CARDS} decides: a 3.0 card naming its
     * version twice breaks no sentence of RFC 2426, and refusing it would
     * refuse valid vCard data. A missing one is asked of every card, because
     * the sentence that excuses it is about every earlier version.
     *
     * @return list<Finding>
     */
    private static function versionOf(Component $card, bool $isPinned): array
    {
        $versions = $card->properties('VERSION');
        $version = $versions[0] ?? null;

        if ($version === null) {
            return [new Finding(
                Severity::Warning,
                $card->name() . '/VERSION',
                'A vCard of this specification has a VERSION (RFC 6350 §6.7.9); earlier ones were allowed none.',
            )];
        }

        // §6.7.9 gives VERSION a cardinality of 1, and the table in §3.3 that
        // defines the notation reads it as "Exactly one instance per vCard
        // MUST be present".
        if ($isPinned && count($versions) > 1) {
            return [new Finding(
                Severity::Error,
                $card->name() . '/VERSION',
                sprintf('VERSION MUST be present exactly once (RFC 6350 §6.7.9), and is here %d times.', count($versions)),
            )];
        }

        // RFC 6350 §3.3 writes "; VERSION MUST come immediately after
        // BEGIN:VCARD" into 4.0's grammar; RFC 2426 §4 puts `1*(contentline)`
        // after the `BEGIN` and says nothing about which of them comes first.
        //
        // "Immediately after BEGIN:VCARD" is the first child and nothing
        // else, so the one the card holds first is the one that is in place.
        if (!$isPinned || ($card->children()[0] ?? null) === $version) {
            return [];
        }

        return [new Finding(
            Severity::Repair,
            $card->name() . '/VERSION',
            'VERSION must appear immediately after BEGIN:VCARD (RFC 6350 §6.7.9).',
        )];
    }

    /**
     * A vCard property RFC 6350 §3.3 gives cardinality `*1`.
     *
     * Separate from {@see self::atMostOnce()}, which counts content lines,
     * because a vCard counts something else: §5.4 makes several lines one
     * property. {@see self::logicalInstances()} carries that.
     *
     * @param string $section Where the memo gives this property its
     *                        cardinality, so the message can say so
     *
     * @return list<Finding>
     */
    private static function onceAtMostInACard(Component $card, string $name, string $section): array
    {
        $found = self::logicalInstances($card, $name);

        if ($found < 2) {
            return [];
        }

        return [new Finding(
            Severity::Error,
            $card->name() . '/' . $name,
            sprintf(
                '%s is allowed at most once per vCard (RFC 6350 §%s), and this card has %d of it.',
                $name,
                $section,
                $found,
            ),
        )];
    }

    /**
     * Where a `PID` stands, and what it says.
     *
     * **RFC 6350 §5.5 gives the parameter two rules and one permission.**
     * The permission — "It MAY appear more than once in a given property" —
     * asks nothing of anybody. The rules are "It MUST NOT appear on
     * properties that may have only one instance per vCard" and "Its value
     * is either a single small positive integer or a pair of small positive
     * integers separated by a dot", which the section writes again as
     * grammar: `pid-param = "PID=" pid-value *("," pid-value)` with
     * `pid-value = 1*DIGIT ["." 1*DIGIT]`.
     *
     * 📌 **Which properties "may have only one instance" is a cardinality,
     * not a list.** §5.5 names none of them; §3.3's table names the two
     * cardinalities that mean one, and {@see self::ONE_INSTANCE_ONLY} holds
     * what the sections then give.
     *
     * 📌 **`CLIENTPIDMAP` is not among them**, its cardinality being `*`.
     * What keeps a `PID` off that property is §6.7.7's own special
     * exception, asked in {@see self::pidSourcesAreMapped()}, so this rule
     * says nothing about it and the fault is reported once.
     *
     * @return list<Finding>
     */
    private static function identifiersArePlaced(Component $card): array
    {
        $findings = [];

        foreach ($card->properties() as $property) {
            $pid = $property->parameter('PID');

            if ($pid === null) {
                continue;
            }

            $where = $card->name() . '/' . $property->name() . ';PID';
            $section = self::oneInstanceOnly($property->name());

            if ($section !== null) {
                $findings[] = new Finding(
                    Severity::Error,
                    $where,
                    sprintf(
                        'A PID tells one instance of a property from another (RFC 6350 §5.5), '
                            . 'and a vCard may have only one %s (§%s).',
                        $property->name(),
                        $section,
                    ),
                );
            }

            $findings = [...$findings, ...self::identifiersIn($pid, $where)];
        }

        return $findings;
    }

    /**
     * Every value of one `PID`, against the shape §5.5 gives a `pid-value`.
     *
     * 📌 **Only the first field is asked here.** A `pid-value` has two and
     * §6.7.7 answers for the second, which it defines — "the source
     * identifier is the second field in a PID parameter instance" — and
     * holds to the same strictly positive integer in
     * {@see self::sourcesWithNoMap()}. Asking both halves in both places
     * would report one fault twice, and a list of findings that says a thing
     * twice is worth less than one that says it once.
     *
     * 📌 **A `PID` with no value at all is one fault, not none.** §5.5's
     * grammar asks for one value before it allows any more —
     * `"PID=" pid-value *("," pid-value)` — and a parameter written bare, as
     * {@see Parameter} keeps it for vCard 2.1's sake, says nothing about
     * which instance it means.
     *
     * 📌 **"Small" is not held, and cannot be.** §5.5 asks for "a single
     * small positive integer", and §6.7.7 calls its own first field "a small
     * integer", but neither names a bound and the grammar both sections
     * write is `1*DIGIT` with no length in it. A refusal needs a number to
     * refuse at, and inventing one would refuse a card this memo admits.
     * The word reads as advice to whoever writes a `PID` rather than a rule
     * for whoever reads one.
     *
     * @return list<Finding>
     */
    private static function identifiersIn(Parameter $pid, string $where): array
    {
        if ($pid->values() === []) {
            return [new Finding(
                Severity::Error,
                $where,
                'A PID carries at least one value (RFC 6350 §5.5), and this one carries none.',
            )];
        }

        $findings = [];

        foreach ($pid->values() as $value) {
            $dot = strpos($value, '.');
            $instance = $dot === false ? $value : substr($value, 0, $dot);

            if (self::anIdentifier($instance) !== null) {
                continue;
            }

            $findings[] = new Finding(
                Severity::Error,
                $where,
                sprintf(
                    'A PID value is a strictly positive integer, with a source identifier after '
                        . 'a dot where there is one (RFC 6350 §5.5), and this one is "%s".',
                    $value,
                ),
            );
        }

        return $findings;
    }

    /**
     * The section giving a property its one instance, or null where a vCard
     * may have more than one of it.
     *
     * **The name is matched whatever its spelling**, RFC 6350 §3.3: "Property
     * names and parameter names are case-insensitive (e.g., the property name
     * 'fn' is the same as 'FN' and 'Fn')."
     *
     * @return string|null The section of RFC 6350, without the `§`
     */
    private static function oneInstanceOnly(string $name): ?string
    {
        foreach (self::ONE_INSTANCE_ONLY as $once => $section) {
            if (strcasecmp($once, $name) === 0) {
                return $section;
            }
        }

        return null;
    }

    /**
     * The maps a card carries, and the identifiers that need one.
     *
     * **RFC 6350 §6.7.7 gives `CLIENTPIDMAP` a shape and three rules.** The
     * shape is its ABNF — `CLIENTPIDMAP-value = 1*DIGIT ";" URI` — and the
     * section writes it out again in words: "A semicolon-separated pair of
     * values. The first field is a small integer corresponding to the second
     * field of a PID parameter instance. The second field is a URI."
     *
     * The rules are "Each distinct source identifier present in a vCard MUST
     * have an associated CLIENTPIDMAP", "PID source identifiers MUST be
     * strictly positive. Zero is not allowed", and "As a special exception,
     * the PID parameter MUST NOT be applied to this property".
     *
     * 📌 **Only the first semicolon divides the pair.** A URI may hold one
     * of its own — `tel:+1-555-555-5555;ext=3` is a single URI — and the
     * grammar names one separator rather than a list of fields.
     *
     * 📌 **Whether that second field is a well-formed URI is not asked**,
     * here or anywhere else in this library: {@see Value\Uri} carries a
     * reference through as written, and RFC 5545 §3.3.13's MUST about the
     * generic syntax is a standing silence rather than this section's
     * business. What is asked is that the field is there — an empty string
     * is no URI under any reading, and that much needs no parser.
     *
     * 📌 **§5.5's own rules are not asked here.** Where a `PID` may appear
     * at all, and what the first field of its value may say, are that
     * section's and {@see self::identifiersArePlaced()}'s; what is asked
     * here is only what §6.7.7 says about the identifier it maps.
     *
     * @return list<Finding>
     */
    private static function pidSourcesAreMapped(Component $card): array
    {
        $findings = [];
        $mapped = [];

        foreach ($card->properties('CLIENTPIDMAP') as $map) {
            if ($map->parameter('PID') !== null) {
                $findings[] = new Finding(
                    Severity::Error,
                    $card->name() . '/CLIENTPIDMAP;PID',
                    'A PID is not applied to CLIENTPIDMAP (RFC 6350 §6.7.7), '
                        . 'which calls that out as a special exception.',
                );
            }

            $pair = explode(';', $map->value(), 2);
            $first = self::anIdentifier($pair[0]);

            if ($first === null || ($pair[1] ?? '') === '') {
                $findings[] = new Finding(
                    Severity::Error,
                    $card->name() . '/CLIENTPIDMAP',
                    sprintf(
                        'CLIENTPIDMAP is a strictly positive integer, a semicolon and a URI '
                            . '(RFC 6350 §6.7.7), and this one is "%s".',
                        $map->value(),
                    ),
                );

                continue;
            }

            $mapped[] = $first;
        }

        return [...$findings, ...self::sourcesWithNoMap($card, $mapped)];
    }

    /**
     * The source identifiers a card uses, against the maps it carries.
     *
     * **A source identifier is the second field of a `PID`**, which §6.7.7
     * says in a parenthesis of its own: "the source identifier is the second
     * field in a PID parameter instance". §5.5's
     * `pid-value = 1*DIGIT ["." 1*DIGIT]` makes that field optional, so a
     * `PID=3` names no source and asks for no map.
     *
     * 📌 **An identifier is the number it is, not the text it was written
     * as.** §6.7.7 calls the first field of the map "a small integer", and
     * `1*DIGIT` admits `01` as readily as `1`, so the two are one
     * identifier.
     *
     * **One finding per distinct identifier**, which is the word the MUST
     * uses: three properties sharing one unmapped source are one missing
     * map.
     *
     * @param list<int> $mapped Every identifier the card maps
     *
     * @return list<Finding>
     */
    private static function sourcesWithNoMap(Component $card, array $mapped): array
    {
        $findings = [];
        $missing = [];

        foreach ($card->properties() as $property) {
            foreach ($property->parameter('PID')?->values() ?? [] as $value) {
                $dot = strpos($value, '.');

                if ($dot === false) {
                    continue;
                }

                $written = substr($value, $dot + 1);
                $source = self::anIdentifier($written);

                if ($source === null) {
                    $findings[] = new Finding(
                        Severity::Error,
                        $card->name() . '/' . $property->name() . ';PID',
                        sprintf(
                            'A PID source identifier is a strictly positive integer '
                                . '(RFC 6350 §6.7.7), and this one is "%s".',
                            $written,
                        ),
                    );

                    continue;
                }

                if (!in_array($source, $mapped, true) && !in_array($source, $missing, true)) {
                    $missing[] = $source;
                }
            }
        }

        foreach ($missing as $source) {
            $findings[] = new Finding(
                Severity::Error,
                $card->name() . '/CLIENTPIDMAP',
                sprintf(
                    'A PID source identifier has a CLIENTPIDMAP of its own (RFC 6350 §6.7.7), '
                        . 'and "%d" has none.',
                    $source,
                ),
            );
        }

        return $findings;
    }

    /**
     * One `1*DIGIT` identifier, as the number it names, or null where the
     * text is none.
     *
     * **RFC 6350 §6.7.7 forbids the one number the grammar would allow**:
     * "PID source identifiers MUST be strictly positive. Zero is not
     * allowed." Everything else that is not `1*DIGIT` fails the same way,
     * and for the same reason — what is not a number is not a positive one.
     *
     * **Both fields of a `pid-value` are read through here**, the second by
     * {@see self::sourcesWithNoMap()} on the sentence above and the first by
     * {@see self::identifiersIn()} on §5.5's own: "Its value is either a
     * single small positive integer or a pair of small positive integers
     * separated by a dot." Two sections, one answer — and §6.7.7's first
     * field, "a small integer corresponding to the second field of a PID
     * parameter instance", reads the same way again.
     */
    private static function anIdentifier(string $written): ?int
    {
        if (!ctype_digit($written)) {
            return null;
        }

        $read = (int) $written;

        return $read === 0 ? null : $read;
    }

    /**
     * A `MEMBER` on a card that is no group.
     *
     * **RFC 6350 §6.6.5 says it in one sentence**: "This property MUST NOT
     * be present unless the value of the KIND property is 'group'." §6.1.4
     * says it from the other side, and twice over — "An organization vCard
     * will not (in fact, MUST NOT) contain MEMBER properties".
     *
     * **An absent `KIND` is not an open question.** §6.1.4: "If this
     * property is absent, 'individual' MUST be assumed as the default." So a
     * card with members and no kind is an individual with members, which is
     * the thing forbidden.
     *
     * 📌 **A kind this memo does not define carries its members**, which is
     * where §6.1.4 pulls against §6.6.5 and settles it itself. Read alone,
     * its "SHOULD act in a neutral way, which usually means treating the
     * vCard as though its kind were 'individual'" would make `KIND:X-TEAM`
     * plus a `MEMBER` a refusal. The next sentence is the one that decides:
     * "The presence of MEMBER properties MAY, however, be taken as an
     * indication that the unknown kind is an extension of 'group'." An
     * explicit permission for the case in hand outweighs a `SHOULD` about
     * what "usually" happens.
     *
     * 📌 **The reading this rejects** is to refuse such a card: §10.3.4
     * exists so that new kinds can be registered, and a store that refused
     * every group-like kind until it had read the registration would make
     * the registry useless.
     *
     * **One finding, however many members.** The card breaks the rule once,
     * by being the kind it is.
     *
     * @return list<Finding>
     */
    private static function memberOnlyInAGroup(Component $card): array
    {
        if ($card->property('MEMBER') === null) {
            return [];
        }

        $said = $card->property('KIND')?->value();
        $kind = $said ?? 'individual';

        if (strcasecmp($kind, 'group') === 0 || !self::amongThem(self::KINDS, $kind)) {
            return [];
        }

        return [new Finding(
            Severity::Error,
            $card->name() . '/MEMBER',
            sprintf(
                'MEMBER is present only on a card whose KIND is "group" (RFC 6350 §6.6.5), '
                    . 'and this one is "%s"%s.',
                $kind,
                $said === null ? ', which is what a card saying no KIND is' : '',
            ),
        )];
    }

    /**
     * How many logical properties of a name a card carries.
     *
     * **RFC 6350 §5.4 says what an instance is**, and it is not a content
     * line: "Property instances having the same ALTID parameter value count
     * as 1 toward cardinality." Two `N` lines tagged `ALTID=1` are two
     * renderings of one name — that section's own first example — and the
     * same paragraph forbids the other reading: "Property instances without
     * the ALTID parameter MUST NOT be considered an alternative
     * representation of any other property instance." So an untagged line
     * counts on its own, every time.
     *
     * 📌 **A tag written with no value is no tag.** §5.4 gives the parameter
     * one job — "Its sole purpose is to be compared for equality against
     * other ALTID parameter values" — and a parameter with no value has
     * nothing to compare. {@see Parameter::value()} answers null for both
     * cases alike, so the two meet here without a branch between them.
     */
    private static function logicalInstances(Component $card, string $name): int
    {
        $alone = 0;
        $tagged = [];

        foreach ($card->properties($name) as $property) {
            $tag = $property->parameter(self::ALTID)?->value();

            if ($tag === null) {
                ++$alone;

                continue;
            }

            if (!self::amongThem($tagged, $tag)) {
                $tagged[] = $tag;
            }
        }

        return $alone + count($tagged);
    }

    /**
     * Whether a value is one of a list of them, whatever its spelling.
     *
     * **Each caller has its own reason for ignoring case**, and both reasons
     * end in the same comparison. For an `ALTID`
     * ({@see self::logicalInstances()}) it is §3.3 deciding where §5.4 is
     * silent: "Parameter values that are not explicitly defined as being
     * case-sensitive are case-insensitive", and §5.4's "an opaque string"
     * is no such definition. For a `KIND` ({@see self::KINDS}) it is RFC 5234
     * §2.3 on the ABNF literals §6.1.4 writes the four values as: "ABNF
     * strings are case insensitive".
     *
     * @param list<string> $these
     */
    private static function amongThem(array $these, string $one): bool
    {
        foreach ($these as $each) {
            if (strcasecmp($each, $one) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * A property a specification allows at most once.
     *
     * The severity carries whether the specification said MUST NOT or SHOULD
     * NOT, which is what {@see Severity} is for, so one message serves both.
     *
     * @return list<Finding>
     */
    private static function atMostOnce(
        Component $component,
        string $name,
        Severity $whenRepeated,
        string $where,
    ): array {
        $found = count($component->properties($name));

        if ($found < 2) {
            return [];
        }

        return [new Finding(
            $whenRepeated,
            $where . '/' . $name,
            sprintf('%s is specified at most once, and is here %d times.', $name, $found),
        )];
    }

    /**
     * A property a specification says MUST be there once.
     *
     * @return list<Finding>
     */
    private static function exactlyOnce(
        Component $component,
        string $name,
        Severity $whenMissing,
        string $where,
    ): array {
        $found = count($component->properties($name));

        if ($found === 1) {
            return [];
        }

        return [new Finding(
            $found === 0 ? $whenMissing : Severity::Error,
            $where . '/' . $name,
            sprintf('%s MUST be specified once, and is here %d times.', $name, $found),
        )];
    }
}
