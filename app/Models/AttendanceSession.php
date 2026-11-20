<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceSession extends Model
{
    protected $fillable = [
        'user_id',
        'work_date',
        'clock_in',
        'clock_out',
        'morning_clock_in',
        'morning_clock_out',
        'afternoon_clock_in',
        'afternoon_clock_out',
        'evening_clock_in',
        'evening_clock_out',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date:Y-m-d',
            'clock_in' => 'immutable_datetime',
            'clock_out' => 'immutable_datetime',
            'morning_clock_in' => 'immutable_datetime',
            'morning_clock_out' => 'immutable_datetime',
            'afternoon_clock_in' => 'immutable_datetime',
            'afternoon_clock_out' => 'immutable_datetime',
            'evening_clock_in' => 'immutable_datetime',
            'evening_clock_out' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
