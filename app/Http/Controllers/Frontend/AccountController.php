<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Level;
use App\Services\BinaryTree;
use App\Services\KpiBonus;
use App\Services\LevelEngine;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Trang tài khoản thành viên: thông tin, cấp, link / mã giới thiệu, người giới thiệu. Bảng điều khiển đầy đủ (S8) ở Step 10. */
class AccountController extends Controller
{
    public function __invoke(Request $request): View
    {
        $member = $request->user('member')->load(['referrer', 'level', 'kyc']);

        // Hai nhánh dưới mình: số người + doanh số tháng này (tiền hàng = giá bán đã gồm thuế, không ship) — dùng cho ô
        // "Thành viên" và Doanh số nhóm A / B
        $legs = BinaryTree::legs($member);
        // Doanh số nhóm giữ chênh lệch qua các tháng (13/12/2026, như thưởng KPI tháng): nhánh lớn mang phần dư sang tháng sau
        $carry = KpiBonus::carryIn($member);

        return view('frontend.account', [
            'member' => $member,
            'f1Count' => $member->referrals()->count(),
            // Ví hoa hồng: số dư + hoa hồng tháng này (chi tiết ở /tai-khoan/vi)
            'wallet' => $member->walletSummary(),
            // Thành viên chi nhánh: mọi người nằm dưới vị trí của mình trong cây nhị phân (nhánh trái + nhánh phải)
            'teamCount' => $legs[BinaryTree::LEFT]['count'] + $legs[BinaryTree::RIGHT]['count'],
            'groupSales' => [
                'A' => ['sales' => $carry['L'] + $legs[BinaryTree::LEFT]['sales'], 'carry' => $carry['L'], 'count' => $legs[BinaryTree::LEFT]['count']],
                'B' => ['sales' => $carry['R'] + $legs[BinaryTree::RIGHT]['sales'], 'carry' => $carry['R'], 'count' => $legs[BinaryTree::RIGHT]['count']],
            ],
            // Cấp kế tiếp + các cấp đang bật (trừ cấp gốc) để hiện tiến độ lên cấp
            'nextLevel' => LevelEngine::nextLevel($member),
            'levels' => Level::where('active', true)->where('threshold_amount', '>', 0)->orderBy('threshold_amount')->get(['id', 'name', 'threshold_amount']),
        ]);
    }
}
