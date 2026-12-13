<?php

namespace Tests\Feature;

use App\Http\Controllers\Backend\MemberController;
use App\Models\AuditLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Đặt lại mật khẩu thành viên ở trang quản trị (13/12/2026): quyền member/reset_password, mật khẩu ngẫu nhiên hiện một lần để
 * quản trị sao chép gửi thành viên, mật khẩu cũ hết dùng, thiết bị đang đăng nhập bị đăng xuất, nhật ký không ghi mật khẩu.
 */
class MemberPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    private function staff(string $role): User
    {
        return User::factory()->create(['group_id' => Group::where('name', $role)->value('id')]);
    }

    public function test_random_password_is_readable_and_meets_member_rules(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $password = MemberController::randomPassword();
            $this->assertSame(MemberController::PASSWORD_LENGTH, strlen($password));
            $this->assertMatchesRegularExpression('/^[a-hj-km-np-z2-9]+$/', $password);   // không 0 o 1 l i, không chữ hoa
            $this->assertMatchesRegularExpression('/[a-z]/', $password);
            $this->assertMatchesRegularExpression('/\d/', $password);
            $seen[$password] = true;
        }
        $this->assertCount(200, $seen);
    }

    public function test_admin_resets_password_and_sees_it_once(): void
    {
        $member = Member::factory()->create(['full_name' => 'Bùi Thị Hợi', 'phone' => '0912345678', 'password' => 'matkhaucu1']);
        $oldToken = $member->remember_token;
        $ops = $this->staff('Vận hành');

        $this->actingAs($ops, 'web')->get(route('backend.members.show', $member))->assertOk()
            ->assertSee('Mật khẩu đăng nhập')->assertSee('Đặt lại mật khẩu')->assertDontSee('data-new-password', false);

        $response = $this->actingAs($ops, 'web')->post(route('backend.members.reset-password', $member))
            ->assertRedirect(route('backend.members.show', $member));
        $password = session('member_new_password')['password'];

        $member->refresh();
        $this->assertTrue(Hash::check($password, $member->password));
        $this->assertFalse(Hash::check('matkhaucu1', $member->password));
        $this->assertNotSame($oldToken, $member->remember_token);

        // Trang sau khi đặt lại hiện mật khẩu + nút sao chép; tải lại thì không còn
        $this->followRedirects($response)->assertOk()
            ->assertSee('data-new-password-value>'.$password.'<', false)
            ->assertSee('data-copy-text="'.$password.'"', false)
            ->assertSee('mật khẩu mới của tài khoản 0912345678 là '.$password);
        $this->actingAs($ops, 'web')->get(route('backend.members.show', $member))->assertDontSee($password);

        // Đăng nhập: mật khẩu cũ hỏng, mật khẩu mới vào được
        $this->post(route('member.login'), ['phone' => '0912345678', 'password' => 'matkhaucu1']);
        $this->assertGuest('member');
        $this->post(route('member.login'), ['phone' => '0912345678', 'password' => $password]);
        $this->assertAuthenticatedAs($member, 'member');

        // Nhật ký có dòng đặt lại, không chứa mật khẩu
        $log = AuditLog::where('auditable_type', Member::class)->where('auditable_id', $member->id)->latest('id')->first();
        $this->assertStringContainsString('Đặt lại mật khẩu', (string) $log->description);
        $this->assertStringNotContainsString($password, json_encode(AuditLog::all()->toArray()));
    }

    public function test_open_member_session_is_logged_out_after_reset(): void
    {
        $member = Member::factory()->create(['phone' => '0987654321', 'password' => 'matkhaucu1']);
        // Đăng nhập thật (phiên lưu hash mật khẩu)
        $this->post(route('member.login'), ['phone' => '0987654321', 'password' => 'matkhaucu1']);
        $this->assertAuthenticatedAs($member, 'member');
        $this->get('/tai-khoan')->assertOk();
        $this->get('/tai-khoan')->assertOk();

        // Quản trị đặt lại (đổi mật khẩu thẳng trong DB, như request từ máy khác)
        $member->forceFill(['password' => MemberController::randomPassword()])->saveQuietly();
        auth('member')->forgetUser();

        $this->get('/tai-khoan')->assertRedirect(route('member.login'));
        auth('member')->forgetUser();
        $this->get('/tai-khoan')->assertRedirect(route('member.login'));
    }

    public function test_requires_reset_password_permission(): void
    {
        $member = Member::factory()->create(['password' => 'matkhaucu1']);
        $hash = $member->password;
        // Nhóm chỉ xem thành viên (không tick "Đặt lại mật khẩu")
        $viewerGroup = Group::create(['name' => 'Chỉ xem thành viên', 'permission_data' => ['backend_access', 'member', 'member/lock']]);
        $viewer = User::factory()->create(['group_id' => $viewerGroup->id]);
        $this->assertTrue($viewer->can('member'));

        $this->actingAs($viewer, 'web')->get(route('backend.members.show', $member))->assertOk()->assertDontSee('reset-password-form');
        $this->actingAs($viewer, 'web')->post(route('backend.members.reset-password', $member))->assertForbidden();
        $this->assertSame($hash, $member->fresh()->password);

        $this->actingAs($this->staff('CSKH'), 'web')->post(route('backend.members.reset-password', $member))->assertRedirect();
        $this->assertNotSame($hash, $member->fresh()->password);
    }
}
