<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Cache;

use ReflectionClass;

use function array_unique;

class FilesSnapshot
{
    /** @param array<string, int> $dependencies */
    private function __construct(
        private readonly array $dependencies,
    )
    {
    }

    /**
     * With `$times`, a file edited since it was first asked about is recorded with its older time. What was computed
     * from it may predate the edit, so the next build has to see it as changed.
     *
     * @param list<string> $files
     */
    public static function for(array $files, ModificationTimes|null $times = null): self
    {
        $times ??= new ModificationTimes();
        $dependencies = [];

        foreach (array_unique($files) as $file) {
            $modificationTime = $times->ofExisting($file);

            if ($modificationTime === false) {
                continue;
            }

            $dependencies[$file] = $modificationTime;
        }

        return new self($dependencies);
    }

    public static function forClass(
        ReflectionClass $class,
        bool $withInheritance = false,
        ModificationTimes|null $times = null,
    ): self
    {
        return self::for(
            self::dependencies($class, $withInheritance),
            $times,
        );
    }

    public static function alwaysUnchanged(): self
    {
        return new self([]);
    }

    /** @return list<string> */
    private static function dependencies(ReflectionClass $class, bool $withInheritance = false): array
    {
        $filename = $class->getFileName();

        // Internal classes are treated as always the same, e.g. you'll have to drop the cache between PHP versions.
        if ($filename === false) {
            return [];
        }

        $files = [$filename];

        if (! $withInheritance) {
            return $files;
        }

        if ($class->getParentClass() !== false) {
            $files = [...$files, ...self::dependencies($class->getParentClass(), $withInheritance)];
        }

        foreach ($class->getTraits() as $trait) {
            $files = [...$files, ...self::dependencies($trait, $withInheritance)];
        }

        foreach ($class->getInterfaces() as $interface) {
            $files = [...$files, ...self::dependencies($interface, $withInheritance)];
        }

        return $files;
    }

    public function includes(string $file): bool
    {
        return isset($this->dependencies[$file]);
    }

    public function changed(ModificationTimes|null $times = null): bool
    {
        $times ??= new ModificationTimes();

        foreach ($this->dependencies as $filename => $modificationTime) {
            if ($modificationTime !== $times->of($filename)) {
                return true;
            }
        }

        return false;
    }
}
