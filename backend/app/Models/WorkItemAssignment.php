<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['work_item_id', 'technician_id', 'assigned_by', 'role', 'status', 'planned_start', 'planned_end', 'assigned_at', 'started_at', 'ended_at', 'note'])]
class WorkItemAssignment extends Model
{
    public const LEAD = 'LEAD';

    public const ASSISTANT = 'ASSISTANT';

    public const ASSIGNED = 'ASSIGNED';

    public const IN_PROGRESS = 'IN_PROGRESS';

    public const COMPLETED = 'COMPLETED';

    public const CANCELLED = 'CANCELLED';

    public const REPLACED = 'REPLACED';

    public const RELEASED = 'RELEASED';

    public const ACTIVE = [self::ASSIGNED, self::IN_PROGRESS];

    protected $hidden = ['active_slot', 'lead_slot'];

    protected function casts(): array
    {
        return [
            'planned_start' => 'immutable_datetime',
            'planned_end' => 'immutable_datetime',
            'assigned_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE);
    }

    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(TechnicianProfile::class, 'technician_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(WorkItemAssignmentEvent::class, 'assignment_id');
    }
}
