<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Http\Controllers\Vendor\AccreditationController;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class VendorDocumentUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_uploaded_file_is_stored_and_recorded(): void
    {
        Storage::fake(Document::DISK);
        Gate::before(fn () => true); // authorization is not what this test is about

        $vendorUser = $this->vendorUser();

        $this->upload($vendorUser);

        $this->assertCount(1, Storage::disk(Document::DISK)->allFiles());
        $this->assertSame(1, DB::table('documents')->count());
    }

    public function test_a_file_whose_record_fails_to_save_is_removed(): void
    {
        Storage::fake(Document::DISK);
        Gate::before(fn () => true);

        $vendorUser = $this->vendorUser();

        // Saving the document record fails after the file has already been stored.
        Document::creating(function () {
            throw new RuntimeException('document record could not be saved');
        });

        try {
            $this->upload($vendorUser);
            $this->fail('The upload should have failed.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(0, DB::table('documents')->count());
        $this->assertSame([], Storage::disk(Document::DISK)->allFiles());
    }

    // ---- Fixtures --------------------------------------------------------

    private function vendorUser(): User
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['role' => 'vendor']);

        $orgId = DB::table('organizations')->insertGetId([
            'type' => 'vendor',
            'legal_name' => 'Vendor Upload Test Inc.',
            'email' => 'vendor@example.test',
        ]);
        DB::table('vendors')->insert([
            'organization_id' => $orgId,
            'accreditation_status' => 'pending',
        ]);
        DB::table('organization_user')->insert([
            'organization_id' => $orgId,
            'user_id' => $user->id,
            'org_role' => 'owner',
        ]);

        return $user->refresh();
    }

    private function upload(User $user): void
    {
        $this->actingAs($user);

        $type = DocumentType::vendorChecklist()[0]['type']->value;

        $request = Request::create('/', 'POST', ['type' => $type], [], [
            'file' => UploadedFile::fake()->create('permit.pdf', 10, 'application/pdf'),
        ]);
        $request->setUserResolver(fn () => $user);

        app(AccreditationController::class)->upload($request);
    }
}