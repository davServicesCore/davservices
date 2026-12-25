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

use DavServices\Acl\GroupResolver;
use DavServices\Acl\IAclWriter;
use DavServices\Acl\IPrivilegeResolver;
use DavServices\Acl\IPrivileges;
use DavServices\Acl\Method\Acl as AclMethod;
use DavServices\Acl\Privilege;
use DavServices\Acl\PrivilegesDefinedHere;
use DavServices\Acl\PrivilegeSet;
use DavServices\Acl\Report\AclPrincipalPropSet;
use DavServices\Acl\Report\PrincipalMatch;
use DavServices\Acl\Report\PrincipalPropertySearch;
use DavServices\Acl\Report\PrincipalSearchPropertySet;
use DavServices\Acl\SearchableProperty;
use DavServices\Dav\Event\BeforeBind;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\BeforeMove;
use DavServices\Dav\Event\BeforeUnbind;
use DavServices\Dav\Event\BeforeWriteContent;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\ListingMembers;
use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Event\PrivilegeNeeded;
use DavServices\Dav\Event\PropertiesChanging;
use DavServices\Dav\Event\PropertiesRequested;
use DavServices\Dav\INode;
use DavServices\Dav\IProperties;
use DavServices\Dav\Method\Report;
use DavServices\Dav\PropFindForm;
use DavServices\Dav\PropFindResult;
use DavServices\Dav\Report\ExpandProperty;
use DavServices\Dav\Server;
use DavServices\Event\EventEmitter;
use DavServices\Exception\DavException;
use DavServices\Exception\Forbidden;
use DavServices\Exception\NotFound;
use DavServices\Http\Request;
use DavServices\Uri\Path;
use DavServices\Xml\Element;

/**
 * What a client is told about access control (RFC 3744 §5, R-ACL-01).
 *
 * Switched on with the resolver that knows an application's own rules:
 *
 *     (new Acl($server, new MemoizingPrivilegeResolver($yourResolver)))->register();
 *
 * It does two things, and they are two halves of the same idea. It **reports**
 * what a client may do, and it **refuses** what it may not (R-ACL-05).
 *
 * **Fail closed:** what was not granted is refused. A server that let a
 * request through because no rule mentioned it would be a server whose rules
 * are a suggestion. Nothing here reaches into a method class — every check
 * hangs on a seam that was already there, the same as the lock enforcement
 * before it, because a write that could not be caught would mean a missing
 * seam rather than a special case.
 *
 * **`DAV:bind` and `DAV:unbind` belong to the collection, not to the member**
 * (§3.9, §3.10). Creating a file is a change to the collection it appears in,
 * and a server that asked the member instead would be asking about something
 * that does not exist yet.
 *
 * **Hiding is two things.** Refusing to read a resource is half of it; the
 * other half is that the listing of its parent must not name it (R-ACL-06),
 * or the client has been told the thing exists. Whether the refusal itself is
 * `403` or `404` is the deployment's choice.
 *
 * Four of the five properties are easy to get wrong in a way that looks
 * right:
 *
 * **`DAV:supported-privilege-set` is nested** (§5.3). It is the tree written
 * as a tree, with the description and the language the DTD requires. A flat
 * list would tell a client that `DAV:write` and `DAV:bind` are unrelated,
 * which is the one thing the tree exists to say they are not.
 *
 * **`DAV:current-user-privilege-set` is everything the asker may do** (§5.4),
 * aggregates and all: a client greys out the buttons it must not offer from
 * this, and reporting only what was granted by name would hide half of it.
 * All but the abstract ones, that is — §5.4 asks each element to "identify a
 * non-abstract privilege", and §5.4.1 keeps the two apart: one is held and
 * not named.
 *
 * **`DAV:acl` is the other direction** (§5.5), and reports the entries as
 * somebody wrote them rather than what they come to — an administrator
 * reading it is reading their own list back.
 *
 * **`DAV:inherited-acl-set` is empty rather than missing** (§5.7). Nothing in
 * this library inherits a list, and an empty element says so where a `404`
 * would say the server does not know the question.
 *
 * **Two of the five are guarded by a privilege of their own**, and the memo
 * gives each of them one sentence: §3.6 has "The DAV:read-acl privilege
 * controls the use of PROPFIND to retrieve the DAV:acl property of the
 * resource", §3.7 the same for `DAV:current-user-privilege-set`. Whoever does
 * not hold the privilege is answered `403` for that property and gets the
 * other four as before, because §3.6 controls the retrieval of *that
 * property* and not the use of `PROPFIND`. §12.2 is a security section about
 * what the first of them protects: a world-readable `DAV:acl` allows "an
 * exhaustive search for those resources that have inadvertently left
 * themselves in a vulnerable state".
 *
 * **Whoever may read the list is named in it**, so the empty `DAV:acl` and the
 * empty `DAV:current-user-privilege-set` cannot be reached through the
 * protocol any more: the entry that grants the privilege is itself an entry,
 * and a set holding the privilege is not empty.
 *
 * **`DAV:owner` and `DAV:group` are the backend's to say, and this plugin
 * lays the floor under them.** Who owns a resource is not something a library
 * can work out, so whatever answers it — a listener of the deployment's, a
 * property store, the node itself — is heard first and keeps the answer; what
 * this adds is the empty element for a resource nobody spoke for, which is
 * what §5.1 and §5.2 allow a server with no such information to return. The
 * alternative was the `404` this server used to give, and §5 does not offer
 * it: "HTTP resources that support the WebDAV Access Control Protocol MUST
 * contain the following properties."
 *
 * **None of the eight is offered to an `allprop` request** (§5), which says
 * why in the same breath: retrieving access control information "is
 * expensive, for many servers". A client that names one is answered, and a
 * `propname` request is given the names without any of them being worked out
 * — that form carries no values at all (RFC 4918 §9.1), so working them out
 * would be paying the price the memo warns of for an answer nobody reads.
 *
 * **And none of the seven may be written** (§5.1.2, RFC 4918 §15). Five of
 * them this server computes, so a stored value would be shadowed and the
 * client misled; the other two are read back by {@see Sharing} and
 * {@see Scheduling} as the truth about whose resource this is, which a sharee
 * holding `DAV:write-properties` would otherwise get to decide.
 */
final class Acl
{
    /**
     * **RFC 4918 §8.1: "Servers MUST return authorization errors in
     * preference to other errors."** The memo gives the reason and the
     * example in the same breath: "This avoids leaking information about
     * protected resources (e.g., a client that finds that a hidden resource
     * exists by seeing a 423 Locked response to an anonymous request to the
     * resource)."
     *
     * That example is this library's own arrangement. {@see \DavServices\Plugin\Locks}
     * listens to the same write seams as the guards below, and until
     * 08.12.2026 both took {@see EventEmitter::DEFAULT_PRIORITY}: measured on
     * an anonymous `PUT` to a path somebody else held, registering the lock
     * plugin first answered `423` and registering this one first answered
     * `403`. **An answer RFC 4918 settles was decided by the order two lines
     * happened to be written in** — and the leaking order was the one this
     * repository wrote down itself.
     *
     * So the order is set here rather than by whoever wires the application
     * together, for the reason {@see \DavServices\Dav\Method\Report} gives
     * for its own: it decides an answer rather than a convenience.
     *
     * **What it does not promise.** A listener that names a lower number
     * still runs earlier. That is deliberate: a deployment which has said
     * out loud that something comes first is making a choice, and silently
     * outranking it would be this library deciding what a deployment already
     * decided. What is closed is the case where nobody chose anything.
     */
    private const BEFORE_EVERY_OTHER_GUARD = EventEmitter::DEFAULT_PRIORITY - 1;

    /**
     * **A floor is not an answer, so it is laid last.**
     *
     * `DAV:owner` and `DAV:group` say something this library cannot work out
     * — §5.1 has the owner be "a particular principal", and which principal
     * that is lives in the deployment, in a property store, or in the node.
     * Each of those answers through a listener or through {@see IProperties},
     * and the first answer for a property stands
     * ({@see \DavServices\Dav\Property\Answers}), so a floor registered at
     * the usual priority would silence whoever actually knows.
     *
     * Hence the one number above the default. It is the mirror of
     * {@see self::BEFORE_EVERY_OTHER_GUARD} and makes the same promise no
     * further: a listener that names a higher number still runs later, which
     * is a deployment's right.
     */
    private const AFTER_EVERY_OTHER_ANSWER = EventEmitter::DEFAULT_PRIORITY + 1;

    private const OWNER = '{DAV:}owner';

    private const GROUP = '{DAV:}group';

    private const SUPPORTED = '{DAV:}supported-privilege-set';

    private const CURRENT_USER = '{DAV:}current-user-privilege-set';

    private const ACL = '{DAV:}acl';

    private const RESTRICTIONS = '{DAV:}acl-restrictions';

    private const INHERITED = '{DAV:}inherited-acl-set';

    /**
     * The five of §5.3 to §5.7, which this plugin works out for itself.
     *
     * They are a list rather than five `if`s because three questions are
     * asked of all five together: whether a `propname` request has to pay for
     * them, whether an `allprop` request is offered them, and whether a
     * client may write them.
     */
    private const WHAT_IT_COMPUTES = [
        self::SUPPORTED,
        self::CURRENT_USER,
        self::ACL,
        self::RESTRICTIONS,
        self::INHERITED,
    ];

    /**
     * The seven properties of §5 this plugin owes an answer for, which are
     * the seven no client may write.
     *
     * Five of them say so in their own first sentence — §5.3 "This is a
     * protected property that identifies the privileges defined for the
     * resource", and §5.4, §5.5, §5.6 and §5.7 the same of themselves. For
     * the other two it is a choice, and §5.1 and §5.2 word it identically:
     * "Servers MAY implement DAV:owner as protected property". It is taken
     * because both are read back as a fact about whose resource this is, and
     * a client that could set them would be setting that fact.
     *
     * **§5.8 is not here.** The eighth property of the section is answered by
     * {@see Principals}, and a plugin refuses what it answers: a server with
     * this one mounted and not that one would otherwise refuse to write a
     * property nothing there can read back.
     */
    private const ITS_OWN_OF_SECTION_FIVE = [self::OWNER, self::GROUP, ...self::WHAT_IT_COMPUTES];

    /**
     * RFC 4918 §16, which §5.1.2 marshals a refusal with.
     */
    private const CANNOT_MODIFY_PROTECTED = '{DAV:}cannot-modify-protected-property';

    /**
     * **RFC 3744 §3.6 and §3.7 guard one property each**, and §3.7 says why
     * they are two rather than one: "there is a need to allow most users
     * access to the privileges permitted the current user (due to its use in
     * creating the UI), while the full ACL contains information that may not
     * be appropriate for the current authenticated user."
     *
     * So a deployment handing out one and withholding the other is the
     * expected case, and the two questions are asked separately.
     */
    private const READING_THE_LIST = '{DAV:}read-acl';

    private const READING_THE_SET = '{DAV:}read-current-user-privilege-set';

    /**
     * What a property nobody may read is answered with.
     *
     * **`403` and never `404`.** §3: "Servers MUST report a 403 'Forbidden'
     * error if access is denied, except in the case where the privilege
     * restricts the ability to know the resource exists, in which case 404
     * 'Not Found' may be returned." Neither of these two privileges restricts
     * that — the client is holding the resource already — and a `404` would
     * say the property is not there, against §5's "HTTP resources that
     * support the WebDAV Access Control Protocol MUST contain the following
     * properties". The concealment of R-ACL-06 therefore does not reach this
     * refusal.
     *
     * **The same number answers a client that tries to write one**, and that
     * is a second argument for one figure: §5.1.2 writes the exchange out as
     * a `207` that "contains a 403 (Forbidden) status code for the act of
     * setting DAV:owner".
     */
    private const REFUSED = 403;

    /**
     * What each method has to be allowed before it runs at all.
     *
     * Only the reading ones are here: what a write needs depends on **which**
     * path it touches, and the seams it passes through know that while a
     * method name does not.
     */
    private const READING = [
        'GET' => '{DAV:}read',
        'HEAD' => '{DAV:}read',
        // **§3.1: "Additionally, the read privilege MUST control the OPTIONS
        // method."** The sentence is tacked on to a privilege about "methods
        // that return information about the state of the resource", and what
        // `OPTIONS` returns of that is the `Allow` of RFC 9110 §10.2.1 — "the
        // set of methods advertised as supported by the target resource".
        // Appendix B, which is normative, pairs the method with `DAV:read` in
        // its table and says what the pairing comes to: "Note that the
        // privileges listed, if denied, MUST cause access to be denied."
        'OPTIONS' => '{DAV:}read',
        'PROPFIND' => '{DAV:}read',
        // A `COPY` reads its source — that is what its request target is —
        // and writes somewhere else; the writing half is asked for at the
        // bind seam (RFC 3744 §7.2). A `MOVE` is **not** here: it carries the
        // data without showing it to anybody, and what it needs is `unbind`
        // where it came from.
        'COPY' => '{DAV:}read',
    ];

    /**
     * And `LOCK`, which is neither: it writes nothing, so no write seam sees
     * it, and it still has to be guarded — see {@see self::guardTakingALock()}
     * for what it needs and why `UNLOCK` needs nothing.
     */
    private const TAKING_A_LOCK = 'LOCK';

    /**
     * And `REPORT`, which is the one reading method whose privilege is not
     * `DAV:read` alone.
     *
     * RFC 4791 Appendix A, marked Normative in that memo, extends RFC 3744's
     * method privilege table with one line for it:
     *
     * > REPORT | DAV:read or CALDAV:read-free-busy (on all referenced
     * > resources)
     *
     * **"or"**, so this plugin asks whether the client holds `DAV:read` or
     * any privilege a registered report said reaches it
     * ({@see \DavServices\Dav\Method\Report::alsoReachedBy()}), and nothing
     * here names a privilege of a memo two layers up.
     *
     * 📌 **Asked here all the same, before the body is read.** RFC 4918 §8.1
     * wants authorisation errors first, and a client holding none of them is
     * refused where every other reading method is refused. What this cannot
     * decide is which report was asked for — that is a narrower question, and
     * §6.1.1's own answer to it is that the privilege "controls which calendar
     * collections, regular collections, and calendar object resources are
     * examined", which is a question about members rather than about the
     * method.
     */
    private const READING_A_REPORT = 'REPORT';

    /**
     * And `ACL`, which writes the one property no write seam of this library
     * carries: `DAV:acl` is protected, so nothing reaches
     * {@see PropertiesChanging}, and §3.8 gives it a privilege of its own —
     * "The DAV:write-acl privilege controls use of the ACL method to modify
     * the DAV:acl property of the resource."
     */
    private const CHANGING_THE_LIST = 'ACL';

    /**
     * What §3.8 asks of whoever changes it.
     */
    private const WRITING_THE_LIST = '{DAV:}write-acl';

    /**
     * The one reading method that may also be asked of nothing at all.
     */
    private const DISCOVERY = 'OPTIONS';

    /**
     * What a client puts in place of a resource to ask about the server
     * itself (RFC 9110 §7.1).
     */
    private const THE_SERVER_ITSELF = '*';

    private readonly Privilege $privileges;

    private ?Request $request = null;

    /**
     * Everything the asker counts as, worked out once for the request.
     *
     * @var list<string|null>|null
     */
    private ?array $identities = null;

    /**
     * @param Privilege|null $privileges What this server can be asked to
     *                                   grant; the tree of RFC 3744 §3
     *                                   unless an extension has added to it
     * @param bool $unreadableIsNotFound R-ACL-06: whether a refusal to read
     *                                   is answered `404` rather than `403`.
     *                                   `403` says "not for you"; `404` says
     *                                   nothing at all, which is what a
     *                                   deployment wants where the existence
     *                                   of a resource is itself a secret
     * @param GroupResolver|null $groups What the asker counts as besides
     *                                   themselves (RFC 3744 §2 and §5.5.1).
     *                                   Null where a server keeps no
     *                                   principals — there are then no groups
     *                                   to be in, and the recursion is empty
     *                                   rather than missing
     * @param IAclWriter|null $aclWriter Where an `ACL` request ends up
     *                                   (§8.1). **Null switches the method
     *                                   off**, and that is the honest
     *                                   default: a deployment whose rights
     *                                   live somewhere it does not
     *                                   administer has nowhere to put a
     *                                   change, and a method that took the
     *                                   request and dropped it would be worse
     *                                   than one that says `501`
     */
    public function __construct(
        private readonly Server $server,
        private readonly IPrivilegeResolver $resolver,
        ?Privilege $privileges = null,
        private readonly bool $unreadableIsNotFound = false,
        private readonly ?GroupResolver $groups = null,
        private readonly ?IAclWriter $aclWriter = null,
    ) {
        $this->privileges = $privileges ?? Privilege::standard();
    }

    /**
     * What a `REPORT` can be reached by, asked of this rather than kept here,
     * for the reason {@see self::register()} gives.
     */
    private ?Report $report = null;

    /**
     * Switches the five properties on, the compliance class that tells a
     * client to ask for them, and the five reports that class stands for.
     *
     * **`REPORT` is asked for rather than assumed** (RFC 3744 §7.2): the
     * announcement this makes "MUST indicate that the server supports all
     * MUST level requirements and REQUIRED features specified in this
     * document", and five reports are among them. Taking the method here is
     * what makes announcing without answering impossible — the application
     * builds one `REPORT` and hands it round, so a deployment cannot switch
     * access control on and leave a promise unkept.
     */
    public function register(Report $report): void
    {
        // **Kept, not only used.** The guard on `REPORT` asks it which
        // privileges reach a report of this server, and it asks at request
        // time rather than here, so that a plugin registered after this one
        // still has its answer counted.
        $this->report = $report;

        $events = $this->server->events();

        $events->on(BeforeMethod::class, $this->guardTheRequest(...), self::BEFORE_EVERY_OTHER_GUARD);
        $events->on(OptionsRequested::class, $this->announce(...));
        $events->on(PropertiesRequested::class, $this->describe(...));

        // And the floor of §5.1 and §5.2, after everybody who might know an
        // owner has had their say, for the reason
        // {@see self::AFTER_EVERY_OTHER_ANSWER} gives.
        $events->on(PropertiesRequested::class, $this->sayWhoseItIs(...), self::AFTER_EVERY_OTHER_ANSWER);

        // R-ACL-05: the checks hang on the seams that were already there.
        // Nothing here reaches into a method class — the same as the lock
        // enforcement of P3-04, and for the same reason: a write that could
        // not be caught would mean a missing seam, not a special case.
        //
        // **Each of them ahead of every other guard on the same seam**, for
        // the reason {@see self::BEFORE_EVERY_OTHER_GUARD} gives. The refusal
        // a client is owed is the one about its rights, and a `423` reaching
        // it first would have told it the resource is there.
        // Written out one by one rather than walked over a map of seam to
        // guard: the emitter's `on()` is generic in the event class, and a
        // loop hands it the union of five, which pairs every seam with every
        // guard and is a type error in all but five of the twenty-five.
        $events->on(BeforeWriteContent::class, $this->guardWritingContent(...), self::BEFORE_EVERY_OTHER_GUARD);
        $events->on(BeforeBind::class, $this->guardBinding(...), self::BEFORE_EVERY_OTHER_GUARD);
        $events->on(BeforeUnbind::class, $this->guardUnbinding(...), self::BEFORE_EVERY_OTHER_GUARD);
        $events->on(BeforeMove::class, $this->guardMoving(...), self::BEFORE_EVERY_OTHER_GUARD);
        $events->on(PropertiesChanging::class, $this->guardChangingProperties(...), self::BEFORE_EVERY_OTHER_GUARD);

        // **And one refusal on that seam which is not about the asker's
        // rights at all**, so it takes the ordinary priority rather than the
        // one above: a protected property is refused to everybody, and
        // whoever may not write properties here has been told so already by
        // the guard on the line above.
        $events->on(PropertiesChanging::class, $this->refuseWhatIsProtected(...));

        // **Not this one**, and the difference is what the priority is for.
        // Concealing a member is not a refusal competing with another
        // refusal; it is a narrowing of an answer, and whoever else narrows
        // the same listing has as much right to be heard first.
        $events->on(ListingMembers::class, $this->concealWhatMayNotBeRead(...));

        // And the one check that hangs on no seam of its own, because the
        // privilege it is about is not on the path the request touches.
        $events->on(PrivilegeNeeded::class, $this->sayWhatIsMissing(...));

        $this->answerTheReportsItOwes($report);
        $this->answerTheMethodItOwes();
    }

    /**
     * §8.1's `ACL`, where this plugin was given somewhere to put the list.
     *
     * **Registered here rather than by the application**, for the same reason
     * the five reports are: §7.2's `access-control` "MUST indicate that the
     * server supports all MUST level requirements and REQUIRED features
     * specified in this document", and §8.1's method is one of them. A
     * deployment that could switch access control on and leave the method
     * unregistered would be announcing something it does not do.
     *
     * **And left unregistered where there is no writer**, which is the other
     * half of the same honesty: `ACL` then answers `501` as it always did —
     * and since 24.12.2026 §7.2's field stays behind with it. The two read
     * the same field, in {@see self::announce()}, so that announcing and
     * answering cannot come apart whatever a deployment does.
     */
    private function answerTheMethodItOwes(): void
    {
        if ($this->aclWriter === null) {
            return;
        }

        $acl = new AclMethod($this->server, $this->aclWriter, $this->privileges);

        $this->server->onMethod(self::CHANGING_THE_LIST, $acl(...));
    }

    /**
     * The five reports a server announcing `access-control` owes.
     *
     * Four of them say so themselves — §9.2, §9.3, §9.4 and §9.5 each end
     * on "Support for this report is REQUIRED" — and §9.1 adds the fifth
     * from another specification: "A server that supports the WebDAV Access
     * Control Protocol MUST support the DAV:expand-property report (defined
     * in Section 3.8 of [RFC3253])."
     *
     * **What is registered is a default, not a decision taken from the
     * application.** A deployment with its own idea of what may be searched,
     * or its own limit on how much is reported at once, registers its own
     * afterwards and that one answers: this fills the gap rather than
     * holding the place.
     *
     * `DAV:principal-match` is given the group resolver, because §2 makes
     * matching reach through the groups somebody is in and this plugin
     * already holds what works that out. A report wired without it would
     * give a client a narrower answer than the same server gives everywhere
     * else.
     */
    private function answerTheReportsItOwes(Report $report): void
    {
        $searchable = SearchableProperty::standard();

        $report->on('{DAV:}expand-property', (new ExpandProperty($this->server))(...));
        $report->on('{DAV:}acl-principal-prop-set', (new AclPrincipalPropSet($this->server))(...));
        $report->on('{DAV:}principal-match', (new PrincipalMatch($this->server, $this->groups))(...));
        $report->on(
            '{DAV:}principal-property-search',
            (new PrincipalPropertySearch($this->server, $searchable))(...),
        );
        $report->on(
            '{DAV:}principal-search-property-set',
            (new PrincipalSearchPropertySet($this->server, $searchable))(...),
        );
    }

    /**
     * Keeps the request, and refuses it outright where it only reads and the
     * asker may not.
     *
     * R-ACL-05 wants the check in one place before the operation, and for a
     * reading method there is only one thing to check: the target. What a
     * write needs depends on which path it touches, and that is what the
     * seams below are for.
     *
     * @throws Forbidden If the asker may not read the target
     * @throws NotFound If they may not and the deployment hides that
     */
    public function guardTheRequest(BeforeMethod $event): void
    {
        $this->request = $event->request();

        // A new request is a new asker. Remembering across one would go on
        // granting what somebody had just been taken out of a group for.
        $this->identities = null;

        $method = $event->request()->method();

        // **RFC 9110 §9.3.7: "An OPTIONS request with an asterisk ("*") as
        // the request target (Section 7.1) applies to the server in general
        // rather than to a specific resource."** A privilege is held on a
        // resource, and RFC 3744's Appendix B says of its whole table:
        // "Privileges required refer to the current resource being processed
        // unless otherwise specified" — of which this request names none. A
        // server that asked for `DAV:read` on its root instead would put
        // §7.2's discovery behind a privilege on a resource the client never
        // asked about. The target is read rather than the path it resolves
        // to, because `*` resolves to the root like any other target and this
        // is the one method it means something else for.
        if ($method === self::DISCOVERY && $event->request()->target() === self::THE_SERVER_ITSELF) {
            return;
        }

        if ($method === self::READING_A_REPORT) {
            $this->guardAReport($this->server->path($event->request()));

            return;
        }

        $needed = self::READING[$method] ?? null;

        if ($needed !== null) {
            $path = $this->server->path($event->request());

            if (!$this->heldOn($path)->has($needed)) {
                throw $this->refusalToRead($path, $needed);
            }

            return;
        }

        if ($method === self::TAKING_A_LOCK) {
            $this->guardTakingALock($this->server->path($event->request()));

            return;
        }

        // **§3.8, and a `403` whatever R-ACL-06 is set to.** That choice is
        // about a refusal *to read*; a client writing an access control list
        // plainly knows the resource is there, so a `404` would be a lie it
        // could see through. {@see self::refuseUnlessAllowed()} is therefore
        // the one asked rather than {@see self::refusalToRead()}.
        //
        // Asked here rather than in {@see \DavServices\Acl\Method\Acl}, with
        // every other check of this library, for the reason R-ACL-05 gives:
        // a write that could only be caught inside a method class would mean
        // a missing seam. And asked for every path alike, whether anything is
        // there or not — a resolver answers an unknown path an empty set
        // (R-PRIV-04) — so the method's `404` is only ever seen by somebody
        // who may write the list.
        if ($method === self::CHANGING_THE_LIST) {
            $this->refuseUnlessAllowed($this->server->path($event->request()), self::WRITING_THE_LIST);
        }
    }

    /**
     * **RFC 4791 Appendix A's "or", asked before the body is read.**
     *
     * The privileges a report can be reached by are whatever a registered
     * report said, and `DAV:read` is always one of them: RFC 3744 Appendix B
     * pairs `REPORT` with it, and §6.1.1 of the CalDAV memo has its own
     * privilege "aggregated in the DAV:read privilege", so whoever holds the
     * one holds the other.
     *
     * **The refusal names `DAV:read`**, which is the privilege RFC 3744's own
     * table gives this method: §7.1.1's `DAV:need-privileges` says what the
     * client lacked, and naming a privilege of another memo would say that
     * the server grants reports by it on this resource, which it may not.
     *
     * @throws Forbidden If the client holds none of them
     */
    private function guardAReport(string $path): void
    {
        $held = $this->heldOn($path);

        // **No branch for the report being absent**, and none is needed: a
        // server that has none answers no report at all, so `DAV:read` alone
        // is the whole truth about what can reach one. The property is
        // nullable because {@see self::register()} is where the report
        // arrives and {@see self::guardTheRequest()} can be asked without it.
        foreach (['{DAV:}read', ...($this->report?->alsoReachedBy() ?? [])] as $reaches) {
            if ($held->has($reaches)) {
                return;
            }
        }

        throw $this->refusalToRead($path, '{DAV:}read');
    }

    /**
     * **A `LOCK` writes nothing, and that is exactly why it needs guarding.**
     * Without this, a client that may not change a file could still take a
     * lock on it and stop everybody who may from doing so — a denial of
     * service in three lines of curl.
     *
     * What it needs depends on what is there. A lock on an existing resource
     * is a claim on the right to change it, so it is `DAV:write-content`
     * (RFC 3744 §3.4). A lock on a path that holds nothing **creates** an
     * empty resource (RFC 4918 §9.10.4), and creating a member is
     * `DAV:bind` — which {@see self::guardBinding()} already asks for, and
     * asks before anything is created, so a refusal leaves nothing behind.
     *
     * `UNLOCK` is deliberately not guarded. RFC 3744 §3.5 gives
     * `DAV:unlock` for breaking a lock **somebody else** holds, and this
     * server has no way to break one: it only ever removes a lock whose token
     * was submitted, so the token is the proof and the privilege has nothing
     * left to guard.
     *
     * @throws Forbidden If the asker may not write what they would lock
     */
    private function guardTakingALock(string $path): void
    {
        if ($this->server->tree()->exists($path)) {
            $this->refuseUnlessAllowed($path, '{DAV:}write-content');
        }
    }

    /**
     * RFC 3744 §3.4: changing what a resource holds.
     *
     * @throws Forbidden If the asker may not
     */
    public function guardWritingContent(BeforeWriteContent $event): void
    {
        $this->refuseUnlessAllowed($event->path(), '{DAV:}write-content');
    }

    /**
     * RFC 3744 §3.9: **`DAV:bind` belongs to the collection, not to the
     * member.** Creating a file is a change to the collection it appears in,
     * and a server that asked the member instead would be asking about
     * something that does not exist yet — and granting on a rule nobody
     * could have written.
     *
     * @throws Forbidden If the asker may not
     */
    public function guardBinding(BeforeBind $event): void
    {
        $this->refuseUnlessAllowed(self::collectionOf($event->path()), '{DAV:}bind');
    }

    /**
     * RFC 3744 §3.10: and removing one is `DAV:unbind` on the collection,
     * for the same reason.
     *
     * **The root is asked about itself**, because there is nothing above it to
     * ask about and {@see Path::split()} refuses to pretend otherwise — the
     * `MalformedPath` that came of trying reached the client as a `400`, which
     * made a `DELETE /` impossible for every principal, `DAV:all` included,
     * and called the request malformed while it was not.
     *
     * §3's first sentence shuts out the other reading, that a plugin with
     * nothing to ask should step aside: "Ability to perform a given method on
     * a resource MUST be controlled by one or more privileges." An ability
     * controlled by no privilege at all is what that forbids. The same
     * paragraph says what denial looks like, and both of its sentences carry a
     * clause that has to come with them: "A principal with no privileges to a
     * resource MUST be denied any HTTP access to that resource, unless the
     * principal matches an ACE constructed using the DAV:all,
     * DAV:authenticated, or DAV:unauthenticated pseudo-principals" — which
     * widens who may be allowed, and is the resolver's answer rather than this
     * plugin's — and "Servers MUST report a 403 'Forbidden' error if access
     * is denied, except in the case where the privilege restricts the ability
     * to know the resource exists, in which case 404 'Not Found' may be
     * returned", whose exception is R-ACL-06's open question. **Neither clause
     * leaves room for a `400`.**
     *
     * And §3.10 is about a collection's membership: it "allows a method to
     * remove a member URL from the specified collection (for example via
     * DELETE or MOVE)", and "It is ignored for resources that are not
     * collections". A `DELETE` of the root takes every member URL out of it
     * and the collection with them, and the root is a collection — so this is
     * the privilege in that memo which comes nearest to naming the ability,
     * and unlike one on a parent that does not exist, a deployment can grant
     * it.
     *
     * Whether the root **can** go stays the backend's answer, where
     * `Dav\Method\Delete` already left it: this plugin decides whether the
     * client may ask.
     *
     * @throws Forbidden If the asker may not
     */
    public function guardUnbinding(BeforeUnbind $event): void
    {
        $path = $event->path();

        $this->refuseUnlessAllowed($path === '' ? $path : self::collectionOf($path), '{DAV:}unbind');
    }

    /**
     * **A `MOVE` takes a member away from its collection**, and that is
     * `DAV:unbind` on the collection it came from (RFC 3744 §3.10).
     *
     * It needs a seam of its own because a move is deliberately neither a
     * removal nor a creation in this library: nothing raises `BeforeUnbind`
     * for the source, so without this a client with `DAV:bind` on the
     * destination could empty a collection it has no rights in — the file
     * would simply be somewhere else.
     *
     * The other end is already asked for: a move binds at its destination
     * like anything else.
     *
     * @throws Forbidden If the asker may not take it away from where it is
     */
    public function guardMoving(BeforeMove $event): void
    {
        $this->refuseUnlessAllowed(self::collectionOf($event->from()), '{DAV:}unbind');
    }

    /**
     * RFC 3744 §3.3: properties are their own privilege, so that a client
     * which may change the content may not thereby rename the resource.
     *
     * @throws Forbidden If the asker may not
     */
    public function guardChangingProperties(PropertiesChanging $event): void
    {
        $this->refuseUnlessAllowed($event->result()->path(), '{DAV:}write-properties');
    }

    /**
     * **The seven properties of §5 this plugin answers, refused to every
     * client that tries to write one.**
     *
     * RFC 4918 §15 says what protectedness comes to — "A protected property
     * is one that cannot be changed with a PROPPATCH request" — and §5.1.2
     * writes the whole exchange out: a `207` whose `propstat` for the name
     * carries `403` and `DAV:cannot-modify-protected-property`. It is the
     * request's other properties that make the `207` the right shape: the
     * one name is refused and the rest are written, which is what
     * {@see \DavServices\Dav\PropPatchResult::set()} is shaped for.
     *
     * **Which is one refusal for two different wrongs.** Five of the seven
     * this server computes, so a stored value would be shadowed by the
     * computed one and the client would be told its write took when nothing
     * it writes can ever be read back. The other two would be read back — and
     * that is worse: {@see Sharing} asks `DAV:owner` who shared a collection
     * and {@see Scheduling} asks it whose calendar an object sits in, so a
     * sharee holding `DAV:write-properties` could appoint themselves the
     * owner and have both believe it.
     */
    private function refuseWhatIsProtected(PropertiesChanging $event): void
    {
        $result = $event->result();

        foreach (array_keys($result->mutations()) as $name) {
            if (in_array($name, self::ITS_OWN_OF_SECTION_FIVE, true)) {
                $result->set($name, self::REFUSED, self::CANNOT_MODIFY_PROTECTED);
            }
        }
    }

    /**
     * R-ACL-06: **a member nobody may read is not in the listing of its
     * parent.** Refusing to read it is only half of hiding it — a listing
     * that still named it would have told the client the thing exists.
     *
     * Asked in **one** question for the whole collection, which is what
     * `forPaths()` is part of the contract for (R-PRIV-01).
     */
    public function concealWhatMayNotBeRead(ListingMembers $event): void
    {
        // **And the privilege the listing names where it has one.** RFC 4791
        // §6.1.1 has `CALDAV:read-free-busy` control "which calendar
        // collections, regular collections, and calendar object resources are
        // examined when a CALDAV:free-busy-query REPORT request is processed",
        // so for that one answer a member is reached by a privilege weaker
        // than `DAV:read`. Whoever holds `DAV:read` holds it too — the same
        // section has it "aggregated in the DAV:read privilege" — so asking
        // for the weaker one asks for both.
        $reaches = $event->reachedBy() ?? '{DAV:}read';

        foreach ($this->heldOnEach($event->members()) as $path => $held) {
            if (!$held->has($reaches)) {
                $event->conceal($path);
            }
        }
    }

    /**
     * Answers {@see PrivilegeNeeded}: a privilege wanted somewhere the
     * request never named.
     *
     * **The seams above guard a path the request touches, and this one does
     * not.** RFC 6638 §6.2.2 wants `CALDAV:schedule-send-invite` on an Outbox
     * when a client writes to a calendar collection, and nothing in this
     * plugin could know the two are connected. So the layer that does asks,
     * and this answers — with the refusal rather than with a no, because
     * §7.1.1's shape is built here and {@see self::needing()} is what builds
     * it. The event says why that matters.
     *
     * **Silence is yes**, which is the one place this plugin does not fail
     * closed, and it is not a decision taken here: an asker only reaches this
     * through an event, so a deployment without this plugin has nobody to ask
     * and gets no answer. What this answers it answers closed — a privilege
     * that was not granted is missing — and the difference is between no
     * grant and no access control.
     *
     * **Nothing is hidden here**, however R-ACL-06 is set. That setting is
     * about a resource whose existence is a secret, and the asker already
     * holds the one it was writing: a `404` for an Outbox it never named
     * would answer a question nobody asked.
     *
     * **And the question may be about somebody else.** RFC 6638 §6.1 grants
     * on a recipient's Inbox and looks at what the *sending* calendar user
     * holds there, who need not be signed in at all; the event says why.
     * Such an answer goes through the same walk — §5.5.1's entries and §2's
     * groups — because a right a group was given is a right its members
     * hold, whoever is asking after it.
     */
    public function sayWhatIsMissing(PrivilegeNeeded $event): void
    {
        $path = $event->path();
        $privilege = $event->privilege();
        $principal = $event->principal();

        if ($this->heldOn($path, $principal)->has($privilege)) {
            return;
        }

        $event->refuseWith(new Forbidden(
            sprintf(
                '"%s" is not held on "%s" by %s.',
                $privilege,
                $path,
                // Named where a question was about somebody else, because a
                // deployment reading this in a log would otherwise be told
                // about the wrong calendar user — and under RFC 6638 §6.1 the
                // one in question is the sender, who is not the asker.
                $principal === null ? 'whoever is asking' : sprintf('"%s"', $principal),
            ),
            $this->needing($path, $privilege),
        ));
    }

    /**
     * RFC 3744 §7.2's `access-control`, where this server can stand behind it.
     *
     * The value is not a flag but a statement: "A value of 'access-control'
     * in the DAV header MUST indicate that the server supports all MUST level
     * requirements and REQUIRED features specified in this document."
     * §8.1's `ACL` is one of them, and without a writer there is no method —
     * so the statement would be untrue, and §7.2's first sentence asks nothing
     * of such a server either: one that cannot be asked to change a list does
     * not support access control in the sense of a document whose only method
     * is that one. A client reading the value would offer its user an editor
     * and be told `501`.
     *
     * **Class `3` is not said here, and was never this memo's to say.**
     * RFC 3744 names no compliance class anywhere. `3` is RFC 4918 §18.3,
     * where advertising it "means that the server supports all the
     * requirements in this specification" — RFC 4918's, which have nothing to
     * do with whether access control is switched on. §7.2.1's own example
     * answers `DAV: 1, 2, access-control`.
     */
    public function announce(OptionsRequested $event): void
    {
        if ($this->aclWriter === null) {
            return;
        }

        $event->addCompliance('access-control');
    }

    /**
     * Answers whichever of the five a client **named**.
     *
     * **Nothing is worked out that nobody named.** Each of these costs a
     * question to the resolver, and a `PROPFIND` over two hundred members
     * would ask two hundred times for nothing.
     *
     * **Named, and not merely wanted**, which is §5's second sentence:
     *
     * > Since it is expensive, for many servers, to retrieve access control
     * > information, a PROPFIND allprop request (as defined in Section
     * > 12.14.1 of [RFC2518]) SHOULD NOT return the names and values of the
     * > properties defined in this section.
     *
     * So an `allprop` request is offered none of them and a client that names
     * one — in a `DAV:prop`, or in the `DAV:include` of an `allprop` request
     * (RFC 4918 §9.1) — is answered as before.
     * {@see PropFindResult::wasNamed()} is the one question that tells those
     * apart.
     *
     * **Two of the five are guarded, and the memo guards them one property
     * each.** RFC 3744 §3.6: "The DAV:read-acl privilege controls the use of
     * PROPFIND to retrieve the DAV:acl property of the resource", and §3.7
     * the same for `DAV:current-user-privilege-set`. What is refused is the
     * property and not the request — §3.6 controls the use of `PROPFIND` to
     * retrieve *that property*, so the rest of the same request is answered
     * as before and the refusal rides in the `207` as a `propstat` of its
     * own, which {@see PropFindResult::set()} is shaped for.
     *
     * **The question is asked once per resource**, not once per property:
     * both guards and §5.4's own answer come from the same
     * {@see self::heldOn()}, so asking for all five costs what asking for one
     * of them did.
     */
    public function describe(PropertiesRequested $event): void
    {
        $result = $event->result();

        // A `propname` request is owed the names and nothing else, so none of
        // the five is worked out for it — see {@see self::nameWhatItHolds()}.
        if ($result->form() === PropFindForm::NamesOnly) {
            $this->nameWhatItHolds($result);

            return;
        }

        // One question for both guards and for §5.4's own answer, and none
        // at all where neither property was named.
        $held = $result->wasNamed(self::CURRENT_USER) || $result->wasNamed(self::ACL)
            ? $this->heldOn($result->path())
            : PrivilegeSet::nothing();

        if ($result->wasNamed(self::SUPPORTED)) {
            $result->set(self::SUPPORTED, $this->supported($event->node()));
        }

        if ($result->wasNamed(self::CURRENT_USER)) {
            if ($held->has(self::READING_THE_SET)) {
                $result->set(self::CURRENT_USER, self::whatTheAskerMayDo($held));
            } else {
                $result->set(self::CURRENT_USER, null, self::REFUSED);
            }
        }

        if ($result->wasNamed(self::ACL)) {
            if ($held->has(self::READING_THE_LIST)) {
                $result->set(self::ACL, $this->accessControlList($result->path()));
            } else {
                $result->set(self::ACL, null, self::REFUSED);
            }
        }

        if ($result->wasNamed(self::RESTRICTIONS)) {
            $result->set(self::RESTRICTIONS, self::restrictions());
        }

        if ($result->wasNamed(self::INHERITED)) {
            // §5.7: nothing here inherits a list, and an empty element says
            // that where a missing property would say we do not know.
            $result->set(self::INHERITED, new Element(self::INHERITED));
        }
    }

    /**
     * **The five names, for a request that asked which properties there are.**
     *
     * RFC 4918 §9.1 has `propname` carry the names and no values, and
     * {@see PropFindResult::byStatus()} drops every value under that form —
     * so a server that worked them out would be paying the price §4 and §5
     * both name ("expensive … to retrieve access control information") for an
     * answer nobody reads. Measured on 23.12.2026 against `5f0a499`, a bare
     * `propname` on one collection cost the resolver two questions it had no
     * use for: what the asker holds here, and who holds anything here at all.
     *
     * **Named all the same**, because the names are what the request asked
     * for: §5's resource "MUST contain the following properties", and a
     * `propname` answer that left them out would say the resource has not got
     * them.
     *
     * **And named to everybody**, the two guards above notwithstanding. §3.6
     * gives `DAV:read-acl` control over "the use of PROPFIND to retrieve the
     * DAV:acl property of the resource" and §3.7 the same of its fellow —
     * over the value, which this form never carries. RFC 4918 §9.1 draws the
     * line this one falls on the far side of: it is "the right to know whether
     * a particular property exists" that could withhold a name here, and §5
     * has settled that for every resource of this protocol. Where that right
     * *is* wanting, §9.1 has the property "MAY be silently excluded from the
     * response" — so even then a refusal would be the wrong answer, and a
     * refusal is what this server gave until 23.12.2026.
     */
    private function nameWhatItHolds(PropFindResult $result): void
    {
        foreach (self::WHAT_IT_COMPUTES as $name) {
            $result->set($name, null);
        }
    }

    /**
     * **The two properties of §5 nobody answered**, after everybody who might
     * have has been heard.
     *
     * §5 makes all eight of its properties a MUST — "HTTP resources that
     * support the WebDAV Access Control Protocol MUST contain the following
     * properties" — and §5.1 and §5.2 then give a server that knows no owner
     * and no group exactly one way out, in the same words for each: it "MAY
     * return an empty DAV:owner element as property value in case no owner
     * information is available". §5.1's grammar is what makes that a value
     * rather than a gap: `<!ELEMENT owner (href?)>`.
     *
     * **The node is asked here rather than left to answer for itself**,
     * because {@see \DavServices\Dav\Property\Answers} asks it only once every
     * listener is done, and a floor laid before that would be the first
     * answer and so the only one. So this reads what the node keeps, falls
     * back to the empty element, and leaves whatever a listener of the
     * deployment's has already said exactly as it stands
     * ({@see PropFindResult::set()} keeps the first answer).
     *
     * **Only to a client that named them** ({@see PropFindResult::wasNamed()}),
     * which is §5's other sentence: "Since it is expensive, for many servers,
     * to retrieve access control information, a PROPFIND allprop request […]
     * SHOULD NOT return the names and values of the properties defined in
     * this section."
     *
     * **And a `propname` request pays for no value.** It asks which
     * properties a resource has (RFC 4918 §9.1), so the names go out and the
     * node is not troubled — the one case where this answers without knowing
     * what it is answering with, and the one case where that is right.
     */
    private function sayWhoseItIs(PropertiesRequested $event): void
    {
        $result = $event->result();
        $open = [];

        foreach ([self::OWNER, self::GROUP] as $name) {
            if ($result->wasNamed($name)) {
                $open[] = $name;
            }
        }

        if ($open === []) {
            return;
        }

        $node = $event->node();
        $kept = $result->form() === PropFindForm::NamesOnly || !$node instanceof IProperties
            ? []
            : $node->properties($open);

        foreach ($open as $name) {
            $result->set($name, $kept[$name] ?? null);
        }
    }

    /**
     * **Fail closed** (R-ACL-05): what was not granted is refused.
     *
     * @throws Forbidden If the asker does not hold that privilege here
     */
    private function refuseUnlessAllowed(string $path, string $privilege): void
    {
        if (!$this->heldOn($path)->has($privilege)) {
            throw new Forbidden(
                sprintf('"%s" may not be changed that way by whoever is asking.', $path),
                $this->needing($path, $privilege),
            );
        }
    }

    /**
     * **RFC 3744 §7.1.1: a refusal says what was missing, and where.**
     *
     * > If an HTTP method fails due to insufficient privileges, the response
     * > body to the "403 Forbidden" error MUST contain the `<DAV:error>`
     * > element, which in turn contains the `<DAV:need-privileges>` element,
     * > which contains one or more `<DAV:resource>` elements indicating which
     * > resource had insufficient privileges, and what the lacking privileges
     * > were.
     *
     * **The resource named is the one that lacked the privilege**, which is
     * not always the request target: a `PUT` that creates a member needs
     * `DAV:bind` on the *collection*, and telling a client the file's own URL
     * would send it to change the rights on something that does not exist
     * yet.
     *
     * The href is made where every other href in this library is made, since
     * a client is being told where to go and put something right.
     */
    private function needing(string $path, string $privilege): Element
    {
        $needed = new Element('{DAV:}need-privileges');
        $resource = new Element('{DAV:}resource');

        $tree = $this->server->tree();

        // RFC 4918 §5.2: a collection is named with a trailing slash, and a
        // client is about to compare this href with one it already holds. The
        // node is asked for only where there is one — a request for something
        // that is not there can be refused for want of a privilege before
        // anything has looked for it.
        $resource->append(self::saying(
            '{DAV:}href',
            $tree->exists($path) ? $this->server->hrefOf($path, $tree->node($path)) : $this->server->href($path),
        ));
        $resource->append(self::holding('{DAV:}privilege', $privilege));
        $needed->append($resource);

        return $needed;
    }

    /**
     * R-ACL-06: `403` says "not for you", `404` says nothing at all. Which is
     * right depends on whether the existence of the resource is itself a
     * secret, so the deployment chooses.
     *
     * **Only a refusal to read is ever hidden.** A write that was refused is
     * a `403` whatever the setting: the client plainly knows the resource is
     * there — it is writing to it — so a `404` would be a lie it could see
     * through.
     */
    private function refusalToRead(string $path, string $privilege): DavException
    {
        // §7.1.1 is about the body of a `403`. Where a deployment hides an
        // unreadable resource instead, nothing is described: a server that
        // will not admit a resource exists would hardly go on to say which
        // privileges it wanted for it.
        return $this->unreadableIsNotFound
            ? new NotFound(sprintf('There is nothing at "%s".', $path))
            : new Forbidden(
                sprintf('"%s" may not be read by whoever is asking.', $path),
                $this->needing($path, $privilege),
            );
    }

    /**
     * The collection a path is a member of, which is what `DAV:bind` and
     * `DAV:unbind` are privileges of.
     */
    private static function collectionOf(string $path): string
    {
        [$collection] = Path::split($path);

        return $collection;
    }

    /**
     * RFC 3744 §5.3: the tree, written as a tree — and the tree of **this**
     * resource.
     *
     * > This is a protected property that identifies the privileges defined
     * > for the resource.
     *
     * Which tree that is, is {@see PrivilegesDefinedHere}'s one question, and
     * it is asked there rather than here because
     * {@see \DavServices\Acl\Method\Acl} asks the same one: §5.5.2 lets an
     * `ACL` request name only privileges "specified in the
     * DAV:supported-privilege-set of that resource", so two places that
     * disagreed would offer a client a privilege in this report and refuse it
     * in the method. See {@see IPrivileges} for the node's half of it.
     */
    private function supported(INode $node): Element
    {
        $supported = new Element(self::SUPPORTED);

        $supported->append(self::describedTree(PrivilegesDefinedHere::of($node, $this->privileges)));

        return $supported;
    }

    /**
     * One `DAV:supported-privilege`, and inside it the ones it aggregates.
     */
    private static function describedTree(Privilege $privilege): Element
    {
        $element = new Element('{DAV:}supported-privilege');

        $element->append(self::holding('{DAV:}privilege', $privilege->name()));

        if ($privilege->isAbstract()) {
            $element->append(new Element('{DAV:}abstract'));
        }

        $description = new Element('{DAV:}description', ['xml:lang' => $privilege->language()]);

        $description->appendText($privilege->description());
        $element->append($description);

        foreach ($privilege->aggregates() as $child) {
            $element->append(self::describedTree($child));
        }

        return $element;
    }

    /**
     * RFC 3744 §5.4: everything the asker may do here, aggregates and all.
     *
     * **What they hold is passed in rather than asked for again**, because
     * {@see self::describe()} has to work it out anyway to answer §3.7's
     * question, and a second walk would be a second resolver call per
     * resource of a listing.
     *
     * **An abstract privilege is held and not named** (§5.4): "each element in
     * the DAV:current-user-privilege-set property MUST identify a non-abstract
     * privilege from the DAV:supported-privilege-set property". §5.4.1 shows
     * the two apart — khare, granted `DAV:read`, "can read the ACL property"
     * through the abstract `DAV:read-acl` it contains, and the property
     * carries `DAV:read` alone. Which is why this reads
     * {@see PrivilegeSet::settable()} and every guard goes on reading
     * {@see PrivilegeSet::has()}; until 23.12.2026 both read the same list and
     * this server printed the answer §5.4.1 prints as wrong.
     */
    private static function whatTheAskerMayDo(PrivilegeSet $held): Element
    {
        $answer = new Element(self::CURRENT_USER);

        foreach ($held->settable() as $name) {
            $answer->append(self::holding('{DAV:}privilege', $name));
        }

        return $answer;
    }

    /**
     * RFC 3744 §5.5: who holds something here, as the entries somebody
     * wrote.
     */
    private function accessControlList(string $path): Element
    {
        $list = new Element(self::ACL);

        foreach ($this->resolver->principalsForPath($path) as $principal => $held) {
            $list->append(self::entry($principal, $held));
        }

        return $list;
    }

    /**
     * The four principals of RFC 3744 §5.5.1 that are a name and nothing
     * else.
     *
     * > `<!ELEMENT principal (href | all | authenticated | unauthenticated |
     * > property | self)>`
     *
     * A resolver names principals by URL, and a URL never looks like
     * `{DAV:}all` — so the same string carries both without ambiguity, and
     * the seam did not have to change shape to say what §5.5 requires it to
     * be able to say.
     *
     * `DAV:property` and `DAV:invert` are **not** here and cannot be: the
     * first carries a property name inside it, the second wraps a whole
     * principal. Neither fits in a name. A deployment granting by those forms
     * cannot report them through this seam — written down rather than left
     * to be discovered, because the alternative is a server that quietly
     * reports something else.
     *
     * @var list<string>
     */
    private const PRINCIPALS_THAT_ARE_ONLY_A_NAME = [
        '{DAV:}all',
        '{DAV:}authenticated',
        '{DAV:}unauthenticated',
        '{DAV:}self',
    ];

    private static function entry(string $principal, PrivilegeSet $held): Element
    {
        $ace = new Element('{DAV:}ace');
        $who = new Element('{DAV:}principal');
        $grant = new Element('{DAV:}grant');

        // Anything else is an href, whatever it looks like: guessing would be
        // inventing an entry form §5.5.1 does not have.
        $who->append(
            in_array($principal, self::PRINCIPALS_THAT_ARE_ONLY_A_NAME, true)
                ? new Element($principal)
                : self::saying('{DAV:}href', $principal),
        );

        $ace->append($who);

        foreach ($held->granted() as $name) {
            $grant->append(self::holding('{DAV:}privilege', $name));
        }

        $ace->append($grant);

        return $ace;
    }

    /**
     * RFC 3744 §5.6: what this server would refuse in a list.
     *
     * It only ever grants — there is no denial in this model — and it does
     * not invert a principal. Both are true statements about this library
     * rather than a guess at a policy.
     */
    private static function restrictions(): Element
    {
        $restrictions = new Element(self::RESTRICTIONS);

        $restrictions->append(new Element('{DAV:}grant-only'));
        $restrictions->append(new Element('{DAV:}no-invert'));

        return $restrictions;
    }

    /**
     * What the asker holds on one path, through every identity they have.
     *
     * **RFC 3744 §5.5.1: the current user matches an entry naming a
     * principal "as being (or being a member of)" it**, and §2 makes that
     * membership recursive. So the question goes out once per identity and
     * the answers are merged — which is how this library guarantees §2
     * rather than leaving each application to remember it. A resolver that
     * only ever compared the principal who signed in would deny somebody a
     * group had been given the right to, and say nothing about it.
     *
     * **A principal other than the asker is asked about the same way**, which
     * is what {@see PrivilegeNeeded::principal()} is for: RFC 6638 §6.1 grants
     * on a recipient's Inbox and looks at what the *sending* calendar user
     * holds there. §5.5.1 and §2 are no different for them — a group the
     * sender is in is a grant to the sender — so the one difference is which
     * principal the walk starts at.
     *
     * @param string|null $principal Whose holding to work out, as a path;
     *                               null is this request's own asker, and
     *                               only that answer is remembered
     */
    private function heldOn(string $path, ?string $principal = null): PrivilegeSet
    {
        $identities = $principal === null ? $this->identitiesAsking() : $this->identitiesOf($principal);
        $held = PrivilegeSet::nothing();

        foreach ($identities as $identity) {
            $held = $held->merged($this->resolver->forPath($identity, $path));
        }

        return $held;
    }

    /**
     * The same for a whole listing, keeping `forPaths()` batched.
     *
     * It is one question per identity, not one per path: a collection of two
     * hundred members is still two hundred paths in one question, which is
     * what the resolver contract counts (R-PRIV-01).
     *
     * @param list<string> $paths
     *
     * @return array<string, PrivilegeSet>
     */
    private function heldOnEach(array $paths): array
    {
        $held = [];

        foreach ($this->identitiesAsking() as $identity) {
            foreach ($this->resolver->forPaths($identity, $paths) as $path => $set) {
                $held[$path] = isset($held[$path]) ? $held[$path]->merged($set) : $set;
            }
        }

        return $held;
    }

    /**
     * Everything the asker counts as, worked out once for this request.
     *
     * **Once**, because the walk reaches the group resolver and a `PROPFIND`
     * over a collection asks after it per member. A new request forgets it —
     * see {@see self::guardTheRequest()}, where remembering across one would
     * go on granting what somebody had just been taken out of a group for.
     *
     * {@see self::identitiesOf()} is the walk itself, and says what nobody
     * being signed in comes to.
     *
     * @return list<string|null>
     */
    private function identitiesAsking(): array
    {
        return $this->identities ??= $this->identitiesOf($this->pathAsking());
    }

    /**
     * Everything one principal counts as, which is the same walk for anybody.
     *
     * **Not remembered, unlike {@see self::identitiesAsking()}.** That answer
     * is one per request; this is asked about whoever a question names — RFC
     * 6638 §6.1's sending calendar user, for one — so a memo of it would have
     * to be keyed by principal to hold more than one, and the walk is a
     * resolver call rather than a property read.
     *
     * @param string|null $path The principal, or null where nobody is signed
     *                          in — which counts as one identity and a null
     *                          one, because an entry may name
     *                          `DAV:unauthenticated` (§5.5.1)
     *
     * @return list<string|null>
     */
    private function identitiesOf(?string $path): array
    {
        if ($path === null) {
            return [null];
        }

        $paths = $this->groups === null ? [$path] : $this->groups->identitiesOf($path);

        // The resolver is given URLs, because that is what an access control
        // entry names; the tree deals in paths.
        return array_map($this->server->href(...), $paths);
    }

    /**
     * The path of whoever is asking, or null where nobody is signed in.
     */
    private function pathAsking(): ?string
    {
        if ($this->request === null) {
            return null;
        }

        return $this->server->events()->emit(new CurrentPrincipalRequested($this->request))->principal();
    }

    private static function holding(string $name, string $child): Element
    {
        $element = new Element($name);

        $element->append(new Element($child));

        return $element;
    }

    private static function saying(string $name, string $text): Element
    {
        $element = new Element($name);

        $element->appendText($text);

        return $element;
    }
}
