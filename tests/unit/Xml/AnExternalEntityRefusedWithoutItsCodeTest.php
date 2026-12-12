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

namespace DavServices\Tests\Unit\Xml;

use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\BadRequest;
use DavServices\Exception\Forbidden;
use DavServices\Exception\IHttpFailure;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Test list, derived from R-XML-04 and RFC 4918 §20.6 — the one condition of
 * §16 this library never gave, and the `400` no section of the memo asked for.
 *
 * **The refusal was right and silent.** `Xml\Reader` refuses every document
 * type declaration, entities and all, and until 12.12.2026 it answered a bare
 * `400` for every one of them: no body, no condition, nothing for a client to
 * act on beyond the number. RFC 4918 has an element for exactly this refusal
 * and asks for it twice.
 *
 * §16's entry for it: "If the server rejects a client request because the
 * request body contains an external entity, the server SHOULD use this
 * error." And §20.6, which is where the memo describes the reading policy
 * this library follows: "If a server chooses not to handle external XML
 * entities, it SHOULD respond to requests containing external entities with
 * the 'no-external-entities' condition code."
 *
 * **Both sentences hang on the body containing an external entity**, which is
 * the line this chunk draws. A declaration with nothing in it, or with
 * entities that stay inside the document, contains none — refusing it is this
 * library's own stricter rule and not the case the memo describes, so it
 * keeps the plain status it has. Saying otherwise would hand a client a
 * condition that is not true of what it sent, and §16's introduction is
 * explicit about what the codes are for: "This mechanism does not take the
 * place of using a correct numeric status code as defined here or in HTTP,
 * because the client must always be able to take a reasonable course of
 * action based only on the numeric code."
 *
 * **What counts as reaching outside is §20.6's own answer.** It names two
 * uses in as many words: "An external XML entity can be used to append or
 * modify the document type declaration (DTD) associated with an XML
 * document. An external XML entity can also be used to include XML within
 * the content of an XML document." So an external identifier on the
 * declaration itself is one of them, not only an entity declared inside it.
 *
 * **The status is `403`**, from the element's own entry ("Use with: 403
 * Forbidden") and from the test §16's introduction gives for it: "The most
 * common response status codes are 403 (Forbidden) if the request should not
 * be repeated because it will always fail, and 409 (Conflict) if it is
 * expected that the user might be able to resolve the conflict and resubmit
 * the request." This server never fetches an external entity, so repeating
 * the request always fails — and the memo's own words rule out what was sent
 * instead, because §11.2 explains the `422` it defines by saying when `400`
 * is wrong: "the syntax of the request entity is correct (thus a 400 (Bad
 * Request) status code is inappropriate)". A body whose only fault is a
 * declaration is syntactically correct XML.
 *
 * **And where it goes is a MUST** (§16): "In all other error responses where
 * this specification's 'error' body is used, the precondition/postcondition
 * XML element MUST be returned as the child of a top-level 'error' element in
 * the response body, unless otherwise negotiated by the request, along with
 * an appropriate response status."
 *
 * **The declaration is read from the body, not from the parser.** The first
 * version of this asked `XMLReader::readOuterXml()` for it, which hands the
 * declaration back on libxml 2.10 and nothing at all on 2.12 — every case
 * here passed on the one and failed on the other, which is no answer at all
 * for a server. Whether there is a declaration is still libxml's to say;
 * what it names is read from the text the client sent. Three of the cases
 * below are decoys in the only three places XML lets a `<` stand without
 * being markup: a comment, a processing instruction and a CDATA section.
 *
 * **And the house rule already said all of this.** `Exception/README.md` has
 * drawn the line between `400` and `422` since 10.12.2026, and it ends with
 * the case above: "Where a memo defines a precondition for the fault, that
 * condition in a `403` or `409` says more than either (§16), and is thrown
 * instead." For this one condition the sentence was not kept, two days after
 * it was written.
 *
 * Nothing here loosens what §20.6 warns about: "External XML entities have no
 * inherent trustworthiness and are subject to all the attacks that are
 * endemic to any HTTP GET request." The declaration is still refused at the
 * first node that shows it, before any of it is read as markup; only the
 * refusal has learnt to say which condition it is.
 */
#[CoversClass(Reader::class)]
final class AnExternalEntityRefusedWithoutItsCodeTest extends TestCase
{
    private const CONDITION = '{DAV:}no-external-entities';

    /**
     * The classic, and the case §20.6 was written for: an entity that names a
     * file. It was refused before, with nothing said about why.
     */
    public function testAnEntityThatNamesAFileSaysWhichConditionFailed(): void
    {
        $refusal = $this->refusalOf(
            '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            . '<d:propfind xmlns:d="DAV:">&xxe;</d:propfind>',
        );

        self::assertInstanceOf(Forbidden::class, $refusal);
        self::assertSame(self::CONDITION, $refusal->errorElement());
    }

    public function testAnEntityThatNamesAUrlSaysTheSame(): void
    {
        $refusal = $this->refusalOf(
            '<!DOCTYPE d [<!ENTITY out SYSTEM "http://dav.example/collect">]><d>&out;</d>',
        );

        self::assertInstanceOf(Forbidden::class, $refusal);
        self::assertSame(self::CONDITION, $refusal->errorElement());
    }

    /**
     * `PUBLIC` names the same thing twice, a public identifier and a system
     * identifier, and the second is still something to fetch.
     */
    public function testAPublicIdentifierSaysTheSame(): void
    {
        $refusal = $this->refusalOf(
            '<!DOCTYPE d [<!ENTITY out PUBLIC "-//dav//collect" "http://dav.example/collect">]><d/>',
        );

        self::assertInstanceOf(Forbidden::class, $refusal);
        self::assertSame(self::CONDITION, $refusal->errorElement());
    }

    /**
     * A parameter entity is how the declaration is made to pull in more
     * declarations, which is the first of §20.6's two uses.
     */
    public function testAParameterEntityThatReachesOutsideSaysTheSame(): void
    {
        $refusal = $this->refusalOf(
            '<!DOCTYPE d [<!ENTITY % more SYSTEM "http://dav.example/dtd">%more;]><d/>',
        );

        self::assertInstanceOf(Forbidden::class, $refusal);
        self::assertSame(self::CONDITION, $refusal->errorElement());
    }

    /**
     * **§20.6 counts the declaration's own identifier**: "An external XML
     * entity can be used to append or modify the document type declaration
     * (DTD) associated with an XML document." There is no entity declared
     * here at all, and the body still reaches outside.
     */
    public function testAnExternalIdentifierOnTheDeclarationItselfSaysTheSame(): void
    {
        $refusal = $this->refusalOf('<!DOCTYPE d SYSTEM "http://dav.example/dtd"><d/>');

        self::assertInstanceOf(Forbidden::class, $refusal);
        self::assertSame(self::CONDITION, $refusal->errorElement());
    }

    /**
     * The number is the element's own, and it is not the one this library
     * used to send.
     */
    public function testTheStatusIsTheOneTheEntryNamesForThisCondition(): void
    {
        $refusal = $this->refusalOf('<!DOCTYPE d [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><d/>');

        self::assertInstanceOf(IHttpFailure::class, $refusal);
        self::assertSame(403, $refusal->status());
    }

    /**
     * **§16's MUST about where it goes**, end to end: a child of a top-level
     * `DAV:error`, in an XML body, under the status the entry names.
     */
    public function testTheConditionIsAChildOfATopLevelError(): void
    {
        $response = $this->server()->handle(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body('<!DOCTYPE d [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
                . '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>'),
        ));

        self::assertSame(403, $response->status());
        self::assertSame('application/xml; charset=utf-8', $response->headers()->first('Content-Type'));
        self::assertMatchesRegularExpression(
            '~<d:error[^>]*>\s*<d:no-external-entities/>~',
            (string) $response->body(),
        );
    }

    /**
     * **And the "not"**: a declaration that reaches nowhere is refused with
     * the status alone. §16 defines no condition for a declaration as such,
     * and both sentences that define this one speak of a body that contains
     * an external entity.
     *
     * @param string $document A body refused for its declaration, with
     *                         nothing in it to fetch
     */
    #[DataProvider('declarationsThatReachNowhere')]
    public function testADeclarationThatReachesNowhereNamesNoCondition(string $document): void
    {
        $refusal = $this->refusalOf($document);

        self::assertInstanceOf(BadRequest::class, $refusal);
        self::assertNull($refusal->errorElement());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function declarationsThatReachNowhere(): array
    {
        return [
            'nothing in the declaration at all' => ['<!DOCTYPE d><d/>'],

            'an entity whose value stays in the document' => [
                '<!DOCTYPE d [<!ENTITY greeting "hello">]><d>&greeting;</d>',
            ],

            // The billion laughs reaches nowhere and is refused all the same:
            // the danger there is expansion, for which the memo offers no
            // condition, so there is none to give.
            'entities that expand into each other' => [
                '<!DOCTYPE d [<!ENTITY a "ha"><!ENTITY b "&a;&a;&a;&a;&a;">]><d>&b;</d>',
            ],

            // Only a declaration's own markup can name something outside, and
            // a value is not markup — this one merely spells the keyword.
            'an entity whose value spells the keyword' => [
                '<!DOCTYPE d [<!ENTITY greeting "SYSTEM \'file:///etc/passwd\'">]><d/>',
            ],

            // XML lets an entity value hold a `<`, so a value can spell a
            // whole declaration. Both delimiters are tried, because a literal
            // in one may hold the other.
            'a value holding a declaration in double quotes' => [
                '<!DOCTYPE d [<!ENTITY greeting "<!ENTITY inner SYSTEM \'file:///etc/passwd\'>">]><d/>',
            ],

            'a value holding one in single quotes' => [
                '<!DOCTYPE d [<!ENTITY greeting \'<!ENTITY inner SYSTEM "file:///etc/passwd">\'>]><d/>',
            ],

            // Where the keyword stands decides what it is: after the name it
            // introduces an identifier, in the name's place it is the name.
            'an entity called SYSTEM' => ['<!DOCTYPE d [<!ENTITY SYSTEM "hello">]><d/>'],

            'an entity called PUBLIC' => ['<!DOCTYPE d [<!ENTITY PUBLIC "hello">]><d/>'],

            // A notation names a format, not XML to include, and nothing
            // fetches it. §20.6 speaks of entities.
            'a notation and no entity' => ['<!DOCTYPE d [<!NOTATION gif SYSTEM "image/gif">]><d/>'],

            // What cannot be markup is passed over before anything is looked
            // for, so a decoy in one of the three places that may hold a `<`
            // is not a declaration either.
            // Across lines, because a comment may run over them and what is
            // passed over has to run over them with it.
            'a comment holding one' => [
                "<!DOCTYPE d><!--\n<!ENTITY xxe SYSTEM 'file:///etc/passwd'>\n--><d/>",
            ],

            'a CDATA section holding one' => [
                '<!DOCTYPE d><d><![CDATA[<!ENTITY xxe SYSTEM "file:///etc/passwd">]]></d>',
            ],

            'a processing instruction holding one' => [
                '<!DOCTYPE d><?decoy <!ENTITY xxe SYSTEM "file:///etc/passwd"> ?><d/>',
            ],
        ];
    }

    /**
     * An entity reference with no declaration behind it reaches nowhere
     * either — there is nothing to say what it would be — and libxml refuses
     * it before any of this is asked.
     */
    public function testAnEntityNobodyDeclaredNamesNoCondition(): void
    {
        $refusal = $this->refusalOf('<d:propfind xmlns:d="DAV:">&nothing;</d:propfind>');

        self::assertInstanceOf(BadRequest::class, $refusal);
        self::assertNull($refusal->errorElement());
    }

    /**
     * **And the "not" for a body with no declaration in it**, so that the new
     * guard is not simply refusing everything: this one is read.
     */
    public function testABodyWithoutADeclarationIsStillRead(): void
    {
        $root = (new Reader())->parse('<d:propfind xmlns:d="DAV:"><d:allprop/></d:propfind>');

        self::assertSame('{DAV:}propfind', $root->name());
    }

    private function refusalOf(string $document): ?Throwable
    {
        try {
            (new Reader())->parse($document);
        } catch (Throwable $refusal) {
            return $refusal;
        }

        return null;
    }

    private function server(): Server
    {
        $root = (new MemoryCollection(''))->add(new MemoryFile('work.ics', 'a meeting'));

        $server = new Server(new Tree($root));
        $server->onMethod('PROPFIND', (new PropFind($server))(...));

        return $server;
    }
}
