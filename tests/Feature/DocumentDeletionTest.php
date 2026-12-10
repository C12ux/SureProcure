<?php

namespace Tests\Feature;

use App\Http\Controllers\DocumentController;
use App\Models\Document;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DocumentDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'vendors/1/business_permit/test.pdf';

    public function test_a_failed_bucket_delete_is_recorded_for_recovery(): void
    {
        [$admin, $document] = $this->documentOnAVendor();

        // A bucket that refuses to delete anything.
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('delete')->andThrow(new RuntimeException('bucket unavailable'));
        Storage::set(Document::DISK, $disk);

        $this->destroyAs($admin, $document);

        // The failure must be recorded so the leftover file can be found and removed later.
        $this->assertDatabaseHas('activity_log', ['action' => 'storage.delete_failed']);

        // And the user must not be told the file is fully gone.
        $this->assertNull(session('success'));
        $this->assertNotNull(session('warning'));
    }

    public function test_a_successful_delete_removes_the_file_and_records_no_failure(): void
    {
        [$admin, $document] = $this->documentOnAVendor();

        Storage::fake(Document::DISK);
        Storage::disk(Document::DISK)->put(self::PATH, 'contents');

        $this->destroyAs($admin, $document);

        Storage::disk(Document::DISK)->assertMissing(self::PATH);
        $this->assertDatabaseMissing('activity_log', ['action' => 'storage.delete_failed']);
        $this->assertSame('File removed.', session('success'));
        $this->assertSoftDeleted($document);
    }

    // ---- Fixtures --------------------------------------------------------

    /** @return array{0: User, 1: Document} */
    private function documentOnAVendor(): array
    {
        $admin = User::factory()->create();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();

        $orgId = DB::table('organizations')->insertGetId([
            'type' => 'vendor',
            'legal_name' => 'Document Test Vendor Inc.',
            'email' => 'docs@example.test',
        ]);
        $vendorId = DB::table('vendors')->insertGetId([
            'organization_id' => $orgId,
            'accreditation_status' => 'accredited',
        ]);

        $document = Vendor::find($vendorId)->documents()->create([
            'type' => 'business_permit',
            'original_name' => 'permit.pdf',
            'storage_path' => self::PATH,
            'mime_type' => 'application/pdf',
            'size_bytes' => 8,
            'uploaded_by' => $admin->id,
        ]);

        return [$admin, $document];
    }

    private function destroyAs(User $user, Document $document): void
    {
        $this->actingAs($user);

        $request = Request::create('/', 'DELETE');
        $request->setUserResolver(fn () => $user);

        app(DocumentController::class)->destroy($request, $document);
    }
}