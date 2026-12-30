<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('inventory_items')
            ->where('sale_price', 0)
            ->update(['sale_price' => DB::raw('unit_cost')]);
    }

    public function down(): void
    {
        // Sale prices are business data and should not be reset on rollback.
    }
};
