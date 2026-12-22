<?php

namespace TheCodingMachine\GraphQLite\Tests\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TheCodingMachine\GraphQLite\Cache\FilesSnapshot;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\FooType;

use function Safe\touch;
use function Safe\filemtime;
use function Safe\tempnam;
use function Safe\unlink;
use function sys_get_temp_dir;

#[CoversClass(FilesSnapshot::class)]
class FilesSnapshotTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTracksChangesInClass(bool $withInheritance): void
    {
        $fooReflection = new \ReflectionClass(FooType::class);
        $snapshot = FilesSnapshot::forClass($fooReflection, $withInheritance);

        self::assertFalse($snapshot->changed());

        // Make sure it serializes properly
        /** @var FilesSnapshot $snapshot */
        $snapshot = unserialize(serialize($snapshot));

        self::assertFalse($snapshot->changed());

        $this->touch($fooReflection->getFileName());

        self::assertTrue($snapshot->changed());
    }

    public function testDoesNotTrackChangesInSuperTypesWithoutUsingInheritance(): void
    {
        $fooReflection = new \ReflectionClass(FooType::class);
        $snapshot = FilesSnapshot::forClass($fooReflection);

        self::assertFalse($snapshot->changed());

        $this->touch($fooReflection->getParentClass()->getFileName());

        self::assertFalse($snapshot->changed());
    }

    public function testTracksChangesInSuperTypesUsingInheritance(): void
    {
        $fooReflection = new \ReflectionClass(FooType::class);
        $snapshot = FilesSnapshot::forClass($fooReflection, true);

        self::assertFalse($snapshot->changed());

        $this->touch($fooReflection->getParentClass()->getFileName());

        self::assertTrue($snapshot->changed());
    }

    public function testTracksChangesInFile(): void
    {
        $fileName = (new \ReflectionClass(FooType::class))->getFileName();
        $snapshot = FilesSnapshot::for([$fileName]);

        self::assertFalse($snapshot->changed());

        $this->touch($fileName);

        self::assertTrue($snapshot->changed());
    }

    public function testIgnoresNonExistentFiles(): void
    {
        $nonExistentFile = '/path/to/non/existent/file.php';

        $snapshot = FilesSnapshot::for([$nonExistentFile]);

        self::assertFalse($snapshot->changed());
    }

    public function testIgnoresNonExistentFilesInMixedList(): void
    {
        $existingFile = (new \ReflectionClass(FooType::class))->getFileName();
        $nonExistentFile1 = '/path/to/non/existent/file1.php';
        $nonExistentFile2 = '/path/to/non/existent/file2.php';

        $snapshot = FilesSnapshot::for([
            $nonExistentFile1,
            $existingFile,
            $nonExistentFile2,
        ]);

        self::assertFalse($snapshot->changed());
        
        $this->touch($existingFile);

        self::assertTrue($snapshot->changed());
    }

    public function testTreatsDeletedFileAsChanged(): void
    {
        $fileName = tempnam(sys_get_temp_dir(), 'graphqlite');
        $snapshot = FilesSnapshot::for([$fileName]);

        self::assertFalse($snapshot->changed());

        unlink($fileName);

        self::assertTrue($snapshot->changed());
    }

    private function touch(string $fileName): void
    {
        touch($fileName, filemtime($fileName) + 1);
        clearstatcache();
    }
}
