<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Member;
use App\Models\Order;
use App\Models\WalletTransaction;
use App\Services\CommissionEngine;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tính lại hoa hồng của MỌI đơn đã thanh toán theo chính sách hiện hành (chủ dự án chốt 10/12/2026: bỏ F2, chỉ còn hoa
 * hồng giới thiệu F1 theo bảng mới) và điều chỉnh ví cho khớp.
 *
 *   php artisan commissions:recalculate            XEM TRƯỚC: đơn nào đổi, ai bị trừ / được cộng bao nhiêu, ví ai sẽ âm
 *   php artisan commissions:recalculate --apply    ghi thật (một transaction: lỗi giữa chừng thì không ghi gì)
 *
 * Mỗi đơn được tính lại như CommissionEngine::recalculation(): người hưởng = người nhận F1 lần trước; cấp tại lúc đơn
 * được thanh toán theo MỐC CẤP HIỆN TẠI; tỉ lệ = phiên bản ma trận đang có hiệu lực BÂY GIỜ; giữ tỉ lệ chia ví / thuế của
 * lần tính trước. Đơn có kết quả khác (có dòng F2, hoặc F1 khác người / tỉ lệ / số tiền / trạng thái):
 *   - các dòng cũ được đánh dấu superseded_at (vẫn giữ trong sổ để đối chiếu), thêm dòng F1 mới (revision + 1) — ngày ghi
 *     giữ ngày thanh toán của đơn;
 *   - ví: mỗi người / mỗi ví một bút toán "commission_adjust" bằng phần chênh (dòng mới − các dòng cũ đã cộng ví), ngày ghi
 *     là lúc chạy lệnh. Tiền đã tiêu / chuyển / rút thì ví có thể ÂM — xem trước sẽ liệt kê.
 * Thuế TNCN không vào ví: chênh lệch thuế chỉ nằm trong sổ (tax_amount). Chạy lại không làm gì thêm (đơn đã khớp thì bỏ
 * qua). Không sửa đơn, cấp thành viên hay dữ liệu nào khác; mỗi đơn đổi có một dòng nhật ký.
 */
class RecalculateCommissions extends Command
{
    protected $signature = 'commissions:recalculate {--apply : Ghi sổ hoa hồng mới và điều chỉnh ví (mặc định chỉ xem trước)}';

    protected $description = 'Tính lại hoa hồng mọi đơn đã thanh toán theo chính sách hiện hành (chỉ F1) và điều chỉnh ví';

    /**
     * Các thuộc tính so sánh để biết dòng tính lại có khác dòng cũ không. Không so cấp: đơn chỉ đổi tên cấp (vd Đại lý →
     * Đại lý cấp 1, cùng 20%) mà người hưởng / tỉ lệ / tiền giữ nguyên thì để nguyên dòng cũ.
     */
    private const COMPARE = ['beneficiary_id', 'rate_percent', 'base_amount', 'amount', 'cash_amount', 'reconsume_amount', 'tax_amount', 'status'];

    public function handle(): int
    {
        if (! Schema::hasColumn('commission_ledger', 'superseded_at')) {
            $this->error('Chưa có cột superseded_at trong sổ hoa hồng. Chạy trước: php artisan migrate');

            return self::FAILURE;
        }
        $missing = Order::whereIn('status', CommissionEngine::PAID_STATUSES)->whereNotNull('paid_at')
            ->where(fn ($q) => $q->whereNull('sales_counted_at')->orWhereNull('commissioned_at'))->count();
        if ($missing > 0) {
            $this->error("Còn {$missing} đơn đã thanh toán chưa được cộng doanh số hoặc chưa tính hoa hồng.");
            $this->line('Chạy trước: php artisan levels:count-paid-orders  rồi  php artisan commissions:backfill --apply');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $orderIds = Order::whereIn('status', CommissionEngine::PAID_STATUSES)->whereNotNull('paid_at')->whereNotNull('commissioned_at')
            ->orderBy('paid_at')->orderBy('id')->pluck('id');

        $changes = [];
        $result = $apply
            ? DB::transaction(function () use ($orderIds, &$changes) {
                return $this->recalculate($orderIds->all(), true, $changes);
            })
            : $this->recalculate($orderIds->all(), false, $changes);

        $this->report($changes, $result, $apply);

        return self::SUCCESS;
    }

    /**
     * Tính (và nếu $apply thì ghi) cho từng đơn. $changes nhận mô tả các đơn đổi. Trả về [số dư trước, chênh lệch] theo
     * thành viên / ví.
     *
     * @return array{before: array<int, array<string, int>>, delta: array<int, array<string, int>>}
     */
    private function recalculate(array $orderIds, bool $apply, array &$changes): array
    {
        $plans = [];
        foreach ($orderIds as $id) {
            $order = Order::with('member:id,full_name,referrer_id')->findOrFail($id);
            $old = Commission::where('order_id', $order->id)->orderBy('tier')->get();
            $previousF1 = $old->firstWhere('tier', 'F1');
            $new = CommissionEngine::recalculation($order, $previousF1);
            $newAttrs = $new[1] ?? null;
            if ($old->count() === ($newAttrs ? 1 : 0) && $this->same($previousF1, $newAttrs)) {
                continue;
            }
            $plans[] = [$order, $old, $new];
        }

        // Số dư hiện tại + khóa (khi ghi thật) mọi người có tiền thay đổi, theo thứ tự id
        $memberIds = collect($plans)->flatMap(fn ($p) => [...$p[1]->pluck('beneficiary_id')->all(), ...($p[2] ? [$p[2][0]->id] : [])])->unique()->sort()->values();
        if ($apply && $memberIds->isNotEmpty()) {
            Member::whereKey($memberIds)->orderBy('id')->lockForUpdate()->get();
        }
        $before = [];
        foreach ($memberIds as $memberId) {
            foreach ([WalletTransaction::WALLET_CASH, WalletTransaction::WALLET_RECONSUME] as $wallet) {
                $before[$memberId][$wallet] = (int) WalletTransaction::where('member_id', $memberId)->where('wallet', $wallet)->sum('amount');
            }
        }
        $running = $before;
        $delta = [];

        foreach ($plans as [$order, $old, $new]) {
            $line = null;
            if ($apply) {
                Commission::whereKey($old->pluck('id'))->update(['superseded_at' => now()]);
                if ($new) {
                    $revision = (int) Commission::withSuperseded()->where('order_id', $order->id)->max('revision') + 1;
                    $line = Commission::create([...$new[1], 'revision' => $revision]);
                }
            }

            // Chênh lệch ví theo người / ví: dòng mới đã cộng − các dòng cũ đã cộng
            $moves = [];
            foreach ($old->filter->isCredited() as $o) {
                $moves[$o->beneficiary_id]['cash'] = ($moves[$o->beneficiary_id]['cash'] ?? 0) - $o->cash_amount;
                $moves[$o->beneficiary_id]['reconsume'] = ($moves[$o->beneficiary_id]['reconsume'] ?? 0) - $o->reconsume_amount;
                $moves[$o->beneficiary_id]['ref'] ??= $o->id;
            }
            if ($new && $new[1]['status'] === Commission::STATUS_CREDITED) {
                $b = $new[0]->id;
                $moves[$b]['cash'] = ($moves[$b]['cash'] ?? 0) + $new[1]['cash_amount'];
                $moves[$b]['reconsume'] = ($moves[$b]['reconsume'] ?? 0) + $new[1]['reconsume_amount'];
            }
            foreach ($moves as $memberId => $move) {
                foreach ([WalletTransaction::WALLET_CASH => 'cash', WalletTransaction::WALLET_RECONSUME => 'reconsume'] as $wallet => $key) {
                    $amount = $move[$key] ?? 0;
                    if ($amount === 0) {
                        continue;
                    }
                    $running[$memberId][$wallet] += $amount;
                    $delta[$memberId][$wallet] = ($delta[$memberId][$wallet] ?? 0) + $amount;
                    if ($apply) {
                        WalletTransaction::create([
                            'member_id' => $memberId, 'wallet' => $wallet, 'type' => WalletTransaction::TYPE_COMMISSION_ADJUST,
                            'amount' => $amount, 'balance_after' => $running[$memberId][$wallet],
                            'commission_id' => $line && $line->beneficiary_id === $memberId ? $line->id : ($move['ref'] ?? $line?->id),
                            'order_id' => $order->id,
                            'note' => "Tính lại hoa hồng đơn {$order->code} theo chính sách mới (chỉ F1)".($wallet === WalletTransaction::WALLET_RECONSUME ? ' — phần tái tiêu dùng' : ''),
                            'created_at' => now(),
                        ]);
                    }
                }
            }

            $changes[] = ['order' => $order, 'old' => $old, 'new' => $new];
            if ($apply) {
                AuditLog::record('updated', $order, [
                    'old' => ['commissions' => $old->map(fn (Commission $c) => "{$c->tier} #{$c->beneficiary_id}: {$c->amount}")->all()],
                    'new' => ['commissions' => $new ? ["F1 #{$new[0]->id}: {$new[1]['amount']}"] : []],
                ], "Tính lại hoa hồng đơn {$order->code} theo chính sách mới (chỉ F1): ".$this->describeOld($old).' → '.$this->describeNew($new));
            }
        }

        return ['before' => $before, 'delta' => $delta];
    }

    private function same(?Commission $previous, ?array $new): bool
    {
        if ($previous === null || $new === null) {
            return $previous === null && $new === null;
        }
        foreach (self::COMPARE as $key) {
            if ((string) $previous->{$key} !== (string) $new[$key]) {
                return false;
            }
        }

        return true;
    }

    private function describeOld($old): string
    {
        return $old->isEmpty() ? 'không có' : $old->map(fn (Commission $c) => "{$c->tier} ".($c->isCredited() ? '+'.Money::format($c->amount).' đ' : 'không nhận'))->implode(', ');
    }

    private function describeNew(?array $new): string
    {
        return $new === null ? 'không có' : 'F1 '.($new[1]['status'] === Commission::STATUS_CREDITED ? '+'.Money::format($new[1]['amount']).' đ' : 'không nhận');
    }

    private function report(array $changes, array $result, bool $apply): void
    {
        $names = Member::whereKey(array_keys($result['before']))->pluck('full_name', 'id');
        foreach ($changes as ['order' => $order, 'old' => $old, 'new' => $new]) {
            $this->line("<info>{$order->code}</info>  {$order->paid_at->format('d/m/Y H:i')}  người mua #{$order->member_id} {$order->member?->full_name}  — tiền hàng ".Money::format($order->goods_amount).' đ');
            foreach ($old as $c) {
                $this->line("    cũ  {$c->tier}  #{$c->beneficiary_id} ".($names[$c->beneficiary_id] ?? '')." ({$c->level_name} ".Commission::percentLabel($c->rate_percent).') '
                    .($c->isCredited() ? '+'.Money::format($c->amount).' đ' : 'không nhận — '.$c->skip_reason));
            }
            if ($new) {
                [$b, $a] = $new;
                $this->line("    mới F1  #{$b->id} {$b->full_name} ({$a['level_name']} ".Commission::percentLabel($a['rate_percent']).') '
                    .($a['status'] === Commission::STATUS_CREDITED ? '+'.Money::format($a['amount']).' đ' : 'không nhận — '.$a['skip_reason']));
            } else {
                $this->line('    mới  (người mua không có người giới thiệu — không có hoa hồng)');
            }
        }

        $this->newLine();
        $this->line($apply ? 'Ví đã điều chỉnh:' : 'Ví sẽ điều chỉnh:');
        $negative = 0;
        foreach ($result['delta'] as $memberId => $wallets) {
            foreach ($wallets as $wallet => $amount) {
                $before = $result['before'][$memberId][$wallet];
                $after = $before + $amount;
                $negative += $after < 0 ? 1 : 0;
                $this->line(sprintf('  #%d %s — %s: %s → %s (%s%s đ)%s', $memberId, $names[$memberId] ?? '', WalletTransaction::WALLETS[$wallet],
                    Money::format($before), Money::format($after), $amount > 0 ? '+' : '', Money::format($amount), $after < 0 ? '  ⚠ ÂM' : ''));
            }
        }
        if ($result['delta'] === []) {
            $this->line('  (không ai thay đổi)');
        }
        $total = collect($result['delta'])->flatten()->sum();
        $this->newLine();
        $summary = count($changes).' đơn thay đổi, tổng chênh lệch ví '.($total > 0 ? '+' : '').Money::format($total).' đ'
            .($negative ? ", {$negative} ví bị âm" : '');
        $apply
            ? $this->info("Đã tính lại hoa hồng: {$summary}.")
            : $this->warn("XEM TRƯỚC — chưa ghi gì. {$summary}. Ghi thật: php artisan commissions:recalculate --apply");
    }
}
