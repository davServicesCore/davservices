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

namespace DavServices\Tests\Unit\VObject;

use DavServices\VObject\Component;
use DavServices\VObject\Finding;
use DavServices\VObject\Parameter;
use DavServices\VObject\Property;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for what an alarm may hold, from RFC 5545 §3.6.6.
 *
 * **This is the chunk {@see ComponentRulesTest} put off.** The seven tables
 * there are chosen by the name of the component; an alarm's is chosen by the
 * **value** of its `ACTION`, and what to ask of an action this memo does not
 * define needed a decision rather than a guess.
 *
 * ## The three productions cannot be told apart, so the prose decides
 *
 * `alarmc = "BEGIN" ":" "VALARM" CRLF (audioprop / dispprop / emailprop)` —
 * and all three of those end in `x-prop / iana-prop`, so every property this
 * memo defines matches every one of them. A `DISPLAY` alarm with no
 * `DESCRIPTION` therefore satisfies `audioprop` as written, and the grammar
 * on its own forbids nothing at all. What an alarm must hold is in the
 * Description instead, which keys it to the value of `ACTION`:
 *
 * - "When the action is "AUDIO", the alarm can also include one and only one
 *   "ATTACH" property"
 * - "When the action is "DISPLAY", the alarm MUST also include a
 *   "DESCRIPTION" property"
 * - "When the action is "EMAIL", the alarm MUST include a "DESCRIPTION"
 *   property, …, a "SUMMARY" property, …, and one or more "ATTENDEE"
 *   properties"
 *
 * ## And an action nobody has heard of is asked for nothing beyond the two
 *
 * §3.8.6.1 admits actions this memo does not define — `actionvalue = "AUDIO" /
 * "DISPLAY" / "EMAIL" / iana-token / x-name` — and says what to do with one:
 * "Applications MUST ignore alarms with x-name and iana-token values they
 * don't recognize." None of the three sentences above speaks about such an
 * alarm, so none of them is asked of it.
 *
 * 📌 **The stricter reading is rejected**, that an alarm must match one of
 * the three productions whole and an `X-SMS` alarm must therefore hold what
 * `audioprop` holds. It would mean telling an extension this memo admits that
 * it may carry only one `ATTACH`, on the strength of a production whose other
 * properties the same alarm is free to leave out.
 *
 * 📌 **And "MUST ignore" is not read as silence here.** An application that
 * ignores an unrecognised alarm leaves it undelivered; a validator that
 * ignored it would leave its author unable to find out why. §3.6.6's own
 * words bind whatever the action is — "The "VALARM" calendar component MUST
 * include the "ACTION" and "TRIGGER" properties" — and a finding is a report
 * rather than a refusal.
 */
#[CoversClass(Validator::class)]
final class AlarmRulesTest extends TestCase
{
    /**
     * An alarm of each kind, in a component that can carry it, says nothing.
     *
     * @param non-empty-string $name
     */
    #[DataProvider('everyAlarmThatIsRight')]
    public function testAnAlarmThatIsRightSaysNothing(string $name, Component $holder): void
    {
        self::assertSame([], $this->findingsIn($holder), $name);
    }

    /**
     * @return iterable<string, array{string, Component}>
     */
    public static function everyAlarmThatIsRight(): iterable
    {
        yield 'a sound' => ['AUDIO', self::eventAround(self::alarm('AUDIO'))];

        yield 'a sound with one attachment' => ['AUDIO', self::eventAround(self::alarm('AUDIO', ['ATTACH']))];

        yield 'a message on the screen' => ['DISPLAY', self::eventAround(self::alarm('DISPLAY', ['DESCRIPTION']))];

        yield 'an email' => [
            'EMAIL',
            self::eventAround(self::alarm('EMAIL', ['DESCRIPTION', 'SUMMARY', 'ATTENDEE'])),
        ];

        yield 'an email to several people with several attachments' => [
            'EMAIL',
            self::eventAround(self::alarm(
                'EMAIL',
                ['DESCRIPTION', 'SUMMARY', 'ATTENDEE', 'ATTENDEE', 'ATTACH', 'ATTACH'],
            )),
        ];

        yield 'an action nobody has heard of' => ['X-SMS', self::eventAround(self::alarm('X-SMS'))];

        yield 'one that repeats' => ['AUDIO', self::eventAround(self::alarm('AUDIO', ['DURATION', 'REPEAT']))];

        yield 'one in a to-do' => ['AUDIO', self::todoAround(self::alarm('AUDIO'), ['DTSTART'])];
    }

    /**
     * **"The "VALARM" calendar component MUST include the "ACTION" and
     * "TRIGGER" properties."** The grammar says it a second time of all three
     * productions, in two comment lines of its own — "; 'action' and 'trigger'
     * are both REQUIRED," and "; but MUST NOT occur more than once." — and
     * each property's own Conformance clause a
     * third time: §3.8.6.1 has "This property MUST be specified once in a
     * "VALARM" calendar component", §3.8.6.3 "This property MUST be specified
     * in the "VALARM" calendar component".
     *
     * @param non-empty-string $missing
     */
    #[DataProvider('whatEveryAlarmMustHold')]
    public function testAnAlarmMissingOneOfTheTwoIsAnError(string $missing): void
    {
        $alarm = self::alarm('AUDIO');

        unset($alarm[$missing]);

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/' . $missing],
            $this->findingsIn(self::eventAround($alarm)),
        );
    }

    /**
     * And both are required once, so twice is once too many.
     *
     * @param non-empty-string $twice
     */
    #[DataProvider('whatEveryAlarmMustHold')]
    public function testAnAlarmHoldingOneOfTheTwoTwiceIsAnError(string $twice): void
    {
        $alarm = self::alarm('AUDIO');

        $alarm->add(new Property($twice, 'PT5M'));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/' . $twice],
            $this->findingsIn(self::eventAround($alarm)),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whatEveryAlarmMustHold(): iterable
    {
        yield 'an alarm needs an ACTION' => ['ACTION'];

        yield 'an alarm needs a TRIGGER' => ['TRIGGER'];
    }

    /**
     * What the action asks for beyond those two, and what is missing without
     * it.
     *
     * @param non-empty-string $action
     * @param non-empty-string $missing
     * @param list<string> $rest
     */
    #[DataProvider('whatAnActionAsksFor')]
    public function testAnAlarmMissingWhatItsActionAsksForIsAnError(
        string $action,
        string $missing,
        array $rest,
    ): void {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/' . $missing],
            $this->findingsIn(self::eventAround(self::alarm($action, $rest))),
        );
    }

    /**
     * And each of them is asked for once: `dispprop` and `emailprop` both
     * have them under the same two comment lines —
     *
     * > ; The following are REQUIRED,
     * > ; but MUST NOT occur more than once.
     *
     * @param non-empty-string $action
     * @param non-empty-string $twice
     * @param list<string> $rest
     */
    #[DataProvider('whatAnActionAsksFor')]
    public function testAnAlarmHoldingItTwiceIsAnError(string $action, string $twice, array $rest): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/' . $twice],
            $this->findingsIn(self::eventAround(self::alarm($action, [...$rest, $twice, $twice]))),
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function whatAnActionAsksFor(): iterable
    {
        yield 'a message on the screen needs a DESCRIPTION' => ['DISPLAY', 'DESCRIPTION', []];

        yield 'an email needs a DESCRIPTION for its body' => ['EMAIL', 'DESCRIPTION', ['SUMMARY', 'ATTENDEE']];

        yield 'an email needs a SUMMARY for its subject' => ['EMAIL', 'SUMMARY', ['DESCRIPTION', 'ATTENDEE']];
    }

    /**
     * **"…and one or more "ATTENDEE" properties, which contain the email
     * address of attendees to receive the message."** An email alarm with
     * nobody to mail it to is an alarm that cannot go off, and `emailprop`
     * says the same of its `attendee` in its own words: "The following is
     * REQUIRED, and MAY occur more than once".
     */
    public function testAnEmailAlarmWithNobodyToMailItIsAnError(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/ATTENDEE'],
            $this->findingsIn(self::eventAround(self::alarm('EMAIL', ['DESCRIPTION', 'SUMMARY']))),
        );
    }

    /**
     * **"When the action is "AUDIO", the alarm can also include one and only
     * one "ATTACH" property."** Two sounds to play is two alarms' worth of
     * instruction in one, and which of them was meant is the author's to say.
     */
    public function testAnAudioAlarmWithTwoSoundsIsAnError(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/ATTACH'],
            $this->findingsIn(self::eventAround(self::alarm('AUDIO', ['ATTACH', 'ATTACH']))),
        );
    }

    /**
     * **And every other alarm may carry as many attachments as it likes**,
     * which is the half a test list forgets: `emailprop` has `attach` under
     * "The following are OPTIONAL, and MAY occur more than once", and
     * `dispprop` does not name it at all, so it falls to that production's
     * `iana-prop` and is left alone.
     *
     * @param non-empty-string $action
     * @param list<string> $rest
     */
    #[DataProvider('everyActionThatMayCarrySeveral')]
    public function testAnotherAlarmMayCarrySeveralAttachments(string $action, array $rest): void
    {
        self::assertSame(
            [],
            $this->findingsIn(self::eventAround(self::alarm($action, [...$rest, 'ATTACH', 'ATTACH']))),
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function everyActionThatMayCarrySeveral(): iterable
    {
        yield 'a message on the screen' => ['DISPLAY', ['DESCRIPTION']];

        yield 'an email' => ['EMAIL', ['DESCRIPTION', 'SUMMARY', 'ATTENDEE']];

        yield 'an action nobody has heard of' => ['X-SMS', []];
    }

    /**
     * **"; 'duration' and 'repeat' are both OPTIONAL,", "; and MUST NOT occur
     * more than once each;" and "; but if one occurs, so MUST the other."** A
     * delay with no count repeats nothing, and a count with no delay puts
     * every repeat where the first trigger already was.
     *
     * 📌 **The other reading is rejected**, that one of them alone is merely
     * without effect: §3.6.6's Description does say "If one of these two
     * properties is absent, then the alarm will not repeat beyond the initial
     * trigger", and §3.8.6.2 "If the alarm triggers more than once, then this
     * property MUST be specified along with the "DURATION" property". Neither
     * of those speaks about a file in which exactly one of them stands, and
     * the grammar's sentence does, with no condition in it. The two live
     * together once a finding is read for what it is: the file is wrong, and
     * an application meeting it still triggers the alarm the once.
     *
     * @param non-empty-string $alone
     */
    #[DataProvider('eitherHalfOfARepeat')]
    public function testAnAlarmThatRepeatsByHalvesIsAnError(string $alone): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM'],
            $this->findingsIn(self::eventAround(self::alarm('AUDIO', [$alone]))),
        );
    }

    /**
     * And "MUST NOT occur more than once each" is the other half of the same
     * sentence.
     *
     * @param non-empty-string $twice
     */
    #[DataProvider('eitherHalfOfARepeat')]
    public function testEitherHalfTwiceIsAnError(string $twice): void
    {
        $alarm = self::alarm('AUDIO', ['DURATION', 'REPEAT']);

        $alarm->add(new Property($twice, '2'));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/' . $twice],
            $this->findingsIn(self::eventAround($alarm)),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function eitherHalfOfARepeat(): iterable
    {
        yield 'a delay without a count' => ['DURATION'];

        yield 'a count without a delay' => ['REPEAT'];
    }

    /**
     * **"The "VALARM" calendar component MUST only appear within either a
     * "VEVENT" or "VTODO" calendar component."** The same paragraph adds
     * ""VALARM" calendar components cannot be nested", and that needs no rule
     * of its own: an alarm inside an alarm is an alarm inside something that
     * is neither of the two.
     *
     * @param non-empty-string $name
     */
    #[DataProvider('everywhereAnAlarmMayNotStand')]
    public function testAnAlarmOutsideAnEventOrATodoIsAnError(string $name, Component $holder, string $where): void
    {
        self::assertContains([Severity::Error, $where], $this->findingsIn($holder), $name);
    }

    /**
     * @return iterable<string, array{string, Component, string}>
     */
    public static function everywhereAnAlarmMayNotStand(): iterable
    {
        yield 'in the calendar itself' => ['VCALENDAR', self::alarm('AUDIO'), 'VCALENDAR/VALARM'];

        $journal = self::componentWith('VJOURNAL', ['DTSTAMP', 'UID']);
        $journal->add(self::alarm('AUDIO'));

        yield 'in a journal entry' => ['VJOURNAL', $journal, 'VCALENDAR/VJOURNAL/VALARM'];

        $outer = self::alarm('AUDIO');
        $outer->add(self::alarm('AUDIO'));

        yield 'inside another alarm' => [
            'VALARM',
            self::eventAround($outer),
            'VCALENDAR/VEVENT/VALARM/VALARM',
        ];
    }

    /**
     * **"If the trigger is set relative to START, then the "DTSTART" property
     * MUST be present in the associated "VEVENT" or "VTODO" calendar
     * component."** A to-do needs no start of its own — §3.6.2 asks only for
     * a `DTSTAMP` and a `UID` — so an alarm is what makes one necessary.
     */
    public function testATriggerRelativeToTheStartNeedsAStartToCountFrom(): void
    {
        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VTODO/VALARM/TRIGGER']],
            $this->findingsIn(self::todoAround(self::alarm('AUDIO'), [])),
        );
    }

    /**
     * And an event, which §3.6.1 asks for a `DTSTART` anyway, has one case
     * where it may have none: "The following is REQUIRED if the component
     * appears in an iCalendar object that doesn't specify the "METHOD"
     * property; otherwise, it is OPTIONAL; in any case, it MUST NOT occur
     * more than once." An invitation reply carries no start, and an alarm
     * hanging in one has nothing to count from either.
     */
    public function testAnEventInAnObjectNamingAMethodNeedsOneAllTheSame(): void
    {
        $event = self::componentWith('VEVENT', ['DTSTAMP', 'UID']);
        $event->add(self::alarm('AUDIO'));

        $calendar = self::calendarAround($event);
        $calendar->add(new Property('METHOD', 'REPLY'));

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VEVENT/VALARM/TRIGGER']],
            self::placesIn((new Validator())->check($calendar)),
        );
    }

    /**
     * **The two sentences for an alarm counting from the end**, each naming
     * what its own component says the end with: "If an alarm is specified for
     * an event with the trigger set relative to the END, then the "DTEND"
     * property or the "DTSTART" and "DURATION " properties MUST be present in
     * the associated "VEVENT" calendar component. If the alarm is specified
     * for a to-do with a trigger set relative to the END, then either the
     * "DUE" property or the "DTSTART" and "DURATION " properties MUST be
     * present in the associated "VTODO" calendar component."
     *
     * @param non-empty-string $name
     */
    #[DataProvider('everyComponentThatSaysNoEnd')]
    public function testATriggerRelativeToTheEndNeedsAnEndToCountFrom(
        string $name,
        Component $holder,
        string $where,
    ): void {
        self::assertSame([[Severity::Error, $where]], $this->findingsIn($holder), $name);
    }

    /**
     * @return iterable<string, array{string, Component, string}>
     */
    public static function everyComponentThatSaysNoEnd(): iterable
    {
        yield 'an event with a start and nothing else' => [
            'VEVENT',
            self::eventAround(self::alarm('AUDIO', [], 'END')),
            'VCALENDAR/VEVENT/VALARM/TRIGGER',
        ];

        yield 'a to-do with a start and nothing else' => [
            'VTODO',
            self::todoAround(self::alarm('AUDIO', [], 'END'), ['DTSTART']),
            'VCALENDAR/VTODO/VALARM/TRIGGER',
        ];

        yield 'a to-do with nothing at all' => [
            'VTODO',
            self::todoAround(self::alarm('AUDIO', [], 'END'), []),
            'VCALENDAR/VTODO/VALARM/TRIGGER',
        ];
    }

    /**
     * And where the component does say when it ends, each of the three ways
     * the memo names is enough.
     *
     * @param non-empty-string $name
     */
    #[DataProvider('everyWayOfSayingWhenItEnds')]
    public function testATriggerRelativeToTheEndIsSoundWhereThereIsOne(string $name, Component $holder): void
    {
        self::assertSame([], $this->findingsIn($holder), $name);
    }

    /**
     * @return iterable<string, array{string, Component}>
     */
    public static function everyWayOfSayingWhenItEnds(): iterable
    {
        yield 'an event with a DTEND' => [
            'DTEND',
            self::eventAround(self::alarm('AUDIO', [], 'END'), ['DTEND']),
        ];

        yield 'an event with a DTSTART and a DURATION' => [
            'DURATION',
            self::eventAround(self::alarm('AUDIO', [], 'END'), ['DURATION']),
        ];

        yield 'a to-do with a DUE' => [
            'DUE',
            self::todoAround(self::alarm('AUDIO', [], 'END'), ['DTSTART', 'DUE']),
        ];

        yield 'a to-do with a DTSTART and a DURATION' => [
            'DURATION',
            self::todoAround(self::alarm('AUDIO', [], 'END'), ['DTSTART', 'DURATION']),
        ];
    }

    /**
     * **An absolute trigger is measured from nothing**, so it asks its
     * component for nothing: "The value type can be set to a DATE-TIME value
     * type, in which case the value MUST specify a UTC-formatted DATE-TIME
     * value."
     */
    public function testAnAbsoluteTriggerNeedsNoAnchor(): void
    {
        $alarm = self::alarm('AUDIO');

        unset($alarm['TRIGGER']);
        $alarm->add(self::absoluteTrigger(null));

        self::assertSame([], $this->findingsIn(self::todoAround($alarm, [])));
    }

    /**
     * **"The trigger relationship property parameter MUST only be specified
     * when the value type is "DURATION"."** §3.8.6.3 says it twice, the
     * second time in prose: "The "RELATED" property parameter is not valid if
     * the value type of the property is set to DATE-TIME (i.e., for an
     * absolute date and time alarm trigger)."
     */
    public function testARelationOnAnAbsoluteTriggerIsAnError(): void
    {
        $alarm = self::alarm('AUDIO');

        unset($alarm['TRIGGER']);
        $alarm->add(self::absoluteTrigger('END'));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/TRIGGER'],
            $this->findingsIn(self::eventAround($alarm)),
        );
    }

    /**
     * **"All names of properties, property parameters, enumerated property
     * values and property parameter values are case-insensitive."** §3.1 puts
     * an action and a relation both on that list, so the alarm an author
     * wrote in lower case is the alarm they meant.
     */
    public function testAnActionIsReadWhateverItsSpelling(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/DESCRIPTION'],
            $this->findingsIn(self::eventAround(self::alarm('display'))),
        );
    }

    /**
     * And the same for the relation its trigger is measured by.
     */
    public function testARelationIsReadWhateverItsSpelling(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/TRIGGER'],
            $this->findingsIn(self::eventAround(self::alarm('AUDIO', [], 'end'))),
        );
    }

    /**
     * **And an `EMAIL` action is read the same way**, which no table does for
     * it: §3.6.6's one or more "ATTENDEE" properties cannot be counted by a
     * table of what may appear at most once, so the predicate reads the value
     * itself and has to read it as §3.1 asks.
     */
    public function testAnEmailActionIsReadWhateverItsSpelling(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/ATTENDEE'],
            $this->findingsIn(self::eventAround(self::alarm('email', ['DESCRIPTION', 'SUMMARY']))),
        );
    }

    /**
     * And the same for the value type that tells the two forms of trigger
     * apart. §3.1's list names "property parameter values", and a `VALUE` of
     * `date-time` is one of those — {@see SpellingRulesTest} argues from the
     * grammar why a spelling decides nothing here.
     */
    public function testAValueTypeIsReadWhateverItsSpelling(): void
    {
        $alarm = self::alarm('AUDIO');

        unset($alarm['TRIGGER']);
        $alarm->add(new Property('TRIGGER', '19980101T050000Z', [
            new Parameter('VALUE', ['date-time']),
            new Parameter('RELATED', ['START']),
        ]));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/VALARM/TRIGGER'],
            $this->findingsIn(self::eventAround($alarm)),
        );
    }

    /**
     * And a trigger spelt that way is still absolute, so what it hangs in
     * owes it no anchor — the other side of the same reading, and the one
     * that says the value is read rather than merely compared.
     */
    public function testATriggerSpeltThatWayStillNeedsNoAnchor(): void
    {
        $alarm = self::alarm('AUDIO');

        unset($alarm['TRIGGER']);
        $alarm->add(new Property('TRIGGER', '19980101T050000Z', [new Parameter('VALUE', ['date-time'])]));

        $event = self::componentWith('VEVENT', ['DTSTAMP', 'UID']);
        $event->add($alarm);

        self::assertSame([[Severity::Error, 'VCALENDAR/VEVENT/DTSTART']], $this->findingsIn($event));
    }

    /**
     * **Everything wrong with an alarm is reported, not the first thing.** An
     * empty `VALARM` in the wrong place breaks four rules at once, and
     * hearing about one of them would send somebody back three times.
     */
    public function testEverythingWrongWithAnAlarmIsReported(): void
    {
        $journal = self::componentWith('VJOURNAL', ['DTSTAMP', 'UID']);
        $journal->add(new Component('VALARM'));

        self::assertSame(
            [
                [Severity::Error, 'VCALENDAR/VJOURNAL/VALARM'],
                [Severity::Error, 'VCALENDAR/VJOURNAL/VALARM/ACTION'],
                [Severity::Error, 'VCALENDAR/VJOURNAL/VALARM/TRIGGER'],
                [Severity::Error, 'VCALENDAR/VJOURNAL/VALARM'],
            ],
            $this->findingsIn($journal),
        );
    }

    /**
     * **And an alarm somewhere it may not stand is told the one thing that is
     * wrong with it.** What it hangs in has no start, no end and no due date,
     * because it is a journal entry and §3.6.3 gives it none of the three — so
     * every sentence about what a trigger counts from would have something to
     * say, and all of them would be saying that the alarm is in the wrong
     * place a second time.
     */
    public function testAnAlarmSomewhereItMayNotStandIsToldTheOneThing(): void
    {
        $journal = self::componentWith('VJOURNAL', ['DTSTAMP', 'UID']);
        $journal->add(self::alarm('AUDIO'));

        self::assertSame(
            [[Severity::Error, 'VCALENDAR/VJOURNAL/VALARM']],
            $this->findingsIn($journal),
        );
    }

    /**
     * **And a property out of place is read and not judged**, which is the
     * line {@see ComponentRulesTest} holds as well: where a property may
     * stand is in its own Conformance clause rather than in the grammar of
     * the component it was found in, and an alarm's rules are an alarm's.
     *
     * @param non-empty-string $name
     */
    #[DataProvider('everyAlarmPropertyOutOfPlace')]
    public function testAPropertyOutOfPlaceIsNotJudgedByTheAlarmRules(string $name, Component $holder): void
    {
        self::assertSame([], $this->findingsIn($holder), $name);
    }

    /**
     * @return iterable<string, array{string, Component}>
     */
    public static function everyAlarmPropertyOutOfPlace(): iterable
    {
        $acting = self::componentWith('VEVENT', ['DTSTAMP', 'UID', 'DTSTART']);
        $acting->add(new Property('ACTION', 'DISPLAY'));

        yield 'an event with an ACTION is no DISPLAY alarm' => ['ACTION', $acting];

        $triggering = self::componentWith('VEVENT', ['DTSTAMP', 'UID', 'DTSTART']);
        $triggering->add(self::absoluteTrigger('END'));

        yield 'an event with a TRIGGER is no alarm either' => ['TRIGGER', $triggering];

        $inside = self::componentWith('VTODO', ['DTSTAMP', 'UID']);
        $inside->add(self::relativeTrigger(null));

        $outside = self::componentWith('VTODO', ['DTSTAMP', 'UID']);
        $outside->add($inside);

        yield 'a to-do inside a to-do is no alarm for carrying a TRIGGER' => ['TRIGGER', $outside];
    }

    /**
     * What the validator said about a component, as severity and place.
     *
     * @return list<array{Severity, string}>
     */
    private function findingsIn(Component $component): array
    {
        return self::placesIn((new Validator())->check(self::calendarAround($component)));
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<array{Severity, string}>
     */
    private static function placesIn(array $findings): array
    {
        $places = [];

        foreach ($findings as $finding) {
            $places[] = [$finding->severity(), $finding->where()];
        }

        return $places;
    }

    /**
     * A calendar that is sound in itself, so that anything said is said about
     * what is inside it.
     */
    private static function calendarAround(Component $component): Component
    {
        $calendar = new Component('VCALENDAR');

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(new Property('PRODID', '-//davServices//EN'));
        $calendar->add($component);

        return $calendar;
    }

    /**
     * An alarm with the two properties every alarm must hold, whatever else
     * it is given.
     *
     * @param non-empty-string $action
     * @param list<string> $properties
     */
    private static function alarm(string $action, array $properties = [], ?string $related = null): Component
    {
        $alarm = new Component('VALARM');

        $alarm->add(new Property('ACTION', $action));
        $alarm->add(self::relativeTrigger($related));

        foreach ($properties as $property) {
            $alarm->add(new Property($property, $property === 'DURATION' ? 'PT5M' : '1'));
        }

        return $alarm;
    }

    /**
     * A trigger measured from the start or the end of what the alarm hangs
     * in. §3.8.6.3: "The default value type is DURATION."
     */
    private static function relativeTrigger(?string $related): Property
    {
        return new Property(
            'TRIGGER',
            '-PT15M',
            $related === null ? [] : [new Parameter('RELATED', [$related])],
        );
    }

    /**
     * A trigger that is a moment of its own, which is the other value type
     * §3.8.6.3 allows.
     */
    private static function absoluteTrigger(?string $related): Property
    {
        $parameters = [new Parameter('VALUE', ['DATE-TIME'])];

        if ($related !== null) {
            $parameters[] = new Parameter('RELATED', [$related]);
        }

        return new Property('TRIGGER', '19980101T050000Z', $parameters);
    }

    /**
     * An event holding the alarm, sound in itself.
     *
     * @param list<non-empty-string> $properties What it says beyond its `DTSTART`
     */
    private static function eventAround(Component $alarm, array $properties = []): Component
    {
        $event = self::componentWith('VEVENT', ['DTSTAMP', 'UID', 'DTSTART', ...$properties]);

        $event->add($alarm);

        return $event;
    }

    /**
     * A to-do holding the alarm, which §3.6.2 asks for far less of.
     *
     * @param list<non-empty-string> $properties
     */
    private static function todoAround(Component $alarm, array $properties): Component
    {
        $todo = self::componentWith('VTODO', ['DTSTAMP', 'UID', ...$properties]);

        $todo->add($alarm);

        return $todo;
    }

    /**
     * A component with the properties it is given and nothing else.
     *
     * @param non-empty-string $name
     * @param list<non-empty-string> $properties
     */
    private static function componentWith(string $name, array $properties): Component
    {
        $component = new Component($name);

        foreach ($properties as $property) {
            $component->add(new Property($property, self::aValueFor($property)));
        }

        return $component;
    }

    /**
     * A value the property's own section admits, so that a case about a
     * trigger says nothing about anything else.
     *
     * **Since 26.12.2026 the order of the two bounds matters**: §3.8.2.2 and
     * §3.8.2.3 ask for an end "later in time" than the start, and the
     * validator asks them (see {@see ATypeThatDidNotMatchTest}). Before that
     * day every value here was the same moment, so every event these cases
     * built ended when it began.
     *
     * @param non-empty-string $name
     *
     * @return non-empty-string
     */
    private static function aValueFor(string $name): string
    {
        if ($name === 'DURATION') {
            return 'PT1H';
        }

        return in_array($name, ['DTEND', 'DUE'], true) ? '19980101T060000Z' : '19980101T050000Z';
    }
}
