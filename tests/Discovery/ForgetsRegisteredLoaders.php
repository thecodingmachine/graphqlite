<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Discovery;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use ReflectionProperty;

/**
 * Hides the loader of this repository from {@see ClassLoader::getRegisteredLoaders()} for the length of a test
 *
 * Its autoload maps aren't trusted right after a `composer install`, which would then decide the outcome. The loader
 * itself keeps on loading classes.
 */
trait ForgetsRegisteredLoaders
{
    /** @var array<string, ClassLoader> */
    private array $forgottenLoaders = [];

    #[Before]
    protected function forgetRegisteredLoaders(): void
    {
        $this->forgottenLoaders = ClassLoader::getRegisteredLoaders();
        (new ReflectionProperty(ClassLoader::class, 'registeredLoaders'))->setValue(null, []);
    }

    #[After]
    protected function restoreRegisteredLoaders(): void
    {
        (new ReflectionProperty(ClassLoader::class, 'registeredLoaders'))->setValue(null, $this->forgottenLoaders);
    }
}
