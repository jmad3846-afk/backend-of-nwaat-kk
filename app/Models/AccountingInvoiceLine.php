<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingInvoiceLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2', 'cost_price' => 'decimal:2', 'line_total' => 'decimal:2'];
    }

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
