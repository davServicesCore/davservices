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
 * Test list for the value RFC 5545 says MUST be a date with UTC time. P3-26.
 *
 * **One duty, eight sentences, and none of them asked.** §3.8's row in the
 * conformance memo names the gap this closes: the validator judged structure —
 * the counting rules of §3.6 and a handful of sentences of prose — and nothing
 * any property section said about the form of its own value. Eight sections
 * say that form in so many words, in two wordings:
 *
 * > §3.8.2.1 (`COMPLETED`) and §3.8.7.1 (`CREATED`): The value MUST be
 * > specified as a date with UTC time.
 *
 * > §3.8.7.2 (`DTSTAMP`): The value MUST be specified in the UTC time format.
 * > — §3.8.7.3 (`LAST-MODIFIED`): The property value MUST be specified in the
 * > UTC time format.
 *
 * Three more say it of a property in one kind of component only, because that
 * is where they describe it: §3.8.2.4 of a `DTSTART` "Within the 'VFREEBUSY'
 * calendar component" — "The time MUST be specified in UTC time." — §3.8.2.2
 * of a `DTEND` in the same breath, "The time MUST be specified in the UTC time
 * format.", and §3.8.2.6 of a `FREEBUSY`, "The date and time MUST be a UTC
 * time format." And the eighth is a value type rather than a kind: §3.8.6.3,
 * "If a value type of DATE-TIME is specified, then the property value MUST be
 * specified in the UTC time format."
 *
 * ## What the form is
 *
 * §3.3.5 gives a `DATE-TIME` three forms, and the one these sections ask for
 * is the second: "FORM #2: DATE WITH UTC TIME", the value with a `Z` on the
 * end. So a floating value is wrong, and so is a local time beside a `TZID`,
 * which is the third form — the parameter does not make a UTC value of it.
 *
 * 📌 **A value that is no date-time at all is the same finding.** These
 * sections ask for one form of one value type; a value that is no `DATE-TIME`
 * is not in that form either, and saying so twice would tell a client nothing
 * it could act on differently.
 */
#[CoversClass(Validator::class)]
final class AStampThatFloatedTest extends TestCase
{
    /** A moment in the form every one of these sections asks for. */
    private const IN_UTC = '20260301T100000Z';

    /** The same moment with no zone at all: §3.3.5's first form. */
    private const FLOATING = '20260301T100000';

    /**
     * **The stamp of a component MUST be a date with UTC time.** §3.8.7.2 says
     * it of the one property §3.6 requires of all four kinds, so this is the
     * sentence a client meets first.
     */
    public function testAFloatingStampIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/DTSTAMP'],
            $this->findingsIn($this->event(['DTSTAMP' => self::FLOATING])),
        );
    }

    /**
     * **And the same stamp in UTC is not.** The counter-case to every one of
     * these: a value in the form the memo asks for is nothing to report.
     */
    public function testAStampInUtcIsNotRefused(): void
    {
        self::assertSame([], $this->findingsIn($this->event([])));
    }

    /**
     * **A `TZID` beside a local time is not the form either.** §3.3.5's third
     * form, "FORM #3: DATE WITH LOCAL TIME AND TIME ZONE REFERENCE", is a
     * different form from its second, and these sections name the second.
     */
    public function testAStampWithAZoneReferenceIsRefused(): void
    {
        $event = $this->event(['DTSTAMP' => self::FLOATING]);
        $stamp = $event->property('DTSTAMP') ?? self::fail('No stamp.');

        $stamp->add(new Parameter('TZID', ['Europe/Berlin']));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/DTSTAMP'],
            $this->findingsIn($event),
        );
    }

    /**
     * **A date where a date-time was asked for is refused**, §3.3.4 being
     * another value type altogether and these sections naming `DATE-TIME`.
     */
    public function testADateInPlaceOfATimeIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/DTSTAMP'],
            $this->findingsIn($this->event(['DTSTAMP' => '20260301'])),
        );
    }

    /**
     * 📌 **And so is a value that is no date at all.** One form of one value
     * type is what these sections ask for, and this is in no form of it.
     */
    public function testAValueThatIsNoDateIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VEVENT/DTSTAMP'],
            $this->findingsIn($this->event(['DTSTAMP' => 'yesterday'])),
        );
    }

    /**
     * **Every property whose own section says it, in the kind that may carry
     * it.** §3.8.7.1 names `CREATED` in an event, a to-do and a journal,
     * §3.8.7.3 `LAST-MODIFIED` in those three and in a time zone, and
     * §3.8.2.1 `COMPLETED` in a to-do.
     *
     * @param non-empty-string $kind
     */
    #[DataProvider('theOnesSaidOfAPropertyItself')]
    public function testEveryPropertyThatMustBeInUtcIsAsked(string $kind, string $name): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/' . $kind . '/' . $name],
            $this->findingsIn($this->componentOf($kind, [$name => self::FLOATING])),
        );

        self::assertSame([], $this->findingsIn($this->componentOf($kind, [$name => self::IN_UTC])));
    }

    /**
     * @return iterable<string, array{non-empty-string, string}>
     */
    public static function theOnesSaidOfAPropertyItself(): iterable
    {
        yield 'CREATED in an event' => ['VEVENT', 'CREATED'];
        yield 'CREATED in a to-do' => ['VTODO', 'CREATED'];
        yield 'CREATED in a journal' => ['VJOURNAL', 'CREATED'];
        yield 'LAST-MODIFIED in an event' => ['VEVENT', 'LAST-MODIFIED'];
        yield 'LAST-MODIFIED in a journal' => ['VJOURNAL', 'LAST-MODIFIED'];
        yield 'COMPLETED in a to-do' => ['VTODO', 'COMPLETED'];
        yield 'DTSTAMP in a free/busy component' => ['VFREEBUSY', 'DTSTAMP'];
    }

    /**
     * **A `LAST-MODIFIED` in a time zone is asked as well**, §3.8.7.3 naming
     * the `VTIMEZONE` beside the other three — and a time zone carries no
     * `DTSTAMP`, so this is the one place where that sentence stands alone.
     */
    public function testTheModificationOfATimeZoneIsAsked(): void
    {
        $zone = self::timeZone();

        $zone->add(new Property('LAST-MODIFIED', self::FLOATING));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VTIMEZONE/LAST-MODIFIED'],
            $this->findingsIn($zone),
        );
    }

    /**
     * **A `DTSTART` and a `DTEND` are asked in a free/busy component**, where
     * §3.8.2.4 and §3.8.2.2 describe them: "Within the 'VFREEBUSY' calendar
     * component, this property defines the start date and time for the free or
     * busy time information. The time MUST be specified in UTC time."
     *
     * @param non-empty-string $name
     */
    #[DataProvider('theBoundsOfAFreeBusyComponent')]
    public function testTheBoundsOfAFreeBusyComponentAreAsked(string $name): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VFREEBUSY/' . $name],
            $this->findingsIn($this->componentOf('VFREEBUSY', [$name => self::FLOATING])),
        );
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function theBoundsOfAFreeBusyComponent(): iterable
    {
        yield 'the start' => ['DTSTART'];
        yield 'the end' => ['DTEND'];
    }

    /**
     * 📌 **And nowhere else**, because that is where the sentence stands.
     * §3.8.2.4 says the same `DTSTART` "defines the start date and time for
     * the event" within a `VEVENT`, with no such sentence after it — the value
     * there may be floating, in UTC or a local time with a `TZID`, which is
     * what a wall-clock appointment needs.
     */
    public function testTheStartOfAnEventIsLeftAsItIs(): void
    {
        self::assertSame(
            [],
            $this->findingsIn($this->componentOf('VEVENT', ['DTSTART' => self::FLOATING])),
        );
    }

    /**
     * **A `FREEBUSY` says its periods in UTC**, §3.8.2.6: "The date and time
     * MUST be a UTC time format." Both halves of a period are such a date and
     * time, and a period written as a start and a length has only the one.
     *
     * @param non-empty-string $value
     */
    #[DataProvider('thePeriodsOfAFreeBusyProperty')]
    public function testThePeriodsOfAFreeBusyPropertyAreAsked(string $value, bool $wrong): void
    {
        $findings = $this->findingsIn($this->componentOf('VFREEBUSY', ['FREEBUSY' => $value]));

        if ($wrong) {
            self::assertContains([Severity::Error, 'VCALENDAR/VFREEBUSY/FREEBUSY'], $findings);

            return;
        }

        self::assertSame([], $findings);
    }

    /**
     * @return iterable<string, array{non-empty-string, bool}>
     */
    public static function thePeriodsOfAFreeBusyProperty(): iterable
    {
        yield 'both halves in UTC' => ['20260301T100000Z/20260301T110000Z', false];
        yield 'a start and a length' => ['20260301T100000Z/PT1H', false];
        yield 'a floating start' => ['20260301T100000/20260301T110000Z', true];
        yield 'a floating end' => ['20260301T100000Z/20260301T110000', true];
        yield 'a floating start and a length' => ['20260301T100000/PT1H', true];
        yield 'the second period of a list' => ['20260301T100000Z/PT1H,20260302T100000/PT1H', true];
    }

    /**
     * **An absolute trigger is asked by its value type**, §3.8.6.3: "If a value
     * type of DATE-TIME is specified, then the property value MUST be
     * specified in the UTC time format."
     *
     * @param non-empty-string $value
     */
    #[DataProvider('theTriggersOfAnAlarm')]
    public function testAnAbsoluteTriggerIsAsked(string $value, ?string $type, bool $wrong): void
    {
        $trigger = new Property('TRIGGER', $value);

        if ($type !== null) {
            $trigger->add(new Parameter('VALUE', [$type]));
        }

        $findings = $this->findingsIn(self::alarmAround($trigger));

        if ($wrong) {
            self::assertContains([Severity::Error, 'VCALENDAR/VEVENT/VALARM/TRIGGER'], $findings);

            return;
        }

        self::assertSame([], $findings);
    }

    /**
     * @return iterable<string, array{non-empty-string, string|null, bool}>
     */
    public static function theTriggersOfAnAlarm(): iterable
    {
        yield 'a duration, which is the default type' => ['-PT15M', null, false];
        yield 'a duration said to be one' => ['-PT15M', 'DURATION', false];
        yield 'a date-time in UTC' => [self::IN_UTC, 'DATE-TIME', false];
        yield 'a floating date-time' => [self::FLOATING, 'DATE-TIME', true];
        yield 'a date-time named in lower case' => [self::FLOATING, 'date-time', true];
    }

    /**
     * **Every value under a name is asked, not only the first.** §3.6 is what
     * answers for a second `CREATED` — the property may appear once — and this
     * sentence is about the form of a value, so the second value breaks it
     * exactly as the first would.
     *
     * **The finding is read by what it says**, because the cardinality rule
     * answers in the very same place: two findings at one `DAV:href` of a
     * property name are two different sentences, and only one of them is this
     * section's.
     */
    public function testASecondValueUnderTheSameNameIsAsked(): void
    {
        $event = $this->event([]);

        $event->add(new Property('CREATED', self::IN_UTC));
        $event->add(new Property('CREATED', self::FLOATING));

        self::assertContains(
            'A CREATED is specified as a date with UTC time (RFC 5545 §3.8.7.1).',
            $this->messagesIn($event),
        );
    }

    /**
     * **And every `FREEBUSY` of a free/busy component**, which is a property
     * §3.6.4 lets appear as often as it likes: the second one's periods are
     * asked like the first one's.
     */
    public function testASecondFreeBusyPropertyIsAsked(): void
    {
        $component = $this->componentOf('VFREEBUSY', ['FREEBUSY' => '20260301T100000Z/PT1H']);

        $component->add(new Property('FREEBUSY', '20260302T100000/PT1H'));

        self::assertContains(
            [Severity::Error, 'VCALENDAR/VFREEBUSY/FREEBUSY'],
            $this->findingsIn($component),
        );
    }

    /**
     * 📌 **And a period nobody can read is no UTC time either**, the same
     * reading this list takes of a value that is no date-time: §3.3.9 is what
     * a period is, and a word is none.
     */
    public function testAPeriodNobodyCanReadIsRefused(): void
    {
        self::assertContains(
            [Severity::Error, 'VCALENDAR/VFREEBUSY/FREEBUSY'],
            $this->findingsIn($this->componentOf('VFREEBUSY', ['FREEBUSY' => 'yesterday'])),
        );
    }

    /**
     * **And a second `TRIGGER` as well**, whose value type decides for itself
     * what §3.8.6.3 asks of it — read by what the finding says, the
     * cardinality rule answering in the same place.
     */
    public function testASecondTriggerIsAsked(): void
    {
        $sound = new Property('TRIGGER', '-PT15M');
        $alarm = self::alarmAround($sound);
        $absolute = new Property('TRIGGER', self::FLOATING);

        $absolute->add(new Parameter('VALUE', ['DATE-TIME']));

        $inside = $alarm->components()[0] ?? self::fail('No alarm.');

        $inside->add($absolute);

        self::assertContains(
            'A TRIGGER of value type DATE-TIME is specified in the UTC time format (RFC 5545 §3.8.6.3).',
            $this->messagesIn($alarm),
        );
    }

    /**
     * What the validator said about a component, word for word.
     *
     * @return list<string>
     */
    private function messagesIn(Component $component): array
    {
        $said = [];

        foreach ((new Validator())->check(self::calendarAround($component)) as $finding) {
            $said[] = $finding->message();
        }

        return $said;
    }

    /**
     * What the validator said about a component, as severity and place.
     *
     * @return list<array{Severity, string}>
     */
    private function findingsIn(Component $component): array
    {
        $findings = (new Validator())->check(self::calendarAround($component));
        $places = [];

        foreach ($findings as $finding) {
            $places[] = [$finding->severity(), $finding->where()];
        }

        return $places;
    }

    /**
     * An event with the properties §3.6.1 requires, each in the form its own
     * section asks for, and whatever this case puts over them.
     *
     * @param array<string, string> $properties
     */
    private function event(array $properties): Component
    {
        return $this->componentOf('VEVENT', $properties);
    }

    /**
     * A component with the properties §3.6 requires of its kind and whatever
     * this case adds or overwrites.
     *
     * @param non-empty-string $kind
     * @param array<string, string> $properties
     */
    private function componentOf(string $kind, array $properties): Component
    {
        $component = new Component($kind);
        $required = ['DTSTAMP' => self::IN_UTC, 'UID' => 'one@example.com'];

        if ($kind === 'VEVENT') {
            $required['DTSTART'] = self::IN_UTC;
        }

        foreach ([...$required, ...$properties] as $name => $value) {
            $component->add(new Property($name, $value));
        }

        return $component;
    }

    /**
     * A sound alarm in a sound event, with the trigger this case wrote.
     */
    private static function alarmAround(Property $trigger): Component
    {
        $event = new Component('VEVENT');
        $alarm = new Component('VALARM');

        $alarm->add(new Property('ACTION', 'DISPLAY'));
        $alarm->add(new Property('DESCRIPTION', 'Ring'));
        $alarm->add($trigger);

        $event->add(new Property('DTSTAMP', self::IN_UTC));
        $event->add(new Property('UID', 'one@example.com'));
        $event->add(new Property('DTSTART', self::IN_UTC));
        $event->add($alarm);

        return $event;
    }

    /**
     * A time zone with the one standard time §3.6.5 asks for.
     */
    private static function timeZone(): Component
    {
        $zone = new Component('VTIMEZONE');
        $standard = new Component('STANDARD');

        $standard->add(new Property('DTSTART', '19700101T000000'));
        $standard->add(new Property('TZOFFSETTO', '-0500'));
        $standard->add(new Property('TZOFFSETFROM', '-0500'));
        $zone->add(new Property('TZID', 'America/New_York'));
        $zone->add($standard);

        return $zone;
    }

    /**
     * A calendar that is sound in itself, so that anything said is said about
     * the component inside it.
     */
    private static function calendarAround(Component $component): Component
    {
        $calendar = new Component('VCALENDAR');

        $calendar->add(new Property('VERSION', '2.0'));
        $calendar->add(new Property('PRODID', '-//davServices//EN'));
        $calendar->add($component);

        return $calendar;
    }
}
