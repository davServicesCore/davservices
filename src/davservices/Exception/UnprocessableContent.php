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

namespace DavServices\Exception;

/**
 * A body that keeps every grammar it is held to and asks for something that
 * may not be carried out.
 *
 * RFC 4918 §11.2 names the code "422 Unprocessable Entity" and RFC 9110
 * §15.5.21 renames the same code "Unprocessable Content", which is the phrase
 * {@see \DavServices\Http\Response} sends:
 *
 * > the syntax of the request entity is correct (thus a 400 (Bad Request)
 * > status code is inappropriate) but was unable to process the contained
 * > instructions. For example, this error condition may occur if an XML
 * > request body contains well-formed (i.e., syntactically correct), but
 * > semantically erroneous, XML instructions.
 *
 * **It is not the code for a body that breaks a grammar**, however
 * well-formed the XML of it is. RFC 4918 A.3 is headed "Example - XML Syntax
 * Error" and the body it so calls is valid XML that holds two elements its
 * element's definition allows only one of — so an element in the wrong place,
 * a missing attribute the production makes `#REQUIRED` and a value spelt
 * against its own grammar are all syntax, and all {@see BadRequest}. What is
 * left for this code is a request read to the end and refused for what it
 * asks: RFC 4791 §9.9's range whose end is not after its start, where both
 * ends are present, both are dates with UTC time, and no range is named.
 *
 * Sending the same request again cannot help. Where a memo defines a
 * precondition for the fault, that is the better refusal — a 403 or 409
 * carrying the condition in a `DAV:error` (RFC 4918 §16) says which rule was
 * broken, and this code says only that one was.
 */
final class UnprocessableContent extends DavException
{
    protected const STATUS = 422;
}
