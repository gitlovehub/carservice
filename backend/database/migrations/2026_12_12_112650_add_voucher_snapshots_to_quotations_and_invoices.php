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
        Schema::table('quotations', function (Blueprint $table): void {
            $table->string('voucher_code', 30)->nullable();
            $table->json('voucher_snapshot')->nullable();
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('voucher_code', 30)->nullable();
            $table->json('voucher_snapshot')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn(['voucher_code', 'voucher_snapshot']);
        });

        Schema::table('quotations', function (Blueprint $table): void {
            $table->dropColumn(['voucher_code', 'voucher_snapshot']);
        });
    }
};
