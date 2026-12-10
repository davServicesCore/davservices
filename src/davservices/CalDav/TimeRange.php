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

namespace DavServices\CalDav;

use DateInterval;
use DateTimeImmutable;
use DavServices\Exception\BadRequest;
use DavServices\Exception\UnprocessableContent;
use DavServices\VObject\Component;
use DavServices\VObject\ParseError;
use DavServices\VObject\Property;
use DavServices\VObject\Value\DateTime;
use DavServices\VObject\Value\Duration;
use DavServices\VObject\Value\Period;
use DavServices\Xml\Element;

/**
 * `CALDAV:time-range`, as RFC 4791 §9.9 defines it (R-CAL-15).
 *
 * > The CALDAV:time-range XML element specifies that for a given calendaring
 * > REPORT request, the server MUST only return the calendar object resources
 * > that, depending on the context, have a component or property whose value
 * > intersects a specified time range.
 *
 * ## The two ends are not the same kind of end
 *
 * > The "start" attribute specifies the inclusive start of the time range, and
 * > the "end" attribute specifies the non-inclusive end of the time range.
 *
 * That asymmetry is the easiest thing here to get wrong, so it is said once,
 * in the four methods the tables are written with: {@see startsAtOrBefore()},
 * {@see startsBefore()}, {@see endsAfter()} and {@see endsAtOrAfter()}. Every
 * row below is then a transcription rather than a translation.
 *
 * ## An open end is an end
 *
 * > Time ranges open at one end can be specified by including only one
 * > attribute; however, at least one attribute MUST always be present in the
 * > CALDAV:time-range element. If either the "start" or "end" attribute is not
 * > specified in the CALDAV:time-range XML element, assume "-infinity" and
 * > "+infinity" as their value, respectively.
 *
 * So null is infinity, and every comparison against it is true.
 *
 * ## A table per kind, and nothing for the rest
 *
 * §9.9 gives a table for `VEVENT`, `VTODO`, `VJOURNAL`, `VFREEBUSY` and
 * `VALARM`, and closes the subject: "The semantic of CALDAV:time-range is not
 * defined for any other calendar components and properties." A kind the memo
 * says nothing about therefore overlaps nothing — answering otherwise would
 * return resources a client cannot predict.
 *
 * **For a property the filter refuses outright rather than answering.** §9.9's
 * last table names seven, and §7.8 makes a range nested anywhere else a
 * `CALDAV:valid-filter` violation in those words: "a CALDAV:filter cannot nest
 * a <C:time-range start='...' end='...'> element in a <C:prop
 * name='SUMMARY'> element". So {@see isDefinedFor()} is asked where a
 * `prop-filter` is read ({@see \DavServices\CalDav\Filter\PropFilter::of()}),
 * and by the time a value is compared the question is only whether it falls in
 * the range.
 *
 * ## Recurrence is not this class's business
 *
 * > Time range tests MUST consider every recurrence instance when testing the
 * > time range condition; if any one instance matches, then the test returns
 * > true.
 *
 * That is a sentence about which components to ask, not about how to ask one.
 * This answers for the component it is handed; the report expands a series and
 * asks for each instance, which is where §9.9's own parenthesis — "(for each
 * recurring instance)" in §5.3.2.1 — puts the duty.
 */
final readonly class TimeRange
{
    public const NAME = '{urn:ietf:params:xml:ns:caldav}time-range';

    /** §9.9's effective duration for a value that names a day and no time. */
    private const A_DAY = 'P1D';

    /**
     * The seven properties §9.9's last table is about.
     *
     * "The calendar properties COMPLETED, CREATED, DTEND, DTSTAMP, DTSTART,
     * DUE, and LAST-MODIFIED overlap a given time range if the following
     * condition holds" — and of everything else the same section says: "The
     * semantic of CALDAV:time-range is not defined for any other calendar
     * components and properties."
     *
     * @var list<string>
     */
    private const DATED = ['COMPLETED', 'CREATED', 'DTEND', 'DTSTAMP', 'DTSTART', 'DUE', 'LAST-MODIFIED'];

    private function __construct(
        private ?DateTimeImmutable $from,
        private ?DateTimeImmutable $until,
    ) {
    }

    /**
     * One range from the element that carries it.
     *
     * @throws BadRequest If neither end is there, or an end is no "date with
     *                    UTC time": both are faults of form, and RFC 4918
     *                    A.3 calls a body that breaks its own definition a
     *                    syntax error
     * @throws UnprocessableContent If the end is not after the start, the one
     *                              fault here that leaves every grammar kept
     */
    public static function of(Element $element): self
    {
        $from = self::momentOf($element, 'start');
        $until = self::momentOf($element, 'end');

        if ($from === null && $until === null) {
            throw new BadRequest(
                'A CALDAV:time-range carries at least one of "start" and "end": RFC 4791 §9.9.',
            );
        }

        // §9.9: "If both 'start' and 'end' are present, the value of the 'end'
        // attribute MUST be greater than the value of the 'start' attribute."
        //
        // **And this one fault is no syntax error**, which is why it alone
        // answers 422. Both attributes are there, each is a date with UTC
        // time, and the element stands where its production names it: the
        // body keeps every grammar it is held to and asks about a range no
        // server may answer. RFC 4918 §11.2 is the code for exactly that and
        // rules the other one out — "the syntax of the request entity is
        // correct (thus a 400 (Bad Request) status code is inappropriate)".
        if ($from !== null && $until !== null && $until <= $from) {
            throw new UnprocessableContent(
                'The "end" of a CALDAV:time-range is greater than its "start": RFC 4791 §9.9.',
            );
        }

        return new self($from, $until);
    }

    /**
     * One range whose both ends are there, as §9.6.5 to §9.6.7 want them.
     *
     * Those three elements limit what a report returns rather than asking a
     * question about it, and each makes its attributes `#REQUIRED`:
     *
     *     <!ATTLIST limit-recurrence-set start CDATA #REQUIRED
     *                                    end   CDATA #REQUIRED>
     *
     * **That is a different thing from §9.9's own element**, where a missing
     * attribute means "assume '-infinity' and '+infinity' as their value":
     * a filter open at one end is an ordinary thing to ask, while a limit open
     * at one end limits nothing. Everything else about the two ends is the
     * same question, which §9.6.6 says itself — "The server MUST use the same
     * logic as defined for CALDAV:time-range" — so the rest is {@see of()}.
     *
     * @throws BadRequest If an attribute is missing or is no "date with UTC
     *                    time"
     * @throws UnprocessableContent If the end is not after the start
     */
    public static function ofBothEnds(Element $element): self
    {
        foreach (['start', 'end'] as $attribute) {
            if ($element->attribute($attribute) === null) {
                throw new BadRequest(sprintf(
                    'A limit on what comes back names both ends: RFC 4791 §9.6.5 to §9.6.7 make "%s" #REQUIRED.',
                    $attribute,
                ));
            }
        }

        return self::of($element);
    }

    /**
     * One range whose two ends are iCalendar times rather than XML
     * attributes — RFC 6638 §5's busy time request, which states them as the
     * `DTSTART` and `DTEND` of a `VFREEBUSY`.
     *
     * **No rule is checked here, and that is deliberate.** The ordering of
     * the two ends is a MUST of RFC 5545 §3.8.2.2 ("The value MUST be later
     * in time than the value of the 'DTSTART' property"), and whoever read
     * those properties is the one that can refuse with the precondition that
     * belongs to them — RFC 6638 §5.2.1's `CALDAV:valid-scheduling-message`,
     * which a range built from an XML element knows nothing about. Keeping a
     * second guard here would mean one rule in two places, and the one here
     * could never be reached.
     *
     * @see \DavServices\CalDav\Schedule\FreeBusyRequest Where that MUST is
     *                                                      held
     */
    public static function between(DateTimeImmutable $from, DateTimeImmutable $until): self
    {
        return new self($from, $until);
    }

    /**
     * The inclusive start, or null for "-infinity".
     */
    public function from(): ?DateTimeImmutable
    {
        return $this->from;
    }

    /**
     * The non-inclusive end, or null for "+infinity".
     */
    public function until(): ?DateTimeImmutable
    {
        return $this->until;
    }

    /**
     * §9.9's last table, for one moment.
     *
     * > The calendar properties COMPLETED, CREATED, DTEND, DTSTAMP, DTSTART,
     * > DUE, and LAST-MODIFIED overlap a given time range if the following
     * > condition holds: (start <= date-time) AND (end > date-time)
     *
     * Null is no moment and no overlap, because every row of every table asks
     * first whether the property is there at all.
     */
    public function holds(?DateTimeImmutable $moment): bool
    {
        if ($moment === null) {
            return false;
        }

        return $this->startsAtOrBefore($moment) && $this->endsAfter($moment);
    }

    /**
     * The same range, moved along by so many seconds.
     *
     * **This is how one instance of a series is asked about** without writing
     * the instance out. §9.7.1 asks whether "at least one recurrence instance
     * in the targeted calendar component is scheduled to overlap the specified
     * time range", and an instance is its component shifted: asking whether a
     * range reaches an instance Δ after its component is the same question as
     * asking whether the range moved back by Δ reaches the component. So
     * {@see \DavServices\CalDav\Filter\CompFilter} moves the range and the
     * tables above are used exactly as they stand.
     *
     * **Seconds on a UTC instant, not an interval on a local one.** A shift
     * expressed as a `DateInterval` added to a local time would land in a
     * different offset across a change of season and move the range by an hour
     * nobody asked for; the ends of a range are "date with UTC time" values
     * (§9.9) and arithmetic on them is exact.
     *
     * An open end stays open: there is nothing to move about infinity.
     */
    public function moved(int $seconds): self
    {
        if ($seconds === 0) {
            return $this;
        }

        $by = new DateInterval('PT' . abs($seconds) . 'S');

        return $seconds > 0
            ? new self($this->from?->add($by), $this->until?->add($by))
            : new self($this->from?->sub($by), $this->until?->sub($by));
    }

    /**
     * Whether §9.9's last table is about this property at all.
     *
     * **Asked from outside as well as in**, which is why it is not written
     * into the method above: §7.8 makes a range nested in a `prop-filter` that
     * names another property a `CALDAV:valid-filter` violation, in those words
     * — "a CALDAV:filter cannot nest a <C:time-range start='...' end='...'>
     * element in a <C:prop name='SUMMARY'> element" — and the report that
     * refuses such a filter asks the list rather than keeping a second copy of
     * it.
     *
     * Without regard to case: RFC 5545 §3.1 writes the names in capitals and
     * RFC 5234 §2.3 makes the grammar's own spelling case-insensitive, so a
     * client that sent `dtstart` named `DTSTART`.
     */
    public static function isDefinedFor(string $property): bool
    {
        return in_array(strtoupper($property), self::DATED, true);
    }

    /**
     * Whether the range still holds anything at or after this moment.
     *
     * **§9.9's end is non-inclusive** — "the 'end' attribute specifies the
     * non-inclusive end of the time range" — so a range that ends at a moment
     * holds nothing from there on, and one that was never closed holds
     * everything: "assume […] '+infinity'".
     *
     * **Asked by a walk that has to know when it may stop.**
     * {@see \DavServices\CalDav\Expander} takes the instances of a series one
     * at a time, and a series may run for ever; `limit-recurrence-set` asks
     * the same of an override that speaks for the instances after it
     * ({@see \DavServices\CalDav\CalendarData}). Both would otherwise test the
     * open end themselves, which is a question this class already answers.
     */
    public function reachesPast(DateTimeImmutable $moment): bool
    {
        return $this->endsAfter($moment);
    }

    /**
     * Whether one period of a `FREEBUSY` value intersects the range.
     *
     * **§9.6.7 limits a value by this question**: "the server MUST only return
     * the FREEBUSY property values of a VFREEBUSY component that intersects a
     * specified time range", and "The server MUST use the same logic as
     * defined for CALDAV:time-range". That logic is §9.9's row for a component
     * with no `DTSTART`: `(start < freebusy-period-end) AND (end >
     * freebusy-period-start)`, so a period that merely touches an end of the
     * range does not intersect it.
     *
     * **A period this library cannot read does not intersect anything.** §9.6.7
     * asks for "only" the values that do, and one that cannot be read cannot
     * be shown to — the same answer {@see periodsIn()} gives it when a whole
     * component is judged.
     *
     * @param string $written One period, as a `FREEBUSY` value carries it
     *                        (RFC 5545 §3.8.2.6: `fbvalue = period *("," period)`)
     */
    public function intersectsThePeriod(string $written): bool
    {
        $period = self::periodOf($written);

        if ($period === null) {
            return false;
        }

        [$begins, $finishes] = $period;

        return $this->startsBefore($finishes) && $this->endsAfter($begins);
    }

    /**
     * Whether this component overlaps the range, by §9.9's table for its kind.
     *
     * @param Moments $moments What moment each of its properties names
     * @param Component|null $within The component a `VALARM` sits in, whose
     *                               start or end a relative trigger counts
     *                               from (RFC 5545 §3.8.6.3)
     */
    public function overlaps(Component $component, Moments $moments, ?Component $within = null): bool
    {
        $kind = strtoupper($component->name());

        if ($kind === 'VEVENT') {
            return $this->overlapsAnEvent($component, $moments);
        }

        if ($kind === 'VTODO') {
            return $this->overlapsAToDo($component, $moments);
        }

        if ($kind === 'VJOURNAL') {
            return $this->overlapsAJournalEntry($component, $moments);
        }

        if ($kind === 'VFREEBUSY') {
            return $this->overlapsFreeBusy($component, $moments);
        }

        if ($kind === 'VALARM') {
            return $this->overlapsAnAlarm($component, $moments, $within);
        }

        return false;
    }

    /**
     * §9.9's `VEVENT` table.
     *
     * | DTEND | DURATION | > 0 | DTSTART is DATE-TIME | Condition |
     * |---|---|---|---|---|
     * | Y | N | N | * | `(start <  DTEND AND end > DTSTART)` |
     * | N | Y | Y | * | `(start <  DTSTART+DURATION AND end > DTSTART)` |
     * | N | Y | N | * | `(start <= DTSTART AND end > DTSTART)` |
     * | N | N | N | Y | `(start <= DTSTART AND end > DTSTART)` |
     * | N | N | N | N | `(start <  DTSTART+P1D AND end > DTSTART)` |
     *
     * **An event without a `DTSTART` overlaps nothing**, because every row of
     * the table reads one: "as specified in [RFC2445], the DTSTART property is
     * REQUIRED in the VEVENT component", so an event without one is invalid
     * iCalendar and the table says nothing about it.
     */
    private function overlapsAnEvent(Component $component, Moments $moments): bool
    {
        $written = $component->property('DTSTART');
        $starts = $moments->of($written);

        if ($written === null || $starts === null) {
            return false;
        }

        $ends = $moments->of($component->property('DTEND'));

        if ($ends !== null) {
            return $this->startsBefore($ends) && $this->endsAfter($starts);
        }

        $reach = self::reachOf($component, $starts);

        if ($reach !== null) {
            return $reach > $starts
                ? $this->startsBefore($reach) && $this->endsAfter($starts)
                : $this->startsAtOrBefore($starts) && $this->endsAfter($starts);
        }

        return $this->coversAMomentOrADay($written, $starts);
    }

    /**
     * §9.9's `VTODO` table, in its own order.
     *
     * | DTSTART | DURATION | DUE | COMPLETED | CREATED | Condition |
     * |---|---|---|---|---|---|
     * | Y | Y | N | * | * | `(start <= DTSTART+DURATION) AND ((end > DTSTART) OR (end >= DTSTART+DURATION))` |
     * | Y | N | Y | * | * | `((start < DUE) OR (start <= DTSTART)) AND ((end > DTSTART) OR (end >= DUE))` |
     * | Y | N | N | * | * | `(start <= DTSTART) AND (end > DTSTART)` |
     * | N | N | Y | * | * | `(start < DUE) AND (end >= DUE)` |
     * | N | N | N | Y | Y | `((start <= CREATED) OR (start <= COMPLETED)) AND ((end >= CREATED) OR (end >= COMPLETED))` |
     * | N | N | N | Y | N | `(start <= COMPLETED) AND (end >= COMPLETED)` |
     * | N | N | N | N | Y | `(end > CREATED)` |
     * | N | N | N | N | N | `TRUE` |
     *
     * **Two combinations are missing from the table, and RFC 5545 §3.6.2 says
     * why:** "Either 'due' or 'duration' MAY appear in a 'todo' component, but
     * 'due' and 'duration' MUST NOT occur in the same 'todo'. Furthermore, if
     * 'duration' appear in a 'todo', then 'dtstart' MUST also appear." So a
     * `DUE` beside a `DURATION`, and a `DURATION` without a `DTSTART`, are
     * invalid iCalendar. Each is judged by the row that describes the
     * properties it does have, which is the nearest thing to an answer the
     * memo offers.
     */
    private function overlapsAToDo(Component $component, Moments $moments): bool
    {
        $starts = $moments->of($component->property('DTSTART'));
        $due = $moments->of($component->property('DUE'));

        if ($starts !== null) {
            $reach = self::reachOf($component, $starts);

            if ($reach !== null) {
                return $this->startsAtOrBefore($reach)
                    && ($this->endsAfter($starts) || $this->endsAtOrAfter($reach));
            }

            if ($due !== null) {
                return ($this->startsBefore($due) || $this->startsAtOrBefore($starts))
                    && ($this->endsAfter($starts) || $this->endsAtOrAfter($due));
            }

            return $this->startsAtOrBefore($starts) && $this->endsAfter($starts);
        }

        if ($due !== null) {
            return $this->startsBefore($due) && $this->endsAtOrAfter($due);
        }

        return $this->overlapsWhatIsLeftOfAToDo($component, $moments);
    }

    /**
     * The four rows of §9.9's `VTODO` table for a to-do that is scheduled for
     * no time at all.
     */
    private function overlapsWhatIsLeftOfAToDo(Component $component, Moments $moments): bool
    {
        $completed = $moments->of($component->property('COMPLETED'));
        $created = $moments->of($component->property('CREATED'));

        if ($completed !== null && $created !== null) {
            return ($this->startsAtOrBefore($created) || $this->startsAtOrBefore($completed))
                && ($this->endsAtOrAfter($created) || $this->endsAtOrAfter($completed));
        }

        if ($completed !== null) {
            return $this->startsAtOrBefore($completed) && $this->endsAtOrAfter($completed);
        }

        if ($created !== null) {
            return $this->endsAfter($created);
        }

        // "| N | N | N | N | N | TRUE |" — a to-do with no date in it at all
        // is in every range, because there is nothing to put it outside one.
        return true;
    }

    /**
     * §9.9's `VJOURNAL` table.
     *
     * | DTSTART | DATE-TIME | Condition |
     * |---|---|---|
     * | Y | Y | `(start <= DTSTART) AND (end > DTSTART)` |
     * | Y | N | `(start <  DTSTART+P1D) AND (end > DTSTART)` |
     * | N | * | `FALSE` |
     *
     * "The effective 'duration' of a VJOURNAL component is 1 day (+P1D) when
     * the DTSTART is a DATE value, and 0 seconds when the DTSTART is a
     * DATE-TIME value."
     */
    private function overlapsAJournalEntry(Component $component, Moments $moments): bool
    {
        $written = $component->property('DTSTART');
        $starts = $moments->of($written);

        if ($written === null || $starts === null) {
            return false;
        }

        return $this->coversAMomentOrADay($written, $starts);
    }

    /**
     * §9.9's `VFREEBUSY` table.
     *
     * | DTSTART and DTEND | FREEBUSY | Condition |
     * |---|---|---|
     * | Y | * | `(start <= DTEND) AND (end > DTSTART)` |
     * | N | Y | `(start < freebusy-period-end) AND (end > freebusy-period-start)` |
     * | N | N | `FALSE` |
     *
     * "Any DURATION property is ignored, as it has a special meaning when used
     * in a VFREEBUSY component." And of the periods: "each period in each
     * FREEBUSY property is compared against the time range, irrespective of
     * the type of free busy information (free, busy, busy-tentative,
     * busy-unavailable) represented by the property."
     */
    private function overlapsFreeBusy(Component $component, Moments $moments): bool
    {
        $starts = $moments->of($component->property('DTSTART'));
        $ends = $moments->of($component->property('DTEND'));

        if ($starts !== null && $ends !== null) {
            return $this->startsAtOrBefore($ends) && $this->endsAfter($starts);
        }

        foreach (self::periodsIn($component) as [$begins, $finishes]) {
            if ($this->startsBefore($finishes) && $this->endsAfter($begins)) {
                return true;
            }
        }

        return false;
    }

    /**
     * §9.9 on `VALARM`: "(start <= trigger-time) AND (end > trigger-time)".
     *
     * "A VALARM component can be defined such that it triggers repeatedly.
     * Such a VALARM component is said to overlap a given time range if at
     * least one of its triggers overlaps the time range."
     *
     * **"At least one" is a question, not a list.** The repeats are worked out
     * rather than walked, and that is not a matter of speed: `REPEAT` carries a
     * number the client chose, and RFC 5545 §3.8.6.2 puts no bound on it —
     * "This property defines the number of times the alarm should be repeated,
     * after the initial trigger." A server that built one moment per repeat
     * would let a single stored event decide how much memory every later query
     * spends on it, and R-CAL-09 wants a limit refused with its precondition
     * rather than reached with an abort.
     *
     * **`REPEAT` and `DURATION` belong together as soon as there is anything
     * to repeat.** §3.8.6.2:
     *
     * > If the alarm triggers more than once, then this property MUST be
     * > specified along with the "DURATION" property.
     *
     * So a count without a length repeats nothing — and a length of nothing
     * puts every repeat where the first trigger already was.
     */
    private function overlapsAnAlarm(Component $component, Moments $moments, ?Component $within): bool
    {
        $trigger = $component->property('TRIGGER');

        if ($trigger === null) {
            return false;
        }

        $first = self::firstTriggerOf($trigger, $moments, $within);

        if ($first === null) {
            return false;
        }

        if ($this->holds($first)) {
            return true;
        }

        $step = self::stepOf($component);
        $times = (int) ($component->property('REPEAT')?->value() ?? '0');

        if ($step === null || $step === 0 || $times < 1) {
            return false;
        }

        return $this->holds($this->theRepeatWorthAsking($first, $step, $times));
    }

    /**
     * The one repeat that can lie in this range.
     *
     * **With a step of a fixed length the repeats are ordered**, so only one of
     * them is worth asking about: walking forwards, the first repeat that is
     * not before the range — everything earlier is too early, everything later
     * is further past it; walking backwards, the first that is no longer after
     * it. Which one that is, is found by halving the span of counts instead of
     * stepping through it.
     *
     * **The span is cut down first.** A repeat further from the first trigger
     * than the edge of the range is further than the one before it, so the
     * count that just passes the edge is as high as the search ever needs to
     * go. That also keeps `count × step` inside an integer: both are the
     * client's numbers, and a hundred million repeats of a thousand days would
     * otherwise overflow into a float and name a moment nobody meant.
     *
     * The arithmetic is exact because the moments are UTC —
     * {@see Moments::of()} answers nothing else — so a step of days or weeks is
     * a fixed number of seconds. RFC 5545 §3.3.6 admits no months or years in a
     * duration, which is what would make it otherwise.
     *
     * **Where the range is open at the end the repeats walk towards, none of
     * them is worth asking about at all.** §9.9 says to "assume '-infinity'
     * and '+infinity' as their value" where an attribute is missing, so on
     * that side nothing can be too far — which means the first trigger was
     * already the closest any of them gets, and it was asked about before
     * this. Every step from there only increases the distance to the end that
     * *is* fixed.
     * {@see self::holds()} answers null with false, so saying so costs nothing.
     *
     * @param int $step The seconds between repeats, never zero
     * @param int $times How many repeats follow the first trigger, at least one
     */
    private function theRepeatWorthAsking(DateTimeImmutable $first, int $step, int $times): ?DateTimeImmutable
    {
        // **Which way the walk goes is one fact, so it is decided once.** The
        // edge it heads for and the comparison that recognises the edge are
        // the same question read twice, and a second reading of the sign is a
        // second place to get it wrong.
        $forwards = $step > 0;
        $edge = $forwards ? $this->from : $this->until;

        if ($edge === null) {
            return null;
        }

        $low = 1;
        $high = min($times, self::countThatPasses($first, $step, $edge));

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $at = self::repeatAt($first, $step, $middle);

            // **Has this repeat got as far as the edge the walk heads for?**
            // Forwards that is "at or after the start of the range",
            // backwards "no longer at or after its end" — the two halves of
            // §9.9's `(start <= trigger-time) AND (end > trigger-time)`, each
            // read from the side the walk approaches it from.
            if ($forwards ? $at >= $edge : $at < $edge) {
                $high = $middle;

                continue;
            }

            $low = $middle + 1;
        }

        return self::repeatAt($first, $step, $low);
    }

    /**
     * The lowest count whose repeat is certainly at or past the edge, which is
     * where the search can stop looking.
     *
     * One step more than the whole distance divided by the step: rounding down
     * can land just short of the edge, and one step more than that cannot.
     */
    private static function countThatPasses(DateTimeImmutable $first, int $step, DateTimeImmutable $edge): int
    {
        return intdiv(abs($edge->getTimestamp() - $first->getTimestamp()), abs($step)) + 1;
    }

    /**
     * Where the repeat of this count goes off.
     */
    private static function repeatAt(DateTimeImmutable $first, int $step, int $count): DateTimeImmutable
    {
        return $first->setTimestamp($first->getTimestamp() + ($step * $count));
    }

    /**
     * The seconds between one repeat and the next, or null where nothing says.
     *
     * **In seconds rather than as an interval**, because the repeats are
     * counted rather than walked. RFC 5545 §3.3.6 makes that sound: a duration
     * is weeks, days, hours, minutes and seconds — `dur-value = (["+"] / "-")
     * "P" (dur-date / dur-time / dur-week)` — and none of those is a month or a
     * year, so each is a fixed number of seconds. The sign is carried: the same
     * grammar admits a negative duration, and then the repeats walk backwards.
     */
    private static function stepOf(Component $component): ?int
    {
        $step = self::durationOf($component);

        if ($step === null) {
            return null;
        }

        $seconds = ((($step->d * 24) + $step->h) * 60 + $step->i) * 60 + $step->s;

        return $step->invert === 1 ? -$seconds : $seconds;
    }

    /**
     * The moment an alarm first goes off, or null where nothing says.
     */
    private static function firstTriggerOf(Property $trigger, Moments $moments, ?Component $within): ?DateTimeImmutable
    {
        if (strtoupper($trigger->parameter('VALUE')?->value() ?? '') === 'DATE-TIME') {
            return $moments->of($trigger);
        }

        if ($within === null) {
            return null;
        }

        $relative = strtoupper($trigger->parameter('RELATED')?->value() ?? 'START');
        $anchor = $relative === 'END'
            ? self::endOf($within, $moments)
            : $moments->of($within->property('DTSTART'));

        if ($anchor === null) {
            return null;
        }

        try {
            return $anchor->add(Duration::decode($trigger->value())->toDateInterval());
        } catch (ParseError) {
            return null;
        }
    }

    /**
     * Where a component the alarm hangs in ends: its `DTEND`, its `DUE`, or
     * its start plus its own duration.
     *
     * The three are what RFC 5545 gives a component to say so with — §3.8.2.2
     * for an event, §3.8.2.3 for a to-do, §3.8.2.5 for either — and §9.9's own
     * note says to work on the effective one: "if DTEND is not present in a
     * VEVENT, but DURATION is, then the test should instead operate on the
     * 'effective' DTEND, i.e., DTSTART+DURATION".
     */
    private static function endOf(Component $within, Moments $moments): ?DateTimeImmutable
    {
        $ends = $moments->of($within->property('DTEND')) ?? $moments->of($within->property('DUE'));

        if ($ends !== null) {
            return $ends;
        }

        $starts = $moments->of($within->property('DTSTART'));

        return $starts === null ? null : self::reachOf($within, $starts);
    }

    /**
     * Where a component's own `DURATION` reaches, or null where it has none
     * this library can read.
     */
    private static function reachOf(Component $component, DateTimeImmutable $starts): ?DateTimeImmutable
    {
        $duration = self::durationOf($component);

        return $duration === null ? null : $starts->add($duration);
    }

    /**
     * One component's `DURATION`, or null where it has none to read.
     */
    private static function durationOf(Component $component): ?DateInterval
    {
        $written = $component->property('DURATION')?->value();

        if ($written === null) {
            return null;
        }

        try {
            return Duration::decode($written)->toDateInterval();
        } catch (ParseError) {
            return null;
        }
    }

    /**
     * The two rows §9.9 writes twice: a value that names a moment covers that
     * moment, and one that names a day covers the day.
     *
     * The wording is the `VJOURNAL` table's, and the `VEVENT` table's last two
     * rows say the same: the effective duration is "1 day (+P1D) when the
     * DTSTART is a DATE value, and 0 seconds when the DTSTART is a DATE-TIME
     * value".
     */
    private function coversAMomentOrADay(Property $written, DateTimeImmutable $starts): bool
    {
        if (!Moments::isADate($written)) {
            return $this->startsAtOrBefore($starts) && $this->endsAfter($starts);
        }

        return $this->startsBefore($starts->add(new DateInterval(self::A_DAY)))
            && $this->endsAfter($starts);
    }

    /**
     * Every period of every `FREEBUSY` property, as a start and an end.
     *
     * A value is a list — §3.8.2.6: `fbvalue = period *("," period)` — and a
     * period this library cannot read is left out rather than thrown over: a
     * filter that fell over on one malformed property would answer nothing
     * about the rest of the calendar.
     *
     * @return list<array{DateTimeImmutable, DateTimeImmutable}>
     */
    private static function periodsIn(Component $component): array
    {
        $periods = [];

        foreach ($component->properties('FREEBUSY') as $property) {
            foreach (explode(',', $property->value()) as $written) {
                $period = self::periodOf($written);

                if ($period !== null) {
                    $periods[] = $period;
                }
            }
        }

        return $periods;
    }

    /**
     * One period as a start and an end, or null where it cannot be read.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}|null
     */
    private static function periodOf(string $written): ?array
    {
        try {
            return Period::decode($written)->instants();
        } catch (ParseError) {
            return null;
        }
    }

    /**
     * One attribute as a moment, or null where it is not there.
     *
     * §9.9: "Both attributes MUST be specified as 'date with UTC time' value."
     * So the one form is the only form, and a floating time, a date, or a
     * local time in a named zone is a request this server cannot read rather
     * than one it guesses at.
     *
     * @throws BadRequest If the attribute is there and is no "date with UTC
     *                    time"
     */
    private static function momentOf(Element $element, string $attribute): ?DateTimeImmutable
    {
        $written = $element->attribute($attribute);

        if ($written === null) {
            return null;
        }

        try {
            $read = DateTime::decode($written);
        } catch (ParseError) {
            $read = null;
        }

        $moment = $read !== null && $read->isUtc() ? $read->instant() : null;

        if ($moment === null) {
            throw new BadRequest(sprintf(
                'The "%s" of a CALDAV:time-range is an iCalendar date with UTC time: RFC 4791 §9.9.',
                $attribute,
            ));
        }

        return $moment;
    }

    /**
     * `start <= X`, with "-infinity" for an open start.
     */
    private function startsAtOrBefore(DateTimeImmutable $moment): bool
    {
        return $this->from === null || $this->from <= $moment;
    }

    /**
     * `start < X`.
     */
    private function startsBefore(DateTimeImmutable $moment): bool
    {
        return $this->from === null || $this->from < $moment;
    }

    /**
     * `end > X`, with "+infinity" for an open end.
     */
    private function endsAfter(DateTimeImmutable $moment): bool
    {
        return $this->until === null || $this->until > $moment;
    }

    /**
     * `end >= X`.
     */
    private function endsAtOrAfter(DateTimeImmutable $moment): bool
    {
        return $this->until === null || $this->until >= $moment;
    }
}
