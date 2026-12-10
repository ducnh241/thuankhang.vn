<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Một thành viên trong bảng thưởng KPI đã duyệt: hai nhánh (chuyển sang + mới), nhóm nhỏ, F1, bậc, thưởng, phần chuyển sang kỳ
 * sau, trạng thái (KpiBonus::STATUSES).
 */
class KpiBonusLine extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'period_id', 'member_id', 'carry_in_left', 'carry_in_right', 'new_left', 'new_right', 'small_amount', 'small_side',
        'carry_out_left', 'carry_out_right', 'f1_count', 'required_f1', 'rate_percent', 'amount', 'cash_amount', 'reconsume_amount',
        'tax_amount', 'status', 'note', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'carry_in_left' => 'integer', 'carry_in_right' => 'integer', 'new_left' => 'integer', 'new_right' => 'integer',
            'small_amount' => 'integer', 'carry_out_left' => 'integer', 'carry_out_right' => 'integer', 'f1_count' => 'integer',
            'required_f1' => 'integer', 'amount' => 'integer', 'cash_amount' => 'integer', 'reconsume_amount' => 'integer', 'tax_amount' => 'integer',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(KpiBonusPeriod::class, 'period_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'kpi_bonus_line_id');
    }
}
