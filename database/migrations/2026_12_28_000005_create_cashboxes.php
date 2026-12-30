<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashboxes', function (Blueprint $table) {
            $table->id();
            $table->string('currency', 3)->unique();
            $table->string('name');
            $table->decimal('opening_balance', 14, 2)->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        DB::table('cashboxes')->insert([
            ['currency' => 'SYP', 'name' => 'صندوق الليرة السورية', 'opening_balance' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['currency' => 'USD', 'name' => 'صندوق الدولار', 'opening_balance' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void { Schema::dropIfExists('cashboxes'); }
};
