<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->index(['status', 'repair_type', 'created_at'], 'tickets_kanban_status_type_created_index');
            $table->index(['status', 'desk_id', 'created_at'], 'tickets_kanban_status_desk_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('tickets_kanban_status_type_created_index');
            $table->dropIndex('tickets_kanban_status_desk_created_index');
        });
    }
};
