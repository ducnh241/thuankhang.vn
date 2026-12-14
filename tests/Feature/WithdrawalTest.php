<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\MemberKyc;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\Wallet;
use App\Services\Withdrawals;
use App\Support\AffiliateSettings;
use App\Support\NotificationSettings;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Rút tiền (Step 9, 14/12/2026): điều kiện (KYC đã duyệt, số dư ≥ 500.000 đ, không có lệnh đang xử lý, không bị khóa), tạo lệnh
 * trừ ví ngay, kế toán duyệt → đã chuyển khoản (mã giao dịch) / từ chối (hoàn ví), thành viên hủy lệnh chờ duyệt (hoàn ví).
 */
class WithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private const C = WalletTransaction::WALLET_CASH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->seed(RoleSeeder::class);
        Storage::fake(MemberKyc::DISK);
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function member(array $attributes = [], ?string $kyc = MemberKyc::STATUS_APPROVED, int $cash = 0): Member
    {
        $member = Member::factory()->create($attributes);
        if ($kyc) {
            MemberKyc::factory()->create([
                'member_id' => $member->id, 'status' => $kyc, 'bank_code' => 'VCB', 'bank_account_number' => '0011001234567', 'bank_account_name' => 'NGUYEN VAN AN',
            ]);
        }
        if ($cash) {
            DB::transaction(fn () => Wallet::post($member, self::C, WalletTransaction::TYPE_COMMISSION, $cash, 'Số dư thử'));
        }

        return $member;
    }

    private function staff(string $group): User
    {
        return User::factory()->create(['group_id' => Group::where('name', $group)->value('id')]);
    }

    private function withdraw(Member $member, string|int $amount, string $password = 'password')
    {
        return $this->actingAs($member, 'member')->post(route('member.withdrawals.store'), ['amount' => (string) $amount, 'password' => $password]);
    }

    public function test_conditions_are_listed_and_the_form_only_shows_when_eligible(): void
    {
        $this->assertSame(500000, Withdrawals::minAmount());

        // Chưa KYC + số dư thấp: có link KYC, chưa có form
        $member = $this->member([], null, 200000);
        $this->actingAs($member, 'member')->get(route('member.withdrawals.index'))->assertOk()
            ->assertSee('data-condition="kyc" data-ok="0"', false)->assertSee('data-condition="balance" data-ok="0"', false)
            ->assertSee(route('member.kyc'), false)->assertDontSee('data-withdraw-form', false);
        $this->withdraw($member, 500000)->assertSessionHasErrors('amount');

        // KYC đang chờ duyệt: vẫn chưa rút được
        $pending = $this->member([], MemberKyc::STATUS_PENDING, 900000);
        $this->withdraw($pending, 500000)->assertSessionHasErrors(['amount' => 'Bạn cần được duyệt KYC (xác minh tài khoản) trước khi rút tiền.']);

        // Đủ điều kiện: form + tài khoản nhận (che số), nút Rút tiền trên trang Ví
        $ok = $this->member([], MemberKyc::STATUS_APPROVED, 750000);
        $this->actingAs($ok, 'member')->get(route('member.wallet'))->assertOk()->assertSee('data-withdraw-link', false);
        $this->actingAs($ok, 'member')->get(route('member.withdrawals.index'))->assertOk()
            ->assertSee('data-withdraw-form', false)->assertSee('•••••••••4567')->assertDontSee('0011001234567')->assertSee('NGUYEN VAN AN');

        // Khóa tài khoản: bị đăng xuất khỏi trang thành viên, service cũng chặn
        $locked = $this->member(['status' => Member::STATUS_LOCKED], MemberKyc::STATUS_APPROVED, 900000);
        $this->actingAs($locked, 'member')->get(route('member.withdrawals.index'))->assertRedirect();
        $this->assertSame('Tài khoản của bạn đang bị khóa.', Withdrawals::error($locked, 500000));
    }

    public function test_member_creates_a_withdrawal_and_the_cash_wallet_is_held(): void
    {
        $member = $this->member(['full_name' => 'Nguyễn Văn An'], MemberKyc::STATUS_APPROVED, 1200000);

        // Sai mật khẩu / dưới mức tối thiểu / quá số dư
        $this->withdraw($member, 600000, 'sai-mat-khau')->assertSessionHasErrors('password');
        $this->withdraw($member, 499000)->assertSessionHasErrors('amount');
        $this->withdraw($member, 1300000)->assertSessionHasErrors(['amount' => 'Số dư ví rút tiền không đủ (còn 1.200.000đ).']);
        $this->assertSame(0, Withdrawal::count());

        // Hợp lệ (nhập có dấu chấm): trừ ví ngay, snapshot tài khoản KYC
        $this->withdraw($member, '700.000')->assertRedirect(route('member.withdrawals.index'))->assertSessionHas('success');
        $withdrawal = Withdrawal::sole();
        $this->assertSame(700000, $withdrawal->amount);
        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->status);
        $this->assertStringStartsWith(Withdrawal::CODE_PREFIX, $withdrawal->code);
        $this->assertSame(['VCB', '0011001234567', 'NGUYEN VAN AN'], [$withdrawal->bank_code, $withdrawal->bank_account_number, $withdrawal->bank_account_name]);
        $this->assertNotEmpty($withdrawal->bank_name);
        $this->assertSame(500000, $member->walletBalance(self::C));
        $tx = WalletTransaction::where('withdrawal_id', $withdrawal->id)->sole();
        $this->assertSame([WalletTransaction::TYPE_WITHDRAW, -700000, 500000], [$tx->type, $tx->amount, $tx->balance_after]);
        $this->assertTrue(AuditLog::where('auditable_type', Withdrawal::class)->where('auditable_id', $withdrawal->id)->where('action', 'created')->exists());

        // Đang có lệnh mở: không tạo thêm (dù còn đủ 500.000)
        $this->withdraw($member, 500000)->assertSessionHasErrors(['amount' => 'Bạn đang có một lệnh rút chưa xử lý xong. Vui lòng chờ lệnh đó hoàn tất.']);
        $this->actingAs($member, 'member')->get(route('member.withdrawals.index'))->assertOk()
            ->assertSee('data-condition="open" data-ok="0"', false)->assertDontSee('data-withdraw-form', false)
            ->assertSee($withdrawal->code)->assertSee('data-withdrawal-cancel', false);
        $this->actingAs($member, 'member')->get(route('member.wallet.history'))->assertOk()->assertSee('Rút tiền')->assertSee($withdrawal->code);
    }

    public function test_member_cancels_a_pending_withdrawal_and_gets_the_money_back(): void
    {
        $member = $this->member([], MemberKyc::STATUS_APPROVED, 600000);
        $other = $this->member([], MemberKyc::STATUS_APPROVED, 600000);
        $this->withdraw($member, 600000)->assertSessionHas('success');
        $withdrawal = Withdrawal::sole();
        $this->assertSame(0, $member->walletBalance(self::C));

        // Người khác không hủy được
        $this->actingAs($other, 'member')->post(route('member.withdrawals.cancel', $withdrawal))->assertNotFound();

        $this->actingAs($member, 'member')->post(route('member.withdrawals.cancel', $withdrawal))->assertSessionHas('success');
        $this->assertSame(Withdrawal::STATUS_CANCELLED, $withdrawal->fresh()->status);
        $this->assertSame(600000, $member->walletBalance(self::C));
        $this->assertSame([-600000, 600000], WalletTransaction::where('withdrawal_id', $withdrawal->id)->orderBy('id')->pluck('amount')->all());

        // Hủy lần nữa: không hoàn thêm
        $this->actingAs($member, 'member')->post(route('member.withdrawals.cancel', $withdrawal))->assertSessionHas('error');
        $this->assertSame(600000, $member->walletBalance(self::C));

        // Lệnh đã duyệt: thành viên không hủy được nữa
        $this->withdraw($member, 500000)->assertSessionHas('success');
        $second = Withdrawal::latest('id')->first();
        $this->assertTrue(Withdrawals::approve($second, $this->staff('Kế toán')));
        $this->actingAs($member, 'member')->post(route('member.withdrawals.cancel', $second))->assertSessionHas('error');
        $this->assertSame(Withdrawal::STATUS_APPROVED, $second->fresh()->status);
    }

    public function test_accountant_approves_then_marks_the_transfer_paid(): void
    {
        $member = $this->member(['full_name' => 'Nguyễn Văn An'], MemberKyc::STATUS_APPROVED, 800000);
        $this->withdraw($member, 800000)->assertSessionHas('success');
        $withdrawal = Withdrawal::sole();
        $accountant = $this->staff('Kế toán');

        // Quyền: CSKH không xem được
        $this->actingAs($this->staff('CSKH'), 'web')->get(route('backend.withdrawals.index'))->assertForbidden();

        $this->actingAs($accountant, 'web')->get(route('backend.withdrawals.index'))->assertOk()->assertSee($withdrawal->code)->assertSee('Nguyễn Văn An');
        $this->actingAs($accountant, 'web')->get(route('backend.withdrawals.show', $withdrawal))->assertOk()
            ->assertSee('0011001234567')->assertSee('id="approve-withdrawal-form"', false)->assertSee('id="reject-withdrawal-form"', false)
            ->assertDontSee('id="paid-withdrawal-form"', false);
        $this->actingAs($accountant, 'web')->get(route('backend.dashboard'))->assertOk()->assertSee('data-todo="withdrawals" data-count="1"', false);

        // Chưa duyệt thì chưa đánh dấu đã chuyển được
        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.paid', $withdrawal), ['payment_reference' => 'FT1'])->assertSessionHas('error');

        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.approve', $withdrawal))->assertSessionHas('success');
        $withdrawal->refresh();
        $this->assertSame([Withdrawal::STATUS_APPROVED, $accountant->id], [$withdrawal->status, $withdrawal->reviewed_by]);
        $this->actingAs($accountant, 'web')->get(route('backend.withdrawals.show', $withdrawal))->assertOk()->assertSee('id="paid-withdrawal-form"', false);

        // Thiếu mã giao dịch
        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.paid', $withdrawal), ['_form' => 'paid', 'payment_reference' => ''])->assertSessionHasErrors('payment_reference');
        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.paid', $withdrawal), ['_form' => 'paid', 'payment_reference' => ' ft24315abc ', 'payment_note' => 'Chuyển qua VCB'])
            ->assertSessionHas('success');
        $withdrawal->refresh();
        $this->assertSame([Withdrawal::STATUS_PAID, 'FT24315ABC', $accountant->id], [$withdrawal->status, $withdrawal->payment_reference, $withdrawal->paid_by]);
        $this->assertNotNull($withdrawal->paid_at);
        $this->assertSame(0, $member->walletBalance(self::C));

        // Đã chuyển rồi: không từ chối / hoàn được nữa
        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.reject', $withdrawal), ['reason' => 'Thử từ chối'])->assertSessionHas('error');
        $this->assertSame(0, $member->walletBalance(self::C));

        // Mã giao dịch không dùng lại cho lệnh khác
        $member->refresh();
        DB::transaction(fn () => Wallet::post($member, self::C, WalletTransaction::TYPE_COMMISSION, 500000, 'Thêm'));
        $this->withdraw($member, 500000)->assertSessionHas('success');
        $second = Withdrawal::latest('id')->first();
        Withdrawals::approve($second, $accountant);
        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.paid', $second), ['payment_reference' => 'FT24315ABC'])->assertSessionHasErrors('payment_reference');

        // Thành viên thấy trạng thái đã chuyển
        $this->actingAs($member, 'member')->get(route('member.withdrawals.index'))->assertOk()->assertSee('Đã chuyển khoản');
    }

    public function test_reject_refunds_the_wallet_and_requires_a_reason(): void
    {
        $member = $this->member([], MemberKyc::STATUS_APPROVED, 900000);
        $this->withdraw($member, 900000)->assertSessionHas('success');
        $withdrawal = Withdrawal::sole();
        $accountant = $this->staff('Kế toán');
        Withdrawals::approve($withdrawal, $accountant);

        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.reject', $withdrawal), ['_form' => 'reject', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($accountant, 'web')->post(route('backend.withdrawals.reject', $withdrawal), ['_form' => 'reject', 'reason' => 'Sai tên chủ tài khoản'])->assertSessionHas('success');
        $withdrawal->refresh();
        $this->assertSame([Withdrawal::STATUS_REJECTED, 'Sai tên chủ tài khoản'], [$withdrawal->status, $withdrawal->reject_reason]);
        $this->assertSame(900000, $member->walletBalance(self::C));
        $refund = WalletTransaction::where('withdrawal_id', $withdrawal->id)->where('type', WalletTransaction::TYPE_WITHDRAW_REFUND)->sole();
        $this->assertSame(900000, $refund->amount);

        // Từ chối lần hai không hoàn thêm
        $this->assertFalse(Withdrawals::reject($withdrawal, $accountant, 'Lần hai'));
        $this->assertSame(900000, $member->walletBalance(self::C));

        // Thành viên thấy lý do và rút lại được
        $this->actingAs($member, 'member')->get(route('member.withdrawals.index'))->assertOk()->assertSee('Sai tên chủ tài khoản')->assertSee('data-withdraw-form', false);
    }

    public function test_permissions_export_and_search(): void
    {
        $member = $this->member(['full_name' => 'Trần Thị Bình', 'phone' => '0912345678'], MemberKyc::STATUS_APPROVED, 500000);
        $this->withdraw($member, 500000)->assertSessionHas('success');
        $withdrawal = Withdrawal::sole();

        // Nhóm chỉ có quyền xem: không duyệt / từ chối / đánh dấu đã chuyển / xuất được
        $viewer = User::factory()->create(['group_id' => Group::create(['name' => 'Chỉ xem rút tiền', 'permission_data' => ['backend_access', 'withdrawal']])->id]);
        $this->actingAs($viewer, 'web')->get(route('backend.withdrawals.show', $withdrawal))->assertOk()->assertDontSee('id="approve-withdrawal-form"', false);
        $this->actingAs($viewer, 'web')->post(route('backend.withdrawals.approve', $withdrawal))->assertForbidden();
        $this->actingAs($viewer, 'web')->post(route('backend.withdrawals.reject', $withdrawal), ['reason' => 'Không hợp lệ'])->assertForbidden();
        $this->actingAs($viewer, 'web')->post(route('backend.withdrawals.paid', $withdrawal), ['payment_reference' => 'FT1'])->assertForbidden();
        $this->actingAs($viewer, 'web')->get(route('backend.withdrawals.export'))->assertForbidden();
        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);

        $accountant = $this->staff('Kế toán');
        foreach (['Bình', '0912345678', $withdrawal->code] as $q) {
            $this->actingAs($accountant, 'web')->get(route('backend.withdrawals.index', ['q' => $q]))->assertOk()->assertSee($withdrawal->code);
        }
        $this->actingAs($accountant, 'web')->get(route('backend.withdrawals.index', ['q' => 'không có ai']))->assertOk()->assertDontSee($withdrawal->code);
        $this->actingAs($accountant, 'web')->get(route('backend.withdrawals.index', ['tab' => Withdrawal::STATUS_PAID]))->assertOk()->assertDontSee($withdrawal->code);

        $this->actingAs($accountant, 'web')->get(route('backend.withdrawals.export', ['tab' => Withdrawal::STATUS_PENDING]))->assertOk()->assertDownload();
        $this->assertTrue(AuditLog::where('auditable_type', Withdrawal::class)->where('action', 'exported')->exists());
    }

    public function test_new_withdrawal_notifies_staff_without_the_account_number(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $token = '1234567890:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw9';
        NotificationSettings::save(['telegram_enabled' => true, 'telegram_token' => $token, 'telegram_chat_id' => '-1001234567890', 'events' => ['withdrawal_requested' => true]]);

        $member = $this->member(['full_name' => 'Nguyễn Văn An', 'referral_code' => 'ANAN123'], MemberKyc::STATUS_APPROVED, 500000);
        $this->withdraw($member, 500000)->assertSessionHas('success');
        $withdrawal = Withdrawal::sole();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request['text'], 'Lệnh rút tiền mới — '.$withdrawal->code)
            && str_contains($request['text'], 'Thành viên: Nguyễn Văn An (mã ANAN123)') && str_contains($request['text'], route('backend.withdrawals.show', $withdrawal))
            && ! str_contains($request['text'], '0011001234567'));
    }

    public function test_minimum_follows_the_setting(): void
    {
        AffiliateSettings::save(['min_withdraw' => 1000000]);
        $member = $this->member([], MemberKyc::STATUS_APPROVED, 900000);
        $this->withdraw($member, 900000)->assertSessionHasErrors(['amount' => 'Số tiền rút tối thiểu 1.000.000đ.']);
        $this->actingAs($member, 'member')->get(route('member.withdrawals.index'))->assertOk()->assertSee('data-condition="balance" data-ok="0"', false)->assertSee('1.000.000');
    }
}
