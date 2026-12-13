<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Mappers\Root;

use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\NamedType;
use GraphQL\Type\Definition\OutputType;
use GraphQL\Type\Definition\Type as GraphQLType;
use phpDocumentor\Reflection\DocBlock;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\Object_;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionProperty;
use TheCodingMachine\GraphQLite\AnnotationReader;
use TheCodingMachine\GraphQLite\Annotations\Type as TypeAnnotation;
use TheCodingMachine\GraphQLite\Directives\BehavioralEnumTypeDirective;
use TheCodingMachine\GraphQLite\Directives\BehavioralEnumValueDirective;
use TheCodingMachine\GraphQLite\Directives\DirectiveAstBuilder;
use TheCodingMachine\GraphQLite\Directives\DirectiveRegistry;
use TheCodingMachine\GraphQLite\Directives\EnumValueDirective;
use TheCodingMachine\GraphQLite\Directives\Exceptions\InvalidDirectiveException;
use TheCodingMachine\GraphQLite\Discovery\Cache\ClassFinderComputedCache;
use TheCodingMachine\GraphQLite\Discovery\ClassFinder;
use TheCodingMachine\GraphQLite\Reflection\DocBlock\DocBlockFactory;
use TheCodingMachine\GraphQLite\Types\EnumType;
use TheCodingMachine\GraphQLite\Types\ExposedEnumCase;
use TheCodingMachine\GraphQLite\Utils\DescriptionResolver;
use UnitEnum;

use function array_filter;
use function array_merge;
use function array_values;
use function assert;
use function enum_exists;
use function ltrim;
use function sprintf;
use function trigger_error;

use const E_USER_DEPRECATED;

/**
 * Maps an enum class to a GraphQL type (only available in PHP>=8.1)
 */
class EnumTypeMapper implements RootTypeMapperInterface
{
    /** @var array<class-string<UnitEnum>, EnumType> */
    private array $cacheByClass = [];
    /** @var array<string, EnumType> */
    private array $cacheByName = [];
    /** @var array<string, class-string<UnitEnum>> */
    private array $nameToClassMapping;

    public function __construct(
        private readonly RootTypeMapperInterface $next,
        private readonly AnnotationReader $annotationReader,
        private readonly DocBlockFactory $docBlockFactory,
        private readonly ClassFinder $classFinder,
        private readonly ClassFinderComputedCache $classFinderComputedCache,
        private readonly DescriptionResolver $descriptionResolver = new DescriptionResolver(true),
        private readonly DirectiveRegistry|null $directiveRegistry = null,
        private readonly DirectiveAstBuilder|null $directiveAstBuilder = null,
    ) {
    }

    /** @param (OutputType&GraphQLType)|null $subType */
    public function toGraphQLOutputType(
        Type $type,
        OutputType|null $subType,
        ReflectionMethod|ReflectionProperty $reflector,
        DocBlock $docBlockObj,
    ): OutputType&GraphQLType {
        $result = $this->map($type);
        return $result ?? $this->next->toGraphQLOutputType($type, $subType, $reflector, $docBlockObj);
    }

    /**
     * Maps into the appropriate InputType
     */
    public function toGraphQLInputType(
        Type $type,
        InputType|null $subType,
        string $argumentName,
        ReflectionMethod|ReflectionProperty $reflector,
        DocBlock $docBlockObj,
    ): InputType&GraphQLType
    {
        $result = $this->map($type);
        if ($result === null) {
            return $this->next->toGraphQLInputType($type, $subType, $argumentName, $reflector, $docBlockObj);
        }

        return $result;
    }

    private function map(Type $type): EnumType|null
    {
        if (! $type instanceof Object_) {
            return null;
        }
        $fqsen = $type->getFqsen();
        if ($fqsen === null) {
            return null;
        }

        /** @var class-string<object> $enumClass */
        $enumClass = (string) $fqsen;

        return $this->mapByClassName($enumClass);
    }

    /** @param class-string $enumClass */
    private function mapByClassName(string $enumClass): EnumType|null
    {
        if (! enum_exists($enumClass)) {
            return null;
        }
        /** @var class-string<UnitEnum> $enumClass */
        $enumClass = ltrim($enumClass, '\\');
        if (isset($this->cacheByClass[$enumClass])) {
            return $this->cacheByClass[$enumClass];
        }

        $reflectionEnum = new ReflectionEnum($enumClass);

        $typeAnnotation = $this->annotationReader->getTypeAnnotation($reflectionEnum);
        $typeName = $typeAnnotation?->getName() ?? $reflectionEnum->getShortName();

        // Expose values instead of names if specifically configured to and if enum is string-backed
        $useValues = $typeAnnotation !== null
            && $typeAnnotation instanceof TypeAnnotation
            && $typeAnnotation->useEnumValues()
            && $reflectionEnum->isBacked()
            && (string) $reflectionEnum->getBackingType() === 'string';

        $explicitEnumDescription = $typeAnnotation instanceof TypeAnnotation
            ? $typeAnnotation->getDescription()
            : null;

        $enumDescription = $this->descriptionResolver->resolve(
            $explicitEnumDescription,
            $this->descriptionResolver->isDocblockFallbackEnabled()
                ? ($this->docBlockFactory->create($reflectionEnum)->getSummary() ?: null)
                : null,
        );

        // Single pass: build an ExposedEnumCase for every case, resolving its metadata, and bucket
        // it by whether it carries #[EnumValue]. The moment any case is annotated the enum is in
        // opt-in mode and only the annotated bucket is exposed; otherwise every case is exposed.
        // Each case is bucketed with its directives, applied once the exposed bucket is known.
        /** @var list<array{ExposedEnumCase, list<EnumValueDirective>}> $annotatedCases */
        $annotatedCases = [];
        /** @var list<array{ExposedEnumCase, list<EnumValueDirective>}> $unannotatedCases */
        $unannotatedCases = [];

        foreach ($reflectionEnum->getCases() as $reflectionEnumCase) {
            $attribute = $this->annotationReader->getEnumValueAnnotation($reflectionEnumCase);
            $docBlock = $this->docBlockFactory->create($reflectionEnumCase);

            $description = $this->descriptionResolver->resolve(
                $attribute?->description,
                $docBlock->getSummary() ?: null,
            );

            $deprecationReason = null;
            $explicitDeprecation = $attribute?->deprecationReason;
            if ($explicitDeprecation !== null) {
                // Explicit `deprecationReason` always wins; an empty string deliberately clears
                // any @deprecated tag on the case docblock the same way an empty description
                // blocks the docblock fallback.
                if ($explicitDeprecation !== '') {
                    $deprecationReason = $explicitDeprecation;
                }
            } else {
                $deprecation = $docBlock->getTagsByName('deprecated')[0] ?? null;
                if ($deprecation) {
                    $deprecationReason = (string) $deprecation;
                }
            }

            $exposedCase = new ExposedEnumCase($reflectionEnumCase->getValue(), $description, $deprecationReason);

            // Read for a hidden case too, so a directive misplaced on one is still refused.
            $valueDirectives = $this->directiveRegistry?->enumValueDirectives($reflectionEnumCase) ?? [];

            if ($attribute !== null) {
                $annotatedCases[] = [$exposedCase, $valueDirectives];
            } else {
                $unannotatedCases[] = [$exposedCase, $valueDirectives];
            }
        }

        /** @var list<ExposedEnumCase> $exposedCases */
        $exposedCases = [];
        /** @var array<string, list<DirectiveNode>> $valueDirectiveNodes */
        $valueDirectiveNodes = [];

        // A hidden case's directives are never applied: its hooks don't run and it gets no AST node.
        foreach ($annotatedCases !== [] ? $annotatedCases : $unannotatedCases as [$exposedCase, $valueDirectives]) {
            $caseName = $exposedCase->case->name;

            foreach ($valueDirectives as $directive) {
                if (! $directive instanceof BehavioralEnumValueDirective) {
                    continue;
                }

                $result = $directive->applyToEnumValue($exposedCase);
                if ($result->case !== $exposedCase->case) {
                    throw InvalidDirectiveException::changedEnumCase(
                        $directive::class,
                        $enumClass . '::' . $caseName,
                        $result->case::class . '::' . $result->case->name,
                    );
                }
                $exposedCase = $result;
            }
            if ($valueDirectives !== [] && $this->directiveAstBuilder !== null) {
                $valueDirectiveNodes[$caseName] = $this->directiveAstBuilder->buildDirectiveNodes($valueDirectives);
            }

            $exposedCases[] = $exposedCase;
        }

        if ($annotatedCases === []) {
            $this->warnEnumHasNoEnumValueAttribute($enumClass);
        }

        $type = new EnumType($exposedCases, $typeName, $enumDescription, $useValues, $valueDirectiveNodes);

        $typeDirectives = $this->directiveRegistry?->enumTypeDirectives($reflectionEnum) ?? [];
        foreach ($typeDirectives as $directive) {
            if (! $directive instanceof BehavioralEnumTypeDirective) {
                continue;
            }

            $type = $directive->applyToEnumType($type);
            if ($type->name !== $typeName) {
                throw InvalidDirectiveException::renamedEnumType($directive::class, $typeName, $type->name);
            }
        }
        if ($typeDirectives !== [] && $this->directiveAstBuilder !== null) {
            $type->astNode = DirectiveAstBuilder::buildEnumTypeDefinitionNode(
                $type->name,
                $this->directiveAstBuilder->buildDirectiveNodes($typeDirectives),
            );
        }

        return $this->cacheByName[$type->name] = $this->cacheByClass[$enumClass] = $type;
    }

    /**
     * Emits a deprecation notice when a GraphQL-mapped enum declares zero {@see EnumValue}
     * attributes across its cases — the signal that the developer has not yet engaged with the
     * per-case opt-in model.
     *
     * `#[EnumValue]` is now the per-case exposure toggle. As soon as an enum carries the attribute
     * on at least one case it enters opt-in mode: only the annotated cases are exposed and every
     * unannotated case is hidden from the schema (mirroring `#[Field]`'s opt-in model on classes).
     * A fully-unannotated enum stays in legacy mode — every case is still exposed — and this notice
     * fires to flag that the enum has not opted in, so a future major release that makes the
     * attribute mandatory would otherwise hide all of its cases.
     *
     * Partial annotation is deliberately silent: leaving a case unannotated is now the supported
     * mechanism for keeping it out of the public schema, so it must not itself produce an advisory.
     *
     * @param class-string<UnitEnum> $enumClass
     */
    private function warnEnumHasNoEnumValueAttribute(string $enumClass): void
    {
        trigger_error(
            sprintf(
                'Enum "%s" is mapped to a GraphQL enum type but declares no #[EnumValue] attributes on any case. '
                . 'Every case is exposed in legacy mode; adding #[EnumValue] to any case switches the enum to opt-in mode, where only annotated cases are exposed and unannotated ones are hidden (mirroring #[Field]\'s opt-in model on classes). '
                . 'Add #[EnumValue] to every case you want exposed. Omit it only from cases you want hidden from the public schema.',
                $enumClass,
            ),
            E_USER_DEPRECATED,
        );
    }

    private function getTypeName(ReflectionClass $reflectionClass): string
    {
        $typeAnnotation = $this->annotationReader->getTypeAnnotation($reflectionClass);

        return $typeAnnotation?->getName() ?? $reflectionClass->getShortName();
    }

    /**
     * Returns a GraphQL type by name.
     * If this root type mapper can return this type in "toGraphQLOutputType" or "toGraphQLInputType", it should
     * also map these types by name in the "mapNameToType" method.
     *
     * @param string $typeName The name of the GraphQL type
     */
    public function mapNameToType(string $typeName): NamedType&GraphQLType
    {
        // This is a hack to make sure "$schema->assertValid()" returns true.
        // The mapNameToType will fail if the mapByClassName method was not called before.
        // This is actually not an issue in real life scenarios where enum types are never queried by type name.
        if (isset($this->cacheByName[$typeName])) {
            return $this->cacheByName[$typeName];
        }

        $nameToClassMapping = $this->getNameToClassMapping();
        if (isset($this->nameToClassMapping[$typeName])) {
            $className = $nameToClassMapping[$typeName];
            $type = $this->mapByClassName($className);
            assert($type !== null);
            return $type;
        }

        return $this->next->mapNameToType($typeName);
    }

    /**
     * Go through all classes in the defined namespaces and loads the cache.
     *
     * @return array<string, class-string<UnitEnum>>
     */
    private function getNameToClassMapping(): array
    {
        $this->nameToClassMapping ??= $this->classFinderComputedCache->compute(
            $this->classFinder,
            'enum_name_to_class',
            function (ReflectionClass $classReflection): array|null {
                $className = $classReflection->getName();
                if (! enum_exists($className)) {
                    return null;
                }

                return [$this->getTypeName($classReflection) => $className];
            },
            static fn (array $entries) => array_merge(...array_values(array_filter($entries))),
        );

        return $this->nameToClassMapping;
    }
}
