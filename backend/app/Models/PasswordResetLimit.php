<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasswordResetLimit extends Model
{
    protected $primaryKey = 'account_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'account_id',
        'send_count',
        'send_window_started_at',
        'failed_attempts',
        'locked_until',
    ];

    protected function casts(): array
    {
        return [
            'send_window_started_at' => 'datetime',
            'locked_until' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
