<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Document;
use App\Support\DocumentStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RetryDocumentDeletions extends Command
{
    protected $signature = 'documents:retry-deletions {--dry-run : List the files that would be retried without deleting anything}';

    protected $description = 'Retry deleting files that could not be removed from the private bucket';

    public function handle(): int
    {
        $pending = ActivityLog::query()
            ->where('action', 'storage.delete_failed')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('activity_log as recovered')
                    ->where('recovered.action', 'storage.delete_recovered')
                    ->whereRaw("recovered.properties->>'path' = activity_log.properties->>'path'");
            })
            ->orderBy('id')
            ->get()
            ->filter(fn (ActivityLog $row) => ! empty($row->properties['path']))
            ->unique(fn (ActivityLog $row) => $row->properties['path']);

        if ($pending->isEmpty()) {
            $this->info('Nothing to retry.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            foreach ($pending as $row) {
                $this->line('would retry: '.$row->properties['path']);
            }
            $this->info("{$pending->count()} file(s) would be retried.");

            return self::SUCCESS;
        }

        $recovered = 0;
        $stillFailing = 0;

        foreach ($pending as $row) {
            $path = $row->properties['path'];

            try {
                DocumentStorage::deleteOrFail($path);
                ActivityLog::record('storage.delete_recovered', null, [
                    'disk' => Document::DISK,
                    'path' => $path,
                ]);
                $recovered++;
            } catch (Throwable $e) {
                report($e);
                $this->error("still failing: {$path}");
                $stillFailing++;
            }
        }

        $this->info("Recovered {$recovered}, still failing {$stillFailing}.");

        return $stillFailing > 0 ? self::FAILURE : self::SUCCESS;
    }
}