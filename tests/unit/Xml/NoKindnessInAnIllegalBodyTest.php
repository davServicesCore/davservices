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

use DavServices\CalDav\Report\WhatToReturn as CalendarProperties;
use DavServices\CalDav\TimeRange;
use DavServices\CardDav\Report\WhatToReturn as CardProperties;
use DavServices\Dav\Locks\LockRequest;
use DavServices\Dav\Locks\LockScope;
use DavServices\Dav\Method\PropFind;
use DavServices\Dav\Server;
use DavServices\Dav\Tree;
use DavServices\Exception\BadRequest;
use DavServices\Exception\IHttpFailure;
use DavServices\Exception\UnprocessableContent;
use DavServices\Http\Body;
use DavServices\Http\Headers;
use DavServices\Http\Request;
use DavServices\Tests\Unit\Dav\MemoryCollection;
use DavServices\Tests\Unit\Dav\MemoryFile;
use DavServices\Xml\Element;
use DavServices\Xml\Reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A body the grammar does not describe is refused, and never answered by
 * picking one of the things it says.
 *
 * ## The sentence this is built on
 *
 * RFC 4918 A.2, "Notes on Illegal XML Processing":
 *
 * > XML is extremely flexible in dealing with issues of whitespace, element
 * > ordering, inserting new elements, etc. This flexibility does not require
 * > extension, especially not in the area of the meaning of elements.
 * >
 * > There is no kindness in accepting illegal combinations of XML elements.
 * > At best, it will cause an unwanted result and at worst it can cause real
 * > damage.
 *
 * ## What the memo calls a syntax error
 *
 * A.3 is headed **"Example - XML Syntax Error"**, and the body it calls one is
 * well-formed XML:
 *
 *     <D:propfind xmlns:D="DAV:">
 *      <D:allprop/>
 *      <D:propname/>
 *     </D:propfind>
 *
 * > The definition of the propfind element only allows for the allprop or the
 * > propname element, not both. Thus, the above is an error and must be
 * > responded to with a 400 (Bad Request).
 *
 * The appendix then says why, and the why is the whole of this chunk:
 *
 * > Imagine, however, that a server wanted to be "kind" and decided to pick
 * > the allprop element as the true element and respond to it. A client
 * > running over a bandwidth limited line who intended to execute a propname
 * > would be in for a big surprise if the server treated the command as an
 * > allprop.
 * >
 * > Additionally, if a server were lenient and decided to reply to this
 * > request, the results would vary randomly from server to server […] This
 * > reduces interoperability rather than increasing it.
 *
 * ## And the extension that must still work
 *
 * A.4 is the other half, and it hands over the method by which the two are
 * told apart. An unknown element arrives, and:
 *
 * > As the server does not understand the 'expired-props' element, according
 * > to the WebDAV-specific XML processing rules specified in Section 17, it
 * > must process the request as if the element were not there. Thus, the
 * > server sees an empty propfind, which by the definition of the propfind
 * > element is illegal.
 *
 * So: **drop what the definition does not name, then hold what is left to the
 * definition.** Where the remainder is a body the definition describes, it is
 * executed — A.4's last example, a `propname` beside a fictitious `leave-out`,
 * where "the only result would be that the 'leave-out' element would be
 * ignored and a propname would be executed". Where the remainder is not, it is
 * A.3's error.
 *
 * §17 says which elements the first step drops, and says it widely:
 *
 * > clients and servers MUST process received XML documents as if unexpected
 * > elements and attributes (and all children of unrecognized elements) were
 * > not there. An unexpected element or attribute includes one that may be
 * > used in another context but is not expected here.
 *
 * ## The one fault that is no syntax error
 *
 * §11.2:
 *
 * > The 422 (Unprocessable Entity) status code means the server understands
 * > the content type of the request entity (hence a 415(Unsupported Media
 * > Type) status code is inappropriate), and the syntax of the request entity
 * > is correct (thus a 400 (Bad Request) status code is inappropriate) but was
 * > unable to process the contained instructions. For example, this error
 * > condition may occur if an XML request body contains well-formed (i.e.,
 * > syntactically correct), but semantically erroneous, XML instructions.
 *
 * A.3 settles what "the syntax of the request entity" takes in: a body that
 * breaks an element's definition is what the memo itself calls a syntax error,
 * so 400 is the code for every such body and 422 is for none of them. What is
 * left over for 422 is a body that keeps every definition — the right elements,
 * each where it belongs, every value spelled as its own grammar wants it — and
 * still asks for something that may not be carried out.
 *
 * RFC 4791 §9.9 holds the one such instruction in this library:
 *
 * > If both 'start' and 'end' are present, the value of the 'end' attribute
 * > MUST be greater than the value of the 'start' attribute.
 *
 * Both attributes are `CDATA` and both are there; each is a date with UTC
 * time; the element is the one the production names, in the place it names it.
 * Nothing about the body is ill-formed, and the range it asks about is one no
 * server may answer. That is §11.2's own case, and §11.2 is explicit that the
 * other code is not available for it.
 *
 * It is also a fault no precondition carries. RFC 4791 §7.10 lists
 * "Preconditions: None" for the free/busy report, §9.6's limits are no
 * precondition of anything, and §7.8's `CALDAV:valid-filter` reaches a filter
 * alone — so there is no condition element to put in a `DAV:error` and no
 * 403 to put it in.
 *
 * **Half of that argument was already written down here**, by the class that
 * does have a precondition to throw ({@see \DavServices\CalDav\Filter\Filter}):
 *
 * > **A `400` would be the wrong answer.** Both bodies are well-formed and
 * > both fit §9.7's DTD; what is wrong is what they ask for, and §7.8 gives
 * > that its own precondition so a client can tell the two apart.
 *
 * Where a memo gives the fault a precondition, that is still the better
 * refusal and is thrown unchanged. This is the same sentence one step on: a
 * body of that kind with no precondition behind it.
 *
 * ## What was measured before anything was changed
 *
 * On `e03cc30`:
 *
 * | asked of | what arrived | the answer |
 * | --- | --- | --- |
 * | `Dav\Method\PropFind` | `allprop` beside `propname` | `207`, the **propname** executed |
 * | `Dav\Method\PropFind` | `propname` beside `allprop` | `207`, the propname again |
 * | `Dav\Method\PropFind` | `prop` beside `propname` | `207`, the prop |
 * | `Dav\Method\PropFind` | all three at once | `207`, the prop |
 * | `Dav\Method\PropFind` | `include` beside `prop` | `207`, the prop, the include dropped |
 * | `Dav\Locks\LockRequest` | `exclusive` beside `shared` | an **exclusive** lock |
 * | `Dav\Locks\LockRequest` | `shared` beside `exclusive` | a **shared** lock |
 * | `CalDav\Report\WhatToReturn` | `allprop` beside `propname` | read as `NamesOnly` |
 * | `CardDav\Report\WhatToReturn` | `prop` beside `allprop` | read as `Named` |
 * | `CalDav\TimeRange` | an end before its start | `400` |
 *
 * The two lock rows are A.3's "results would vary randomly" measured in one
 * server: the same illegal body, read one way or the other according to which
 * child a client happened to write first.
 *
 * And §17 was broken in the same two lines, in the other direction:
 *
 * | `Dav\Locks\LockRequest` | an unknown element before the `exclusive` | `400` |
 * | `Dav\Locks\LockRequest` | an unknown element before the `write` | `400` |
 *
 * Both were read by position rather than by name, so an extension put in
 * front of the element they wanted hid it. §17 makes that a MUST, and A.4's
 * last example is a server passing exactly such an element over.
 *
 * ## What this overrules
 *
 * `Dav\Locks\LockRequest` said of its two scopes: "Exclusive or shared (RFC
 * 4918 §6.1). They are different promises, and neither is handed out on a
 * guess." A body naming both got one of them on nothing but a guess, and the
 * guess was the document order.
 *
 * `docs/rfc-compliance.md` marked §11.2 open because "a well-formed body whose
 * instructions make no sense — a `DAV:propertyupdate` that sets nothing, a
 * `DAV:propfind` naming no form — is answered `400`, which this section says
 * is the wrong code for it". Both of those are bodies that break an element's
 * definition: `<!ELEMENT propertyupdate (remove | set)+ >` admits neither an
 * empty one, and A.4 walks through the second case and arrives at 400 by name.
 * The row was reading §11.2 without A.3 beside it, and nothing was wrong with
 * either answer.
 *
 * Its rows for A.3 and A.4 were `◻` with no test named, which is why a body
 * the memo spells out as an error went on being answered `207`.
 *
 * ## The readings that were put aside
 *
 * **"§17 drops the `include` as well."** The section's "not expected here"
 * would then cover an element the production names in another branch, and a
 * `prop` beside an `include` would be answered as a plain `prop`. It is put
 * aside because A.4 applies §17 to an element of a foreign namespace and A.3
 * decides a body of nothing but `DAV:` elements without reaching for §17 at
 * all: what the production names, the production answers for. A client that
 * sent an `include` wanted the properties in it, and a `207` that quietly
 * leaves them out is the unwanted result A.2 warns of.
 *
 * **"The reversed range is a 400 like the rest."** Put aside because §11.2
 * does not leave the choice open: where the syntax is correct, a 400 "is
 * inappropriate". The question is only which faults are syntax, and A.3
 * answers it by what it calls itself.
 *
 * **"The reversed range is a 403 with a precondition."** That is the shape
 * RFC 4918 §16 gives a violated condition, and inside a filter it is what
 * `CALDAV:valid-filter` already answers for a nesting RFC 4791 §7.8 forbids
 * ({@see \DavServices\CalDav\Filter\CompFilter}). For a range that runs
 * backwards there is no condition defined to name, in §7.10's "Preconditions:
 * None" or anywhere else, and a 403 carrying no `DAV:error` tells a client
 * less than a 422 does.
 */
#[CoversClass(Element::class)]
#[CoversClass(PropFind::class)]
#[CoversClass(LockRequest::class)]
#[CoversClass(CalendarProperties::class)]
#[CoversClass(CardProperties::class)]
#[CoversClass(TimeRange::class)]
#[CoversClass(UnprocessableContent::class)]
final class NoKindnessInAnIllegalBodyTest extends TestCase
{
    /** The three alternatives of RFC 4918 §14.20's own production. */
    private const FORMS = ['{DAV:}prop', '{DAV:}propname', '{DAV:}allprop'];

    /**
     * A.3's body, and the four others of the same shape.
     *
     * @param string $children What arrives inside the `DAV:propfind`
     */
    #[DataProvider('bodiesThatAskTwoWays')]
    public function testAChoiceMadeTwiceIsNoChoice(string $children): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('RFC 4918 A.3');

        $this->element($children)->theOnlyOneOf(...self::FORMS);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodiesThatAskTwoWays(): iterable
    {
        yield 'A.3 itself' => ['<D:allprop/><D:propname/>'];

        yield 'the other way round' => ['<D:propname/><D:allprop/>'];

        yield 'a prop beside a propname' => ['<D:prop><D:getetag/></D:prop><D:propname/>'];

        yield 'all three at once' => ['<D:allprop/><D:propname/><D:prop><D:getetag/></D:prop>'];

        yield 'the same one twice' => ['<D:prop><D:getetag/></D:prop><D:prop><D:resourcetype/></D:prop>'];
    }

    /**
     * **The choice is found by name and not by position.** §17: "Element
     * ordering is irrelevant unless otherwise stated", and an element the
     * production does not name is "as if […] not there" — including, in its
     * own words, "one that may be used in another context but is not expected
     * here".
     *
     * @param string $children What arrives inside the `DAV:propfind`
     */
    #[DataProvider('bodiesThatAskOneWay')]
    public function testOneAlternativeIsTheChoiceWhereverItStands(string $children): void
    {
        $chosen = $this->element($children)->theOnlyOneOf(...self::FORMS);

        self::assertNotNull($chosen);
        self::assertSame('{DAV:}propname', $chosen->name());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodiesThatAskOneWay(): iterable
    {
        yield 'on its own' => ['<D:propname/>'];

        yield 'behind an element nobody knows' => ['<E:expired-props/><D:propname/>'];

        yield 'in front of one' => ['<D:propname/><E:leave-out>*boss*</E:leave-out>'];

        yield 'between two of them' => ['<E:expired-props/><D:propname/><E:leave-out/>'];

        yield 'beside an element of this memo that belongs elsewhere' => ['<D:propname/><D:owner/>'];
    }

    /**
     * A body that made no choice at all is not a refusal of this question: the
     * production of §9.5 and of §10.3 makes the group optional, so a reader
     * has to be able to tell "none" from "two".
     */
    public function testAChoiceNobodyMadeIsNothing(): void
    {
        self::assertNull($this->element('<E:expired-props/>')->theOnlyOneOf(...self::FORMS));
    }

    /**
     * **A list is the same striking, asked for more than one child.** Where a
     * production allows several, a reader names every one of them and is
     * handed what the body holds of those, in the order it arrived; the rest
     * is "as if […] not there", §17 having said so of an extension and of
     * "one that may be used in another context but is not expected here"
     * alike.
     *
     * **Two of the same name come back as two.** `everyOneOf()` answers what
     * is there and leaves the judging to whoever knows the production — which
     * is the division of labour its sibling does not make, a choice being a
     * refusal of the second one by itself.
     *
     * @param string $children What arrives inside the `DAV:propfind`
     * @param list<string> $named What this production is left holding
     */
    #[DataProvider('bodiesAroundAList')]
    public function testEveryNameAListAskedForComesBack(string $children, array $named): void
    {
        self::assertSame($named, $this->namesOf($this->element($children)->everyOneOf(...self::FORMS)));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function bodiesAroundAList(): iterable
    {
        yield 'an empty element' => ['', []];

        yield 'one of the names' => ['<D:propname/>', ['{DAV:}propname']];

        yield 'nothing but a stranger' => ['<E:expired-props/>', []];

        yield 'two of them, in the order they came' => [
            '<D:propname/><D:allprop/>',
            ['{DAV:}propname', '{DAV:}allprop'],
        ];

        yield 'the same name twice' => [
            '<D:prop><D:getetag/></D:prop><D:prop><D:resourcetype/></D:prop>',
            ['{DAV:}prop', '{DAV:}prop'],
        ];

        yield 'strangers in among them' => [
            '<E:expired-props/><D:allprop/><E:leave-out>*boss*</E:leave-out><D:prop><D:getetag/></D:prop>',
            ['{DAV:}allprop', '{DAV:}prop'],
        ];

        yield 'an element of this memo that belongs elsewhere' => [
            '<D:owner/><D:propname/>',
            ['{DAV:}propname'],
        ];
    }

    /**
     * **The order a caller lists the names in says nothing**: the order that
     * comes back is the body's own, because that is the order a client meant
     * and the only one two servers can agree on.
     */
    public function testTheOrderAskedInIsNotTheOrderAnswered(): void
    {
        $element = $this->element('<D:allprop/><D:propname/>');

        self::assertSame(
            ['{DAV:}allprop', '{DAV:}propname'],
            $this->namesOf($element->everyOneOf('{DAV:}propname', '{DAV:}allprop')),
        );
    }

    /**
     * A.3's case through the method that answers it.
     *
     * @param string $children What arrives inside the `DAV:propfind`
     */
    #[DataProvider('bodiesThatAskTwoWays')]
    public function testAPropFindThatAsksTwoWaysIsRefused(string $children): void
    {
        $this->expectException(BadRequest::class);

        $this->propFind($children);
    }

    /**
     * **An `include` comes with an `allprop` and with nothing else**, which is
     * what `( propname | (allprop, include?) | prop )` says. The measured
     * answer was a `207` that left the included properties out.
     *
     * @param string $children What arrives inside the `DAV:propfind`
     */
    #[DataProvider('bodiesThatIncludeWithoutAnAllProp')]
    public function testAnIncludeIsOnlyEverPartOfAnAllProp(string $children): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('§14.20');

        $this->propFind($children);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodiesThatIncludeWithoutAnAllProp(): iterable
    {
        yield 'beside a prop' => ['<D:prop><D:getetag/></D:prop><D:include><D:resourcetype/></D:include>'];

        yield 'beside a propname' => ['<D:propname/><D:include><D:resourcetype/></D:include>'];
    }

    /**
     * **And what a production allows once, it allows once.** §14.20 writes
     * `include?` and §14.15 writes `<!ELEMENT locktype (write) >`, so a second
     * one of either is the same fault as a second alternative of a choice: two
     * `DAV:include` groups name two sets of extras, and answering the first
     * leaves a client with none of the second and a `207` saying so.
     */
    public function testWhatIsWrittenOnceIsReadOnce(): void
    {
        $twice = $this->refusalOf(fn (): string => $this->propFind(
            '<D:allprop/><D:include><D:quota-used-bytes/></D:include><D:include><D:displayname/></D:include>',
        ));

        self::assertSame(400, $twice->status());

        $locked = $this->refusalOf(fn (): LockRequest => $this->lock('<D:exclusive/>', '<D:write/><D:write/>'));

        self::assertSame(400, $locked->status());
    }

    /**
     * And the bodies the production does describe, which answer as they did:
     * three forms, the one group `include` belongs to, and A.4's own example
     * of an extension that changes nothing.
     *
     * @param string $children What arrives inside the `DAV:propfind`
     */
    #[DataProvider('bodiesTheProductionDescribes')]
    public function testAPropFindThatAsksOneWayIsStillAnswered(string $children, string $expected): void
    {
        self::assertStringContainsString($expected, $this->propFind($children));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bodiesTheProductionDescribes(): iterable
    {
        yield 'a prop' => ['<D:prop><D:displayname/></D:prop>', '<d:displayname>Work</d:displayname>'];

        yield 'a propname' => ['<D:propname/>', '<d:displayname/>'];

        yield 'an allprop' => ['<D:allprop/>', '<d:displayname>Work</d:displayname>'];

        yield 'an allprop with an include' => [
            '<D:allprop/><D:include><D:quota-used-bytes/></D:include>',
            '<d:quota-used-bytes/>',
        ];

        yield "A.4's own additive extension" => [
            '<D:propname/><E:leave-out>*boss*</E:leave-out>',
            '<d:displayname/>',
        ];
    }

    /**
     * `<!ELEMENT lockscope (exclusive | shared) >`, and the two promises
     * §6.1 keeps apart. The measured answer was whichever child came first.
     *
     * @param string $scope What arrives inside the `DAV:lockscope`
     */
    #[DataProvider('scopesThatAreBoth')]
    public function testALockIsNeverExclusiveAndSharedAtOnce(string $scope): void
    {
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('RFC 4918 A.3');

        $this->lock($scope, '<D:write/>');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scopesThatAreBoth(): iterable
    {
        yield 'the exclusive first' => ['<D:exclusive/><D:shared/>'];

        yield 'the shared first' => ['<D:shared/><D:exclusive/>'];

        yield 'the same one twice' => ['<D:shared/><D:shared/>'];
    }

    /**
     * And §17's half: the scope and the kind are read past an element this
     * server has never heard of, wherever it stands.
     *
     * @param string $scope What arrives inside the `DAV:lockscope`
     * @param string $type What arrives inside the `DAV:locktype`
     */
    #[DataProvider('lockInfosCarryingAnExtension')]
    public function testALockIsReadPastAnElementNobodyKnows(string $scope, string $type): void
    {
        self::assertSame(LockScope::Exclusive, $this->lock($scope, $type)->scope());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lockInfosCarryingAnExtension(): iterable
    {
        yield 'in front of the scope' => ['<E:mood/><D:exclusive/>', '<D:write/>'];

        yield 'in front of the kind' => ['<D:exclusive/>', '<E:mood/><D:write/>'];

        yield 'in both places' => ['<E:mood/><D:exclusive/>', '<E:mood/><D:write/>'];
    }

    /**
     * RFC 4791 §9.5: `((DAV:allprop | DAV:propname | DAV:prop)?, filter,
     * timezone?)`. The same three alternatives, in another memo's grammar.
     */
    public function testACalendarReportIsRefusedWhereItAsksTwoWays(): void
    {
        $this->expectException(BadRequest::class);

        CalendarProperties::of($this->server(), $this->element('<D:allprop/><D:propname/>'));
    }

    /**
     * RFC 6352 §10.3: `((DAV:allprop | DAV:propname | DAV:prop)?, filter?,
     * limit?)`.
     */
    public function testAnAddressBookReportIsRefusedWhereItAsksTwoWays(): void
    {
        $this->expectException(BadRequest::class);

        CardProperties::of(
            $this->server(),
            $this->element('<D:prop><D:getetag/></D:prop><D:allprop/>'),
            [['text/vcard', '3.0']],
        );
    }

    /**
     * **The one body in this library that is no syntax error and still cannot
     * be carried out**, and the one place a 422 belongs.
     *
     * @param string $start What the range starts at
     * @param string $end And what it ends at
     */
    #[DataProvider('rangesThatRunBackwards')]
    public function testAnEndThatIsNotAfterItsStartIsUnprocessableRatherThanBad(
        string $start,
        string $end,
    ): void {
        $failure = $this->refusalOf(static fn (): TimeRange => TimeRange::of(new Element(
            TimeRange::NAME,
            ['start' => $start, 'end' => $end],
        )));

        self::assertInstanceOf(UnprocessableContent::class, $failure);
        self::assertSame(422, $failure->status());
        self::assertStringContainsString('greater', $failure->getMessage());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rangesThatRunBackwards(): iterable
    {
        yield 'an end before the start' => ['20260106T000000Z', '20260105T000000Z'];

        yield 'an end at the start' => ['20260105T000000Z', '20260105T000000Z'];
    }

    /**
     * And the faults of form in the same element stay what they were: an
     * element that names no end at all has not said what §9.9 makes it say,
     * a value that is no "date with UTC time" is not the value §9.9 defines,
     * and a limit of §9.6.5 to §9.6.7 whose attribute is missing is missing
     * something its own `#REQUIRED` demands. None of those is an instruction
     * a server read and could not carry out.
     */
    public function testTheFaultsOfFormInTheSameElementStayABadRequest(): void
    {
        $faults = [
            'neither end' => static fn (): TimeRange => TimeRange::of(new Element(TimeRange::NAME)),
            'no UTC time' => static fn (): TimeRange => TimeRange::of(new Element(
                TimeRange::NAME,
                ['start' => '20260105T000000Z', 'end' => '20260106T000000'],
            )),
            'a limit with one end' => static fn (): TimeRange => TimeRange::ofBothEnds(new Element(
                '{urn:ietf:params:xml:ns:caldav}limit-recurrence-set',
                ['start' => '20260105T000000Z'],
            )),
        ];

        foreach ($faults as $what => $read) {
            $failure = $this->refusalOf($read);

            self::assertInstanceOf(BadRequest::class, $failure, $what);
            self::assertSame(400, $failure->status(), $what);
        }
    }

    /**
     * The failure a reader threw, so that the status can be asserted rather
     * than the class alone.
     *
     * @param callable(): mixed $read
     */
    private function refusalOf(callable $read): IHttpFailure
    {
        try {
            $read();
        } catch (IHttpFailure $failure) {
            return $failure;
        }

        self::fail('The reader answered where it was asked something illegal.');
    }

    /**
     * What a list of elements is called, which is what a case asserts on.
     *
     * @param list<Element> $found
     *
     * @return list<string>
     */
    private function namesOf(array $found): array
    {
        return array_map(static fn (Element $child): string => $child->name(), $found);
    }

    /**
     * One `DAV:propfind` holding what it was given, read into elements.
     */
    private function element(string $children): Element
    {
        return (new Reader())->parse(sprintf(
            '<D:propfind xmlns:D="DAV:" xmlns:E="http://www.example.com/standards/props/">%s</D:propfind>',
            $children,
        ));
    }

    /**
     * What a `PROPFIND` of that body answers, as the body of its response.
     */
    private function propFind(string $children): string
    {
        $root = (new MemoryCollection(''))->add((new MemoryFile('work.ics'))
            ->withProperty('{DAV:}displayname', 'Work'));
        $server = new Server(new Tree($root));
        $propFind = new PropFind($server);

        return (string) $propFind(new Request(
            'PROPFIND',
            '/work.ics',
            new Headers(['Depth' => '0']),
            new Body(sprintf(
                '<D:propfind xmlns:D="DAV:" xmlns:E="http://www.example.com/standards/props/">%s</D:propfind>',
                $children,
            )),
        ))->body();
    }

    /**
     * One `LOCK` request, read.
     */
    private function lock(string $scope, string $type): LockRequest
    {
        return LockRequest::read(
            (new Reader())->parse(sprintf(
                '<D:lockinfo xmlns:D="DAV:" xmlns:E="http://www.example.com/standards/props/">'
                . '<D:lockscope>%s</D:lockscope><D:locktype>%s</D:locktype></D:lockinfo>',
                $scope,
                $type,
            )),
            new Headers(['Depth' => '0']),
        );
    }

    private function server(): Server
    {
        return new Server(new Tree(new MemoryCollection('')));
    }
}
