<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desks', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 30)->default('RECEPTION')->index();
            $t->foreignId('desk_id')->nullable()->constrained()->restrictOnDelete();
            $t->boolean('active')->default(true);
            $t->string('phone')->nullable();
            $t->string('specialty')->nullable();
        });
        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->string('customer_name');
            $t->string('customer_phone', 30);
            $t->string('brand', 80);
            $t->string('model', 120);
            $t->string('serial_imei', 100)->nullable();
            $t->text('reported_issue');
            $t->text('device_passcode')->nullable();
            $t->string('repair_type', 20);
            $t->string('status', 40)->default('pending_diagnosis')->index();
            $t->text('diagnosis')->nullable();
            $t->text('notes')->nullable();
            $t->json('services')->nullable();
            $t->json('requested_parts')->nullable();
            $t->decimal('estimated_cost', 12, 2)->default(0);
            $t->decimal('parts_cost', 12, 2)->default(0);
            $t->string('security_code_hash');
            $t->string('qr_token', 64)->unique();
            $t->foreignId('desk_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('technician_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('unlocked_at')->nullable();
            $t->timestamp('delivery_due_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
            $t->index(['desk_id', 'status']);
        });
        Schema::create('inventory_items', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('sku', 80)->unique();
            $t->string('category', 100);
            $t->unsignedInteger('stock_quantity');
            $t->unsignedInteger('minimum_warning_limit')->default(2);
            $t->decimal('unit_cost', 12, 2);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('inventory_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_id')->constrained()->restrictOnDelete();
            $t->foreignId('inventory_item_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('quantity');
            $t->decimal('unit_cost', 12, 2);
            $t->timestamps();
        });
        Schema::create('ticket_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('action');
            $t->json('metadata')->nullable();
            $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable()->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['personal_access_tokens', 'ticket_events', 'inventory_transactions', 'inventory_items', 'tickets'] as $table) {
            Schema::dropIfExists($table);
        }Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('desk_id');
            $t->dropColumn(['role', 'active', 'phone', 'specialty']);
        });
        Schema::dropIfExists('desks');
    }
};
