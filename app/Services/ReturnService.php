<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\CreditTransaction;
use App\Models\Customer;
use App\Models\GeneralSetting;
use App\Models\InventoryMovement;
use App\Models\Sale;
use App\Models\SaleLineItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnLineItem;
use App\Models\ReturnReceipt;
use App\Models\SalesSetting;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Processes a return against a completed sale. Sellable items go back to
 * the same batch(es) the original sale drew from; damaged items are
 * restored then immediately written back off, giving a clean two-step
 * audit trail ("returned", then "damaged") instead of silently never
 * touching inventory. Neither of these has a trigger behind it — only the
 * status-sync trigger (sales_returns → sales.status = 'partially_refunded'
 * or 'refunded', depending on whether every line is now fully returned)
 * does — so this service owns both, plus the credit-balance refund the
 * schema also leaves to application code.
 */
class ReturnService
{
    /**
     * The lines of a sale that still have something left to return —
     * one definition shared by every entry point into a refund (the
     * Returns page's own sale picker, and the Sales page's per-row
     * Refund action), rather than each re-deriving "what's left" itself.
     * Expects $sale->lineItems.product already eager-loaded.
     *
     * @return array<int, array{sale_line_item_id: int, product_name: string, unit_price: float, max_returnable: float, original_qty: float, already_returned: float, quantity: string, condition_type: string}>
     */
    /**
     * 0 (the default) means no limit. Shared by processReturn() (the
     * authoritative check — can't be bypassed) and the Returns/Refund
     * screens (an earlier, friendlier "why can't I pick this sale" message
     * before anyone fills out the whole form).
     */
    public function isPastReturnWindow(Sale $sale): bool
    {
        $days = (int) SalesSetting::current()->return_window_days;

        return $days > 0 && $sale->sale_date->copy()->addDays($days)->isPast();
    }

    public function returnableLines(Sale $sale): array
    {
        return $sale->lineItems
            ->map(function ($line) {
                $remaining = $line->remainingReturnableQty();
                $original = (float) $line->quantity;

                return $remaining > 0 ? [
                    'sale_line_item_id' => $line->id,
                    'product_name' => $line->product->name,
                    'unit_price' => (float) $line->unit_price,
                    'max_returnable' => $remaining,
                    'original_qty' => $original,
                    'already_returned' => $original - $remaining,
                    'quantity' => '',
                    'condition_type' => 'sellable',
                ] : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{sale_line_item_id: int, quantity: float|string, condition_type: string}>  $lines
     *
     * @throws RuntimeException if the sale isn't completed (or already partially returned), nothing is selected, or a line exceeds what's still returnable
     */
    public function processReturn(Sale $originalSale, array $lines, ?string $overallReason, User $processedBy): SalesReturn
    {
        // The last line of defence, whichever screen or caller got here.
        if (! $processedBy->canRefundSale($originalSale)) {
            throw new RuntimeException('Only an administrator can refund a sale made by someone else.');
        }

        // Same elevated right that already widens WHICH sales someone can
        // refund (returns,update) also lets them process one past the
        // window — two independent gates (ownership, then window), not one
        // replacing the other; both still apply to a regular cashier.
        if ($this->isPastReturnWindow($originalSale) && ! $processedBy->hasPermission('returns', 'update')) {
            $days = (int) SalesSetting::current()->return_window_days;

            throw new RuntimeException("This sale is outside the {$days}-day return window.");
        }

        // 'partially_refunded'/'refunded' mean "at least one return has
        // already been processed against this sale" — not "nothing left to
        // return". Whether anything is actually still eligible is what the
        // per-line remainingReturnableQty() check (right below, per line)
        // and the "nothing selected" check decide; a voided sale is the
        // only status that's genuinely terminal here.
        if (! in_array($originalSale->status, ['completed', 'partially_refunded', 'refunded'], true)) {
            throw new RuntimeException('Only completed, partially refunded, or already fully-refunded sales can have a return processed against them.');
        }

        $lines = array_values(array_filter($lines, fn ($l) => (float) ($l['quantity'] ?? 0) > 0));

        foreach ($lines as $l) {
            \App\Support\Whole::assert($l['quantity'], 'A returned quantity', 1);
        }

        if (empty($lines)) {
            throw new RuntimeException('Select at least one item to return.');
        }

        return DB::transaction(function () use ($originalSale, $lines, $overallReason, $processedBy) {
            $refundAmount = 0.0;
            $lineData = [];

            foreach ($lines as $line) {
                $saleLineItem = SaleLineItem::where('sale_id', $originalSale->id)
                    ->with(['product', 'batches'])
                    ->findOrFail($line['sale_line_item_id']);

                $quantity = (float) $line['quantity'];
                $conditionType = $line['condition_type'];

                if (! in_array($conditionType, ['sellable', 'damaged'], true)) {
                    throw new RuntimeException('Invalid condition type.');
                }

                $remaining = $saleLineItem->remainingReturnableQty();

                if ($quantity > $remaining) {
                    throw new RuntimeException("Can't return {$quantity} of \"{$saleLineItem->product->name}\" — only {$remaining} eligible.");
                }

                $refundAmount += round($quantity * (float) $saleLineItem->unit_price, 2);

                $lineData[] = [
                    'saleLineItem' => $saleLineItem,
                    'quantity' => $quantity,
                    'conditionType' => $conditionType,
                ];
            }

            $salesReturn = SalesReturn::create([
                'return_number' => SalesReturn::generateReturnNumber(),
                'original_sale_id' => $originalSale->id,
                'processed_by' => $processedBy->id,
                'reason' => $overallReason,
                'refund_amount' => $refundAmount,
                'status' => 'completed',
            ]);

            foreach ($lineData as $line) {
                $returnLineItem = SalesReturnLineItem::create([
                    'return_id' => $salesReturn->id,
                    'sale_line_item_id' => $line['saleLineItem']->id,
                    'product_id' => $line['saleLineItem']->product_id,
                    'quantity' => $line['quantity'],
                    'condition_type' => $line['conditionType'],
                    // No per-line reason collected — the one required
                    // "Overall Reason" on the return already covers why;
                    // a free-text reason per line went in but was never
                    // shown anywhere again, so it was dropped from the form.
                    'reason' => null,
                ]);

                $this->restoreInventory($line['saleLineItem'], $returnLineItem, $line['quantity'], $line['conditionType'], $salesReturn, $processedBy);
            }

            $this->refundCreditIfApplicable($originalSale, $refundAmount, $processedBy);

            // trg_sales_returns_sync_status_ins (AFTER INSERT ON
            // sales_returns) flips the original sale's status to
            // 'partially_refunded' or 'refunded' automatically now that
            // this row exists with status = 'completed', depending on
            // whether every line is now fully returned — not this
            // service's job.

            $this->generateReceipt($salesReturn, $lineData, $originalSale);

            AuditLog::record('create', 'returns', 'SalesReturn', $salesReturn->id);

            return $salesReturn->fresh(['lineItems.product', 'originalSale']);
        });
    }

    private function restoreInventory(SaleLineItem $saleLineItem, SalesReturnLineItem $returnLineItem, float $quantity, string $conditionType, SalesReturn $salesReturn, User $user): void
    {
        $remainingToAllocate = $quantity;

        foreach ($saleLineItem->batches as $allocation) {
            if ($remainingToAllocate <= 0) {
                break;
            }

            // quantity_deducted is this allocation's ORIGINAL, unchanging
            // share of the sale — a line fulfilled from more than one batch
            // can be returned across more than one separate return (a sale
            // stays returnable after a partial return), so without
            // subtracting what earlier returns already restored to this
            // same batch, a second return would credit it all over again:
            // phantom stock in this batch, and the sibling batch that
            // should have received it permanently short.
            $alreadyRestored = (float) DB::table('sales_return_line_item_batches')
                ->join('sales_return_line_items', 'sales_return_line_items.id', '=', 'sales_return_line_item_batches.return_line_item_id')
                ->where('sales_return_line_items.sale_line_item_id', $saleLineItem->id)
                ->where('sales_return_line_item_batches.batch_id', $allocation->batch_id)
                ->sum('sales_return_line_item_batches.quantity');

            $availableToRestore = (float) $allocation->quantity_deducted - $alreadyRestored;

            if ($availableToRestore <= 0) {
                continue;
            }

            $batch = Batch::where('id', $allocation->batch_id)->lockForUpdate()->first();

            if (! $batch) {
                continue;
            }

            $restoreQty = min($availableToRestore, $remainingToAllocate);

            if ($restoreQty <= 0) {
                continue;
            }

            $previousQty = (float) $batch->qty_remaining;
            $afterReturn = $previousQty + $restoreQty;
            $batch->qty_remaining = $afterReturn;
            $batch->save();

            // Which batch these units went back into — lets the realized
            // profit view recover their exact cost instead of an average.
            DB::table('sales_return_line_item_batches')->insert([
                'return_line_item_id' => $returnLineItem->id,
                'batch_id' => $batch->id,
                'quantity' => $restoreQty,
            ]);

            InventoryMovement::create([
                'product_id' => $saleLineItem->product_id,
                'batch_id' => $batch->id,
                'movement_type' => 'return',
                'quantity' => $restoreQty,
                'previous_qty' => $previousQty,
                'new_qty' => $afterReturn,
                'reference_table' => 'sales_returns',
                'reference_id' => $salesReturn->id,
                'reason' => "Returned via {$salesReturn->return_number}",
                'user_id' => $user->id,
            ]);

            if ($conditionType === 'damaged') {
                $afterDamage = $afterReturn - $restoreQty;
                $batch->qty_remaining = $afterDamage;
                $batch->save();

                InventoryMovement::create([
                    'product_id' => $saleLineItem->product_id,
                    'batch_id' => $batch->id,
                    'movement_type' => 'damaged',
                    'quantity' => -$restoreQty,
                    'previous_qty' => $afterReturn,
                    'new_qty' => $afterDamage,
                    'reference_table' => 'sales_returns',
                    'reference_id' => $salesReturn->id,
                    'reason' => "Damaged on return via {$salesReturn->return_number} — written off",
                    'user_id' => $user->id,
                ]);
            }

            $remainingToAllocate -= $restoreQty;
        }
    }

    private function refundCreditIfApplicable(Sale $originalSale, float $refundAmount, User $processedBy): void
    {
        $payment = $originalSale->payment;

        if (! $payment || $payment->paymentMethod->code !== 'credit' || ! $originalSale->customer_id) {
            return;
        }

        $customer = Customer::where('id', $originalSale->customer_id)->lockForUpdate()->first();

        if (! $customer) {
            return;
        }

        $previousBalance = (float) $customer->outstanding_balance;
        $applied = min($previousBalance, $refundAmount);
        $newBalance = $previousBalance - $applied;

        $customer->outstanding_balance = $newBalance;
        $customer->save();

        CreditTransaction::create([
            'customer_id' => $customer->id,
            'sale_id' => $originalSale->id,
            'type' => 'payment',
            'amount' => $applied,
            'balance_after' => $newBalance,
            'created_by' => $processedBy->id,
        ]);
    }

    private function generateReceipt(SalesReturn $salesReturn, array $lineData, Sale $originalSale): void
    {
        $generalSettings = GeneralSetting::current();
        $storeSettings = StoreSetting::current();

        ReturnReceipt::create([
            'return_id' => $salesReturn->id,
            'receipt_number' => $salesReturn->return_number,
            'business_snapshot' => [
                'business_name' => $generalSettings->business_name,
                'address' => $generalSettings->address,
                'contact_phone' => $generalSettings->contactPhoneDisplay(),
                'contact_email' => $generalSettings->contact_email,
                'currency_code' => $generalSettings->currency_code,
                'receipt_business_info' => $storeSettings?->receipt_business_info,
            ],
            'line_items_snapshot' => array_map(fn ($line) => [
                'product_name' => $line['saleLineItem']->product->name,
                'quantity' => (string) $line['quantity'],
                'condition_type' => $line['conditionType'],
                'unit_price' => (string) $line['saleLineItem']->unit_price,
                'subtotal' => (string) round($line['quantity'] * (float) $line['saleLineItem']->unit_price, 2),
            ], $lineData),
            'totals_snapshot' => [
                'original_receipt_number' => $originalSale->receipt_number,
                'refund_amount' => (string) $salesReturn->refund_amount,
            ],
        ]);
    }
}
