<?php

namespace App\Http\Controllers\Backend\Affiliate;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\InternalMembers;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Thành viên nội bộ: chọn cấp nội bộ + thêm / bỏ người (App\Services\InternalMembers). Quyền: affiliate_setting (+ /edit). */
class InternalMemberController extends Controller
{
    public function index(Request $request): View
    {
        return view('backend.affiliate.internal_members', [
            'members' => Member::with('level:id,name')->whereNotNull('internal_at')->orderByDesc('internal_at')->orderByDesc('id')
                ->get(['id', 'full_name', 'phone', 'referral_code', 'status', 'level_id', 'activated_at', 'internal_at']),
            'level' => InternalMembers::level(),
            'levels' => InternalMembers::levelOptions(),
            'canEdit' => $request->user()->can('affiliate_setting/edit'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'member' => ['required', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['member.required' => 'Nhập số điện thoại hoặc mã giới thiệu của thành viên.'], ['member' => 'thành viên']);
        if (! InternalMembers::level()) {
            return back()->withInput()->with('error', 'Chọn cấp cho thành viên nội bộ trước.');
        }
        $term = trim($data['member']);
        $member = Member::where('phone', $term)->orWhere('referral_code', strtoupper($term))->first();
        if (! $member) {
            return back()->withInput()->withErrors(['member' => "Không tìm thấy thành viên có số điện thoại hoặc mã giới thiệu “{$term}”."]);
        }
        if ($member->isInternal()) {
            return back()->withInput()->withErrors(['member' => "{$member->full_name} đã có trong danh sách nội bộ."]);
        }

        $result = InternalMembers::add($member, trim((string) ($data['note'] ?? '')) ?: null);

        return redirect()->route('backend.affiliate.internal-members.index')->with('success',
            "Đã thêm {$member->full_name} vào danh sách nội bộ (cấp ".($result['level']?->name ?? '—').').'
            .($result['paid'] ? " Cấp bù hoa hồng {$result['paid']} đơn cũ: ".Money::format($result['amount']).' đ.' : ''));
    }

    public function destroy(Member $member): RedirectResponse
    {
        InternalMembers::remove($member);

        return redirect()->route('backend.affiliate.internal-members.index')
            ->with('success', "Đã bỏ {$member->full_name} khỏi danh sách nội bộ (giữ nguyên cấp và hoa hồng đã nhận).");
    }

    public function updateLevel(Request $request): RedirectResponse
    {
        $data = $request->validate(['level_id' => ['required', Rule::in(InternalMembers::levelOptions()->pluck('id')->all())]],
            ['level_id.required' => 'Chọn cấp.', 'level_id.in' => 'Cấp không hợp lệ.']);
        $level = InternalMembers::levelOptions()->firstWhere('id', (int) $data['level_id']);
        $raised = InternalMembers::setLevel($level);

        return redirect()->route('backend.affiliate.internal-members.index')
            ->with('success', "Cấp thành viên nội bộ: {$level->name}.".($raised ? " Đã nâng {$raised} người lên cấp này." : ''));
    }
}
