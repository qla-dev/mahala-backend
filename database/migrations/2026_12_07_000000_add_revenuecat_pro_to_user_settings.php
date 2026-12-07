<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('revenuecat_pro_status')->default(0);
            $table->timestamp('revenuecat_pro_started_at')->nullable();
            $table->timestamp('revenuecat_pro_ends_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn(['revenuecat_pro_status', 'revenuecat_pro_started_at', 'revenuecat_pro_ends_at']);
        });
    }
};
