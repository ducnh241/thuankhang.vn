<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Một dòng sổ hoa hồng (bảng commission_ledger): hoa hồng giới thiệu (tầng F1) của một đơn đã thanh toán cho người giới
 * thiệu trực tiếp của người mua. Lưu snapshot lúc tính (cấp, tỉ lệ, phí doanh nghiệp, cơ sở). Chỉ ghi thêm — do
 * App\Services\CommissionEngine tạo.
 *
 * Từ 10/12/2026 chỉ còn hoa hồng F1 (bỏ hẳn F2). Lệnh commissions:recalculate tính lại đơn cũ theo bảng mới: dòng cũ được
 * đánh dấu superseded_at (vẫn giữ để đối chiếu), dòng mới có revision tăng dần. Mặc định mọi truy vấn chỉ thấy dòng còn
 * hiệu lực (global scope "current"); xem cả dòng đã tính lại bằng withSuperseded().
 */
class Commission extends Model
{
    public const UPDATED_AT = null;

    public const STATUS_CREDITED = 'credited';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUSES = [self::STATUS_CREDITED => 'Đã cộng ví', self::STATUS_SKIPPED => 'Không được nhận'];

    /** Tầng đang tính hoa hồng (chỉ F1 — người giới thiệu trực tiếp của người mua). */
    public const TIERS = ['F1' => 'F1 (trực tiếp)'];

    /** Nhãn mọi tầng từng có trong sổ (F2 = dữ liệu cũ trước 10/12/2026, đã bỏ). */
    public const TIER_LABELS = ['F1' => 'F1 (trực tiếp)', 'F2' => 'F2 (gián tiếp — đã bỏ)'];

    protected $table = 'commission_ledger';

    protected $fillable = [
        'order_id', 'buyer_id', 'beneficiary_id', 'tier', 'level_id', 'level_name', 'rate_percent', 'goods_amount',
        'fee_percent', 'base_amount', 'amount', 'reconsume_percent', 'tax_percent', 'cash_amount', 'reconsume_amount',
        'tax_amount', 'status', 'skip_reason', 'revision', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'rate_percent' => 'decimal:2', 'fee_percent' => 'decimal:2', 'reconsume_percent' => 'decimal:2', 'tax_percent' => 'decimal:2',
            'goods_amount' => 'integer', 'base_amount' => 'integer', 'amount' => 'integer',
            'cash_amount' => 'integer', 'reconsume_amount' => 'integer', 'tax_amount' => 'integer',
            'revision' => 'integer', 'superseded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Sổ hoa hồng chỉ ghi thêm, không được sửa.'));
        static::deleting(fn () => throw new LogicException('Sổ hoa hồng chỉ ghi thêm, không được xóa.'));
        // Chỉ dòng còn hiệu lực (chưa bị lệnh commissions:recalculate thay bằng dòng tính lại)
        static::addGlobalScope('current', fn (Builder $query) => $query->whereNull($query->qualifyColumn('superseded_at')));
    }

    /** Gồm cả dòng đã được tính lại (để đối chiếu lịch sử). */
    public function scopeWithSuperseded(Builder $query): void
    {
        $query->withoutGlobalScope('current');
    }

    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    public function tierLabel(): string
    {
        return self::TIER_LABELS[$this->tier] ?? $this->tier;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'buyer_id');
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'beneficiary_id');
    }

    /** Bút toán cộng ví rút tiền của dòng này (chỉ dòng đã cộng ví mới có). */
    public function walletTransaction(): HasOne
    {
        return $this->hasOne(WalletTransaction::class)->where('wallet', WalletTransaction::WALLET_CASH)
            ->where('type', WalletTransaction::TYPE_COMMISSION);
    }

    /** Mọi bút toán ví của dòng này (cả hai ví + bút toán chia lại dữ liệu cũ). */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /** "70%" — tỉ lệ vào ví rút tiền = 100% − tái tiêu dùng − thuế TNCN. */
    public function cashPercent(): string
    {
        return number_format(100 - (float) $this->reconsume_percent - (float) $this->tax_percent, 2, '.', '');
    }

    public function scopeCredited(Builder $query): void
    {
        $query->where('status', self::STATUS_CREDITED);
    }

    public function isCredited(): bool
    {
        return $this->status === self::STATUS_CREDITED;
    }

    /** "10%" / "7,5%" — bỏ số 0 thừa. */
    public static function percentLabel(string|float|null $percent): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format((float) $percent, 2, '.', ''), '0'), '.')).'%';
    }
}
