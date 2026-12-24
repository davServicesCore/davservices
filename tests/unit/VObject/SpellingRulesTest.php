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
use DavServices\VObject\Parameter;
use DavServices\VObject\Property;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test list for how a component's name is spelt, from RFC 5545 §1, §3.4 and
 * §3.6, RFC 6350 §3.3 and RFC 5234 §2.3.
 *
 * **{@see ComponentRulesTest} and {@see AlarmRulesTest} ask what a component
 * must hold. This asks which component it is**, which is a question those two
 * answered by comparing a name letter for letter — so an object beginning
 * `BEGIN:vevent`, which {@see ReaderTest} shows is read without complaint,
 * was a component the memo had never heard of and was left alone by every
 * rule in the table.
 *
 * ## The prose answers three times, and not with the same answer
 *
 * §3.1 has "All names of properties, property parameters, enumerated
 * property values and property parameter values are case-insensitive. However,
 * all other property values are case-sensitive, unless otherwise stated.", and
 * §2 says it again in the same words, a comma apart. §3.5 has the shorter
 * list: "Property names, parameter names, and enumerated parameter values are
 * case-insensitive. For example, the property name "DUE" is the same as "due"
 * and "Due"" — which leaves property values out altogether. A component's name is the value of
 * its `BEGIN` property, so the first two sentences reach it if §3.6's grammar
 * counts as enumerating it, and the third does not reach it at all.
 *
 * ## So the memo is asked which of its own halves wins, and it says
 *
 * §1: "The memo also includes a formal grammar for the content type based on
 * the Internet ABNF defined in [RFC5234]. This ABNF is required for the
 * implementation of parsers and to serve as the definitive reference when
 * ambiguities or questions arise in interpreting the descriptive prose
 * definition of the memo." Three prose sentences that disagree are such an
 * ambiguity, and the grammar is named as what settles it.
 *
 * §2 says whose grammar: "The notation used in this memo is the ABNF notation
 * of [RFC5234]." And RFC 5234 §2.3 says what a literal string in it means:
 * "ABNF strings are case insensitive and the character set for these strings
 * is US-ASCII." It spells the consequence out — `rulename = "abc"` "will
 * match "abc", "Abc", "aBc", "abC", "ABc", "aBC", "AbC", and "ABC"".
 *
 * Every component name in this memo is written as one of those literals:
 * `icalobject = "BEGIN" ":" "VCALENDAR" CRLF` (§3.4), `eventc = "BEGIN" ":"
 * "VEVENT" CRLF` (§3.6.1), `alarmc = "BEGIN" ":" "VALARM" CRLF` (§3.6.6).
 * **So `BEGIN:vevent` is an `eventc`**, and every rule §3.6.1 states about an
 * `eventc` is stated about it.
 *
 * RFC 6350 answers the same way for a card: §3.3 has "The following ABNF uses
 * the notation of [RFC5234]" over `vcard = "BEGIN:VCARD" CRLF`, one literal
 * for the whole line.
 *
 * 📌 **The reading that §3.5 settles it is rejected.** It would make a
 * component name a case-sensitive property value, and so make `BEGIN:vevent`
 * an `x-comp` — a component this memo does not define, holding a `DTSTAMP`
 * and a `UID` it has no business holding. §3.5 is a section about properties,
 * reached before §3.6 names a single component, and reading its silence about
 * property values as a rule about component names puts weight on a sentence
 * that is not about them. §1 names the grammar as the reference precisely so
 * that this kind of weighing does not have to be done.
 *
 * 📌 **And the reading that this belongs to the reader is rejected**, that
 * {@see Reader} should put every component name into upper case as it builds
 * the tree and leave everybody downstream a single spelling. A component is
 * written back out as it was read — §3.2.20's "Applications MUST preserve the
 * value data for x-name and iana-token values that they don't recognize" is
 * the same principle one layer down — and a reader that normalised the name
 * would quietly rewrite a file it was only asked to read. The spelling is the
 * file's; honouring it is each reader's job, and
 * {@see Component::property()} has done so all along.
 */
#[CoversClass(Validator::class)]
final class SpellingRulesTest extends TestCase
{
    /**
     * An object that is right in itself is right however its names are spelt.
     */
    #[DataProvider('everyObjectThatIsRight')]
    public function testAnObjectThatIsRightSaysNothingInAnySpelling(
        Component $asTheMemoSpellsIt,
        Component $inLowerCase,
        Component $loudAtTheStart,
    ): void {
        self::assertSame([], self::saidOf($asTheMemoSpellsIt), 'as the memo spells it');
        self::assertSame([], self::saidOf($inLowerCase), 'in lower case');
        self::assertSame([], self::saidOf($loudAtTheStart), 'spelt unevenly');
    }

    /**
     * @return iterable<string, array{Component, Component, Component}>
     */
    public static function everyObjectThatIsRight(): iterable
    {
        yield 'a calendar holding one of everything' => self::eachWay(self::aCalendarHoldingOneOfEverything(...));

        yield 'a card' => self::eachWay(self::aCardThatIsRight(...));
    }

    /**
     * The same fault, in the same order, whatever the names are spelt like.
     *
     * The paths are left out of the comparison on purpose: a finding's path
     * quotes the file, so two spellings of one object are meant to differ
     * there and nowhere else. {@see self::testThePathQuotesTheFile} is where
     * that half is asked for.
     */
    #[DataProvider('everyRuleThatNamesAComponent')]
    public function testTheSameFaultIsFoundWhateverTheSpelling(
        Component $asTheMemoSpellsIt,
        Component $inLowerCase,
        Component $loudAtTheStart,
    ): void {
        $said = self::saidOf($asTheMemoSpellsIt);

        self::assertNotSame([], $said, 'nothing is wrong with it as the memo spells it, so the case proves nothing');
        self::assertSame($said, self::saidOf($inLowerCase), 'in lower case');
        self::assertSame($said, self::saidOf($loudAtTheStart), 'spelt unevenly');
    }

    /**
     * One case per rule in {@see Validator} that names a component, so that a
     * name honoured in one place and compared letter for letter in another is
     * caught where it stands.
     *
     * @return iterable<string, array{Component, Component, Component}>
     */
    public static function everyRuleThatNamesAComponent(): iterable
    {
        $rules = [
            'a calendar with no product identifier' => self::aCalendarWithNoProductIdentifier(...),
            'a card with no formatted name' => self::aCardWithNoFormattedName(...),
            'a card holding a component' => self::aCardHoldingAComponent(...),
            'an event with no identifier' => self::anEventWithNoIdentifier(...),
            'an event that ends twice' => self::anEventThatEndsTwice(...),
            'a to-do that ends twice' => self::aTodoThatEndsTwice(...),
            'a to-do that says how long with no start' => self::aTodoThatSaysHowLongWithNoStart(...),
            'a time zone with no times in it' => self::aTimeZoneWithNoTimes(...),
            'an event that never starts' => self::anEventThatNeverStarts(...),
            'an alarm in a journal' => self::anAlarmInAJournal(...),
            'an alarm inside an alarm' => self::anAlarmInsideAnAlarm(...),
            'a message on the screen with nothing to say' => self::aDisplayAlarmWithNoDescription(...),
            'an email alarm with nobody to mail it to' => self::anEmailAlarmWithNobodyToMailIt(...),
            'an alarm that repeats by halves' => self::anAlarmThatRepeatsByHalves(...),
            'an alarm counting from a start that is not there' => self::anAlarmWithNoStartToCountFrom(...),
            'an event alarm counting from an end that is not there' => self::anEventAlarmWithNoEnd(...),
            'a to-do alarm counting from an end that is not there' => self::aTodoAlarmWithNoEnd(...),
            'a relation on an absolute trigger' => self::aRelationOnAnAbsoluteTrigger(...),
        ];

        foreach ($rules as $name => $recipe) {
            yield $name => self::eachWay($recipe);
        }
    }

    /**
     * A finding's path says where in **this file** to look, so it carries the
     * spelling the file used and not the one the memo uses.
     *
     * Every place a path is built from a name is asked for here — the object
     * at the root, a component inside it, and the two kinds of object, since
     * a card's rules name their places in their own method.
     *
     * @param list<array{Severity, string}> $places
     */
    #[DataProvider('everyPathThatQuotesTheFile')]
    public function testThePathQuotesTheFile(Component $object, array $places): void
    {
        self::assertSame($places, self::placesIn($object));
    }

    /**
     * @return iterable<string, array{Component, list<array{Severity, string}>}>
     */
    public static function everyPathThatQuotesTheFile(): iterable
    {
        $calendar = new Component('vcalendar');
        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(self::componentWith('vevent', ['DTSTAMP', 'DTSTART']));

        yield 'a calendar and what is inside it' => [
            $calendar,
            [
                [Severity::Error, 'vcalendar/PRODID'],
                [Severity::Error, 'vcalendar/vevent/UID'],
            ],
        ];

        $bare = new Component('vcard');
        $bare->add(new Property('NICKNAME', 'Ada'));

        yield 'a card with neither of its two' => [
            $bare,
            [
                [Severity::Error, 'vcard/FN'],
                [Severity::Warning, 'vcard/VERSION'],
            ],
        ];

        $twice = new Component('vcard');
        $twice->add(new Property('VERSION', '4.0'));
        $twice->add(new Property('VERSION', '4.0'));
        $twice->add(new Property('FN', 'Ada Lovelace'));

        yield 'a card saying its version twice' => [
            $twice,
            [[Severity::Error, 'vcard/VERSION']],
        ];

        $late = new Component('vcard');
        $late->add(new Property('FN', 'Ada Lovelace'));
        $late->add(new Property('VERSION', '4.0'));

        yield 'a card saying its version late' => [
            $late,
            [[Severity::Repair, 'vcard/VERSION']],
        ];

        $holding = new Component('vcard');
        $holding->add(new Property('VERSION', '4.0'));
        $holding->add(new Property('FN', 'Ada Lovelace'));
        $holding->add(self::componentWith('vevent', ['DTSTAMP']));

        yield 'a card holding a component' => [
            $holding,
            [[Severity::Error, 'vcard/vevent']],
        ];
    }

    /**
     * A name that merely resembles one of the memo's is still a name the memo
     * has never heard of, and §3.6 says what becomes of it: "Applications MUST
     * ignore x-comp and iana-comp values they don't recognize."
     */
    #[DataProvider('everyNameThatOnlyLooksLikeOne')]
    public function testANameThatOnlyLooksLikeOneIsLeftAlone(string $name): void
    {
        $calendar = self::calendarAround('VCALENDAR', self::componentWith($name, ['DTSTAMP']));

        self::assertSame([], self::saidOf($calendar), $name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function everyNameThatOnlyLooksLikeOne(): iterable
    {
        yield 'one letter short' => ['VEVEN'];

        yield 'one letter long' => ['VEVENTS'];

        yield 'the name inside another' => ['X-VEVENT'];

        yield 'the name without its V' => ['EVENT'];

        yield 'an alarm by another name' => ['X-VALARM'];
    }

    /**
     * And an object that is neither of the two is still refused, whatever it
     * is called: §3.4 has `icalobject = "BEGIN" ":" "VCALENDAR" CRLF` and
     * RFC 6350 §3.3 `vcard = "BEGIN:VCARD" CRLF`, and nothing else is either.
     */
    #[DataProvider('everyObjectThatIsNeither')]
    public function testAnObjectThatIsNeitherIsStillRefused(string $name): void
    {
        $object = self::componentWith($name, ['DTSTAMP']);
        $said = sprintf(
            'An object is a VCALENDAR (RFC 5545 §3.4) or a VCARD (RFC 6350 §6.1.1), not a "%s".',
            $name,
        );

        self::assertSame([[Severity::Error, $name]], self::placesIn($object), $name);
        self::assertSame([[Severity::Error, $said]], self::saidOf($object), $name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function everyObjectThatIsNeither(): iterable
    {
        yield 'an event on its own' => ['vevent'];

        yield 'a calendar by another name' => ['X-VCALENDAR'];

        yield 'one letter long' => ['vcalendars'];

        yield 'a card by another name' => ['vcards'];
    }

    /**
     * The same object three times over: as the memo spells it, in lower case,
     * and in a spelling that is neither — so that a comparison which merely
     * lower-cased one of its two sides is caught as well.
     *
     * @param callable(callable(string): string): Component $recipe
     *
     * @return array{Component, Component, Component}
     */
    private static function eachWay(callable $recipe): array
    {
        return [
            $recipe(static fn (string $name): string => $name),
            $recipe(strtolower(...)),
            $recipe(self::loudAtTheStart(...)),
        ];
    }

    /**
     * `VCALENDAR` as `VCAlendar`, `VALARM` as `VALarm`: the uneven spelling
     * RFC 5234 §2.3 admits along with the other seven.
     *
     */
    private static function loudAtTheStart(string $name): string
    {
        return strtoupper(substr($name, 0, 3)) . strtolower(substr($name, 3));
    }

    /**
     * What the validator says about an object, without where it says it.
     *
     * @return list<array{Severity, string}>
     */
    private static function saidOf(Component $object): array
    {
        $said = [];

        foreach ((new Validator())->check($object) as $finding) {
            $said[] = [$finding->severity(), $finding->message()];
        }

        return $said;
    }

    /**
     * Where the validator says it, which is the other half.
     *
     * @return list<array{Severity, string}>
     */
    private static function placesIn(Component $object): array
    {
        $places = [];

        foreach ((new Validator())->check($object) as $finding) {
            $places[] = [$finding->severity(), $finding->where()];
        }

        return $places;
    }

    /**
     * @param callable(string): string $spell
     */
    private static function aCalendarHoldingOneOfEverything(callable $spell): Component
    {
        $alarm = self::alarm($spell, 'AUDIO');
        $event = self::componentWith($spell('VEVENT'), ['DTSTAMP', 'UID', 'DTSTART']);
        $event->add($alarm);

        $zone = self::componentWith($spell('VTIMEZONE'), ['TZID']);
        $zone->add(self::componentWith($spell('STANDARD'), ['DTSTART', 'TZOFFSETTO', 'TZOFFSETFROM']));

        return self::calendarAround(
            $spell('VCALENDAR'),
            $event,
            $zone,
            self::componentWith($spell('VTODO'), ['DTSTAMP', 'UID']),
            self::componentWith($spell('VJOURNAL'), ['DTSTAMP', 'UID']),
            self::componentWith($spell('VFREEBUSY'), ['DTSTAMP', 'UID']),
        );
    }

    /**
     * @param callable(string): string $spell
     */
    private static function aCardThatIsRight(callable $spell): Component
    {
        $card = new Component($spell('VCARD'));

        $card->add(new Property('VERSION', '4.0'));
        $card->add(new Property('FN', 'Felix Böck'));

        return $card;
    }

    /**
     * §3.6: "An iCalendar object MUST include the 'PRODID' and 'VERSION'
     * calendar properties."
     *
     * @param callable(string): string $spell
     */
    private static function aCalendarWithNoProductIdentifier(callable $spell): Component
    {
        $calendar = new Component($spell('VCALENDAR'));

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(self::componentWith($spell('VEVENT'), ['DTSTAMP', 'UID', 'DTSTART']));

        return $calendar;
    }

    /**
     * RFC 6350 §6.2.1 gives `FN` a cardinality of `1*`.
     *
     * @param callable(string): string $spell
     */
    private static function aCardWithNoFormattedName(callable $spell): Component
    {
        $card = new Component($spell('VCARD'));

        $card->add(new Property('VERSION', '4.0'));

        return $card;
    }

    /**
     * RFC 6350 §3.3: a `vcard` holds `1*contentline` and no components.
     *
     * @param callable(string): string $spell
     */
    private static function aCardHoldingAComponent(callable $spell): Component
    {
        $card = self::aCardThatIsRight($spell);

        $card->add(self::componentWith($spell('VEVENT'), ['DTSTAMP']));

        return $card;
    }

    /**
     * §3.6.1: `dtstamp` and `uid` are both REQUIRED in an `eventprop`.
     *
     * @param callable(string): string $spell
     */
    private static function anEventWithNoIdentifier(callable $spell): Component
    {
        return self::calendarAround(
            $spell('VCALENDAR'),
            self::componentWith($spell('VEVENT'), ['DTSTAMP', 'DTSTART']),
        );
    }

    /**
     * §3.6.1: "'dtend' and 'duration' MUST NOT occur in the same 'eventprop'."
     *
     * @param callable(string): string $spell
     */
    private static function anEventThatEndsTwice(callable $spell): Component
    {
        return self::calendarAround(
            $spell('VCALENDAR'),
            self::componentWith($spell('VEVENT'), ['DTSTAMP', 'UID', 'DTSTART', 'DTEND', 'DURATION']),
        );
    }

    /**
     * §3.6.2: "'due' and 'duration' MUST NOT occur in the same 'todoprop'."
     *
     * @param callable(string): string $spell
     */
    private static function aTodoThatEndsTwice(callable $spell): Component
    {
        return self::calendarAround(
            $spell('VCALENDAR'),
            self::componentWith($spell('VTODO'), ['DTSTAMP', 'UID', 'DTSTART', 'DUE', 'DURATION']),
        );
    }

    /**
     * §3.6.2: "If 'duration' appear in a 'todoprop', then 'dtstart' MUST also
     * appear in the same 'todoprop'."
     *
     * @param callable(string): string $spell
     */
    private static function aTodoThatSaysHowLongWithNoStart(callable $spell): Component
    {
        return self::calendarAround(
            $spell('VCALENDAR'),
            self::componentWith($spell('VTODO'), ['DTSTAMP', 'UID', 'DURATION']),
        );
    }

    /**
     * §3.6.5: "One of 'standardc' or 'daylightc' MUST occur."
     *
     * @param callable(string): string $spell
     */
    private static function aTimeZoneWithNoTimes(callable $spell): Component
    {
        return self::calendarAround(
            $spell('VCALENDAR'),
            self::componentWith($spell('VTIMEZONE'), ['TZID']),
        );
    }

    /**
     * §3.6.1: `dtstart` is "REQUIRED if the component appears in an iCalendar
     * object that doesn't specify the 'METHOD' property".
     *
     * @param callable(string): string $spell
     */
    private static function anEventThatNeverStarts(callable $spell): Component
    {
        return self::calendarAround(
            $spell('VCALENDAR'),
            self::componentWith($spell('VEVENT'), ['DTSTAMP', 'UID']),
        );
    }

    /**
     * §3.6.6: "The "VALARM" calendar component MUST only appear within either
     * a "VEVENT" or "VTODO" calendar component."
     *
     * @param callable(string): string $spell
     */
    private static function anAlarmInAJournal(callable $spell): Component
    {
        $journal = self::componentWith($spell('VJOURNAL'), ['DTSTAMP', 'UID']);

        $journal->add(self::alarm($spell, 'AUDIO'));

        return self::calendarAround($spell('VCALENDAR'), $journal);
    }

    /**
     * §3.6.6: ""VALARM" calendar components cannot be nested."
     *
     * @param callable(string): string $spell
     */
    private static function anAlarmInsideAnAlarm(callable $spell): Component
    {
        $outer = self::alarm($spell, 'AUDIO');

        $outer->add(self::alarm($spell, 'AUDIO'));

        return self::eventAround($spell, $outer, ['DTSTART']);
    }

    /**
     * §3.6.6: "When the action is "DISPLAY", the alarm MUST also include a
     * "DESCRIPTION" property."
     *
     * @param callable(string): string $spell
     */
    private static function aDisplayAlarmWithNoDescription(callable $spell): Component
    {
        return self::eventAround($spell, self::alarm($spell, 'DISPLAY'), ['DTSTART']);
    }

    /**
     * §3.6.6: "When the action is "EMAIL", the alarm MUST include … one or
     * more "ATTENDEE" properties".
     *
     * @param callable(string): string $spell
     */
    private static function anEmailAlarmWithNobodyToMailIt(callable $spell): Component
    {
        return self::eventAround(
            $spell,
            self::alarm($spell, 'EMAIL', ['DESCRIPTION', 'SUMMARY']),
            ['DTSTART'],
        );
    }

    /**
     * §3.6.6: "'duration' and 'repeat' … if one occurs, so MUST the other."
     *
     * @param callable(string): string $spell
     */
    private static function anAlarmThatRepeatsByHalves(callable $spell): Component
    {
        return self::eventAround($spell, self::alarm($spell, 'AUDIO', ['REPEAT']), ['DTSTART']);
    }

    /**
     * §3.8.6.3: "If the trigger is set relative to START, then the "DTSTART"
     * property MUST be present in the associated "VEVENT" or "VTODO" calendar
     * component."
     *
     * @param callable(string): string $spell
     */
    private static function anAlarmWithNoStartToCountFrom(callable $spell): Component
    {
        $event = self::componentWith($spell('VEVENT'), ['DTSTAMP', 'UID']);

        $event->add(self::alarm($spell, 'AUDIO'));

        return self::calendarAround($spell('VCALENDAR'), $event);
    }

    /**
     * §3.8.6.3: an event alarm counting from the END needs a `DTEND`, or a
     * `DTSTART` and a `DURATION`.
     *
     * @param callable(string): string $spell
     */
    private static function anEventAlarmWithNoEnd(callable $spell): Component
    {
        return self::eventAround($spell, self::alarm($spell, 'AUDIO', [], 'END'), ['DTSTART']);
    }

    /**
     * §3.8.6.3, the same sentence for a to-do, which needs a `DUE` instead.
     *
     * @param callable(string): string $spell
     */
    private static function aTodoAlarmWithNoEnd(callable $spell): Component
    {
        $todo = self::componentWith($spell('VTODO'), ['DTSTAMP', 'UID', 'DTSTART']);

        $todo->add(self::alarm($spell, 'AUDIO', [], 'END'));

        return self::calendarAround($spell('VCALENDAR'), $todo);
    }

    /**
     * §3.8.6.3: "The trigger relationship property parameter MUST only be
     * specified when the value type is "DURATION"."
     *
     * @param callable(string): string $spell
     */
    private static function aRelationOnAnAbsoluteTrigger(callable $spell): Component
    {
        $alarm = new Component($spell('VALARM'));

        $alarm->add(new Property('ACTION', 'AUDIO'));
        $alarm->add(new Property('TRIGGER', '19980101T050000Z', [
            new Parameter('VALUE', ['DATE-TIME']),
            new Parameter('RELATED', ['START']),
        ]));

        return self::eventAround($spell, $alarm, ['DTSTART']);
    }

    /**
     * A calendar that is sound in itself, so that anything said is said about
     * what is inside it.
     */
    private static function calendarAround(string $name, Component ...$components): Component
    {
        $calendar = new Component($name);

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(new Property('PRODID', '-//davServices//EN'));

        foreach ($components as $component) {
            $calendar->add($component);
        }

        return $calendar;
    }

    /**
     * An event holding the alarm, in a calendar that is sound in itself.
     *
     * @param callable(string): string $spell
     * @param list<string> $properties
     */
    private static function eventAround(callable $spell, Component $alarm, array $properties): Component
    {
        $event = self::componentWith($spell('VEVENT'), ['DTSTAMP', 'UID', ...$properties]);

        $event->add($alarm);

        return self::calendarAround($spell('VCALENDAR'), $event);
    }

    /**
     * An alarm with the two properties every alarm must hold.
     *
     * @param callable(string): string $spell
     * @param list<string> $properties
     */
    private static function alarm(
        callable $spell,
        string $action,
        array $properties = [],
        ?string $related = null,
    ): Component {
        $alarm = new Component($spell('VALARM'));

        $alarm->add(new Property('ACTION', $action));
        $alarm->add(new Property(
            'TRIGGER',
            '-PT15M',
            $related === null ? [] : [new Parameter('RELATED', [$related])],
        ));

        foreach ($properties as $property) {
            $alarm->add(new Property($property, $property === 'DURATION' ? 'PT5M' : '1'));
        }

        return $alarm;
    }

    /**
     * A component with the properties it is given and nothing else.
     *
     * @param list<string> $properties
     */
    private static function componentWith(string $name, array $properties): Component
    {
        $component = new Component($name);

        foreach ($properties as $property) {
            $component->add(new Property($property, match ($property) {
                'DURATION' => 'PT1H',
                'TZID' => 'Europe/Berlin',
                'TZOFFSETTO', 'TZOFFSETFROM' => '+0100',
                default => '19980101T050000Z',
            }));
        }

        return $component;
    }
}
