<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceQrChallenge extends Model
{
    protected $fillable = [
        'kiosk_id',
        'created_by_user_id',
        'token_hash',
        'action',
        'expires_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function scans(): HasMany
    {
        return $this->hasMany(AttendanceQrScan::class);
    }
}
