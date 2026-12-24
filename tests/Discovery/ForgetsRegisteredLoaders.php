<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Discovery;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;
use ReflectionProperty;

/**
 * Hides the loader of this repository from {@see ClassLoader::getRegisteredLoaders()} while the tests of a class run
 *
 * Its autoload maps aren't trusted right after a `composer install`, which would then decide the outcome. The loader
 * itself keeps on loading classes.
 *
 * The list is put back once for the whole class, as PHPUnit skips the hooks that follow a tearDown() that throws.
 */
trait ForgetsRegisteredLoaders
{
    /** @var array<string, ClassLoader> */
    private static array $forgottenLoaders = [];

    #[BeforeClass]
    public static function forgetRegisteredLoaders(): void
    {
        self::$forgottenLoaders = ClassLoader::getRegisteredLoaders();
        (new ReflectionProperty(ClassLoader::class, 'registeredLoaders'))->setValue(null, []);
    }

    #[AfterClass]
    public static function restoreRegisteredLoaders(): void
    {
        (new ReflectionProperty(ClassLoader::class, 'registeredLoaders'))->setValue(null, self::$forgottenLoaders);
    }
}
