<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Level;
use App\Models\LevelHistory;
use App\Models\Member;
use App\Models\WalletTransaction;
use App\Support\AffiliateSettings;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Thành viên nội bộ (chủ dự án yêu cầu 31/12/2026): quản trị chọn người ở Affiliate → Thành viên nội bộ. Người được chọn
 * không cần mua gói hay có F1:
 *   - kích hoạt tài khoản ngay (nếu chưa) và lên thẳng cấp nội bộ (cấu hình trên trang, mặc định "Đại lý") — chỉ nâng,
 *     ai đang ở cấp cao hơn thì giữ; về sau vẫn lên cấp cao hơn bình thường khi tự mua đủ mốc;
 *   - hoa hồng, ví, rút tiền (vẫn cần KYC), KPI… tính như mọi thành viên cùng cấp;
 *   - CẤP BÙ hoa hồng các đơn F1 đã thanh toán trước đó mà họ "không được nhận" vì chưa kích hoạt / cấp chưa có hoa hồng:
 *     dòng cũ đánh dấu superseded_at, thêm dòng mới (revision + 1) theo cấp nội bộ và bảng tỉ lệ hiện hành, cộng ví bằng
 *     bút toán commission_adjust — giống hệt cách tính lại ở commissions:recalculate.
 * Bỏ khỏi danh sách: chỉ bỏ nhãn nội bộ, GIỮ NGUYÊN cấp và hoa hồng đã nhận (Phase 1 không hạ cấp).
 * Đổi cấp nội bộ: nâng mọi thành viên nội bộ đang thấp hơn cấp mới (hạ cấp nội bộ không hạ ai).
 */
class InternalMembers
{
    /** Cấp nội bộ: cấp đã chọn (đang bật), chưa chọn thì cấp tên "Đại lý". */
    public static function level(): ?Level
    {
        $id = AffiliateSettings::get('internal_level_id');

        return ($id ? Level::where('active', true)->find($id) : null)
            ?? Level::where('active', true)->where('name', 'Đại lý')->first();
    }

    /** Các cấp chọn được: cấp đang bật có hưởng hoa hồng (mốc > 0). */
    public static function levelOptions(): Collection
    {
        return Level::earning()->where('active', true)->values();
    }

    /**
     * Thêm vào danh sách nội bộ. Trả về ['level' => cấp sau khi thêm, 'paid' => số dòng cấp bù, 'amount' => tổng hoa hồng
     * cấp bù]. Đã là nội bộ thì không làm gì (paid = 0).
     *
     * @return array{level: ?Level, paid: int, amount: int, already: bool}
     */
    public static function add(Member $member, ?string $note = null): array
    {
        return DB::transaction(function () use ($member, $note) {
            $member = Member::lockForUpdate()->findOrFail($member->id);
            if ($member->isInternal()) {
                return ['level' => $member->level, 'paid' => 0, 'amount' => 0, 'already' => true];
            }
            $old = ['level' => $member->level?->name, 'activated_at' => $member->activated_at?->toDateTimeString() ?? 'Chưa kích hoạt'];
            $member->forceFill(['internal_at' => now(), 'activated_at' => $member->activated_at ?? now()])->saveQuietly();
            $to = self::raise($member, self::level());

            AuditLog::record('updated', $member, [
                'old' => ['internal' => 'Không', ...$old],
                'new' => ['internal' => 'Có', 'level' => $member->level?->name, 'activated_at' => $member->activated_at->toDateTimeString()],
            ], 'Thêm vào danh sách thành viên nội bộ'.($to ? " — lên cấp {$to->name}" : '').($note ? ". Ghi chú: {$note}" : ''));

            $back = self::backPay($member);

            return ['level' => $member->level, 'paid' => $back['count'], 'amount' => $back['amount'], 'already' => false];
        });
    }

    /** Bỏ khỏi danh sách nội bộ — giữ cấp, giữ hoa hồng đã nhận. */
    public static function remove(Member $member): void
    {
        DB::transaction(function () use ($member) {
            $member = Member::lockForUpdate()->findOrFail($member->id);
            if (! $member->isInternal()) {
                return;
            }
            $member->forceFill(['internal_at' => null])->saveQuietly();
            AuditLog::record('updated', $member, ['old' => ['internal' => 'Có'], 'new' => ['internal' => 'Không']],
                'Bỏ khỏi danh sách thành viên nội bộ (giữ nguyên cấp '.($member->level?->name ?? '—').' và hoa hồng đã nhận)');
        });
    }

    /** Đổi cấp nội bộ; nâng các thành viên nội bộ đang thấp hơn. Trả về số người được nâng. */
    public static function setLevel(Level $level): int
    {
        return DB::transaction(function () use ($level) {
            AffiliateSettings::save(['internal_level_id' => $level->id]);
            $raised = 0;
            foreach (Member::whereNotNull('internal_at')->orderBy('id')->lockForUpdate()->get() as $member) {
                $raised += self::raise($member, $level) ? 1 : 0;
            }

            return $raised;
        });
    }

    /** Nâng $member lên $level nếu đang thấp hơn (ghi vết lên cấp). Trả về cấp mới, hoặc null nếu không đổi. */
    private static function raise(Member $member, ?Level $level): ?Level
    {
        $from = $member->level;
        if (! $level || ($from && $from->threshold_amount >= $level->threshold_amount)) {
            return null;
        }
        $member->forceFill(['level_id' => $level->id])->saveQuietly();
        $member->setRelation('level', $level);
        LevelHistory::create([
            'member_id' => $member->id, 'from_level_id' => $from?->id, 'to_level_id' => $level->id,
            'order_id' => null, 'cumulative_after' => (int) $member->cumulative_amount, 'note' => 'Thành viên nội bộ',
        ]);
        AuditLog::record('updated', $member, ['old' => ['level' => $from?->name], 'new' => ['level' => $level->name]],
            'Thành viên nội bộ: lên cấp '.($from?->name ?? '—')." → {$level->name}");

        return $level;
    }

    /**
     * Cấp bù các dòng hoa hồng F1 "không được nhận" (chưa kích hoạt / cấp 0%) của $member theo cấp hiện tại. Gọi trong
     * transaction, $member đã khóa.
     *
     * @return array{count: int, amount: int}
     */
    public static function backPay(Member $member): array
    {
        $lines = Commission::with('order')->where('beneficiary_id', $member->id)->where('status', Commission::STATUS_SKIPPED)
            ->where(fn ($q) => $q->where('skip_reason', 'like', 'Người hưởng chưa kích hoạt%')->orWhere('skip_reason', 'like', 'Cấp % chưa có hoa hồng%'))
            ->orderBy('id')->get();
        $count = $total = 0;
        foreach ($lines as $old) {
            $new = $old->order ? CommissionEngine::recalculation($old->order, $old) : null;
            if (! $new || $new[0]->id !== $member->id || $new[1]['status'] !== Commission::STATUS_CREDITED) {
                continue;
            }
            Commission::whereKey($old->id)->update(['superseded_at' => now()]);
            $revision = (int) Commission::withSuperseded()->where('order_id', $old->order_id)->max('revision') + 1;
            $line = Commission::create([...$new[1], 'revision' => $revision]);
            $order = $old->order;
            foreach ([WalletTransaction::WALLET_CASH => $line->cash_amount, WalletTransaction::WALLET_RECONSUME => $line->reconsume_amount] as $wallet => $amount) {
                if ($amount > 0) {
                    WalletTransaction::create([
                        'member_id' => $member->id, 'wallet' => $wallet, 'type' => WalletTransaction::TYPE_COMMISSION_ADJUST,
                        'amount' => $amount, 'balance_after' => $member->walletBalance($wallet) + $amount,
                        'commission_id' => $line->id, 'order_id' => $order->id, 'created_at' => now(),
                        'note' => "Cấp bù hoa hồng F1 đơn {$order->code} — thành viên nội bộ ({$line->level_name})"
                            .($wallet === WalletTransaction::WALLET_RECONSUME ? ' — phần tái tiêu dùng' : ''),
                    ]);
                }
            }
            AuditLog::record('updated', $order, [
                'old' => ['commissions' => ["F1 #{$member->id}: 0 ({$old->skip_reason})"]],
                'new' => ['commissions' => ["F1 #{$member->id}: {$line->amount}"]],
            ], "Cấp bù hoa hồng F1 đơn {$order->code} cho thành viên nội bộ {$member->full_name}: {$line->level_name} "
                .Commission::percentLabel($line->rate_percent).' = '.Money::format($line->amount).' đ');
            $count++;
            $total += $line->amount;
        }

        return ['count' => $count, 'amount' => $total];
    }
}
