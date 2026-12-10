<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Document;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One place that removes files from the private bucket. A failed delete never blocks
 * the user, but it is never silent either: it is logged and recorded in activity_log
 * (action storage.delete_failed) with the object key, so the leftover file can be
 * found and removed later by `php artisan documents:retry-deletions`.
 */
class DocumentStorage
{
    /**
     * Delete one object. Returns true when it is gone, false when the delete failed
     * (and the failure has been recorded for recovery).
     */
    public static function delete(string $path, ?Model $subject = null): bool
    {
        try {
            static::deleteOrFail($path);

            return true;
        } catch (Throwable $e) {
            report($e);

            try {
                ActivityLog::record('storage.delete_failed', $subject, [
                    'disk' => Document::DISK,
                    'path' => $path,
                    'error' => Str::limit($e->getMessage(), 500, ''),
                ]);
            } catch (Throwable $logError) {
                report($logError);
            }

            return false;
        }
    }

    //Delete one object and throw if the bucket refuses. Used by the retry command.
    public static function deleteOrFail(string $path): void
    {
        // Some disks (throw => false) report failure by returning false instead of throwing.
        if (Storage::disk(Document::DISK)->delete($path) === false) {
            throw new RuntimeException("The storage disk could not delete [{$path}].");
        }
    }
}