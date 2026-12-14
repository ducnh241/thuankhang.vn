<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Withdrawal;
use App\Services\Wallet;
use App\Services\Withdrawals;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * Rút tiền từ ví rút tiền (/tai-khoan/vi/rut-tien, 14/12/2026): điều kiện (KYC đã duyệt, số dư ≥ mức tối thiểu, không có lệnh
 * đang xử lý, tài khoản không khóa), form số tiền + mật khẩu đăng nhập, danh sách lệnh đã tạo, tự hủy lệnh còn chờ duyệt.
 * Nghiệp vụ ở App\Services\Withdrawals.
 */
class WithdrawalController extends Controller
{
    public function index(Request $request): View
    {
        $member = $request->user('member');

        return view('frontend.wallet.withdraw', [
            'state' => Withdrawals::eligibility($member),
            'withdrawals' => $member->withdrawals()->latest('id')->paginate(10),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $member = $request->user('member');
        $request->merge(['amount' => is_string($request->input('amount')) ? (Money::parse($request->input('amount')) ?? $request->input('amount')) : $request->input('amount')]);
        $min = Withdrawals::minAmount();
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:'.$min, 'max:'.Wallet::MAX_AMOUNT],
            'password' => ['required', 'string', 'max:255'],
        ], [
            'amount.required' => 'Nhập số tiền muốn rút.',
            'amount.integer' => 'Số tiền không hợp lệ.',
            'amount.min' => 'Số tiền rút tối thiểu '.Money::format($min).'đ.',
            'amount.max' => 'Số tiền quá lớn.',
            'password.required' => 'Nhập mật khẩu đăng nhập để xác nhận.',
        ]);
        if (! Hash::check($data['password'], $member->password)) {
            return back()->withInput($request->only('amount'))->withErrors(['password' => 'Mật khẩu không đúng.']);
        }

        $result = Withdrawals::request($member, (int) $data['amount']);
        if (is_string($result)) {
            return back()->withInput($request->only('amount'))->withErrors(['amount' => $result]);
        }

        return redirect()->route('member.withdrawals.index')->with('success', 'Đã tạo lệnh rút '.Money::format($result->amount).'đ ('.$result->code
            .'). Tiền đã tạm trừ khỏi ví rút tiền; kế toán sẽ duyệt và chuyển khoản vào tài khoản '.$result->bank_name.' '.$result->maskedAccountNumber().'.');
    }

    public function cancel(Request $request, Withdrawal $withdrawal): RedirectResponse
    {
        $member = $request->user('member');
        abort_if($withdrawal->member_id !== $member->id, 404);

        return Withdrawals::cancel($withdrawal, $member)
            ? redirect()->route('member.withdrawals.index')->with('success', 'Đã hủy lệnh rút '.$withdrawal->code.', '.Money::format($withdrawal->amount).'đ đã trả lại ví rút tiền.')
            : redirect()->route('member.withdrawals.index')->with('error', 'Lệnh đã được kế toán xử lý, không hủy được nữa.');
    }
}
