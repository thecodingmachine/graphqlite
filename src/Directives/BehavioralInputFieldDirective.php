<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives;

use TheCodingMachine\GraphQLite\InputField;
use TheCodingMachine\GraphQLite\InputFieldDescriptor;
use TheCodingMachine\GraphQLite\Middlewares\InputFieldHandlerInterface;

/**
 * An {@see InputFieldDirective} that also runs behavior. The {@see applyToInputField} hooks run in
 * declaration order, at the end of the input-field middleware pipe.
 *
 * Being last at build time makes a resolver installed with `withResolver()` the outermost one at
 * request time: code it runs before calling the wrapped resolver runs before the `#[Logged]`,
 * `#[Right]` and `#[Security]` checks.
 */
interface BehavioralInputFieldDirective extends InputFieldDirective
{
    public function applyToInputField(InputFieldDescriptor $descriptor, InputFieldHandlerInterface $next): InputField|null;
}
