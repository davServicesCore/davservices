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

namespace DavServices\VObject\TimeZone;

use DavServices\VObject\Component;
use DavServices\VObject\Recur\Iterator;
use DavServices\VObject\Recur\Zone;

/**
 * The zones one calendar object carries, each read once.
 *
 *     $carried = Carried::in($calendar);
 *     $zone = $carried->named('America/New_York');   // ?Zone
 *
 * RFC 5545 §3.2.19 requires a definition per name — "An individual
 * 'VTIMEZONE' calendar component MUST be specified for each unique 'TZID'
 * parameter value specified in the iCalendar object" — and says nothing about
 * how often a reader may read it. **Reading it once per question is what
 * costs.** §3.6.5 bounds neither an observance's frequency nor how far its
 * rule runs, so one definition's onsets can be expanded up to the whole
 * iteration ceiling of R-CAL-08, while a report asks about the same name once
 * per property and once per instance.
 *
 * Measured on 06.12.2026 with one `calendar-multiget` and `expand` over a
 * single resource whose `DTEND` named a minutely observance since 1970: a
 * ceiling of 2 000 cost 27,6 s and one of 4 000 cost 137,5 s. Four to five
 * times per doubling, not two, because the instances grow with the ceiling and
 * a doubling therefore pays twice. RFC 6638 §11.1 asks a server to "ensure
 * that clients cannot consume excessive server resources", which two minutes
 * for one request on one resource does not.
 *
 * ## No answer changes, and that is argued rather than hoped
 *
 * A definition's expansion always begins at its first onset, so a reading kept
 * open and a reading begun again reach the same moment having spent the same
 * onsets. R-CAL-08's figure is "die harte Iterationsgrenze der
 * RRULE-Expansion" — **one expansion's ceiling, not one request's** — so the
 * largest single walk is unchanged and nothing that was answered becomes
 * refused. What changes is only how often that walk happens.
 *
 * It is also what makes {@see Observance}'s kept refusal worth anything. A
 * definition that has passed its ceiling remembers the refusal and gives the
 * same one again; a fresh definition per question remembers nothing, so the
 * memory was thrown away between two properties of one component.
 *
 * ## The name comes first (R-TZ-01)
 *
 * A definition the catalogue can match comes back as a {@see Named}, and then
 * no rule of this library's is expanded for it: a zone the database has
 * carries every rule it has ever had, while a definition in an object only
 * describes the span its writer wrote about. §3.6.5 argues that order with its
 * own second example, a `VTIMEZONE` "suitable for a recurring event that
 * starts on or later than March 11, 2007 … and ends no later than March 9,
 * 2008 at 01:59:59 EST". A reader that preferred the carried definition would
 * answer every date outside that span wrongly.
 *
 * ## Null is an answer, and never UTC
 *
 * A name nothing in the object defines is null, which is the other half of
 * R-TZ-02. Saying UTC would invent an offset for a value §3.2.19 says is
 * written in a zone.
 */
final class Carried
{
    /**
     * The zones already read, by the name that was asked for.
     *
     * **A null is not kept**, because `??=` cannot tell a kept null from an
     * absent key and the distinction is not worth a second idiom: a name
     * nothing defines is looked for again, which walks the object's own
     * components and expands nothing at all. The expansion is the thing worth
     * keeping.
     *
     * @var array<string, Zone|null>
     */
    private array $read = [];

    private function __construct(
        private readonly Component $object,
        private readonly int $iterations,
    ) {
    }

    /**
     * The zones this object carries.
     *
     * @param int $iterations The hard limit a carried definition's expansion
     *                        is given (R-CAL-08). **A name out of the
     *                        catalogue spends none of it.**
     */
    public static function in(Component $object, int $iterations = Iterator::ITERATIONS): self
    {
        return new self($object, $iterations);
    }

    /**
     * The zone this name means, or null where the object defines no such name.
     */
    public function named(string $tzid): ?Zone
    {
        return $this->read[$tzid] ??= self::readFrom($this->object, $tzid, $this->iterations);
    }

    /**
     * The zone the object's own definition of this name yields.
     *
     * The name is matched exactly, as §3.2.19 asks: "The value of the 'TZID'
     * property parameter will be equal to the value of the 'TZID' property for
     * the matching time zone definition", and §3.1 makes property values
     * case-sensitive — so a definition written in another case defines
     * something else.
     */
    private static function readFrom(Component $object, string $tzid, int $iterations): ?Zone
    {
        foreach ($object->components('VTIMEZONE') as $zone) {
            if ($zone->property('TZID')?->value() !== $tzid) {
                continue;
            }

            $named = Resolver::resolve($zone);

            if ($named !== null) {
                return Named::of($named);
            }

            return Definition::of($zone, $iterations);
        }

        return null;
    }
}
