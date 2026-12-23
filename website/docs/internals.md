---
id: internals
title: Internals
sidebar_label: Internals
---

## Mapping types

The core of GraphQLite is its ability to map PHP types to GraphQL types. This mapping is performed by a series of
"type mappers".

GraphQLite contains 4 categories of type mappers:

- **Parameter mappers**
- **Root type mappers**
- **Recursive (class) type mappers**
- **(class) type mappers**

```mermaid
graph TD;
  classDef custom fill:#cfc,stroke:#7a7,stroke-width:2px,stroke-dasharray: 5, 5;
  subgraph RootTypeMapperInterface
    NullableTypeMapperAdapter-->CompoundTypeMapper
    IteratorTypeMapper-->YourCustomRootTypeMapper
    CompoundTypeMapper-->IteratorTypeMapper
    YourCustomRootTypeMapper-->EnumTypeMapper
    EnumTypeMapper-->BaseTypeMapper
    BaseTypeMapper-->FinalRootTypeMapper
  end
  subgraph RecursiveTypeMapperInterface
    BaseTypeMapper-->RecursiveTypeMapper
  end
  subgraph TypeMapperInterface
    RecursiveTypeMapper-->YourCustomTypeMapper
    YourCustomTypeMapper-->PorpaginasTypeMapper
    PorpaginasTypeMapper-->GlobTypeMapper
  end
  class YourCustomRootTypeMapper,YourCustomTypeMapper custom;
```

## Root type mappers

(Classes implementing the [`RootTypeMapperInterface`](https://github.com/thecodingmachine/graphqlite/blob/master/src/Mappers/Root/RootTypeMapperInterface.php))

These type mappers are the first type mappers called.

They are responsible for:

- mapping scalar types (for instance mapping the "int" PHP type to GraphQL Integer type)
- detecting nullable/non-nullable types (for instance interpreting "?int" or "int|null")
- mapping list types (mapping a PHP array to a GraphQL list)
- mapping union types
- mapping enums

Root type mappers have access to the *context* of a type: they can access the PHP DocBlock and read annotations.
If you want to write a custom type mapper that needs access to annotations, it needs to be a "root type mapper".

GraphQLite provides 5 classes implementing `RootTypeMapperInterface`:

- `NullableTypeMapperAdapter`: a type mapper in charge of making GraphQL types non-nullable if the PHP type is non-nullable
- `IteratorTypeMapper`: a type mapper in charge of iterable types (for instance: `MyIterator|User[]`)
- `CompoundTypeMapper`: a type mapper in charge of union types
- `EnumTypeMapper`: maps PHP native enums to GraphQL enum types
- `BaseTypeMapper`: maps scalar types and lists. Passes the control to the "recursive type mappers" if an object is encountered.
- `FinalRootTypeMapper`: the last type mapper of the chain, used to throw error if no other type mapper managed to handle the type.

Type mappers are organized in a chain; each type-mapper is responsible for calling the next type mapper.

```mermaid
graph TD;
  classDef custom fill:#cfc,stroke:#7a7,stroke-width:2px,stroke-dasharray: 5, 5;
  subgraph RootTypeMapperInterface
    NullableTypeMapperAdapter-->CompoundTypeMapper
    CompoundTypeMapper-->IteratorTypeMapper
    IteratorTypeMapper-->YourCustomRootTypeMapper
    YourCustomRootTypeMapper-->EnumTypeMapper
    EnumTypeMapper-->BaseTypeMapper
    BaseTypeMapper-->FinalRootTypeMapper
  end
  class YourCustomRootTypeMapper custom;
```

## Class type mappers

(Classes implementing the [`TypeMapperInterface`](https://github.com/thecodingmachine/graphqlite/blob/master/src/Mappers/TypeMapperInterface.php))

Class type mappers are mapping PHP classes to GraphQL object types.

GraphQLite provide 3 default implementations:

- `CompositeTypeMapper`: a type mapper that delegates mapping to other type mappers using the Composite Design Pattern.
- `GlobTypeMapper`: scans classes in a directory for the `#[Type]` or `#[ExtendType]` attribute and maps those to GraphQL types
- `PorpaginasTypeMapper`: maps and class implementing the Porpaginas `Result` interface to a [special paginated type](pagination.mdx).

### Registering a type mapper using the SchemaFactory

If you are using the `SchemaFactory` to bootstrap GraphQLite, you can register a type mapper using the `SchemaFactory::addTypeMapper` method.

## Recursive type mappers

(Classes implementing the [`RecursiveTypeMapperInterface`](https://github.com/thecodingmachine/graphqlite/blob/master/src/Mappers/RecursiveTypeMapperInterface.php))

There is only one implementation of the `RecursiveTypeMapperInterface`: the `RecursiveTypeMapper`.

Standard "class type mappers" are mapping a given PHP class to a GraphQL type. But they do not handle class hierarchies.
This is the role of the "recursive type mapper".

Imagine that class "B" extends class "A" and class "A" maps to GraphQL type "AType".

Since "B" *is a* "A", the "recursive type mapper" role is to make sure that "B" will also map to GraphQL type "AType".

The `RecursiveTypeMapper` also enforces a per-name identity invariant on the type registry: a given GraphQL type name must
resolve to a single type instance. In long-lived or coroutine runtimes (Swoole, RoadRunner, FrankenPHP) a concurrent
first-request build can violate it and surface the `Cached type in registry is not the type returned by type mapper.`
error — see [Troubleshooting](troubleshooting.md) for the cause and fix.

## Parameter mapper middlewares

"Parameter middlewares" are used to decide what argument should be injected into a parameter.

Let's have a look at a simple query:

```php
/**
 * @return Product[]
 */
#[Query]
public function products(ResolveInfo $info): array
```

As you may know, [the `ResolveInfo` object injected in this query comes from Webonyx/GraphQL-PHP library](query-plan.mdx).
GraphQLite knows that is must inject a `ResolveInfo` instance because it comes with a [`ResolveInfoParameterHandler`](https://github.com/thecodingmachine/graphqlite/blob/master/src/Mappers/Parameters/ResolveInfoParameterHandler.php) class
that implements the [`ParameterMiddlewareInterface`](https://github.com/thecodingmachine/graphqlite/blob/master/src/Mappers/Parameters/ParameterMiddlewareInterface.php)).

You can register your own parameter middlewares using the `SchemaFactory::addParameterMiddleware()` method.

<div class="alert alert--info">
  Use a parameter middleware if you want to inject an argument in a method and if this argument is not a GraphQL input type or if you want to alter the way input types are imported (for instance if you want to add a validation step)
</div>

## Root fields

Queries, mutations and subscriptions come from classes implementing the [`QueryProviderInterface`](https://github.com/thecodingmachine/graphqlite/blob/master/src/QueryProviderInterface.php),
which return complete lists of fields.

A provider that can build one field without the others also implements the [`LazyQueryProviderInterface`](https://github.com/thecodingmachine/graphqlite/blob/master/src/LazyQueryProviderInterface.php).
The provider that scans your namespaces for controllers does: it caches which controller declares each field, so a request
only fetches the controllers, and only maps the types, of the fields it uses. The interface is unstable (see
[Semantic versioning](semver.md)).

When two providers have a field of the same name, the last one wins. Lazy providers are therefore asked from the last one,
and as soon as one does not find the field, the complete list is built. A lazy provider added after your controllers makes
each request that uses a field of a controller build the complete list.

### Checking the whole schema

Since a request only builds what it uses, some errors do not show up on every request:

- An error in one controller or type, such as a return type that cannot be mapped, a misplaced directive or a description
  declared twice, shows up when the field or the type is used.
- Two classes producing the same GraphQL type name are not reported by requests that only use other types, and usually
  not by those that use one of the two.

Introspection of all the types reports both. So does `$schema->assertValid()`: call it in your tests or in your deployment
to check the whole schema.

A request naming a type that does not exist, in a variable, a fragment or `__type(name:)`, builds the whole schema before it
is answered, because a union or a generated interface has no name to look up until something that uses it is built. It is
therefore slow on a large schema, and fails on an error such as the two above.
