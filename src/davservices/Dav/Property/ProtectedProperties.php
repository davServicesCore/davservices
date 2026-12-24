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

namespace DavServices\Dav\Property;

use DavServices\Dav\INode;
use DavServices\Dav\IResourceType;
use DavServices\Dav\PropPatchResult;

/**
 * The property names a `PROPPATCH` may not change (RFC 4918 §15, R-PROP-01).
 *
 * §15 says what protected means and gives the rule that settles most of the
 * list at once:
 *
 * > A protected property is one that cannot be changed with a PROPPATCH
 * > request. […] A computed property is one with a value defined in terms of a
 * > computation (based on the content and other properties of that resource, or
 * > even of some other resource). **A computed property is always a protected
 * > property.**
 *
 * **One name per sentence, and the sentence is in the list below.** Three are
 * MUSTs, three are computations, two are SHOULDs with their reason in the same
 * line, one is the choice §15.5 leaves to the server, and two come from
 * RFC 4331. What is *not* here matters as much: `DAV:displayname` and
 * `DAV:getcontentlanguage` are SHOULD **NOT** be protected (§15.2, §15.3), and
 * `DAV:creationdate` is a MAY that §15.1 explains a server may well want to
 * leave open — "Some servers allow DAV:creationdate to be changed to reflect
 * the time the document was created if that is more meaningful to the user".
 *
 * **Why this is asked by the method and not by a listener.** Four plugins
 * refuse a change to what each of them computes, with this same `403`:
 * `CalDav`, `Notifications`, `Sharing`, `Sync`. This list is the memo's, set
 * for every RFC 4918 server, so a deployment that registers neither the live
 * properties nor the lock plugin must still not take a `DAV:lockdiscovery` from
 * a client — {@see \DavServices\Plugin\DeadProperties} would hand the stored
 * value to the next `PROPFIND` as though it were the lock state. Measured on
 * 10.12.2026, that is not hypothetical: a `DAV:getlastmodified` a client wrote
 * was **recorded**, and a later `PROPFIND` answered it wherever the
 * dead-property listener had been registered before the live one.
 *
 * **That is less than this DocBlock first claimed**, which was that the value
 * came back because the node had no time of its own — false of a real
 * `Backend\File\File`, which has one. Registered the other way round, as
 * `examples/minimal-webdav` registers them, the live value wins the answer and
 * the forgery waits in the store for something that reads it first. Which is
 * the argument for refusing in the method rather than relying on an order no
 * memo fixes.
 *
 * So {@see \DavServices\Dav\Method\PropPatch} asks this before it emits
 * {@see \DavServices\Dav\Event\PropertiesChanging}, and the
 * `$protectedFromChange` argument of `Plugin\DeadProperties` is left to what it
 * is for: a deployment freezing names of its **own**.
 *
 * The status is §9.2.1's, which names one of these properties in its own
 * example: "403 (Forbidden): The client has attempted to set a protected
 * property, such as DAV:getetag. If returning this error, the server SHOULD use
 * the precondition code 'cannot-modify-protected-property' inside the response
 * body."
 */
final class ProtectedProperties
{
    private const CANNOT_MODIFY_PROTECTED = '{DAV:}cannot-modify-protected-property';

    /**
     * The names, each with the sentence it is here for.
     *
     * - `{DAV:}getetag` — §15.6: "MUST be protected because this value is
     *   created and controlled by the server."
     * - `{DAV:}lockdiscovery` — §15.8: "MUST be protected. Clients change the
     *   list of locks through LOCK and UNLOCK, not through PROPPATCH."
     * - `{DAV:}supportedlock` — §15.10: "MUST be protected. Servers, not
     *   clients, determine what lock mechanisms are supported."
     * - `{DAV:}getcontentlength` — §15.4: "This property is computed,
     *   therefore protected."
     * - `{DAV:}getlastmodified` — §15.7: "SHOULD be protected because some
     *   clients may rely on the value for appropriate caching behavior, or on
     *   the value of the Last-Modified header to which this property is
     *   linked." The reason holds for this server, so the SHOULD is followed.
     * - `{DAV:}resourcetype` — §15.9: "SHOULD be protected. Resource type is
     *   generally decided through the operation creating the resource (MKCOL
     *   vs PUT), not by PROPPATCH." Which is how this library decides it.
     * - `{DAV:}getcontenttype` — §15.5: "Potentially protected if the server
     *   prefers to assign content types on its own (see also discussion in
     *   Section 9.7.1)." This server does prefer that:
     *   {@see \DavServices\Backend\File\File::contentType()} reads the
     *   extension, so a value a client wrote could never come back, and §9.7.1
     *   gives a client the channel that does work — "A PUT request allows a
     *   client to indicate what media type an entity body has".
     * - `{DAV:}supported-report-set` — computed from the reports a deployment
     *   has registered, so §15's flat rule reaches it. RFC 3253 defines the
     *   property and is not among the memos in `docs/referenzen/rfc/`; the
     *   decision rests on §15's own definition, which says the same thing.
     * - `{DAV:}quota-used-bytes` — RFC 4331 §4: "This value of this property
     *   is computed […] A 403 Forbidden response is RECOMMENDED for attempts
     *   to write a protected property, and the server SHOULD include an XML
     *   error body […] with the <DAV:cannot-modify-protected-property/>
     *   precondition tag."
     * - `{DAV:}quota-available-bytes` — RFC 4331 §3: "The value of this
     *   property is protected", with the same `403` and the same precondition.
     *
     * @var list<string>
     */
    private const NAMES = [
        '{DAV:}getetag',
        '{DAV:}lockdiscovery',
        '{DAV:}supportedlock',
        '{DAV:}getcontentlength',
        '{DAV:}getlastmodified',
        '{DAV:}resourcetype',
        '{DAV:}getcontenttype',
        '{DAV:}supported-report-set',
        '{DAV:}quota-used-bytes',
        '{DAV:}quota-available-bytes',
    ];

    /**
     * And the names a memo protects only on a kind of resource.
     *
     * **This is the half of §15's definition the flat list cannot hold** —
     * "Note that a given property could be protected on one type of resource,
     * but not protected on another type of resource" — and RFC 3253 §3.12,
     * which §16 sends the reader to for this very precondition, says the same
     * from the other side: the element is for "a property that is defined by
     * this document, as being protected for that kind of resource".
     *
     * **The kind is read from `DAV:resourcetype`**, because that is how a memo
     * says what a resource is: RFC 3744 §4 has it that "a principal MUST
     * report the DAV:principal XML element in the value of the
     * DAV:resourcetype property". A deployment's own principal class is
     * reached by that, and a check for one class of this library's would not
     * have reached it.
     *
     * - `{DAV:}principal` — RFC 3744 §4 defines four properties on one, and
     *   three of their sections open on "This protected property": §4.1
     *   `DAV:alternate-URI-set`, §4.2 `DAV:principal-URL` and §4.4
     *   `DAV:group-membership`. **`DAV:group-member-set` is deliberately not
     *   among them**: §4.3 is the one section of the four that neither calls
     *   its property protected nor asks that it be supported at all, so a
     *   server that will not have it written says what §9.2.1's *other* `403`
     *   says — "The client, for reasons the server chooses not to specify,
     *   cannot alter one of the properties" — and naming the precondition
     *   there would claim a protection no memo gives.
     *
     * @var array<string, list<string>>
     */
    private const BY_KIND_OF_RESOURCE = [
        '{DAV:}principal' => [
            '{DAV:}alternate-URI-set',
            '{DAV:}principal-URL',
            '{DAV:}group-membership',
        ],
    ];

    /**
     * Settles every protected name the request asks about, and touches nothing
     * else.
     *
     * **A removal is a change.** §14.23's `DAV:remove` is an instruction of the
     * same `DAV:propertyupdate` as `DAV:set`, so the names are read from what
     * the request asks for as a whole rather than from the values it carries —
     * a client cannot take away what it may not set.
     *
     * **The refusal does not depend on who else is listening.** A name settled
     * here is no longer open, so a store that claims what nobody has taken on
     * is never offered it; and a status is a refusal, so
     * {@see PropPatchResult::hasFailure()} stops every writer that any listener
     * had claimed — §9.2's all-or-none, which is why one `403` leaves the rest
     * of the request at `424` rather than at a `200` nothing kept.
     *
     * **The node is asked what kind it is and nothing else.** It is not asked
     * to take the write, nor to say why it would refuse one: what protects
     * these names is the memo, and a node that answers `DAV:resourcetype` has
     * said everything the memo needs to know — see
     * {@see BY_KIND_OF_RESOURCE}. A node that says nothing about its kind is
     * left with the flat list, which holds for every resource of RFC 4918.
     */
    public static function refuseWhatIsProtectedIn(PropPatchResult $result, INode $node): void
    {
        $protected = self::NAMES;

        if ($node instanceof IResourceType) {
            foreach ($node->resourceTypes() as $kind) {
                $protected = array_merge($protected, self::BY_KIND_OF_RESOURCE[$kind] ?? []);
            }
        }

        foreach (array_keys($result->mutations()) as $name) {
            if (in_array($name, $protected, true)) {
                $result->set($name, 403, self::CANNOT_MODIFY_PROTECTED);
            }
        }
    }
}
