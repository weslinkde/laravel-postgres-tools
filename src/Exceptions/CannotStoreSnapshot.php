<?php

namespace Weslinkde\PostgresTools\Exceptions;

use Exception;
use Throwable;

/**
 * The dump itself succeeded, but it could not be written to the snapshot disk intact.
 */
class CannotStoreSnapshot extends Exception
{
    public static function dumpIsNotReadable(string $dumpPath): self
    {
        return new self("The dump `{$dumpPath}` was created but could not be opened for upload.");
    }

    public static function writeFailed(string $fileName, bool $replacedExistingSnapshot, ?Throwable $previous = null): self
    {
        $reason = $previous instanceof Throwable ? " {$previous->getMessage()}" : ' The disk reported a failed write.';

        return new self(
            "The snapshot `{$fileName}` could not be written to the snapshot disk.{$reason}".self::existingSnapshotNote($replacedExistingSnapshot),
            0,
            $previous
        );
    }

    public static function sizeMismatch(string $fileName, int $expectedBytes, int $storedBytes, bool $replacedExistingSnapshot): self
    {
        return new self(
            "The snapshot `{$fileName}` was stored incompletely: the dump has {$expectedBytes} bytes, the disk holds {$storedBytes}."
            .self::existingSnapshotNote($replacedExistingSnapshot)
        );
    }

    protected static function existingSnapshotNote(bool $replacedExistingSnapshot): string
    {
        return $replacedExistingSnapshot
            ? ' A snapshot with this name already existed and may now be damaged; do not load it.'
            : ' The incomplete file was removed.';
    }
}
