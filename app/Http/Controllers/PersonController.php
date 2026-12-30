<?php

namespace App\Http\Controllers;

use App\Models\AccountingInvoice;
use App\Models\Person;
use App\Models\Voucher;
use Illuminate\Http\Request;

class PersonController extends Controller
{
    private function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'phone' => 'required|regex:/^\+?[0-9 ()-]{7,30}$/',
            'type' => 'required|in:customer,supplier,both',
            'notes' => 'nullable|string|max:2000',
        ];
    }

    public function index(Request $r)
    {
        $v = $r->validate([
            'search' => 'sometimes|string|max:100',
            'type' => 'sometimes|in:customer,supplier,both',
        ]);

        return Person::query()
            ->when(isset($v['type']), fn ($q) => $q->whereIn('type', [$v['type'], 'both']))
            ->when(isset($v['search']), fn ($q) => $q->where(
                fn ($q) => $q->where('name', 'like', '%'.$v['search'].'%')
                    ->orWhere('phone', 'like', '%'.$v['search'].'%')
            ))
            ->withCount('invoices')
            ->orderBy('name')
            ->paginate(100);
    }

    public function store(Request $r)
    {
        return response()->json(Person::create($r->validate($this->rules())), 201);
    }

    public function update(Request $r, int $id)
    {
        $person = Person::findOrFail($id);
        $person->update($r->validate($this->rules()));

        return $person;
    }

    /**
     * Full account statement: every invoice linked to the person plus the
     * totals of what they owe the workshop and what the workshop owes them.
     */
    public function show(int $id)
    {
        $person = Person::withCount('invoices')->findOrFail($id);
        $invoices = AccountingInvoice::with('lines.item:id,name,sku')
            ->where('person_id', $person->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $vouchers = Voucher::where('person_id', $person->id)->latest()->get();

        $sales = 0.0;
        $purchases = 0.0;
        $balance = 0.0;
        $statement = $invoices->map(function (AccountingInvoice $invoice) use (&$sales, &$purchases, &$balance) {
            $amount = (float) $invoice->total_usd;
            // Positive amounts increase what the person owes the workshop;
            // supplier purchases do the opposite.
            $direction = match ($invoice->type) {
                'sale', 'repair', 'purchase_return' => 1,
                default => -1,
            };
            if (in_array($invoice->type, ['sale', 'repair'], true)) {
                $sales += $amount;
            } elseif ($invoice->type === 'sale_return') {
                $sales -= $amount;
            } elseif ($invoice->type === 'purchase') {
                $purchases += $amount;
            } elseif ($invoice->type === 'purchase_return') {
                $purchases -= $amount;
            }
            $balance += $direction * $amount;

            return [
                'id' => $invoice->id,
                'type' => $invoice->type,
                'invoice_number' => $invoice->invoice_number,
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
                'total' => $invoice->total,
                'total_usd' => $invoice->total_usd,
                'direction' => $direction,
                'running_balance_usd' => round($balance, 2),
                'created_at' => $invoice->created_at,
                'lines' => $invoice->lines->map(fn ($line) => [
                    'inventory_item_id' => $line->inventory_item_id,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unit_price,
                    'line_total' => $line->line_total,
                    'item' => $line->item?->only(['id', 'name', 'sku']),
                ])->values(),
            ];
        })->values();
        $balances = ['SYP' => 0.0, 'USD' => 0.0];
        foreach ($invoices as $invoice) {
            $direction = in_array($invoice->type, ['sale', 'repair', 'purchase_return'], true) ? 1 : -1;
            $balances[$invoice->currency] = ($balances[$invoice->currency] ?? 0) + $direction * (float) $invoice->total;
        }
        $voucherEntries = $vouchers->map(function (Voucher $voucher) use (&$balances) {
            $direction = $voucher->type === 'receipt' ? -1 : 1;
            $balances[$voucher->currency] = ($balances[$voucher->currency] ?? 0) + $direction * (float) $voucher->amount;
            return ['id' => $voucher->id, 'type' => $voucher->type, 'reference' => $voucher->reference, 'currency' => $voucher->currency, 'amount' => $voucher->amount, 'direction' => $direction, 'created_at' => $voucher->created_at, 'notes' => $voucher->notes, 'invoice_id' => $voucher->invoice_id];
        })->values();

        return [
            'person' => $person,
            'summary' => [
                'sales_usd' => round($sales, 2),
                'purchases_usd' => round($purchases, 2),
                'balance_usd' => round($balance, 2),
                'invoice_count' => $invoices->count(),
                'balances' => ['SYP' => round($balances['SYP'], 2), 'USD' => round($balances['USD'], 2)],
            ],
            'invoices' => $statement,
            'vouchers' => $voucherEntries,
        ];
    }
}
