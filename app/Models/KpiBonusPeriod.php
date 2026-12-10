<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Ảnh chụp bảng thưởng KPI một tháng (type month, period 2026-11) / một năm (type year, period 2026) lúc kế toán duyệt. Chỉ ghi thêm. */
class KpiBonusPeriod extends Model
{
    public const TYPE_MONTH = 'month';

    public const TYPE_YEAR = 'year';

    protected $fillable = [
        'type', 'period', 'tiers', 'member_count', 'paid_count', 'total_amount', 'cash_total', 'reconsume_total', 'tax_total',
        'fingerprint', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'tiers' => 'array', 'approved_at' => 'datetime', 'member_count' => 'integer', 'paid_count' => 'integer',
            'total_amount' => 'integer', 'cash_total' => 'integer', 'reconsume_total' => 'integer', 'tax_total' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Bảng thưởng đã duyệt không được sửa.'));
        static::deleting(fn () => throw new LogicException('Bảng thưởng đã duyệt không được xóa.'));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(KpiBonusLine::class, 'period_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
