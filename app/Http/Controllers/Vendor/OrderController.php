<?php

namespace App\Http\Controllers\Vendor;

use App\Enums\OrgRole;
use App\Enums\PoStatus;
use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Receive and review the PO": the vendor confirms they have the order.
 * The officer closing the request later marks the order completed.
 */
class OrderController extends Controller
{
    public function acknowledge(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $organization = $request->user()->organizations->first();
        $vendor = $organization?->vendor ?? abort(403);

        // Their own order only, and only an owner or approver of the vendor company may confirm it.
        abort_unless((int) $order->vendor_id === (int) $vendor->id, 403);
        abort_unless(in_array($request->user()->orgRole($organization), [OrgRole::Owner, OrgRole::Approver], true), 403);

        if ($order->status !== PoStatus::Issued) {
            return back()->with('warning', 'This order has already been acknowledged.');
        }

        $acknowledged = DB::transaction(function () use ($order, $vendor, $request) {
            // Re-read under a row lock: the request may have been closed since this page loaded.
            $locked = PurchaseOrder::query()->whereKey($order->getKey())->lockForUpdate()->first();

            if (! $locked || $locked->status !== PoStatus::Issued) {
                return false;
            }

            $locked->forceFill(['status' => PoStatus::Acknowledged])->save();

            $pr = $locked->purchaseRequisition;
            $pr?->statusHistory()->create([
                'from_status' => $pr->status,
                'to_status' => $pr->status,
                'changed_by' => $request->user()->id,
                'note' => "Purchase order {$locked->po_number} acknowledged by {$vendor->name}",
            ]);
            $pr?->touch();

            return true;
        });

        if (! $acknowledged) {
            return back()->with('warning', 'This order can no longer be acknowledged. It has already been acknowledged or completed.');
        }

        return back()->with('success', "Order {$order->po_number} acknowledged. Your procurement agent can see it on the request.");
    }
}
