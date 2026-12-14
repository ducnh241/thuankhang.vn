<?php

namespace App\Http\Controllers\Backend;

use App\Exports\WithdrawalsExport;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\Withdrawals;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Rút tiền (A13, 14/12/2026; quyền withdrawal = xem, withdrawal/approve = duyệt / từ chối, withdrawal/paid = đánh dấu đã chuyển,
 * withdrawal/export = xuất danh sách chuyển khoản — mặc định nhóm Kế toán): danh sách theo tab trạng thái (mặc định "Chờ duyệt",
 * lệnh tạo trước nằm trên), tìm mã lệnh / mã giao dịch / tên / SĐT / mã giới thiệu; chi tiết lệnh + tài khoản nhận (từ KYC);
 * duyệt → chuyển khoản → nhập mã giao dịch; từ chối kèm lý do (hoàn ví). Nghiệp vụ ở App\Services\Withdrawals.
 */
class WithdrawalController extends Controller
{
    public const TABS = [
        Withdrawal::STATUS_PENDING => 'Chờ duyệt',
        Withdrawal::STATUS_APPROVED => 'Chờ chuyển khoản',
        Withdrawal::STATUS_PAID => 'Đã chuyển',
        Withdrawal::STATUS_REJECTED => 'Từ chối',
        Withdrawal::STATUS_CANCELLED => 'Đã hủy',
        'all' => 'Tất cả',
    ];

    public function index(Request $request): View|RedirectResponse
    {
        [$base, $filter] = $this->listQuery($request);

        $counts = ['all' => (clone $base)->count()];
        foreach (array_keys(Withdrawal::STATUSES) as $status) {
            $counts[$status] = (clone $base)->where('status', $status)->count();
        }
        $withdrawals = $this->withTab($base, $filter)->with('member:id,full_name,phone,referral_code')->paginate(30)->withQueryString();
        if ($withdrawals->isEmpty() && $withdrawals->currentPage() > 1) {
            return redirect($withdrawals->url($withdrawals->lastPage()));
        }

        return view('backend.withdrawals.index', [
            'withdrawals' => $withdrawals, 'filter' => $filter, 'counts' => $counts,
            'openTotal' => Withdrawal::open()->sum('amount'),
        ]);
    }

    public function show(Withdrawal $withdrawal): View
    {
        $withdrawal->load(['member.level', 'member.kyc', 'reviewer', 'payer', 'walletTransactions']);

        return view('backend.withdrawals.show', [
            'withdrawal' => $withdrawal,
            'cash' => $withdrawal->member?->walletBalance(WalletTransaction::WALLET_CASH) ?? 0,
            'previous' => Withdrawal::where('member_id', $withdrawal->member_id)->whereKeyNot($withdrawal->id)->latest('id')->limit(5)->get(),
        ]);
    }

    public function approve(Request $request, Withdrawal $withdrawal): RedirectResponse
    {
        return Withdrawals::approve($withdrawal, $request->user('web'))
            ? back()->with('success', "Đã duyệt lệnh {$withdrawal->code}. Chuyển khoản ".Money::format($withdrawal->amount).' đ rồi bấm “Đã chuyển khoản”.')
            : back()->with('error', 'Lệnh không còn ở trạng thái chờ duyệt.');
    }

    public function reject(Request $request, Withdrawal $withdrawal): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']],
            ['reason.required' => 'Nhập lý do từ chối.', 'reason.min' => 'Lý do quá ngắn (ít nhất 5 ký tự).'], ['reason' => 'lý do']);

        return Withdrawals::reject($withdrawal, $request->user('web'), trim($data['reason']))
            ? back()->with('success', "Đã từ chối lệnh {$withdrawal->code}, hoàn ".Money::format($withdrawal->amount).' đ vào ví rút tiền của thành viên.')
            : back()->with('error', 'Chỉ từ chối được lệnh chờ duyệt hoặc đã duyệt chưa chuyển khoản.');
    }

    public function paid(Request $request, Withdrawal $withdrawal): RedirectResponse
    {
        $request->merge(['payment_reference' => is_string($request->input('payment_reference')) ? strtoupper(trim($request->input('payment_reference'))) : $request->input('payment_reference')]);
        $data = $request->validate([
            'payment_reference' => ['required', 'string', 'max:100', Rule::unique('withdrawals', 'payment_reference')->ignore($withdrawal->id)],
            'payment_note' => ['nullable', 'string', 'max:300'],
        ], [
            'payment_reference.required' => 'Nhập mã giao dịch chuyển khoản.',
            'payment_reference.unique' => 'Mã giao dịch này đã dùng cho lệnh rút khác.',
        ], ['payment_reference' => 'mã giao dịch', 'payment_note' => 'ghi chú']);

        return Withdrawals::markPaid($withdrawal, $request->user('web'), $data['payment_reference'], isset($data['payment_note']) ? trim($data['payment_note']) : null)
            ? back()->with('success', "Đã ghi nhận chuyển khoản lệnh {$withdrawal->code}.")
            : back()->with('error', 'Chỉ đánh dấu đã chuyển được lệnh đã duyệt.');
    }

    /** Xuất Excel theo đúng tab + từ khóa đang xem (mặc định dùng ở tab "Chờ chuyển khoản" để chuyển hàng loạt). */
    public function export(Request $request): BinaryFileResponse|RedirectResponse
    {
        if (! WithdrawalsExport::available()) {
            return back()->with('error', 'Máy chủ thiếu phần mở rộng zip của PHP nên chưa xuất được file Excel. Hãy nhờ bên hosting bật "zip".');
        }
        [$base, $filter] = $this->listQuery($request);
        $query = $this->withTab($base, $filter);
        AuditLog::record('exported', Withdrawal::class, null, 'Xuất Excel '.(clone $query)->count().' lệnh rút (tab '.self::TABS[$filter['tab']]
            .($filter['q'] !== '' ? ', từ khóa "'.$filter['q'].'"' : '').')');

        return Excel::download(new WithdrawalsExport($query), 'lenh-rut-'.now()->format('Ymd-Hi').'.xlsx');
    }

    /** @return array{0: Builder, 1: array{q: string, tab: string}} */
    private function listQuery(Request $request): array
    {
        $tab = $this->queryString($request, 'tab');
        $filter = ['q' => $this->queryString($request, 'q'), 'tab' => array_key_exists($tab, self::TABS) ? $tab : Withdrawal::STATUS_PENDING];

        $base = Withdrawal::query()->when($filter['q'] !== '', function (Builder $query) use ($filter) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filter['q']).'%';
            $phone = Member::normalizePhone($filter['q']);
            $query->where(fn (Builder $q) => $q->whereRaw("code LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("payment_reference LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('member', fn (Builder $m) => $m->where(fn (Builder $m) => $m
                    ->whereRaw("full_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("referral_code LIKE ? ESCAPE '!'", [$like])
                    ->when($phone, fn (Builder $m) => $m->orWhere('phone', $phone)))));
        });

        return [$base, $filter];
    }

    /** Lọc theo tab. Hàng chờ (chờ duyệt / chờ chuyển): lệnh tạo trước nằm trên; các tab khác: mới nhất trước. */
    private function withTab(Builder $base, array $filter): Builder
    {
        return (clone $base)
            ->when($filter['tab'] !== 'all', fn (Builder $q) => $q->where('status', $filter['tab']))
            ->when(in_array($filter['tab'], Withdrawal::OPEN_STATUSES, true), fn (Builder $q) => $q->orderBy('id'), fn (Builder $q) => $q->orderByDesc('id'));
    }
}
