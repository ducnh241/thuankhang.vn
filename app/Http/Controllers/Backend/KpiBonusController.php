<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Group;
use App\Models\KpiBonusLine;
use App\Models\KpiBonusPeriod;
use App\Models\User;
use App\Services\KpiBonus;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Thưởng KPI (quyền kpi_bonus; duyệt: kpi_bonus/approve — mặc định Kế toán):
 *   - index: các tháng + các năm (mới nhất trước) — trạng thái, số người có nhóm nhỏ, số người / tiền thưởng (chưa duyệt: tạm tính).
 *   - show: bảng thưởng một tháng ({YYYY-MM}) / một năm ({YYYY}) — từng người: hai nhánh (chuyển sang + mới = tổng), nhóm nhỏ,
 *     F1, bậc, thưởng, phần chuyển sang kỳ sau; bấm mở chi tiết ai trong nhánh góp bao nhiêu. Đã duyệt: ảnh chụp lúc duyệt.
 *   - approve: từ ngày 1 kỳ sau, không hạn chót; cộng ví (App\Services\KpiBonus::approve).
 */
class KpiBonusController extends Controller
{
    public function index(): View
    {
        $approved = KpiBonusPeriod::with('approver:id,name')->get()->keyBy(fn (KpiBonusPeriod $p) => $p->type.':'.$p->period);
        $months = KpiBonus::months();
        $monthSheets = KpiBonus::monthSheets($months->first());
        $row = function (string $period, ?array $sheet, ?KpiBonusPeriod $record) {
            return [
                'period' => $period, 'record' => $record, 'state' => KpiBonus::state($period, $record),
                'sales_total' => $sheet['sales_total'] ?? null,
                'small_count' => $sheet ? $sheet['rows']->where('small', '>', 0)->count() : null,
                'paid_count' => $record->paid_count ?? $sheet['paid_count'], 'total_amount' => $record->total_amount ?? $sheet['total_amount'],
            ];
        };

        return view('backend.kpi_bonus.index', [
            'months' => $months->map(fn ($p) => $row($p, $monthSheets[$p], $approved["month:{$p}"] ?? null)),
            'years' => KpiBonus::years()->map(fn ($y) => $row($y, KpiBonus::yearSheet($y), $approved["year:{$y}"] ?? null)),
        ]);
    }

    public function show(string $period): View
    {
        $type = KpiBonus::type($period);
        abort_if($type === null, 404);
        $record = KpiBonusPeriod::with(['approver:id,name', 'lines.member:id,full_name,phone,referral_code,status,level_id,activated_at', 'lines.member.level:id,name',
            'lines.walletTransactions:id,kpi_bonus_line_id,wallet,amount,balance_after'])->where('type', $type)->where('period', $period)->first();
        $live = KpiBonus::sheet($period);
        $sheet = $record ? self::fromRecord($record, $live) : $live;
        $rows = $sheet['rows'];

        return view('backend.kpi_bonus.show', [
            'period' => $period, 'type' => $type, 'record' => $record, 'sheet' => $sheet,
            'main' => $rows->filter(fn ($r) => $r['small'] > 0 || $r['amount'] > 0)->values(),
            'oneLeg' => $rows->filter(fn ($r) => $r['small'] === 0 && $r['amount'] === 0)->values(),
            'breakdown' => KpiBonus::breakdown($rows->filter(fn ($r) => $r['small'] > 0 || $r['amount'] > 0)->pluck('member_id')->all(), $live['sales']),
            'state' => KpiBonus::state($period, $record),
            'history' => $record ? AuditLog::where('auditable_type', KpiBonusPeriod::class)->where('auditable_id', $record->id)->latest('id')->get() : collect(),
            'approvers' => self::approvers(),
        ]);
    }

    public function approve(Request $request, string $period): RedirectResponse
    {
        abort_if(KpiBonus::type($period) === null, 404);
        $fingerprint = (string) $request->validate(['fingerprint' => ['required', 'string', 'size:64']])['fingerprint'];

        $result = KpiBonus::approve($period, $fingerprint, $request->user('web'));
        if (is_string($result)) {
            return back()->with('error', $result);
        }

        return back()->with('success', 'Đã duyệt thưởng '.mb_strtolower(KpiBonus::label($period)).': cộng '.Money::format($result->total_amount)
            .' đ cho '.$result->paid_count.' người.');
    }

    /** Bảng đã duyệt (ảnh chụp) cùng dạng với bảng tính trực tiếp; doanh số từng người (để xem chi tiết nhánh) lấy lại từ đơn. */
    private static function fromRecord(KpiBonusPeriod $record, array $live): array
    {
        $rows = $record->lines->map(fn (KpiBonusLine $l) => [
            'member_id' => $l->member_id, 'member' => $l->member,
            'carry_in' => ['L' => $l->carry_in_left, 'R' => $l->carry_in_right], 'new' => ['L' => $l->new_left, 'R' => $l->new_right],
            'total' => ['L' => $l->carry_in_left + $l->new_left, 'R' => $l->carry_in_right + $l->new_right],
            'small' => $l->small_amount, 'small_side' => $l->small_side, 'carry_out' => ['L' => $l->carry_out_left, 'R' => $l->carry_out_right],
            'f1_count' => $l->f1_count, 'required_f1' => $l->required_f1, 'rate' => $l->rate_percent === null ? null : (string) $l->rate_percent,
            'tier' => null, 'amount' => $l->amount, 'cash' => $l->cash_amount, 'reconsume' => $l->reconsume_amount, 'tax' => $l->tax_amount,
            'status' => $l->status, 'note' => $l->note, 'transactions' => $l->walletTransactions,
        ]);

        return [
            ...$live, 'tiers' => $record->tiers, 'rows' => $rows, 'member_count' => $record->member_count, 'paid_count' => $record->paid_count,
            'total_amount' => $record->total_amount, 'cash_total' => $record->cash_total, 'reconsume_total' => $record->reconsume_total,
            'tax_total' => $record->tax_total, 'fingerprint' => $record->fingerprint,
        ];
    }

    /**
     * Người được duyệt thưởng: tài khoản quản trị đang hoạt động thuộc nhóm quyền có "kpi_bonus/approve" (Root admin luôn duyệt
     * được, không liệt kê).
     *
     * @return Collection<int, User>
     */
    public static function approvers(): Collection
    {
        $groups = Group::all()->filter(fn (Group $g) => $g->hasPermission('kpi_bonus/approve'))->pluck('id');

        return User::visible()->whereIn('group_id', $groups)->where('status', true)->where('is_super_admin', false)
            ->with('group:id,name')->orderBy('name')->get(['id', 'name', 'group_id']);
    }
}
