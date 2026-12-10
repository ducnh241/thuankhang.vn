<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Bậc thưởng cuối năm theo doanh số nhóm nhỏ CẢ NĂM (tính một lần, không cần F1 tối thiểu) — App\Services\KpiBonus. */
class KpiYearTier extends Model
{
    protected $fillable = ['min_amount', 'max_amount', 'rate_percent'];

    protected function casts(): array
    {
        return ['min_amount' => 'integer', 'max_amount' => 'integer', 'rate_percent' => 'decimal:2'];
    }
}
