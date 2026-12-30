<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            // Quantities per inventory item already deducted from stock after
            // the customer approved the repair estimate.
            $table->json('deducted_parts')->nullable()->after('requested_parts');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('deducted_parts');
        });
    }
};
