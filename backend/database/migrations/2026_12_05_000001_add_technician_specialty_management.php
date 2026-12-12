<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('specialties', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->char('normalized_name', 64)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('technician_profiles', function (Blueprint $table): void {
            $table->unsignedTinyInteger('experience_years')->nullable();
        });

        Schema::table('services', function (Blueprint $table): void {
            $table->boolean('specialty_requirements_configured')->default(false);
        });

        Schema::create('specialty_technician_profile', function (Blueprint $table): void {
            $table->foreignId('technician_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('specialty_id')->constrained()->restrictOnDelete();
            $table->string('level', 16)->nullable();
            $table->primary(['technician_profile_id', 'specialty_id'], 'stp_primary');
            $table->index('specialty_id', 'stp_specialty_index');
        });

        Schema::create('service_specialty', function (Blueprint $table): void {
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->foreignId('specialty_id')->constrained()->restrictOnDelete();
            $table->string('minimum_level', 16);
            $table->primary(['service_id', 'specialty_id'], 'service_specialty_primary');
            $table->index('specialty_id', 'service_specialty_index');
        });

        $now = now();
        $names = ['Bảo dưỡng tổng quát', 'Động cơ', 'Gầm - Phanh - Lốp', 'Điện - Điều hòa', 'Hộp số', 'Đồng sơn'];
        DB::table('specialties')->insert(array_map(static fn (string $name) => [
            'name' => $name,
            'normalized_name' => hash('sha256', Str::lower($name)),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], $names));
    }

    public function down(): void
    {
        Schema::dropIfExists('service_specialty');
        Schema::dropIfExists('specialty_technician_profile');
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn('specialty_requirements_configured'));
        Schema::table('technician_profiles', fn (Blueprint $table) => $table->dropColumn('experience_years'));
        Schema::dropIfExists('specialties');
    }
};
