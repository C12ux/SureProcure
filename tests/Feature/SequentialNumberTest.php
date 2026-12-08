<?php

namespace Tests\Feature;

use App\Enums\PoStatus;
use App\Enums\QuotationStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SequentialNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_requisitions_get_distinct_consecutive_numbers(): void
    {
        $year = now()->year;

        $numbers = [];
        foreach (range(1, 5) as $i) {
            $numbers[] = $this->makeRequisition()->pr_number;
        }

        $this->assertSame([
            "PR-{$year}-0001", "PR-{$year}-0002", "PR-{$year}-0003",
            "PR-{$year}-0004", "PR-{$year}-0005",
        ], $numbers);
    }

    public function test_purchase_orders_have_their_own_sequence(): void
    {
        $year = now()->year;

        // Requisition numbers must not affect order numbers.
        $this->makeRequisition();
        $pr = $this->makeRequisition();
        $quotation = $this->makeQuotation($pr);

        $first = $this->makeOrder($pr, $quotation);
        $second = $this->makeOrder($pr, $quotation);

        $this->assertSame("PO-{$year}-0001", $first->po_number);
        $this->assertSame("PO-{$year}-0002", $second->po_number);
    }

    public function test_a_number_set_on_purpose_is_kept_and_the_sequence_continues_from_it(): void
    {
        $year = now()->year;

        $pr = new PurchaseRequisition($this->requisitionData());
        $pr->pr_number = "PR-{$year}-0050";
        $pr->save();

        $this->assertSame("PR-{$year}-0050", $pr->fresh()->pr_number);
        $this->assertSame("PR-{$year}-0051", $this->makeRequisition()->pr_number);
    }

    public function test_soft_deleted_requisitions_still_count_toward_the_sequence(): void
    {
        $year = now()->year;

        $this->makeRequisition();
        $second = $this->makeRequisition();
        $second->delete();

        $this->assertSame("PR-{$year}-0003", $this->makeRequisition()->pr_number);
    }

    // ---- Fixtures --------------------------------------------------------

    private function requisitionData(): array
    {
        static $ids = null;

        if ($ids === null || ! DB::table('users')->where('id', $ids['user'])->exists()) {
            $user = User::factory()->create();
            $org = DB::table('organizations')->insertGetId([
                'type' => 'client',
                'legal_name' => 'Sequence Test Customer Inc.',
                'email' => 'sequence@example.test',
            ]);
            $ids = ['user' => $user->id, 'org' => $org];
        }

        return [
            'organization_id' => $ids['org'],
            'requested_by' => $ids['user'],
            'title' => 'Sequence test request',
        ];
    }

    private function makeRequisition(): PurchaseRequisition
    {
        return PurchaseRequisition::create($this->requisitionData());
    }

    private function makeQuotation(PurchaseRequisition $pr): Quotation
    {
        $vendorOrg = DB::table('organizations')->insertGetId([
            'type' => 'vendor',
            'legal_name' => 'Sequence Test Vendor '.uniqid().' Inc.',
            'email' => 'vendor@example.test',
        ]);
        $vendorId = DB::table('vendors')->insertGetId([
            'organization_id' => $vendorOrg,
            'accreditation_status' => 'accredited',
        ]);

        return Quotation::create([
            'purchase_requisition_id' => $pr->id,
            'vendor_id' => $vendorId,
            'total_amount' => 1000,
            'status' => QuotationStatus::Awarded,
        ]);
    }

    private function makeOrder(PurchaseRequisition $pr, Quotation $quotation): PurchaseOrder
    {
        return PurchaseOrder::create([
            'purchase_requisition_id' => $pr->id,
            'quotation_id' => $quotation->id,
            'vendor_id' => $quotation->vendor_id,
            'amount' => 1000,
            'status' => PoStatus::Issued,
            'issued_at' => now(),
        ]);
    }
}