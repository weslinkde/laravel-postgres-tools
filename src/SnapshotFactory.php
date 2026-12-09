<?php

namespace Weslinkde\PostgresTools;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\FilesystemAdapter;
use Throwable;
use Weslinkde\PostgresTools\Dumper\PostgresDumper;
use Weslinkde\PostgresTools\Events\CreatedSnapshot;
use Weslinkde\PostgresTools\Events\CreatingSnapshot;
use Weslinkde\PostgresTools\Exceptions\CannotCreateDisk;
use Weslinkde\PostgresTools\Exceptions\CannotStoreSnapshot;
use Weslinkde\PostgresTools\Support\TemporaryDirectory;

class SnapshotFactory
{
    public function __construct(
        protected Factory $filesystemFactory,
    ) {
        //
    }

    /**
     * Create a new snapshot.
     *
     * @param  string  $snapshotName  The name of the snapshot
     * @param  string  $diskName  The name of the filesystem disk
     * @param  string  $connectionName  The database connection name
     * @param  bool  $compress  Whether to compress the snapshot (not used for PostgreSQL custom format)
     * @param  array|null  $tables  Tables to include in the snapshot
     * @param  array|null  $exclude  Tables to exclude from the snapshot
     * @param  array|null  $excludeTableData  Tables to exclude data from (structure is kept)
     * @param  string|null  $databaseName  Override the database name from the connection config
     */
    public function create(
        string $snapshotName,
        string $diskName,
        string $connectionName,
        bool $compress = false,
        ?array $tables = null,
        ?array $exclude = null,
        ?array $excludeTableData = null,
        ?string $databaseName = null,
    ): Snapshot {
        $disk = $this->getDisk($diskName);

        $fileName = $snapshotName.'.sql';
        $fileName = pathinfo($fileName, PATHINFO_BASENAME);

        $extraOptions = $this->getExtraOptions();

        event(new CreatingSnapshot(
            $fileName,
            $disk,
            $connectionName,
            $tables,
            $exclude,
            $extraOptions
        ));

        $this->createDump($connectionName, $fileName, $disk, $tables, $exclude, $extraOptions, $excludeTableData, $databaseName);

        $snapshot = new Snapshot($disk, $fileName);

        event(new CreatedSnapshot($snapshot));

        return $snapshot;
    }

    /**
     * Get the filesystem disk instance.
     *
     * @throws CannotCreateDisk
     */
    protected function getDisk(string $diskName): FilesystemAdapter
    {
        if (is_null(config("filesystems.disks.{$diskName}"))) {
            throw CannotCreateDisk::diskNotDefined($diskName);
        }

        $disk = $this->filesystemFactory->disk($diskName);

        if (! $disk instanceof FilesystemAdapter) {
            throw new \RuntimeException("Disk {$diskName} is not a FilesystemAdapter instance.");
        }

        return $disk;
    }

    /**
     * Get the PostgreSQL dumper instance for the connection.
     */
    protected function getDbDumper(string $connectionName): PostgresDumper
    {
        $dbConfig = config("database.connections.{$connectionName}");

        if (is_null($dbConfig)) {
            throw new \RuntimeException("Connection [{$connectionName}] does not exist.");
        }

        $fallback = $dbConfig['read']['host'] ?? $dbConfig['host'];
        $dbHost = $dbConfig['read']['host'][0] ?? $fallback;
        $dbName = $dbConfig['connect_via_database'] ?? $dbConfig['database'];

        $dbDumper = PostgresDumper::create()
            ->setHost($dbHost ?? '')
            ->setDbName($dbName)
            ->setUserName($dbConfig['username'] ?? '')
            ->setPassword($dbConfig['password'] ?? '')
            ->setDumpBinaryPath(trim((string) config('postgres-tools.bin_path', '')));

        if (isset($dbConfig['port'])) {
            $dbDumper->setPort($dbConfig['port']);
        }

        return $dbDumper;
    }

    /**
     * Get extra options from configuration.
     */
    protected function getExtraOptions(): array
    {
        $extraOptionsString = config('postgres-tools.addExtraOption', '');

        if (empty($extraOptionsString)) {
            return [];
        }

        return array_filter(explode(' ', (string) $extraOptionsString));
    }

    /**
     * Create the database dump.
     */
    protected function createDump(
        string $connectionName,
        string $fileName,
        FilesystemAdapter $disk,
        ?array $tables = null,
        ?array $exclude = null,
        array $extraOptions = [],
        ?array $excludeTableData = null,
        ?string $databaseName = null,
    ): void {
        $directory = (new TemporaryDirectory(config('postgres-tools.temporary_directory_path')))->create();

        // The temporary directory holds a full copy of the dump. Remove it on every path,
        // including a failed pg_dump, or each failed run leaves a partial dump behind.
        try {
            $dumpPath = $directory->path($fileName);

            $dbDumper = $this->getDbDumper($connectionName);

            if ($databaseName !== null) {
                $dbDumper->setDbName($databaseName);
            }

            if (is_array($tables)) {
                $dbDumper->includeTables($tables);
            }

            if (is_array($exclude)) {
                $dbDumper->excludeTables($exclude);
            }

            if (is_array($excludeTableData)) {
                foreach ($excludeTableData as $table) {
                    $dbDumper->addExtraOption("--exclude-table-data={$table}");
                }
            }

            foreach ($extraOptions as $extraOption) {
                $dbDumper->addExtraOption($extraOption);
            }

            $dbDumper->dumpToFile($dumpPath);

            $this->storeOnDisk($disk, $fileName, $dumpPath);
        } finally {
            $directory->delete();
        }
    }

    /**
     * Copy the finished dump to the snapshot disk and verify it arrived complete.
     *
     * A truncated custom-format archive still has a readable table of contents at its
     * start, so `pg_restore --list` would accept it on load and the restore would only
     * fail after the tables were dropped. The size check here stops that at the source.
     *
     * @throws CannotStoreSnapshot
     */
    protected function storeOnDisk(FilesystemAdapter $disk, string $fileName, string $dumpPath): void
    {
        $expectedBytes = filesize($dumpPath);
        $stream = fopen($dumpPath, 'r');

        if ($expectedBytes === false || $stream === false) {
            throw CannotStoreSnapshot::dumpIsNotReadable($dumpPath);
        }

        // Never delete a file that was there before this run: it is someone's snapshot.
        $existedBefore = $disk->exists($fileName);

        try {
            if ($disk->put($fileName, $stream) === false) {
                throw CannotStoreSnapshot::writeFailed($fileName, $existedBefore);
            }

            $storedBytes = $disk->size($fileName);

            if ($storedBytes !== $expectedBytes) {
                throw CannotStoreSnapshot::sizeMismatch($fileName, $expectedBytes, $storedBytes, $existedBefore);
            }
        } catch (Throwable $e) {
            if (! $existedBefore) {
                $this->deleteIncompleteSnapshot($disk, $fileName);
            }

            throw $e instanceof CannotStoreSnapshot ? $e : CannotStoreSnapshot::writeFailed($fileName, $existedBefore, $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    protected function deleteIncompleteSnapshot(FilesystemAdapter $disk, string $fileName): void
    {
        try {
            $disk->delete($fileName);
        } catch (Throwable) {
            // Cleaning up must not hide the error that made the upload fail.
        }
    }
}
