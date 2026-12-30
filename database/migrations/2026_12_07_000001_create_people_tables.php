<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('people', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('phone', 30)->index();
            // customer = buys from the workshop, supplier = sells to it,
            // both = one person acting in either role.
            $t->string('type', 20)->default('customer')->index();
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::table('accounting_invoices', function (Blueprint $t) {
            $t->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('accounting_invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('person_id');
        });
        Schema::dropIfExists('people');
    }
};
