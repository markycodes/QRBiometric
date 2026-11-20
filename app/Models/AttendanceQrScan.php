<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceQrScan extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'attendance_qr_challenge_id',
        'user_id',
        'attendance_session_id',
        'action',
        'scanned_at',
        'work_date',
    ];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'immutable_datetime',
        ];
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(AttendanceQrChallenge::class, 'attendance_qr_challenge_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
