<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $t) {
            $t->decimal('sale_price', 12, 2)->default(0)->after('unit_cost');
        });
        Schema::table('workshop_settings', function (Blueprint $t) {
            $t->timestamp('inventory_locked_at')->nullable()->after('logo');
        });
        Schema::create('accounting_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('type', 30)->index();
            $t->string('invoice_number', 80)->nullable()->index();
            $t->string('counterparty_name')->nullable();
            $t->foreignId('original_invoice_id')->nullable()->constrained('accounting_invoices')->restrictOnDelete();
            $t->foreignId('ticket_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->string('currency', 3)->default('USD');
            $t->decimal('exchange_rate', 14, 2)->default(1);
            $t->decimal('total', 14, 2)->default(0);
            $t->decimal('total_usd', 14, 2)->default(0);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('accounting_invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained('accounting_invoices')->cascadeOnDelete();
            $t->foreignId('inventory_item_id')->nullable()->constrained('inventory_items')->restrictOnDelete();
            $t->string('description')->nullable();
            $t->unsignedInteger('quantity')->default(1);
            $t->decimal('unit_price', 14, 2)->default(0);
            $t->decimal('cost_price', 14, 2)->default(0);
            $t->decimal('line_total', 14, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('cash_transactions', function (Blueprint $t) {
            $t->id();
            $t->string('box', 3);
            $t->string('direction', 3);
            $t->string('category', 30);
            $t->decimal('amount', 14, 2);
            $t->decimal('exchange_rate', 14, 2)->default(1);
            $t->string('description')->nullable();
            $t->foreignId('invoice_id')->nullable()->constrained('accounting_invoices')->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('transfer_key', 80)->nullable()->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transactions');
        Schema::dropIfExists('accounting_invoice_lines');
        Schema::dropIfExists('accounting_invoices');
        Schema::table('workshop_settings', fn (Blueprint $t) => $t->dropColumn('inventory_locked_at'));
        Schema::table('inventory_items', fn (Blueprint $t) => $t->dropColumn('sale_price'));
    }
};
