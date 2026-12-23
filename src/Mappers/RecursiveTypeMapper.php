<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Mappers;

use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\NamedType;
use GraphQL\Type\Definition\OutputType;
use GraphQL\Type\Definition\Type;
use Psr\SimpleCache\CacheInterface;
use ReflectionClass;
use RuntimeException;
use TheCodingMachine\GraphQLite\AnnotationReader;
use TheCodingMachine\GraphQLite\NamingStrategyInterface;
use TheCodingMachine\GraphQLite\TypeRegistry;
use TheCodingMachine\GraphQLite\Types\InterfaceFromObjectType;
use TheCodingMachine\GraphQLite\Types\MutableInputInterface;
use TheCodingMachine\GraphQLite\Types\MutableInterface;
use TheCodingMachine\GraphQLite\Types\MutableInterfaceType;
use TheCodingMachine\GraphQLite\Types\MutableObjectType;
use TheCodingMachine\GraphQLite\Types\ObjectFromInterfaceType;
use TheCodingMachine\GraphQLite\Types\ResolvableMutableInputInterface;
use TypeError;

use function array_flip;
use function array_reverse;
use function assert;
use function class_implements;
use function get_parent_class;
use function in_array;

/**
 * This class wraps a TypeMapperInterface into a RecursiveTypeMapperInterface.
 * While the wrapped class does only tests one given class, the recursive type mapper
 * tests the class and all its parents.
 */
class RecursiveTypeMapper implements RecursiveTypeMapperInterface
{
    /**
     * An array mapping a class name to the MappedClass instance (useful to know if the class has children)
     *
     * @var array<class-string,MappedClass>
     */
    private array $mappedClasses = [];

    private bool $isClassTreeBuilt = false;

    /**
     * An array of interfaces OR object types if no interface matching.
     *
     * @var array<string,OutputType&Type&NamedType&(InterfaceType|MutableObjectType)>
     */
    private array $interfaces = [];

    /** @var array<string,MutableObjectType> Key: FQCN */
    private array $classToTypeCache = [];

    /** @var array<string,InputObjectType&ResolvableMutableInputInterface> Key: FQCN */
    private array $classToInputTypeCache = [];

    /** @var array<string, class-string<object>> An array mapping a GraphQL interface name to the PHP class name that triggered its generation. */
    private array|null $interfaceToClassNameMap = null;

    public function __construct(
        private TypeMapperInterface $typeMapper,
        private NamingStrategyInterface $namingStrategy,
        private CacheInterface $cache,
        private TypeRegistry $typeRegistry,
        private AnnotationReader $annotationReader,
        private int|null $ttl = null,
    ) {
    }

    /** @return array<class-string,MappedClass> */
    private function getClassTree(): array
    {
        if (! $this->isClassTreeBuilt) {
            $this->isClassTreeBuilt = true;
            $supportedClasses       = array_flip($this->typeMapper->getSupportedClasses());
            foreach ($supportedClasses as $supportedClass => $foo) {
                $this->getMappedClass($supportedClass, $supportedClasses);
            }
        }

        return $this->mappedClasses;
    }

    /**
     * @param array<string,int> $supportedClasses A list of classes or interfaces that will map to a type
     * @phpstan-param class-string<object> $className
     */
    private function getMappedClass(string $className, array $supportedClasses): MappedClass
    {
        if (! isset($this->mappedClasses[$className])) {
            $mappedClass = new MappedClass(/*$className*/);
            $this->mappedClasses[$className] = $mappedClass;
            $parentClassName = $className;
            /** @phpstan-var class-string<object> $interfaceName */
            foreach (class_implements($className) ?: [] as $interfaceName) {
                if (! isset($supportedClasses[$interfaceName])) {
                    continue;
                }

                if (! isset($this->mappedClasses[$interfaceName])) {
                    $this->mappedClasses[$interfaceName] = new MappedClass();
                }
                $this->mappedClasses[$interfaceName]->addChild($mappedClass);
            }
            while ($parentClassName = get_parent_class($parentClassName)) {
                if (isset($supportedClasses[$parentClassName])) {
                    $parentMappedClass = $this->getMappedClass($parentClassName, $supportedClasses);
                    //$mappedClass->setParent($parentMappedClass);
                    $parentMappedClass->addChild($mappedClass);
                    break;
                }
            }
        }

        return $this->mappedClasses[$className];
    }

    /**
     * Extends a type using available type extenders.
     *
     * @param class-string<object> $className
     * @param MutableInterface&(MutableObjectType|MutableInterfaceType) $type
     *
     * @throws CannotMapTypeExceptionInterface
     */
    private function extendType(string $className, MutableInterface $type): void
    {
        $classes = [];
        // Let's find all the extended types, but only up to a valid type (since inheritance will then be used to bundle the extendtype)
        do {
            if ($this->typeMapper->canExtendTypeForClass($className, $type)) {
                $classes[] = $className;
            }

            $className = get_parent_class($className);
        } while ($className !== false && ! $this->typeMapper->canMapClassToType($className));

        // Let's apply extenders from the most basic type.
        $classes = array_reverse($classes);
        foreach ($classes as $class) {
            $this->typeMapper->extendTypeForClass($class, $type);
        }
    }

    /**
     * Returns the class that maps to this very type, or null if the type is only reachable by its name.
     *
     * @return class-string<object>|null
     */
    private function findClassWithDefaultType(MutableObjectType|MutableInterfaceType $type): string|null
    {
        $className = $type->getMappedClassName();
        // Not canMapClassToType(), which also accepts a class that only maps to an input type.
        if ($className === null || ! in_array($className, $this->typeMapper->getSupportedClasses(), true)) {
            return null;
        }

        return $this->typeMapper->mapClassToType($className, null) === $type ? $className : null;
    }

    /**
     * Build a map mapping GraphQL interface names to the PHP class name of the object creating this interface.
     *
     * @return array<string, class-string<object>>
     */
    private function buildInterfaceToClassNameMap(): array
    {
        $map              = [];
        $supportedClasses = $this->getClassTree();
        foreach ($supportedClasses as $className => $mappedClass) {
            if (empty($mappedClass->getChildren())) {
                continue;
            }

            $objectType          = $this->mapClassToType($className, null);
            $interfaceName       = $this->namingStrategy->getInterfaceNameFromConcreteName($objectType->name);
            $map[$interfaceName] = $className;
        }

        return $map;
    }

    /**
     * Returns a map mapping GraphQL interface names to the PHP class name of the object creating this interface.
     * The map may come from the cache.
     *
     * @return array<string, class-string<object>>
     */
    private function getInterfaceToClassNameMap(): array
    {
        if ($this->interfaceToClassNameMap === null) {
            $key = 'recursiveTypeMapper_interfaceToClassNameMap';
            $this->interfaceToClassNameMap = $this->cache->get($key);
            if ($this->interfaceToClassNameMap === null) {
                $this->interfaceToClassNameMap = $this->buildInterfaceToClassNameMap();
                // This is a very short lived cache. Useful to avoid overloading a server in case of heavy load.
                // Defaults to 2 seconds.
                $this->cache->set($key, $this->interfaceToClassNameMap, $this->ttl);
            }
        }

        return $this->interfaceToClassNameMap;
    }

    public function getGeneratedObjectTypeFromInterfaceType(MutableInterfaceType $type): MutableObjectType
    {
        $typeName = $this->namingStrategy->getConcreteNameFromInterfaceName($type->name);
        if ($this->typeRegistry->hasType($typeName)) {
            $registeredType = $this->typeRegistry->getMutableObjectType($typeName);
            // The type of a class implementing the interface would otherwise read its own fields from itself, endlessly.
            $className = $this->findClassWithDefaultType($registeredType);
            if ($className !== null) {
                throw DuplicateMappingException::createForTypeName($typeName, $type->getMappedClassName() ?? $type->name, $className);
            }

            return $registeredType;
        }
        $type = new ObjectFromInterfaceType($typeName, $type);
        $type->freeze();
        $this->typeRegistry->registerType($type);

        return $type;
    }

    /**
     * Returns the closest parent that can be mapped, or null if nothing can be matched.
     *
     * @param class-string<object> $className
     *
     * @return class-string<object>|null
     */
    public function findClosestMatchingParent(string $className): string|null
    {
        do {
            if ($this->typeMapper->canMapClassToType($className)) {
                return $className;
            }
            try {
                $className = get_parent_class($className);
            } catch (TypeError) {
                return null;
            }
        } while ($className);

        return null;
    }

    /**
     * Finds the list of interfaces returned by $className.
     *
     * @param class-string<object> $className
     *
     * @return InterfaceType[]
     */
    public function findInterfaces(string $className): array
    {
        $interfaces = [];

        $implements = class_implements($className);
        foreach ($implements as $interface) {
            if (! $this->typeMapper->canMapClassToType($interface)) {
                continue;
            }

            // Map through RecursiveTypeMapper's pipeline to ensure the interface
            // is registered in the TypeRegistry, extended, and frozen.
            // Calling the underlying typeMapper directly would create an orphaned,
            // unfrozen instance that is never registered in the TypeRegistry.
            $this->mapClassToType($interface, null);

            // Now retrieve the frozen MutableInterfaceType. TypeGenerator returns
            // the same instance from the TypeRegistry that mapClassToType registered.
            $interfaceType = $this->typeMapper->mapClassToType($interface, null);

            assert($interfaceType instanceof MutableInterfaceType);
            $interfaces[] = $interfaceType;
        }

        while ($className = $this->findClosestMatchingParent($className)) {
            $type = $this->mapClassToInterfaceOrType($className, null);
            if ($type instanceof InterfaceType) {
                $interfaces[] = $type;
            }
            $className = get_parent_class($className);
            if ($className === false) {
                break;
            }
        }

        return $interfaces;
    }

    /**
     * Returns true if this type mapper can map the $className FQCN to a GraphQL type.
     *
     * @param class-string<object> $className The class name to look for (this function looks into parent classes if the class does not match a type).
     */
    public function canMapClassToType(string $className): bool
    {
        return $this->findClosestMatchingParent($className) !== null;
    }

    /**
     * Maps a PHP fully qualified class name to a GraphQL type.
     *
     * @param class-string<object> $className The class name to look for (this function looks into parent classes if the class does not match a type)
     * @param (OutputType&Type&NamedType)|null $subType
     *
     * @throws CannotMapTypeExceptionInterface
     */
    public function mapClassToType(string $className, OutputType|null $subType): MutableObjectType
    {
        $cacheKey = $className;
        if ($subType !== null) {
            $cacheKey .= '__`__' . $subType->name();
        }
        if (isset($this->classToTypeCache[$cacheKey])) {
            return $this->classToTypeCache[$cacheKey];
        }

        $closestClassName = $this->findClosestMatchingParent($className);
        if ($closestClassName === null) {
            throw CannotMapTypeException::createForType($className);
        }

        $type = $this->typeMapper->mapClassToType($closestClassName, $subType);

        // In the event this type was already part of cache, let's not extend it.
        if ($this->typeRegistry->hasType($type->name)) {
            // Already-registered interface: return its concrete companion (as the non-cached path
            // does below), else getMutableObjectType() throws on it.
            if ($type instanceof MutableInterfaceType) {
                return $this->classToTypeCache[$cacheKey]
                    ??= $this->getGeneratedObjectTypeFromInterfaceType($type);
            }

            $cachedType = $this->typeRegistry->getMutableObjectType($type->name);
            if ($cachedType !== $type) {
                throw new RuntimeException('Cached type in registry is not the type returned by type mapper.');
            }

            return $type;
        }

        $this->typeRegistry->registerType($type);
        if ($type instanceof MutableObjectType) {
            $this->classToTypeCache[$cacheKey] = $type;
        } elseif ($type instanceof MutableInterfaceType) {
            $this->interfaces[$cacheKey] = $type;
        } else {
            throw new RuntimeException('Unexpected type'); // @codeCoverageIgnore
        }

        $this->extendType($closestClassName, $type);

        $type->freeze();

        if ($type instanceof MutableInterfaceType /*&& isset($supportedClasses[$closestClassName]) && ! empty($supportedClasses[$closestClassName]->getChildren())*/) {
            // Let's fix the classToType...
            // Cast as an object
            $type = $this->classToTypeCache[$cacheKey] = $this->getGeneratedObjectTypeFromInterfaceType($type);
        }

        return $type;
    }

    /**
     * Maps a PHP fully qualified class name to a GraphQL type. Returns an interface if possible (if the class
     * has children) or returns an output type otherwise.
     *
     * @param class-string<object> $className The exact class name to look for (this function does not look into parent classes).
     * @param (OutputType&Type&NamedType)|null $subType A subtype (if the main className is an iterator)
     *
     * @throws CannotMapTypeExceptionInterface
     */
    public function mapClassToInterfaceOrType(string $className, OutputType|null $subType): OutputType&Type&NamedType
    {
        $closestClassName = $this->findClosestMatchingParent($className);
        if ($closestClassName === null) {
            throw CannotMapTypeException::createForType($className);
        }
        $cacheKey = $closestClassName;
        if ($subType !== null) {
            $cacheKey .= '__`__' . $subType->name();
        }
        if (! isset($this->interfaces[$cacheKey])) {
            $objectType = $this->mapClassToType($className, $subType);

            $supportedClasses = $this->getClassTree();
            if ($objectType instanceof ObjectFromInterfaceType) {
                $this->interfaces[$cacheKey] = $objectType->getInterfaces()[0];
            } elseif (isset($supportedClasses[$closestClassName]) && ! empty($supportedClasses[$closestClassName]->getChildren())) {
                // Cast as an interface
                $this->interfaces[$cacheKey] = new InterfaceFromObjectType($this->namingStrategy->getInterfaceNameFromConcreteName($objectType->name), $objectType, $subType, $this);
                $this->typeRegistry->registerType($this->interfaces[$cacheKey]);
            } else {
                $this->interfaces[$cacheKey] = $objectType;
            }
        }

        return $this->interfaces[$cacheKey];
    }

    /**
     * Returns true if this type mapper can map the $className FQCN to a GraphQL input type.
     *
     * @param class-string<object> $className
     */
    public function canMapClassToInputType(string $className): bool
    {
        return $this->typeMapper->canMapClassToInputType($className);
    }

    /**
     * Maps a PHP fully qualified class name to a GraphQL input type.
     *
     * @param class-string<object> $className
     *
     * @throws CannotMapTypeExceptionInterface
     */
    public function mapClassToInputType(string $className): ResolvableMutableInputInterface
    {
        $cacheKey = $className;
        if (isset($this->classToInputTypeCache[$cacheKey])) {
            return $this->classToInputTypeCache[$cacheKey];
        }

        $type = $this->typeMapper->mapClassToInputType($className);

        // In the event this type was already part of cache, let's not extend it.
        if ($this->typeRegistry->hasType($type->name)) {
            $cachedType = $this->typeRegistry->getType($type->name);
            if ($cachedType !== $type) {
                throw new RuntimeException('Cached type in registry is not the type returned by type mapper.');
            }

            //if ($cachedType->getStatus() === MutableObjectType::STATUS_FROZEN) {
            return $type;

            //}
        }

        $this->typeRegistry->registerType($type);
        $this->classToInputTypeCache[$cacheKey] = $type;

        if ($this->typeMapper->canDecorateInputTypeForName($type->name, $type)) {
            $this->typeMapper->decorateInputTypeForName($type->name, $type);
        }

        $type->freeze();

        return $type;
    }

    /**
     * Returns an array containing all OutputTypes.
     * Needed for introspection because of interfaces.
     *
     * @return array<string, MutableInterface|MutableInputInterface>
     */
    public function getOutputTypes(): array
    {
        $types = [];
        $typeNames = [];
        foreach ($this->typeMapper->getSupportedClasses() as $supportedClass) {
            $refClass = new ReflectionClass($supportedClass);
            if ($this->annotationReader->getInputAnnotations($refClass)) {
                $type = $this->mapClassToInputType($supportedClass);
            } else {
                $type = $this->mapClassToType($supportedClass, null);
            }

            $types[$supportedClass] = $type;

            if (isset($typeNames[$type->name])) {
                throw DuplicateMappingException::createForTypeName($type->name, $typeNames[$type->name], $supportedClass);
            }
            $typeNames[$type->name] = $supportedClass;
        }

        return $types;
    }

    /**
     * Returns true if this type mapper can map the $typeName GraphQL name to a GraphQL type.
     *
     * @param string $typeName The name of the GraphQL type
     */
    public function canMapNameToType(string $typeName): bool
    {
        $result = $this->typeMapper->canMapNameToType($typeName);
        if ($result === true) {
            return true;
        }

        // Maybe the type is an interface?
        $interfaceToClassNameMap = $this->getInterfaceToClassNameMap();

        return isset($interfaceToClassNameMap[$typeName]);
    }

    /**
     * Returns a GraphQL type by name (can be either an input or output type)
     *
     * @param string $typeName The name of the GraphQL type
     *
     * @return NamedType&Type&(InputType|OutputType)
     */
    public function mapNameToType(string $typeName): Type&NamedType
    {
        if ($this->typeRegistry->hasType($typeName)) {
            return $this->typeRegistry->getType($typeName);
        }
        if ($this->typeMapper->canMapNameToType($typeName)) {
            $type = $this->typeMapper->mapNameToType($typeName);

            // @phpstan-ignore-next-line - no idea why this line is here (maybe mapNameToType can register type to TypeRegistry?)
            if ($this->typeRegistry->hasType($typeName)) {
                $cachedType = $this->typeRegistry->getType($typeName);
                if ($cachedType !== $type) {
                    throw new RuntimeException('Cached type in registry is not the type returned by type mapper.');
                }
                if ($cachedType instanceof MutableInterface && $cachedType->getStatus() === MutableInterface::STATUS_FROZEN) {
                    return $type;
                }
            }

            $this->typeRegistry->registerType($type);

            if ($type instanceof MutableObjectType || $type instanceof MutableInterfaceType) {
                $className = $this->findClassWithDefaultType($type);
                if ($className !== null) {
                    $this->extendType($className, $type);
                } elseif ($this->typeMapper->canExtendTypeForName($typeName, $type)) {
                    $this->typeMapper->extendTypeForName($typeName, $type);
                }
                $type->freeze();
            }
            if ($type instanceof ResolvableMutableInputInterface && $type instanceof InputObjectType) {
                if ($this->typeMapper->canDecorateInputTypeForName($typeName, $type)) {
                    $this->typeMapper->decorateInputTypeForName($typeName, $type);
                }
                $type->freeze();
            }

            return $type;
        }

        // Maybe the type is an interface?
        $interfaceToClassNameMap = $this->getInterfaceToClassNameMap();
        if (isset($interfaceToClassNameMap[$typeName])) {
            $className = $interfaceToClassNameMap[$typeName];

            return $this->mapClassToInterfaceOrType($className, null);
        }

        throw TypeNotFoundException::createError($typeName);
    }
}
