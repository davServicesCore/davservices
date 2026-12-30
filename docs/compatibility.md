# Compatibility

What this library is run against, and by what. R-REL-02 asks for a matrix of
„davServices, PHP-Versionen und die mitgelieferten Referenz-Backends" to be
published; the sections below are those axes, plus two — the application and
the database dialect — that a second wording of the same requirement names.
Publishing all five costs two short sections and spares a reader the question
of which wording they are holding.

`bin/check-compatibility-matrix.php` holds the page to the workflows and to
`composer.json` on every commit, because **a matrix that has drifted is worse
than no matrix at all** — somebody who finds no table knows to go and ask, and
somebody who finds one believes it.

Every "checked by" below names a real job. Where nothing checks something,
this page says so rather than leaving the row out.

## The application

davCore — the application this library is the seam to — is a separate product
with its own versions, and it has not shipped. There is therefore nothing to
tabulate on this axis yet, and a column of version pairs invented ahead of the
first release would be the drift this page exists to prevent.

What can be said is the shape of the dependency: davServices MUST be fully
usable, testable and documented without the other parts (R-PROD-01), so this
axis is not a prerequisite but a pairing, and it gets its first row when
davCore gets its first tag.

## davServices itself

Versioned under Semantic Versioning, with changes to the public interface
called out separately, and carrying its own `CHANGELOG` (R-REL-01). Published
on Packagist as `davservices/davservices` by setting a git tag, which Packagist
picks up over the GitHub webhook (R-REL-04).

There is no 1.0 release yet. Every row below therefore describes what the
current development state is held to, not a promise attached to a released
version — which is the honest reading, and the reason every row below is held
to a workflow by a gate rather than written once and trusted.

## PHP

`composer.json` requires `^8.2`, which allows every 8.x from 8.2 upwards,
including releases that do not exist yet. The versions actually run are:

| PHP | Checked by |
|---|---|
| 8.2 | `ci.yml` on every pull request, `quality.yml` weekly |
| 8.3 | `ci.yml` on every pull request, `quality.yml` weekly |
| 8.4 | `ci.yml` on every pull request, `quality.yml` weekly |
| 8.5 | `quality.yml` weekly — **not** on a pull request |

A change that only `quality.yml` would have caught is therefore a change that
can be merged first and found on a Monday morning. That is a deliberate trade:
the weekly run exists because a fourth version on every pull request costs more
than it finds, and this project holds a whole CI run to under fifteen minutes —
the bound `TestShards::MILLISECONDS_PER_RUN` carries.

R-REL-05 allows `require` to carry nothing but `php` and `ext-*`, so the only
other thing a machine has to bring is extensions, and `require` names ten:
`dom`, `libxml`, `xml`, `xmlreader`, `xmlwriter`, `mbstring`, `json`,
`filter`, `hash` and `ctype`. `pdo_sqlite` comes on top of those, but only
where the Pdo backends are exercised, which is why it is required by the suite
and not by the library.

That list is held to `require` by the gate as well, because an extension added
to the manifest and not to this page is a prerequisite nobody was warned
about — and two were missing from this page when it was first written.

**`intl` is not among them, and one job proves it** (R-ENV-03: „Die Anwendung
MUSS ohne `intl` voll funktionsfähig sein"). That job has to take the
extension away rather than merely leave it off the list, because
`setup-php`'s `extensions:` input *adds* to what the runner image already
carries and the Ubuntu image ships `intl`. The very first CI run caught this:
the job was called "Without intl" and had been running with it all along.
`intl` used to be needed for the collations and is not any more —
`i;unicode-casemap` carries its own Unicode table, because RFC 4790 §4.2 wants
one identifier to mean one result and two code paths would have meant two.

## Database dialect

Only the Pdo reference backends speak SQL at all; everything else in this
library is dialect-free, and the File backends have no database.

| Dialect | Checked by |
|---|---|
| SQLite | the contract suite, on every pull request (`pdo_sqlite`) |
| MySQL | **nothing** — see below |
| PostgreSQL | **nothing** — see below |

The `.sql` files beside the Pdo backends say they are "written to run
unchanged on SQLite, MySQL and PostgreSQL", and the SQL is written for that:
the index lengths are what MySQL's InnoDB will take of utf8mb4, and
`LockBackend` avoids `IN ()` because SQLite accepts it where the other two
call it a syntax error.

**No workflow loads `pdo_mysql` or `pdo_pgsql`**, so that sentence is
reasoning rather than a measurement. It is recorded here as such, instead of
being published as support nobody verified. Two of the three rows above are
the most useful thing on this page: they name the gap instead of implying
there is none.

## The reference backends

Which code speaks those dialects, and under what promise. The reference
backends (`Backend\File\*`, `Backend\Pdo\*`) are what this repository ships to
be read and tested against, and **R-BE-05 says plainly that they are not for
production.** Their conformance is proven by the reusable contract test suite
in `contract/`, which each of them inherits from (R-BE-04) — and which ships,
so your own backend can inherit from it too.

| Backend | Storage | Checked by |
|---|---|---|
| `Backend\File\*` | the filesystem | the contract suite, on every pull request |
| `Backend\Pdo\*` | SQL, by dialect | see the table above |

