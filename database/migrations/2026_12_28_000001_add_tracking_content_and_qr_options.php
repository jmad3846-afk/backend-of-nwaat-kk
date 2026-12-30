<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workshop_settings', function (Blueprint $table) {
            $table->text('tracking_welcome_text')->nullable()->after('logo');
            $table->text('tracking_footer_text')->nullable()->after('tracking_welcome_text');
            $table->text('tracking_warranty_notes')->nullable()->after('tracking_footer_text');
            $table->longText('tracking_banner')->nullable()->after('tracking_warranty_notes');
            $table->boolean('tracking_banner_enabled')->default(false)->after('tracking_banner');
            $table->boolean('qr_logo_enabled')->default(true)->after('tracking_banner_enabled');
            $table->boolean('qr_logo_thermal')->default(false)->after('qr_logo_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('workshop_settings', function (Blueprint $table) {
            $table->dropColumn([
                'tracking_welcome_text', 'tracking_footer_text', 'tracking_warranty_notes',
                'tracking_banner', 'tracking_banner_enabled', 'qr_logo_enabled', 'qr_logo_thermal',
            ]);
        });
    }
};
