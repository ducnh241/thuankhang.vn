<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Member;
use App\Models\MemberKyc;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Support\AffiliateSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Rút tiền từ ví rút tiền về tài khoản ngân hàng (Step 9, 14/12/2026). Điều kiện tạo lệnh (eligibility / error):
 *   - tài khoản không bị khóa;
 *   - hồ sơ KYC ĐÃ DUYỆT (tài khoản ngân hàng nhận tiền = tài khoản trong KYC, tên chủ TK trùng họ tên CCCD);
 *   - số tiền ≥ "Số tiền rút tối thiểu" (Tham số chung min_withdraw, mặc định 500.000 đ) và ≤ số dư ví rút tiền;
 *   - không có lệnh rút nào đang xử lý (chờ duyệt / đã duyệt chưa chuyển).
 * Tạo lệnh: trừ ví rút tiền ngay (tạm giữ). Kế toán duyệt → chuyển khoản → nhập mã giao dịch ("Đã chuyển khoản"). Từ chối
 * (kèm lý do) hoặc thành viên tự hủy lệnh chờ duyệt → hoàn đủ số tiền vào ví rút tiền. Không trừ thuế / phí khi rút.
 * Khóa: thao tác trên lệnh khóa dòng lệnh trước rồi tới thành viên; tạo lệnh chỉ khóa thành viên → không khóa chéo.
 */
class Withdrawals
{
    public static function minAmount(): int
    {
        return max(1, (int) AffiliateSettings::get('min_withdraw'));
    }

    /**
     * Tình trạng rút tiền của thành viên (trang Rút tiền).
     *
     * @return array{locked: bool, kyc: ?MemberKyc, kyc_approved: bool, balance: int, min: int, open: ?Withdrawal, can: bool}
     */
    public static function eligibility(Member $member): array
    {
        $kyc = $member->kyc()->first();
        $balance = $member->walletBalance(WalletTransaction::WALLET_CASH);
        $min = self::minAmount();
        $open = $member->withdrawals()->open()->latest('id')->first();
        $approved = (bool) $kyc?->isApproved();

        return [
            'locked' => $member->isLocked(), 'kyc' => $kyc, 'kyc_approved' => $approved, 'balance' => $balance, 'min' => $min,
            'open' => $open, 'can' => ! $member->isLocked() && $approved && $open === null && $balance >= $min,
        ];
    }

    /** Lý do không tạo được lệnh rút $amount (null = được). Gọi lại sau khi đã khóa thành viên. */
    public static function error(Member $member, int $amount): ?string
    {
        $balance = $member->walletBalance(WalletTransaction::WALLET_CASH);

        return match (true) {
            $member->isLocked() => 'Tài khoản của bạn đang bị khóa.',
            ! $member->kyc()->where('status', MemberKyc::STATUS_APPROVED)->exists() => 'Bạn cần được duyệt KYC (xác minh tài khoản) trước khi rút tiền.',
            $member->withdrawals()->open()->exists() => 'Bạn đang có một lệnh rút chưa xử lý xong. Vui lòng chờ lệnh đó hoàn tất.',
            $amount < self::minAmount() => 'Số tiền rút tối thiểu '.Money::format(self::minAmount()).'đ.',
            $amount > Wallet::MAX_AMOUNT => 'Số tiền quá lớn.',
            $balance < $amount => 'Số dư ví rút tiền không đủ (còn '.Money::format($balance).'đ).',
            default => null,
        };
    }

    /** Tạo lệnh rút + trừ ví rút tiền (tạm giữ). Trả lệnh, hoặc lý do không tạo được. */
    public static function request(Member $member, int $amount): Withdrawal|string
    {
        $result = DB::transaction(function () use ($member, $amount) {
            $member = Wallet::lock($member->id)->first();
            if ($error = self::error($member, $amount)) {
                return $error;
            }
            $kyc = $member->kyc()->first();
            $withdrawal = Withdrawal::create([
                'code' => Withdrawal::generateCode(), 'member_id' => $member->id, 'amount' => $amount,
                'bank_code' => $kyc->bank_code, 'bank_name' => $kyc->bankName(),
                'bank_account_number' => $kyc->bank_account_number, 'bank_account_name' => $kyc->bank_account_name,
            ]);
            Wallet::post($member, WalletTransaction::WALLET_CASH, WalletTransaction::TYPE_WITHDRAW, -$amount,
                "Rút tiền — lệnh {$withdrawal->code}", ['withdrawal_id' => $withdrawal->id]);
            AuditLog::record('created', $withdrawal, ['old' => null, 'new' => ['amount' => $amount, 'status' => Withdrawal::STATUS_PENDING]],
                "Thành viên {$member->full_name} ({$member->referral_code}) tạo lệnh rút {$withdrawal->code}: ".Money::format($amount).' đ');

            return $withdrawal;
        }, 3);

        if ($result instanceof Withdrawal) {
            StaffNotifier::withdrawalRequested($result);
        }

        return $result;
    }

    /** Thành viên tự hủy lệnh của mình khi còn chờ duyệt → hoàn ví. */
    public static function cancel(Withdrawal $withdrawal, Member $member): bool
    {
        return DB::transaction(function () use ($withdrawal, $member) {
            $withdrawal = Withdrawal::lockForUpdate()->find($withdrawal->id);
            if (! $withdrawal || $withdrawal->member_id !== $member->id || $withdrawal->status !== Withdrawal::STATUS_PENDING) {
                return false;
            }
            $withdrawal->forceFill(['status' => Withdrawal::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
            self::refund($withdrawal, 'Hoàn tiền — thành viên hủy lệnh rút');
            AuditLog::record('updated', $withdrawal, ['old' => ['status' => Withdrawal::STATUS_PENDING], 'new' => ['status' => Withdrawal::STATUS_CANCELLED]],
                "Thành viên hủy lệnh rút {$withdrawal->code}, hoàn ".Money::format($withdrawal->amount).' đ vào ví rút tiền');

            return true;
        }, 3);
    }

    /** Kế toán duyệt lệnh chờ duyệt (chưa chuyển tiền). */
    public static function approve(Withdrawal $withdrawal, User $user): bool
    {
        return DB::transaction(function () use ($withdrawal, $user) {
            $withdrawal = Withdrawal::lockForUpdate()->find($withdrawal->id);
            if (! $withdrawal || $withdrawal->status !== Withdrawal::STATUS_PENDING) {
                return false;
            }
            $withdrawal->forceFill(['status' => Withdrawal::STATUS_APPROVED, 'reviewed_by' => $user->id, 'reviewed_at' => now()])->save();
            AuditLog::record('updated', $withdrawal, ['old' => ['status' => Withdrawal::STATUS_PENDING], 'new' => ['status' => Withdrawal::STATUS_APPROVED]],
                "Duyệt lệnh rút {$withdrawal->code} (".Money::format($withdrawal->amount).' đ), chờ chuyển khoản');

            return true;
        }, 3);
    }

    /** Từ chối lệnh chờ duyệt / đã duyệt chưa chuyển (bắt buộc lý do) → hoàn ví. */
    public static function reject(Withdrawal $withdrawal, User $user, string $reason): bool
    {
        return DB::transaction(function () use ($withdrawal, $user, $reason) {
            $withdrawal = Withdrawal::lockForUpdate()->find($withdrawal->id);
            if (! $withdrawal || ! $withdrawal->isOpen()) {
                return false;
            }
            $old = $withdrawal->status;
            $withdrawal->forceFill([
                'status' => Withdrawal::STATUS_REJECTED, 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'reject_reason' => $reason,
            ])->save();
            self::refund($withdrawal, "Hoàn tiền — lệnh rút {$withdrawal->code} bị từ chối");
            AuditLog::record('updated', $withdrawal, ['old' => ['status' => $old], 'new' => ['status' => Withdrawal::STATUS_REJECTED]],
                "Từ chối lệnh rút {$withdrawal->code}, hoàn ".Money::format($withdrawal->amount).' đ vào ví rút tiền. Lý do: '.$reason);

            return true;
        }, 3);
    }

    /** Đã chuyển khoản cho thành viên (lệnh đã duyệt): lưu mã giao dịch + ghi chú. */
    public static function markPaid(Withdrawal $withdrawal, User $user, string $reference, ?string $note): bool
    {
        return DB::transaction(function () use ($withdrawal, $user, $reference, $note) {
            $withdrawal = Withdrawal::lockForUpdate()->find($withdrawal->id);
            if (! $withdrawal || $withdrawal->status !== Withdrawal::STATUS_APPROVED) {
                return false;
            }
            $withdrawal->forceFill([
                'status' => Withdrawal::STATUS_PAID, 'paid_by' => $user->id, 'paid_at' => now(),
                'payment_reference' => $reference, 'payment_note' => $note,
            ])->save();
            AuditLog::record('updated', $withdrawal, ['old' => ['status' => Withdrawal::STATUS_APPROVED], 'new' => ['status' => Withdrawal::STATUS_PAID]],
                "Đã chuyển khoản lệnh rút {$withdrawal->code}: ".Money::format($withdrawal->amount)." đ, mã giao dịch {$reference}");

            return true;
        }, 3);
    }

    /** Hoàn đủ số tiền lệnh vào ví rút tiền (trong transaction, lệnh đã khóa). */
    private static function refund(Withdrawal $withdrawal, string $note): void
    {
        $member = Wallet::lock($withdrawal->member_id)->first();
        Wallet::post($member, WalletTransaction::WALLET_CASH, WalletTransaction::TYPE_WITHDRAW_REFUND, $withdrawal->amount, $note,
            ['withdrawal_id' => $withdrawal->id]);
    }
}
