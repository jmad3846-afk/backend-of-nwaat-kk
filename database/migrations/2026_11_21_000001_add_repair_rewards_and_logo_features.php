<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $t) {
            // The hash remains the verification source; this encrypted value
            // makes it possible for reception/admin to reprint an old receipt.
            $t->text('security_code')->nullable()->after('security_code_hash');
            $t->timestamp('repair_started_at')->nullable()->after('unlocked_at');
            $t->unsignedInteger('timer_remaining_seconds')->nullable()->after('repair_started_at');
        });

        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('reward_target')->default(10)->after('specialty');
        });

        Schema::table('workshop_settings', function (Blueprint $t) {
            $t->longText('logo')->nullable()->after('address');
        });
    }

    public function down(): void
    {
        Schema::table('workshop_settings', function (Blueprint $t) {
            $t->dropColumn('logo');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('reward_target');
        });
        Schema::table('tickets', function (Blueprint $t) {
            $t->dropColumn(['security_code', 'repair_started_at', 'timer_remaining_seconds']);
        });
    }
};
