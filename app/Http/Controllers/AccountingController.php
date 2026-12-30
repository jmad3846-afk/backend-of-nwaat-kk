<?php

namespace App\Http\Controllers;

use App\Models\AccountingInvoice;
use App\Models\CashTransaction;
use App\Models\Cashbox;
use App\Models\InventoryItem;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\WorkshopSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AccountingController extends Controller
{
    private function invoiceRules(): array
    {
        return [
            'invoice_number' => 'nullable|string|max:80',
            'counterparty_name' => 'nullable|string|max:255',
            'person_id' => 'nullable|integer|exists:people,id',
            'currency' => 'required|in:USD,SYP',
            'exchange_rate' => 'required|numeric|min:0.0001|max:999999999',
            'original_invoice_id' => 'nullable|integer|exists:accounting_invoices,id',
            'items' => 'required|array|min:1|max:500',
            'items.*.inventory_item_id' => 'required|integer|exists:inventory_items,id',
            'items.*.quantity' => 'required|integer|min:1|max:10000000',
            'items.*.unit_price' => 'required|numeric|min:0|max:999999999',
            'items.*.sale_price' => 'sometimes|numeric|min:0|max:999999999',
        ];
    }

    public function invoices(Request $r)
    {
        return AccountingInvoice::with(['lines.item:id,name,sku', 'person:id,name,phone'])
            ->latest()
            ->paginate(100);
    }

    public function invoice(Request $r, string $type)
    {
        abort_unless(in_array($type, ['purchase', 'sale', 'purchase_return', 'sale_return'], true), 404);
        $v = $r->validate($this->invoiceRules());
        $returnType = str_ends_with($type, '_return');

        return DB::transaction(function () use ($r, $v, $type, $returnType) {
            if ($returnType) {
                $original = AccountingInvoice::lockForUpdate()->findOrFail($v['original_invoice_id'] ?? 0);
                abort_unless(
                    ($type === 'purchase_return' && $original->type === 'purchase')
                    || ($type === 'sale_return' && $original->type === 'sale'),
                    422,
                    'The return must be linked to a matching original invoice.',
                );
                // A return inherits the party of the invoice it reverses.
                $v['person_id'] ??= $original->person_id;
            }

            $person = null;
            if (! empty($v['person_id'])) {
                $person = Person::findOrFail($v['person_id']);
                $expected = in_array($type, ['purchase', 'purchase_return'], true) ? 'supplier' : 'customer';
                abort_unless(
                    in_array($person->type, [$expected, 'both'], true),
                    422,
                    'The linked person cannot be used on this invoice type.',
                );
            }
            $counterpartyName = $v['counterparty_name'] ?? $person?->name;

            $settings = WorkshopSetting::firstOrCreate(['id' => 1], ['name' => 'Nwaat']);
            $items = collect($v['items']);
            $total = 0.0;
            $lines = [];
            foreach ($items as $line) {
                $item = InventoryItem::lockForUpdate()->findOrFail($line['inventory_item_id']);
                $quantity = (int) $line['quantity'];
                if ($type === 'purchase') {
                    abort_unless(array_key_exists('sale_price', $line), 422, 'Sale price is required on purchase invoices.');
                }
                $isSale = in_array($type, ['sale', 'purchase_return'], true);
                if ($isSale) {
                    abort_unless($item->active && $item->stock_quantity >= $quantity, 409, "Insufficient stock for {$item->name}.");
                }
                $lineTotal = (float) $line['unit_price'] * $quantity;
                $total += $lineTotal;
                $lines[] = [
                    'item' => $item,
                    'quantity' => $quantity,
                    'unit_price' => $line['unit_price'],
                    'sale_price' => $line['sale_price'] ?? $item->sale_price,
                    'cost_price' => $isSale ? $item->unit_cost : ((float) $line['unit_price'] / (float) $v['exchange_rate']),
                    'line_total' => $lineTotal,
                ];
            }

            $totalUsd = $v['currency'] === 'USD' ? $total : $total / (float) $v['exchange_rate'];
            $invoice = AccountingInvoice::create([
                'type' => $type,
                'invoice_number' => $v['invoice_number'] ?? null,
                'counterparty_name' => $counterpartyName,
                'person_id' => $person?->id,
                'original_invoice_id' => $v['original_invoice_id'] ?? null,
                'currency' => $v['currency'],
                'exchange_rate' => $v['exchange_rate'],
                'total' => $total,
                'total_usd' => $totalUsd,
                'created_by' => $r->user()->id,
            ]);

            foreach ($lines as $line) {
                $invoice->lines()->create([
                    'inventory_item_id' => $line['item']->id,
                    'description' => $line['item']->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'cost_price' => $line['cost_price'],
                    'line_total' => $line['line_total'],
                ]);
                $delta = in_array($type, ['purchase', 'sale_return'], true)
                    ? $line['quantity']
                    : -$line['quantity'];
                $line['item']->increment('stock_quantity', $delta);
                if ($type === 'purchase') {
                    $line['item']->update([
                        'unit_cost' => $line['unit_price'] / (float) $v['exchange_rate'],
                        'sale_price' => $line['sale_price'],
                    ]);
                }
            }

            $cashDirection = in_array($type, ['purchase', 'sale_return'], true) ? 'OUT' : 'IN';
            CashTransaction::create([
                'box' => $v['currency'],
                'direction' => $cashDirection,
                'category' => $type === 'purchase' || $type === 'purchase_return' ? 'purchase' : 'sale',
                'amount' => $total,
                'exchange_rate' => $v['exchange_rate'],
                'description' => $counterpartyName ?? ucfirst($type),
                'invoice_id' => $invoice->id,
                'user_id' => $r->user()->id,
            ]);

            return $invoice->load('lines.item');
        }, 3);
    }

    public function cashbox()
    {
        $cashboxes = Cashbox::where('active', true)->get()->keyBy('currency');
        $balances = CashTransaction::query()
            ->select('box', 'direction', DB::raw('SUM(amount) as total'))
            ->groupBy('box', 'direction')
            ->get()
            ->groupBy('box');

        $balance = function (string $box) use ($balances, $cashboxes): float {
            $rows = $balances->get($box, collect())->keyBy('direction');
            return (float) ($cashboxes->get($box)?->opening_balance ?? 0) + (float) ($rows->get('IN')->total ?? 0) - (float) ($rows->get('OUT')->total ?? 0);
        };

        return [
            'usd' => $balance('USD'),
            'syp' => $balance('SYP'),
            'transactions' => CashTransaction::latest()->limit(100)->get(),
            'cashboxes' => $cashboxes->values(),
        ];
    }

    public function cashOut(Request $r, string $category)
    {
        abort_unless(in_array($category, ['expense', 'wage'], true), 404);
        $v = $r->validate([
            'box' => 'required|in:USD,SYP',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'exchange_rate' => 'required|numeric|min:0.0001|max:999999999',
            'description' => 'required|string|max:255',
        ]);

        $transaction = CashTransaction::create($v + [
            'direction' => 'OUT',
            'category' => $category,
            'user_id' => $r->user()->id,
        ]);

        return response()->json($transaction, 201);
    }

    public function convert(Request $r)
    {
        $v = $r->validate([
            'from' => 'required|in:USD,SYP',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'exchange_rate' => 'required|numeric|min:0.0001|max:999999999',
        ]);
        $to = $v['from'] === 'USD' ? 'SYP' : 'USD';
        $converted = $v['from'] === 'USD'
            ? (float) $v['amount'] * (float) $v['exchange_rate']
            : (float) $v['amount'] / (float) $v['exchange_rate'];
        $key = (string) Str::uuid();

        return DB::transaction(function () use ($r, $v, $to, $converted, $key) {
            CashTransaction::create([
                'box' => $v['from'], 'direction' => 'OUT', 'category' => 'conversion',
                'amount' => $v['amount'], 'exchange_rate' => $v['exchange_rate'],
                'description' => "Conversion {$v['from']} to {$to}", 'transfer_key' => $key,
                'user_id' => $r->user()->id,
            ]);
            CashTransaction::create([
                'box' => $to, 'direction' => 'IN', 'category' => 'conversion',
                'amount' => $converted, 'exchange_rate' => $v['exchange_rate'],
                'description' => "Conversion {$v['from']} to {$to}", 'transfer_key' => $key,
                'user_id' => $r->user()->id,
            ]);

            return ['from' => $v['from'], 'to' => $to, 'amount' => $v['amount'], 'converted' => $converted, 'exchange_rate' => $v['exchange_rate']];
        }, 3);
    }

    public function profits(Request $r)
    {
        $v = $r->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from']);
        $applyDates = function ($query) use ($v) {
            return $query->when($v['from'] ?? null, fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
                ->when($v['to'] ?? null, fn ($q, $to) => $q->whereDate('created_at', '<=', $to));
        };
        $sales = $applyDates(AccountingInvoice::with('lines')->whereIn('type', ['sale', 'sale_return']))->get();
        $repairs = $applyDates(AccountingInvoice::where('type', 'repair'))->get();
        $cashExpenses = $applyDates(CashTransaction::whereIn('category', ['expense', 'wage']))->get();
        $purchases = $applyDates(CashTransaction::whereIn('category', ['purchase']))->get();
        $salesRevenue = (float) $sales->where('type', 'sale')->sum('total_usd') - (float) $sales->where('type', 'sale_return')->sum('total_usd');
        $salesCost = $sales->sum(function ($invoice) {
            $value = $invoice->lines->sum(fn ($line) => (float) $line->cost_price * $line->quantity);
            return $invoice->type === 'sale_return' ? -$value : $value;
        });
        $repairRevenue = (float) $repairs->sum('total_usd');
        $repairPartsQuery = Ticket::whereNotNull('delivered_at');
        if ($v['from'] ?? null) $repairPartsQuery->whereDate('delivered_at', '>=', $v['from']);
        if ($v['to'] ?? null) $repairPartsQuery->whereDate('delivered_at', '<=', $v['to']);
        $repairPartsCost = (float) $repairPartsQuery->sum('parts_cost');
        $expenses = $cashExpenses->sum(fn ($t) => $t->box === 'USD' ? (float) $t->amount : (float) $t->amount / (float) $t->exchange_rate);
        $purchaseCash = $purchases->sum(fn ($t) => $t->box === 'USD' ? (float) $t->amount : (float) $t->amount / (float) $t->exchange_rate);
        $toDetail = fn ($invoice) => [
            'id' => $invoice->id,
            'number' => $invoice->invoice_number,
            'name' => $invoice->counterparty_name,
            'total' => (float) $invoice->total_usd,
            'date' => $invoice->created_at,
        ];

        return [
            'period' => ['from' => $v['from'] ?? null, 'to' => $v['to'] ?? null],
            'revenues' => [
                'sales' => ['total' => round($salesRevenue, 2), 'count' => $sales->where('type', 'sale')->count(), 'details' => $sales->where('type', 'sale')->map($toDetail)->values()],
                'repairs' => ['total' => round($repairRevenue, 2), 'count' => $repairs->count(), 'details' => $repairs->map($toDetail)->values()],
            ],
            'expenses' => [
                'sold_goods_cost' => round($salesCost, 2),
                'repair_parts_cost' => round($repairPartsCost, 2),
                'operating' => round($expenses, 2),
                'inventory_purchases_cash' => round($purchaseCash, 2),
                'details' => $cashExpenses->map(fn ($t) => ['category' => $t->category, 'description' => $t->description, 'amount' => $t->box === 'USD' ? (float) $t->amount : (float) $t->amount / (float) $t->exchange_rate, 'date' => $t->created_at])->values(),
            ],
            'sales_revenue' => round($salesRevenue, 2),
            'sales_cost' => round($salesCost, 2),
            'repair_revenue' => round($repairRevenue, 2),
            'repair_parts_cost' => round((float) $repairPartsCost, 2),
            'expenses_and_wages' => round($expenses, 2),
            'gross_profit' => round($salesRevenue - $salesCost + $repairRevenue - (float) $repairPartsCost, 2),
            'net_profit' => round($salesRevenue - $salesCost + $repairRevenue - (float) $repairPartsCost - $expenses, 2),
        ];
    }
}
