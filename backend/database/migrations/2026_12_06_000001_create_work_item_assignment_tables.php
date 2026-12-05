<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_item_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('technician_id')->constrained('technician_profiles')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('role', 16);
            $table->string('status', 20);
            // Store garage-local input as UTC without a database-session timezone conversion.
            $table->dateTime('planned_start');
            $table->dateTime('planned_end');
            $table->dateTime('assigned_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $active = "status IN ('ASSIGNED', 'IN_PROGRESS')";
            $table->unsignedTinyInteger('active_slot')->nullable()->storedAs("CASE WHEN {$active} THEN 1 ELSE NULL END");
            $table->unsignedTinyInteger('lead_slot')->nullable()->storedAs("CASE WHEN role = 'LEAD' AND {$active} THEN 1 ELSE NULL END");
            $table->unique(['work_item_id', 'technician_id', 'active_slot'], 'wia_active_technician_unique');
            $table->unique(['work_item_id', 'lead_slot'], 'wia_active_lead_unique');
            $table->index(['technician_id', 'status', 'planned_start', 'planned_end'], 'wia_technician_window');
        });

        Schema::create('work_item_assignment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assignment_id')->constrained('work_item_assignments')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('event_type', 24);
            $table->dateTime('occurred_at');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('reason', 500)->nullable();
            $table->index(['assignment_id', 'occurred_at', 'id'], 'wiae_timeline');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_item_assignment_events');
        Schema::dropIfExists('work_item_assignments');
    }
};
