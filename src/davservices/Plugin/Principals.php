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

namespace DavServices\Plugin;

use Closure;
use DavServices\Acl\Principal;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\PropFindForm;
use DavServices\Dav\PropFindResult;
use DavServices\Dav\Server;
use DavServices\Exception\Forbidden;
use DavServices\Http\Request;
use DavServices\Uri\Path;
use DavServices\Xml\Element;

/**
 * The three properties that say **where** things are rather than what they
 * are (RFC 3744 §4.2 and §5.8, RFC 5397).
 *
 * Switched on in one line, like everything else here:
 *
 *     (new Principals($server, 'principals'))->register();
 *
 * Each of these is answered by a plugin rather than by a node, and mostly for
 * the same reason: a node knows its name and nothing about where it hangs.
 *
 * **The four of RFC 3744 §4 are answered only to a client that names them**,
 * which is that section's own sentence about the properties it defines: "the
 * name and value of these properties SHOULD NOT be returned by a PROPFIND
 * allprop request". `DAV:alternate-URI-set` is among them and is the one
 * whose value a node really does know — {@see \DavServices\Acl\Principal}
 * answers it when asked by name and keeps it off its own `propname` list,
 * because which form a request has is not a thing a node is told.
 *
 * **`DAV:principal-URL`** is the canonical URL of a principal. A client puts
 * it in an access control entry, so it has to be the URL this server answers
 * on — the same principal mounted at `/dav/` has a different one, and a node
 * that guessed would send clients where nothing answers.
 *
 * **`DAV:principal-collection-set`** is where the principals live, answered
 * on every resource: it is how a client finds the people before it knows any
 * of them. It is also the one of the three this plugin **refuses to let a
 * client write**, RFC 3744 §5.8 opening on "This protected property of a
 * resource" — see {@see self::refuseWhatIsProtected()} for why the refusal
 * belongs to whoever computes the answer.
 *
 * **`DAV:current-user-principal`** (RFC 5397) is who you are. Who that is
 * comes from the application, because authentication is not this plugin's
 * business — and with nobody signed in the answer is `DAV:unauthenticated`,
 * which is what the RFC gives for exactly this case. **Guessing at a
 * principal would be worse than saying nothing:** a client that believed it
 * was somebody would show that person's calendars.
 *
 * **A service clients configure from SRV records owes the other thing**, and
 * says so in one argument:
 *
 *     (new Principals($server, 'principals', $whoIsThere, authenticationIsForced: true))
 *         ->register();
 *
 * RFC 6764 §7 then has its way instead: a `PROPFIND` that would carry the
 * property is refused to a stranger rather than answered, and whoever
 * authenticates turns that refusal into a challenge. It is off until it is
 * asked for, because the same answer RFC 5397 requires is the one a plain
 * WebDAV server owes — {@see self::theForcingReaches()} is where the two
 * memos are kept apart, and why the scope is as narrow as it is.
 */
final class Principals
{
    private const ALTERNATE_URIS = '{DAV:}alternate-URI-set';

    private const PRINCIPAL_URL = '{DAV:}principal-URL';

    private const PRINCIPAL_COLLECTION_SET = '{DAV:}principal-collection-set';

    private const CURRENT_USER = '{DAV:}current-user-principal';

    /**
     * The one method RFC 6764 §6 step 5 describes its bootstrap request with,
     * and the one §7's second bullet names in quotes.
     */
    private const BOOTSTRAP = 'PROPFIND';

    private const GROUP_MEMBERSHIP = '{DAV:}group-membership';

    private const GROUP_MEMBER_SET = '{DAV:}group-member-set';

    /**
     * RFC 4918 §16, which RFC 3744 §5.1.2 marshals a refusal with.
     */
    private const CANNOT_MODIFY_PROTECTED = '{DAV:}cannot-modify-protected-property';

    /**
     * **The two of these properties that no client may write**, each said so
     * by the memo that defines it: RFC 3744 §5.8 opens on "This protected
     * property of a resource", and RFC 5397 §3 has "Protected: This property
     * is computed on a per-request basis, and therefore is protected."
     *
     * The other three of RFC 3744 §4 are a principal's own, and a write to
     * one of them on a principal is refused by the principal:
     * {@see \DavServices\Acl\Principal::patchProperties()} answers `403` to
     * every mutation it is handed. They are not listed here, because on
     * anything else they are a write to a name this plugin never answers
     * there.
     *
     * @var list<string>
     */
    private const NOBODY_MAY_WRITE = [
        self::PRINCIPAL_COLLECTION_SET,
        self::CURRENT_USER,
    ];

    /** @var Closure(Request): ?string */
    private readonly Closure $whoIsThere;

    private ?Request $request = null;

    /**
     * @param string $principalsAt Where the principal collection is mounted,
     *                             as a path inside the tree; nothing in this
     *                             library assumes one, which is why it is
     *                             said here
     * @param (callable(Request): ?string)|null $whoIsThere What the
     *                                                      application knows
     *                                                      about who is
     *                                                      signed in, as the
     *                                                      path of their
     *                                                      principal. Asked
     *                                                      per request,
     *                                                      because that is
     *                                                      what changes; null
     *                                                      answers
     *                                                      `DAV:unauthenticated`
     * @param bool $authenticationIsForced Whether RFC 6764 §7 has its way
     *                                     over RFC 5397 §3: a `PROPFIND`
     *                                     that would carry
     *                                     `DAV:current-user-principal` is
     *                                     refused to a stranger rather
     *                                     than answered. **A service
     *                                     clients configure from SRV
     *                                     records owes this**; a plain
     *                                     WebDAV server owes the
     *                                     opposite, which is why it is
     *                                     off until it is asked for
     */
    public function __construct(
        private readonly Server $server,
        private readonly string $principalsAt = 'principals',
        ?callable $whoIsThere = null,
        private readonly bool $authenticationIsForced = false,
    ) {
        $this->whoIsThere = $whoIsThere === null
            ? static fn (Request $request): ?string => null
            : $whoIsThere(...);
    }

    /**
     * Switches the three properties on.
     *
     * **It announces no compliance class.** It used to say `access-control`,
     * and that was untrue: RFC 3744 §7.2 makes the value mean that the server
     * "supports all MUST level requirements and REQUIRED features specified
     * in this document", and principal properties are §4 alone — none of the
     * access control properties of §5, none of the enforcement of §6, none of
     * §7.1.1's `DAV:need-privileges`, none of §9's reports. RFC 5397, the
     * other half of what this answers, defines no compliance token at all.
     *
     * A server that really does support access control says so through
     * {@see Acl}, which owes what the word promises.
     */
    public function register(): void
    {
        $events = $this->server->events();

        $events->on(BeforeMethod::class, $this->rememberTheRequest(...));
        $events->on(PropertiesRequested::class, $this->describe(...));
        $events->on(PropertiesChanging::class, $this->refuseWhatIsProtected(...));

        // What the application knows about who is signed in is answered on
        // the one event everything asks, rather than kept here: more than one
        // part of this library needs it, and two ideas of who somebody is
        // would be two answers that can disagree.
        $events->on(CurrentPrincipalRequested::class, $this->nameWhoIsThere(...));
    }

    /**
     * Answers the one question about identity with whatever the application
     * was given to answer it with.
     *
     * A plugin that authenticates answers the same event instead, and then
     * this one has nothing to say (R-ARC-02).
     */
    public function nameWhoIsThere(CurrentPrincipalRequested $event): void
    {
        $path = ($this->whoIsThere)($event->request());

        if ($path !== null) {
            $event->answerWith($path);
        }
    }

    /**
     * Keeps the request being answered, because who is signed in is a
     * property of the request rather than of the tree.
     */
    public function rememberTheRequest(BeforeMethod $event): void
    {
        $this->request = $event->request();
    }

    /**
     * **These properties are protected, and this is the plugin that computes
     * them**, so this is where a client is told so.
     *
     * The section opens on it: "This protected property of a resource
     * contains a set of URLs that identify the root collections that contain
     * the principals that are available on the server that implements this
     * resource." RFC 4918 §15 settles what that means for a `PROPPATCH` —
     * "A protected property is one that cannot be changed with a PROPPATCH
     * request" — and RFC 3744 §5.1.2 shows the marshalling for a sibling
     * property of the same section: a `207` whose `propstat` for the name
     * carries `403` and `DAV:cannot-modify-protected-property`.
     *
     * **A stored value would have been read by nobody and believed by
     * everybody.** {@see self::describe()} answers this property on every
     * resource, before a node or a property store is asked, so a client whose
     * write was taken would be told it had moved the principal collection and
     * then be handed the real location on the next `PROPFIND`.
     *
     * **It is this plugin's and not {@see Acl}'s**, though the property is
     * §5's: a plugin refuses what it answers. The other seven are refused
     * there, where they are computed, so a server mounting one plugin and not
     * the other never refuses a write it cannot make good on.
     *
     * **And `DAV:current-user-principal` for the same reason**, which went
     * unrefused until 24.12.2026. RFC 5397 §3: "Protected: This property is
     * computed on a per-request basis, and therefore is protected." Measured
     * before it was believed: a `PROPPATCH` setting it was answered `200`, the
     * node kept an {@see Element} under the name, and the next `PROPFIND`
     * handed back `DAV:unauthenticated` all the same, because
     * {@see self::describe()} answers before any store or node is asked. 📌 It
     * is the **node** that kept it rather than a property store, which is why
     * this refusal cannot live in {@see DeadProperties}: that plugin steps
     * aside for a node holding its own properties, and a server without it has
     * the same hole.
     *
     * **A `DAV:remove` is refused on the same footing as a `DAV:set`**, and
     * {@see \DavServices\Dav\PropPatchResult::mutations()} is what makes that
     * so — every mutation rather than the ones still **open**, so a store that
     * has already claimed the name does not get to keep it. RFC 4918 §15
     * names the method and not the instruction — "A protected property is one
     * that cannot be changed with a PROPPATCH request" — so a guard reading
     * only what a request writes would let a client empty the property
     * instead.
     */
    private function refuseWhatIsProtected(PropertiesChanging $event): void
    {
        $result = $event->result();
        $mutations = $result->mutations();

        foreach (self::NOBODY_MAY_WRITE as $name) {
            if (array_key_exists($name, $mutations)) {
                $result->set($name, 403, self::CANNOT_MODIFY_PROTECTED);
            }
        }
    }

    /**
     * Answers whichever of them was asked for.
     */
    public function describe(PropertiesRequested $event): void
    {
        $result = $event->result();
        $node = $event->node();

        if ($node instanceof Principal) {
            $this->describeThePrincipal($result, $node);
        }

        if ($result->wasNamed(self::PRINCIPAL_COLLECTION_SET)) {
            $result->set(
                self::PRINCIPAL_COLLECTION_SET,
                $this->holdingHref(self::PRINCIPAL_COLLECTION_SET, $this->principalsAt),
            );
        }

        // **Not this one**, and that is the scope of both sentences rather
        // than an exception to them. `DAV:current-user-principal` is
        // RFC 5397's, so neither §4's "the following additional properties"
        // nor §5's "the properties defined in this section" reaches it — and
        // neither does the reason both give, "expensive … to retrieve access
        // control information": it is one href this server is holding already.
        if ($result->wants(self::CURRENT_USER)) {
            $this->describeTheCurrentUser($result);
        }
    }

    /**
     * The three properties only a principal has.
     *
     * **`DAV:group-membership` is always answered** (RFC 3744 §4.4 makes
     * support REQUIRED), and it names the groups this principal is *directly*
     * in — §4.4's own word. A client wanting the rest is told by §4.4 to ask
     * those groups in turn, which is what `DAV:expand-property` is for; a
     * server answering the whole chain here would be lying to a client doing
     * exactly what it was told, and counting some groups twice.
     *
     * **`DAV:group-member-set` is answered only where the backend says.**
     * §4.3 is the one property of §4 without "Support for this property is
     * REQUIRED", so a directory that will not hand out rosters is within its
     * rights — and a `404` is how this server passes that on, rather than an
     * empty set, which would claim the group has nobody in it.
     */
    private function describeThePrincipal(PropFindResult $result, Principal $node): void
    {
        if ($result->wasNamed(self::ALTERNATE_URIS)) {
            // §4.1's value is the node's own, and it is asked for it here
            // rather than through its own `propertyNames()`, which keeps the
            // name off an `allprop` answer. A `propname` request is asked for
            // too, costing one array read the node has the answer to already:
            // nothing of §4's "expensive … to retrieve access control
            // information" is paid, and {@see PropFindResult::byStatus()}
            // drops the value that form carries none of.
            $result->set(
                self::ALTERNATE_URIS,
                $node->properties([self::ALTERNATE_URIS])[self::ALTERNATE_URIS] ?? null,
            );
        }

        if ($result->wasNamed(self::PRINCIPAL_URL)) {
            $result->set(self::PRINCIPAL_URL, $this->holdingHref(self::PRINCIPAL_URL, $result->path()));
        }

        if ($result->wasNamed(self::GROUP_MEMBERSHIP)) {
            $result->set(self::GROUP_MEMBERSHIP, $this->holdingMembers(self::GROUP_MEMBERSHIP, $node->memberOf()));
        }

        $members = $node->members();

        if ($members !== null && $result->wasNamed(self::GROUP_MEMBER_SET)) {
            $result->set(self::GROUP_MEMBER_SET, $this->holdingMembers(self::GROUP_MEMBER_SET, $members));
        }
    }

    /**
     * One property holding an href per principal, built from the member names
     * the backend gave — the node knows those, and only the server knows
     * where the principal collection is mounted.
     *
     * @param list<string> $names
     */
    private function holdingMembers(string $name, array $names): Element
    {
        $property = new Element($name);

        foreach ($names as $member) {
            $href = new Element('{DAV:}href');

            $href->appendText($this->server->href(Path::join($this->principalsAt, $member)));
            $property->append($href);
        }

        return $property;
    }

    /**
     * RFC 5397: the principal of whoever is signed in, or
     * `DAV:unauthenticated` where nobody is — **unless this is the one
     * request RFC 6764 §7 will not have answered to a stranger**, and then
     * nothing is answered at all.
     *
     * §7's second bullet: "Servers MUST force authentication for "PROPFIND"
     * requests that retrieve the DAV:current-user-principal property to
     * ensure that the value of the DAV:current-user-principal property
     * returned corresponds to the principal-URL of the user making the
     * request." RFC 5397 §3 says the other thing of the same property: "When
     * authentication has not been done or has failed, this property MUST
     * contain the DAV:unauthenticated pseudo-principal." Both are MUSTs, and
     * {@see self::theForcingReaches()} is where the two are kept apart.
     *
     * **It refuses rather than raising a `401`.** RFC 9110 §15.5.2 will not
     * have that status without "at least one challenge applicable to the
     * target resource", and this plugin knows no scheme to challenge with;
     * {@see \DavServices\Plugin\Auth\Basic} turns a refusal met by a
     * stranger into the challenge where there is one to make. 📌 **Not
     * `Unauthorized`**, then, though the status is what a client should end
     * up with: raised here it would promise a header this plugin cannot
     * write, and a `401` without one breaks the memo that defines it.
     *
     * **And it names no privilege**, which is a MUST kept rather than one
     * skipped. RFC 3744 §7.1.1: "If an HTTP method fails due to insufficient
     * privileges, the response body to the "403 Forbidden" error MUST contain
     * the <DAV:error> element, which in turn contains the
     * <DAV:need-privileges> element". Nothing failed for want of a privilege
     * here, so the antecedent is false — and the element wants "which
     * resource had insufficient privileges, and what the lacking privileges
     * were", of which there are none to name. A client told it needed
     * `DAV:read` would go looking for an access control entry that was never
     * the matter.
     */
    private function describeTheCurrentUser(PropFindResult $result): void
    {
        $path = $this->whoIsSignedIn();

        if ($path !== null) {
            $result->set(self::CURRENT_USER, $this->holdingHref(self::CURRENT_USER, $path));

            return;
        }

        if ($this->theForcingReaches($result)) {
            // One literal rather than two joined: how a sentence is wrapped
            // in the source is not a promise, and a mutant that only swaps
            // the halves of a concatenation is a mutant no case can tell from
            // the original.
            throw new Forbidden(
                'RFC 6764 §7: this server authenticates a PROPFIND that retrieves DAV:current-user-principal, so that the principal it names is the one who asked.',
            );
        }

        $answer = new Element(self::CURRENT_USER);

        $answer->append(new Element('{DAV:}unauthenticated'));

        $result->set(self::CURRENT_USER, $answer);
    }

    /**
     * Whether RFC 6764 §7's forcing reaches the request being answered, with
     * nobody signed in.
     *
     * **The scope is §6 step 5's own request**, which is where the bullet's
     * "PROPFIND" is described: "The client does a "PROPFIND" [RFC4918]
     * request with the request URI set to the initial "context path". … The
     * server will use the HTTP authentication procedure outlined in [RFC2617]
     * or use some other appropriate authentication schemes to authenticate
     * the user." That sentence is the bullet seen from the client's side, and
     * it is about one method.
     *
     * 📌 **So a `REPORT` asking for the property is left alone**, and so is
     * a round of property gathering outside a request altogether. Forcing
     * there would be forcing where §7 does not reach — and RFC 5397 §3's MUST
     * still does, which makes over-forcing a breach rather than extra care.
     * The purpose clause is kept all the same: `DAV:unauthenticated` names
     * nobody, so no client is ever handed somebody else's principal-URL.
     *
     * 📌 **A `propname` request is left alone too.** It retrieves the name
     * and no value, and the bullet's purpose is the value — "the value of the
     * DAV:current-user-principal property returned". RFC 4918 §9.1 makes that
     * form how a client finds the expensive properties at all, so refusing it
     * would take away the remedy the memo offers for withholding a value. An
     * `allprop` request is **not** left alone: this server answers the value
     * to one, for the reasons written at {@see self::describe()}, so such a
     * request does retrieve the property.
     */
    private function theForcingReaches(PropFindResult $result): bool
    {
        return $this->authenticationIsForced
            && $result->form() !== PropFindForm::NamesOnly
            && $this->request?->method() === self::BOOTSTRAP;
    }

    /**
     * The principal of whoever is signed in, asked of the one event
     * everything asks — or null, which is a stranger and a request nobody has
     * seen alike.
     */
    private function whoIsSignedIn(): ?string
    {
        return $this->request === null
            ? null
            : $this->server->events()->emit(new CurrentPrincipalRequested($this->request))->principal();
    }

    /**
     * One property holding one `DAV:href`, which is the shape RFC 3744 gives
     * all three of these — and the URL is made by the server, because only it
     * knows where it is mounted.
     */
    private function holdingHref(string $name, string $path): Element
    {
        $property = new Element($name);
        $href = new Element('{DAV:}href');

        $href->appendText($this->server->href($path));
        $property->append($href);

        return $property;
    }
}
