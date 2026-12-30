<?php

namespace App\Http\Controllers;

use App\Models\AccountingInvoice;
use App\Models\CashTransaction;
use App\Models\Cashbox;
use App\Models\Person;
use App\Models\Voucher;
use App\Models\VoucherAllocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VoucherController extends Controller
{
    public function store(Request $r)
    {
        $v = $r->validate([
            'type' => 'required|in:receipt,payment', 'person_id' => 'nullable|exists:people,id', 'invoice_id' => 'nullable|exists:accounting_invoices,id',
            'currency' => 'required|in:SYP,USD', 'exchange_rate' => 'required|numeric|min:0.0001|max:999999999', 'amount' => 'required|numeric|min:0.01|max:999999999',
            'cashbox' => 'required|in:SYP,USD', 'notes' => 'nullable|string|max:2000',
        ]);
        abort_unless($v['currency'] === $v['cashbox'], 422, 'Cashbox currency must match voucher currency.');
        abort_unless(Cashbox::where('currency', $v['cashbox'])->where('active', true)->exists(), 422, 'Selected cashbox is not active.');
        return DB::transaction(function () use ($r, $v) {
            $person = ! empty($v['person_id']) ? Person::findOrFail($v['person_id']) : null;
            $invoice = ! empty($v['invoice_id']) ? AccountingInvoice::lockForUpdate()->findOrFail($v['invoice_id']) : null;
            abort_if($invoice && $person && $invoice->person_id && $invoice->person_id !== $person->id, 422, 'Invoice does not belong to this counterparty.');
            // Keep allocations currency-safe. Cross-currency settlement must be
            // explicitly converted before posting; never silently mix ledgers.
            abort_if($invoice && $invoice->currency !== $v['currency'], 422, 'Voucher currency must match the invoice currency.');
            $paid = $invoice ? (float) $invoice->paid_amount + (float) $v['amount'] : 0;
            abort_if($invoice && $paid > (float) $invoice->total, 422, 'Voucher exceeds the invoice balance.');
            $voucher = Voucher::create(['reference' => 'V-'.strtoupper(Str::random(12)), 'type' => $v['type'], 'person_id' => $person?->id, 'invoice_id' => $invoice?->id, 'currency' => $v['currency'], 'exchange_rate' => $v['exchange_rate'], 'amount' => $v['amount'], 'cashbox' => $v['cashbox'], 'notes' => $v['notes'] ?? null, 'created_by' => $r->user()->id]);
            CashTransaction::create(['reference' => 'VOUCHER-'.$voucher->reference, 'box' => $v['cashbox'], 'direction' => $v['type'] === 'receipt' ? 'IN' : 'OUT', 'category' => 'voucher', 'amount' => $v['amount'], 'exchange_rate' => $v['exchange_rate'], 'description' => $v['notes'] ?? $voucher->reference, 'invoice_id' => $invoice?->id, 'person_id' => $person?->id, 'user_id' => $r->user()->id]);
            if ($invoice) {
                $invoice->update(['paid_amount' => $paid, 'payment_status' => $paid >= (float) $invoice->total ? 'paid' : 'partial', 'settlement_currency' => $v['currency']]);
                $fx = $invoice->currency === $v['currency'] ? ((float) $v['amount'] / (float) $invoice->exchange_rate) - ((float) $v['amount'] / (float) $v['exchange_rate']) : 0;
                VoucherAllocation::create(['voucher_id' => $voucher->id, 'invoice_id' => $invoice->id, 'amount' => $v['amount'], 'fx_gain_loss' => $fx]);
            }
            return response()->json($voucher->load('allocations'), 201);
        }, 3);
    }

    public function void(Request $r, int $id)
    {
        return DB::transaction(function () use ($r, $id) {
            $voucher = Voucher::lockForUpdate()->findOrFail($id);
            abort_if($voucher->status !== 'posted', 409, 'Voucher is already voided.');
            $voucher->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $r->user()->id]);
            $cash = CashTransaction::where('reference', 'VOUCHER-'.$voucher->reference)->lockForUpdate()->first();
            if ($cash) {
                CashTransaction::firstOrCreate(['reference' => 'REVERSAL-'.$voucher->reference], ['box' => $cash->box, 'direction' => $cash->direction === 'IN' ? 'OUT' : 'IN', 'category' => 'reversal', 'amount' => $cash->amount, 'exchange_rate' => $cash->exchange_rate, 'description' => 'Reversal '.$voucher->reference, 'invoice_id' => $cash->invoice_id, 'person_id' => $cash->person_id, 'user_id' => $r->user()->id]);
            }
            if ($voucher->invoice_id) {
                $invoice = AccountingInvoice::lockForUpdate()->find($voucher->invoice_id);
                if ($invoice) {
                    $paid = max(0, (float) $invoice->paid_amount - (float) $voucher->amount);
                    $invoice->update(['paid_amount' => $paid, 'payment_status' => $paid <= 0 ? 'unpaid' : ($paid >= (float) $invoice->total ? 'paid' : 'partial')]);
                }
            }
            return $voucher;
        }, 3);
    }
}
