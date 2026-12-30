<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->decimal('price_syp', 14, 2)->default(0)->after('unit_cost');
            $table->decimal('price_usd', 14, 2)->default(0)->after('price_syp');
        });
        DB::table('inventory_items')->update([
            'price_syp' => DB::raw('unit_cost'),
            'price_usd' => DB::raw('unit_cost'),
        ]);
    }

    public function down(): void
    {
        Schema::table('inventory_items', fn (Blueprint $table) => $table->dropColumn(['price_syp', 'price_usd']));
    }
};
