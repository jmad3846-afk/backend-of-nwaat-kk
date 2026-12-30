<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('currency', 3)->default('SYP')->after('repair_type');
            $table->decimal('exchange_rate', 14, 4)->default(1)->after('currency');
            $table->string('payment_status', 20)->default('unpaid')->index()->after('status');
            $table->string('settlement_mode', 20)->nullable()->after('payment_status');
            $table->foreignId('counterparty_id')->nullable()->after('created_by')->constrained('people')->nullOnDelete();
        });
        Schema::table('accounting_invoices', function (Blueprint $table) {
            $table->string('payment_status', 20)->default('unpaid')->index()->after('total_usd');
            $table->decimal('paid_amount', 14, 2)->default(0)->after('payment_status');
            $table->string('settlement_currency', 3)->nullable()->after('paid_amount');
        });
        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->string('reference', 100)->nullable()->unique()->after('transfer_key');
            $table->foreignId('ticket_id')->nullable()->after('invoice_id')->constrained()->nullOnDelete();
            $table->foreignId('person_id')->nullable()->after('ticket_id')->constrained('people')->nullOnDelete();
            $table->timestamp('voided_at')->nullable()->index();
            $table->foreignId('voided_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 100)->unique();
            $table->string('type', 20); // receipt or payment
            $table->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('accounting_invoices')->nullOnDelete();
            $table->string('currency', 3)->default('SYP');
            $table->decimal('exchange_rate', 14, 4)->default(1);
            $table->decimal('amount', 14, 2);
            $table->string('cashbox', 3)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('posted');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable()->index();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['person_id', 'created_at']);
        });
        Schema::create('voucher_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_id')->constrained('vouchers')->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('accounting_invoices')->nullOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->decimal('fx_gain_loss', 14, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_allocations');
        Schema::dropIfExists('vouchers');
        Schema::table('cash_transactions', function (Blueprint $table) { $table->dropForeign(['voided_by']); $table->dropForeign(['person_id']); $table->dropForeign(['ticket_id']); $table->dropColumn(['reference', 'ticket_id', 'person_id', 'voided_at', 'voided_by']); });
        Schema::table('accounting_invoices', function (Blueprint $table) { $table->dropColumn(['payment_status', 'paid_amount', 'settlement_currency']); });
        Schema::table('tickets', function (Blueprint $table) { $table->dropForeign(['counterparty_id']); $table->dropColumn(['currency', 'exchange_rate', 'payment_status', 'settlement_mode', 'counterparty_id']); });
    }
};
