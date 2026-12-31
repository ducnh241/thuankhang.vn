<?php

namespace App\Services;

use App\Models\Commission;
use App\Models\CommissionRate;
use App\Models\Level;
use App\Models\Member;
use App\Models\Order;
use App\Models\WalletTransaction;
use App\Support\AffiliateSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Engine hoa hồng (Step 8). Mỗi đơn ĐÃ THANH TOÁN sinh tối đa MỘT dòng hoa hồng giới thiệu:
 *   F1 → người giới thiệu trực tiếp của người mua (người mua là F1 của họ), tỉ lệ theo CẤP CỦA NGƯỜI HƯỞNG.
 * Từ 10/12/2026 (chủ dự án chốt) BỎ HẲN hoa hồng F2; bảng mặc định: Khách hàng 0% · Cộng tác viên (mua từ 1tr) 10% ·
 * Đại lý (3tr) 15% · Đại lý cấp 1 (15tr) 20% · Nhà phân phối (100tr) 25% — mốc / tỉ lệ sửa ở Affiliate → Levels / Hoa hồng.
 * Người mua không nhận hoa hồng từ đơn của chính mình.
 *
 *   Cơ sở hoa hồng = tiền hàng của đơn (giá bán, đã gồm thuế; KHÔNG gồm phí giao hàng) × (1 − phí doanh nghiệp)
 *   Hoa hồng       = floor(cơ sở × tỉ lệ)          — tiền là số nguyên đồng, làm tròn xuống từng dòng
 *
 * Giá bán đã gồm thuế nên không tách VAT khi tính (chủ dự án chốt 17/11/2026): 15.000.000 × 95% × 20% = 2.850.000.
 *
 * Chia hoa hồng X (chủ dự án yêu cầu 19/11/2026, tỉ lệ ở Tham số chung — split()):
 *   thuế TNCN        = floor(X × pit_percent)        (10%) — khấu trừ ngay, không vào ví
 *   ví tái tiêu dùng = floor(X × reconsume_percent)  (20%)
 *   ví rút tiền    = X − tái tiêu dùng − thuế      (70%, nhận phần lẻ làm tròn)
 * VD 12.000.000 × 95% × 20% = 2.280.000 → rút được 1.596.000 · tái tiêu dùng 456.000 · thuế 228.000.
 *
 * Tỉ lệ lấy ở phiên bản ma trận hoa hồng có hiệu lực lúc đơn được thanh toán; cấp của người hưởng đọc tại lúc tính. Người
 * hưởng phải đã kích hoạt, không bị khóa và có tỉ lệ > 0; nếu không thì vẫn ghi dòng "skipped" kèm lý do (không cộng ví,
 * không tính bù về sau). Dòng được nhận thì cộng ví ngay. Mỗi đơn chỉ tính một lần (orders.commissioned_at).
 */
class CommissionEngine
{
    /** Trạng thái đơn được coi là đã thanh toán. */
    public const PAID_STATUSES = [Order::STATUS_PAID, Order::STATUS_PROCESSING, Order::STATUS_COMPLETED];

    /**
     * Cơ sở tính của đơn: fee_percent ("5.00"), base (cơ sở hoa hồng = tiền hàng × (1 − phí)).
     *
     * @return array{fee_percent: string, base: int}
     */
    public static function baseOf(Order $order): array
    {
        $fee = (string) AffiliateSettings::get('business_fee_percent');

        return ['fee_percent' => $fee, 'base' => intdiv((int) $order->goods_amount * (10000 - self::basisPoints($fee)), 10000)];
    }

    /** floor(cơ sở × tỉ lệ %) bằng số nguyên. */
    public static function amountOf(int $base, string $ratePercent): int
    {
        return intdiv($base * self::basisPoints($ratePercent), 10000);
    }

    /**
     * Chia một khoản hoa hồng vào hai ví + thuế TNCN theo tỉ lệ hiện hành ở Tham số chung (hoặc tỉ lệ truyền vào — khi
     * tính lại đơn cũ thì giữ tỉ lệ chia của lần tính trước).
     *
     * @return array{cash: int, reconsume: int, tax: int, reconsume_percent: string, tax_percent: string, cash_percent: string}
     */
    public static function split(int $amount, ?string $reconsume = null, ?string $tax = null): array
    {
        $tax ??= (string) AffiliateSettings::get('pit_percent');
        $reconsume ??= (string) AffiliateSettings::get('reconsume_percent');
        $taxAmount = self::amountOf($amount, $tax);
        $reconsumeAmount = self::amountOf($amount, $reconsume);

        return [
            'cash' => $amount - $taxAmount - $reconsumeAmount, 'reconsume' => $reconsumeAmount, 'tax' => $taxAmount,
            'reconsume_percent' => $reconsume, 'tax_percent' => $tax,
            'cash_percent' => number_format((10000 - self::basisPoints($tax) - self::basisPoints($reconsume)) / 100, 2, '.', ''),
        ];
    }

    /**
     * Gọi TRONG transaction xác nhận thanh toán (đơn đã khóa và đã sang "Đã thanh toán"), trước khi xét lên cấp người mua.
     * Trả về dòng hoa hồng vừa ghi (rỗng nếu đơn đã tính rồi hoặc người mua không có người giới thiệu).
     *
     * $asOfPaidAt = true (tính bù đơn cũ — lệnh commissions:backfill): cấp và trạng thái kích hoạt của người hưởng lấy tại
     * THỜI ĐIỂM ĐƠN ĐƯỢC THANH TOÁN (xem stateAt()), không phải lúc chạy lệnh.
     *
     * @return Collection<int, Commission>
     */
    public static function orderPaid(Order $order, bool $asOfPaidAt = false): Collection
    {
        if ($order->commissioned_at !== null || $order->member_id === null) {
            return collect();
        }

        $lines = collect();
        foreach (self::plan($order, $asOfPaidAt, lock: true) as [$beneficiary, $attributes]) {
            $line = Commission::create($attributes);
            if ($line->isCredited()) {
                foreach ([WalletTransaction::WALLET_CASH => $line->cash_amount, WalletTransaction::WALLET_RECONSUME => $line->reconsume_amount] as $wallet => $amount) {
                    if ($amount > 0) {
                        WalletTransaction::create([
                            'member_id' => $beneficiary->id, 'wallet' => $wallet, 'type' => WalletTransaction::TYPE_COMMISSION,
                            'amount' => $amount, 'balance_after' => $beneficiary->walletBalance($wallet) + $amount,
                            'commission_id' => $line->id, 'created_at' => $line->created_at,
                            'note' => "Hoa hồng {$line->tier} đơn {$order->code}".($wallet === WalletTransaction::WALLET_RECONSUME ? ' — phần tái tiêu dùng' : ''),
                        ]);
                    }
                }
            }
            $lines->push($line->setRelation('beneficiary', $beneficiary));
        }
        $order->forceFill(['commissioned_at' => now()])->save();

        return $lines;
    }

    /**
     * Xem trước các dòng hoa hồng của một đơn mà KHÔNG ghi gì và không khóa dòng nào (dùng cho chế độ xem trước của lệnh
     * tính bù). Trả về các model Commission chưa lưu, đã gắn sẵn quan hệ beneficiary.
     *
     * @return Collection<int, Commission>
     */
    public static function preview(Order $order, bool $asOfPaidAt = false): Collection
    {
        return collect(self::plan($order, $asOfPaidAt, lock: false))
            ->map(fn (array $item) => (new Commission($item[1]))->setRelation('beneficiary', $item[0]));
    }

    /**
     * Cấp và trạng thái kích hoạt của một thành viên TẠI LÚC đơn $order được thanh toán — đúng như engine lên cấp đã / sẽ
     * xét nếu chạy đúng lúc đó:
     *   - đã kích hoạt: ngày kích hoạt không muộn hơn lúc đơn thanh toán, hoặc đã có đơn tự mua thanh toán trước đó;
     *   - cấp: cấp cao nhất đạt được nhờ tổng tiền hàng các đơn tự mua đã thanh toán TRƯỚC đơn này; đã kích hoạt (kể cả
     *     kích hoạt thủ công) thì tối thiểu là cấp hưởng hoa hồng thấp nhất; không bao giờ cao hơn cấp hiện tại.
     *   - thành viên nội bộ (đang trong danh sách): coi như đã kích hoạt và tối thiểu cấp nội bộ, kể cả đơn thanh toán
     *     trước lúc được chọn (chủ dự án chốt 31/12/2026: cấp bù hoa hồng các đơn cũ — InternalMembers::backPay()).
     *
     * @return array{0: ?Level, 1: bool}
     */
    public static function stateAt(Member $member, Order $order): array
    {
        $paidAt = $order->paid_at ?? now();
        $bought = (int) Order::where('member_id', $member->id)->whereIn('status', self::PAID_STATUSES)->whereNotNull('paid_at')
            ->where(fn ($query) => $query->where('paid_at', '<', $paidAt)
                ->orWhere(fn ($query) => $query->where('paid_at', $paidAt)->where('id', '<', $order->id)))
            ->sum('goods_amount');
        $internal = $member->isInternal() ? InternalMembers::level() : null;
        $activated = $member->isInternal() || $bought > 0 || ($member->activated_at !== null && $member->activated_at->lte($paidAt));

        $level = LevelEngine::levelFor($bought);
        $floor = $activated ? Level::earning()->firstWhere('active', true) : null;
        if ($floor && (! $level || $floor->threshold_amount > $level->threshold_amount)) {
            $level = $floor;
        }
        if ($internal && (! $level || $internal->threshold_amount > $level->threshold_amount)) {
            $level = $internal;
        }
        $current = $member->level;
        if ($current && (! $level || $level->threshold_amount > $current->threshold_amount)) {
            $level = $current;
        }

        return [$level, $activated];
    }

    /**
     * Dòng hoa hồng TÍNH LẠI của một đơn cũ theo bảng hiện hành (lệnh commissions:recalculate): người hưởng = người nhận F1
     * của lần tính trước (không có thì người giới thiệu trực tiếp hiện tại của người mua); cấp + trạng thái kích hoạt của người hưởng tại lúc đơn được thanh toán theo mốc cấp
     * HIỆN TẠI (stateAt); tỉ lệ = phiên bản ma trận đang có hiệu lực BÂY GIỜ (không phải lúc thanh toán); giữ tỉ lệ chia ví /
     * thuế và quyết định "tài khoản bị khóa" của lần tính trước. Không ghi gì. null = người mua không có người giới thiệu.
     *
     * @return array{0: Member, 1: array<string, mixed>}|null
     */
    public static function recalculation(Order $order, ?Commission $previous = null): ?array
    {
        return self::plan($order, asOfPaidAt: true, lock: false, rateAt: now(), previous: $previous)[0] ?? null;
    }

    /**
     * Dòng hoa hồng của đơn dưới dạng [người hưởng, thuộc tính của dòng] — chưa ghi gì. $lock: khóa người mua + người giới
     * thiệu theo thứ tự id (cùng thứ tự ở mọi đơn → không khóa chéo nhau); chỉ dùng trong transaction. $rateAt: lúc tra tỉ
     * lệ (mặc định lúc đơn thanh toán). $previous: dòng F1 của lần tính trước (khi tính lại).
     *
     * @return list<array{0: Member, 1: array<string, mixed>}>
     */
    private static function plan(Order $order, bool $asOfPaidAt, bool $lock, ?CarbonInterface $rateAt = null, ?Commission $previous = null): array
    {
        $paidAt = $order->paid_at ?? now();
        // Tính lại: giữ người hưởng F1 của lần tính trước (người giới thiệu lúc đó), không theo người giới thiệu hiện tại
        $f1Id = $previous?->beneficiary_id ?? Member::whereKey($order->member_id)->value('referrer_id');
        if (! $f1Id || $f1Id === $order->member_id) {
            return [];
        }
        $beneficiary = Member::query()->when($lock, fn ($query) => $query->lockForUpdate())
            ->whereIn('id', [$order->member_id, $f1Id])->orderBy('id')->get()->firstWhere('id', $f1Id);
        if (! $beneficiary) {
            return [];
        }

        $tier = 'F1';
        $base = self::baseOf($order);
        [$level, $activated] = $asOfPaidAt ? self::stateAt($beneficiary, $order) : [$beneficiary->level, $beneficiary->isActivated()];
        $rate = $level ? (CommissionRate::rateFor($level->id, $tier, $rateAt ?? $paidAt) ?? '0.00') : '0.00';
        $amount = self::amountOf($base['base'], $rate);
        $lockedReason = 'Tài khoản người hưởng đang bị khóa';
        // Tính lại đơn cũ: chỉ coi là "bị khóa" nếu lần tính trước đã không trả vì khóa (khóa về sau không thu hồi tiền cũ)
        $locked = $previous ? $previous->skip_reason === $lockedReason : $beneficiary->isLocked();
        $reason = match (true) {
            $locked => $lockedReason,
            ! $activated => 'Người hưởng chưa kích hoạt tài khoản'.($asOfPaidAt ? ' lúc đơn được thanh toán' : ''),
            self::basisPoints($rate) === 0 => 'Cấp '.($level?->name ?? '—')." chưa có hoa hồng {$tier} (tỉ lệ 0%)",
            $amount === 0 => 'Hoa hồng làm tròn xuống bằng 0 đ',
            default => null,
        };

        $split = self::split($reason === null ? $amount : 0,
            $previous?->reconsume_percent !== null ? (string) $previous->reconsume_percent : null,
            $previous?->tax_percent !== null ? (string) $previous->tax_percent : null);

        return [[$beneficiary, [
            'order_id' => $order->id, 'buyer_id' => $order->member_id, 'beneficiary_id' => $beneficiary->id, 'tier' => $tier,
            'level_id' => $level?->id, 'level_name' => $level?->name, 'rate_percent' => $rate,
            'goods_amount' => (int) $order->goods_amount, 'fee_percent' => $base['fee_percent'],
            'base_amount' => $base['base'], 'amount' => $reason === null ? $amount : 0,
            'reconsume_percent' => $split['reconsume_percent'], 'tax_percent' => $split['tax_percent'],
            'cash_amount' => $split['cash'], 'reconsume_amount' => $split['reconsume'], 'tax_amount' => $split['tax'],
            'status' => $reason === null ? Commission::STATUS_CREDITED : Commission::STATUS_SKIPPED, 'skip_reason' => $reason,
            'created_at' => $paidAt,
        ]]];
    }

    /** "5.00" (%) → 500 (phần vạn). */
    private static function basisPoints(string $percent): int
    {
        return (int) round(((float) $percent) * 100);
    }
}
