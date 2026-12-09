<?php

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use Mockery\MockInterface;
use Weslinkde\PostgresTools\Dumper\Exceptions\DumpFailed;
use Weslinkde\PostgresTools\Dumper\PostgresDumper;
use Weslinkde\PostgresTools\Exceptions\CannotStoreSnapshot;
use Weslinkde\PostgresTools\SnapshotFactory;

/**
 * A dumper that writes fixed bytes instead of running pg_dump, or fails like a broken pg_dump.
 */
function fakeDumper(?string $contents, ?Throwable $failure = null): PostgresDumper
{
    return new class($contents, $failure) extends PostgresDumper
    {
        public function __construct(private ?string $contents, private ?Throwable $failure) {}

        public function dumpToFile(string $dumpFile): void
        {
            if ($this->contents !== null) {
                // pg_dump writes part of the file before it dies, so a failure leaves bytes behind.
                file_put_contents($dumpFile, $this->contents);
            }

            if ($this->failure instanceof Throwable) {
                throw $this->failure;
            }
        }
    };
}

function snapshotFactoryWith(FilesystemAdapter $disk, PostgresDumper $dumper): SnapshotFactory
{
    $filesystems = Mockery::mock(Factory::class);
    $filesystems->shouldReceive('disk')->with('snapshots')->andReturn($disk);

    return new class($filesystems, $dumper) extends SnapshotFactory
    {
        public function __construct(Factory $filesystemFactory, private PostgresDumper $dumper)
        {
            parent::__construct($filesystemFactory);
        }

        protected function getDbDumper(string $connectionName): PostgresDumper
        {
            return $this->dumper;
        }
    };
}

/**
 * A real local disk, partially mocked so single operations can be made to fail.
 */
function partialLocalDisk(string $root): FilesystemAdapter|MockInterface
{
    $adapter = new LocalFilesystemAdapter($root);

    return Mockery::mock(FilesystemAdapter::class, [new Filesystem($adapter), $adapter, ['root' => $root]])
        ->makePartial();
}

/**
 * Everything left under the configured temporary directory, as paths relative to it.
 */
function leftoverTemporaryFiles(string $temporaryRoot): array
{
    if (! is_dir($temporaryRoot)) {
        return [];
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temporaryRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    return array_map(
        fn (SplFileInfo $file): string => substr($file->getPathname(), strlen($temporaryRoot) + 1),
        iterator_to_array($files, false)
    );
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/postgres-tools-factory-'.bin2hex(random_bytes(4));
    $this->diskRoot = $this->root.'/disk';
    $this->temporaryRoot = $this->root.'/temp';
    mkdir($this->diskRoot, 0777, true);

    config()->set('filesystems.disks.snapshots', ['driver' => 'local', 'root' => $this->diskRoot]);
    config()->set('postgres-tools.temporary_directory_path', $this->temporaryRoot);
    config()->set('postgres-tools.addExtraOption', '');

    $this->disk = partialLocalDisk($this->diskRoot);
});

afterEach(function (): void {
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory($this->root);
});

it('stores the dump on the disk and removes the temporary copy', function (): void {
    $snapshot = snapshotFactoryWith($this->disk, fakeDumper('PGDMP archive bytes'))
        ->create('nightly', 'snapshots', 'pgsql');

    expect($snapshot->fileName)->toBe('nightly.sql')
        ->and(file_get_contents($this->diskRoot.'/nightly.sql'))->toBe('PGDMP archive bytes')
        ->and(leftoverTemporaryFiles($this->temporaryRoot))->toBe([]);
});

it('removes the temporary directory when pg_dump fails', function (): void {
    $factory = snapshotFactoryWith($this->disk, fakeDumper('PGDMP partial', new DumpFailed('pg_dump died')));

    expect(fn () => $factory->create('nightly', 'snapshots', 'pgsql'))
        ->toThrow(DumpFailed::class, 'pg_dump died');

    expect(leftoverTemporaryFiles($this->temporaryRoot))->toBe([])
        ->and(file_exists($this->diskRoot.'/nightly.sql'))->toBeFalse();
});

it('fails when the disk reports a failed write', function (): void {
    $this->disk->shouldReceive('put')->once()->andReturnFalse();

    $factory = snapshotFactoryWith($this->disk, fakeDumper('PGDMP archive bytes'));

    expect(fn () => $factory->create('nightly', 'snapshots', 'pgsql'))
        ->toThrow(CannotStoreSnapshot::class, 'could not be written');

    expect(leftoverTemporaryFiles($this->temporaryRoot))->toBe([]);
});

it('wraps an exception thrown by the disk and keeps it as the cause', function (): void {
    $this->disk->shouldReceive('put')->once()->andThrow(UnableToWriteFile::atLocation('nightly.sql', 'bucket is read-only'));

    $factory = snapshotFactoryWith($this->disk, fakeDumper('PGDMP archive bytes'));

    try {
        $factory->create('nightly', 'snapshots', 'pgsql');
        $this->fail('Expected CannotStoreSnapshot to be thrown.');
    } catch (CannotStoreSnapshot $e) {
        expect($e->getMessage())->toContain('bucket is read-only')
            ->and($e->getPrevious())->toBeInstanceOf(UnableToWriteFile::class);
    }

    expect(leftoverTemporaryFiles($this->temporaryRoot))->toBe([]);
});

it('removes a truncated upload so it can never be loaded', function (): void {
    // The disk accepts the write but stores only half of the archive.
    $this->disk->shouldReceive('put')->once()->andReturnUsing(function (string $path): bool {
        file_put_contents($this->diskRoot.'/'.$path, 'PGDMP a');

        return true;
    });

    $factory = snapshotFactoryWith($this->disk, fakeDumper('PGDMP archive bytes'));

    expect(fn () => $factory->create('nightly', 'snapshots', 'pgsql'))
        ->toThrow(CannotStoreSnapshot::class, 'the dump has 19 bytes, the disk holds 7');

    expect(file_exists($this->diskRoot.'/nightly.sql'))->toBeFalse()
        ->and(leftoverTemporaryFiles($this->temporaryRoot))->toBe([]);
});

it('never deletes an existing snapshot of the same name after a failed upload', function (): void {
    file_put_contents($this->diskRoot.'/nightly.sql', 'PGDMP yesterday');
    $this->disk->shouldReceive('put')->once()->andReturnFalse();

    $factory = snapshotFactoryWith($this->disk, fakeDumper('PGDMP archive bytes'));

    expect(fn () => $factory->create('nightly', 'snapshots', 'pgsql'))
        ->toThrow(CannotStoreSnapshot::class, 'already existed and may now be damaged');

    expect(file_get_contents($this->diskRoot.'/nightly.sql'))->toBe('PGDMP yesterday');
});
