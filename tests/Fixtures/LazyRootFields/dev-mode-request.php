<?php

// One dev mode request, run by LazyRootFieldsTest: php dev-mode-request.php <directory> <query>

declare(strict_types=1);

use GraphQL\GraphQL;
use Kcs\ClassFinder\Finder\RecursiveFinder;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\SchemaFactory;

require __DIR__ . '/../../../vendor/autoload.php';

[, $directory, $query] = $argv;

spl_autoload_register(static function (string $class) use ($directory): void {
    $file = $directory . '/src/' . substr($class, strlen('LazyDevMode\\')) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$schema = (new SchemaFactory(
    new Psr16Cache(new FilesystemAdapter('', 0, $directory . '/cache')),
    new BasicAutoWiringContainer(new EmptyContainer()),
))
    ->addNamespace('LazyDevMode')
    ->setFinder(new RecursiveFinder($directory . '/src'))
    ->devMode()
    ->createSchema();

echo json_encode(GraphQL::executeQuery($schema, $query)->toArray());
