<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['assignment_id', 'actor_id', 'event_type', 'occurred_at', 'old_values', 'new_values', 'reason'])]
class WorkItemAssignmentEvent extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(WorkItemAssignment::class, 'assignment_id');
    }
}
