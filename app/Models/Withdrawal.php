<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lệnh rút tiền từ ví rút tiền về tài khoản ngân hàng (Step 9, 14/12/2026 — App\Services\Withdrawals):
 *   pending (Chờ duyệt — tiền đã trừ khỏi ví, tạm giữ)
 *     → approved (kế toán duyệt) → paid (đã chuyển khoản, nhập mã giao dịch)
 *     → rejected (kế toán từ chối kèm lý do — từ chờ duyệt hoặc đã duyệt chưa chuyển) — hoàn tiền vào ví rút tiền
 *     → cancelled (thành viên tự hủy khi còn chờ duyệt) — hoàn tiền vào ví rút tiền
 * Tài khoản ngân hàng lấy từ hồ sơ KYC đã duyệt, chụp lại vào lệnh lúc tạo. Không trừ thuế / phí khi rút: thuế TNCN 10% đã
 * khấu trừ lúc hoa hồng vào ví (19/11/2026), nên số chuyển cho thành viên = số tiền rút.
 */
class Withdrawal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PAID = 'paid';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING => 'Chờ duyệt',
        self::STATUS_APPROVED => 'Đã duyệt, chờ chuyển khoản',
        self::STATUS_PAID => 'Đã chuyển khoản',
        self::STATUS_REJECTED => 'Bị từ chối',
        self::STATUS_CANCELLED => 'Đã hủy',
    ];

    public const STATUS_COLORS = [
        self::STATUS_PENDING => 'gold', self::STATUS_APPROVED => 'blue', self::STATUS_PAID => 'green',
        self::STATUS_REJECTED => 'red', self::STATUS_CANCELLED => 'default',
    ];

    /** Lệnh còn đang xử lý (tiền đang tạm giữ, chưa chuyển): mỗi thành viên chỉ được có một lệnh như vậy. */
    public const OPEN_STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED];

    public const CODE_PREFIX = 'RUT';

    /** Cùng bảng ký tự với mã đơn: bỏ 0 / O / 1 / I / L cho khỏi gõ nhầm. */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    protected $fillable = ['code', 'member_id', 'amount', 'bank_code', 'bank_name', 'bank_account_number', 'bank_account_name'];

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'reviewed_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /** Bút toán ví của lệnh: trừ khi tạo, hoàn khi từ chối / hủy. */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class)->orderBy('id');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN_STATUSES);
    }

    /** Số tài khoản che bớt cho thành viên xem lại (hiện 4 số cuối). */
    public function maskedAccountNumber(): string
    {
        $number = (string) $this->bank_account_number;

        return str_repeat('•', max(0, strlen($number) - 4)).substr($number, -4);
    }

    /** Sinh mã lệnh chưa dùng: RUT + 8 ký tự. */
    public static function generateCode(): string
    {
        do {
            $code = self::CODE_PREFIX;
            for ($i = 0; $i < 8; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (self::where('code', $code)->exists());

        return $code;
    }
}
