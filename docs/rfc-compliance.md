# RFC compliance

Section by section, what this library keeps and where that is tried.

## How to read this

One row per section of the memo, taken from the memo itself. `bin/check-rfc-matrix.php`
reads the headings out of `docs/referenzen/rfc/` and fails the build when a
section has no row, when a row names a section that does not exist, or when
one section has two rows. **A matrix with gaps is worse than none**: it reads
as a statement about every section and would be one about some of them.

| State | Meaning |
|---|---|
| ✔ | Kept, with the case named beside it |
| ◻ | Nothing for an implementation to do — prose, a registration, an example, a reference |
| ⚠ | Open, and the row says what is missing |

**Each memo is a chunk of its own**, because a row is a claim and a claim is
checked against the code before it is written down. RFC 4918 and RFC 6638 are
here; RFC 3744, 4791, 6352, 6578 and 5545 follow, and `COVERED` in the gate is
the record of which ones this document already speaks for.

Where a row says ⚠, the reason is kept in `.TODO/anforderungen/DONE.md` beside
the chunk that found it.

## RFC 4918 — HTTP Extensions for Web Distributed Authoring and Versioning

| § | What it asks | State | Where | Case |
|---|---|---|---|---|
| 1 | Introduction | ◻ | — | — |
| 2 | Notational conventions, and RFC 2119's key words | ◻ | — | — |
| 3 | Terminology: URI/URL mapping, member and internal member, live and dead property, principal, state token | ◻ | — | — |
| 4 | Data model for resource properties | ◻ | — | — |
| 4.1 | Live and dead properties: a live property's syntax and semantics are the server's, a dead one's the client's | ✔ | `Dav\Property\LiveProperties` answers the live ones and `Plugin\DeadProperties` records a dead one as it came | `LivePropertiesTest`, `DeadPropertiesTest` |
| 4.2 | Why a property rather than an HTTP header | ◻ | — | — |
| 4.3 | A property value is a well-formed XML fragment, and a server MUST preserve the namespace, the local name, an `xml:lang` in scope and the element or character children of a dead property | ✔ | `Xml\Element` carries a value as the tree it arrived as, attributes and all, and the store writes and reads that tree through `Xml\Writer` and `Xml\Reader` | `PropertyStorageTest`, `MemoryPropertyStorageTest`, `WriterTest`, `ReaderTest` |
| 4.3.1 | Example — property with mixed content | ◻ | — | — |
| 4.4 | A property name is a namespace and a local name, the namespace is flat, and one resource cannot hold the same name twice | ✔ | `{namespace}localname` is the one form the library talks in (R-XML-03), so a name is a key and a second write replaces the first rather than joining it | `ElementTest`, `PropertyStorageTest` |
| 4.5 | Source resources and output resources — "not solved in this specification and has been deferred" | ◻ | — | — |
| 5 | All DAV-compliant resources MUST support the HTTP URL namespace model | ✔ | `Uri\Path` holds a path as its segments and `Dav\Tree` walks them to a node | `PathTest`, `TreeTest` |
| 5.1 | The namespace is hierarchical and delimited by `/`; it need not be consistent, and a resource MAY have more than one URI | ✔ | `Uri\Path` normalises and compares segment by segment; nothing requires a parent to exist | `PathTest` |
| 5.2 | A collection maps path segments to resources, at most one mapping per segment, and `Depth` says how far a method reaches | ✔ | `Dav\ICollection` is that mapping and `Dav\Tree` resolves it; `Depth` is read once in `Http\Headers` and honoured per method | `TreeTest`, `HeadersTest`, `PropFindTest` |
| 6 | Locking | ◻ | — | — |
| 6.1 | The lock model: direct and indirect locks, a server MUST NOT create a conflicting lock, a member bound under a deep lock MUST become locked by it, and a lock taken on an unmapped URL goes with the request that deletes what was created | ✔ | `Plugin\Locks::refuseWhereItWouldConflict()` asks both what holds the path and what is held below it; membership of a deep lock is by path rather than by a stored list, so a member bound later is inside it and one removed is out of it | `LocksTest`, `LockEnforcementTest` |
| 6.2 | Exclusive and shared locks: a request for a new shared lock on a shared-locked resource MUST succeed | ✔ | Two locks conflict only where at least one is exclusive, which is the whole of the rule | `LocksTest` |
| 6.3 | Locking is not required of a compliant resource, and a server may support any combination of scopes | ✔ | The plugin is something an application registers or leaves out; a server without it answers no `2` in `DAV` and no `LOCK` in `Allow` | `LocksTest`, `OptionsTest` |
| 6.4 | A locked resource's creator, and that write access MUST be enforced through normal privilege mechanisms rather than through the obscurity of a token | ⚠ | The second MUST is kept: a `LOCK` on something that exists needs `DAV:write-content`, so holding a token is no substitute for a privilege. **The first is not**: `refuseUnlessFree()` checks that a token was submitted, not that the authenticated principal is the one who took the lock, so a second principal who learns a token may write | `LockingUnderAclTest` |
| 6.5 | A lock token is an opaque URI, unique across all resources for all time, and a client MUST NOT read anything into one | ✔ | `Dav\Locks\LockToken::fresh()` is a version 4 UUID drawn from `random_bytes()` and `random_int()` behind `opaquelocktoken:` — unguessable rather than merely unique, because guessing it is the attack | `LockTokenTest` |
| 6.6 | A lock MAY have a lifetime; the counter MUST restart on a successful refresh, and an expired lock SHOULD be removed as though `UNLOCK` had run | ✔ | `Plugin\Locks::refreshed()` sets a new end from the request's `Timeout`; every query carries the current moment, so a lock that has run out is gone for every reader without anything having to sweep | `LocksTest`, `MemoryLockBackendTest`, `LockBackendTest` |
| 6.7 | Any resource supporting `LOCK` MUST support `DAV:supportedlock` | ✔ | `Plugin\Locks::describe()` answers it from the kinds this plugin takes | `LocksTest` |
| 6.8 | Any resource supporting `LOCK` MUST support `DAV:lockdiscovery`, and MAY name the tokens in it | ✔ | `Plugin\Locks::describe()` answers it from what is held at the path, token and all | `LocksTest`, `LockDiscoveryTest` |
| 7 | A write lock: a client MUST submit a token it is authorised to use with any request that changes a locked resource | ✔ | Every change passes one of four seams — content, bind, unbind, properties — and `refuseUnlessFree()` answers `423` with `DAV:lock-token-submitted` where no token for what is held was named | `LockEnforcementTest` |
| 7.1 | A write lock covers the dead properties as well as the content; a live property may still change under its own schema | ✔ | `PropertiesChanging` is a seam of its own, because a `PROPPATCH` passes through none of the other three; live properties are worked out per request and are not stored, so nothing holds them still | `LockEnforcementTest` |
| 7.2 | Avoiding lost updates, and why a lock rather than an entity tag | ◻ | — | — |
| 7.3 | A `LOCK` on an unmapped URL MUST create an empty non-collection resource, answer `201`, give `DAV:lockdiscovery` and `DAV:supportedlock` values, and MUST NOT be turned into a collection | ✔ | `createWhereNothingIsYet()` binds an empty file through the seam a `PUT` uses, so the answer is `201` and the path answers both properties like any other; once it exists, `MKCOL` on it is `405` by `DAV:resource-must-be-null`. Lock-null resources are §7.3's MAY and are deliberately not implemented | `LocksTest`, `MkColTest` |
| 7.4 | A deep lock on a collection: a conflicting request MUST fail with `423` and SHOULD carry `DAV:no-conflicting-lock`, and a resource added inside MUST be protected automatically | ✔ | `refuseWhereItWouldConflict()` throws `Locked` carrying that element; what a deep lock covers is decided by path at the moment of asking, so a member bound afterwards is inside it with nothing written down | `LocksTest`, `LockEnforcementTest` |
| 7.5 | A token is submitted in the `If` header, and otherwise the method MUST fail | ✔ | `Http\IfHeader` reads the lists and the tagged forms, and the plugin compares what they name against what is held | `IfHeaderTest`, `LockEnforcementTest` |
| 7.5.1 | Example — write lock and `COPY` | ◻ | — | — |
| 7.5.2 | Example — deleting a member of a locked collection | ◻ | — | — |
| 7.6 | A `COPY` MUST NOT duplicate the source's write lock, a `MOVE` MUST NOT carry the lock with the resource, and a destination inside an existing lock MUST take what arrives into it — with a token for source and destination both | ✔ | `Plugin\Locks` registers nothing on `AfterCopy` or `AfterMove`, which is what makes both MUST NOTs hold — unlike `Plugin\DeadProperties`, which does follow a copy. `refuseAMoveThatIsHeld()` asks for both ends, and a destination under a deep lock covers what arrives because coverage is by path | `LockEnforcementTest`, `CopyTest`, `MoveTest` |
| 7.7 | A `LOCK` with no body refreshes an existing lock: the server MUST NOT create a second one, and the timers MUST be reset | ✔ | An empty body goes to `refreshed()`, which sets a new end on the lock the `If` header names and answers `200` with no `Lock-Token` header | `LocksTest` |
| 8 | General request and response handling | ◻ | — | — |
| 8.1 | A server MUST return authorisation errors in preference to other errors, so that a refusal does not tell an anonymous client that a protected resource is there | ⚠ | **Three kinds of leak closed, each measured.** (1) The conditional header no longer comes first: `Dav\Server::answer()` emits `BeforeMethod` — the seam every authorisation check here hangs on — before reading the `If` header of §10.4, so an anonymous request with a failing `If` is refused by the authorisation instead of being told `412`. (2) On the write seams `BeforeWriteContent`, `BeforeBind`, `BeforeUnbind`, `BeforeMove` and `PropertiesChanging`, `Plugin\Acl` registers each refusing guard at `EventEmitter::DEFAULT_PRIORITY - 1`, so its refusal is raised before any other guard on the same seam whichever order the plugins were registered in — measured before that, an anonymous `PUT` to a path somebody else held answered `423` with `Plugin\Locks` registered first and `403` with `Acl` first. (3) `Dav\Method\Put` and `Dav\Method\MkCol` emit the bind seam before asking the tree for the parent collection, so an anonymous write into a collection that is not there is answered `403` rather than §9.7.1's `409`: the pair of answers told a stranger whether the parent existed, and each sentence keeps its own case because whoever may bind still hears the `409`. Throughout, the `403` carries RFC 3744 §7.1.1's `DAV:need-privileges`, so a client learns what it lacked rather than what is there. (4) **What is in the way no longer answers before the question whether the client may be there at all.** `Dav\Method\Put` asks `PrivilegeNeeded` for `DAV:write-content` on the path before refusing a collection with §9.7.2's `405`; `Dav\Method\MkCol` asks for `DAV:bind` on the parent before §9.3.1's `405`; `Dav\Method\Transfer` emits both of its seams before §10.6's `412`. Measured before the change, an anonymous `MOVE` with `Overwrite: F` answered `412` where the destination was taken against `403` where it was free, and under somebody else's deep lock `412` against `423` — two pairs, each saying whether anything is at the destination. §10.6 orders this itself: "The server MUST do authorization checks before checking this or any conditional header." Each sentence keeps its own case: whoever may write there still hears `405`, whoever may carry the resource over still hears `412`. And `COPY` is **not** covered by being a reading method — `Plugin\Acl::READING` asks `DAV:read` on the source, while the `412` is about the destination. Throughout, the `403` carries RFC 3744 §7.1.1's `DAV:need-privileges`, so a client learns what it lacked rather than what is there. (5) **What is not there no longer answers before the question either.** `Dav\Method\Delete`, `Dav\Method\Move` and `Dav\Method\PropPatch` looked their path up first, so the answer said whether anything is there — measured anonymously with nothing granted: `404` for a path holding nothing against `403` for one it may not touch, in all three. Each now asks `PrivilegeNeeded` where the path holds nothing, and only there, for the privilege its own seam would ask for: `DAV:unbind` on the collection above it for the two that remove (RFC 3744 §3.10), `DAV:write-properties` on the path itself for the one that writes properties (§3.3). **Nothing asked for that `404`**: §9.6, §9.9.4 and §9.2 list these methods' status codes and a `404` is in none of them, and RFC 9110 §15.5.5 words the general case so as to permit the opposite outright — a `404` "indicates that the origin server did not find a current representation for the target resource or is not willing to disclose that one exists". **The library already answered this way on its other half**, which is what made the three the inconsistency rather than the standard: `GET` is refused `403` at `BeforeMethod`, and a `LOCK` on an unmapped URL binds a lock-null resource (§7.3), so the bind seam asks. The same move caught §9.6.1's `400` for a `Depth` other than infinity, which is the one refusal in `DELETE` worked out from the **node**: it was only ever answered where the path held a collection, so `400` against `403` said which kind of thing is there. A `COPY` needed nothing there and that reason does hold, because its request target **is** its source. And the root is asked about nothing, because RFC 3744 §3.10's collection does not exist above it. 📌 **This does not decide R-ACL-06** (`403` or `404` where a client may not read, which is RFC 9110's second clause): it is what makes that setting implementable, because until the question comes before the lookup one of the two answers is settled before anybody asks. A refusal worked out from the request alone is deliberately left in front of the seams — a `Destination` this server does not serve, a `Depth` or an `Overwrite` this protocol does not have: none of them reads the tree, so none can leak what §8.1's own reason names **Still open, one site, measured:** `Plugin\Locks` asks the tree for the parent collection before it emits the bind seam, so an anonymous `LOCK` on a path whose ancestors are missing answers `409` where the same `LOCK` beside a collection that is there answers `403` — §9.7.1's leak of (3) surviving in a plugin rather than in a method, and its own chunk | `ServerTest`, `AuthorisationBeforeOtherGuardsTest`, `AuthorisationBeforeTheConflictTest`, `AuthorisationBeforeWhatIsInTheWayTest`, `AuthorisationBeforeWhatIsNotThereTest` |
| 8.2 | An XML body's media type SHOULD be `application/xml`, a server MUST accept both that and `text/xml`, and a body that is not well formed MUST be refused with `400` | ✔ | Nothing gates on the request's media type, so both arrive alike; `Xml\Reader` answers a malformed, oversized, too deeply nested or entity-bearing body with `BadRequest`, and every XML answer leaves as `application/xml; charset=utf-8` | `ReaderTest`, `PropFindTest` |
| 8.3 | Every `href` in a Multi-Status MUST be a valid URL, with no relative reference and no dot-segment, and an identifier for a collection SHOULD end in `/` | ✔ | `Dav\Server::href()` builds one absolute percent-encoded path through `Uri\Path`, and `hrefOf()` adds a collection's trailing slash in the single place that names resources — `PROPFIND` is no longer the only method that lists them | `ServerTest`, `PathTest`, `PropFindTest` |
| 8.3.1 | Example — correct URL handling | ◻ | — | — |
| 8.4 | A server MUST examine every request for a body even where none is expected, and MUST refuse with `415` where it would ignore one | ⚠ | **Not kept**: `DELETE`, `COPY`, `MOVE` and `UNLOCK` never look at the body, so a client reaching for an extension is answered as though it had asked for the plain method. `MKCOL` is the one that does read it, because RFC 5689 gives it a body to read | — |
| 8.5 | The server MUST do authorisation checks before checking any HTTP conditional header | ✔ | `Dav\Server::answer()` emits `BeforeMethod` first and reads the `If` header of §10.4 afterwards, and only where no listener answered. The four conditional headers of RFC 9110 are not checked at all — `Http\ConditionalRequest` parses `If-Match`, `If-None-Match`, `If-Unmodified-Since` and `If-Modified-Since`, and nothing in `src` calls it — so for those there is no order to get wrong rather than one that is kept | `ServerTest` |
| 8.6 | Strong entity tags are preferred, and a server SHOULD NOT change the ETag or `Last-Modified` of a resource whose body and location are unchanged | ✔ | `Http\ETag` keeps the strong and the weak form apart; what an entity tag is made of belongs to the backend, and the shipped file backend derives it from the file's own length and time of change, which nothing but a write moves | `ETagTest`, `FileTest` |
| 8.7 | An error response body may carry a machine-readable condition | ✔ | `Xml\Error` is that body, written in one place and used twice — by the server for a request that failed whole, by `Xml\MultiStatus` for one that failed per resource | `ErrorTest`, `DavExceptionTest` |
| 8.8 | For any URL, `Last-Modified` MUST increment on every state change, and an ETag MUST NOT be reused for two different states | ⚠ | `Last-Modified` and the entity tag both come from the file itself, so a write moves both. But the shipped file backend's tag is `W/"mtime-size"`, and two writes inside one second that leave the length alone give the same tag for two states, which is what this section forbids outright. It is **marked weak** (RFC 9110 §8.8.3) and the class says why, so no client is told it is strong; a deployment that needs the letter of this section gives a backend that reads the content | `FileTest` |
| 9 | HTTP methods for distributed authoring | ◻ | — | — |
| 9.1 | All compliant resources MUST support `PROPFIND` and the `DAV:propfind` element; `Depth` 0 and 1 MUST be supported and infinity SHOULD be, a missing `Depth` is treated as infinity, an empty body as `allprop`, and the answer is a `DAV:multistatus` of `application/xml` | ✔ | `Dav\Method\PropFind` reads `prop`, `propname`, `allprop` and `allprop`/`include`; a missing header becomes infinity, which a server that does not answer infinity then refuses — so the two rules meet in one place | `PropFindTest`, `PropFindLimitTest` |
| 9.1.1 | A server MAY refuse `Depth: infinity` on a collection with `403`, and SHOULD then use `DAV:propfind-finite-depth` | ✔ | Infinite depth is off unless the application switches it on (R-DAV-02), and the refusal carries that very element so a client learns what to send instead | `PropFindLimitTest` |
| 9.1.2 | The statuses a `DAV:propstat` carries: `200`, `401`, `403`, `404` | ✔ | `Dav\PropFindResult` keeps a status per property — a name nobody answers is `404`, one that may not be read is `403` — and `Xml\MultiStatus` groups them into one `propstat` per status | `PropFindResultTest`, `MultiStatusTest`, `AclEnforcementTest` |
| 9.1.3 | Example — retrieving named properties | ◻ | — | — |
| 9.1.4 | Example — using `propname` to retrieve all property names | ◻ | — | — |
| 9.1.5 | Example — using so-called `allprop` | ◻ | — | — |
| 9.1.6 | Example — using `allprop` with `include` | ◻ | — | — |
| 9.2 | All compliant resources MUST support `PROPPATCH`, MUST process instructions in document order, MUST either execute all or none, and MUST answer a Multi-Status that is not cached | ✔ | `Dav\Method\PropPatch` keeps the body's order, settles every name before anything is written, and answers `207`; a `207` carries no freshness and is not cacheable by default, so nothing has to say so | `PropPatchTest`, `PropPatchResultTest` |
| 9.2.1 | The statuses a `DAV:propstat` carries here: `200`, `403` — with `DAV:cannot-modify-protected-property` for a protected name — `409` and `424` | ✔ | `Dav\PropPatchResult` carries the status per name; `Plugin\DeadProperties` answers `403` with that precondition for a name a deployment protects, and a name nobody takes gets `403` while the rest of the request gets `424` | `PropPatchTest`, `DeadPropertiesTest` |
| 9.2.2 | Example — `PROPPATCH` | ◻ | — | — |
| 9.3 | `MKCOL` creates a collection: all ancestors MUST already exist or the method MUST fail, a body the server does not understand MUST be `415`, and the new collection SHOULD have no members | ✔ | `Dav\Method\MkCol` answers `409` for a missing parent and `405` where something is there already; an unreadable body or any root element but `DAV:mkcol` is `415`, which is what litmus's `mkcol_with_body` asks about. This section asks for a failure and names no code, so §8.1 picks which failure it is: whoever may not bind on the parent hears `403` whether the path is free, taken, or missing its ancestors | `MkColTest`, `MkColResponseTest`, `AuthorisationBeforeWhatIsInTheWayTest` |
| 9.3.1 | `MKCOL` status codes, and that a server MUST NOT create intermediate collections automatically | ✔ | The parent is looked up and not made: `409` where it is missing, and nothing below the request's own path is touched | `MkColTest` |
| 9.3.2 | Example — `MKCOL` | ◻ | — | — |
| 9.4 | `GET` and `HEAD` for collections: the semantics are unchanged, and what a collection returns is the server's to choose | ✔ | `Dav\Method\Get` answers `405` for a collection, because a tree of files has no body to give; `Plugin\Browser` is what an application registers where a collection should answer a listing | `GetTest`, `BrowserTest` |
| 9.5 | `POST` for collections: the semantics are unspecified, and a server may do what it likes | ✔ | `Dav\Method\Post` is a seam rather than a behaviour — it reads the body's root element and hands it to whichever plugin answers that element, and refuses one nobody answers with `415` | `PostTest` |
| 9.6 | A successful `DELETE` MUST destroy locks rooted on the deleted resource, MUST remove the mapping, and a later request to that URI MUST be `404` | ⚠ | The mapping goes and a later request is `404`. **The locks do not go**, and deliberately: `Backend\ILockBackend` says a lock "goes on holding a path after what was there has been deleted — which is what keeps a second client from putting something else in its place". `Plugin\Locks` removes a lock only in `UNLOCK`. The reasoning is on record, and this section's wording is against it | `DeleteTest`, `LockEnforcementTest` |
| 9.6.1 | `DELETE` on a collection MUST act as `Depth: infinity`, a client MUST NOT send any other `Depth`, an ancestor of a member that stayed MUST NOT be deleted, and a failure MUST be a `207` naming the URL that caused it — with `424` and `204` kept out of it | ✔ | `Dav\Method\Delete` refuses any `Depth` but infinity — behind the authorisation question since 09.12.2026, because that refusal reads the node and so was only ever answered where the path held a collection (§8.1) — reports one `DAV:response` per path that stayed and answers `204` where everything went; a collection holding something that may not go stays itself, and the report names the member rather than the collection | `DeleteTest`, `LockEnforcementTest` |
| 9.6.2 | Example — `DELETE` | ◻ | — | — |
| 9.7 | `PUT` requirements | ◻ | — | — |
| 9.7.1 | `PUT` to a path whose parent collection is missing MUST fail with `409`; a `Content-Type` for a new resource is the client's to give, and the server MAY assign one or none | ✔ | `Dav\Method\Put` answers `409` for a missing parent, `201` where it created and `204` where it replaced; what media type a stored file reports is the backend's, and the file backend reads it from the name | `PutTest`, `FileTest` |
| 9.7.2 | A `PUT` to an existing collection MAY be refused | ✔ | Refused: `405`, because a collection has no body to write and a silent success would lose the client's content. It is a MAY, so §8.1's MUST comes first: whoever may not write that content hears `403`, which is what a path holding a **file** answers, and the pair no longer says which of the two is there | `PutTest`, `AuthorisationBeforeWhatIsInTheWayTest` |
| 9.8 | `COPY` duplicates a resource at the `Destination`; the header MUST be present, every compliant resource MUST support the method, and the answer MUST NOT be cached | ✔ | `Dav\Method\Transfer` carries what `COPY` and `MOVE` share: a missing or unreadable `Destination` is `400`, and `201` or `204` says whether something was there | `CopyTest`, `MoveTest` |
| 9.8.1 | `COPY` for non-collection resources: the destination is a copy of the source's body | ✔ | The source is read and written through `Dav\ICopyTarget` where the backend offers one, and otherwise member by member | `CopyTest` |
| 9.8.2 | Dead properties SHOULD be duplicated on the destination, and live ones as appropriate | ✔ | `Plugin\DeadProperties` follows a copy on `AfterCopy` and asks the store to copy what it kept; live properties are worked out afresh at the destination, which is what keeps `getetag` and `getlastmodified` from arriving as somebody else's | `DeadPropertiesTest`, `CopyTest` |
| 9.8.3 | `COPY` on a collection without `Depth` acts as infinity; `0` and `infinity` MUST both be supported and nothing else; a failure MUST be a `207` naming the URL, with `424` kept out | ✔ | `Dav\Method\Copy` takes `0` and `infinity` and refuses `1`, because a one-level copy is not an operation this protocol has | `CopyTest` |
| 9.8.4 | With `Overwrite: F` and something at the destination, the server MUST fail; with `Overwrite: T` the destination is replaced and the collection afterwards MUST be the same as the source | ✔ | `Dav\Method\Transfer` answers `412` where something is there and the request said not to replace it, and deletes before it writes where it may | `CopyTest`, `MoveTest` |
| 9.8.5 | `COPY` status codes: `201`, `204`, `403`, `409`, `412`, `423`, `502`, `507` | ✔ | Each is the exception that says it — `Exception\Conflict`, `PreconditionFailed`, `Locked`, `BadGateway`, `InsufficientStorage` — and the server turns an `Exception\IHttpFailure` into its status in one place | `CopyTest`, `DavExceptionTest` |
| 9.8.6 | Example — `COPY` with overwrite | ◻ | — | — |
| 9.8.7 | Example — `COPY` with no overwrite | ◻ | — | — |
| 9.8.8 | Example — `COPY` of a collection | ◻ | — | — |
| 9.9 | `MOVE` is a copy followed by a delete; the `Destination` MUST be present, every compliant resource MUST support the method, and the answer MUST NOT be cached | ✔ | `Dav\Method\Move` shares `Dav\Method\Transfer` with `COPY` and asks the backend for `Dav\IMoveTarget` where it has one, so a rename need not read and rewrite the content | `MoveTest` |
| 9.9.1 | Dead properties MUST be moved with the resource, live ones SHOULD be, and `DAV:creationdate` SHOULD stay | ✔ | `Plugin\DeadProperties` follows a move on `AfterMove` and asks the store to move what it kept rather than copy it, so nothing is left behind at the old path | `DeadPropertiesTest`, `MoveTest` |
| 9.9.2 | `MOVE` on a collection MUST act as `Depth: infinity` and a client MUST NOT send any other `Depth`; a failure MUST be a `207` naming the URL | ✔ | `Dav\Method\Move` takes infinity alone and refuses `0` and `1` | `MoveTest` |
| 9.9.3 | The `Overwrite` header on a `MOVE` | ✔ | The same seam as `COPY`: `412` where something is there and the request said not to replace it | `MoveTest` |
| 9.9.4 | `MOVE` status codes: `201`, `204`, `403`, `409`, `412`, `423`, `502` | ✔ | The same exceptions, turned into statuses in the same place | `MoveTest`, `DavExceptionTest` |
| 9.9.5 | Example — `MOVE` of a non-collection | ◻ | — | — |
| 9.9.6 | Example — `MOVE` of a collection | ◻ | — | — |
| 9.10 | `LOCK` takes a lock described by a `DAV:lockinfo` body, and the answer carries `DAV:lockdiscovery` | ✔ | `Plugin\Locks::lock()` reads the body through `Dav\Locks\LockRequest` and answers the discovery of the lock it took | `LocksTest`, `LockRequestTest` |
| 9.10.1 | Creating a lock on an existing resource | ✔ | The scope, depth, owner and timeout come from the request; the token comes from `Dav\Locks\LockToken` and goes into the store and into the `Lock-Token` header | `LocksTest` |
| 9.10.2 | A `LOCK` with no body refreshes the lock the `If` header names, and the timers are reset | ✔ | `Plugin\Locks::refreshed()`; a refresh that names no lock held here is `412` | `LocksTest` |
| 9.10.3 | Depth and locking: `0` and `infinity` only, and a deep lock covers every member | ✔ | `Dav\Locks\LockRequest` reads the two values and nothing else; coverage is by path, so a member bound later is inside the lock | `LockRequestTest`, `LocksTest` |
| 9.10.4 | A `LOCK` on an unmapped URL creates an empty resource and answers `201` | ✔ | `createWhereNothingIsYet()` binds it through the `BeforeBind` seam, so a deployment's privileges are asked before anything is made, and `409` where the collection it would go in is missing | `LocksTest`, `LockingUnderAclTest` |
| 9.10.5 | The lock compatibility table: a shared lock joins a shared one, an exclusive lock joins nothing | ✔ | One rule covers the table — two locks conflict where at least one is exclusive — and every cell of it has a case | `LocksTest` |
| 9.10.6 | `LOCK` responses: `200` for a refresh, `201` where the resource was created, `409`, `412`, `423`, and the `Lock-Token` header on a new lock only | ✔ | `Plugin\Locks::answer()` carries the status, and the header goes only on a lock that was taken — a refresh answers without one | `LocksTest` |
| 9.10.7 | Example — simple lock request | ◻ | — | — |
| 9.10.8 | Example — refreshing a write lock | ◻ | — | — |
| 9.10.9 | Example — multi-resource lock request | ◻ | — | — |
| 9.11 | `UNLOCK` releases the lock the `Lock-Token` header names | ✔ | `Plugin\Locks::unlock()` takes the token out of the header, finds the lock held at that path and removes it; a deep lock may not be released from inside it | `LocksTest` |
| 9.11.1 | `UNLOCK` status codes: `204`, `400` without the header, `409` where the token names no lock at that path | ✔ | Each refusal is its own exception, and the success is a bare `204` | `LocksTest` |
| 9.11.2 | Example — `UNLOCK` | ◻ | — | — |
| 10 | HTTP headers for distributed authoring | ◻ | — | — |
| 10.1 | A compliant resource MUST answer `OPTIONS` with a `DAV` header naming its compliance classes, and a resource that is not WebDAV SHOULD NOT advertise support | ✔ | `Dav\Method\Options` emits `OptionsRequested` and every plugin adds what it keeps — `Plugin\Locks` adds `2`, `Plugin\Acl` adds `access-control` — so the header is the sum of what is registered rather than a constant somebody has to remember to change | `OptionsTest`, `LocksTest`, `AclTest` |
| 10.2 | `Depth` is `0`, `1` or `infinity`; every header of a request MUST be applied to every resource the method reaches, and `Depth` MUST be ignored on a resource with no internal members | ✔ | `Http\Headers` reads it once and each method says what it takes: `PROPFIND` all three, `COPY` nought and infinity, `DELETE` and `MOVE` infinity alone, `LOCK` nought and infinity. A file is a leaf, so a depth asked of one reaches it and stops | `HeadersTest`, `PropFindTest`, `CopyTest`, `DeleteTest` |
| 10.3 | `Destination` is required by `COPY` and `MOVE`; a destination on another server MUST fail, and one the server cannot read SHOULD be `400` | ✔ | `Dav\Method\Transfer` answers `400` where the header is missing or unreadable and `502` where it names another host or a path outside what this server is mounted at | `CopyTest`, `MoveTest` |
| 10.4 | The `If` header: a state token or entity tag the request is conditional on, and a header that evaluates false MUST fail with `412` | ✔ | `Http\IfHeader` reads the untagged and tagged forms and `Dav\Precondition\RequestConditions` evaluates them against `Dav\Precondition\ResourceState`, which asks the tree for an entity tag and the plugins for state tokens through `StateTokensRequested` | `IfHeaderTest`, `RequestConditionsTest`, `ResourceStateTest` |
| 10.4.1 | Purpose: if every list fails, the request MUST fail with `412` | ✔ | One list that holds is enough, and none holding is `412` — tried from both sides | `LockEnforcementTest`, `RequestConditionsTest` |
| 10.4.2 | Syntax: a tagged or untagged list of conditions, each a state token or an entity tag, optionally negated with `Not` | ✔ | `Http\IfHeader`, `Http\IfList` and `Http\IfCondition` are that grammar, and a header that cannot be read is refused rather than passed over | `IfHeaderTest` |
| 10.4.3 | List evaluation: a list holds where every condition in it holds, and the header holds where any list does | ✔ | `Http\IfList::holdsFor()` is the conjunction and `Http\IfHeader` the disjunction, each with its own case | `IfHeaderTest`, `LockEnforcementTest` |
| 10.4.4 | Matching state tokens and entity tags: a server MUST use either the strong or the weak comparison as the method requires | ✔ | `Http\ETag` carries the two comparisons apart, and `Dav\Precondition\ResourceState` asks for the one the condition needs | `ETagTest`, `ResourceStateTest` |
| 10.4.5 | A client behind a non-DAV-aware proxy MUST use `Cache-Control: no-cache` | ◻ | The client's, not the server's | — |
| 10.4.6 | Example — no-tag production | ◻ | — | — |
| 10.4.7 | Example — using `Not` with the no-tag production | ◻ | — | — |
| 10.4.8 | Example — causing a condition to always evaluate to true | ◻ | — | — |
| 10.4.9 | Example — tagged list `If` header in `COPY` | ◻ | — | — |
| 10.4.10 | Example — matching lock tokens with collection locks | ◻ | — | — |
| 10.4.11 | Example — matching entity tags on unmapped URLs | ◻ | — | — |
| 10.5 | `Lock-Token` on an `UNLOCK` MUST identify a lock that contains the resource | ✔ | `Plugin\Locks::unlock()` looks the token up among the locks held at that path, so a token that names a lock held elsewhere is `409`, and a deep lock cannot be released from inside it | `LocksTest` |
| 10.6 | `Overwrite` is `T` or `F`, a missing header is `T`, `F` over something that is there MUST fail with `412`, authorisation MUST be checked before this header, and every compliant resource MUST support it | ✔ | `Dav\Method\Transfer` reads it, defaults to `T` and answers `412` — **after emitting both of its seams**, which is what this section's own "The server MUST do authorization checks before checking this or any conditional header" asks for. ⚠ **Until 08.12.2026 this row said the order came from `BeforeMethod`, and that was wrong twice over**: a `MOVE` is not a reading method, so nothing guards it at that seam, and for a `COPY` that seam asks about the **source** while the `412` is about the destination. Measured on 08.12.2026: an anonymous `MOVE` with `Overwrite: F` onto something present answered `412`. `AclEnforcementTest` stood in this row until then and is dropped from it: it guards `COPY` and `MOVE` at the seams, and says nothing about this header | `CopyTest`, `MoveTest`, `AuthorisationBeforeWhatIsInTheWayTest` |
| 10.7 | `Timeout` is `Second-<n>` or `Infinite`, a client MUST NOT send it with anything but `LOCK`, and the server is free to ignore what it asks | ✔ | `Dav\Locks\LockRequest::secondsAsked()` reads the two forms; a server has a maximum and cuts an ask down to it, so a lock always ends — a timeout of no time at all is refused rather than taken as none | `LockRequestTest`, `LocksTest` |
| 11 | Status code extensions to HTTP/1.1 | ◻ | — | — |
| 11.1 | `207 Multi-Status` carries a status per resource | ✔ | `Http\Response` knows the code and `Xml\MultiStatus` writes the body; five methods answer one | `ResponseTest`, `MultiStatusTest` |
| 11.2 | `422 Unprocessable Entity` is for a body whose media type and syntax are right and whose instructions cannot be carried out — where `415` and `400` are both inappropriate | ⚠ | `Http\Response` knows the code and nothing ever answers it. A well-formed body whose instructions make no sense — a `DAV:propertyupdate` that sets nothing, a `DAV:propfind` naming no form — is answered `400`, which this section says is the wrong code for it | — |
| 11.3 | `423 Locked` means the source or destination is locked, and SHOULD carry a precondition such as `DAV:lock-token-submitted` or `DAV:no-conflicting-lock` | ✔ | `Exception\Locked` takes the condition with it, and `Plugin\Locks` gives the first for a write to a held path and the second for a lock that would conflict | `LockEnforcementTest`, `LocksTest` |
| 11.4 | `424 Failed Dependency` means the action depended on another that failed | ✔ | `Dav\Method\PropPatch` gives it to every name left once one has failed, which is what tells a client that the rest was not even tried | `PropPatchTest` |
| 11.5 | `507 Insufficient Storage` means the representation could not be stored, and is temporary | ✔ | `Exception\InsufficientStorage`, used where a limit is a store's rather than a request's | `DavExceptionTest`, `LimitsTest` |
| 12 | Use of HTTP status codes | ◻ | — | — |
| 12.1 | `412 Precondition Failed` MUST be returned where a conditional header fails, and MUST NOT be used where the client sent none | ✔ | `Dav\Precondition\RequestConditions` answers `412` only for a header the request carried; a request without one is passed through untouched, which is the half that is easy to lose | `RequestConditionsTest`, `LockEnforcementTest` |
| 12.2 | `414 Request-URI Too Long` is for the Request-URI only | ◻ | The front end's: a path that long never reaches this library, and nothing here answers the code | — |
| 13 | A Multi-Status body is a `DAV:multistatus` of `text/xml` or `application/xml` holding zero or more `DAV:response`, each with an `DAV:href`; `1xx` SHOULD NOT appear, and either a `DAV:status` for the resource as a whole or a `DAV:propstat` per status | ✔ | `Xml\MultiStatus` builds both shapes — a bare status for a resource that failed whole, a `propstat` per status for `PROPFIND` and `PROPPATCH` — and every response carries its href | `MultiStatusTest`, `PropFindTest`, `DeleteTest` |
| 13.1 | `Location` with a Multi-Status is intentionally undefined | ◻ | Nothing to do, and nothing sends one | — |
| 13.2 | A server MUST use `DAV:location` with a redirect inside a Multi-Status | ⚠ | The case never arises here — no node in this library redirects, so no `3xx` ever reaches a Multi-Status — and `DAV:location` is accordingly not implemented. A deployment whose backend wants to redirect a member would need it | — |
| 13.3 | Other status codes in a Multi-Status are undefined by this memo | ◻ | — | — |
| 14 | XML element definitions | ◻ | — | — |
| 14.1 | `DAV:activelock` describes one lock: scope, type, depth, owner, timeout, token and root | ✔ | `Dav\Locks\LockDiscovery` builds it from a `Dav\Locks\LockInfo`, all seven children in the order this section gives | `LockDiscoveryTest` |
| 14.2 | `DAV:allprop` asks for the memo's properties plus the dead ones | ✔ | `Dav\Method\PropFind` reads it, and an empty body means it | `PropFindTest` |
| 14.3 | `DAV:collection` identifies a collection in `DAV:resourcetype` | ✔ | `Dav\Property\LiveProperties` answers it for a `Dav\ICollection`, and `MKCOL` asks for it in an extended body | `LivePropertiesTest`, `MkColTest` |
| 14.4 | `DAV:depth` carries `0`, `1` or `infinity` | ✔ | Written by `Dav\Locks\LockDiscovery` and read by `Dav\Locks\LockRequest`, which takes `0` and `infinity` alone | `LockDiscoveryTest`, `LockRequestTest` |
| 14.5 | `DAV:error` carries the precondition or postcondition element of a refusal | ✔ | `Xml\Error` builds it in the one place, from a condition that may be a bare name or a whole element — RFC 3744's `DAV:need-privileges` carries its own detail | `ErrorTest`, `AclNeedPrivilegesTest` |
| 14.6 | `DAV:exclusive` is the exclusive lock scope | ✔ | `Dav\Locks\LockScope` is the pair, read from a `DAV:lockinfo` and written back into a discovery | `LockRequestTest`, `LockDiscoveryTest` |
| 14.7 | `DAV:href` holds a URI or a relative reference | ✔ | Written wherever a resource is named — `Xml\MultiStatus`, the ACL reports, the principal properties — always from `Dav\Server::href()` so one encoder answers for all of them | `MultiStatusTest`, `ServerTest` |
| 14.8 | `DAV:include` names live properties to add to an `allprop` answer | ✔ | `Dav\Method\PropFind` reads it and adds the names to the form | `PropFindTest` |
| 14.9 | `DAV:location` gives the new URI of a redirected resource inside a Multi-Status | ⚠ | Not implemented, because nothing in this library redirects: no node answers `3xx`, so no redirect ever reaches a Multi-Status and the element has nothing to carry. See §13.2 | — |
| 14.10 | `DAV:lockentry` names a scope and type pair a server takes | ✔ | `Plugin\Locks::supported()` writes one per pair it accepts, which is what `DAV:supportedlock` is made of | `LocksTest` |
| 14.11 | `DAV:lockinfo` is a `LOCK` request's body: scope, type and owner | ✔ | `Dav\Locks\LockRequest::read()` is that body, and a body that is no `DAV:lockinfo` is refused rather than guessed at | `LockRequestTest` |
| 14.12 | `DAV:lockroot` names the resource the lock was taken on | ✔ | Carried in `Dav\Locks\LockInfo` and written into every discovery, which is how a client told `423` learns which path to send a token for | `LockDiscoveryTest`, `LockEnforcementTest` |
| 14.13 | `DAV:lockscope` says whether the lock is exclusive or shared | ✔ | `Dav\Locks\LockScope`, read and written in both directions | `LockRequestTest`, `LockDiscoveryTest` |
| 14.14 | `DAV:locktoken` holds the lock's token as an `DAV:href` | ✔ | Written by `Dav\Locks\LockDiscovery` from the token `Dav\Locks\LockToken` made | `LockDiscoveryTest`, `LockTokenTest` |
| 14.15 | `DAV:locktype` says what kind of lock it is; this memo defines `DAV:write` | ✔ | The one type this library takes, refused by name where a body asks for another | `LockRequestTest` |
| 14.16 | `DAV:multistatus` is the root of a Multi-Status, holding responses and an optional description | ✔ | `Xml\MultiStatus` | `MultiStatusTest` |
| 14.17 | `DAV:owner` is the client's own information about who holds the lock, and the server passes it through | ✔ | Kept as the element it arrived as and handed back in the discovery, because what is in it is the client's to decide | `LockRequestTest`, `LocksTest` |
| 14.18 | `DAV:prop` holds property names or name/value pairs | ✔ | Read by `PROPFIND` and `PROPPATCH`, written by `Xml\MultiStatus` inside a `propstat` and by the ACL and CalDAV reports | `PropFindTest`, `PropPatchTest`, `MultiStatusTest` |
| 14.19 | `DAV:propertyupdate` is a `PROPPATCH` body of `set` and `remove` instructions | ✔ | `Dav\Method\PropPatch` reads it in document order; a body that is no `DAV:propertyupdate`, or that asks for nothing, is refused | `PropPatchTest` |
| 14.20 | `DAV:propfind` is a `PROPFIND` body: `propname`, `allprop` with optional `include`, or `prop` | ✔ | `Dav\Method\PropFind::whatWasAskedFor()` | `PropFindTest` |
| 14.21 | `DAV:propname` asks for the names alone | ✔ | `Dav\PropFindForm` carries which of the three was asked for, so every answerer knows whether a value is wanted | `PropFindTest`, `PropFindResultTest` |
| 14.22 | `DAV:propstat` groups properties by the status they got | ✔ | `Xml\MultiStatus` writes one per status, which is what keeps a `404` for one name out of the `200` for the rest | `MultiStatusTest` |
| 14.23 | `DAV:remove` names properties to delete | ✔ | Read by `Dav\Method\PropPatch`; removing a name nobody keeps is not an error | `PropPatchTest`, `DeadPropertiesTest` |
| 14.24 | `DAV:response` is one resource's part of a Multi-Status: an href and either a status or propstats | ✔ | `Xml\MultiStatus` builds both forms | `MultiStatusTest` |
| 14.25 | `DAV:responsedescription` is human-readable detail | ✔ | Taken where a refusal has something to say that a condition code cannot carry | `MultiStatusTest` |
| 14.26 | `DAV:set` names properties and values to write | ✔ | Read by `Dav\Method\PropPatch` and by the extended `MKCOL` of RFC 5689 | `PropPatchTest`, `MkColTest` |
| 14.27 | `DAV:shared` is the shared lock scope | ✔ | `Dav\Locks\LockScope`, and two shared locks never conflict | `LockRequestTest`, `LocksTest` |
| 14.28 | `DAV:status` holds an HTTP status line | ✔ | `Xml\MultiStatus` writes it from the code and `Http\Response`'s reason phrases, so one table answers for both | `MultiStatusTest`, `ResponseTest` |
| 14.29 | `DAV:timeout` holds `Second-<n>` or `Infinite` | ✔ | Written into a discovery from when the lock ends; the request form is read by `Dav\Locks\LockRequest` | `LockDiscoveryTest`, `LockRequestTest` |
| 14.30 | `DAV:write` is the write lock type and the write privilege | ✔ | The one lock type this library takes, and RFC 3744's privilege of the same name in `Acl\Privilege` | `LockRequestTest`, `PrivilegeTest` |
| 15 | DAV properties, and that a protected property is one a `PROPPATCH` cannot change | ⚠ | **Protectedness is a deployment's setting here rather than the server's knowledge.** `Dav\Property\LiveProperties` listens on `PropertiesRequested` alone, so nothing refuses a `PROPPATCH` of a name it computes; `Plugin\DeadProperties::keep()` claims every open name unless the deployment lists it in `$protectedFromChange`, which is empty by default. So a client may set `DAV:getetag` and be answered `200`. One cause, and §15.4, §15.6, §15.7, §15.8 and §15.9 each name it again | `PropPatchTest`, `DeadPropertiesTest` |
| 15.1 | `DAV:creationdate` SHOULD be defined on all compliant resources, and MAY be protected | ⚠ | Not answered by anything shipped: `Dav\Property\LiveProperties` leaves it out on purpose, because a node cannot work it out and only a store knows it, and no shipped backend answers it through `Dav\IProperties`. A `PROPFIND` for it is `404` | `LivePropertiesTest` |
| 15.2 | `DAV:displayname` SHOULD be defined on all compliant resources, and SHOULD NOT be protected | ⚠ | Not answered either, and for the same reason. With `Plugin\DeadProperties` registered a client may set it and read it back, which is the half this section cares most about; a resource nobody has named has no display name | `LivePropertiesTest`, `DeadPropertiesTest` |
| 15.3 | `DAV:getcontentlanguage` MUST be defined on any resource that returns `Content-Language` on a `GET` | ◻ | Nothing here sends `Content-Language`, so the condition this MUST hangs on never arises | — |
| 15.4 | `DAV:getcontentlength` MUST be defined on any resource that returns `Content-Length`, and is computed, therefore protected | ✔ | `Dav\Property\LiveProperties` answers it from the file's own length, asked afresh each time; what is not protected is the §15 cause above | `LivePropertiesTest` |
| 15.5 | `DAV:getcontenttype` MUST be defined on any resource that returns `Content-Type` | ✔ | Answered from the node, which is where the backend decides it — the file backend reads it from the name | `LivePropertiesTest`, `FileTest` |
| 15.6 | `DAV:getetag` MUST be defined on any resource that returns `ETag`, and MUST be protected | ⚠ | Answered from the node. **Not protected**, by the §15 cause above: a `PROPPATCH` of it succeeds where the memo requires a refusal | `LivePropertiesTest` |
| 15.7 | `DAV:getlastmodified` MUST be defined on any resource that returns `Last-Modified`, SHOULD be protected, and a change to a property alone SHOULD NOT move it | ⚠ | Answered from the node's own time of change, so writing a property does not move it — dead properties live beside the file rather than in it. **Not protected**, by the §15 cause above | `LivePropertiesTest`, `DeadPropertiesTest` |
| 15.8 | `DAV:lockdiscovery` describes the active locks and MUST be protected | ⚠ | `Plugin\Locks::describe()` answers it from what is held at the path, so nothing a client writes can be what it says. **But a `PROPPATCH` of the name is not refused**, by the §15 cause above, and a stored value could then shadow the real one depending on which listener was registered first | `LocksTest`, `LockDiscoveryTest` |
| 15.8.1 | Example — retrieving `DAV:lockdiscovery` | ◻ | — | — |
| 15.9 | `DAV:resourcetype` MUST be defined on all compliant resources and SHOULD be protected | ⚠ | `Dav\Property\LiveProperties` answers it for every node — `DAV:collection` for a collection, empty for a file — and a node that keeps its own type through `Dav\IResourceType` adds to it. **Not protected**, by the §15 cause above | `LivePropertiesTest` |
| 15.10 | `DAV:supportedlock` names the lock capabilities and is protected | ✔ | `Plugin\Locks::describe()` answers it from the scope and type pairs this plugin takes, which is one list rather than a second thing to keep in step | `LocksTest` |
| 15.10.1 | Example — retrieving `DAV:supportedlock` | ◻ | — | — |
| 16 | Precondition and postcondition elements: a condition MUST appear inside a `DAV:error`, in the `propstat` or `response` for a Multi-Status and at the top level otherwise, and a server SHOULD use the error body whenever one of this memo's conditions is violated | ⚠ | `Xml\Error` puts a condition in the right place in both shapes, and five of this section's seven are given where they belong: `DAV:lock-token-submitted`, `DAV:no-conflicting-lock`, `DAV:lock-token-matches-request-uri`, `DAV:propfind-finite-depth`, `DAV:cannot-modify-protected-property`. **`DAV:no-external-entities` is not**: `Xml\Reader` refuses every document type declaration, which is exactly the condition this element is for, and answers a bare `400`. `DAV:preserved-live-properties` never arises, since no live property here is stored to be lost in a copy | `ErrorTest`, `LocksTest`, `PropFindLimitTest`, `DeadPropertiesTest` |
| 17 | XML extensibility: a recipient MUST process received XML as extensible, unexpected elements in a property value SHOULD be ignored except where the server records them all, processing instructions SHOULD be ignored, and a recipient MUST NOT reject a message for an unknown element | ✔ | `Xml\Element` keeps whatever arrived and every reader asks for the children it knows by name, so an element nobody expected is passed over rather than refused; a dead property is the case where everything is recorded instead, which is §4.3. A document type declaration is the one thing refused, and that is R-XML-04's security rule rather than extensibility | `ReaderTest`, `PropFindTest`, `PropertyStorageTest` |
| 18 | DAV compliance classes, announced in the `DAV` header | ✔ | `Dav\Method\Options` emits `OptionsRequested` and answers the classes that were named, so what is advertised is what is registered | `OptionsTest` |
| 18.1 | A class 1 resource MUST meet every MUST of this memo and MUST return at least `1` | ✔ | `Dav\Method\Options` answers `1` always. The MUSTs this matrix marks ⚠ — §6.4, §8.1 (a `409` for a missing ancestor, where a `LOCK` binds a lock-null resource), §8.4, §9.6, §15's protectedness — are what class 1 still owes | `OptionsTest`, `PlainWebDavServerTest` |
| 18.2 | A class 2 resource MUST meet class 1, MUST support `LOCK`, `UNLOCK`, `DAV:supportedlock`, `DAV:lockdiscovery`, the `Timeout` and `Lock-Token` headers, and MUST return at least `1` and `2` | ✔ | `Plugin\Locks` adds `2` beside the `1` the method answers, and registering it is what brings all six of those with it — so the header cannot claim class 2 without them | `LocksTest`, `OptionsTest` |
| 18.3 | A resource can advertise class `3` to say it keeps this memo's revisions to RFC 2518 | ⚠ | Not advertised. §18.3 leaves the advertisement optional, so nothing is violated, and what is implemented is this memo rather than RFC 2518 — but a client reading the header cannot tell | `OptionsTest` |
| 19 | Internationalization: an application MUST support XML's character set tagging, character set encoding and language tagging | ✔ | `Xml\Writer` opens every document as UTF-8 and `Xml\Reader` honours the declaration it is given; an `xml:lang` is an attribute like any other in `Xml\Element`, so it survives being stored and handed back | `WriterTest`, `ReaderTest`, `PropertyStorageTest` |
| 20 | Security considerations | ◻ | — | — |
| 20.1 | Authentication of clients | ✔ | `Plugin\Auth\Basic` is the shipped scheme and `Plugin\Acl` is what asks who the principal is; neither is built in, because a deployment behind its own front end has its own answer | `BasicTest`, `AclTest` |
| 20.2 | Denial of service, and that a server MAY answer a request it will not finish with a `4xx` | ✔ | Three caps rather than trust: `Xml\Reader` holds a body to a size, a depth and a number of elements and answers `400` past any of them; `PROPFIND` answers infinite depth only where a deployment switched it on; `Http\Body` caps what it will read at all | `ReaderTest`, `PropFindLimitTest`, `BodyTest` |
| 20.3 | Security through obscurity | ◻ | — | — |
| 20.4 | Privacy issues connected to locks: owner information MAY be omitted from a discovery | ✔ | The owner is kept as the client wrote it and handed back, which is what §14.17 asks; a deployment that wants it withheld withholds it in its own backend, since this library invents nothing to put there | `LockDiscoveryTest` |
| 20.5 | Privacy issues connected to properties | ◻ | — | — |
| 20.6 | Implications of XML entities: a server that does not support external entities SHOULD answer `400` | ✔ | Every document type declaration is refused, entities and all, rather than told apart — which is R-XML-04, and the reason is that telling a harmless declaration from a dangerous one is the judgement a parser should not have to make | `ReaderTest` |
| 20.7 | Risks connected with lock tokens: a token MUST be hard to guess | ✔ | `Dav\Locks\LockToken::fresh()` draws from `random_bytes()` and `random_int()`, the two sources PHP guarantees are fit for it, rather than from a counter or a clock | `LockTokenTest` |
| 20.8 | Hosting malicious content | ◻ | — | — |
| 21 | IANA considerations | ◻ | — | — |
| 21.1 | New URI scheme: `opaquelocktoken` | ◻ | A registration | — |
| 21.2 | XML namespaces: `DAV:` | ◻ | A registration | — |
| 21.3 | Message header fields | ◻ | A registration | — |
| 21.3.1 | `DAV` | ◻ | A registration; the header itself is §10.1 | — |
| 21.3.2 | `Depth` | ◻ | A registration; the header itself is §10.2 | — |
| 21.3.3 | `Destination` | ◻ | A registration; the header itself is §10.3 | — |
| 21.3.4 | `If` | ◻ | A registration; the header itself is §10.4 | — |
| 21.3.5 | `Lock-Token` | ◻ | A registration; the header itself is §10.5 | — |
| 21.3.6 | `Overwrite` | ◻ | A registration; the header itself is §10.6 | — |
| 21.3.7 | `Timeout` | ◻ | A registration; the header itself is §10.7 | — |
| 21.4 | HTTP status codes | ◻ | A registration; the codes themselves are §11 | — |
| 22 | Acknowledgements | ◻ | — | — |
| 23 | Contributors to this specification | ◻ | — | — |
| 24 | Authors of RFC 2518 | ◻ | — | — |
| 25 | References | ◻ | — | — |
| 25.1 | Normative references | ◻ | — | — |
| 25.2 | Informative references | ◻ | — | — |
| A | Notes on processing XML elements | ◻ | — | — |
| A.1 | `<A></A>` and `<A/>` are semantically identical | ✔ | `Xml\Reader` builds the same `Xml\Element` for both, so no reader in the library can tell them apart or come to depend on the difference | `ReaderTest`, `ElementTest` |
| A.2 | Flexibility about whitespace and ordering, and strictness about meaning | ✔ | A body whose root element this server does not answer is refused by name rather than guessed at — `415` for an extended `MKCOL` or a `POST` nobody answers — while an unexpected child inside one that is understood is passed over | `MkColTest`, `PostTest`, `ReaderTest` |
| A.3 | Example — XML syntax error | ◻ | — | — |
| A.4 | Example — unexpected XML element | ◻ | — | — |
| B | Notes on HTTP client compatibility | ◻ | — | — |
| C | The `opaquelocktoken` scheme: a reused UUID MUST carry an extension that keeps two tokens apart | ✔ | No UUID is reused — each token is a fresh version 4 one — so there is nothing to extend | `LockTokenTest` |
| D | Lock-null resources, the model this memo replaced | ◻ | Deliberately not implemented: §7.3's answer is taken instead, so a `LOCK` on an unmapped URL creates an ordinary empty resource | — |
| D.1 | Guidance for clients using `LOCK` to create resources | ◻ | — | — |
| E | Guidance for clients desiring to authenticate | ◻ | — | — |
| F | Summary of changes from RFC 2518 | ◻ | — | — |
| F.1 | Changes for both client and server implementations | ◻ | — | — |
| F.2 | Changes for server implementations | ◻ | — | — |
| F.3 | Other changes | ◻ | — | — |

## RFC 6638 — CalDAV Scheduling

| § | What it asks | State | Where | Case |
|---|---|---|---|---|
| 1 | Introduction | ◻ | — | — |
| 1.1 | Terminology | ◻ | — | — |
| 1.2 | Notational conventions | ◻ | — | — |
| 1.3 | XML namespaces, and the `urn:ietf:params:xml:ns:caldav` prefix | ✔ | `Xml\Writer` | `WriterTest` |
| 2 | A server announces `calendar-auto-schedule` in `DAV` | ✔ | `Plugin\Scheduling` | `SchedulingTest` |
| 2.1 | Scheduling Outbox collection: resource type, what it may hold, not under a calendar | ✔ | `CalDav\Schedule\Outbox` | `OutboxTest` |
| 2.1.1 | `CALDAV:schedule-outbox-URL` on a principal | ✔ | `Plugin\Scheduling::describe()` | `SchedulingTest` |
| 2.2 | Scheduling Inbox collection: resource type, only calendar object resources, no collections, not under a calendar — and the eight `calendar-access` properties that "MAY also be defined" on one | ✔ | `CalDav\Schedule\Inbox`; `Plugin\Scheduling::publishTheLimits()` answers five of the eight, §11.1's three on the Inbox and the two date limits on the Outbox, the other three being a MAY and the deployment's to store | `InboxTest`, `SchedulingLimitsTest` |
| 2.2.1 | `CALDAV:schedule-inbox-URL` on a principal | ✔ | `Plugin\Scheduling::describe()` | `SchedulingTest` |
| 2.3 | `calendar-query` and `calendar-multiget` on an Inbox; a `VEVENT` with no `DTSTART` MUST always match a time-range test; `free-busy-query` is not supported there | ✔ | The rule is in `CalDav\Filter\CompFilter`, handed down by `CalendarQuery` from the collection the report targets; `FreeBusyQuery` refuses an Inbox with RFC 3253 §3.1.5's `DAV:supported-report`. Neither report was ever kept from an Inbox — neither asks for a calendar collection | `CalendarQueryInboxTest` |
| 2.4 | New principal properties, "likely to be protected" | ✔ | read through `Dav\Property\Answers`, so a store answers them | `SchedulingTest` |
| 2.4.1 | `CALDAV:calendar-user-address-set` | ✔ | read, not answered: §2.4 has a server "MAY allow them to be written", so the value is the deployment's | `SchedulingTest` |
| 2.4.2 | `CALDAV:calendar-user-type` | ◻ | Deliberately not answered: a MAY whose value "is the same as the iCalendar CUTYPE", so answering it would make it unwritable — said out loud in `Plugin\Scheduling` | — |
| 3 | A write to a calendar collection is examined, and a scheduling message follows | ✔ | `Plugin\Scheduling::deliverOnWrite()` | `SchedulingDeliveryTest` |
| 3.1 | Which of the two kinds a resource is, by the owner's addresses | ✔ | `CalDav\Schedule\SchedulingObject` | `SchedulingObjectTest` |
| 3.2 | Handling scheduling object resources | ✔ | `Plugin\Scheduling::deliverOnWrite()` | `SchedulingDeliveryTest` |
| 3.2.1 | The organizer's side, and the MUST NOT about their own `ATTENDEE` | ✔ | `Plugin\Scheduling::tellTheAttendeesOf()` | `SchedulingDeliveryTest` |
| 3.2.1.1 | Create: a `REQUEST` to every attendee | ✔ | `CalDav\Schedule\SchedulingMessage::requesting()` | `SchedulingDeliveryTest` |
| 3.2.1.2 | Modify: the table of what each calendar user is told | ✔ | `CalDav\Schedule\Modification` | `ModificationTest`, `SchedulingModifyTest` |
| 3.2.1.3 | Remove: a `CANCEL` to everybody on the list | ✔ | `Plugin\Scheduling::theCancellationsOf()` | `SchedulingCancelTest` |
| 3.2.2 | The attendee's side | ✔ | `Plugin\Scheduling::tellTheOrganizerOf()` | `SchedulingReplyTest` |
| 3.2.2.1 | The eleven changes a server MUST **allow** an attendee to make | ✔ | Nothing on the attendee's side is refused, which is what the MUST asks for; eleven cases, one per item | `SchedulingAttendeeChangesTest` |
| 3.2.2.2 | Create: a `REPLY` for every instance answered | ✔ | `CalDav\Schedule\Answer` | `AnswerTest`, `SchedulingReplyTest` |
| 3.2.2.3 | Modify: a `REPLY` where the answer changed | ✔ | `CalDav\Schedule\Answer` | `SchedulingReplyTest` |
| 3.2.2.4 | Remove: the attendee's copy goes | ⚠ | Open, with §8.1: it turns on the `Schedule-Reply` request header, which is not read | — |
| 3.2.3 | Which HTTP methods the operations hang on | ✔ | `Plugin\Scheduling::register()` | `SchedulingTest` |
| 3.2.3.1 | `PUT` | ✔ | `BeforeCreateFile`, `BeforeWriteContent` | `SchedulingDeliveryTest` |
| 3.2.3.2 | `DELETE` | ✔ | `BeforeUnbind`, `AfterUnbind` | `SchedulingCancelTest` |
| 3.2.3.3 | `COPY` | ⚠ | Open: a copy of a scheduling object resource sends nothing | — |
| 3.2.3.4 | `MOVE` | ⚠ | Open: a move of a scheduling object resource sends nothing | — |
| 3.2.4 | The four preconditions of this section | ✔ | `Plugin\CalDav`, `Plugin\Scheduling` | `SchedulingModifyTest` |
| 3.2.4.1 | `CALDAV:unique-scheduling-object-resource` | ✔ | `Plugin\CalDav` (RFC 4791 §4.1's one `UID` per collection) | `CalDavTest` |
| 3.2.4.2 | `CALDAV:same-organizer-in-all-components` | ✔ | `CalDav\Schedule\SchedulingObject::in()` reads it; the precondition is `Plugin\Scheduling`'s | `SchedulingObjectTest` |
| 3.2.4.3 | `CALDAV:allowed-organizer-scheduling-object-change` | ✔ | `Plugin\Scheduling::mustLeaveTheirAnswersAlone()` | `SchedulingModifyTest` |
| 3.2.4.4 | `CALDAV:allowed-attendee-scheduling-object-change` | ◻ | A MAY: "Servers MAY impose restrictions on modifications allowed by an 'Attendee', subject to the allowed changes specified in Section 3.2.2.1". This server imposes none, so there is nothing to report it for — the same shape §2.4.2 has | — |
| 3.2.5 | `DTSTAMP` and `SEQUENCE` | ✔ | `CalDav\Schedule\SchedulingMessage` | `SchedulingMessageTest` |
| 3.2.6 | An attendee is told only of the instances that include them | ✔ | `CalDav\Schedule\Restriction` | `RestrictionTest` |
| 3.2.7 | `SCHEDULE-FORCE-SEND` | ✔ | `CalDav\Schedule\ForceSend` | `ForceSendTest` |
| 3.2.8 | A reschedule takes the answers back | ✔ | `CalDav\Schedule\Reschedule` | `RescheduleTest` |
| 3.2.9 | The delivery status values | ✔ | `CalDav\Schedule\DeliveryStatus` | `SchedulingDeliveryTest` |
| 3.2.9.1 | `1.0`, pending | ◻ | Never answered: this server delivers within the request, so nothing is ever pending | — |
| 3.2.9.2 | `1.1`, sent without knowing | ◻ | Never answered: there is no store-and-forward transport yet, so a delivery is known either way | — |
| 3.2.9.3 | `1.2`, delivered | ✔ | `DeliveryStatus::Delivered` | `SchedulingDeliveryTest` |
| 3.2.10 | `CALDAV:schedule-tag`, and avoiding conflicts | ⚠ | Deferred with reasons: it needs a place for per-resource **server** state, and it does not slice into shippable parts — a tag that changed on an inconsequential update would be worse than none | — |
| 3.2.10.1 | `PUT` with `If-Schedule-Tag-Match` | ⚠ | Open, with §3.2.10 | — |
| 3.2.10.2 | `DELETE`, `COPY` or `MOVE` with it | ⚠ | Open, with §3.2.10 | — |
| 4 | Incoming messages are processed before they appear in the Inbox | ✔ | `Plugin\Scheduling::processedForTheRecipient()` | `SchedulingProcessingTest` |
| 4.1 | An organizer's message updates the recipient's copy | ✔ | `Plugin\Scheduling::copyForTheRecipient()` | `SchedulingProcessingTest` |
| 4.2 | An attendee's reply updates the organizer's copy. **Its last SHOULD is open** — telling the other attendees of a reply, which brings RFC 5546 §3.2.2.5 with it | ⚠ | `CalDav\Schedule\Reply` keeps the MUSTs | `ReplyTest`, `SchedulingAnsweredTest` |
| 4.3 | The default calendar collection, and the MUST on a value a client sends | ✔ | `Plugin\Scheduling::defaultCalendarAt()` reads it, `guardTheDefaultCalendarURL()` holds a change to "a valid calendar collection belonging to the owner" | `SchedulingProcessingTest`, `SchedulingDefaultCalendarTest` |
| 4.3.1 | The two preconditions of this section | ✔ | `Plugin\Scheduling::guardTheDefaultCalendar()` and `guardTheDefaultCalendarURL()` | `SchedulingProcessingTest`, `SchedulingDefaultCalendarTest` |
| 4.3.1.1 | `CALDAV:default-calendar-needed` | ✔ | `Plugin\Scheduling::guardTheDefaultCalendar()` | `SchedulingProcessingTest` |
| 4.3.1.2 | `CALDAV:valid-schedule-default-calendar-URL` | ✔ | `Plugin\Scheduling::guardTheDefaultCalendarURL()` — a value is written only where it names one of the owner's calendars, which the calendar home set decides (RFC 4791 §6.2.1) | `SchedulingDefaultCalendarTest` |
| 5 | A `POST` on an Outbox answers busy time | ✔ | `Plugin\Scheduling::busyTime()` | `SchedulingFreeBusyTest` |
| 5.1 | Its status codes | ✔ | `Plugin\Scheduling::busyTime()` | `SchedulingFreeBusyTest`, `SchedulingFreeBusyPrivilegesTest` |
| 5.2 | The reused and the new preconditions | ✔ | `Plugin\Scheduling::busyTime()` | `SchedulingFreeBusyTest` |
| 5.2.1 | `CALDAV:valid-scheduling-message` | ✔ | `CalDav\Schedule\FreeBusyRequest` | `FreeBusyRequestTest` |
| 5.2.2 | `CALDAV:valid-organizer` | ✔ | `Plugin\Scheduling::busyTime()` | `SchedulingFreeBusyTest` |
| 6 | Eight privileges, all non-abstract, on the collections they are defined on | ✔ | `CalDav\Schedule\Privileges` | `PrivilegesTest`, `SchedulingPrivilegesTest` |
| 6.1 | What an Inbox's privileges decide, and whose grant that is | ✔ | `Plugin\Scheduling::deliver()` | `SchedulingDeliveryPrivilegesTest` |
| 6.1.1 | `CALDAV:schedule-deliver` | ✔ | `Privileges::anInboxDefines()` | `SchedulingDeliveryPrivilegesTest` |
| 6.1.2 | `CALDAV:schedule-deliver-invite` | ✔ | `SchedulingMessage::deliveryPrivilege()` | `SchedulingDeliveryPrivilegesTest` |
| 6.1.3 | `CALDAV:schedule-deliver-reply` | ✔ | `SchedulingMessage::deliveryPrivilege()` | `SchedulingDeliveryPrivilegesTest` |
| 6.1.4 | `CALDAV:schedule-query-freebusy` | ✔ | `Plugin\Scheduling::mayBeAskedBy()` | `SchedulingFreeBusyPrivilegesTest` |
| 6.2 | What an Outbox's privileges decide | ✔ | `Plugin\Scheduling::mustBeAllowedToSend()` | `SchedulingSendPrivilegesTest` |
| 6.2.1 | `CALDAV:schedule-send` | ✔ | `Privileges::anOutboxDefines()` | `PrivilegesTest` |
| 6.2.2 | `CALDAV:schedule-send-invite` | ✔ | `Plugin\Scheduling::mustBeAllowedToSend()` | `SchedulingSendPrivilegesTest` |
| 6.2.3 | `CALDAV:schedule-send-reply` | ✔ | `Plugin\Scheduling::tellTheOrganizerOf()` | `SchedulingSendPrivilegesTest` |
| 6.2.4 | `CALDAV:schedule-send-freebusy` | ✔ | `Plugin\Scheduling::mustHold()` | `SchedulingFreeBusyPrivilegesTest` |
| 6.3 | The aggregation of the two branches under `DAV:all` | ✔ | `CalDav\Schedule\Privileges` | `PrivilegesTest` |
| 7 | The three new property parameters | ✔ | `CalDav\Schedule\` | `ScheduleAgentTest`, `ForceSendTest` |
| 7.1 | `SCHEDULE-AGENT` | ✔ | `CalDav\Schedule\ScheduleAgent` | `ScheduleAgentTest` |
| 7.2 | `SCHEDULE-FORCE-SEND` | ✔ | `CalDav\Schedule\ForceSend` | `ForceSendTest` |
| 7.3 | `SCHEDULE-STATUS` | ✔ | `CalDav\Schedule\DeliveryStatus::NAME` | `SchedulingDeliveryTest` |
| 8 | The three new header fields | ⚠ | One of three: `Schedule-Reply`, `Schedule-Tag` and `If-Schedule-Tag-Match` are all open | — |
| 8.1 | `Schedule-Reply` request header | ⚠ | Open, with §3.2.2.4 | — |
| 8.2 | `Schedule-Tag` response header | ⚠ | Open, with §3.2.10 | — |
| 8.3 | `If-Schedule-Tag-Match` request header | ⚠ | Open, with §3.2.10 | — |
| 9 | The three new WebDAV properties | ✔ | two of three; §9.3 is open with §3.2.10 | `SchedulingTest` |
| 9.1 | `CALDAV:schedule-calendar-transp`, including its `SHOULD NOT` for allprop and its MAY to be protected | ✔ | `Plugin\Scheduling::WITHHELD_FROM_ALLPROP`, `Plugin\DeadProperties` | `DeadPropertiesTest`, `SchedulingFreeBusyTest` |
| 9.2 | `CALDAV:schedule-default-calendar-URL` | ✔ | read through `Answers`, so a store answers it | `SchedulingProcessingTest` |
| 9.3 | `CALDAV:schedule-tag` | ⚠ | Open, with §3.2.10 | — |
| 10 | The four XML elements of the `POST` response | ✔ | `CalDav\Schedule\ScheduleResponse` | `ScheduleResponseTest` |
| 10.1 | `CALDAV:schedule-response` | ✔ | `ScheduleResponse::NAME` | `ScheduleResponseTest` |
| 10.2 | `CALDAV:response` | ✔ | `ScheduleResponse::asElement()`; its optional `DAV:error` is deliberately left out — see the §6.1.4 chunk | `ScheduleResponseTest` |
| 10.3 | `CALDAV:recipient` | ✔ | `ScheduleResponse::asElement()` | `ScheduleResponseTest` |
| 10.4 | `CALDAV:request-status` | ✔ | `ScheduleResponse` | `ScheduleResponseTest`, `SchedulingFreeBusyPrivilegesTest` |
| 11 | Security considerations; the TLS and authentication MUSTs are a deployment's | ◻ | A library that neither opens sockets nor authenticates cannot keep them; said out loud rather than claimed | — |
| 11.1 | Preventing denial of service, by the three preconditions and the walk's limit | ✔ | `CalDav\Limits`, `Plugin\Scheduling` | `SchedulingLimitsTest`, `SchedulingFreeBusyTest` |
| 11.2 | Verifying scheduling operations | ✔ | §6.2 refuses a write nobody granted the sending of | `SchedulingSendPrivilegesTest` |
| 11.3 | Verifying busy time information requests | ✔ | §6.2.4 and §6.1.4 | `SchedulingFreeBusyPrivilegesTest` |
| 11.4 | Privacy: busy time says when, not what | ✔ | `CalDav\FreeBusy` reports periods alone | `SchedulingFreeBusyTest` |
| 11.5 | Mitigation of iTIP threats | ◻ | Prose pointing at RFC 5546 §6; what it asks of a server is §6's privileges and §11.1's limits, both above | — |
| 12 | IANA considerations | ◻ | — | — |
| 12.1 | Message header field registrations | ◻ | — | — |
| 12.1.1 | `Schedule-Reply` | ◻ | A registration; the header itself is §8.1 | — |
| 12.1.2 | `Schedule-Tag` | ◻ | A registration; the header itself is §8.2 | — |
| 12.1.3 | `If-Schedule-Tag-Match` | ◻ | A registration; the header itself is §8.3 | — |
| 12.2 | iCalendar property parameter registrations | ◻ | — | — |
| 12.3 | `REQUEST-STATUS` value registrations | ◻ | The values themselves are §3.2.9 and §5 | — |
| 12.4 | Additional iCalendar element registries | ◻ | — | — |
| 12.4.1 | Schedule agent values registry | ◻ | The values themselves are §7.1 | — |
| 12.4.2 | Schedule force send values registry | ◻ | The values themselves are §7.2 | — |
| 13 | Acknowledgements | ◻ | — | — |
| 14 | References | ◻ | — | — |
| 14.1 | Normative references | ◻ | — | — |
| 14.2 | Informative references | ◻ | — | — |
| A | Scheduling privileges summary | ✔ | The two tables are what `Privileges` and the three enforcement sites were read against | `SchedulingSendPrivilegesTest`, `SchedulingDeliveryPrivilegesTest`, `SchedulingFreeBusyPrivilegesTest` |
| A.1 | Inbox privileges, per component and `METHOD` | ✔ | `SchedulingMessage::deliveryPrivilege()`, `Plugin\Scheduling::mayBeAskedBy()` | `SchedulingDeliveryPrivilegesTest`, `SchedulingFreeBusyPrivilegesTest` |
| A.2 | Outbox privileges, per component and `METHOD` | ✔ | `Plugin\Scheduling::mustBeAllowedToSend()`, `mustHold()` | `SchedulingSendPrivilegesTest`, `SchedulingFreeBusyPrivilegesTest` |
| B | Example scheduling operations | ◻ | Not normative, but read: B.5's request and response, and B.6's refusal, are what two chunks were checked against | — |
| B.1 | An organizer inviting several attendees | ◻ | `SchedulingDeliveryTest` follows it | — |
| B.2 | An attendee receiving an invitation | ◻ | `SchedulingProcessingTest` follows it | — |
| B.3 | An attendee replying | ◻ | `SchedulingReplyTest` follows it | — |
| B.4 | An organizer receiving a reply | ◻ | `SchedulingAnsweredTest` follows it | — |
| B.5 | An organizer requesting busy time | ◻ | `SchedulingFreeBusyTest` follows it, down to `3.7;Invalid calendar user` | — |
| B.6 | A user inviting on an organizer's behalf, and refused | ◻ | `SchedulingSendPrivilegesTest` follows it, down to the Outbox href | — |
| B.7 | An attendee declining one instance | ◻ | `SchedulingReplyTest` follows it | — |
| B.8 | An attendee removing one instance | ◻ | Open with §3.2.2.4, which it turns on | — |
