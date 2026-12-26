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

namespace DavServices\Tests\Unit\Exception;

use DavServices\Exception\IHttpFailure;
use DavServices\Exception\Redirect;
use DavServices\Xml\Element;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test list, derived from RFC 4918 §13.2 and §14.9.
 *
 * **The one refusal of this library whose status is not its class.** Every
 * other failure fixes a single status in a constant, because a `403` is a
 * `403` whoever throws it. A redirect is not one status but a family: §13.2
 * names "Redirect responses (300-303, 305, and 307) defined in HTTP 1.1", and
 * which of them a resource means is the resource's to say — 301 and 302 differ
 * in nothing but permanence, and no library can know which a deployment meant.
 * So the status is a constructor argument here, and {@see IHttpFailure} is
 * implemented rather than `DavException` extended, that class making `status()`
 * final by design.
 *
 * **What it accepts.** §13.2's own six, and RFC 9110 §15.4.9's 308 beside
 * them: that memo's §15.4 opens with four kinds of redirect and puts 308 in the
 * very first kind, "Redirects that indicate this resource might be available at
 * a different URI, as provided by the Location header field, as in the status
 * codes 301 (Moved Permanently), 302 (Found), 307 (Temporary Redirect), and 308
 * (Permanent Redirect)". §13.2's list predates 308 and cannot have excluded it.
 *
 * **What it refuses, and why each.** A `304` is in §15.4's fourth kind,
 * "Redirection to a previously stored result", and §15.4.5 spells out that the
 * client is being sent to "that stored representation" rather than to a URI —
 * there is no new place to name, and the answer is the conditional machinery's
 * rather than a node's. A `306` is "no longer used, and the code is reserved"
 * (§15.4.7). Anything outside the 3xx class takes no `Location` at all, and a
 * `200` or a `404` carrying one would be a message that contradicts itself.
 *
 * **A place is required of it**, because §14.9 is "a single href element with
 * the same value that would be used in a Location header" and an empty one
 * names nothing. A client that reads it is worse off than one that reads
 * nothing: §13.2 lets it "reissue the request to the individual redirected
 * resource" where the element is absent, and an empty element stops it from
 * learning that it should.
 */
#[CoversClass(Redirect::class)]
final class RedirectTest extends TestCase
{
    public function testCarriesTheStatusItWasGiven(): void
    {
        self::assertSame(302, (new Redirect(302, '/elsewhere'))->status());
    }

    public function testCarriesThePlaceItWasGiven(): void
    {
        self::assertSame('/elsewhere', (new Redirect(302, '/elsewhere'))->location());
    }

    /**
     * Every status of §13.2's list, and §15.4.9's beside it.
     */
    #[DataProvider('redirectsThatNameAPlace')]
    public function testEveryRedirectThatCarriesANewUriIsTaken(int $status): void
    {
        self::assertSame($status, (new Redirect($status, 'https://other.example.com/here'))->status());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function redirectsThatNameAPlace(): iterable
    {
        yield '300 Multiple Choices' => [300];
        yield '301 Moved Permanently' => [301];
        yield '302 Found' => [302];
        yield '303 See Other' => [303];
        yield '305 Use Proxy' => [305];
        yield '307 Temporary Redirect' => [307];
        yield '308 Permanent Redirect' => [308];
    }

    #[DataProvider('statusesThatNameNoPlace')]
    public function testAStatusThatCarriesNoNewUriIsRefused(int $status): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage((string) $status);

        new Redirect($status, '/elsewhere');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function statusesThatNameNoPlace(): iterable
    {
        yield '200, which is the answer itself' => [200];
        yield '304, which points at what the client already holds' => [304];
        yield '306, which is reserved' => [306];
        yield '404, which names nothing anywhere' => [404];
        yield '502, where the place is the one that failed' => [502];
    }

    public function testAPlaceThatIsEmptyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RFC 4918 §14.9');

        new Redirect(301, '');
    }

    /**
     * A redirect is reported like any other failure, so it carries the
     * precondition of RFC 4918 §16 that every refusal may carry.
     */
    public function testCarriesAPreconditionLikeAnyOtherRefusal(): void
    {
        $redirect = new Redirect(301, '/elsewhere', 'Moved.', '{DAV:}cannot-modify-protected-property');

        self::assertSame('{DAV:}cannot-modify-protected-property', $redirect->errorElement());
    }

    public function testCarriesAPreconditionThatHasDetailOfItsOwn(): void
    {
        $condition = new Element('{DAV:}need-privileges');

        self::assertSame($condition, (new Redirect(307, '/elsewhere', '', $condition))->errorElement());
    }

    public function testSaysNothingWhereNoPreconditionApplies(): void
    {
        self::assertNull((new Redirect(302, '/elsewhere'))->errorElement());
    }

    /**
     * The status travels as the exception code as well, as it does from
     * `DavException`: a handler that knows nothing of this library still
     * prints and logs that code.
     */
    public function testTheStatusTravelsAsTheCodeToo(): void
    {
        self::assertSame(303, (new Redirect(303, '/elsewhere'))->getCode());
    }

    public function testKeepsTheMessageAndTheCause(): void
    {
        $cause = new RuntimeException('The store moved it.');
        $redirect = new Redirect(302, '/elsewhere', 'This member lives at /elsewhere now.', null, $cause);

        self::assertSame('This member lives at /elsewhere now.', $redirect->getMessage());
        self::assertSame($cause, $redirect->getPrevious());
    }

    public function testIsAFailureTheServerCanAnswerOnItsOwn(): void
    {
        self::assertInstanceOf(IHttpFailure::class, new Redirect(302, '/elsewhere'));
    }
}
