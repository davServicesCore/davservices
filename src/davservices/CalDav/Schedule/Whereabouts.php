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

namespace DavServices\CalDav\Schedule;

use DavServices\Acl\Principal;
use DavServices\Dav\ICollection;
use DavServices\Dav\INode;
use DavServices\Dav\IResourceType;
use DavServices\Dav\Property\Answers;
use DavServices\Dav\PropFindForm;
use DavServices\Dav\Server;
use DavServices\Exception\DavException;
use DavServices\Uri\MalformedPath;
use DavServices\Uri\Path;
use DavServices\Xml\Element;

/**
 * Where a calendar user, their homes and their scheduling collections are.
 *
 * **Everything RFC 6638 does begins with a lookup, and §2.4.1 says which.**
 *
 * > This property is needed to map calendar user addresses in iCalendar data
 * > to principal resources and their associated scheduling Inbox and Outbox
 * > collections.
 *
 * So an address becomes a principal, a principal names calendar homes
 * (RFC 4791 §6.2.1), and a home holds the collections §2.1.1, §2.2.1 and §4.3
 * ask after. Each step is here once, because two readings of one href are two
 * chances to disagree about whose it is.
 *
 * **Read through {@see Answers} rather than off a node**, which is the one way
 * this server finds out what it says about a property: it is where a dead
 * property store is reached and where access control gets the first word. A
 * deployment answers these properties from its own store, and this reads what
 * it answered.
 *
 * **Two users and one reading.** {@see \DavServices\Plugin\Scheduling} asks
 * these questions of a resource being written, and {@see LocalTransport} asks
 * the same ones of a recipient — so they sit in one place rather than in two
 * that could drift apart. Nothing here decides anything: it answers where
 * something is, and the sections that say what to do with it are the callers'.
 */
final class Whereabouts
{
    /** RFC 4791 §6.2.1's property, which names where somebody keeps calendars. */
    private const CALENDAR_HOME_SET = '{urn:ietf:params:xml:ns:caldav}calendar-home-set';

    /** §2.4.1's property: the addresses a calendar user is reachable at. */
    private const ADDRESS_SET = '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set';

    private const HREF = '{DAV:}href';

    /**
     * §9.2's property on an Inbox, which §4.3 reads to decide where a new
     * scheduling object resource goes.
     */
    private const DEFAULT_CALENDAR = '{urn:ietf:params:xml:ns:caldav}schedule-default-calendar-URL';

    public function __construct(private readonly Server $server)
    {
    }

    /**
     * The path inside this tree that an href names, or null where it names
     * none.
     *
     * **One resolution for every href this plugin reads**, and they all come
     * from somewhere this server does not control: a store's `DAV:owner`, a
     * directory's principal URL, another plugin's `calendar-home-set`, a
     * default calendar somebody configured. Two of them failing in two
     * different ways is how a server ends up more trusting of one than of the
     * other.
     *
     * Both refusals are the same answer here. {@see Path::normalise()} throws
     * where the target climbs above the root or decodes into a name that
     * cannot be addressed; {@see Server::pathOf()} throws where it lies
     * outside what this server is mounted at. Neither names anything this
     * server can reach.
     */
    public function pathOf(string $href): ?string
    {
        try {
            return $this->server->pathOf($href);
        } catch (DavException | MalformedPath) {
            return null;
        }
    }


    /**
     * The principal this URL names, with its path, or null where it names
     * none.
     *
     * **Both, from one resolution**, which is what the callers need: one that
     * had the node and wanted the path would have to resolve the URL again,
     * and two resolutions of one URL are two chances to disagree about whose
     * it is. The same shape {@see Sharing::principalAt()} has.
     *
     * Null wherever that leads nowhere: a URL this server cannot address, a
     * path outside its tree, nothing there, or something there that is no
     * principal. All four are a directory answering with something this server
     * cannot deliver to, and the caller treats them alike.
     *
     * @return array{string, Principal}|null
     */
    public function principalAt(string $url): ?array
    {
        $path = $this->pathOf($url);

        if ($path === null || !$this->server->tree()->exists($path)) {
            return null;
        }

        $node = $this->server->tree()->node($path);

        return $node instanceof Principal ? [$path, $node] : null;
    }


    /**
     * The path of the collection of this kind in the principal's calendar
     * home, or null where there is none.
     *
     * Each home is asked in the order the property names them, and the first
     * such collection is the answer: RFC 4791 §6.2.1 allows more than one home,
     * its Purpose naming "the URL of any WebDAV collections that contain
     * calendar collections owned by the associated principal resource" and its
     * definition reading `<!ELEMENT calendar-home-set (DAV:href*)>` — while
     * §2.1.1 and §2.2.1 each hold a single `DAV:href`, so the question is which
     * one, and the first is the only answer this server can give without a rule
     * the memo does not state.
     *
     * 📌 **It used to be argued from a sentence that is in no memo.** "There
     * can be multiple" was quoted here, and in three tests, as RFC 4791
     * §6.2.1's; neither it nor the longer form "There can be multiple calendar
     * collection home sets per user." occurs in that memo or in any of the
     * thirty-seven this project holds. The plural and the `*` are what say it,
     * and they say it in the memo's own words.
     */
    public function find(string $kind, string $principal, Principal $node): ?string
    {
        return $this->collectionsOf($kind, $principal, $node)[0][0] ?? null;
    }


    /**
     * Every collection of this kind in the principal's calendar homes, with
     * its path, in the order the homes name them.
     *
     * One walk for three questions: §2.1.1's Outbox, §2.2.1's Inbox, and
     * §4.3's calendars. The first two want the first of them and the third
     * wants all — §4.1 looking for a resource "belonging to the 'Attendee'"
     * wherever it is — so the walk answers in full and
     * {@see self::find()} takes the first.
     *
     * **A collection, and not merely something that says it is one.** §2.1,
     * §2.2 and RFC 4791 §4.2 each call these collections, so a store that
     * publishes one of their resource types on anything else has published
     * nothing this server can use: nowhere to deliver to, and nothing to list.
     *
     * The nodes come back with the paths, because every caller needs both and
     * fetching the node again from a path is a second lookup that can disagree
     * with the first.
     *
     * @return list<array{string, ICollection}>
     */
    public function collectionsOf(string $kind, string $principal, Principal $node): array
    {
        $homes = Answers::about(
            $this->server->events(),
            $principal,
            $node,
            PropFindForm::Named,
            [self::CALENDAR_HOME_SET],
        )->byStatus()[200][self::CALENDAR_HOME_SET] ?? null;

        $found = [];

        foreach (self::hrefsIn($homes) as $home) {
            $found = [...$found, ...$this->theOnesIn($kind, $home)];
        }

        return $found;
    }


    /**
     * The children of this home whose resource type carries that kind.
     *
     * @return list<array{string, ICollection}>
     */
    private function theOnesIn(string $kind, string $home): array
    {
        $path = $this->pathOf($home);

        if ($path === null || !$this->server->tree()->exists($path)) {
            return [];
        }

        $node = $this->server->tree()->node($path);

        if (!$node instanceof ICollection) {
            return [];
        }

        $found = [];

        foreach ($node->children() as $child) {
            if ($child instanceof ICollection && self::isOfKind($child, $kind)) {
                $found[] = [Path::join($path, $child->name()), $child];
            }
        }

        return $found;
    }


    /**
     * Every `DAV:href` such a property holds, in order.
     *
     * Three properties are read this way — §2.4.1's addresses, RFC 4791
     * §6.2.1's calendar homes and `DAV:owner` — and all three hold hrefs and
     * nothing else. **What is in them is read rather than assumed**, because
     * whatever answered is another plugin or a store: an element of some other
     * name is not an href, and one that arrives pretty-printed carries its own
     * indentation.
     *
     * @return list<string>
     */
    public static function hrefsIn(mixed $property): array
    {
        if (!$property instanceof Element) {
            return [];
        }

        $hrefs = [];

        foreach ($property->children() as $child) {
            if ($child->name() === self::HREF) {
                $hrefs[] = trim($child->text());
            }
        }

        return $hrefs;
    }


    /**
     * The calendar user addresses of the owner of a collection (§2.4.1).
     *
     * Read through {@see Answers} rather than off the node, because that is
     * the one way this server finds out what it says about a property: it is
     * where a dead property store is reached and where access control gets
     * the first word. The same reading {@see Sharing::sharerOf()} makes of
     * §5.5.5.
     *
     * An empty answer is §2.4.1's own: "If not present, then the associated
     * calendar user is not enabled for scheduling on the server." A calendar
     * whose owner has no addresses holds no scheduling object resources,
     * which is what {@see SchedulingObject::in()} makes of an empty list.
     *
     * **The owner is passed in rather than looked up here**, because every
     * caller goes on to need them: §6.2.2 has the sending privilege granted
     * on *their* Outbox and §6.1.4 asks on *their* standing, and finding them
     * twice would be two readings of `DAV:owner` that a store is free to
     * answer differently.
     *
     * @param array{string, Principal} $owner Their principal, with its path,
     *                                        as the caller read `DAV:owner`
     *
     * @return list<string>
     */
    public function addressesOf(array $owner): array
    {
        [$where, $who] = $owner;

        return self::hrefsIn(
            Answers::about($this->server->events(), $where, $who, PropFindForm::Named, [self::ADDRESS_SET])
                ->byStatus()[200][self::ADDRESS_SET] ?? null,
        );
    }


    /**
     * Whether this node says it is of that kind.
     */
    public static function isOfKind(INode $node, string $kind): bool
    {
        return $node instanceof IResourceType && in_array($kind, $node->resourceTypes(), true);
    }

    /**
     * The path §9.2's property names on this Inbox, or null where it names
     * none.
     *
     * > If present, it contains zero or one DAV:href XML elements. When a
     * > DAV:href element is present, its value indicates a URL to a calendar
     * > collection that is used as the default calendar. When no DAV:href
     * > element is present, it indicates that there is no default calendar. In
     * > the absence of this property, there is no default calendar.
     *
     * So all three of those come back as null here, and the caller cannot tell
     * them apart — nor needs to, §9.2 making them one answer.
     *
     * **Read through {@see Answers} rather than from the node**, for the reason
     * {@see self::addressesOf()} gives: that is the one way this
     * server finds out what it says about a property. The property is nobody's
     * to answer here — §9.2 makes it "MAY be defined" and "MAY be protected",
     * which is a deployment's decision — and a deployment that keeps a default
     * calendar says so from its own store.
     */
    public function defaultCalendarAt(string $inbox): ?string
    {
        $href = Whereabouts::hrefsIn(
            Answers::about(
                $this->server->events(),
                $inbox,
                $this->server->tree()->node($inbox),
                PropFindForm::Named,
                [self::DEFAULT_CALENDAR],
            )->byStatus()[200][self::DEFAULT_CALENDAR] ?? null,
        )[0] ?? null;

        return $href === null ? null : $this->pathOf($href);
    }

}
