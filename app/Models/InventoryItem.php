<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryItem extends Model
{
    protected $attributes = ['active' => true];

    public function transactions()
    {
        return $this->hasMany(InventoryTransaction::class);
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'unit_cost' => 'decimal:2', 'price_syp' => 'decimal:2', 'price_usd' => 'decimal:2', 'sale_price' => 'decimal:2'];
    }
}
