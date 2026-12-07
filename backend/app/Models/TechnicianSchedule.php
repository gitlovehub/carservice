<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['work_date', 'shift_start', 'shift_end', 'is_off', 'note'])]
class TechnicianSchedule extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['is_off' => 'boolean'];
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(TechnicianProfile::class, 'technician_id');
    }
}
