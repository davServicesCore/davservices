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

namespace DavServices\Dav;

use Closure;
use DavServices\Dav\Event\AfterMethod;
use DavServices\Dav\Event\BeforeMethod;
use DavServices\Dav\Event\ExceptionRaised;
use DavServices\Dav\Event\OptionsRequested;
use DavServices\Dav\Precondition\RequestConditions;
use DavServices\Event\EventEmitter;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\IPointsElsewhere;
use DavServices\Exception\NotFound;
use DavServices\Exception\NotImplemented;
use DavServices\Exception\PayloadTooLarge;
use DavServices\Http\Body;
use DavServices\Http\MalformedHeader;
use DavServices\Http\MalformedRequest;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\MalformedPath;
use DavServices\Uri\Path;
use DavServices\Xml\Element;
use DavServices\Xml\Error;
use DavServices\Xml\Reader;
use DavServices\Xml\Writer;
use Throwable;

/**
 * Takes a request and answers it.
 *
 * The server does three things and leaves the rest to others: it runs the
 * chain of listeners around a request, it hands the request to the handler
 * registered for its method, and it turns whatever went wrong into an answer.
 *
 * Every method of WebDAV is a handler registered with `onMethod()`, and every
 * protocol extension is a listener on the emitter (R-ARC-02). A server with
 * nothing registered is still a working server: it answers `501` to
 * everything, which is the truth about a server that has been given no
 * methods.
 *
 * What a failure becomes is the part worth reading closely. A refusal that
 * knows its own status says so, and names its precondition in a `DAV:error`
 * body where it has one (RFC 4918 §16). The refusals of the lower layers — a
 * path that cannot be resolved, a header that could forge another — are the
 * client's doing and become `400`. Everything else is ours, and becomes a
 * `500` with nothing in it: the message belongs in a log, and a client that
 * received it would learn about paths, queries and versions it has no business
 * knowing.
 */
final class Server
{
    /**
     * What an upload may weigh unless a deployment says otherwise.
     *
     * Ten mebibytes is the figure this library already calls a resource:
     * `CalDav\Limits` advertises it as `CALDAV:max-resource-size` under
     * RFC 4791 §5.2.5, and a ceiling here that disagreed with it would refuse
     * with one number what the other had promised to take. A deployment that
     * stores films raises it, and `null` lifts it altogether.
     */
    public const DEFAULT_MAXIMUM_UPLOAD_BYTES = 10_485_760;

    /**
     * The method a client discovers everything else with.
     *
     * Read as it arrived, which is how this server dispatches and what
     * RFC 9110 §9.1 asks for: "The method token is case-sensitive because it
     * might be used as a gateway to object-based systems with case-sensitive
     * method names."
     */
    private const DISCOVERY = 'OPTIONS';

    /**
     * The method whose registration is itself a compliance class.
     *
     * {@see Method\MkCol} reads an extended body whenever one arrives, so a
     * server that has the handler supports RFC 5689 and one that has not does
     * not. There is nothing else to ask.
     */
    private const EXTENDED = 'MKCOL';

    /** @var array<string, Closure(Request): Response> */
    private array $handlers = [];

    private readonly EventEmitter $events;

    private readonly Writer $writer;

    private readonly Reader $reader;

    /** Where this server is mounted, in the form the tree uses. */
    private readonly string $base;

    /**
     * What holds a request to the conditions it set itself. Core WebDAV
     * rather than a plugin: a method nobody registers is refused honestly
     * with `501`, but a condition nobody evaluates is one this server would
     * silently pretend to have honoured.
     */
    private readonly RequestConditions $conditions;

    /**
     * @param Tree $tree What this server serves
     * @param EventEmitter|null $events Null builds one of its own, which is
     *                                  all a server without plugins needs
     * @param Writer|null $writer Null builds one with the usual prefixes
     * @param Reader|null $reader Null builds one with the usual caps
     * @param string $baseUri Where the application mounted this server, such
     *                        as `/dav/`. The tree knows nothing of it: a
     *                        node's path is its path inside the tree, wherever
     *                        the tree hangs.
     */
    public function __construct(
        private readonly Tree $tree,
        ?EventEmitter $events = null,
        ?Writer $writer = null,
        ?Reader $reader = null,
        string $baseUri = '/',
        private readonly ?int $maximumUploadBytes = self::DEFAULT_MAXIMUM_UPLOAD_BYTES,
    ) {
        $this->events = $events ?? new EventEmitter();
        $this->writer = $writer ?? new Writer();
        $this->reader = $reader ?? new Reader();
        $this->base = Path::normalise($baseUri);
        $this->conditions = new RequestConditions($this);
    }

    /**
     * The path inside the tree that a request names.
     *
     * @throws NotFound If the target lies outside what this server serves
     * @throws MalformedPath If the target cannot be resolved safely
     */
    public function path(Request $request): string
    {
        return $this->inside($request->path());
    }

    /**
     * The same, for a target that has not been through a request.
     *
     * The `Destination` of a `COPY` or a `MOVE` is a URL in a header rather
     * than the target of the request, and it arrives percent-encoded. It is
     * decoded here — **once**, which is the whole of what keeps a `%2F` from
     * becoming a separator.
     *
     * @param string $target A path as it arrived, still encoded
     *
     * @throws NotFound If the target lies outside what this server serves
     * @throws MalformedPath If it cannot be resolved safely
     */
    public function pathOf(string $target): string
    {
        return $this->inside(Path::normalise($target));
    }

    /**
     * The path a URL in a header names.
     *
     * Two headers carry one: the `Destination` of a `COPY` or `MOVE`, and the
     * resource tag of an `If`. **Both have to become a path by the same
     * rule**, or one of them ends up more trusting than the other — and the
     * trusting one decides whether somebody else's lock counts.
     *
     * Ports are not compared. A server behind a proxy is told one thing in
     * the `Host` header and another in the URL a client built, and refusing
     * that would break every deployment that terminates TLS somewhere else.
     * The host itself is: a URL naming another one is not ours, and neither
     * is one naming any host at all where the request named none, because
     * then there is nothing left to check it against.
     *
     * @throws BadRequest If it cannot be read as a URL
     * @throws NotFound If it names another server, or a path outside this tree
     * @throws MalformedPath If it cannot be resolved safely
     */
    public function pathOfUrl(string $url, Request $request): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            throw new BadRequest(sprintf('"%s" is no URL.', $url));
        }

        $host = $parts['host'] ?? null;
        $ours = $request->headers()->first('Host');

        if ($host !== null && ($ours === null || strtolower($host) !== self::hostIn($ours))) {
            throw new NotFound(sprintf('"%s" is on another server.', $url));
        }

        return $this->pathOf($parts['path'] ?? '/');
    }

    /**
     * The host out of an authority, without the port.
     */
    private static function hostIn(string $authority): string
    {
        $colon = strrpos($authority, ':');

        return strtolower($colon === false ? $authority : substr($authority, 0, $colon));
    }

    /**
     * Strips what the server is mounted at.
     *
     * @throws NotFound If the path lies outside it
     */
    private function inside(string $path): string
    {
        if ($this->base === '') {
            return $path;
        }

        if ($path === $this->base) {
            return '';
        }

        // The slash matters: a server mounted at /dav does not serve /davos,
        // and a prefix comparison without it would hand out somebody else's
        // tree.
        if (!str_starts_with($path, $this->base . '/')) {
            throw new NotFound(sprintf('"%s" is not served here.', $path));
        }

        return substr($path, strlen($this->base) + 1);
    }

    /**
     * The URL a path inside the tree is asked for by — the inverse of
     * `path()`.
     *
     * Every `DAV:href` this library sends is made here. A node knows only its
     * path inside the tree, and a method that guessed at the base would send
     * clients to a place that does not answer.
     *
     * @throws MalformedPath If the path holds a name that may not be addressed
     */
    public function href(string $path): string
    {
        return '/' . Path::encode(Path::join($this->base, $path));
    }

    /**
     * The same, named the way the resource at that path is addressed.
     *
     * **A collection is named with a trailing slash.** RFC 4918 §5.2:
     * "Wherever a server produces a URL referring to a collection, the server
     * SHOULD include the trailing slash." Clients build the addresses of its
     * members by appending to it, and one handed `/calendars` would go looking
     * for `/calendarswork.ics`.
     *
     * The rule lives here rather than in whichever method happens to be
     * writing hrefs, because `PROPFIND` is no longer the only one that lists
     * resources — and two copies of it would be two chances to name a
     * collection wrongly.
     *
     * @throws MalformedPath If the path holds a name that may not be addressed
     */
    public function hrefOf(string $path, INode $node): string
    {
        $href = $this->href($path);

        if (!$node instanceof ICollection || str_ends_with($href, '/')) {
            return $href;
        }

        return $href . '/';
    }

    /**
     * The tree this server serves.
     */
    public function tree(): Tree
    {
        return $this->tree;
    }

    /**
     * The emitter plugins register their listeners on.
     */
    public function events(): EventEmitter
    {
        return $this->events;
    }

    /**
     * The writer this server puts XML out with.
     *
     * A method that builds a multi-status writes it with this one, so that a
     * server told to use other prefixes uses them in every answer rather than
     * in some of them.
     */
    public function writer(): Writer
    {
        return $this->writer;
    }

    /**
     * The reader this server takes request bodies with.
     *
     * The caps of R-XML-05 are a setting of the server rather than of each
     * method: one place to raise or lower them, and no method left behind when
     * they change.
     */
    public function reader(): Reader
    {
        return $this->reader;
    }

    /**
     * What an upload may weigh here, or null where nothing stops one.
     *
     * R-HTTP-12 keeps this apart from the ceiling on an XML body, and the two
     * have nothing to say about each other: a deployment that takes no file
     * over ten mebibytes may still take a report of a megabyte. It is a
     * setting of the server for the reason {@see self::reader()} gives — one
     * place to raise or lower it — and past it the answer is the `413` of
     * RFC 9110 §15.5.14, for content "larger than the server is willing or
     * able to process".
     */
    public function maximumUploadBytes(): ?int
    {
        return $this->maximumUploadBytes;
    }

    /**
     * The text of the document a request carries, taken no further than
     * R-HTTP-12 allows a document to be.
     *
     * **The ceiling belongs to the read**, because the read is where a body is
     * weighed. {@see \DavServices\Http\Body} stops one byte past a ceiling it
     * is given, and a reader that gives it none has already spent the memory
     * and the disk that RFC 4918 §20.2 is about by the time it refuses: "The
     * underlying storage can be attacked by PUTting extremely large files",
     * and that section goes on past the one method — "WebDAV servers need to
     * be aware of the possibility of a denial-of-service attack at all
     * levels." Eight readers go through here: the handlers of six methods, and
     * the two plugins that answer `LOCK` and a busy time request. A figure each
     * of them carried for itself would be eight places to keep right.
     *
     * **Which figure is the reader's**, since R-HTTP-12 gives a document one
     * ceiling and {@see self::reader()} is where it sits. The busy time
     * request of RFC 6638 §5 is read through here as well, although it is no
     * XML: it is a document this server reads in order to answer, not content
     * it is asked to store, and what it stores has the other ceiling
     * {@see self::maximumUploadBytes()}.
     *
     * @throws PayloadTooLarge If the body is longer than a document may be
     */
    public function documentIn(Body $body): string
    {
        return $body->contents($this->reader->maximumBytes());
    }

    /**
     * The root element of the document a request carries.
     *
     * Every method that takes an XML body reads it through here, for the
     * reason {@see self::documentIn()} gives.
     *
     * @throws BadRequest If the document is nested too deeply, is not well
     *                    formed, or carries a document type declaration that
     *                    names nothing outside it
     * @throws Forbidden If it carries one that does
     * @throws PayloadTooLarge If it is longer, or holds more elements, than
     *                         this server's reader takes
     */
    public function parse(Body $body): Element
    {
        return $this->reader->parse($this->documentIn($body));
    }

    /**
     * Registers what answers a method.
     *
     * This is the `method:<VERB>` extension point of R-ARC-04, and it is a
     * lookup rather than an event on purpose: waking every listener in the
     * server for every request, so that each can ask whether the method is the
     * one it cares about, is exactly what the emitter's per-class dispatch was
     * built to avoid.
     *
     * @param string $method The verb, spelled as it arrives
     * @param Closure(Request): Response $handler
     */
    public function onMethod(string $method, Closure $handler): void
    {
        $this->handlers[$method] = $handler;
    }

    /**
     * The methods this server has handlers for, in the order they were
     * registered.
     *
     * What `OPTIONS` answers with, and the one thing that keeps the `Allow`
     * header from becoming a list somebody has to remember to update.
     *
     * @return list<string>
     */
    public function methods(): array
    {
        return array_keys($this->handlers);
    }

    /**
     * What this server says it supports, asked of every plugin.
     *
     * {@see Method\Options} answers a request with it, and
     * {@see self::sayWhatIsSupported()} puts it on the answers that method
     * never gave. It is raised here rather than in either of them because
     * both need the same facts, and both read them off the register this
     * class keeps: the classes `1` and `3` a server is by being this memo's
     * WebDAV server at all (RFC 4918 §18.1 and §18.3), and the
     * `extended-mkcol` of one that has the `MKCOL` handler. Whether this
     * server answers the method is a question the one caller that can be
     * there without it asks for itself.
     *
     * **Class `3` belongs here beside `1` and nowhere else.** §18.3: "A
     * resource can explicitly advertise its support for the revisions to
     * [RFC2518] made in this document. Class 1 MUST be supported as well."
     * The claim is about this memo, so it is made by the part of the library
     * that is this memo — not by a plugin, and least of all by access
     * control, which said it until 24.12.2026 and made switching access
     * control on the thing that claimed RFC 4918. What the pair means is also
     * the section's own: without class `2` it promises "all the requirements
     * in this specification except possibly those that involve locking
     * support", which is exactly what a deployment with no lock plugin
     * supports, and the lock plugin's `2` widens it to the rest by being
     * there.
     *
     * **Everything beyond those three is somebody else's to claim** — the
     * lock plugin names class `2`, access control `access-control`, CalDAV
     * `calendar-access` — and a server without them names none of it
     * (R-HTTP-11).
     */
    public function whatIsSupported(Request $request): OptionsRequested
    {
        $event = new OptionsRequested($request);

        $event->allowMethod(self::DISCOVERY, ...$this->methods());
        $event->addCompliance('1', '3');

        // **RFC 5689 §3.1 wants the token "on any URI that supports use of
        // the extended MKCOL method"**, and what makes that true here is that
        // a handler is registered at all. Without it a client never offers to
        // create an address book or a calendar; with it on a server that
        // answers `501` it would send a body nothing reads.
        if (in_array(self::EXTENDED, $this->methods(), true)) {
            $event->addCompliance('extended-mkcol');
        }

        return $this->events->emit($event);
    }

    /**
     * Answers one request.
     *
     * Nothing thrown below this line reaches the caller: whatever happens, a
     * client gets an answer.
     */
    public function handle(Request $request): Response
    {
        try {
            return $this->answer($request);
        } catch (Throwable $failure) {
            $answer = $this->sayWhatIsOwed($request, $this->answerFailure($request, $failure));

            return $this->afterTheMethod($request, $answer);
        }
    }

    /**
     * Lets the listeners finish an answer that was built from a failure.
     *
     * **{@see AfterMethod} promises to be the seam a plugin "adds a header to
     * everything a server sends" on, and a refusal is something a server
     * sends.** Until this, it was raised on one path of two, so a duty that
     * holds of every answer of a method could not be discharged on it at all
     * — and RFC 4791 §5.3.1 sets one: "The response MUST include a
     * Cache-Control:no-cache header", unqualified, where the sentence before
     * it says "for a successful request".
     *
     * **A listener that fails here is not allowed to take the answer with
     * it.** The reading is {@see answeredByAListener()}'s, and the reason the
     * same: the client is owed the failure that came first, not a `500` about
     * a log that was full. Over an answer the method gave there is no earlier
     * answer to keep, so there the listener's failure is a failure like any
     * other and {@see answer()} lets it out — and the `500` it becomes comes
     * back through here, where the listeners are asked about it as about any
     * other answer.
     */
    private function afterTheMethod(Request $request, Response $response): Response
    {
        try {
            return $this->events->emit(new AfterMethod($request, $response))->response();
        } catch (Throwable) {
            return $response;
        }
    }

    /**
     * The header fields an answer owes whoever asked, whichever way it came
     * about.
     *
     * Both of them are duties a memo lays on **every** answer to a method and
     * not on the ones the method itself gave, so both are discharged here,
     * where the answer a handler built and the answer a refusal above it
     * became pass alike.
     */
    private function sayWhatIsOwed(Request $request, Response $response): Response
    {
        return $this->sayWhatIsSupported($request, $this->sayWhatIsAllowed($request, $response));
    }

    /**
     * Says what the server supports, where an `OPTIONS` answer does not.
     *
     * **RFC 4918 §10.1: "All DAV-compliant resources MUST return the DAV
     * header with compliance-class "1" on all OPTIONS responses."** On *all*
     * of them — and §18.2 says the same of class 2 in the same words ("on all
     * responses to the OPTIONS method"), RFC 3744 §7.2 of `access-control`
     * ("from an OPTIONS request on any resource implemented by that server"),
     * RFC 5689 §3.1 of `extended-mkcol`. Not one of the four is qualified by
     * the answer having been a success, and since RFC 3744 §3.1 made the read
     * privilege control the method, the refusal above it is an answer to it
     * as surely as the `200` below.
     *
     * It belongs here for the reason {@see self::sayWhatIsAllowed()} gives of
     * itself: the method builds the one answer it gives, and a plugin may
     * refuse or answer a request before any method runs. What a client reads
     * off the field is what the **server** supports, which is why a refusal
     * can carry it whole and tell a stranger nothing about the resource it
     * was refused — while `Allow`, which RFC 9110 §10.2.1 has listing "the
     * set of methods advertised as supported by the target resource", is
     * exactly what §3.1 withholds.
     *
     * **A server that does not answer the method promises nothing.** Class 1
     * is claimed on the strength of a registered handler, so a `501` for a
     * method nobody registered goes out bare rather than carrying a promise
     * about a protocol this server has not been given the means to speak.
     *
     * **An answer that says it already is left alone**, which is every
     * `OPTIONS` the method itself answered: the field is built there from the
     * same event, and asking the plugins twice would raise it twice for one
     * request.
     *
     * **And a plugin that fails while naming what it keeps does not take the
     * answer with it.** The reading is {@see self::afterTheMethod()}'s and
     * the reason {@see self::handle()}'s own promise, that nothing thrown
     * below it reaches the caller: this runs on the path that answers a
     * failure, so a throw of its own would be the one thing that got out.
     * What a client loses by it is a header; what it would lose is the
     * answer.
     */
    private function sayWhatIsSupported(Request $request, Response $response): Response
    {
        if ($request->method() !== self::DISCOVERY
            || $response->headers()->has('DAV')
            || !in_array(self::DISCOVERY, $this->methods(), true)) {
            return $response;
        }

        try {
            $compliance = $this->whatIsSupported($request)->compliance();
        } catch (Throwable) {
            return $response;
        }

        return $response->withHeader('DAV', implode(', ', $compliance));
    }

    /**
     * Names what else the resource accepts, where an answer refused a method.
     *
     * **RFC 9110 §15.5.6: "The origin server MUST generate an Allow header
     * field in a 405 response containing a list of the target resource's
     * currently supported methods."** The duty is the origin server's, and
     * {@see \DavServices\Exception\MethodNotAllowed} has promised all along:
     * "The server adds the `Allow` header, because only it knows what the
     * resource does accept" — while nothing anywhere did. It sits here
     * rather than in the four methods that raise the refusal because a plugin
     * may raise or answer one before any method runs, and because §10.2.1
     * says whose definition the list is: "The actual set of allowed methods
     * is defined by the origin server at the time of each request."
     *
     * **The list is every method this server has a handler for, minus the
     * token that arrived.** That token is the one thing known as a fact at
     * this moment; of the rest the server knows that a handler exists, which
     * is what the field is for — it "lists the set of methods advertised as
     * supported by the target resource" (§10.2.1).
     *
     * A list built from the node was the other reading, and is refused:
     * §9.1 leaves that determination to the resource — "each resource
     * determines for itself whether those semantics are implemented or
     * allowed" — no node in this library can be asked it, and
     * {@see \DavServices\Plugin\Browser} answers a collection `GET` at the
     * seam before the method, so a list that struck `GET` off for a
     * collection would advertise against a server that does support it. The
     * cost of the reading taken is that `HEAD` stays in the `Allow` of a
     * `GET` the same handler refused: a conclusion about a handler's code,
     * which this server draws about none.
     *
     * Leaving the whole list as `OPTIONS` answers it was refused too:
     * §15.5.6 calls the method "known by the origin server but not supported
     * by the target resource", and a message whose status line says `405`
     * while its `Allow` names the method contradicts itself.
     *
     * An empty list is sent as an empty field rather than withheld, because
     * §10.2.1 writes that case into the field's own definition: "An empty
     * Allow field value indicates that the resource allows no methods, which
     * might occur in a 405 response if the resource has been temporarily
     * disabled by configuration."
     *
     * **A `405` that names them already is left alone**, and this runs before
     * the seam after the method rather than after it, so a plugin that knows
     * the resource has the last word. What the server puts there is the floor
     * of the field, not its ceiling.
     */
    private function sayWhatIsAllowed(Request $request, Response $response): Response
    {
        if ($response->status() !== 405 || $response->headers()->has('Allow')) {
            return $response;
        }

        $allowed = array_diff($this->methods(), [$request->method()]);

        return $response->withHeader('Allow', implode(', ', $allowed));
    }

    /**
     * @throws Throwable Whatever a listener or a handler raised
     */
    private function answer(Request $request): Response
    {
        $before = $this->events->emit(new BeforeMethod($request));
        $response = $before->response();

        if ($response === null) {
            // **RFC 4918 §8.5: "The server MUST do authorization checks
            // before checking any HTTP conditional header."** The `If` header
            // of §10.4 is one of those, and every authorisation check in this
            // library hangs on the event above — so the place for the check is
            // here: after the listeners have had the request, before the
            // method acts on it.
            //
            // §8.1 says what is at stake. "Servers MUST return authorization
            // errors in preference to other errors. This avoids leaking
            // information about protected resources (e.g., a client that
            // finds that a hidden resource exists by seeing a 423 Locked
            // response to an anonymous request to the resource)." A `412` for
            // an entity tag that did not match names the resource to a
            // stranger as surely as that `423` does.
            //
            // The order does now depend on which plugins are registered, and
            // that is the price the sentence sets: a check placed ahead of
            // them to be independent of them would be placed ahead of the
            // authorisation as well.
            //
            // **A listener that has answered is left with its answer.** The
            // condition guards a request this server is about to carry out,
            // and where a plugin took the method over there is nothing left
            // for it to guard; overruling that answer with a precondition
            // failure would put §8.1 the wrong way round again for every
            // plugin that refuses by answering rather than by raising. What
            // it costs is that an `If` header on such a request goes
            // unevaluated — {@see \DavServices\Plugin\Browser}, listing a
            // collection it answers itself, is the one shipped example.
            $this->conditions->refuseWhatDoesNotHold($request);

            $response = $this->invoke($request);
        }

        $response = $this->sayWhatIsOwed($request, $response);

        return $this->events->emit(new AfterMethod($request, $response))->response();
    }

    /**
     * @throws NotImplemented If no handler is registered for the method
     * @throws Throwable Whatever the handler raised
     */
    private function invoke(Request $request): Response
    {
        $handler = $this->handlers[$request->method()] ?? null;

        if ($handler === null) {
            throw new NotImplemented(sprintf('This server does not answer %s.', $request->method()));
        }

        return $handler($request);
    }

    private function answerFailure(Request $request, Throwable $failure): Response
    {
        return $this->answeredByAListener($request, $failure) ?? $this->answerFor($failure);
    }

    /**
     * A listener may know better than the server what a failure means — a
     * backend's timeout is a `502`, its quota a `507`. One that fails while
     * answering is not allowed to take the server with it: the client is still
     * owed an answer to the failure that came first.
     */
    private function answeredByAListener(Request $request, Throwable $failure): ?Response
    {
        try {
            return $this->events->emit(new ExceptionRaised($request, $failure))->response();
        } catch (Throwable) {
            return null;
        }
    }

    private function answerFor(Throwable $failure): Response
    {
        if ($failure instanceof IHttpFailure) {
            return $this->answerForRefusal($failure);
        }

        // The lower layers refuse a path or a header long before anything
        // DAV-shaped is in play, so their refusals extend the SPL types rather
        // than this library's own. Here is where they become an answer.
        if ($failure instanceof MalformedPath
            || $failure instanceof MalformedHeader
            || $failure instanceof MalformedRequest) {
            return new Response(400);
        }

        // Nothing here is the client's doing, and nothing about it is the
        // client's business. The message goes to the listeners, which is where
        // an application logs it.
        return new Response(500);
    }

    private function answerForRefusal(IHttpFailure $failure): Response
    {
        $precondition = $failure->errorElement();

        if ($precondition === null) {
            return $this->sayWhereInstead(new Response($failure->status()), $failure);
        }

        return $this->sayWhereInstead(
            (new Response($failure->status(), body: $this->writer->write(Error::of($precondition))))
                ->withHeader('Content-Type', 'application/xml; charset=utf-8'),
            $failure,
        );
    }

    /**
     * The `Location` of a resource that is somewhere else.
     *
     * RFC 4918 §14.9 defines its `DAV:location` as the value "that would be
     * used in a Location header", so a refusal that names a place names it in
     * the field HTTP already has wherever there is no Multi-Status to carry
     * the element — and §13.1 leaves the field undefined inside one, so a
     * resource the request is about is answered this way rather than reported.
     * RFC 9110 §15.4 asks it of each of these statuses in turn, of 307 as
     * "The server SHOULD generate a Location header field in the response
     * containing a URI reference for the different URI."
     */
    private function sayWhereInstead(Response $answer, IHttpFailure $failure): Response
    {
        if (!$failure instanceof IPointsElsewhere) {
            return $answer;
        }

        return $answer->withHeader('Location', $failure->location());
    }
}
