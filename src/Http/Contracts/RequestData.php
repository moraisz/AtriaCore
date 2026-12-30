<?php

declare(strict_types=1);

namespace Atria\Http\Contracts;

use Atria\Http\Request;

/**
 * Data of a request as an object of the application, such as the fields of a form.
 *
 * The Core never calls it: the controller creates the object from its request.
 */
interface RequestData
{
    /** Creates the object from the request. Validating the values is up to the implementation. */
    public static function fromRequest(Request $request): self;
}
