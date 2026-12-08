<?php

namespace Tests\Feature;

use App\Enums\PoStatus;
use App\Enums\PrStatus;
use App\Enums\QuotationStatus;
use App\Http\Controllers\Vendor\OrderController;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RequisitionClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_closing_completes_open_orders_and_leaves_cancelled_ones(): void
    {
        [$pr, $admin, $orders] = $this->scenario([PoStatus::Issued, PoStatus::Acknowledged, PoStatus::Cancelled]);
        $historyBefore = $this->historyCount($pr);

        $pr->transitionTo(PrStatus::Closed, $admin, 'Closure test');

        $this->assertSame('closed', $this->prStatus($pr));
        $this->assertSame('completed', $this->poStatus($orders[0]));
        $this->assertSame('completed', $this->poStatus($orders[1]));
        $this->assertSame('cancelled', $this->poStatus($orders[2]));

        $this->assertSame($historyBefore + 1, $this->historyCount($pr));
        $last = DB::table('pr_status_history')
            ->where('purchase_requisition_id', $pr->id)
            ->orderByDesc('id')
            ->first();
        $this->assertSame('po_issued', $last->from_status);
        $this->assertSame('closed', $last->to_status);
        $this->assertSame($admin->id, (int) $last->changed_by);
        $this->assertSame('Closure test', $last->note);
    }

    public function test_a_failed_history_write_rolls_back_the_requisition_and_orders(): void
    {
        [$pr, , $orders] = $this->scenario([PoStatus::Issued]);
        $historyBefore = $this->historyCount($pr);

        // A user id that does not exist makes the history insert violate its foreign key.
        $ghost = new User();
        $ghost->id = 999999;

        try {
            $pr->transitionTo(PrStatus::Closed, $ghost, 'Rollback test');
            $this->fail('The closure should have failed.');
        } catch (QueryException) {
            // expected
        }

        $this->assertSame('po_issued', $this->prStatus($pr));
        $this->assertSame('issued', $this->poStatus($orders[0]));
        $this->assertSame($historyBefore, $this->historyCount($pr));
    }

    public function test_a_stale_acknowledgement_cannot_reopen_a_completed_order(): void
    {
        [$pr, $admin, $orders, $vendorOrgId] = $this->scenario([PoStatus::Issued]);
        $vendorUser = $this->vendorOwner($vendorOrgId);

        // The vendor opened the order while it was still issued...
        $stale = PurchaseOrder::find($orders[0]->id);
        $this->assertSame(PoStatus::Issued, $stale->status);

        // ...and the request was closed before they pressed Acknowledge.
        $pr->transitionTo(PrStatus::Closed, $admin, 'Closed while the vendor had the page open');
        $this->assertSame('completed', $this->poStatus($orders[0]));

        $this->acknowledgeAs($vendorUser, $stale);

        $this->assertSame('completed', $this->poStatus($orders[0]));
    }

    public function test_a_vendor_can_still_acknowledge_an_open_order(): void
    {
        [, , $orders, $vendorOrgId] = $this->scenario([PoStatus::Issued]);
        $vendorUser = $this->vendorOwner($vendorOrgId);

        $this->acknowledgeAs($vendorUser, PurchaseOrder::find($orders[0]->id));

        $this->assertSame('acknowledged', $this->poStatus($orders[0]));
    }

    // ---- Fixtures --------------------------------------------------------

    /**
     * A customer, a vendor and an admin, plus one requisition at po_issued
     * with one purchase order per requested status.
     *
     * @param  array<int, PoStatus>  $orderStatuses
     * @return array{0: PurchaseRequisition, 1: User, 2: array<int, PurchaseOrder>, 3: int}
     */
    private function scenario(array $orderStatuses): array
    {
        $admin = $this->makeUser('admin');
        $customer = $this->makeUser('client');
        $clientOrgId = $this->makeOrganization('client', 'Closure Test Customer Inc.');
        $vendorOrgId = $this->makeOrganization('vendor', 'Closure Test Vendor Inc.');
        $vendorId = DB::table('vendors')->insertGetId([
            'organization_id' => $vendorOrgId,
            'accreditation_status' => 'accredited',
        ]);

        $pr = PurchaseRequisition::create([
            'organization_id' => $clientOrgId,
            'requested_by' => $customer->id,
            'title' => 'Closure test request',
        ]);
        $pr->forceFill(['status' => PrStatus::PoIssued])->save();

        $quotation = Quotation::create([
            'purchase_requisition_id' => $pr->id,
            'vendor_id' => $vendorId,
            'total_amount' => 1000,
            'status' => QuotationStatus::Awarded,
        ]);

        $orders = [];
        foreach ($orderStatuses as $status) {
            $orders[] = PurchaseOrder::create([
                'purchase_requisition_id' => $pr->id,
                'quotation_id' => $quotation->id,
                'vendor_id' => $vendorId,
                'amount' => 1000,
                'status' => $status,
                'issued_at' => now(),
            ]);
        }

        return [$pr, $admin, $orders, $vendorOrgId];
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['role' => $role]);

        return $user->refresh();
    }

    private function makeOrganization(string $type, string $name): int
    {
        return DB::table('organizations')->insertGetId([
            'type' => $type,
            'legal_name' => $name,
            'email' => 'org@example.test',
        ]);
    }

    private function vendorOwner(int $vendorOrgId): User
    {
        $user = $this->makeUser('vendor');
        DB::table('organization_user')->insert([
            'organization_id' => $vendorOrgId,
            'user_id' => $user->id,
            'org_role' => 'owner',
        ]);

        return $user->refresh();
    }

    /** Call the real controller with a model loaded earlier, as a slow request would. */
    private function acknowledgeAs(User $user, PurchaseOrder $order): void
    {
        $request = Request::create('/', 'POST');
        $request->setUserResolver(fn () => $user);

        app(OrderController::class)->acknowledge($request, $order);
    }

    private function prStatus(PurchaseRequisition $pr): string
    {
        return (string) DB::table('purchase_requisitions')->where('id', $pr->id)->value('status');
    }

    private function poStatus(PurchaseOrder $order): string
    {
        return (string) DB::table('purchase_orders')->where('id', $order->id)->value('status');
    }

    private function historyCount(PurchaseRequisition $pr): int
    {
        return DB::table('pr_status_history')->where('purchase_requisition_id', $pr->id)->count();
    }
}