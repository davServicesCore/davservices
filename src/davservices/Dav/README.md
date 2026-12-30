# Dav

The tree a DAV server serves: what a node is, and how a path becomes one.

Everything a backend implements starts here. The interfaces say what the server
may ask of a node; the `Tree` is the only thing that turns a path into one.

## Classes

| Class | Purpose |
|---|---|
| `Server` | Takes a request and answers it: the chain, the method, and what a failure becomes |
| `Event\BeforeMethod` | Raised before the method; a listener that answers takes it over |
| `Event\AfterMethod` | Raised with the answer; a listener may hand back another |
| `Method\Options` | Answers `OPTIONS`: what the server is, and what it will do |
| `Method\Get` | Answers `GET` and `HEAD`: a file, or part of one |
| `Method\Put` | Answers `PUT`: the body becomes the content of a file |
| `Event\BeforeCreateFile`, `BeforeWriteContent` | Where a plugin checks or changes what is about to be written |
| `Event\AfterCreateFile`, `AfterWriteContent` | Where a plugin does its own bookkeeping afterwards |
| `Method\Delete` | Answers `DELETE`: a node goes, a collection with everything below it |
| `Event\BeforeUnbind` | Raised for every node about to go; a listener refuses by throwing |
| `Event\AfterUnbind` | Raised for every node that really went, for a plugin to clear up after |
| `Method\MkCol` | Answers `MKCOL`: a collection, plain or of the kind RFC 5689 asks for |
| `Event\BeforeCreateCollection` | Raised before one is made, carrying the kind; a listener refuses by throwing |
| `Event\CollectionPropertiesChanging` | Raised before one is made, carrying what the body sets; a listener refuses a value with the condition its memo names, which is where RFC 5689 §4's "same result as the MKxxx method" is kept |
| `Event\AfterCreateCollection` | Raised once one has been made |
| `Method\PropFind` | Answers `PROPFIND`: what a client is told about the resources under a path |
| `PropFindResult`, `PropFindForm` | What has been answered for one resource, and how it was asked for |
| `Event\PropertiesRequested` | Where live properties come from; raised before the node is asked |
| `Property\Answers` | What this server says about the properties of one resource: listeners first, node after |
| `VisibleMembers` | The members of a collection that are to appear at all — every walk goes through it |
| `Property\LiveProperties` | The properties the server works out for itself; a listener on that event |
| `Method\PropPatch` | Answers `PROPPATCH`: the properties of one resource, all of them or none |
| `PropPatchResult` | The changes of one request, and the rule that one failure fails them all |
| `Event\PropertiesChanging` | Raised before anything is written; a listener refuses or takes one on |
| `Property\ProtectedProperties` | The names no `PROPPATCH` may change: RFC 4918 §15's list for every resource, and what a memo protects for one kind of resource — asked by the method before any listener |
| `Method\Copy`, `Method\Move` | Answer `COPY` and `MOVE`; what they share is in `Method\Transfer` |
| `Method\Report` | Answers `REPORT`: whatever the body asks for, by name — and says which names it knows |
| `ReportDepth` | A report without a `Depth` was asked for `0` — the opposite of `PROPFIND` |
| `Report\ExpandProperty` | Answers `DAV:expand-property`: hrefs in a value replaced by the responses they name (RFC 3253 §3.8) |
| `Event\BeforeCopy`, `AfterCopy` | Raised around a copy, with both ends of it |
| `Event\BeforeMove`, `AfterMove` | Raised around a move; a move is not a removal and a creation |
| `Event\BeforeBind`, `AfterBind` | Raised wherever a member appears, whatever method put it there |
| `Precondition\RequestConditions` | Holds a request to the `If` header it set itself — core WebDAV, not locking |
| `Precondition\IfEvaluator` | The *and* inside the *or* of RFC 4918 §10.4, and nothing else |
| `Precondition\ResourceState` | What a client could have known about one resource: its tokens and its tag |
| `Event\StateTokensRequested` | Where a plugin says which tokens a resource is in the state of |
| `Event\CurrentPrincipalRequested` | The one question about who is asking, and the one place to answer it |
| `Event\AccessControlChanging` | Raised by the `ACL` method before a list is written; it lives here, not with that method, so that a plugin of this layer can hear it without knowing the layer above — the same reason `Event\PrivilegeNeeded` does |
| `Event\ListingMembers` | Raised with the paths about to be named at once — a listing, or the hrefs a report would expand; a listener may conceal some |
| `Locks\LockInfo` | One write lock: what it reaches, and when it ends |
| `Cards\AddressBookInfo` | One address book collection: its name, display name and description |
| `Cards\CardInfo` | One address object resource **without its body**, which is what a `PROPFIND Depth: 1` is answered from |
| `Collation\Collation` | One way of deciding whether two strings match (RFC 4790) |
| `Collation\Collations` | The three this server has, by the identifier a client sends; `default` is `i;unicode-casemap` |
| `Collation\Octet` | `i;octet`: the octets as they are |
| `Collation\AsciiCasemap` | `i;ascii-casemap`: twenty-six letters folded, nothing else |
| `Collation\UnicodeCasemap` | `i;unicode-casemap`: titlecased, decomposed, then compared as octets (RFC 5051) |
| `Collation\Decompositions` | The Unicode table the last of those needs — **generated** by `bin/build-unicode-decompositions.php` |
| `Locks\LockScope` | Whether anybody else may hold one at the same time |
| `Locks\LockToken` | The name a lock is held by, made of cryptographic random |
| `Event\ExceptionRaised` | Raised when something went wrong, so it can be logged or answered better |
| `Tree` | Walks a path down to its node, and keeps what it found for the length of the request |
| `INode` | Anything addressable by a path: a name, a modification time, and removal |
| `IFile` | A node that holds content — as a stream wherever the backend can manage one |
| `ICollection` | A node that holds other nodes |
| `IExtendedCollection` | One that can create members of another kind (extended `MKCOL`, `MKCALENDAR`) |
| `IProperties` | A node that keeps properties of its own |
| `IMoveTarget` / `ICopyTarget` | A collection that can take a node over itself rather than node by node |
| `IQuota` | A collection that can say how much room there is (RFC 4331) |
| `IMultiGet` | A collection that can fetch several members in one go |
| `IFilter` / `IQueryFilter` | A collection that can do a report's filtering itself |

## Entry point

```php
$server = new Server(new Tree($root));

$server->onMethod('GET', $get);        // every method of WebDAV is a handler
$response = $server->handle($request); // nothing thrown reaches the caller
```

A server with nothing registered is still a working server: it answers `501`
to everything, which is the truth about one that has been given no methods
(R-ARC-02). Methods arrive as handlers, protocol extensions as listeners.

## Where the server is mounted

```php
$server = new Server($tree, baseUri: '/dav/');

$server->path($request);   // '/dav/calendars/alice' -> 'calendars/alice'
```

The tree knows nothing of the mount point: a node's path is its path inside the
tree, wherever the tree hangs. A target outside the mount is a `404` rather than
a `400` — the path is perfectly well formed, there is simply nothing of ours
there, and `400` would tell a prober that the shape of the path was the problem.

The slash matters: a server at `/dav` does not serve `/davos`.

## What a failure becomes

| Thrown | Answered with |
|---|---|
| Anything carrying `IHttpFailure` | Its own status, and a `DAV:error` body naming its precondition where it has one |
| `MalformedPath`, `MalformedHeader`, `MalformedRequest` | `400` — the client sent something that cannot be made sense of |
| Anything else | `500` **with nothing in it** |

The last row is the one that matters. The message of an unexpected failure
names paths, queries and versions; a client that received it would learn about
the inside of a server it has no business knowing. It goes to the listeners
instead, which is where an application logs it — the library itself holds no
opinion about logging.

A listener on `ExceptionRaised` may answer instead, which is how a plugin turns
its own backend's failures into the `502` or `507` they really are. One that
fails while answering is ignored: the client is still owed an answer to the
failure that came first.

## The tree

```php
$tree = new Tree($root);

$tree->node('calendars/alice/work.ics');   // the node, or NotFound
$tree->exists('calendars/alice');          // a question, never a refusal
$tree->forget('calendars/alice');          // after a change; drops what is below it too
```

## Why a node knows no path

A node knows its own name and nothing about where it hangs. The path is the
tree's business — which is what lets the same node appear in more than one
place without knowing it, and a backend hand out a node without first working
out how the server got there.

## Why the cache matters

A `PROPFIND` with `Depth: 1` on a collection of two hundred members asks for
every one of them, and every plugin with something to say about a node asks for
it again while the answer is built. Without the cache the backend sees each of
those, and what should be one query becomes hundreds (R-TREE-05).

What is cached has to be forgotten at the right moment: a node handed out after
it was deleted is worse than one that was never cached. `forget()` drops a path
and everything below it — and only what is below it, since `alice2` is not
inside `alice`.

## Streams, not strings

`IFile::get()` may return a stream and `put()` may be given one (R-TREE-02,
R-TREE-03). A file of any size then costs the same: reading a recording into a
string to hand it over would spend as much memory as the recording is long.
Callers must cope with both, and the server streams whichever it is given.

## Collations are definitions, not settings

A `text-match` means nothing until it is said *how* text is compared, and
RFC 6352 §8.3 makes the collation identifier what says it. Three are here,
because the memos name three: §8.3 makes `i;ascii-casemap` and
`i;unicode-casemap` REQUIRED for CardDAV, and R-CARD-09 adds `i;octet`.

**One collation, one code path.** RFC 4790 §4.2: "Collations must be
deterministic, i.e., given a collation with a specific identifier, and any two
fixed input strings, the result MUST be the same for the same operation." So
`i;unicode-casemap` carries its own Unicode decomposition table rather than
calling `ext-intl` where it happens to be installed — two paths would be two
answers under one name, and a search result that depended on how PHP was
compiled is not one anybody can reproduce. That is also why `ext-intl` is no
longer suggested anywhere: nothing in this library calls it.

**The comparing lives in one place.** Each collation supplies only what it does
to a string first, which is how all three memos describe themselves - "as for
i;octet, except that at first...". RFC 4790 §4.2.3 then defines substring
through *equality*, and `i;unicode-casemap` changes the length of what it
prepares, so searching the input for a prepared needle would answer a different
question. The abstract `Collation\Prepared` is where that cannot go wrong.

## Boundaries

The methods — `GET`, `PROPFIND`, `MOVE` — and the properties they read belong
to the server and its plugins, which sit above this directory. A node answers
questions about itself; it does not know what a method is.
