<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyPayrollItem extends Model
{
    protected $fillable = [
        'user_id',
        'month',
        'overtime_hours',
        'overtime_pay',
        'holiday_pay',
        'night_differential_pay',
        'sss',
        'philhealth',
        'hdmf',
        'loan',
        'withholding_tax',
        'other_deduction',
    ];

    protected function casts(): array
    {
        return [
            'overtime_hours' => 'decimal:2',
            'overtime_pay' => 'decimal:2',
            'holiday_pay' => 'decimal:2',
            'night_differential_pay' => 'decimal:2',
            'sss' => 'decimal:2',
            'philhealth' => 'decimal:2',
            'hdmf' => 'decimal:2',
            'loan' => 'decimal:2',
            'withholding_tax' => 'decimal:2',
            'other_deduction' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
