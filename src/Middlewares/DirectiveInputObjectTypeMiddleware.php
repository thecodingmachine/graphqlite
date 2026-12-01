<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Middlewares;

use TheCodingMachine\GraphQLite\Directives\BehavioralInputObjectTypeDirective;
use TheCodingMachine\GraphQLite\Directives\DirectiveAstBuilder;
use TheCodingMachine\GraphQLite\InputObjectTypeDescriptor;
use TheCodingMachine\GraphQLite\Types\MutableInputObjectType;

use function array_filter;
use function array_reverse;
use function array_values;

/**
 * Dispatches the {@see \TheCodingMachine\GraphQLite\Directives\InputObjectTypeDirective}s on an
 * `#[Input]` (or `#[Factory]`) class. The ones implementing {@see BehavioralInputObjectTypeDirective}
 * run their `applyToInputObjectType` hook; metadata-only directives are still recorded on the type's
 * `astNode`.
 *
 * @internal
 */
final readonly class DirectiveInputObjectTypeMiddleware implements InputObjectTypeMiddlewareInterface
{
    public function __construct(private DirectiveAstBuilder $astBuilder)
    {
    }

    public function process(InputObjectTypeDescriptor $descriptor, InputObjectTypeHandlerInterface $next): MutableInputObjectType
    {
        $directives = $descriptor->getDirectives();

        if ($directives === []) {
            return $next->handle($descriptor);
        }

        $behavioralDirectives = array_values(array_filter(
            $directives,
            static fn ($directive): bool => $directive instanceof BehavioralInputObjectTypeDirective,
        ));

        $handler = $next;
        foreach (array_reverse($behavioralDirectives) as $directive) {
            $handler = new class ($directive, $handler) implements InputObjectTypeHandlerInterface {
                public function __construct(
                    private readonly BehavioralInputObjectTypeDirective $directive,
                    private readonly InputObjectTypeHandlerInterface $next,
                ) {
                }

                public function handle(InputObjectTypeDescriptor $descriptor): MutableInputObjectType
                {
                    return $this->directive->applyToInputObjectType($descriptor, $this->next);
                }
            };
        }

        $type = $handler->handle($descriptor);

        $type->astNode = DirectiveAstBuilder::buildInputObjectTypeDefinitionNode(
            $type->name,
            $this->astBuilder->buildDirectiveNodes($directives),
        );

        return $type;
    }
}
