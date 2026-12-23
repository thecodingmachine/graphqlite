---
id: argument-resolving
title: Extending argument resolving
sidebar_label: Custom argument resolving
---
<small>Available in GraphQLite 4.0+</small>

Using a **parameter middleware**, you can hook into the argument resolution of field/query/mutation/factory.

<div class="alert alert--info">Use a parameter middleware if you want to alter the way arguments are injected  in a method
or if you want to alter the way input types are imported (for instance if you want to add a validation step)</div>

As an example, GraphQLite uses *parameter middlewares* internally to:

- Inject the Webonyx GraphQL resolution object when you type-hint on the `ResolveInfo` object. For instance:

  ```php
  /**
   * @return Product[]
   */
  #[Query]
  public function products(ResolveInfo $info): array
  ```

  In the query above, the `$info` argument is filled with the Webonyx `ResolveInfo` class thanks to the
  [`ResolveInfoParameterHandler parameter middleware`](https://github.com/thecodingmachine/graphqlite/blob/master/src/Mappers/Parameters/ResolveInfoParameterHandler.php)
- Inject a service from the container when you use the `#[Autowire]` attribute
- Perform validation with the `#[Validate]` attribute (in Laravel package)

<!-- https://docs.google.com/drawings/d/10zHfWdbvEab6_dyQBcM68_I_bXQkZtO5ePqt4jdDlk8/edit?usp=sharing -->

**Parameter middlewares**

<img src="/img/parameter_middleware.svg" width="70%" />

Each middleware is passed number of objects describing the parameter:

- a PHP `ReflectionParameter` object representing the parameter being manipulated
- a `phpDocumentor\Reflection\DocBlock` instance (useful to analyze the `@param` comment if any)
- a `phpDocumentor\Reflection\Type` instance (useful to analyze the type if the argument)
- a `TheCodingMachine\GraphQLite\Annotations\ParameterAnnotations` instance. This is a collection of all custom annotations that apply to this specific argument (more on that later)
- a `$next` handler to pass the argument resolving to the next middleware.

Parameter resolution is done in 2 passes.

On the first pass, middlewares are traversed. They must return a `TheCodingMachine\GraphQLite\Parameters\ParameterInterface` (an object that does the actual resolving).

```php
interface ParameterMiddlewareInterface
{
    public function mapParameter(ReflectionParameter $parameter, DocBlock $docBlock, ?Type $paramTagType, ParameterAnnotations $parameterAnnotations, ParameterHandlerInterface $next): ParameterInterface;
}
```

Then, resolution actually happen by executing the resolver (this is the second pass).

## Attributes parsing

If you plan to use attributes while resolving arguments, your attribute class should extend the [`ParameterAnnotationInterface`](https://github.com/thecodingmachine/graphqlite/blob/master/src/Annotations/ParameterAnnotationInterface.php)

For instance, if we want GraphQLite to inject a service in an argument, we can use `#[Autowire]`.

We only need to declare that the attribute can target parameters: `#[Attribute(Attribute::TARGET_PARAMETER)]`.

The class looks like this:

```php
use Attribute;

/**
 * Use this attribute to autowire a service from the container into a given parameter of a field/query/mutation.
 *
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class Autowire implements ParameterAnnotationInterface
{
    /**
     * @var string
     */
    public $for;

    /**
     * The getTarget method must return the name of the argument
     */
    public function getTarget(): string
    {
        return $this->for;
    }
}
```

## Writing the parameter middleware

The middleware purpose is to analyze a parameter and decide whether or not it can handle it.

```php title="Parameter middleware class"
class ContainerParameterHandler implements ParameterMiddlewareInterface
{
    /** @var ContainerInterface */
    private $container;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    public function mapParameter(ReflectionParameter $parameter, DocBlock $docBlock, ?Type $paramTagType, ParameterAnnotations $parameterAnnotations, ParameterHandlerInterface $next): ParameterInterface
    {
        // The $parameterAnnotations object can be used to fetch any attribute implementing ParameterAnnotationInterface
        $autowire = $parameterAnnotations->getAnnotationByType(Autowire::class);

        if ($autowire === null) {
            // If there is no matching attribute, this middleware cannot handle the parameter. Let's ask
            // the next middleware in the chain (using the $next object)
            return $next->mapParameter($parameter, $docBlock, $paramTagType, $parameterAnnotations);
        }

        // We found a #[Autowire] attribute, let's return a parameter resolver.
        return new ContainerParameter($this->container, $parameter->getType());
    }
}
```

The last step is to write the actual parameter resolver.

```php title="Parameter resolver class"
/**
 * A parameter filled from the container.
 */
class ContainerParameter implements ParameterInterface
{
    /** @var ContainerInterface */
    private $container;
    /** @var string */
    private $identifier;

    public function __construct(ContainerInterface $container, string $identifier)
    {
        $this->container = $container;
        $this->identifier = $identifier;
    }

    /**
     * The "resolver" returns the actual value that will be fed to the function.
     */
    public function resolve(?object $source, array $args, $context, ResolveInfo $info)
    {
        return $this->container->get($this->identifier);
    }
}
```

## Registering a parameter middleware

The last step is to register the parameter middleware we just wrote:

You can register your own parameter middlewares using the `SchemaFactory::addParameterMiddleware()` method.

```php
$schemaFactory->addParameterMiddleware(new ContainerParameterHandler($container));
```

If you are using the Symfony bundle, you can tag the service as "graphql.parameter_middleware" (see the
[bundle's service tags](https://github.com/thecodingmachine/graphqlite-bundle/blob/master/docs/extending.md#service-tags)).
