<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use GraphQL\Type\SchemaConfig;
use Kcs\ClassFinder\FileFinder\CachedFileFinder;
use Kcs\ClassFinder\FileFinder\DefaultFileFinder;
use Kcs\ClassFinder\Finder\ComposerFinder;
use Kcs\ClassFinder\Finder\FinderInterface;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\Psr16Adapter;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use TheCodingMachine\GraphQLite\Cache\ClassBoundCache;
use TheCodingMachine\GraphQLite\Cache\FilesSnapshot;
use TheCodingMachine\GraphQLite\Cache\ModificationTimes;
use TheCodingMachine\GraphQLite\Cache\SnapshotClassBoundCache;
use TheCodingMachine\GraphQLite\Directives\DirectiveAstBuilder;
use TheCodingMachine\GraphQLite\Directives\DirectiveRegistry;
use TheCodingMachine\GraphQLite\Directives\Discovery\DirectiveClassFinder;
use TheCodingMachine\GraphQLite\Discovery\Cache\HardClassFinderComputedCache;
use TheCodingMachine\GraphQLite\Discovery\Cache\SnapshotClassFinderComputedCache;
use TheCodingMachine\GraphQLite\Discovery\ClassFinder;
use TheCodingMachine\GraphQLite\Discovery\KcsClassFinder;
use TheCodingMachine\GraphQLite\Discovery\SnapshotFileFinder;
use TheCodingMachine\GraphQLite\Discovery\StaticClassFinder;
use TheCodingMachine\GraphQLite\Mappers\ClassFinderTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\CompositeTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Parameters\ContainerParameterHandler;
use TheCodingMachine\GraphQLite\Mappers\Parameters\InjectUserParameterHandler;
use TheCodingMachine\GraphQLite\Mappers\Parameters\ParameterMiddlewareInterface;
use TheCodingMachine\GraphQLite\Mappers\Parameters\ParameterMiddlewarePipe;
use TheCodingMachine\GraphQLite\Mappers\Parameters\PrefetchParameterMiddleware;
use TheCodingMachine\GraphQLite\Mappers\Parameters\ResolveInfoParameterHandler;
use TheCodingMachine\GraphQLite\Mappers\PorpaginasTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\RecursiveTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\BaseTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\ClosureTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\CompoundTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\EnumTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\FinalRootTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\IteratorTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\LastDelegatingTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\NullableTypeMapperAdapter;
use TheCodingMachine\GraphQLite\Mappers\Root\RootTypeMapperFactoryContext;
use TheCodingMachine\GraphQLite\Mappers\Root\RootTypeMapperFactoryInterface;
use TheCodingMachine\GraphQLite\Mappers\Root\UndefinedTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\Root\VoidTypeMapper;
use TheCodingMachine\GraphQLite\Mappers\TypeMapperFactoryInterface;
use TheCodingMachine\GraphQLite\Mappers\TypeMapperInterface;
use TheCodingMachine\GraphQLite\Middlewares\AuthorizationFieldMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\AuthorizationInputFieldMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\CostFieldMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\DirectiveFieldMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\DirectiveInputFieldMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\DirectiveInputObjectTypeMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\DirectiveObjectTypeMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\FieldMiddlewareInterface;
use TheCodingMachine\GraphQLite\Middlewares\FieldMiddlewarePipe;
use TheCodingMachine\GraphQLite\Middlewares\InputFieldMiddlewareInterface;
use TheCodingMachine\GraphQLite\Middlewares\InputFieldMiddlewarePipe;
use TheCodingMachine\GraphQLite\Middlewares\InputObjectTypeMiddlewarePipe;
use TheCodingMachine\GraphQLite\Middlewares\ObjectTypeMiddlewarePipe;
use TheCodingMachine\GraphQLite\Middlewares\SecurityFieldMiddleware;
use TheCodingMachine\GraphQLite\Middlewares\SecurityInputFieldMiddleware;
use TheCodingMachine\GraphQLite\Reflection\DocBlock\CachedDocBlockFactory;
use TheCodingMachine\GraphQLite\Reflection\DocBlock\PhpDocumentorDocBlockFactory;
use TheCodingMachine\GraphQLite\Security\AuthenticationServiceInterface;
use TheCodingMachine\GraphQLite\Security\AuthorizationServiceInterface;
use TheCodingMachine\GraphQLite\Security\FailAuthenticationService;
use TheCodingMachine\GraphQLite\Security\FailAuthorizationService;
use TheCodingMachine\GraphQLite\Security\SecurityExpressionLanguageProvider;
use TheCodingMachine\GraphQLite\Types\ArgumentResolver;
use TheCodingMachine\GraphQLite\Types\InputTypeValidatorInterface;
use TheCodingMachine\GraphQLite\Types\TypeResolver;
use TheCodingMachine\GraphQLite\Utils\DescriptionResolver;
use TheCodingMachine\GraphQLite\Utils\FieldAccessorPrefixes;
use TheCodingMachine\GraphQLite\Utils\NamespacedCache;

use function array_reverse;
use function array_walk_recursive;
use function assert;
use function implode;
use function is_object;
use function md5;
use function preg_replace;
use function serialize;
use function str_contains;
use function substr;
use function trigger_error;

use const E_USER_DEPRECATED;

/**
 * A class to help getting started with GraphQLite.
 * It is in charge of creating a schema with most sensible defaults.
 */
class SchemaFactory
{
    /** @var array<int,string> */
    private array $namespaces = [];

    /** @var QueryProviderInterface[] */
    private array $queryProviders = [];

    /** @var QueryProviderFactoryInterface[] */
    private array $queryProviderFactories = [];

    /** @var RootTypeMapperFactoryInterface[] */
    private array $rootTypeMapperFactories = [];

    /** @var TypeMapperInterface[] */
    private array $typeMappers = [];

    /** @var TypeMapperFactoryInterface[] */
    private array $typeMapperFactories = [];

    /** @var ParameterMiddlewareInterface[] */
    private array $parameterMiddlewares = [];

    private AuthenticationServiceInterface|null $authenticationService = null;

    private AuthorizationServiceInterface|null $authorizationService = null;

    private InputTypeValidatorInterface|null $inputTypeValidator = null;

    private NamingStrategyInterface|null $namingStrategy = null;

    private FieldAccessorPrefixes|null $fieldAccessorPrefixes = null;

    private ClassFinder|FinderInterface|null $finder = null;

    private SchemaConfig|null $schemaConfig = null;

    private bool $devMode = true;

    /**
     * When true (default), docblock summaries are used as a fallback description for any schema
     * element whose attribute did not specify an explicit description. When false, only explicit
     * descriptions populate the schema, preventing internal developer docblocks from leaking to
     * public API consumers.
     */
    private bool $useDocblockDescriptions = true;

    /** When true (default), arguments and input fields typed `T|Undefined` say in their description whether null is accepted */
    private bool $useUndefinedDescriptions = true;

    /** @var array<int, FieldMiddlewareInterface> */
    private array $fieldMiddlewares = [];

    /** @var array<int, InputFieldMiddlewareInterface> */
    private array $inputFieldMiddlewares = [];

    private ExpressionLanguage|null $expressionLanguage = null;

    private string $cacheNamespace;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ContainerInterface $container,
        private ClassBoundCache|null $classBoundCache = null,
    ) {
        $this->cacheNamespace = substr(md5(InstalledVersions::getVersion('thecodingmachine/graphqlite') ?? ''), 0, 8);
    }

    /**
     * Registers a namespace that can contain GraphQL controllers.
     *
     * @deprecated Using SchemaFactory::addControllerNamespace() is deprecated in favor of SchemaFactory::addNamespace()
     */
    public function addControllerNamespace(string $namespace): self
    {
        trigger_error(
            'Using SchemaFactory::addControllerNamespace() is deprecated in favor of SchemaFactory::addNamespace().',
            E_USER_DEPRECATED,
        );

        return $this->addNamespace($namespace);
    }

    /**
     * Registers a namespace that can contain GraphQL types.
     *
     * @deprecated Using SchemaFactory::addTypeNamespace() is deprecated in favor of SchemaFactory::addNamespace()
     */
    public function addTypeNamespace(string $namespace): self
    {
        trigger_error(
            'Using SchemaFactory::addTypeNamespace() is deprecated in favor of SchemaFactory::addNamespace().',
            E_USER_DEPRECATED,
        );

        return $this->addNamespace($namespace);
    }

    /**
     * Registers a namespace that can contain GraphQL types or controllers.
     */
    public function addNamespace(string $namespace): self
    {
        $this->namespaces[] = $namespace;

        return $this;
    }

    /**
     * Registers a query provider.
     */
    public function addQueryProvider(QueryProviderInterface $queryProvider): self
    {
        $this->queryProviders[] = $queryProvider;

        return $this;
    }

    /**
     * Registers a query provider factory.
     */
    public function addQueryProviderFactory(QueryProviderFactoryInterface $queryProviderFactory): self
    {
        $this->queryProviderFactories[] = $queryProviderFactory;

        return $this;
    }

    /**
     * Registers a root type mapper factory.
     */
    public function addRootTypeMapperFactory(RootTypeMapperFactoryInterface $rootTypeMapperFactory): self
    {
        $this->rootTypeMapperFactories[] = $rootTypeMapperFactory;

        return $this;
    }

    /**
     * Registers a type mapper.
     */
    public function addTypeMapper(TypeMapperInterface $typeMapper): self
    {
        $this->typeMappers[] = $typeMapper;

        return $this;
    }

    /**
     * Registers a type mapper factory.
     */
    public function addTypeMapperFactory(TypeMapperFactoryInterface $typeMapperFactory): self
    {
        $this->typeMapperFactories[] = $typeMapperFactory;

        return $this;
    }

    /**
     * Registers a parameter middleware.
     */
    public function addParameterMiddleware(ParameterMiddlewareInterface $parameterMiddleware): self
    {
        $this->parameterMiddlewares[] = $parameterMiddleware;

        return $this;
    }

    public function setAuthenticationService(AuthenticationServiceInterface $authenticationService): self
    {
        $this->authenticationService = $authenticationService;

        return $this;
    }

    public function setAuthorizationService(AuthorizationServiceInterface $authorizationService): self
    {
        $this->authorizationService = $authorizationService;

        return $this;
    }

    public function setInputTypeValidator(InputTypeValidatorInterface|null $inputTypeValidator): self
    {
        $this->inputTypeValidator = $inputTypeValidator;

        return $this;
    }

    public function setNamingStrategy(NamingStrategyInterface $namingStrategy): self
    {
        $this->namingStrategy = $namingStrategy;

        return $this;
    }

    /**
     * Configures the method-name prefixes stripped to derive field names and matched when resolving
     * property accessors. Getter prefixes map read methods to output fields; setter prefixes map
     * write methods to input fields. A prefix is only stripped on a camelCase boundary, so
     * "isEnabled" becomes "enabled" while "issue" is left untouched. The defaults preserve
     * GraphQLite's historical behavior.
     *
     * @param list<string> $getters
     * @param list<string> $setters
     */
    public function stripFieldPrefixes(array $getters = ['get', 'is'], array $setters = ['set']): self
    {
        $this->fieldAccessorPrefixes = new FieldAccessorPrefixes($getters, $setters);

        return $this;
    }

    public function setSchemaConfig(SchemaConfig $schemaConfig): self
    {
        $this->schemaConfig = $schemaConfig;

        return $this;
    }

    public function setFinder(ClassFinder|FinderInterface $finder): self
    {
        $this->finder = $finder;

        return $this;
    }

    /** @deprecated setGlobTTL(null) or setGlobTTL(0) is equivalent to prodMode(), and any other values are equivalent to devMode() */
    public function setGlobTTL(int|null $globTTL): self
    {
        trigger_error(
            'Using SchemaFactory::setGlobTTL() is deprecated in favor of SchemaFactory::devMode() and SchemaFactory::prodMode().',
            E_USER_DEPRECATED,
        );

        return $globTTL ? $this->devMode() : $this->prodMode();
    }

    /**
     * Set a custom class bound cache. By default in dev mode it looks at file modification times.
     */
    public function setClassBoundCache(ClassBoundCache|null $classBoundCache): self
    {
        $this->classBoundCache = $classBoundCache;

        return $this;
    }

    /**
     * Sets GraphQLite in "prod" mode (cache settings optimized for best performance).
     * Passing `false` switches to "dev" mode instead, e.g. `->prodMode($isProd)`.
     */
    public function prodMode(bool $enabled = true): self
    {
        $this->devMode = ! $enabled;

        return $this;
    }

    /**
     * Sets GraphQLite in "dev" mode (this is the default mode: cache settings optimized for best developer experience).
     * Passing `false` switches to "prod" mode instead, e.g. `->devMode($isDev)`.
     */
    public function devMode(bool $enabled = true): self
    {
        $this->devMode = $enabled;

        return $this;
    }

    /**
     * Controls whether docblock summaries are used as a fallback description for schema elements
     * whose attributes did not provide an explicit `description` argument.
     *
     * Enabled by default for backwards compatibility. Disable this to ensure only explicit
     * descriptions populate the GraphQL schema, preventing internal developer docblocks
     * (implementation notes, @see references, reminders) from leaking to API consumers.
     */
    public function setDocblockDescriptionsEnabled(bool $enabled): self
    {
        $this->useDocblockDescriptions = $enabled;

        return $this;
    }

    /**
     * Controls whether arguments and input fields whose PHP type contains `Undefined` list an item after their
     * description: "May be omitted; null is accepted." or "May be omitted; null is not accepted."
     *
     * GraphQL types can't express "optional but not nullable", and applied directives aren't exposed by
     * introspection, so the description is the only place every client sees it. Enabled by default.
     */
    public function setUndefinedDescriptionsEnabled(bool $enabled): self
    {
        $this->useUndefinedDescriptions = $enabled;

        return $this;
    }

    /**
     * Registers a field middleware (used to parse custom annotations that modify the GraphQLite behaviour in Fields/Queries/Mutations.
     */
    public function addFieldMiddleware(FieldMiddlewareInterface $fieldMiddleware): self
    {
        $this->fieldMiddlewares[] = $fieldMiddleware;

        return $this;
    }

    /**
     * Registers a input field middleware (used to parse custom annotations that modify the GraphQLite behaviour in Fields/Queries/Mutations.
     */
    public function addInputFieldMiddleware(InputFieldMiddlewareInterface $inputFieldMiddleware): self
    {
        $this->inputFieldMiddlewares[] = $inputFieldMiddleware;

        return $this;
    }

    /**
     * Sets a custom expression language to use.
     * ExpressionLanguage is used to evaluate expressions in the "Security" tag.
     */
    public function setExpressionLanguage(ExpressionLanguage $expressionLanguage): self
    {
        $this->expressionLanguage = $expressionLanguage;

        return $this;
    }

    public function createSchema(): Schema
    {
        $symfonyCache = new Psr16Adapter($this->cache, $this->cacheNamespace);
        $annotationReader = new AnnotationReader();
        $authenticationService = $this->authenticationService ?: new FailAuthenticationService();
        $authorizationService = $this->authorizationService ?: new FailAuthorizationService();
        $typeResolver = new TypeResolver();
        $namespacedCache = new NamespacedCache($this->cache);
        $modificationTimes = new ModificationTimes();
        $classBoundCache = $this->classBoundCache ?: new SnapshotClassBoundCache(
            $this->cache,
            $this->devMode
                ? static fn (ReflectionClass $class, bool $withInheritance) => FilesSnapshot::forClass($class, $withInheritance, $modificationTimes)
                : FilesSnapshot::alwaysUnchanged(...),
            $modificationTimes,
        );
        $docBlockFactory = new CachedDocBlockFactory(
            $classBoundCache,
            PhpDocumentorDocBlockFactory::default(),
        );
        $descriptionResolver = new DescriptionResolver($this->useDocblockDescriptions, $this->useUndefinedDescriptions);
        $fieldAccessorPrefixes = $this->fieldAccessorPrefixes ?? new FieldAccessorPrefixes();
        $namingStrategy = $this->namingStrategy ?: new NamingStrategy($fieldAccessorPrefixes);
        $typeRegistry = new TypeRegistry();
        $classFinder = $this->createClassFinder($modificationTimes);
        $classFinderComputedCache = $this->devMode ?
            new SnapshotClassFinderComputedCache($this->cache, $modificationTimes) :
            new HardClassFinderComputedCache($this->cache);

        $expressionLanguage = $this->expressionLanguage ?: new ExpressionLanguage($symfonyCache);
        $expressionLanguage->registerProvider(new SecurityExpressionLanguageProvider());

        $callableResolver = new CallableResolver($this->container);

        $directiveRegistry = new DirectiveRegistry(
            $annotationReader,
            new DirectiveClassFinder($classFinder, $classFinderComputedCache),
        );
        $directiveRegistry->discover();

        $directiveAstBuilder = new DirectiveAstBuilder($directiveRegistry);

        $fieldMiddlewarePipe = new FieldMiddlewarePipe();
        foreach ($this->fieldMiddlewares as $fieldMiddleware) {
            $fieldMiddlewarePipe->pipe($fieldMiddleware);
        }
        // TODO: add a logger to the SchemaFactory and make use of it everywhere (and most particularly in SecurityFieldMiddleware)
        $fieldMiddlewarePipe->pipe(new SecurityFieldMiddleware($expressionLanguage, $authenticationService, $authorizationService, $callableResolver));
        $fieldMiddlewarePipe->pipe(new AuthorizationFieldMiddleware($authenticationService, $authorizationService));
        $fieldMiddlewarePipe->pipe(new CostFieldMiddleware());
        $fieldMiddlewarePipe->pipe(new DirectiveFieldMiddleware($directiveAstBuilder));

        $inputFieldMiddlewarePipe = new InputFieldMiddlewarePipe();
        foreach ($this->inputFieldMiddlewares as $inputFieldMiddleware) {
            $inputFieldMiddlewarePipe->pipe($inputFieldMiddleware);
        }
        // TODO: add a logger to the SchemaFactory and make use of it everywhere (and most particularly in SecurityInputFieldMiddleware)
        $inputFieldMiddlewarePipe->pipe(new SecurityInputFieldMiddleware($expressionLanguage, $authenticationService, $authorizationService, $callableResolver));
        $inputFieldMiddlewarePipe->pipe(new AuthorizationInputFieldMiddleware($authenticationService, $authorizationService));
        $inputFieldMiddlewarePipe->pipe(new DirectiveInputFieldMiddleware($directiveAstBuilder));

        $objectTypeMiddlewarePipe = new ObjectTypeMiddlewarePipe();
        $objectTypeMiddlewarePipe->pipe(new DirectiveObjectTypeMiddleware($directiveAstBuilder));

        $inputObjectTypeMiddlewarePipe = new InputObjectTypeMiddlewarePipe();
        $inputObjectTypeMiddlewarePipe->pipe(new DirectiveInputObjectTypeMiddleware($directiveAstBuilder));

        $compositeTypeMapper = new CompositeTypeMapper();
        $recursiveTypeMapper = new RecursiveTypeMapper($compositeTypeMapper, $namingStrategy, $namespacedCache, $typeRegistry, $annotationReader);

        $lastTopRootTypeMapper = new LastDelegatingTypeMapper();
        $topRootTypeMapper = new NullableTypeMapperAdapter($lastTopRootTypeMapper);
        $topRootTypeMapper = new UndefinedTypeMapper($topRootTypeMapper);
        $topRootTypeMapper = new VoidTypeMapper($topRootTypeMapper);
        $topRootTypeMapper = new ClosureTypeMapper($topRootTypeMapper, $lastTopRootTypeMapper);

        $errorRootTypeMapper = new FinalRootTypeMapper($recursiveTypeMapper);
        $rootTypeMapper = new BaseTypeMapper($errorRootTypeMapper, $recursiveTypeMapper, $topRootTypeMapper);
        $rootTypeMapper = new EnumTypeMapper($rootTypeMapper, $annotationReader, $docBlockFactory, $classFinder, $classFinderComputedCache, $descriptionResolver, $directiveRegistry, $directiveAstBuilder);

        if (! empty($this->rootTypeMapperFactories)) {
            $rootSchemaFactoryContext = new RootTypeMapperFactoryContext(
                $annotationReader,
                $typeResolver,
                $namingStrategy,
                $typeRegistry,
                $recursiveTypeMapper,
                $this->container,
                $namespacedCache,
                classFinder: $classFinder,
                classFinderComputedCache: $classFinderComputedCache,
                classBoundCache: $classBoundCache,
            );

            $reversedRootTypeMapperFactories = array_reverse($this->rootTypeMapperFactories);
            foreach ($reversedRootTypeMapperFactories as $rootTypeMapperFactory) {
                $rootTypeMapper = $rootTypeMapperFactory->create($rootTypeMapper, $rootSchemaFactoryContext);
            }
        }

        $rootTypeMapper = new CompoundTypeMapper($rootTypeMapper, $topRootTypeMapper, $namingStrategy, $typeRegistry, $recursiveTypeMapper);
        $rootTypeMapper = new IteratorTypeMapper($rootTypeMapper, $topRootTypeMapper);

        $lastTopRootTypeMapper->setNext($rootTypeMapper);

        $argumentResolver = new ArgumentResolver();
        $parameterMiddlewarePipe = new ParameterMiddlewarePipe();

        $fieldsBuilder = new FieldsBuilder(
            $annotationReader,
            $recursiveTypeMapper,
            $argumentResolver,
            $typeResolver,
            $docBlockFactory,
            $namingStrategy,
            $topRootTypeMapper,
            $parameterMiddlewarePipe,
            $fieldMiddlewarePipe,
            $inputFieldMiddlewarePipe,
            $descriptionResolver,
            $fieldAccessorPrefixes,
        );
        $parameterizedCallableResolver = new ParameterizedCallableResolver($fieldsBuilder, $callableResolver);

        foreach ($this->parameterMiddlewares as $parameterMapper) {
            $parameterMiddlewarePipe->pipe($parameterMapper);
        }
        $parameterMiddlewarePipe->pipe(new ResolveInfoParameterHandler());
        $parameterMiddlewarePipe->pipe(new PrefetchParameterMiddleware($parameterizedCallableResolver));
        $parameterMiddlewarePipe->pipe(new ContainerParameterHandler($this->container));
        $parameterMiddlewarePipe->pipe(new InjectUserParameterHandler($authenticationService));

        $typeGenerator = new TypeGenerator($annotationReader, $namingStrategy, $typeRegistry, $this->container, $recursiveTypeMapper, $fieldsBuilder, $docBlockFactory, $descriptionResolver, $objectTypeMiddlewarePipe, $directiveRegistry);
        $inputTypeUtils = new InputTypeUtils($annotationReader, $namingStrategy);
        $inputTypeGenerator = new InputTypeGenerator($inputTypeUtils, $fieldsBuilder, $this->inputTypeValidator, $annotationReader, $docBlockFactory, $descriptionResolver, $inputObjectTypeMiddlewarePipe, $directiveRegistry);

        if ($this->namespaces) {
            $compositeTypeMapper->addTypeMapper(new ClassFinderTypeMapper(
                $classFinder,
                $typeGenerator,
                $inputTypeGenerator,
                $inputTypeUtils,
                $this->container,
                $annotationReader,
                $namingStrategy,
                $recursiveTypeMapper,
                $classFinderComputedCache,
            ));
        }

        if (! empty($this->typeMapperFactories) || ! empty($this->queryProviderFactories)) {
            $context = new FactoryContext(
                $annotationReader,
                $typeResolver,
                $namingStrategy,
                $typeRegistry,
                $fieldsBuilder,
                $typeGenerator,
                $inputTypeGenerator,
                $recursiveTypeMapper,
                $this->container,
                $namespacedCache,
                $this->inputTypeValidator,
                classFinder: $classFinder,
                classFinderComputedCache:  $classFinderComputedCache,
                classBoundCache: $classBoundCache,
            );
        }

        foreach ($this->typeMapperFactories as $typeMapperFactory) {
            $this->typeMappers[] = $typeMapperFactory->create($context);
        }

        if (empty($this->namespaces) && empty($this->typeMappers)) {
            throw new GraphQLRuntimeException('Cannot create schema: no namespace for types found (You must call the SchemaFactory::addNamespace() at least once).');
        }

        foreach ($this->typeMappers as $typeMapper) {
            $compositeTypeMapper->addTypeMapper($typeMapper);
        }

        $compositeTypeMapper->addTypeMapper(new PorpaginasTypeMapper($recursiveTypeMapper));

        $queryProviders = [];

        if ($this->namespaces) {
            $queryProviders[] = new GlobControllerQueryProvider(
                $fieldsBuilder,
                $this->container,
                $annotationReader,
                $classFinder,
                $classFinderComputedCache,
            );
        }

        foreach ($this->queryProviders as $queryProvider) {
            $queryProviders[] = $queryProvider;
        }

        foreach ($this->queryProviderFactories as $queryProviderFactory) {
            $queryProviders[] = $queryProviderFactory->create($context);
        }

        if ($queryProviders === []) {
            throw new GraphQLRuntimeException('Cannot create schema: no namespace for controllers found (You must call the SchemaFactory::addNamespace() at least once).');
        }

        $aggregateQueryProvider = new AggregateQueryProvider($queryProviders);

        return new Schema(
            $aggregateQueryProvider,
            $recursiveTypeMapper,
            $typeResolver,
            $topRootTypeMapper,
            $this->schemaConfig,
            $directiveRegistry->webonyxDirectives(),
        );
    }

    private function createClassFinder(ModificationTimes $modificationTimes): ClassFinder
    {
        if ($this->finder instanceof ClassFinder) {
            return $this->finder;
        }

        // When no namespaces are specified, class finder uses all available namespaces to discover classes.
        // While this is technically okay, it doesn't follow SchemaFactory's semantics that allow it's
        // users to manually specify classes (see SchemaFactory::testCreateSchemaOnlyWithFactories()),
        // without having to specify namespaces to glob. This solves it by providing an empty iterator.
        if (! $this->namespaces) {
            return new StaticClassFinder([]);
        }

        $finder = (clone ($this->finder ?? new ComposerFinder()));
        $hash = md5(implode(',', $this->namespaces));
        $snapshotFileFinder = null;

        foreach ($this->namespaces as $namespace) {
            $finder = $finder->inNamespace($namespace);
        }

        // Because this finder may be iterated more than once, we need to make
        // sure that the filesystem is only hit once in the lifetime of the application,
        // as that may be expensive for larger projects or non-native filesystems.
        // In dev mode the list is also kept between requests, for as long as the names in the directories are the same.
        if ($finder instanceof ComposerFinder) {
            if ($this->devMode) {
                $hash = md5(serialize(self::finderSettings($finder)));
                $loader = (new ReflectionProperty($finder, 'loader'))->getValue($finder);
                assert($loader instanceof ClassLoader);
                $snapshotFileFinder = new SnapshotFileFinder($this->cache, $hash, $modificationTimes, $loader);
            }

            $finder = $finder->withFileFinder($snapshotFileFinder ?? new CachedFileFinder(new DefaultFileFinder(), new ArrayAdapter()));
        }

        return new KcsClassFinder($finder, $hash, $snapshotFileFinder);
    }

    /**
     * What tells two finders apart that search the same namespaces, such as their directories. The finder has no
     * getters for it. An object, such as a filter, is only known by its class, and an anonymous class by its file and
     * line.
     *
     * @return array<string, mixed>
     */
    private static function finderSettings(ComposerFinder $finder): array
    {
        $settings = (array) $finder;

        array_walk_recursive($settings, static function (mixed &$setting): void {
            if (! is_object($setting)) {
                return;
            }

            // The name of an anonymous class ends in a counter, which depends on what PHP compiled before it.
            $setting = str_contains($setting::class, '@anonymous') ?
                preg_replace('/\$[0-9a-f]+$/D', '', $setting::class) :
                $setting::class;
        });

        return $settings;
    }
}
