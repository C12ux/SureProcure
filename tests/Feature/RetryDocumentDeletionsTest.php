<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Document;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class RetryDocumentDeletionsTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'vendors/1/business_permit/leftover.pdf';

    public function test_it_deletes_leftover_files_and_records_the_recovery(): void
    {
        Storage::fake(Document::DISK);
        Storage::disk(Document::DISK)->put(self::PATH, 'contents');
        $this->recordFailure(self::PATH);

        $this->artisan('documents:retry-deletions')->assertExitCode(0);

        Storage::disk(Document::DISK)->assertMissing(self::PATH);
        $this->assertDatabaseHas('activity_log', ['action' => 'storage.delete_recovered']);

        // A second run has nothing left to do.
        $this->artisan('documents:retry-deletions')
            ->expectsOutput('Nothing to retry.')
            ->assertExitCode(0);
        $this->assertSame(1, DB::table('activity_log')->where('action', 'storage.delete_recovered')->count());
    }

    public function test_it_reports_files_it_still_cannot_delete(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('delete')->andThrow(new RuntimeException('bucket unavailable'));
        Storage::set(Document::DISK, $disk);
        $this->recordFailure(self::PATH);

        $this->artisan('documents:retry-deletions')->assertExitCode(1);

        $this->assertDatabaseMissing('activity_log', ['action' => 'storage.delete_recovered']);
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        Storage::fake(Document::DISK);
        Storage::disk(Document::DISK)->put(self::PATH, 'contents');
        $this->recordFailure(self::PATH);

        $this->artisan('documents:retry-deletions', ['--dry-run' => true])->assertExitCode(0);

        Storage::disk(Document::DISK)->assertExists(self::PATH);
        $this->assertDatabaseMissing('activity_log', ['action' => 'storage.delete_recovered']);
    }

    private function recordFailure(string $path): void
    {
        ActivityLog::create([
            'action' => 'storage.delete_failed',
            'properties' => ['disk' => Document::DISK, 'path' => $path, 'error' => 'bucket unavailable'],
        ]);
    }
}