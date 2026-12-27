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

namespace DavServices\CalDav\Filter;

use DavServices\CalDav\Moments;
use DavServices\CalDav\TimeRange;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\VObject\Component;
use DavServices\VObject\ParseError;
use DavServices\VObject\Recur\Instance;
use DavServices\VObject\Recur\Iterator;
use DavServices\VObject\Recur\ObjectSet;
use DavServices\VObject\Recur\TooManyIterations;
use DavServices\Xml\Element;

/**
 * A condition on a component, and on everything inside it (RFC 4791 §9.7.1).
 *
 *     <!ELEMENT comp-filter (is-not-defined | (time-range?,
 *                            prop-filter*, comp-filter*))>
 *     <!ATTLIST comp-filter name CDATA #REQUIRED>
 *
 * §9.7.1 states when it holds:
 *
 * > A CALDAV:comp-filter is said to match if:
 * >
 * > *  The CALDAV:comp-filter XML element is empty and the calendar object or
 * >    calendar component type specified by the "name" attribute exists in the
 * >    current scope;
 * >
 * > or:
 * >
 * > *  The CALDAV:comp-filter XML element contains a CALDAV:is-not-defined XML
 * >    element and the calendar object or calendar component type specified by
 * >    the "name" attribute does not exist in the current scope;
 * >
 * > or:
 * >
 * > *  The CALDAV:comp-filter XML element contains a CALDAV:time-range XML
 * >    element and at least one recurrence instance in the targeted calendar
 * >    component is scheduled to overlap the specified time range, and all
 * >    specified CALDAV:prop-filter and CALDAV:comp-filter child XML elements
 * >    also match the targeted calendar component;
 * >
 * > or:
 * >
 * > *  The CALDAV:comp-filter XML element only contains CALDAV:prop-filter and
 * >    CALDAV:comp-filter child XML elements that all match the targeted
 * >    calendar component.
 *
 * ## The scope is what makes it recursive
 *
 * > The scope of the CALDAV:comp-filter XML element is the calendar object
 * > when used as a child of the CALDAV:filter XML element. The scope of the
 * > CALDAV:comp-filter XML element is the enclosing calendar component when
 * > used as a child of another CALDAV:comp-filter XML element.
 *
 * Two sentences, two ways in: {@see holdsTheObject()} asks the name of the
 * object itself, and the filters inside it ask it of the components of
 * whatever matched. So a client sends `VCALENDAR` at the top and reaches an
 * alarm in three steps, as deep as it likes (R-CAL-10).
 *
 * ## "The targeted calendar component" is one component
 *
 * One component has to satisfy the whole condition. An object holding an event
 * with the right summary and another event in the right week does not match a
 * filter asking for both — the bullets ask about "the targeted calendar
 * component", and two components are two answers rather than half of one
 * each.
 *
 * **And all of the children, not any of them.** RFC 4791 gives a
 * `comp-filter` no `test` attribute — that is RFC 6352 §10.5's addition for
 * cards — so there is no asking for any of several.
 *
 * ## "At least one recurrence instance" means the series, not the master
 *
 * A weekly meeting written in January is in a range in March, because one of
 * its instances is. A filter that asked only the component as written would
 * tell a client its recurring appointment does not exist.
 *
 * **The range is moved rather than the instance rebuilt.** Asking whether a
 * range overlaps an instance that begins Δ after its component is the same as
 * asking whether the range moved back by Δ overlaps that component — so
 * §9.9's tables are used exactly as they stand, and writing out an instance is
 * left to the chunk that is about writing them (`CALDAV:expand`, §9.6.5,
 * R-CAL-14). An override brings its own component and its own start, so its Δ
 * is nothing and the range is asked as it is.
 *
 * **A series this library cannot expand is asked as it stands.** An `RRULE`
 * nobody can read is invalid iCalendar, which `CALDAV:valid-calendar-data`
 * refuses on the way in — and a filter that fell over on one such object would
 * answer nothing about the rest of the calendar. The same goes for a series
 * that runs past R-RRULE-04's hard limit.
 *
 * **And since the ceiling comes in from outside, that first sentence holds
 * whatever a deployment set it to.** R-CAL-08 has the figure configurable, so
 * the number this spends is the one
 * {@see \DavServices\CalDav\Report\CalendarQuery} read off its
 * {@see \DavServices\CalDav\Limits} — which is the same number
 * {@see \DavServices\CalDav\Limits::mustNotRunOn()} refuses a resource over.
 * A resource this server kept therefore walks to its end here, and the
 * `TooManyIterations` arm of the `catch` is for what got in another way.
 * While the ceiling was a constant that was only true of the default.
 *
 * ## A nesting iCalendar has not got is refused
 *
 * §7.8 gives the case as its first example of an invalid filter: "a
 * CALDAV:filter cannot nest a <C:comp name='VEVENT'> element in a <C:comp
 * name='VTODO'> element." Such a filter asks about a component that cannot
 * exist, and "nothing matched" would let a client's typo look like an empty
 * calendar — so it is refused with `CALDAV:valid-filter` where it is read, by
 * {@see nestedIn()} against RFC 5545 §3.6's own content models.
 *
 * **The outermost filter's own name is not judged that way.** §9.7.1 scopes it
 * to the calendar object, so a client that sent `VEVENT` there has asked
 * whether the object is one — a question with an answer, which is no, rather
 * than a nesting the grammar rules out. The memo gives two examples of an
 * invalid filter and this is neither.
 */
final readonly class CompFilter
{
    public const NAME = '{urn:ietf:params:xml:ns:caldav}comp-filter';

    /**
     * What RFC 5545 §3.6 writes inside a component, by component.
     *
     * **A filter that nests a component where the grammar puts none describes
     * something that cannot exist**, which is §7.8's first example of an
     * invalid filter: "a CALDAV:filter cannot nest a <C:comp name='VEVENT'>
     * element in a <C:comp name='VTODO'> element". §3.4's `icalbody` holds the
     * five a calendar object is made of, `eventc` and `todoc` hold `alarmc`,
     * and `timezonec` holds `standardc` and `daylightc`. Nothing else in §3.6
     * holds a component at all, and the empty lists say so rather than leaving
     * a reader to infer it from an absence.
     *
     * **A name this table has not got is not judged.** §3.4 makes `iana-comp`
     * and `x-comp` part of a calendar object and says nothing about what
     * either holds, so refusing a filter about one would be this library
     * guessing at somebody else's extension — and §7.8 is about a filter that
     * cannot be, not one nobody here knows.
     *
     * @var array<string, list<string>>
     */
    private const HOLDS = [
        'VCALENDAR' => ['VEVENT', 'VTODO', 'VJOURNAL', 'VFREEBUSY', 'VTIMEZONE'],
        'VEVENT' => ['VALARM'],
        'VTODO' => ['VALARM'],
        'VJOURNAL' => [],
        'VFREEBUSY' => [],
        'VTIMEZONE' => ['STANDARD', 'DAYLIGHT'],
        'VALARM' => [],
        'STANDARD' => [],
        'DAYLIGHT' => [],
    ];

    /**
     * @param list<PropFilter> $props
     * @param list<self> $comps
     * @param bool $everyUndatedEvent RFC 6638 §2.3's rule for a scheduling
     *                                Inbox collection; see
     *                                {@see self::isAnUndatedEvent()}
     * @param int $iterations R-CAL-08's hard ceiling on one expansion, which
     *                        {@see self::anInstanceOverlaps()} spends walking
     *                        a series. Carried on the filter rather than
     *                        handed in at the question, because it is a
     *                        property of the deployment and not of the
     *                        object asked about: the body a client sends
     *                        cannot name it, and
     *                        {@see \DavServices\CalDav\Report\CalendarQuery}
     *                        reads it off the
     *                        {@see \DavServices\CalDav\Limits} it was built
     *                        with
     */
    private function __construct(
        private string $name,
        private ?TimeRange $range,
        private array $props,
        private array $comps,
        private bool $mustBeAbsent,
        private bool $everyUndatedEvent,
        private int $iterations,
    ) {
    }

    /**
     * @param bool $everyUndatedEvent Whether RFC 6638 §2.3's rule applies,
     *                                which is a property of the collection
     *                                the report targets rather than of the
     *                                element: it is handed down from
     *                                {@see \DavServices\CalDav\Report\CalendarQuery}
     * @param int $iterations R-CAL-08's hard ceiling on one expansion, handed
     *                        down the same way and for the same reason: the
     *                        number is the deployment's, not the body's
     *
     * @throws BadRequest If the `name` attribute is missing, or the children
     *                    the DTD names are not what it admits in the order it
     *                    writes them. One the DTD does not name is read past,
     *                    which is RFC 4918 §17's MUST
     * @throws Forbidden If a nested filter is about a component RFC 5545 puts
     *                   nowhere inside this one (§7.8's `CALDAV:valid-filter`)
     */
    public static function of(
        Element $element,
        bool $everyUndatedEvent = false,
        int $iterations = Iterator::ITERATIONS,
    ): self {
        $name = $element->attribute('name') ?? throw new BadRequest(
            'A CALDAV:comp-filter says which component it is about: RFC 4791 §9.7.1 makes "name" #REQUIRED.',
        );

        // **Both halves of the choice are asked for by name**, because RFC
        // 4918 §17 — which RFC 4791 §1.2 binds this memo's readers to — has
        // it that an element this production does not know is "not there".
        // A choice spells no sequence, so where the half it does know stands
        // among the rest says nothing about it either. What the two halves
        // say together is still judged afterwards: RFC 2518 Appendix 3,
        // "There is no kindness in accepting illegal combinations of XML
        // elements."
        $absent = $element->theOnlyOneOf(ParamFilter::NOT_DEFINED);
        $children = $element->everyOneOf(TimeRange::NAME, PropFilter::NAME, self::NAME);

        if ($absent !== null) {
            if ($children !== []) {
                throw new BadRequest(
                    'A CALDAV:comp-filter with an is-not-defined carries nothing else: RFC 4791 §9.7.1 makes it a choice.',
                );
            }

            return new self($name, null, [], [], true, $everyUndatedEvent, $iterations);
        }

        $range = null;
        $props = [];
        $comps = [];

        foreach ($children as $child) {
            if ($child->name() === TimeRange::NAME) {
                $range = self::theOnlyRange($range, $child, $props, $comps);
            } elseif ($child->name() === PropFilter::NAME) {
                $props[] = self::aPropFilter($child, $comps);
            } else {
                $comps[] = self::nestedIn($name, $child, $everyUndatedEvent, $iterations);
            }
        }

        return new self($name, $range, $props, $comps, false, $everyUndatedEvent, $iterations);
    }

    /**
     * One nested filter, where a component of that kind can be there at all.
     *
     * The names are compared without regard to case, as RFC 5545 §3.1 and
     * RFC 5234 §2.3 ask, and the refusal quotes what the client wrote.
     *
     * @param string $enclosing The component this one is nested in
     * @param int $iterations R-CAL-08's hard ceiling on one expansion, which
     *                        a nested filter spends on the same object as the
     *                        one that encloses it
     *
     * @throws BadRequest If the nested filter is not one §9.7.1's DTD admits
     * @throws Forbidden If RFC 5545 puts no such component inside that one
     */
    private static function nestedIn(
        string $enclosing,
        Element $element,
        bool $everyUndatedEvent,
        int $iterations,
    ): self {
        $inner = $element->attribute('name') ?? '';
        $held = self::HOLDS[strtoupper($enclosing)] ?? null;

        // A name of neither kind is a question for the DTD, which `of()`
        // answers: a nameless filter is refused there with a `400`.
        if ($held !== null && isset(self::HOLDS[strtoupper($inner)]) && !in_array(strtoupper($inner), $held, true)) {
            throw new Forbidden(
                sprintf(
                    'RFC 5545 §3.6 writes no %s inside a %s, so a CALDAV:filter cannot nest one either: the CALDAV:valid-filter precondition of RFC 4791 §7.8.',
                    $inner,
                    $enclosing,
                ),
                Filter::VALID,
            );
        }

        return self::of($element, $everyUndatedEvent, $iterations);
    }

    /**
     * Whether the object satisfies this filter, which is the outermost one.
     *
     * §9.7.1's first sentence about scope: a filter that is a child of
     * `CALDAV:filter` is about the calendar object, so the name is asked of
     * the object itself.
     */
    public function holdsTheObject(Component $object, Moments $moments): bool
    {
        if (strcasecmp($object->name(), $this->name) !== 0) {
            return $this->mustBeAbsent;
        }

        return !$this->mustBeAbsent && $this->isSatisfiedBy($object, $object, $moments);
    }

    /**
     * Whether this scope holds a component that satisfies the filter.
     *
     * §9.7.1's second sentence: a filter inside another is about the
     * components of whatever that one matched.
     */
    private function holdsIn(Component $scope, Component $object, Moments $moments): bool
    {
        $found = $scope->components($this->name);

        if ($this->mustBeAbsent) {
            return $found === [];
        }

        foreach ($found as $component) {
            if ($this->isSatisfiedBy($component, $object, $moments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one component satisfies the range, every property test and every
     * nested filter — the same component for all three.
     */
    private function isSatisfiedBy(Component $component, Component $object, Moments $moments): bool
    {
        foreach ($this->props as $prop) {
            if (!$prop->holds($component, $moments)) {
                return false;
            }
        }

        foreach ($this->comps as $comp) {
            if (!$comp->holdsIn($component, $object, $moments)) {
                return false;
            }
        }

        if ($this->range === null) {
            return true;
        }

        // **RFC 6638 §2.3, and only in a scheduling Inbox collection**: such a
        // component "MUST always match the time-range query test". Asked here
        // rather than of the range itself, because what the rule turns on is
        // the component in front of it — and asked after the property and the
        // nested filters above, because the sentence is about "the time-range
        // query test" and not about the filter as a whole.
        if ($this->everyUndatedEvent && self::isAnUndatedEvent($component)) {
            return true;
        }

        return self::anInstanceOverlaps($this->range, $component, $object, $moments, $this->iterations);
    }

    /**
     * Whether this is one of the components RFC 6638 §2.3 speaks of: a
     * `VEVENT` with no `DTSTART`.
     *
     * **Ordinary in an Inbox and nowhere else.** RFC 5545 §3.6.1 makes
     * `DTSTART` mandatory in a `VEVENT` only "if the iCalendar object does not
     * specify a 'METHOD' property", and an Inbox holds nothing but iTIP
     * messages, every one of which specifies one. RFC 5546 §3.2.3 then has a
     * `REPLY` carry `DTSTART` as optional: an attendee answering says who they
     * are and what they answer, not when the meeting is.
     *
     * **Without the rule such a message matches nothing at all**, §9.9's
     * `VEVENT` table reading `DTSTART` first — so a client asking its Inbox
     * for this week would be answered with silence about every reply it had
     * received.
     *
     * The name is compared without regard to case, RFC 5545 §3.1 making
     * component names case-insensitive. A `VTODO` without a `DTSTART` is not
     * this rule's business: §9.9's own table has four rows for one.
     */
    private static function isAnUndatedEvent(Component $component): bool
    {
        return strcasecmp($component->name(), 'VEVENT') === 0
            && $component->property('DTSTART') === null;
    }

    /**
     * Whether at least one instance of this component overlaps the range.
     *
     * The reasoning for moving the range rather than writing out the instance
     * is on the class above.
     *
     * @param int $iterations R-CAL-08's hard ceiling, spent on the walk —
     *                        and running into it is answered the same way an
     *                        unreadable rule is, from the component as it
     *                        stands, there being no instance to speak of
     *                        either way
     */
    private static function anInstanceOverlaps(
        TimeRange $range,
        Component $component,
        Component $object,
        Moments $moments,
        int $iterations,
    ): bool {
        $uid = $component->property('UID')?->value();

        // Without a `UID` there is no series to ask for — §4.1 and RFC 5545
        // §3.6.1 both make one mandatory, so such a component is invalid
        // iCalendar and is asked as it stands.
        if ($uid === null || $uid === '') {
            return $range->overlaps($component, $moments);
        }

        try {
            foreach (ObjectSet::of($object, $uid, $iterations)->instances() as $instance) {
                if (self::reaches($range, $instance, $moments)) {
                    return true;
                }
            }
        } catch (ParseError | TooManyIterations) {
            return $range->overlaps($component, $moments);
        }

        return false;
    }

    /**
     * Whether the range reaches one instance of a series.
     *
     * The instance's own component is asked — the master for an ordinary
     * instance, the overriding component for an overridden one — with the
     * range moved by the gap between where that component begins and where
     * this instance does. For an override the two are the same value, so the
     * gap is nothing.
     *
     * **The instance's start is read as the property it would be written as**,
     * which {@see Moments::ofTheInstance()} does: a value carries no zone of
     * its own, and the one that applies is the one the component's own
     * `DTSTART` named.
     *
     * **And the component asked is the instance's own**, which is how §9.9's
     * "infer an effective value for DTSTART, DTEND, DURATION, and DUE
     * properties for an instance" is kept where an `RDATE` of type `PERIOD`
     * named a length of its own: {@see \DavServices\VObject\Recur\ObjectSet}
     * hands such an instance a component that lasts as long as its period, so
     * the table below is asked about the instance that is there rather than
     * about the one the series would otherwise have had.
     *
     * **Where either of the two is no moment, the component is asked as it
     * stands.** That happens where a start falls in an hour the clocks skip —
     * RFC 5545 §3.3.10's "nonexistent local time" — and the answer is the same
     * one a moved range would give: §9.9's tables read the component's own
     * `DTSTART`, so a component whose start is no moment overlaps nothing
     * however the range is moved. Finding such a series would mean writing its
     * instances out with their own resolved starts, which is what
     * `CALDAV:expand` does (§9.6.5, R-CAL-14).
     */
    private static function reaches(TimeRange $range, Instance $instance, Moments $moments): bool
    {
        $component = $instance->component();
        $begins = $moments->of($component->property('DTSTART'));
        $at = $moments->ofTheInstance($component, $instance->start());

        if ($begins === null || $at === null) {
            return $range->overlaps($component, $moments);
        }

        return $range->moved($begins->getTimestamp() - $at->getTimestamp())->overlaps($component, $moments);
    }

    /**
     * @param list<PropFilter> $props
     * @param list<self> $comps
     *
     * @throws BadRequest If a second range arrives, or one arrives late
     */
    private static function theOnlyRange(?TimeRange $range, Element $child, array $props, array $comps): TimeRange
    {
        if ($range !== null) {
            throw new BadRequest(
                'A CALDAV:comp-filter carries one time-range at most: RFC 4791 §9.7.1 spells it time-range?.',
            );
        }

        if ($props !== [] || $comps !== []) {
            throw new BadRequest(
                'A time-range comes before the filters of a CALDAV:comp-filter: RFC 4791 §9.7.1 writes that order.',
            );
        }

        return TimeRange::of($child);
    }

    /**
     * @param list<self> $comps
     *
     * @throws BadRequest If it arrives after a nested filter
     */
    private static function aPropFilter(Element $child, array $comps): PropFilter
    {
        if ($comps !== []) {
            throw new BadRequest(
                'A prop-filter comes before the comp-filters of a CALDAV:comp-filter: RFC 4791 §9.7.1 writes that order.',
            );
        }

        return PropFilter::of($child);
    }
}
