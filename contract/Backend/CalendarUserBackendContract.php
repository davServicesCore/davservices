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

namespace DavServices\Contract\Backend;

use DavServices\Backend\ICalendarUserBackend;
use PHPUnit\Framework\TestCase;

/**
 * What every directory of calendar users has to do, whatever it keeps them in.
 * R-BE-04.
 *
 * Written once and run against each implementation, because a backend that is
 * exchangeable is only exchangeable if they all behave the same.
 *
 * ## The one thing this interface exists to prevent
 *
 * {@see ICalendarUserBackend} is one seam and not two, and its own words say
 * why:
 *
 * > They are one interface because two seams holding one list can disagree: a
 * > server that answered `mailto:bernard@example.com` as Bernard's address and
 * > then found nobody at that address would be contradicting itself inside one
 * > request.
 *
 * That is the load-bearing case here, and everything else hangs off it. An
 * implementation is free to keep its table in a directory, a database or an
 * identity provider; it is not free to answer differently depending on which
 * way round it is asked.
 *
 * ## Nothing is an answer, not a failure
 *
 * An empty list is RFC 6638 §2.4.1's own — "If not present, then the
 * associated calendar user is not enabled for scheduling on the server" — and
 * null from {@see ICalendarUserBackend::principalFor()} is `caldav-sharing`
 * §5.3.2 read the same way: "the sharee might not be a user on the same
 * server". The interface draws the conclusion for every caller: "a deployment
 * that wires none of this is not broken […] every caller treats that as the
 * answer rather than as a failure." So neither method may throw for something
 * it does not know.
 *
 * ## What this contract deliberately does not ask
 *
 * **No case here compares two spellings of one address**, and that is the
 * interface's instruction rather than an omission:
 *
 * > whether two spellings name one person is a question about people, and only
 * > something that knows them can answer it
 *
 * A case asserting that `MAILTO:` and `mailto:` resolve alike would force a
 * decision the interface hands to the application, and a case asserting they
 * do not would force the opposite one. Both would make this suite refuse
 * implementations that are keeping the contract.
 *
 * For the same reason nothing here asks about the **order** of the addresses.
 * `addressesOf()` promises a `list`, and this checks that it is one; which
 * address comes first is an index's business.
 *
 * **The reference implementations are not for production** (R-BE-05).
 */
abstract class CalendarUserBackendContract extends TestCase
{
    /**
     * A directory holding at least {@see self::knownPrincipal()}.
     */
    abstract protected function backend(): ICalendarUserBackend;

    /**
     * A principal the directory knows, with **at least one** address.
     *
     * Abstract rather than fixed, because the member name is whatever
     * {@see \DavServices\Backend\IPrincipalBackend} takes and this suite
     * cannot invent one that a real directory would hold.
     */
    abstract protected function knownPrincipal(): string;

    /**
     * A principal the directory answers no address for.
     *
     * **Abstract rather than a made-up name.** §2.4.1's "if not present" is a
     * state every directory can be in, but only the directory knows which
     * name puts it there: a string invented here would be a guess, and
     * against a real directory a guess that happens to name somebody turns a
     * green case into a wrong one.
     */
    abstract protected function principalWithoutAddresses(): string;

    /**
     * The URL this directory answers for a principal of that name.
     *
     * **Asked rather than assumed, because the two methods answer in
     * different spaces**: `addressesOf()` takes a member name, and
     * `principalFor()` gives back "a URL and not a name […] a name would have
     * to be joined to a path only `Plugin\Principals` knows". Joining them is
     * the implementation's business, so the round trip below asks the
     * implementation what its own answer should be and then holds it to that.
     */
    abstract protected function urlOf(string $principal): string;

    /**
     * **Every address of a principal leads back to that same principal.**
     *
     * The contradiction the interface was made of: an address published as
     * somebody's and then resolving to nobody, or to somebody else.
     */
    public function testEveryAddressLeadsBackToItsPrincipal(): void
    {
        $backend = $this->backend();
        $principal = $this->knownPrincipal();
        $addresses = $backend->addressesOf($principal);

        self::assertNotSame([], $addresses, 'the known principal has an address');

        foreach ($addresses as $address) {
            self::assertSame(
                $this->urlOf($principal),
                $backend->principalFor($address),
                sprintf('%s leads back to %s', $address, $principal),
            );
        }
    }

    /**
     * **What is published as a list is a list.**
     *
     * `addressesOf()` promises `list<string>`, which is a statement about the
     * keys: a caller may walk them from zero, and §2.4.1 publishes them as
     * `DAV:href*` in that order. A store that filtered its table and handed
     * back the gaps would keep every other promise here and still break a
     * caller that counted.
     *
     * **The keys that came back are compared, not the type they claim.**
     * `array_is_list()` and `array_values()` are both questions static
     * analysis answers before the suite runs, and it answers them out of the
     * very DocBlock under test — while `list<string>` is a promise PHP does
     * not enforce, so a store can hand back gaps, and one did in a hand
     * probe. The keys themselves are a fact about the array that arrived.
     *
     * Nothing here checks that each address is a string:
     * {@see ICalendarUserBackend::principalFor()} takes `string`, so the
     * round trip above puts every one of them through a typed parameter.
     */
    public function testTheAddressesComeBackAsAList(): void
    {
        $addresses = $this->backend()->addressesOf($this->knownPrincipal());

        self::assertNotSame([], $addresses, 'the known principal has an address');
        self::assertSame(
            range(0, count($addresses) - 1),
            array_keys($addresses),
            'the addresses are keyed from zero, with no gaps',
        );
    }

    /**
     * **A principal with no addresses answers with none, and does not throw.**
     *
     * §2.4.1: "If not present, then the associated calendar user is not
     * enabled for scheduling on the server." That is a state, not an error.
     */
    public function testAPrincipalWithoutAddressesAnswersWithAnEmptyList(): void
    {
        self::assertSame(
            [],
            $this->backend()->addressesOf($this->principalWithoutAddresses()),
        );
    }

    /**
     * **An address nobody is at answers null, and does not throw.**
     *
     * `caldav-sharing` §5.3.2: "the sharee might not be a user on the same
     * server - though in that case how invitations are sent or access enabled
     * is out of scope for this specification."
     */
    public function testAnAddressNobodyIsAtAnswersNull(): void
    {
        self::assertNull(
            $this->backend()->principalFor('mailto:nobody.is.here@example.invalid'),
        );
    }

    /**
     * **An empty address is not somebody.**
     *
     * The one spelling that cannot name a person whatever the directory's
     * comparison is, and the one a caller arrives with by accident: an
     * `ATTENDEE` with no value, a sharee field left blank. A store looping
     * over its table with a loose comparison can match the first row on it.
     */
    public function testAnEmptyAddressIsNobody(): void
    {
        self::assertNull($this->backend()->principalFor(''));
    }
}
