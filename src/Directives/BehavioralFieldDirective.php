<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives;

use GraphQL\Type\Definition\FieldDefinition;
use TheCodingMachine\GraphQLite\Middlewares\FieldHandlerInterface;
use TheCodingMachine\GraphQLite\QueryFieldDescriptor;

/**
 * A {@see FieldDirective} that also runs behavior. The {@see applyToField} hooks run in declaration
 * order, at the end of the field middleware pipe.
 *
 * Being last at build time makes a resolver installed with `withResolver()` the outermost one at
 * request time: code it runs before calling the wrapped resolver runs before the `#[Logged]`,
 * `#[Right]` and `#[Security]` checks.
 */
interface BehavioralFieldDirective extends FieldDirective
{
    public function applyToField(QueryFieldDescriptor $descriptor, FieldHandlerInterface $next): FieldDefinition|null;
}
