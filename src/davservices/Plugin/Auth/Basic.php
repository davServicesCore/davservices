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

namespace DavServices\Plugin\Auth;

use DavServices\Backend\IAuthBackend;
use DavServices\Dav\Event\CurrentPrincipalRequested;
use DavServices\Dav\Event\ExceptionRaised;
use DavServices\Dav\Server;
use DavServices\Exception\IHttpFailure;
use DavServices\Http\Request;
use DavServices\Http\Response;
use DavServices\Uri\Path;
use InvalidArgumentException;

/**
 * Answers who is asking, from `Authorization: Basic` (RFC 7617).
 *
 * **This is the front of a seam that has been waiting since P3-06.** The core
 * asks {@see CurrentPrincipalRequested} and something answers; since P3-12b
 * it widens that answer into every group the person is in. What was missing
 * was the beginning: who is there at all.
 *
 *     (new Basic($server, $yourAuthBackend, 'Your server'))->register();
 *
 * ## Three things this scheme is usually got wrong about
 *
 * **The first colon is the only one that separates** (§2): "text after the
 * first colon is part of the password". `pass:word` is an ordinary password,
 * and a server that split on every colon would lock its owner out with no
 * way to see why.
 *
 * **The scheme name is matched without regard to case** (§2), so a client
 * sending `basic` is sending Basic.
 *
 * **Nothing here converts anything.** §2 leaves the character encoding of the
 * credentials deliberately undefined, "as long as it is compatible with
 * US-ASCII" — so the octets reach the backend as they arrived. The challenge
 * says `charset="UTF-8"` (§2.1), which is advice to the client about what to
 * send, not licence for this to transcode what it receives.
 *
 * **Control characters are refused** rather than passed on: §2 has it that
 * "the user-id and password MUST NOT contain any control characters", and a
 * newline inside a user-id is how something ends up in a header it was never
 * meant to reach.
 *
 * ## The challenge, and when it is not one
 *
 * RFC 7235 §3.1: a `401` **MUST** carry a `WWW-Authenticate` header with at
 * least one challenge, and RFC 7617 §2 makes `realm` REQUIRED in it. So a
 * refusal met by a stranger becomes that challenge.
 *
 * **A refusal met by somebody who signed in stays a refusal.** §3.1 says
 * `401` means the request "lacks valid authentication credentials", and
 * somebody authenticated lacks nothing of the kind — they simply may not have
 * it. Answering `401` there would send a client round the sign-in loop for
 * ever, asking for a password that was never the problem.
 *
 * ## What it does not do
 *
 * **It keeps no passwords and compares none** — that is
 * {@see IAuthBackend}, and the reasons are written there. And it does not
 * decide what anybody may do: this says who is asking, access control says
 * what they hold, and the two are apart on purpose.
 *
 * ## And over a connection nobody secured, nothing at all
 *
 * RFC 3744 §13: "Implementation of the ACL spec requires that Basic
 * authentication, if used, MUST only be supported over secure transport such
 * as TLS." An upper bound, and the implementation's own: not that Basic has
 * to be offered, but that offering it in the clear is out.
 *
 * **Both halves of the exchange stop**, because RFC 9110 §17.16.1 draws the
 * line before either of them — a service that depends on individual user
 * authentication "require[s] a secured connection prior to exchanging
 * credentials". So no challenge goes out, which is this server offering the
 * scheme, and a password that arrived all the same is never compared, which
 * is this server accepting it. The password has crossed the wire in the clear
 * by then and nothing calls it back; what the second half keeps is the
 * connection from being an oracle, where a guess could be confirmed.
 *
 * Whoever is refused there is refused as they were: `403` with whatever
 * RFC 3744 §7.1.1 put under its `DAV:error`. 📌 **Not a `401`**, which
 * RFC 9110 §15.5.2 may not carry without "at least one challenge applicable
 * to the target resource", and the point here is that there is none.
 * 📌 **And not a `426`**: §15.5.22 fits the sentence — a server that "refuses
 * to perform the request using the current protocol but might be willing to
 * do so after the client upgrades" — but it owes an `Upgrade` field naming
 * the protocol, §7.8 means by that a transition "on the same connection", and
 * neither this library nor a SAPI beneath it can make a connection secured.
 *
 * RFC 7617 §4 says the same thing one level down and more mildly — Basic
 * "results in the cleartext transmission of the user's password", and SHOULD
 * NOT be used "without enhancements such as HTTPS" to protect anything
 * valuable. Where the two meet, the MUST decides.
 */
final class Basic
{
    private const SCHEME = 'basic';

    /**
     * Remembered for one request, because every guard asks again.
     */
    private ?Request $answeredFor = null;

    private ?string $answer = null;

    /**
     * @param string $realm The protection space this server calls itself
     *                      (RFC 7617 §2, REQUIRED in a challenge). A client
     *                      remembers credentials against it (§2.2)
     * @param string $principalsAt Where the principal collection is mounted,
     *                             because a backend answers with a member
     *                             name and only the application knows the path
     *
     * @throws InvalidArgumentException If the realm is empty, which would name
     *                                  no protection space at all
     */
    public function __construct(
        private readonly Server $server,
        private readonly IAuthBackend $backend,
        private readonly string $realm,
        private readonly string $principalsAt = 'principals',
    ) {
        if ($realm === '') {
            throw new InvalidArgumentException('RFC 7617 §2 requires a realm, and an empty one names nothing.');
        }
    }

    /**
     * Switches on the answer to "who is asking", and the challenge.
     */
    public function register(): void
    {
        $events = $this->server->events();

        $events->on(CurrentPrincipalRequested::class, $this->nameWhoIsThere(...));
        $events->on(ExceptionRaised::class, $this->challengeAStranger(...));
    }

    /**
     * Says who is asking, where the credentials name somebody.
     *
     * Every guard in the access control plugin asks this, and a backend that
     * verified the password each time would hash it a dozen times over one
     * request — see {@see self::whoIsThere()} for where that is held.
     */
    public function nameWhoIsThere(CurrentPrincipalRequested $event): void
    {
        $principal = $this->whoIsThere($event->request());

        if ($principal !== null) {
            $event->answerWith($principal);
        }
    }

    /**
     * Turns a refusal met by a stranger into the challenge RFC 7235 §3.1
     * requires — and leaves every other failure alone.
     */
    public function challengeAStranger(ExceptionRaised $event): void
    {
        $failure = $event->failure();

        if (!$failure instanceof IHttpFailure || $failure->status() !== 403) {
            return;
        }

        if (!$event->request()->isSecured()) {
            // RFC 3744 §13: this scheme is not on offer here, and a challenge
            // is what offering it looks like. The refusal goes out as it was
            // raised — see the class comment for why that is the better
            // answer than a `401` or a `426`.
            return;
        }

        if ($this->whoIsThere($event->request()) !== null) {
            // Signed in and still refused: authorisation, not authentication.
            return;
        }

        $event->answerWith(
            (new Response(401))->withHeader(
                'WWW-Authenticate',
                // §2.1: the only allowed value, and advice rather than a rule
                // — it tells a client what to send, and costs nothing where
                // the client ignores it.
                sprintf('Basic realm="%s", charset="UTF-8"', $this->realm),
            ),
        );
    }

    /**
     * Who is asking, worked out once for a request and kept for it.
     *
     * **The memory sits here rather than in the listener**, because the
     * listener is not the only caller: a refusal asks again, to tell a
     * stranger from somebody who signed in and still may not have it. Kept
     * one level up, that second question would verify the password a second
     * time — the very hashing this exists to do once.
     *
     * It is kept for **one** request, on the same rule as the memoising
     * privilege resolver: a memory that lived longer would go on naming
     * somebody whose password had just been changed.
     */
    private function whoIsThere(Request $request): ?string
    {
        if ($this->answeredFor !== $request) {
            $this->answeredFor = $request;
            $this->answer = $this->principalFor($request);
        }

        return $this->answer;
    }

    /**
     * The principal path the credentials name, or null.
     */
    private function principalFor(Request $request): ?string
    {
        if (!$request->isSecured()) {
            // RFC 3744 §13, the other half: a password that arrived in the
            // clear is not read and not compared. Nobody is there — the same
            // answer an anonymous request gets, which is what this one is
            // once the header this server may not read is left unread.
            return null;
        }

        $credentials = self::credentialsIn($request);

        if ($credentials === null) {
            return null;
        }

        [$userId, $password] = $credentials;
        $name = $this->backend->principalFor($userId, $password);

        return $name === null ? null : Path::join($this->principalsAt, $name);
    }

    /**
     * The user-id and password an `Authorization` header carries, or null
     * where it carries none this scheme can read.
     *
     * A header that says nothing is not an error: an anonymous request is a
     * perfectly good request, and a malformed one is a client's mistake
     * rather than a reason to fail something that may not have needed
     * credentials at all.
     *
     * @return array{string, string}|null
     */
    private static function credentialsIn(Request $request): ?array
    {
        $header = $request->headers()->first('Authorization');

        if ($header === null) {
            return null;
        }

        $divider = strpos($header, ' ');

        // §2: "both scheme and parameter names are matched
        // case-insensitively".
        if ($divider === false || strtolower(substr($header, 0, $divider)) !== self::SCHEME) {
            return null;
        }

        // RFC 7235 §2.1: `credentials = auth-scheme [ 1*SP ( token68 / … ) ]`.
        // **One space or more**, so what follows the scheme is handed over
        // whole rather than stepped over by one — `Basic  dGVzdA==` carries
        // the same credentials as `Basic dGVzdA==`. Nothing trims it: in
        // strict mode `base64_decode()` skips whitespace and still refuses
        // anything outside the alphabet, so a trim here would be a line that
        // changes no answer.
        $userPass = base64_decode(substr($header, $divider), true);

        if ($userPass === false) {
            return null;
        }

        // §2: "the first colon in a user-pass string separates user-id and
        // password from one another; text after the first colon is part of
        // the password". Which colon it is decides whose password works, so
        // the first one is looked for rather than left to a split limit.
        $colon = strpos($userPass, ':');

        // §2: "The user-id and password MUST NOT contain any control
        // characters."
        if ($colon === false || self::holdsAControlCharacter($userPass)) {
            return null;
        }

        return [substr($userPass, 0, $colon), substr($userPass, $colon + 1)];
    }

    /**
     * Whether a string carries any of the control characters RFC 5234 calls
     * `CTL` — the C0 range, and delete.
     */
    private static function holdsAControlCharacter(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }
}
