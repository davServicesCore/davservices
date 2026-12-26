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

namespace DavServices\CardDav;

use DavServices\Dav\IFile;
use DavServices\Dav\INode;
use DavServices\Dav\IResourceType;
use DavServices\Dav\Tree;
use DavServices\Exception\DavException;
use DavServices\Exception\Forbidden;
use DavServices\Uri\Path;
use DavServices\VObject\Component;
use DavServices\VObject\ParseError;
use DavServices\VObject\Reader;
use DavServices\VObject\Severity;
use DavServices\VObject\Validator;

/**
 * Whether a node of the tree is a card, and which card (RFC 6352 §5.1).
 *
 * > Address object resources contained in address book collections MUST contain
 * > a single vCard component only.
 *
 * **One sentence, and both reports of §8.6 and §8.7 lean on it** — a query
 * searches address objects and a multiget retrieves them, so each needs the
 * same answer to "is this one, and what is in it". Asked in one place, because
 * two copies of the answer would be two chances to disagree about what a
 * client's address book holds.
 *
 * **What is not one is passed over rather than reported.** §8.6 has the
 * response carry "a DAV:response element for each address object that matched
 * the search filter", so a query simply does not see anything else; a multiget,
 * which was asked about a particular href, says so for that href instead. Five
 * ways of not being one reach here: no vCard at all, two of them, none at all,
 * a component of another kind, and a member that is no file to read.
 */
final class AddressObject
{
    private const VCARD = 'VCARD';

    /** §6.3.2.1's precondition for everything a card must be. */
    public const VALID_DATA = '{urn:ietf:params:xml:ns:carddav}valid-address-data';

    /**
     * The one vCard this node holds, or null where it is not an address
     * object.
     */
    public static function of(INode $node): ?Component
    {
        if (!$node instanceof IFile) {
            return null;
        }

        return self::in($node->get());
    }

    /**
     * The one vCard this text holds, or null where it is not a card.
     *
     * The same question asked of bytes rather than of a node, because §6.3.2.1
     * asks it of "the resource submitted in the PUT request" — which is a body
     * on its way in and has no node yet.
     *
     * @param resource|string $text As {@see Reader} takes it
     */
    public static function in(mixed $text): ?Component
    {
        $card = null;

        try {
            foreach ((new Reader($text))->objects() as $object) {
                if ($card !== null) {
                    // A second one is read far enough to know that it is there
                    // and no further: whatever else the file holds, §5.1 has
                    // already been broken and nothing in it is an address
                    // object.
                    return null;
                }

                $card = $object;
            }
        } catch (ParseError) {
            return null;
        }

        // **Compared without regard to case**, because RFC 6350 §6.1.1 says so
        // of this very value: "The content entity MUST begin with the BEGIN
        // property with a value of 'VCARD'. The value is case-insensitive."
        // §6.1.2 says the same of `END` and §3.3 of every name, and
        // {@see \DavServices\VObject\Component} already looks them up that way —
        // a reader that answered only to the shouted spelling would refuse a
        // quiet client's card as no card at all.
        if ($card === null || strcasecmp($card->name(), self::VCARD) !== 0) {
            return null;
        }

        return $card;
    }

    /**
     * **Whether a collection holds address object resources as its direct
     * children**, asked of whatever a deployment published rather than of this
     * library's own classes: a backend answering `CARDDAV:addressbook` in its
     * `DAV:resourcetype` has said so as plainly as {@see AddressBook} does,
     * §5.2 making that element the thing a book reports.
     *
     * 📌 **There is one such kind and no second**, which is where this parts
     * company with
     * {@see \DavServices\CalDav\CalendarObject::containsCalendarObjects()}: a
     * scheduling Inbox holds calendar object resources by RFC 6638 §2.2, and
     * CardDAV has nothing of the sort — no memo read here names a second
     * collection whose children are cards.
     */
    public static function containsAddressObjects(INode $node): bool
    {
        return $node instanceof IResourceType
            && in_array(AddressBook::ADDRESSBOOK, $node->resourceTypes(), true);
    }

    /**
     * **Whether anything above a path holds address object resources**, which
     * is what makes the thing at it one at all.
     *
     * §8.2 forbids a report considering anything else: "servers MUST only
     * consider address object resources contained in address book collections
     * that are targeted by the REPORT based on the value of the Depth request
     * header". A card loose in a folder that no address book holds is therefore
     * not a match a filter rejected — it is no candidate, and §8.6 says the
     * same from the other side, searching "for all address object resources
     * that match a specified filter".
     *
     * 📌 **Anywhere above, not the direct collection alone**, and §5.2
     * restriction (b) is its own reason: a book may hold "collections that are
     * not address book collections", and of those the memo says "This
     * specification does not define how collections contained in an address
     * book collection are used or how they relate to any address object
     * resources contained in the address book collection." Where a memo says in
     * as many words that it defines nothing, there is nothing to obey, and the
     * narrower reading would have this library invent a restriction and
     * silently drop what deployments already store. §8.7 points the same way,
     * its hrefs needing to be "members (not necessarily internal members) of
     * the resource identified by the Request-URI".
     *
     * **Nor is there a question of which book**, (b) forbidding one inside
     * another "at any depth".
     *
     * **A path whose collections are not there is in none**, which is the
     * honest answer rather than an error: a report that fell over on a href
     * pointing nowhere would say nothing about the books it was asked about.
     */
    public static function standsInACollectionOfThem(Tree $tree, string $path): bool
    {
        [$collection] = Path::split($path);

        while ($collection !== '') {
            try {
                if (self::containsAddressObjects($tree->node($collection))) {
                    return true;
                }
            } catch (DavException) {
                return false;
            }

            [$collection] = Path::split($collection);
        }

        return false;
    }

    /**
     * RFC 6352 §6.3.2.1: "(CARDDAV:valid-address-data): The resource submitted
     * in the PUT request, or targeted by a COPY or MOVE request, MUST be valid
     * data for the media type being specified (i.e., MUST contain valid vCard
     * data)."
     *
     * **The charset half, asked of the octets before anything reads them**, and
     * RFC 6350 §3.1 leaves no room to argue about it:
     *
     * > The charset (see [RFC3536] for internationalization terminology) for
     * > vCard is UTF-8 as defined in [RFC3629]. There is no way to override
     * > this. It is invalid to specify a value other than "UTF-8" in the
     * > "charset" MIME parameter (see Section 10.1).
     *
     * So octets no UTF-8 decoder can read are not valid data for the media
     * type, and the door is the only place the question can be asked: this
     * server gives back the octets it was given, so octets it stores are
     * octets it will one day serve.
     *
     * 📌 **This is a plainer case than the calendar one**, which
     * {@see \DavServices\CalDav\CalendarObject::mustBeWrittenInUtf8()} had to
     * argue from "MUST generate" because RFC 5545 §6 also writes a duty to
     * accept US-ASCII. vCard has no second charset to accept and says so in
     * four words.
     *
     * @throws Forbidden If the octets are no UTF-8
     */
    public static function mustBeWrittenInUtf8(string $bytes): void
    {
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return;
        }

        throw new Forbidden(
            'An address object is written in UTF-8 (RFC 6350 §3.1): '
                . 'the CARDDAV:valid-address-data precondition of RFC 6352 §6.3.2.1.',
            self::VALID_DATA,
        );
    }

    /**
     * And the other half of the same precondition: everything the card's own
     * version of vCard asks of what the octets turned out to hold, which is
     * what {@see Validator} answers and nothing on this path ever asked it.
     *
     * **Which rules those are depends on the version**, and
     * {@see Validator::CARDS} is where that is decided — 3.0 asks for an `N`
     * that 4.0 dropped, 4.0 for a place and a count of its `VERSION` that 3.0
     * never asked for. A card reaching
     * here has already passed
     * {@see \DavServices\Plugin\CardDav::mustBeAVersionItKeeps()}, so its
     * version is one this server undertook to read.
     *
     * **A `Severity::Repair` is refused beside a `Severity::Error`**, because
     * both of them name a broken MUST — they differ in whether the
     * specification leaves one way to put it right, and no sentence of RFC
     * 6352 lets this server put a client's submission right instead of
     * refusing it. **A `Severity::Warning` is let through**, because it says
     * nothing is broken.
     *
     * @throws Forbidden If anything in the card breaks a MUST
     */
    public static function mustHoldValidData(Component $card): void
    {
        foreach ((new Validator())->check($card) as $finding) {
            if ($finding->severity() === Severity::Warning) {
                continue;
            }

            throw new Forbidden(
                sprintf(
                    'An address object holds valid vCard data, and this does not at %s: %s '
                        . '(the CARDDAV:valid-address-data precondition of RFC 6352 §6.3.2.1).',
                    $finding->where(),
                    $finding->message(),
                ),
                self::VALID_DATA,
            );
        }
    }
}
