<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Discovery;

use function array_reverse;
use function closedir;
use function current;
use function fclose;
use function feof;
use function fopen;
use function fread;
use function fstat;
use function lstat;
use function next;
use function opendir;
use function readdir;
use function reset;
use function stat;
use function stream_wrapper_register;
use function stream_wrapper_restore;
use function stream_wrapper_unregister;

use const STREAM_URL_STAT_LINK;

/**
 * Notes which directories PHP reads and which paths it asks about while a callback runs
 *
 * It takes the place of the `file://` wrapper, which every filesystem function goes through except realpath().
 */
final class FilesystemSpy
{
    /** @var list<string> */
    public static array $readDirectories = [];

    /** @var list<string> */
    public static array $statPaths = [];

    /** @var array<string, array<int|string, int>> What is still answered about a path, whatever has become of it */
    public static array $staleStats = [];

    /** @var array<string, list<string>> Names a directory still lists, as if they went right after it was read */
    public static array $staleNames = [];

    public static bool $reversesNames = false;

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $file;

    /** @var list<string> */
    private array $names = [];

    /**
     * @param callable(): TResult $callback
     *
     * @return TResult
     *
     * @template TResult
     */
    public static function during(callable $callback): mixed
    {
        self::$readDirectories = [];
        self::$statPaths = [];
        self::replaceWrapper();

        try {
            return $callback();
        } finally {
            stream_wrapper_restore('file');
            self::$staleStats = [];
            self::$staleNames = [];
            self::$reversesNames = false;
        }
    }

    /** PHP calls a stream wrapper's methods by these names. */
    public function dir_opendir(string $path): bool
    {
        self::$readDirectories[] = $path;

        return self::withoutSpy(function () use ($path): bool {
            $directory = @opendir($path);

            if ($directory === false) {
                return false;
            }

            while (($name = readdir($directory)) !== false) {
                $this->names[] = $name;
            }

            closedir($directory);
            $this->names = [...$this->names, ...self::$staleNames[$path] ?? []];
            $this->names = self::$reversesNames ? array_reverse($this->names) : $this->names;

            return true;
        });
    }

    public function dir_readdir(): string|false
    {
        $name = current($this->names);
        next($this->names);

        return $name;
    }

    public function dir_rewinddir(): bool
    {
        reset($this->names);

        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        self::$statPaths[] = $path;

        return self::$staleStats[$path]
            ?? self::withoutSpy(static fn () => $flags & STREAM_URL_STAT_LINK ? @lstat($path) : @stat($path));
    }

    /** Classes are still loaded while the spy is there. */
    public function stream_open(string $path, string $mode): bool
    {
        return self::withoutSpy(function () use ($path, $mode): bool {
            $file = @fopen($path, $mode);

            if ($file === false) {
                return false;
            }

            $this->file = $file;

            return true;
        });
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->file, $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->file);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->file);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        fclose($this->file);
    }

    /**
     * @param callable(): TResult $callback
     *
     * @return TResult
     *
     * @template TResult
     */
    private static function withoutSpy(callable $callback): mixed
    {
        stream_wrapper_restore('file');

        try {
            return $callback();
        } finally {
            self::replaceWrapper();
        }
    }

    private static function replaceWrapper(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }
}
