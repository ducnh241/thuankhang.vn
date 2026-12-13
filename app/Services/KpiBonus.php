<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\KpiBonusLine;
use App\Models\KpiBonusPeriod;
use App\Models\KpiTier;
use App\Models\KpiYearTier;
use App\Models\Member;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Thưởng KPI theo doanh số nhóm nhỏ trên cây nhị phân (chủ dự án chốt 24/11 + 10/12/2026 — document/dong-chia-va-thuong-nam.html):
 *
 *   Doanh số một nhánh = tiền hàng (goods_amount, nguyên giá, không trừ phí) các đơn đã thanh toán trong kỳ của MỌI người trong
 *   nhánh đó — cộng dồn từ dưới cùng lên tới vị trí của thành viên (không gồm đơn của chính thành viên). Nhóm nhỏ = nhánh thấp hơn.
 *
 *   THƯỞNG THÁNG (type month, period "2026-11"):
 *     - Mỗi nhánh = phần CHUYỂN SANG từ tháng trước + doanh số mới trong tháng. Nhóm nhỏ = nhánh thấp hơn.
 *     - Sang tháng sau: nhánh nhỏ về 0, nhánh lớn giữ phần chênh lệch (lớn − nhỏ). Tháng không đạt bậc vẫn đối trừ như vậy.
 *       Chuỗi chuyển sang tính lại từ tháng đầu tiên có đơn — không phụ thuộc tháng nào đã duyệt.
 *     - Bậc theo bảng KPI tháng (kpi_tiers): thưởng = % × TOÀN BỘ nhóm nhỏ (không lũy tiến); cần đủ số F1 đã kích hoạt (trước
 *       hết tháng) của bậc đó. 100% vào ví rút tiền, không trừ thuế.
 *   THƯỞNG CUỐI NĂM (type year, period "2026"):
 *     - Cộng doanh số CẢ NĂM của từng nhánh rồi lấy nhánh thấp hơn — tính một lần, không chuyển sang, không cần F1.
 *     - Bậc theo bảng KPI năm (kpi_year_tiers). Chia như hoa hồng: ví rút tiền / ví tái tiêu dùng / thuế TNCN
 *       (CommissionEngine::split — mặc định 70 / 20 / 10).
 *   Người nhận phải đã kích hoạt trước hết kỳ và không bị khóa (lúc tính / duyệt); không đủ điều kiện thì vẫn có dòng, ghi lý do.
 *
 * Chưa duyệt thì KHÔNG lưu gì: sheet() tính trực tiếp từ đơn hàng + cây. Kế toán duyệt (từ ngày 1 kỳ sau, không hạn chót):
 * tính lại, so dấu vân tay với bảng đang xem, rồi trong một transaction lưu ảnh chụp kpi_bonus_periods / _lines và cộng ví.
 */
class KpiBonus
{
    public const STATUS_PAID = 'paid';

    public const STATUS_NO_TIER = 'no_tier';

    public const STATUS_F1_SHORT = 'f1_short';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_LOCKED = 'locked';

    public const STATUSES = [
        self::STATUS_PAID => 'Được thưởng', self::STATUS_NO_TIER => 'Chưa đạt bậc', self::STATUS_F1_SHORT => 'Chưa đủ F1',
        self::STATUS_INACTIVE => 'Chưa kích hoạt', self::STATUS_LOCKED => 'Tài khoản bị khóa',
    ];

    private const PAID_STATUSES = [Order::STATUS_PAID, Order::STATUS_PROCESSING, Order::STATUS_COMPLETED];

    /** "2026-11" → month, "2026" → year, sai → null. */
    public static function type(string $period): ?string
    {
        return match (true) {
            (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) => KpiBonusPeriod::TYPE_MONTH,
            (bool) preg_match('/^\d{4}$/', $period) => KpiBonusPeriod::TYPE_YEAR,
            default => null,
        };
    }

    /** [đầu kỳ, đầu kỳ sau]; sai → null. */
    public static function range(string $period): ?array
    {
        return match (self::type($period)) {
            KpiBonusPeriod::TYPE_MONTH => [$start = Carbon::parse($period.'-01')->startOfDay(), $start->copy()->addMonthNoOverflow()],
            KpiBonusPeriod::TYPE_YEAR => [$start = Carbon::create((int) $period, 1, 1), $start->copy()->addYear()],
            default => null,
        };
    }

    public static function label(string $period): string
    {
        return self::type($period) === KpiBonusPeriod::TYPE_YEAR ? "Năm {$period}" : 'Tháng '.substr($period, 5, 2).'/'.substr($period, 0, 4);
    }

    /** Kỳ đã hết thì duyệt được (từ ngày 1 kỳ sau, không hạn chót). */
    public static function ended(string $period): bool
    {
        return now()->gte(self::range($period)[1]);
    }

    /** current (kỳ đang chạy, tạm tính) | open (đã hết kỳ, chờ duyệt) | approved */
    public static function state(string $period, ?KpiBonusPeriod $record): string
    {
        return $record ? 'approved' : (self::ended($period) ? 'open' : 'current');
    }

    /** Tháng có đơn đã thanh toán đầu tiên (đầu chuỗi chuyển sang); chưa có đơn → null. */
    public static function firstMonth(): ?Carbon
    {
        $first = Order::whereIn('status', self::PAID_STATUSES)->whereNotNull('paid_at')->min('paid_at');

        return $first ? Carbon::parse($first)->startOfMonth() : null;
    }

    /** Các tháng (mới nhất trước) từ tháng có đơn đầu tiên tới tháng hiện tại. */
    public static function months(): Collection
    {
        $first = self::firstMonth() ?? now()->startOfMonth();
        $months = collect();
        for ($m = now()->startOfMonth(); $m->gte($first) && $months->count() < 240; $m = $m->copy()->subMonthNoOverflow()) {
            $months->push($m->format('Y-m'));
        }

        return $months;
    }

    /** Các năm (mới nhất trước) từ năm có đơn đầu tiên tới năm hiện tại. */
    public static function years(): Collection
    {
        $first = (int) (self::firstMonth() ?? now())->format('Y');

        return collect(range((int) now()->format('Y'), $first))->map(fn ($y) => (string) $y);
    }

    /** Bảng thưởng của một kỳ (tháng hoặc năm), tính trực tiếp — không ghi gì. */
    public static function sheet(string $period): array
    {
        return match (self::type($period)) {
            KpiBonusPeriod::TYPE_MONTH => self::monthSheets($period)[$period],
            KpiBonusPeriod::TYPE_YEAR => self::yearSheet($period),
            default => throw new \InvalidArgumentException("Kỳ không hợp lệ: {$period}"),
        };
    }

    /**
     * Phần doanh số hai nhánh của MỘT thành viên chuyển sang tháng chứa $asOf (mặc định tháng này): [L => …, R => …].
     * Cùng quy tắc với monthSheets(): mỗi tháng trước đó cộng doanh số mới vào phần chuyển sang, rồi nhánh nhỏ về 0, nhánh lớn
     * giữ phần chênh lệch. Tháng không có đơn không đổi gì (phần chuyển sang luôn có một nhánh bằng 0). Dùng cho "Doanh số
     * nhóm A / B" ở trang tài khoản và trang thành viên trong quản trị.
     */
    public static function carryIn(Member $member, ?\DateTimeInterface $asOf = null): array
    {
        $monthStart = Carbon::instance($asOf ?? now())->startOfMonth();
        $side = [];
        foreach (BinaryTree::legMemberIds($member) as $leg => $ids) {
            foreach ($ids as $id) {
                $side[$id] = $leg;
            }
        }
        $carry = ['L' => 0, 'R' => 0];
        if ($side === []) {
            return $carry;
        }

        $byMonth = [];
        foreach (array_chunk(array_keys($side), 1000) as $ids) {
            Order::whereIn('status', self::PAID_STATUSES)->whereIn('member_id', $ids)->whereNotNull('paid_at')->where('paid_at', '<', $monthStart)
                ->get(['member_id', 'paid_at', 'goods_amount'])
                ->each(function (Order $order) use (&$byMonth, $side) {
                    $month = $order->paid_at->format('Y-m');
                    $leg = $side[$order->member_id];
                    $byMonth[$month][$leg] = ($byMonth[$month][$leg] ?? 0) + (int) $order->goods_amount;
                });
        }
        ksort($byMonth);
        foreach ($byMonth as $new) {
            $left = $carry['L'] + ($new['L'] ?? 0);
            $right = $carry['R'] + ($new['R'] ?? 0);
            $small = min($left, $right);
            $carry = ['L' => $left - $small, 'R' => $right - $small];
        }

        return $carry;
    }

    /**
     * Bảng thưởng mọi tháng từ tháng có đơn đầu tiên tới $upTo (chuỗi chuyển sang tính một lượt).
     *
     * @return array<string, array> period => sheet
     */
    public static function monthSheets(string $upTo): array
    {
        $tiers = KpiTier::orderBy('min_amount')->get()->map(fn (KpiTier $t) => [
            'min' => $t->min_amount, 'max' => $t->max_amount, 'rate' => (string) $t->rate_percent, 'min_f1' => $t->min_f1,
        ])->all();
        $first = self::firstMonth();
        [$upToStart] = self::range($upTo);
        $tree = self::tree();
        $carry = [];
        $sheets = [];
        $month = $first && $first->lte($upToStart) ? $first->copy() : $upToStart->copy();
        while ($month->lte($upToStart)) {
            $period = $month->format('Y-m');
            [$start, $end] = self::range($period);
            $sales = self::sales($start, $end);
            $legs = self::legs($sales, $tree);
            $ids = array_keys(array_filter($carry, fn ($c) => $c['L'] + $c['R'] > 0) + array_filter($legs, fn ($l) => $l['L'] + $l['R'] > 0));
            $f1 = $ids === [] ? [] : Member::whereIn('referrer_id', $ids)->whereNotNull('activated_at')->where('activated_at', '<', $end)
                ->groupBy('referrer_id')->selectRaw('referrer_id, COUNT(*) AS n')->pluck('n', 'referrer_id')->map(fn ($n) => (int) $n)->all();
            $members = self::members($ids);

            $rows = [];
            $next = [];
            foreach ($ids as $id) {
                $in = $carry[$id] ?? ['L' => 0, 'R' => 0];
                $new = $legs[$id] ?? ['L' => 0, 'R' => 0];
                $left = $in['L'] + $new['L'];
                $right = $in['R'] + $new['R'];
                $small = min($left, $right);
                $tier = self::tierFor($tiers, $small);
                $member = $members[$id] ?? null;
                $f1Count = $f1[$id] ?? 0;
                $status = match (true) {
                    $tier === null => self::STATUS_NO_TIER,
                    $f1Count < $tier['min_f1'] => self::STATUS_F1_SHORT,
                    ! $member?->activated_at || $member->activated_at->gte($end) => self::STATUS_INACTIVE,
                    $member->isLocked() => self::STATUS_LOCKED,
                    default => self::STATUS_PAID,
                };
                $amount = $status === self::STATUS_PAID ? self::percentOf($small, $tier['rate']) : 0;
                $out = ['L' => $left - $small, 'R' => $right - $small];
                if ($out['L'] + $out['R'] > 0) {
                    $next[$id] = $out;
                }
                $rows[] = [
                    'member_id' => $id, 'member' => $member, 'carry_in' => $in, 'new' => $new, 'total' => ['L' => $left, 'R' => $right],
                    'small' => $small, 'small_side' => $left + $right === 0 ? null : ($left <= $right ? BinaryTree::LEFT : BinaryTree::RIGHT),
                    'carry_out' => $out, 'f1_count' => $f1Count, 'required_f1' => $tier['min_f1'] ?? null, 'rate' => $tier['rate'] ?? null,
                    'tier' => $tier, 'amount' => $amount, 'cash' => $amount, 'reconsume' => 0, 'tax' => 0, 'status' => $status,
                    'note' => self::note($status, $tier, $f1Count, $small, $tiers),
                ];
            }
            $sheets[$period] = self::finish(KpiBonusPeriod::TYPE_MONTH, $period, $start, $end, $tiers, $rows, $sales);
            $carry = $next;
            $month = $month->copy()->addMonthNoOverflow();
        }

        return $sheets;
    }

    /** Bảng thưởng cuối năm: nhánh A / B = doanh số cả năm, nhóm nhỏ = nhánh thấp hơn (một lần, không chuyển sang). */
    public static function yearSheet(string $year): array
    {
        $tiers = KpiYearTier::orderBy('min_amount')->get()->map(fn (KpiYearTier $t) => [
            'min' => $t->min_amount, 'max' => $t->max_amount, 'rate' => (string) $t->rate_percent, 'min_f1' => 0,
        ])->all();
        [$start, $end] = self::range($year);
        $sales = self::sales($start, $end);
        $legs = array_filter(self::legs($sales, self::tree()), fn ($l) => $l['L'] + $l['R'] > 0);
        $members = self::members(array_keys($legs));

        $rows = [];
        foreach ($legs as $id => $leg) {
            $small = min($leg['L'], $leg['R']);
            $tier = self::tierFor($tiers, $small);
            $member = $members[$id] ?? null;
            $status = match (true) {
                $tier === null => self::STATUS_NO_TIER,
                ! $member?->activated_at || $member->activated_at->gte($end) => self::STATUS_INACTIVE,
                $member->isLocked() => self::STATUS_LOCKED,
                default => self::STATUS_PAID,
            };
            $amount = $status === self::STATUS_PAID ? self::percentOf($small, $tier['rate']) : 0;
            $split = CommissionEngine::split($amount);
            $rows[] = [
                'member_id' => $id, 'member' => $member, 'carry_in' => ['L' => 0, 'R' => 0], 'new' => $leg, 'total' => $leg,
                'small' => $small, 'small_side' => $leg['L'] <= $leg['R'] ? BinaryTree::LEFT : BinaryTree::RIGHT,
                'carry_out' => ['L' => 0, 'R' => 0], 'f1_count' => null, 'required_f1' => null, 'rate' => $tier['rate'] ?? null,
                'tier' => $tier, 'amount' => $amount, 'cash' => $split['cash'], 'reconsume' => $split['reconsume'], 'tax' => $split['tax'],
                'status' => $status, 'note' => self::note($status, $tier, null, $small, $tiers),
            ];
        }
        $sheet = self::finish(KpiBonusPeriod::TYPE_YEAR, $year, $start, $end, $tiers, $rows, $sales);

        return [...$sheet, 'split' => CommissionEngine::split(0)];
    }

    /**
     * Chi tiết cộng dồn của từng nhánh (để hiện cách tính): member_id => [L|R => [head, rows: [[member, amount, depth]], more]] —
     * những người trong nhánh có doanh số trong kỳ, depth = tầng tính từ thành viên (1 = người đứng đầu nhánh), tối đa $limit
     * người mỗi nhánh (more = số người còn lại).
     */
    public static function breakdown(array $memberIds, array $sales, int $limit = 30): array
    {
        $children = self::tree()['children'];
        $found = [];
        $result = [];
        foreach ($memberIds as $memberId) {
            foreach ([BinaryTree::LEFT, BinaryTree::RIGHT] as $side) {
                $head = $children[$memberId][$side] ?? null;
                $rows = [];
                $stack = $head === null ? [] : [[$head, 1]];
                while ($stack !== []) {
                    [$id, $depth] = array_pop($stack);
                    if (($sales[$id] ?? 0) > 0) {
                        $rows[] = ['id' => $id, 'amount' => $sales[$id], 'depth' => $depth];
                    }
                    foreach ($children[$id] ?? [] as $child) {
                        $stack[] = [$child, $depth + 1];
                    }
                }
                usort($rows, fn ($a, $b) => [$a['depth'], -$a['amount'], $a['id']] <=> [$b['depth'], -$b['amount'], $b['id']]);
                $result[$memberId][$side] = ['head' => $head, 'rows' => array_slice($rows, 0, $limit), 'more' => max(0, count($rows) - $limit)];
                foreach ($result[$memberId][$side]['rows'] as $row) {
                    $found[$row['id']] = true;
                }
                if ($head !== null) {
                    $found[$head] = true;
                }
            }
        }
        $members = $found === [] ? collect() : Member::with('level:id,name')->whereIn('id', array_keys($found))
            ->get(['id', 'full_name', 'referral_code', 'level_id'])->keyBy('id');
        foreach ($result as &$sides) {
            foreach ($sides as &$leg) {
                $leg['head'] = $leg['head'] === null ? null : $members[$leg['head']] ?? null;
                $leg['rows'] = array_map(fn ($r) => [...$r, 'member' => $members[$r['id']] ?? null], $leg['rows']);
            }
        }

        return $result;
    }

    /**
     * Duyệt bảng thưởng: kỳ đã hết, chưa duyệt, số liệu tính lại trùng $fingerprint (bảng kế toán đang xem). Cùng một transaction:
     * lưu ảnh chụp + cộng ví (tháng: ví rút tiền; năm: ví rút tiền + ví tái tiêu dùng, thuế khấu trừ).
     *
     * @return KpiBonusPeriod|string đã duyệt, hoặc lý do không duyệt được
     */
    public static function approve(string $period, string $fingerprint, User $user): KpiBonusPeriod|string
    {
        $type = self::type($period);
        if ($type === null) {
            return 'Kỳ không hợp lệ.';
        }
        if (! self::ended($period)) {
            return self::label($period).' chưa kết thúc — duyệt được từ '.self::range($period)[1]->format('d/m/Y').'.';
        }

        $lock = Cache::lock('kpi-bonus-approve', 120);
        if (! $lock->block(20)) {
            return 'Đang có người khác duyệt thưởng. Thử lại sau ít giây.';
        }
        try {
            return DB::transaction(function () use ($period, $type, $fingerprint, $user) {
                if (KpiBonusPeriod::where('type', $type)->where('period', $period)->exists()) {
                    return self::label($period).' đã được duyệt.';
                }
                $sheet = self::sheet($period);
                if (! hash_equals($sheet['fingerprint'], $fingerprint)) {
                    return 'Số liệu đã thay đổi so với bảng đang xem (có đơn mới, thành viên bị khóa / mở khóa hoặc đổi bậc KPI). Tải lại trang để xem bảng mới rồi duyệt.';
                }

                $record = KpiBonusPeriod::create([
                    'type' => $type, 'period' => $period, 'tiers' => $sheet['tiers'], 'member_count' => $sheet['member_count'],
                    'paid_count' => $sheet['paid_count'], 'total_amount' => $sheet['total_amount'], 'cash_total' => $sheet['cash_total'],
                    'reconsume_total' => $sheet['reconsume_total'], 'tax_total' => $sheet['tax_total'], 'fingerprint' => $sheet['fingerprint'],
                    'approved_by' => $user->id, 'approved_at' => now(),
                ]);
                $payees = $sheet['rows']->where('amount', '>', 0)->pluck('member_id')->all();
                $locked = $payees ? Wallet::lock(...$payees) : collect();
                $txType = $type === KpiBonusPeriod::TYPE_YEAR ? WalletTransaction::TYPE_KPI_YEAR : WalletTransaction::TYPE_KPI_MONTH;
                $title = $type === KpiBonusPeriod::TYPE_YEAR ? "Thưởng cuối năm {$period}" : 'Thưởng tháng '.substr($period, 5, 2).'/'.substr($period, 0, 4);

                foreach ($sheet['rows'] as $row) {
                    $line = KpiBonusLine::create([
                        'period_id' => $record->id, 'member_id' => $row['member_id'],
                        'carry_in_left' => $row['carry_in']['L'], 'carry_in_right' => $row['carry_in']['R'],
                        'new_left' => $row['new']['L'], 'new_right' => $row['new']['R'], 'small_amount' => $row['small'], 'small_side' => $row['small_side'],
                        'carry_out_left' => $row['carry_out']['L'], 'carry_out_right' => $row['carry_out']['R'],
                        'f1_count' => $row['f1_count'], 'required_f1' => $row['required_f1'], 'rate_percent' => $row['rate'],
                        'amount' => $row['amount'], 'cash_amount' => $row['cash'], 'reconsume_amount' => $row['reconsume'], 'tax_amount' => $row['tax'],
                        'status' => $row['status'], 'note' => $row['note'], 'created_at' => now(),
                    ]);
                    $note = "{$title} — nhóm nhỏ ".Money::format($row['small']).' đ × '.self::percentLabel($row['rate']);
                    foreach ([WalletTransaction::WALLET_CASH => $row['cash'], WalletTransaction::WALLET_RECONSUME => $row['reconsume']] as $wallet => $amount) {
                        if ($amount > 0) {
                            Wallet::post($locked[$row['member_id']], $wallet, $txType, $amount, $note, ['kpi_bonus_line_id' => $line->id]);
                        }
                    }
                }
                AuditLog::record('created', $record, null, "Duyệt {$title}: ".Money::format($sheet['total_amount']).' đ cho '
                    .$sheet['paid_count'].' người (ví rút tiền '.Money::format($sheet['cash_total']).' đ'
                    .($sheet['reconsume_total'] > 0 ? ', ví tái tiêu dùng '.Money::format($sheet['reconsume_total']).' đ, thuế TNCN '.Money::format($sheet['tax_total']).' đ' : '').')', $user);

                return $record;
            });
        } catch (QueryException $e) {
            if (KpiBonusPeriod::where('type', $type)->where('period', $period)->exists()) {
                return self::label($period).' đã được duyệt.';
            }
            if (in_array($e->errorInfo[1] ?? null, [1213, 1205], true)) {
                return 'Đang có người khác duyệt thưởng. Tải lại trang để xem kết quả.';
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public static function percentLabel(?string $rate): string
    {
        return $rate === null ? '—' : rtrim(rtrim(number_format((float) $rate, 2, ',', '.'), '0'), ',').'%';
    }

    /** Hoàn tất bảng: sắp xếp dòng, tổng, dấu vân tay. */
    private static function finish(string $type, string $period, Carbon $start, Carbon $end, array $tiers, array $rows, array $sales): array
    {
        $rows = collect($rows)->sortBy([
            fn ($a, $b) => $b['amount'] <=> $a['amount'],
            fn ($a, $b) => $b['small'] <=> $a['small'],
            fn ($a, $b) => ($b['total']['L'] + $b['total']['R']) <=> ($a['total']['L'] + $a['total']['R']),
            fn ($a, $b) => $a['member_id'] <=> $b['member_id'],
        ])->values();
        $paid = $rows->where('status', self::STATUS_PAID)->where('amount', '>', 0);
        $sheet = [
            'type' => $type, 'period' => $period, 'start' => $start, 'end' => $end, 'tiers' => $tiers, 'rows' => $rows, 'sales' => $sales,
            'sales_total' => array_sum($sales), 'member_count' => $rows->count(), 'paid_count' => $paid->count(),
            'total_amount' => (int) $paid->sum('amount'), 'cash_total' => (int) $paid->sum('cash'),
            'reconsume_total' => (int) $paid->sum('reconsume'), 'tax_total' => (int) $paid->sum('tax'),
        ];
        $sheet['fingerprint'] = hash('sha256', json_encode([$type, $period, $tiers, $rows->map(fn ($r) => [
            $r['member_id'], $r['carry_in'], $r['new'], $r['small'], $r['f1_count'], $r['status'], $r['amount'], $r['cash'], $r['reconsume'],
        ])->all()]));

        return $sheet;
    }

    /** Lý do / ghi chú của dòng. */
    private static function note(string $status, ?array $tier, ?int $f1Count, int $small, array $tiers): ?string
    {
        return match ($status) {
            self::STATUS_NO_TIER => $tiers === [] ? 'Chưa cấu hình bậc thưởng' : 'Nhóm nhỏ '.Money::format($small).' đ chưa tới bậc thấp nhất ('.Money::format($tiers[0]['min']).' đ)',
            self::STATUS_F1_SHORT => "Có {$f1Count} F1 đã kích hoạt, bậc này cần {$tier['min_f1']}",
            self::STATUS_INACTIVE => 'Tài khoản chưa kích hoạt trước khi hết kỳ',
            self::STATUS_LOCKED => 'Tài khoản đang bị khóa',
            default => null,
        };
    }

    /** Bậc đạt được: "từ" ≤ số < "đến" (đến trống = không giới hạn). */
    private static function tierFor(array $tiers, int $amount): ?array
    {
        if ($amount <= 0) {
            return null;
        }
        foreach (array_reverse($tiers) as $tier) {
            if ($amount >= $tier['min'] && ($tier['max'] === null || $amount < $tier['max'])) {
                return $tier;
            }
        }

        return null;
    }

    /** floor(số × tỉ lệ %) bằng số nguyên. */
    private static function percentOf(int $amount, string $rate): int
    {
        return intdiv($amount * (int) round((float) $rate * 100), 10000);
    }

    /** member_id => tiền hàng các đơn đã thanh toán trong [start, end). */
    private static function sales(Carbon $start, Carbon $end): array
    {
        return Order::whereIn('status', self::PAID_STATUSES)->whereNotNull('member_id')
            ->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
            ->groupBy('member_id')->selectRaw('member_id, SUM(goods_amount) AS total')->pluck('total', 'member_id')
            ->map(fn ($total) => (int) $total)->all();
    }

    /**
     * Doanh số hai nhánh của MỌI thành viên trong cây: id => [L => tổng nhánh A, R => tổng nhánh B] — cộng dồn từ dưới cùng lên
     * (mỗi node = doanh số của chính họ + cả cây con bên dưới).
     */
    private static function legs(array $sales, array $tree): array
    {
        ['children' => $children, 'order' => $order] = $tree;
        $subtree = [];
        foreach (array_reverse($order) as $id) {
            $sum = $sales[$id] ?? 0;
            foreach ($children[$id] ?? [] as $child) {
                $sum += $subtree[$child] ?? 0;
            }
            $subtree[$id] = $sum;
        }
        $legs = [];
        foreach ($children as $id => $kids) {
            $legs[$id] = ['L' => isset($kids['L']) ? $subtree[$kids['L']] ?? 0 : 0, 'R' => isset($kids['R']) ? $subtree[$kids['R']] ?? 0 : 0];
        }

        return $legs;
    }

    /** Cây nhị phân toàn hệ thống (mọi gốc): children (parent => [L => id, R => id]) + thứ tự BFS từ gốc (để cộng dồn từ dưới lên). */
    private static function tree(): array
    {
        $rows = Member::get(['id', 'parent_id', 'position']);
        $children = [];
        $roots = [];
        foreach ($rows as $row) {
            if ($row->parent_id !== null && $row->position !== null) {
                $children[$row->parent_id][$row->position] = $row->id;
            } else {
                $roots[] = $row->id;
            }
        }
        $order = [];
        $queue = $roots;
        $seen = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $order[] = $id;
            foreach ($children[$id] ?? [] as $child) {
                $queue[] = $child;
            }
        }

        return ['children' => $children, 'order' => $order];
    }

    /** @return Collection<int, Member> */
    private static function members(array $ids): Collection
    {
        return $ids === [] ? collect() : Member::with('level:id,name')->whereIn('id', $ids)
            ->get(['id', 'full_name', 'phone', 'referral_code', 'status', 'level_id', 'activated_at'])->keyBy('id');
    }
}
