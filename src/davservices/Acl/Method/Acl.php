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

namespace DavServices\Acl\Method;

use DavServices\Acl\Ace;
use DavServices\Acl\IAclWriter;
use DavServices\Acl\Privilege;
use DavServices\Acl\PrivilegesDefinedHere;
use DavServices\Acl\PrivilegeSet;
use DavServices\Dav\Event\AccessControlChanging;
use DavServices\Dav\IResourceType;
use DavServices\Dav\Server;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\Exception\NotFound;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Xml\Element;

/**
 * Answers `ACL`: the access control list of one resource becomes exactly what
 * the body names (RFC 3744 §8.1, R-ACL-09).
 *
 * > An ACL method invocation modifies all non-inherited and non-protected
 * > ACEs in a resource's access control list to exactly match the ACEs
 * > contained within in the DAV:acl XML element (specified in Section 5.5) of
 * > the request body. An ACL request body MUST contain only one DAV:acl XML
 * > element. Unless the non-inherited and non-protected ACEs of the DAV:acl
 * > property of the resource can be updated to be exactly the value specified
 * > in the ACL request, the ACL request MUST fail.
 *
 * **Nothing is written until the whole body has been read.** The list is
 * built first and handed over in one call, so a body whose fifth entry is
 * refused leaves the first four unwritten — which is what "exactly" asks for,
 * and what no winding back afterwards could promise across two storages.
 *
 * ## Three kinds of refusal, kept apart
 *
 * **Poor syntax is `400`, with no `DAV:error` at all**, and §8.1.5 prints the
 * answer: an ACE carrying two principals and both a grant and a deny "fails
 * due to poor syntax", answered `400 Bad Request` with `Content-Length: 0`.
 * It is decided first, because a body that is not well formed cannot be held
 * against a condition on what it says.
 *
 * **A precondition is `403` naming its element** (§8.1.1): "If the constraint
 * is violated, a 403 (Forbidden) or 409 (Conflict) response MUST be returned
 * and the indicated XML element MUST be returned as a child of a top level
 * DAV:error element in an XML response body." Which of the two is RFC 4918
 * §16's rule, §8.1.1 leaving it unsaid: "The most common response status
 * codes are 403 (Forbidden) if the request should not be repeated because it
 * will always fail, and 409 (Conflict) if it is expected that the user might
 * be able to resolve the conflict and resubmit the request." Every condition
 * answered here is of the first kind — the restrictions and the tree are the
 * server's, and the same body will fail again.
 *
 * **A missing privilege is §7.1.1's `403` with `DAV:need-privileges`**, asked
 * for before this runs at all. §3.8: "The DAV:write-acl privilege controls
 * use of the ACL method to modify the DAV:acl property of the resource." It
 * is asked at the seam {@see \DavServices\Plugin\Acl} guards every method on,
 * for the reason R-ACL-05 gives — a write that could only be caught inside a
 * method class would mean a missing seam.
 *
 * ## What is refused here, and what is left to the deployment
 *
 * Four of §8.1.1's twelve conditions are decided from the body against what
 * this server has already declared: `DAV:grant-only` and `DAV:no-invert`,
 * both of which `Plugin\Acl` carries in `DAV:acl-restrictions` and which
 * §8.1.1 makes apply exactly then; `DAV:no-abstract`; and
 * `DAV:not-supported-privilege`. A fifth, `DAV:allowed-principal`, answers
 * §5.5.1's `DAV:property` form, which this library can neither store nor
 * report.
 *
 * `DAV:no-ace-conflict` belongs to {@see IAclWriter}, being "a catchall error
 * code indicating that an implementation-specific ACL restriction has been
 * violated" — a refusal this method does not second-guess and does not
 * translate.
 *
 * Registered like any other method, and by the plugin rather than by the
 * application, so that announcing access control and answering it cannot come
 * apart:
 *
 *     new Acl($server, $resolver, aclWriter: $writer);
 */
final class Acl
{
    /**
     * §5.5.1's six forms a principal may take, in the memo's own order.
     *
     * @var list<string>
     */
    private const THE_SIX_FORMS = [
        '{DAV:}href',
        '{DAV:}all',
        '{DAV:}authenticated',
        '{DAV:}unauthenticated',
        '{DAV:}property',
        '{DAV:}self',
    ];

    /**
     * The four of them that are a name and nothing else, which this server
     * stores as that name: a URL never looks like one of them, so one string
     * carries both forms without ambiguity.
     *
     * @var list<string>
     */
    private const ONLY_A_NAME = [
        '{DAV:}all',
        '{DAV:}authenticated',
        '{DAV:}unauthenticated',
        '{DAV:}self',
    ];

    private readonly Privilege $privileges;

    /**
     * @param Privilege|null $privileges What this server grants everywhere;
     *                                   the tree of RFC 3744 §3 unless an
     *                                   extension has added to it. A resource
     *                                   with privileges of its own is asked
     *                                   for them — see
     *                                   {@see PrivilegesDefinedHere}
     */
    public function __construct(
        private readonly Server $server,
        private readonly IAclWriter $writer,
        ?Privilege $privileges = null,
    ) {
        $this->privileges = $privileges ?? Privilege::standard();
    }

    /**
     * Replaces the list, or refuses and writes nothing.
     *
     * @throws NotFound If there is nothing at the path
     * @throws BadRequest If the body is not one well-formed `DAV:acl`
     * @throws Forbidden If one of §8.1.1's conditions is violated
     */
    public function __invoke(Request $request): Response
    {
        $path = $this->server->path($request);

        // **No dance with the privilege here, unlike a `PROPPATCH`.**
        // `DAV:write-acl` is asked for at the seam before this runs and for
        // every path alike, existing or not: a resolver answers an unknown
        // path an empty set (R-PRIV-04), so whoever may not write the list
        // has already been refused and this `404` is only ever seen by
        // somebody who may.
        $node = $this->server->tree()->node($path);
        $entries = $this->whatWasAskedFor($request, PrivilegesDefinedHere::of($node, $this->privileges));

        // **The one seam this method has**, and it is raised after the body
        // has been read and before a byte of the list is written. RFC 3744
        // §7.5 is what needs it — "A lock on a resource ensures that only the
        // lock owner can modify ACEs that are not inherited and not protected"
        // — and locking is a plugin (R-ARC-02), so this method asks nothing
        // about locks and the plugin knows nothing about this method.
        //
        // 📌 **After the body rather than before it**, so that a body this
        // method will not read answers `400` here as everywhere else, and a
        // `423` is kept for a request that would otherwise have written
        // something. `PROPPATCH` settles it the same way round.
        $this->server->events()->emit(new AccessControlChanging($path));

        $this->writer->setAcl($path, $entries);

        // 📌 **And the tree is not told to forget the node**, unlike after a
        // `PROPPATCH` or a `PUT`. What a write changes here is the access
        // control list, which no node of this library carries: `DAV:acl` is
        // answered from the resolver and a cached node holds nothing that has
        // gone stale. A `forget()` here was written first and taken out again
        // when no test could tell it from its absence — which is what it would
        // be, a statement with nothing to show for itself.

        // §8.1.2 answers `200 OK` and nothing else.
        return new Response(200);
    }

    /**
     * The entries the body names, in the order it names them.
     *
     * @throws BadRequest If the body is not one well-formed `DAV:acl`. A child
     *                    of another name is not a reason: it is struck out
     *                    before the entries are read.
     * @throws Forbidden If one of §8.1.1's conditions is violated
     *
     * @return list<Ace>
     */
    private function whatWasAskedFor(Request $request, Privilege $tree): array
    {
        $body = $request->body();

        if ($body->isEmpty()) {
            throw new BadRequest('An ACL request with no body names no list.');
        }

        $document = $this->server->parse($body);

        if ($document->name() !== '{DAV:}acl') {
            throw new BadRequest('The body of an ACL request is a DAV:acl.');
        }

        $aces = [];

        // **An element this production does not name is not there**: RFC 3744
        // §10 asks for "the XML element ignore rule, as specified in Section
        // 23.3.2 of [RFC2518]", and RFC 4918 §17 grants the client what the
        // rule answers — `(ace*)` is one of the "other element type
        // definitions" to which "extension elements MAY be added". What is
        // left is still `(ace*)`, and a list with no entry in it is §5.5's
        // own case: "If the DAV:acl property is empty, no principal is
        // granted any privilege."
        foreach ($document->everyOneOf('{DAV:}ace') as $child) {
            $aces[] = $this->entryFrom($child, $request, $tree);
        }

        return $aces;
    }

    /**
     * One `DAV:ace`, read against `<!ELEMENT ace ((principal | invert),
     * (grant|deny), protected?, inherited?)>`.
     *
     * 📌 **`DAV:protected` and `DAV:inherited` in a request are passed
     * over.** The content model has them and §8.1.1 names no condition for
     * one arriving here, so refusing would be inventing a precondition; and
     * §8.1's own Implementation Note has a client "remove all inherited and
     * protected ACEs" from the list before it submits one, so a client
     * following it never sends either flag in the first place. What this
     * server stores is neither protected nor inherited,
     * and a `PROPFIND` afterwards says so — a client that left one in can see
     * that it did not take.
     *
     * @throws BadRequest If the entry is not well formed
     * @throws Forbidden If one of §8.1.1's conditions is violated
     */
    private function entryFrom(Element $ace, Request $request, Privilege $tree): Ace
    {
        $who = $ace->theOnlyOneOf('{DAV:}principal', '{DAV:}invert');
        $what = $ace->theOnlyOneOf('{DAV:}grant', '{DAV:}deny');

        if ($who === null || $what === null) {
            throw new BadRequest('A DAV:ace names one principal and either grants or denies.');
        }

        if ($who->name() === '{DAV:}invert') {
            // §8.1.1: "The ACL request MUST NOT include a DAV:invert element.
            // This precondition applies only when the ACL semantics of the
            // resource includes the DAV:no-invert constraint" — which
            // `Plugin\Acl` declares of every resource here.
            throw new Forbidden(
                'This server does not invert a principal, as its DAV:acl-restrictions say.',
                '{DAV:}no-invert',
            );
        }

        if ($what->name() === '{DAV:}deny') {
            // §8.1.1: "The ACEs submitted in the ACL request MUST NOT include
            // a deny ACE. This precondition applies only when the ACL
            // restrictions of the resource include the DAV:grant-only
            // constraint" — likewise declared.
            throw new Forbidden(
                'This server only ever grants, as its DAV:acl-restrictions say.',
                '{DAV:}grant-only',
            );
        }

        return new Ace(
            $this->principalIn($who, $request),
            PrivilegeSet::of($tree, ...$this->privilegesIn($what, $tree)),
        );
    }

    /**
     * Who one `DAV:principal` names, as the read side would report them.
     *
     * @throws BadRequest If it names none of §5.5.1's six forms
     * @throws Forbidden If it names the one this server cannot store
     */
    private function principalIn(Element $who, Request $request): string
    {
        $form = $who->theOnlyOneOf(...self::THE_SIX_FORMS);

        if ($form === null) {
            throw new BadRequest('A DAV:principal names an href, DAV:all, DAV:authenticated, DAV:unauthenticated, DAV:property or DAV:self.');
        }

        if (in_array($form->name(), self::ONLY_A_NAME, true)) {
            return $form->name();
        }

        if ($form->name() === '{DAV:}property') {
            // §8.1.1: "The principals specified in the ACEs submitted in the
            // ACL request MUST be allowed as principals for the resource."
            // This one is well formed and unstorable: the form carries a
            // property name inside it, and neither this seam nor the read
            // side has anywhere to put one — {@see IPrivilegeResolver} says
            // so of the other direction in as many words. A form that cannot
            // be stored is not one this resource allows, and a `400` would
            // tell a client its body was malformed when it was not.
            throw new Forbidden(
                'A DAV:property principal cannot be stored by this server.',
                '{DAV:}allowed-principal',
            );
        }

        // **An href becomes the href the read side deals in**, by way of the
        // path, so that an absolute URL and a path name the same principal
        // and both name it the way `DAV:acl` will report it.
        return $this->server->href($this->pathOfAPrincipal($form->text(), $request));
    }

    /**
     * The path of the principal an href names, refused where it names none.
     *
     * §8.1.1: "Every principal URL in the ACL request MUST identify a
     * principal resource." §4 says what identifies one, and it says it of
     * what the resource **reports**: "a principal MUST report the
     * DAV:principal XML element in the value of the DAV:resourcetype
     * property". So the node is asked for its resource type and not for its
     * class — a deployment that keeps its people in a backend of its own and
     * hangs a node of its own in the tree has principals too, and §4 gives no
     * warrant for refusing them.
     *
     * 📌 **A URL on another server is the other condition.**
     * {@see Server::pathOfUrl()} answers `404` for one, which is right for a
     * destination and wrong twice over here: §8.1.1 asks for `403` with an
     * element, and this server is not saying the resource is missing. It is
     * saying it has nowhere to put a principal of that kind — "The principals
     * specified in the ACEs submitted in the ACL request MUST be allowed as
     * principals for the resource." Whether such a URL identifies a principal
     * **there** is a question this server cannot answer, so it does not claim
     * `DAV:recognized-principal` is broken; §4 has a principal "identified by
     * a URL" and says nothing about whose server it is on. §6 shows the same
     * refusal in the same shape, and that it cannot be announced beforehand:
     * "Note that the client can still get errors from a UNIX server in spite
     * of obeying the <acl-restrictions>, including <D:allowed-principal>
     * (adding an ACE specifying a principal other than the ones in the ACL
     * above)".
     *
     * @throws BadRequest If the text is no URL at all
     * @throws Forbidden If it names no principal this resource can hold
     */
    private function pathOfAPrincipal(string $url, Request $request): string
    {
        try {
            $path = $this->server->pathOfUrl($url, $request);
        } catch (NotFound) {
            throw new Forbidden(
                sprintf('"%s" is on another server, and this one has nowhere to hold such a principal.', $url),
                '{DAV:}allowed-principal',
            );
        }

        try {
            $node = $this->server->tree()->node($path);
        } catch (NotFound) {
            throw new Forbidden(
                sprintf('"%s" names no resource of this server, so it names no principal resource.', $url),
                '{DAV:}recognized-principal',
            );
        }

        if (!$node instanceof IResourceType || !in_array('{DAV:}principal', $node->resourceTypes(), true)) {
            throw new Forbidden(
                sprintf('"%s" names a resource that reports no DAV:principal in its DAV:resourcetype.', $url),
                '{DAV:}recognized-principal',
            );
        }

        return $path;
    }

    /**
     * What one `DAV:grant` grants, read against
     * `<!ELEMENT grant (privilege+)>` and `<!ELEMENT privilege ANY>`.
     *
     * 📌 **One `DAV:privilege` names one privilege**, `ANY` or no `ANY`, and
     * two or none in it is `400`. The memo never spells the content model out
     * in prose, but §5.4 says of the same element in the same memo that "each
     * element in the DAV:current-user-privilege-set property MUST identify a
     * non-abstract privilege from the DAV:supported-privilege-set property" —
     * a privilege, singular, per element. An element naming two would name no
     * privilege at all, which is poor syntax (§8.1.5) rather than a privilege
     * this resource has not: `DAV:not-supported-privilege` would tell a
     * client its privilege is unsupported when what it sent was not one.
     *
     * 📌 **And nothing inside a `DAV:privilege` is struck out**, which is
     * where the ignore rule of §10 stops. RFC 4918 §17 hands an `ANY` element
     * to "the normative text definition for that element", and that text
     * names a privilege — so an element nobody here knows is read there as
     * the name of one, and answered with §8.1.1's condition for a privilege
     * the resource has not. Striking it would answer a client's extension
     * privilege with silence, and this server grants exactly such a name
     * where the resource's own tree defines it.
     *
     * @throws BadRequest If it holds no `DAV:privilege`, or one of them names
     *                    anything but a single privilege
     * @throws Forbidden If a privilege is abstract or in no tree
     *
     * @return list<string>
     */
    private function privilegesIn(Element $grant, Privilege $tree): array
    {
        $names = [];

        // **And the same here**, `(privilege+)` being of the same kind: a
        // privilege named without the element around it is struck with the
        // rest, since RFC 4918 §17 counts "one that may be used in another
        // context but is not expected here" among the unexpected. What is left
        // is judged by the fragment, which stays normative — one privilege at
        // the least, or the refusal below.
        foreach ($grant->everyOneOf('{DAV:}privilege') as $privilege) {
            $named = $privilege->children();

            if (count($named) !== 1) {
                throw new BadRequest('A DAV:privilege names exactly one privilege.');
            }

            $names[] = $this->allowedToBeGranted($named[0]->name(), $tree);
        }

        if ($names === []) {
            throw new BadRequest('A DAV:grant that grants nothing is not an entry.');
        }

        return $names;
    }

    /**
     * That privilege, where this resource has it and it may be put in an
     * entry at all.
     *
     * **Two conditions, two elements, and `PrivilegeSet::of()` would answer
     * both with one exception.** That guard is about never holding a name
     * this server does not grant; this is about telling a client which of
     * §8.1.1's conditions its body broke, and the two speak different
     * languages about the same fact.
     *
     * @throws Forbidden If the privilege is in no tree, or is abstract
     */
    private function allowedToBeGranted(string $name, Privilege $tree): string
    {
        $privilege = $tree->find($name);

        if ($privilege === null) {
            // §8.1.1: "The ACEs submitted in the ACL request MUST be
            // supported by the resource."
            throw new Forbidden(
                sprintf('No privilege "%s" is granted by this resource.', $name),
                '{DAV:}not-supported-privilege',
            );
        }

        if ($privilege->isAbstract()) {
            // §8.1.1: "The ACL request MUST NOT attempt to grant or deny an
            // abstract privilege (see Section 5.3)."
            throw new Forbidden(
                sprintf('The privilege "%s" is abstract and may not be granted to anybody.', $name),
                '{DAV:}no-abstract',
            );
        }

        return $name;
    }
}
