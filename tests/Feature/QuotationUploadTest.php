<?php

namespace Tests\Feature;

use App\Http\Controllers\Officer\QuotationController;
use App\Models\Document;
use App\Models\PurchaseRequisition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class QuotationUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_quotation_with_a_file_is_saved_and_the_file_is_kept(): void
    {
        Storage::fake(Document::DISK);
        Gate::before(fn () => true); // authorization is not what this test is about

        [$officer, $requisition, $vendorId] = $this->fixtures();

        $this->submitQuotation($officer, $requisition, $vendorId);

        $this->assertCount(1, Storage::disk(Document::DISK)->allFiles());
        $this->assertSame(1, DB::table('quotations')->count());
        $this->assertSame(1, DB::table('documents')->count());
    }

    public function test_a_file_stored_for_a_quotation_that_fails_to_save_is_removed(): void
    {
        Storage::fake(Document::DISK);
        Gate::before(fn () => true);

        [$officer, $requisition, $vendorId] = $this->fixtures();

        // Saving the document record fails after the file has already been stored.
        Document::creating(function () {
            throw new RuntimeException('document record could not be saved');
        });

        try {
            $this->submitQuotation($officer, $requisition, $vendorId);
            $this->fail('The request should have failed.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(0, DB::table('quotations')->count());
        $this->assertSame([], Storage::disk(Document::DISK)->allFiles());
    }

    // ---- Fixtures --------------------------------------------------------

    /** @return array{0: User, 1: PurchaseRequisition, 2: int} */
    private function fixtures(): array
    {
        $officer = User::factory()->create();
        DB::table('users')->where('id', $officer->id)->update(['role' => 'procurement_officer']);

        $customer = User::factory()->create();
        $clientOrgId = DB::table('organizations')->insertGetId([
            'type' => 'client',
            'legal_name' => 'Quotation Upload Customer Inc.',
            'email' => 'customer@example.test',
        ]);
        $vendorOrgId = DB::table('organizations')->insertGetId([
            'type' => 'vendor',
            'legal_name' => 'Quotation Upload Vendor Inc.',
            'email' => 'vendor@example.test',
        ]);
        $vendorId = DB::table('vendors')->insertGetId([
            'organization_id' => $vendorOrgId,
            'accreditation_status' => 'accredited',
        ]);

        $requisition = PurchaseRequisition::create([
            'organization_id' => $clientOrgId,
            'requested_by' => $customer->id,
            'title' => 'Quotation upload test',
        ]);

        return [$officer->refresh(), $requisition, $vendorId];
    }

    private function submitQuotation(User $officer, PurchaseRequisition $requisition, int $vendorId): void
    {
        $this->actingAs($officer);

        $request = Request::create('/', 'POST', [
            'vendor_id' => $vendorId,
            'total_amount' => 1000,
        ], [], ['file' => UploadedFile::fake()->create('quotation.pdf', 10, 'application/pdf')]);
        $request->setUserResolver(fn () => $officer);

        app(QuotationController::class)->store($request, $requisition);
    }
}