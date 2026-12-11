# Exception

Every refusal the library reports to a client. The directory belongs to no
layer: the HTTP layer and the backends alike throw from here, and the server
turns what it catches into a response.

## Classes

| Class | Purpose |
|---|---|
| `IHttpFailure` | What the server needs to answer a failure: the status, and the precondition to name in a `DAV:error` body |
| `DavException` | The abstract base; fixes the status of a subclass in a constant and hands it on as the exception code |
| `BadRequest` … `InsufficientStorage` | One class per status the library reports |

## The statuses

| Status | Class | Thrown when |
|---|---|---|
| 400 | `BadRequest` | The request cannot be parsed |
| 401 | `Unauthorized` | Credentials are missing or wrong |
| 403 | `Forbidden` | Understood and refused |
| 404 | `NotFound` | Nothing bound there, or the caller may not know |
| 405 | `MethodNotAllowed` | The method does not apply to this resource |
| 409 | `Conflict` | The parent collection is missing |
| 412 | `PreconditionFailed` | An `If`, `If-Match` or `If-None-Match` did not hold |
| 413 | `PayloadTooLarge` | The body exceeds the configured limit |
| 415 | `UnsupportedMediaType` | The resource cannot hold that media type |
| 416 | `RangeNotSatisfiable` | The `Range` lies outside the resource |
| 422 | `UnprocessableContent` | Every grammar kept, and the instruction may not be carried out |
| 423 | `Locked` | A write lock stands in the way |
| 501 | `NotImplemented` | No plugin provides the method |
| 502 | `BadGateway` | An upstream server did not play along |
| 507 | `InsufficientStorage` | A quota is exhausted, or a report is truncated |

## Entry point

Throw the class that names the status. Pass the precondition of RFC 4918 §16 as
the second argument where one applies:

```php
throw new Forbidden('Depth: infinity is disabled.', '{DAV:}propfind-finite-depth');
```

## `400` or `422`

Both are about the body, and RFC 4918 draws the line in A.3: the heading is
"Example - XML Syntax Error" and the body under it is well-formed XML holding
two elements its own definition allows one of. So **a grammar is syntax** — an
element in the wrong place, a missing `#REQUIRED` attribute, a value spelt
against its own rules — and all of it is a `BadRequest`. §11.2's `422` is what
is left: a request read to the end, every grammar kept, asking for something
that may not be carried out. Where a memo defines a precondition for the fault,
that condition in a `403` or `409` says more than either (§16), and is thrown
instead.

## Adding one

A new status is one file: a class DocBlock saying when it is thrown, and
`protected const STATUS`. Nothing else, by design — a hierarchy that costs a
method per member grows a status nobody dares to add.

## Boundaries

The `Allow` header of a `405`, the `WWW-Authenticate` of a `401` and the
`Content-Range` of a `416` are set by the server and the plugins, which know
the resource. An exception carries the status and its precondition, no more.

The first of the three is the server's, whoever raised the `405`:
`Dav\Server::sayWhatIsAllowed()` fills it with every method a handler is
registered for but the one that arrived, because RFC 9110 §15.5.6 asks it of
"the origin server" and a plugin may refuse a method before any method runs.
