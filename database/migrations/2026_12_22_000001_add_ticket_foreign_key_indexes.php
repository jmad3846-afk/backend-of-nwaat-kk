<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->index('technician_id', 'tickets_technician_id_index');
            $table->index('created_by', 'tickets_created_by_index');
            $table->index('desk_id', 'tickets_desk_id_index');
            $table->index(['technician_id', 'status'], 'tickets_technician_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('tickets_technician_id_index');
            $table->dropIndex('tickets_created_by_index');
            $table->dropIndex('tickets_desk_id_index');
            $table->dropIndex('tickets_technician_status_index');
        });
    }
};