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

namespace DavServices\Acl;

use DateTimeImmutable;
use DavServices\Dav\Acl\PrincipalInfo;
use DavServices\Dav\INode;
use DavServices\Dav\IProperties;
use DavServices\Dav\IResourceType;
use DavServices\Exception\Forbidden;
use DavServices\Xml\Element;

/**
 * One principal, as a resource in the tree (RFC 3744 §4).
 *
 * **That a principal is addressable at all is the idea of RFC 3744.** Rather
 * than a private notion of users, the people a server knows have URLs, and an
 * access control entry points at one of them. A `PROPFIND` on this answers
 * what the person is called and how else to reach them.
 *
 * **One property is offered here, one is answered but never offered, and one
 * this node cannot know.** **`DAV:displayname` is always offered and never
 * empty**, which is RFC 3744 §4's "A principal MUST have a non-empty
 * DAV:displayname property": the backend's answer where there is one, and the
 * member name where nobody has said — see {@see displayName()} for why that
 * floor is a floor and not a remedy.
 * **`DAV:principal-URL` it cannot know**: a node knows its name and nothing
 * about where it hangs ({@see INode}), and a node that guessed at its own URL
 * would send clients to a place that does not answer.
 * **`DAV:alternate-URI-set` it knows and does not offer**, which is a
 * different reason for a similar arrangement: RFC 3744 §4 has the name and
 * value of its four properties "SHOULD NOT be returned by a PROPFIND allprop
 * request", and under that form a node is asked for everything
 * {@see propertyNames()} lists. So this node keeps that name off *that* list
 * and answers it like any other when a request names it — which is the only
 * form it is owed to. Deciding the form is nobody's business here:
 * {@see \DavServices\Plugin\Principals} does it, being the one that knows
 * which question was asked.
 *
 * **Nothing here is written through WebDAV.** Who exists is the application's
 * business — a directory, an identity provider, a table somebody else owns —
 * and a `PROPPATCH` that appeared to rename somebody while the directory kept
 * the old name would be worse than a refusal.
 */
final class Principal implements INode, IProperties, IResourceType
{
    private const DISPLAY_NAME = '{DAV:}displayname';

    private const ALTERNATE_URIS = '{DAV:}alternate-URI-set';

    public function __construct(private readonly PrincipalInfo $principal)
    {
    }

    /**
     * The member name inside the principal collection.
     */
    public function name(): string
    {
        return $this->principal->name();
    }

    /**
     * The groups this principal is **directly** in (RFC 3744 §4.4), by their
     * member names.
     *
     * **The node hands over names, not URLs**, for the same reason it cannot
     * answer `DAV:principal-URL`: a node knows its name and nothing about
     * where it hangs. {@see \DavServices\Plugin\Principals} turns these into
     * hrefs, where the path is known.
     *
     * @return list<string>
     */
    public function memberOf(): array
    {
        return $this->principal->memberOf();
    }

    /**
     * The principals **directly** in this group (§4.3), or null where this
     * server does not say — which §4.3 allows, being the one property of §4
     * that need not be supported at all.
     *
     * @return list<string>|null
     */
    public function members(): ?array
    {
        return $this->principal->members();
    }

    /**
     * Nothing: a backend that cannot say when a principal last changed says
     * so rather than guessing, because an invented time is handed out as
     * `DAV:getlastmodified` and cached by clients.
     */
    public function lastModified(): ?DateTimeImmutable
    {
        return null;
    }

    /**
     * Refuses. Who exists is the application's business, and a principal that
     * vanished from WebDAV while the directory kept it would be a person the
     * server denies and the directory still knows.
     *
     * @throws Forbidden Always
     */
    public function delete(): void
    {
        throw new Forbidden('A principal is not removed through WebDAV.');
    }

    /**
     * RFC 3744 §4: a principal is of `DAV:principal` resource type, which is
     * how a client tells one from any other resource.
     *
     * @return list<string>
     */
    public function resourceTypes(): array
    {
        return ['{DAV:}principal'];
    }

    /**
     * What this principal offers as a property of its own.
     *
     * **There is no principal of which this list is empty**: RFC 3744 §4 has
     * every one of them carry a non-empty `DAV:displayname`, and
     * {@see displayName()} is what makes that true of a principal the backend
     * did not name.
     *
     * `DAV:alternate-URI-set` is **not** here although
     * {@see properties()} answers it, and the class comment says why: this
     * list is what an `allprop` request learns a resource has, and RFC 3744
     * §4 asks for that one to be left out of exactly that. A request that
     * names it is answered as before.
     *
     * @return list<string>
     */
    public function propertyNames(): array
    {
        return [self::DISPLAY_NAME];
    }

    /**
     * What it was given, for the names that were asked about.
     *
     * @param list<string> $names
     *
     * @return array<string, Element|string|null>
     */
    public function properties(array $names): array
    {
        $answers = [];

        if (in_array(self::DISPLAY_NAME, $names, true)) {
            $answers[self::DISPLAY_NAME] = $this->displayName();
        }

        if (in_array(self::ALTERNATE_URIS, $names, true)) {
            $answers[self::ALTERNATE_URIS] = $this->alternateUris();
        }

        return $answers;
    }

    /**
     * **What this principal is called, which is never nothing** (RFC 3744 §4:
     * "A principal MUST have a non-empty DAV:displayname property").
     *
     * **Whoever knows keeps the word.** Where the backend answered, that is
     * the answer; a server that put a login over a chosen name would be doing
     * the very thing §1 asks it to remedy.
     *
     * **An empty answer is nobody having answered.** §4 does not ask for the
     * property but for a *non-empty* one, and a value of spaces is no more
     * "suitable for presentation to a user" (RFC 4918 §15.2) than no value
     * is — a backend reading an attribute that exists and is blank has said
     * nothing about the person. Only the emptiness is tested, never the
     * tidiness: a name of `0` is a name, and the spaces around a real one are
     * a deployment's business, §15.2's value being "Any text."
     *
     * **And the floor is the member name**, the one name this server does
     * know for this principal. §15.2 asks that the value "SHOULD have the
     * same value independent of the Request-URI used to retrieve it", which
     * holds: it is the principal's own name, not a reading of the path that
     * reached it. {@see PrincipalInfo} refuses an empty one, which is what
     * leaves this floor non-empty.
     *
     * **It is a floor and not a remedy.** §1's own example is
     * `http://www.example.com/u/256432`, so a deployment whose member names
     * read like that gains a name no more human-readable than its URL was.
     * §4's MUST is kept either way, and §1's purpose stays where only a
     * deployment can serve it.
     */
    private function displayName(): string
    {
        $given = $this->principal->displayName();

        return $given === null || trim($given) === '' ? $this->principal->name() : $given;
    }

    /**
     * Refuses every change, and says so for each property rather than
     * throwing: `PROPPATCH` reports per property, and a client is owed the
     * name of what it may not change.
     *
     * @param array<string, Element|string|null> $mutations
     *
     * @return array<string, int>
     */
    public function patchProperties(array $mutations): array
    {
        return array_map(static fn (): int => 403, $mutations);
    }

    /**
     * RFC 3744 §4.1, as hrefs. Empty where there is no other address — which
     * says "none", while a missing property would say "this server does not
     * know the question", against §4.1's own "the value is empty if no
     * alternate URI exists for the principal".
     */
    private function alternateUris(): Element
    {
        $set = new Element(self::ALTERNATE_URIS);

        foreach ($this->principal->alternateUris() as $uri) {
            $href = new Element('{DAV:}href');

            $href->appendText($uri);
            $set->append($href);
        }

        return $set;
    }
}
