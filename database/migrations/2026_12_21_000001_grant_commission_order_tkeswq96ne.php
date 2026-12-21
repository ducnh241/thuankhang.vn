<?php

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\CommissionRate;
use App\Models\Member;
use App\Models\Order;
use App\Models\WalletTransaction;
use App\Services\CommissionEngine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cấp bù hoa hồng F1 đơn TKESWQ96NE cho Lê Ngọc Huyền (mã giới thiệu K4RX6WA) — chủ dự án duyệt 21/12/2026.
 *
 * Đơn 15.000.000 đ của người được chị giới thiệu được xác nhận thanh toán 17/11/2026 16:35 (giờ VN), sớm hơn lúc tài
 * khoản chị kích hoạt 7 phút → engine ghi "Người hưởng chưa kích hoạt tài khoản lúc đơn được thanh toán" (0 đ), lần tính lại
 * 10/12 giữ nguyên. Chủ dự án quyết định vẫn trả, theo CẤP HIỆN TẠI của chị (Đại lý, F1 15%):
 *   cơ sở 14.250.000 × 15% = 2.137.500 đ → ví rút tiền 1.496.250 · ví tái tiêu dùng 427.500 · thuế TNCN 213.750
 *   (tỉ lệ chia ví / thuế giữ như dòng cũ).
 *
 * Làm giống lệnh commissions:recalculate: dòng cũ (không được nhận) được đánh dấu đã tính lại (vẫn giữ để đối chiếu), thêm
 * dòng mới revision kế tiếp đã cộng ví, hai bút toán "Điều chỉnh hoa hồng (tính lại)" vào ví, một dòng nhật ký trên đơn.
 * Không xoá gì. Chỉ chạy khi dữ liệu đúng như lúc duyệt (đơn đã thanh toán, dòng hiện hành vẫn là "chưa kích hoạt" của đúng
 * người hưởng, cấp hiện tại hưởng 15%) — nên chạy lại / chạy trên DB khác không làm gì. down() không tự thu hồi tiền.
 */
return new class extends Migration
{
    private const ORDER_CODE = 'TKESWQ96NE';

    private const REFERRAL_CODE = 'K4RX6WA';

    private const APPROVED_RATE = '15.00';

    private const SKIP_REASON = 'Người hưởng chưa kích hoạt tài khoản%';

    public function up(): void
    {
        DB::transaction(function () {
            $order = Order::where('code', self::ORDER_CODE)->where('status', Order::STATUS_PAID)->lockForUpdate()->first();
            $member = Member::where('referral_code', self::REFERRAL_CODE)->lockForUpdate()->first();
            if (! $order || ! $member) {
                return;
            }
            $old = Commission::where('order_id', $order->id)->where('tier', 'F1')->whereNull('superseded_at')
                ->where('beneficiary_id', $member->id)->where('status', Commission::STATUS_SKIPPED)
                ->where('skip_reason', 'like', self::SKIP_REASON)->first();
            if (! $old) {
                return;
            }
            $level = $member->level;
            $rate = $level ? CommissionRate::rateFor($level->id, 'F1', now()) : null;
            if ($rate === null || (string) $rate !== self::APPROVED_RATE) {
                Log::warning('Bỏ qua cấp bù hoa hồng đơn '.self::ORDER_CODE.': tỉ lệ F1 hiện tại của người hưởng khác '.self::APPROVED_RATE.'%', ['level' => $level?->name, 'rate' => $rate]);

                return;
            }

            $amount = CommissionEngine::amountOf((int) $old->base_amount, $rate);
            $split = CommissionEngine::split($amount,
                $old->reconsume_percent !== null ? (string) $old->reconsume_percent : null,
                $old->tax_percent !== null ? (string) $old->tax_percent : null);

            Commission::whereKey($old->id)->update(['superseded_at' => now()]);   // sổ chỉ ghi thêm: model chặn save(), như commissions:recalculate
            $line = Commission::create([
                ...$old->only(['order_id', 'buyer_id', 'beneficiary_id', 'tier', 'goods_amount', 'fee_percent', 'base_amount']),
                'revision' => (int) Commission::withSuperseded()->where('order_id', $order->id)->max('revision') + 1,
                'level_id' => $level->id, 'level_name' => $level->name, 'rate_percent' => $rate, 'amount' => $amount,
                'reconsume_percent' => $split['reconsume_percent'], 'tax_percent' => $split['tax_percent'],
                'cash_amount' => $split['cash'], 'reconsume_amount' => $split['reconsume'], 'tax_amount' => $split['tax'],
                'status' => Commission::STATUS_CREDITED, 'skip_reason' => null, 'created_at' => $order->paid_at,
            ]);

            foreach ([WalletTransaction::WALLET_CASH => $split['cash'], WalletTransaction::WALLET_RECONSUME => $split['reconsume']] as $wallet => $value) {
                if ($value <= 0) {
                    continue;
                }
                WalletTransaction::create([
                    'member_id' => $member->id, 'wallet' => $wallet, 'type' => WalletTransaction::TYPE_COMMISSION_ADJUST,
                    'amount' => $value, 'balance_after' => $member->walletBalance($wallet) + $value,
                    'commission_id' => $line->id, 'order_id' => $order->id, 'created_at' => now(),
                    'note' => 'Cấp bù hoa hồng F1 đơn '.$order->code.' (người hưởng kích hoạt sau khi đơn thanh toán — quản trị duyệt 21/12/2026)'
                        .($wallet === WalletTransaction::WALLET_RECONSUME ? ' — phần tái tiêu dùng' : ''),
                ]);
            }

            AuditLog::record('updated', $order, [
                'old' => ['commissions' => ["F1 #{$member->id}: 0 (không được nhận — chưa kích hoạt)"]],
                'new' => ['commissions' => ["F1 #{$member->id}: {$amount}"]],
            ], "Cấp bù hoa hồng F1 đơn {$order->code} cho {$member->full_name} ({$level->name} · ".rtrim(rtrim($rate, '0'), '.').'%): '
                .number_format($amount, 0, ',', '.').' đ — người hưởng kích hoạt sau khi đơn thanh toán, quản trị duyệt trả 21/12/2026.');
        });
    }

    /** Không tự thu hồi tiền đã cộng ví — nếu cần thu hồi, làm bút toán điều chỉnh riêng. */
    public function down(): void {}
};
