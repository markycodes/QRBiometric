<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceSetting extends Model
{
    protected $fillable = [
        'morning_start_time',
        'afternoon_start_time',
        'evening_start_time',
        'morning_late_time',
        'afternoon_late_time',
        'daily_rate',
        'deduction_per_minute',
    ];
}
