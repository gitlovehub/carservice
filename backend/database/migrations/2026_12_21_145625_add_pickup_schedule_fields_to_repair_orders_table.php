<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('repair_orders', function (Blueprint $table) {
            $table->date('pickup_scheduled_date')->nullable();
            $table->time('pickup_scheduled_time')->nullable();
            $table->timestamp('pickup_email_sent_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('repair_orders', function (Blueprint $table) {
            $table->dropColumn(['pickup_scheduled_date', 'pickup_scheduled_time', 'pickup_email_sent_at']);
        });
    }
};
