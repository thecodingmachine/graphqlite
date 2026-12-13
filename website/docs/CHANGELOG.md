---
id: changelog
title: Changelog
sidebar_label: Changelog
---

## Unreleased

### Breaking Changes

- A parameter with a default value is now nullable in GraphQL only when its PHP type accepts `null`:
  `int $limit = 25` is exposed as `limit: Int! = 25` instead of `limit: Int = 25`. This applies to the arguments
  of queries, mutations, subscriptions, `#[Field]` methods and the methods behind `#[SourceField]`, and to the
  fields built from `#[Factory]` and `#[Decorate]` parameters; `#[Input]` properties and directive arguments
  already worked this way. The argument stays optional, and a nullable variable (`$limit: Int`) may still be passed
  to it. An explicit `null`, which used to reach the resolver and fail with a `TypeError`, is now refused with a
  GraphQL error. **Migration**: clients that send `null` to such an argument must omit it instead. Schema comparison
  tools report the type change as breaking, and generated client types no longer allow `null` for these arguments.
  Declare the parameter nullable (`int|null $limit = 25`) wherever `null` must stay accepted. That includes a
  `#[Field]` method on a parent class or interface whose override declares the parameter nullable, since GraphQL
  requires both to have the same argument type. See
  [Nullability and default values](type-mapping.mdx#nullability-and-default-values).
  ([#856](https://github.com/thecodingmachine/graphqlite/issues/856)) @oojacoboo

### New Features

- Custom directives: declare a GraphQL directive as a PHP attribute class and apply it to types,
  fields, input types and input fields. Directive classes are discovered in the namespaces passed to
  `addNamespace()`, so there is nothing to register. Metadata directives are attached to the schema
  elements' `astNode`; behavioral directives can wrap resolvers or change the built types. The
  built-in `#[Deprecated]` and `#[OneOf]` attributes are now documented as well. Declaring a
  location GraphQLite cannot apply, or none, throws an `InvalidDirectiveException`. See
  [Directives](directives.md).
  ([#815](https://github.com/thecodingmachine/graphqlite/pull/815)) @michael-georgiadis
- Directives on enums and enum values: implement `EnumTypeDirective` or `EnumValueDirective` to
  declare a directive at the `ENUM` or `ENUM_VALUE` location. Their behavioral variants change the
  built enum type or a case's metadata. `#[Deprecated]` now works on enum cases too. A directive
  for another location placed on an enum or one of its cases throws an `InvalidDirectiveException`.
  See [Directives](directives.md).
  ([#857](https://github.com/thecodingmachine/graphqlite/pull/857)) @michael-georgiadis
- The `json_encode()` flags of the PSR-15 middleware response are configurable with
  `Psr15GraphQLMiddlewareBuilder::setJsonEncodeOptions()` or the `jsonEncodeOptions` argument of
  `WebonyxGraphqlMiddleware`. With `JSON_UNESCAPED_UNICODE`, accented characters and emoji are no longer
  escaped as `\uXXXX`. The default is unchanged.
  ([#731](https://github.com/thecodingmachine/graphqlite/issues/731))
- `SchemaFactory::devMode()` and `SchemaFactory::prodMode()` accept an optional boolean, so the mode can be picked
  from your configuration, e.g. `$factory->devMode($isDev)`. Without an argument they behave as before.
  ([#728](https://github.com/thecodingmachine/graphqlite/issues/728))

### Bug Fixes

- An explicit `null` that a PHP parameter or property can't hold is refused with "Argument '...' may be omitted
  but cannot be null" wherever the GraphQL type is nullable, instead of failing with a `TypeError` or an internal
  error: a `#[Field]` setter whose parameter has a default, a field of an `#[Input(update: true)]` type, an
  argument whose `#[Factory]` has no required parameters, and a null variable given to a field with a default
  inside an input object literal.
  ([#856](https://github.com/thecodingmachine/graphqlite/issues/856)) @oojacoboo
- A setter carrying `#[Field]` on an `#[Input]` class is not called when its field is omitted, so its default is
  never the GraphQL default: its field is optional by being nullable. One whose parameter is typed by its docblock
  (an array, or no native type) was required despite the default, and is now optional too; drop the default to
  keep it required. A type named with `#[UseInputType]` is published as written.
  ([#856](https://github.com/thecodingmachine/graphqlite/issues/856)) @oojacoboo
- GraphQLite loads again with `webonyx/graphql-php` 15.52.1 and later, which made webonyx's private class
  members protected. The private `$fields` property and `initializeFields()` method that `MutableObjectType`
  and `MutableInterfaceType` use for fields added by `#[ExtendType]` collided with those of webonyx's
  `ObjectType` and `InterfaceType`, and failed with "Access level to ...::$fields must be protected". They are
  renamed; a type's own fields and its added fields stay separate, as before.
  ([#855](https://github.com/thecodingmachine/graphqlite/issues/855)) @oojacoboo

## 8.4.0

### Breaking Changes

- `#[EnumValue]` now controls enum case exposure. Once any case of a `#[Type]`-mapped enum carries
  `#[EnumValue]`, the enum is in opt-in mode: only annotated cases are exposed and unannotated cases
  are hidden from the schema (mirroring `#[Field]`'s opt-in model on classes). A fully-unannotated
  mapped enum still exposes every case and emits a deprecation notice. **Migration**: any enum that
  intentionally left some cases unannotated (for example, for docblock-only descriptions) must now
  add `#[EnumValue]` to every case it wants exposed.
- Accessor prefixes are now stripped only on a camelCase boundary (the character after the prefix
  must be uppercase). Method names such as `getaway()`, `issue()`, `settings()` or `setup()` (a
  prefix followed by a lowercase letter) are no longer mis-stripped and keep their full name as the
  field name. **Migration**: if a `#[Field]`/`#[SourceField]` method relied on the old behavior (for
  example `issue()` exposing a field named `sue`), set an explicit field name with `#[Field(name:)]`
  or the source field's `name`.
- Description metadata is rendered as a Markdown list after a blank line, so the `#[Cost]` text in
  introspection and printed schemas changes from `Cost: complexity = ...` on its own line to the list item
  `- Cost: complexity = ...`. **Migration**: update anything that parses or snapshots field descriptions.
  ([#838](https://github.com/thecodingmachine/graphqlite/pull/838)) @oojacoboo
- An omitted input field typed `T|null|Undefined` without a PHP default now resolves to `Undefined::VALUE`
  instead of `null`, and no longer prints a `= null` default in the schema. A constructor parameter or
  property without a PHP default gets `Undefined::VALUE` too, instead of being left unset, unless the
  constructor already assigned the property. **Migration**: code that treated `null` as "not sent" for such
  a field should compare against `Undefined::VALUE`.
  ([#838](https://github.com/thecodingmachine/graphqlite/pull/838)) @oojacoboo

### New Features

- `#[EnumValue]` is now the per-case schema-exposure toggle, so internal enum cases can be kept out
  of the public schema by omitting the attribute.
  ([#826](https://github.com/thecodingmachine/graphqlite/pull/826))
- `SchemaFactory::stripFieldPrefixes(getters:, setters:)` configures the method-name prefixes
  stripped to derive field names and matched when resolving property accessors. Adding `has` to the
  getters exposes hassers such as `hasStock()` via `#[SourceField]`; the defaults (`get`/`is`, `set`)
  preserve the previous behavior.
  ([#827](https://github.com/thecodingmachine/graphqlite/pull/827), generalizing
  [#766](https://github.com/thecodingmachine/graphqlite/pull/766)) @oojacoboo @adynemo
- [#822 Accept PHP callables as `#[Security]` rules](https://github.com/thecodingmachine/graphqlite/pull/822)
  @oojacoboo, alongside the existing expression form, with access to the field context and custom
  refusal messages.
- Arguments and input fields typed `T|Undefined` now say in their GraphQL description that they may be
  omitted and whether null is accepted ("May be omitted; null is not accepted." or "May be omitted; null is
  accepted."), since GraphQL types can't express it. Disable with
  `SchemaFactory::setUndefinedDescriptionsEnabled(false)`.
  ([#838](https://github.com/thecodingmachine/graphqlite/pull/838)) @oojacoboo
- Field and input field middlewares add description metadata as list items with
  `withAddedDescriptionItem()`. `QueryFieldDescriptor::withAddedDescriptionLines()` is deprecated in favor of
  it.
  ([#838](https://github.com/thecodingmachine/graphqlite/pull/838)) @oojacoboo
- Supports `phpdocumentor/reflection-docblock` 6 and `phpdocumentor/type-resolver` 2 alongside 5 and 1, so GraphQLite
  installs next to packages that already require them. Generic iterables such as `\ArrayObject<int, User>` map to
  lists with both type-resolver versions. @timtheisinger

### Bug Fixes

- [#819 Fix undefined array input type](https://github.com/thecodingmachine/graphqlite/pull/819)
  @michael-georgiadis
- An explicit `null` sent for an argument or input field typed `T|Undefined` (without `null`) is now
  refused with a client error naming it, instead of failing with a `TypeError`.
  ([#838](https://github.com/thecodingmachine/graphqlite/pull/838)) @oojacoboo
- [#793](https://github.com/thecodingmachine/graphqlite/pull/793) Argument `@param` descriptions no longer
  reach the schema when `SchemaFactory::setDocblockDescriptionsEnabled(false)` is set.
  ([#838](https://github.com/thecodingmachine/graphqlite/pull/838)) @oojacoboo
- `Psr15GraphQLMiddlewareBuilder::limitQueryComplexity()` no longer turns invalid variables into a single joined
  error without locations. GraphQLite now requires `webonyx/graphql-php` 15.38.3, whose `QueryComplexity` rule
  reports each invalid variable with its own located error.
  ([#839](https://github.com/thecodingmachine/graphqlite/pull/839)) @oojacoboo
- A `#[Prefetch]` field selected twice on the same object with different arguments (two aliases) no longer
  returns the first alias's prefetch result for both. `PrefetchBuffer` stores results per source and argument
  set; its result methods take the arguments and `ResolveInfo` as optional trailing parameters. @oojacoboo

## >8.0.0

**For all future changelog details, refer to the [Releases](https://github.com/thecodingmachine/graphqlite/releases).
This CHANGELOG.md will no longer be independently maintained.**

## 8.0.0

### Breaking Changes

- [#677 Drops support for Doctrine annotations](https://github.com/thecodingmachine/graphqlite/pull/677) @fogrye

### Improvements

- [#668 Adds working examples to docs](https://github.com/thecodingmachine/graphqlite/pull/668) @shish
- [#698 Performance optimizations and caching in development environments (`devMode()`)](https://github.com/thecodingmachine/graphqlite/pull/698) @oprypkhantc]

### Bug Fixes

- [#702 Fix prefetching for nested fields](https://github.com/thecodingmachine/graphqlite/pull/702) @sudevva

### Minor Changes

- [#695 Removes dependecy to unmaintained thecodingmachine/cache-utils dependency](https://github.com/thecodingmachine/graphqlite/pull/695) @xyng
- [#712 Caching improvements with use of multiple ClassFinders](https://github.com/thecodingmachine/graphqlite/pull/712) @andrew-demb

## 7.1.0

### Breaking Changes

- #698 Removes some methods and classes, namely:
  - Deprecated `SchemaFactory::addControllerNamespace()` and `SchemaFactory::addTypeNamespace()` in favor of `SchemaFactory::addNamespace()`
  - Deprecated `SchemaFactory::setGlobTTL()` in favor of `SchemaFactory::devMode()` and `SchemaFactory::prodMode()`
  - Removed `FactoryContext::get*TTL()` and `RootTypeMapperFactoryContext::get*TTL()` as GraphQLite no longer uses TTLs to invalidate caches
  - Removed `StaticClassListTypeMapper` in favor of `ClassFinderTypeMapper` used with `StaticClassFinder`
  - Renamed `GlobTypeMapper` to `ClassFinderTypeMapper`
  - Renamed `SchemaFactory::setClassBoundCacheContractFactory()` to `SchemaFactory::setClassBoundCache()`,
    `FactoryContext::getClassBoundCacheContractFactory()` to `FactoryContext::getClassBoundCache()` and changed their signatures
  - Removed `RootTypeMapperFactoryContext::getTypeNamespaces()` in favor of `RootTypeMapperFactoryContext::getClassFinder()`

### Improvements

- #698 Performance optimizations and caching in development environments (`devMode()`). @oprypkhantc

## 7.0.0

### Breaking Changes

- #664 Replaces [thecodingmachine/class-explorer](https://github.com/thecodingmachine/class-explorer) with [kcs/class-finder](https://github.com/alekitto/class-finder) resulting in the `SchemaFactory::setClassNameMapper` being renamed to `SchemaFactory::setFinder`.  This now expects an instance of `Kcs\ClassFinder\Finder` instead of `Kcs\ClassFinder\Finder\FinderInterface`. @fogrye

### New Features

- #649 Adds support for `subscription` operations. @oojacoboo
- #612 Automatic query complexity analysis. @oprypkhantc
- #611 Automatic persisted queries. @oprypkhantc

### Improvements

- #658 Improves on prefetching for nested fields. @grynchuk
- #646 Improves exception handling during schema parsing. @fogrye
- #636 Allows the use of middleware on construtor params/fields. @oprypkhantc
- #623 Improves support for description arguments on types/fields. @downace
- #628 Properly handles `@param` annotations for generics support on field annotated constructor arguments. @oojacoboo
- #584 Immutability improvements across the codebase. @oprypkhantc
- #588 Prefetch improvements. @oprpkhantc
- #606 Adds support for phpdoc descriptions and deprecation annotations on native enums. @mdoelker
- Thanks to @shish, @cvergne and @mshapovalov for updating the docs!

### Minor Changes

- #639 Added support for Symfony 7. @janatjak


## 6.2.3

Adds support for `Psr\Container` 1.1 with #601

## 6.2.2

This is a very simple release.  We support Doctrine annotation 1.x and we've deprecated `SchemaFactory::setDoctrineAnnotationReader` in favor of native PHP attributes.

## 6.2.1

- Added support for new `Void` return types, allowing use of `void` from operation resolvers. #574
- Improvements with authorization middleware #571
- Updated vendor dependencies: #580 #558

## 6.2.0

Lots of little nuggets in this release!  We're now targeting PHP ^8.1 and have testing on 8.2.

- Better support for union types and enums: #530, #535, #561, #570
- Various bug and interface fixes: #532, #575, #564
- GraphQL v15 required: #542
- Lots of codebase improvements, more strict typing: #548

A special thanks to @rusted-love and @oprypkhantc for their contributions.

## 6.1.0

A shoutout to @bladl for his work on this release, improving the code for better typing and PHP 8.0 syntax updates!

### Breaking Changes

- #518 PSR-11 support now requires version 2
- #508 Due to some of the code improvements, additional typing has been added to some interfaces/classes.  For instance, `RootTypeMapperInterface::toGraphQLOutputType` and `RootTypeMapperInterface::toGraphQLInputType` now have the following signatures:

```php
    /**
     * @param (OutputType&GraphQLType)|null $subType
     *
     * @return OutputType&GraphQLType
     */
    public function toGraphQLOutputType(
        Type $type,
        OutputType|null $subType,
        ReflectionMethod|ReflectionProperty $reflector,
        DocBlock $docBlockObj
    ): OutputType;

    /**
     * @param (InputType&GraphQLType)|null $subType
     *
     * @return InputType&GraphQLType
     */
    public function toGraphQLInputType(
        Type $type,
        InputType|null $subType,
        string $argumentName,
        ReflectionMethod|ReflectionProperty $reflector,
        DocBlock $docBlockObj
    ): InputType;
```

### Improvements

- #510
- #508

## 5.0.0

### Dependencies

- Upgraded to using version 14.9 of [webonyx/graphql-php](https://github.com/webonyx/graphql-php)

## 4.3.0

### Breaking change

- The method `setAnnotationCacheDir($directory)` has been removed from the `SchemaFactory`.  The annotation
  cache will use your `Psr\SimpleCache\CacheInterface` compliant cache handler set through the `SchemaFactory`
  constructor.

### Minor changes

- Removed dependency for doctrine/cache and unified some of the cache layers following a PSR interface.
- Cleaned up some of the documentation in an attempt to get things accurate with versioned releases.

## 4.2.0

### Breaking change

The method signature for `toGraphQLOutputType` and `toGraphQLInputType` have been changed to the following:

```php
/**
 * @param \ReflectionMethod|\ReflectionProperty $reflector
 */
public function toGraphQLOutputType(Type $type, ?OutputType $subType, $reflector, DocBlock $docBlockObj): OutputType;

/**
 * @param \ReflectionMethod|\ReflectionProperty $reflector
 */
public function toGraphQLInputType(Type $type, ?InputType $subType, string $argumentName, $reflector, DocBlock $docBlockObj): InputType;
```

### New features

- [@Input](attributes-reference.md#input) annotation is introduced as an alternative to `#[Factory]`. Now GraphQL input type can be created in the same manner as `#[Type]` in combination with `#[Field]` - [example](input-types.mdx#input-attribute).
- New attributes has been added to [@Field](attributes-reference.md#field) annotation: `for`, `inputType` and `description`.
- The following annotations now can be applied to class properties directly: `#[Field]`, `#[Logged]`, `#[Right]`, `@FailWith`, `@HideIfUnauthorized` and `#[Security]`.

## 4.1.0

### Breaking change

There is one breaking change introduced in the minor version (this was important to allow PHP 8 compatibility).

- The **ecodev/graphql-upload** package (used to get support for file uploads in GraphQL input types) is now a "recommended" dependency only.
  If you are using GraphQL file uploads, you need to add `ecodev/graphql-upload` to your `composer.json`.

### New features

- All annotations can now be accessed as PHP 8 attributes
- The `@deprecated` annotation in your PHP code translates into deprecated fields in your GraphQL schema
- You can now specify the GraphQL name of the Enum types you define
- Added the possibility to inject pure Webonyx objects in GraphQLite schema

### Minor changes

- Migrated from `zend/diactoros` to `laminas/diactoros`
- Making the annotation cache directory configurable

### Miscellaneous

- Migrated from Travis to Github actions

## 4.0.0

This is a complete refactoring from 3.x. While existing annotations are kept compatible, the internals have completely
changed.

### New features

- You can directly [annotate a PHP interface with `#[Type]` to make it a GraphQL interface](inheritance-interfaces.mdx#mapping-interfaces)
- You can autowire services in resolvers, thanks to the new `@Autowire` annotation
- Added [user input validation](validation.mdx) (using the Symfony Validator or the Laravel validator or a custom `#[Assertion]` annotation
- Improved security handling:
  - Unauthorized access to fields can now generate GraphQL errors (rather that schema errors in GraphQLite v3)
  - Added fine-grained security using the `#[Security]` annotation. A field can now be [marked accessible or not depending on the context](fine-grained-security.mdx).
    For instance, you can restrict access to the field "viewsCount" of the type `BlogPost` only for post that the current user wrote.
  - You can now inject the current logged user in any query / mutation / field using the `#[InjectUser]` annotation
- Performance:
  - You can inject the [Webonyx query plan in a parameter from a resolver](query-plan.mdx)
  - You can use the [dataloader pattern to improve performance drastically via the "prefetchMethod" attribute](prefetch-method.mdx)
- Customizable error handling has been added:
  - You can throw [many errors in one exception](error-handling.mdx#many-errors-for-one-exception) with `TheCodingMachine\GraphQLite\Exceptions\GraphQLAggregateException`
- You can force input types using `@UseInputType(for="$id", inputType="ID!")`
- You can extend an input types (just like you could extend an output type in v3) using [the new `#[Decorate]` annotation](extend-input-type.mdx)
- In a factory, you can [exclude some optional parameters from the GraphQL schema](input-types#ignoring-some-parameters)

Many extension points have been added

- Added a "root type mapper" (useful to map scalar types to PHP types or to add custom annotations related to resolvers)
- Added ["field middlewares"](field-middlewares.md) (useful to add middleware that modify the way GraphQL fields are handled)
- Added a ["parameter type mapper"](argument-resolving.md) (useful to add customize parameter resolution or add custom annotations related to parameters)

New framework specific features:

### Symfony

- The Symfony bundle now provides a "login" and a "logout" mutation (and also a "me" query)

### Laravel

- [Native integration with the Laravel paginator](laravel-package-advanced.mdx#support-for-pagination) has been added

### Internals

- The `FieldsBuilder` class has been split in many different services (`FieldsBuilder`, `TypeHandler`, and a
  chain of *root type mappers*)
- The `FieldsBuilderFactory` class has been completely removed.
- Overall, there is not much in common internally between 4.x and 3.x. 4.x is much more flexible with many more hook points
  than 3.x. Try it out!
