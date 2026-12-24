# Xml

The XML a DAV request is made of, read and written. Requests are read with
`XMLReader` and never with `simplexml` (R-XML-01).

## Classes

| Class | Purpose |
|---|---|
| `Reader` | Reads a request body into elements, and refuses what it must |
| `Element` | One element: its name, its attributes, its children, its text |
| `Writer` | Writes an element tree out, escaped, with every namespace declared at the root |
| `MultiStatus` | Builds the `207` of RFC 4918 §13, whose shape everybody gets wrong |
| `MkColResponse` | Builds the `DAV:mkcol-response` of RFC 5689 §5.2: why a collection was not made |
| `ElementRegistry` | What each element means, by name — the seam plugins extend |

## Entry point

```php
$element = $server->parse($request->body());   // a request document, ceiling applied
$element = (new Reader())->parse($document);   // or one that is already in hand

$element->name();          // '{DAV:}propfind'
$element->children();      // the elements inside it, in order
$element->text();          // the text inside it, as it stands
$element->attribute('name');

$element->child('{DAV:}prop');                           // the first of a name, or null
$element->theOnlyOneOf('{DAV:}allprop', '{DAV:}prop');   // the one a choice was made with
$element->everyOneOf('{DAV:}prop', '{DAV:}include');     // all of these, in the order they came
```

## A choice is one of its alternatives

A production that spells `( propname | (allprop, include?) | prop )` allows one
of the three, and a body naming two is refused rather than answered with
whichever came first. RFC 4918 A.3, headed "Example - XML Syntax Error", is
that very body: "Thus, the above is an error and must be responded to with a
400 (Bad Request)." A.2 says why no server may be kind about it — "There is no
kindness in accepting illegal combinations of XML elements. At best, it will
cause an unwanted result and at worst it can cause real damage."

`theOnlyOneOf()` asks that question once for every grammar in the library. An
element it was not asked about is passed over, which is §17's MUST, and where
the choice stands among them means nothing. An element of another branch of the
same production is nobody's extension, so whoever knows the production refuses
it — `Dav\Method\PropFind` for the `DAV:include` that comes with an `allprop`
and with nothing else.

## A list is every name the production knows

Where a production allows several children rather than one of them,
`everyOneOf()` is the same question asked for a list: it hands back the
children of the names it was given, in the order they arrived, and leaves the
rest where they are. A caller names **every** name its own grammar knows,
including the branches it is about to refuse, because a name left out of the
list is a name struck from the body — and an illegal combination that nobody
sees is one nobody refuses.

So reading a grammar is two steps, which is how RFC 2518 Appendix 3 walks
through a `DAV:propfind` carrying nothing but an extension: strike out what
this production does not name, then judge what is left. "As the server does not
understand the expired-props element … it must ignore it. Thus the server sees
an empty propfind, which by the definition of the propfind element is illegal."
The refusal is for the body that remains, never for the stranger that arrived
with it.

## What an element means

```php
$registry->readWith('{DAV:}href', static fn (Element $element): string => trim($element->text()));

$registry->read($element);            // the value, or the element where nobody said
$registry->write('{DAV:}href', $href); // the element, or a refusal where nobody said
```

The two directions are deliberately not symmetric. **Reading tolerates the
unknown**: an element nobody registered a reader for comes back as it stands,
because a client asking for a property this server never heard of is an
ordinary Tuesday, and a dead property is by definition an element nobody knows
anything about. **Writing does not**: a value nobody registered a writer for is
refused, since something invented in its place would go out on the wire as
though it had been meant.

A later registration takes over from an earlier one — that is what makes the
registry an extension point rather than a table.

## Names carry their namespace

`{DAV:}propfind`, `{urn:ietf:params:xml:ns:caldav}calendar-query`, `{}plain`.
That is the form the whole library uses, because a prefix means nothing
(R-XML-03): `D:propfind`, `d:propfind` and `propfind` under a default namespace
are one element, and a client may pick whichever prefix it likes.

## Writing

```php
$multiStatus = new MultiStatus();
$multiStatus->addProperties('/calendars/alice/', [
    200 => ['{DAV:}displayname' => 'Alice'],
    404 => ['{DAV:}getctag' => null],
]);

$body = (new Writer())->write($multiStatus->toElement());
```

Two rules hold the writer together. **Everything is escaped** — a display name
a user chose, a path with an ampersand, a message from a backend all go out
inside XML that clients parse, and a value that could close its own element
would be a defect in every response at once. And **every namespace is declared
at the root**: declaring one where it is first used is legal, but a `PROPFIND`
answer would repeat its declarations on each of two hundred responses, and more
than one client in the wild reads only what the root declares.

A namespace nobody named a prefix for is given one derived from the namespace
itself. It is the same prefix wherever that namespace turns up, two namespaces
never share one, and it always begins with a letter — the hash behind it begins
with a digit often enough, and a prefix that did would be refused by every
parser. Its exact spelling is deliberately nobody's business.

## What is refused

This is the most exposed class in the library — it is handed whatever an
unauthenticated stranger cared to send.

| Refused | Why |
|---|---|
| Any document type declaration | It is how `file:///etc/passwd` ends up in a response, and how ten nested entities turn one line into three gigabytes (R-XML-04) |
| A document past `maximumBytes` | Before it is parsed at all |
| Nesting past `maximumDepth` | |
| More elements than `maximumElements` | |
| Anything not well formed | With the line number, which is the one thing this library knows that a client developer does not |

Every refusal is a `400` — never a memory error, never a server still chewing
(R-XML-05) — with the one exception RFC 4918 asks for: a declaration that names
something outside the document is a `403` carrying §16's
`DAV:no-external-entities`, because §20.6 says of a server that does not handle
external entities that it "SHOULD respond to requests containing external
entities with the 'no-external-entities' condition code". A declaration that
names nothing to fetch is refused by the stricter rule of this class rather than
by that case, and keeps the `400`.

The limits are constructor arguments; the defaults are generous for DAV, where
the largest legitimate request is a multiget of five thousand hrefs.

## Text is kept as it stands

Whitespace included, between elements as well as inside them. A `text-match` of
CalDAV searches for exactly what the client wrote, so trimming here would
quietly change what a search finds. Callers that want a token — an href, a name
— trim it themselves.

## libxml is left as it was found

Its error handling is shared with everything else in the process. The reader
switches error collection on, puts it back afterwards, and clears both before
and after: an error somebody else left behind must not be read as a fault in
this document, and its own must not be read as a fault in the next.

## Two lines that cannot be reached

`Reader` carries two guards marked `@codeCoverageIgnore` (R-CODE-10): PHP
declares return values for `XMLReader::XML()` and for a document without a root
element that libxml does not produce — an empty document is refused before, and
a document without a root is not well formed. They are caught all the same,
because a fatal error would be a worse answer than a `400`.
