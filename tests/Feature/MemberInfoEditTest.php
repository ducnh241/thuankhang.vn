<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sửa thông tin thành viên ở trang quản trị (14/12/2026): quyền member/edit, họ tên / SĐT (tên đăng nhập) / email, chuẩn hóa
 * như lúc đăng ký, không trùng thành viên khác, bắt buộc lý do, nhật ký ghi cũ → mới; đổi SĐT thì đăng nhập bằng số mới.
 */
class MemberInfoEditTest extends TestCase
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

    private function update(User $user, Member $member, array $data)
    {
        return $this->actingAs($user, 'web')->from(route('backend.members.show', $member))
            ->put(route('backend.members.info', $member), ['_form' => 'info', 'reason' => 'Thành viên yêu cầu qua hotline', ...$data]);
    }

    public function test_admin_updates_name_phone_and_email(): void
    {
        $member = Member::factory()->create(['full_name' => 'Bùi Thị Hợi', 'phone' => '0912345678', 'email' => 'hoi@example.com', 'password' => 'matkhau123']);
        $ops = $this->staff('Vận hành');

        $this->actingAs($ops, 'web')->get(route('backend.members.show', $member))->assertOk()
            ->assertSee('id="edit-info-form"', false)->assertSee('id="edit-info-link"', false)->assertSee('value="0912345678"', false);

        // Chuẩn hóa: +84 → 0, gọn khoảng trắng, email chữ thường
        $this->update($ops, $member, ['full_name' => '  Bùi   Thị  Hời ', 'phone' => '+84 987 654 321', 'email' => ' Hoi.Moi@Example.COM '])
            ->assertRedirect(route('backend.members.show', $member))->assertSessionHas('success', fn ($m) => str_contains($m, 'đăng nhập bằng số mới 0987654321'));
        $member->refresh();
        $this->assertSame(['Bùi Thị Hời', '0987654321', 'hoi.moi@example.com'], [$member->full_name, $member->phone, $member->email]);

        $log = AuditLog::where('auditable_type', Member::class)->where('auditable_id', $member->id)->latest('id')->first();
        $this->assertStringContainsString('Số điện thoại: 0912345678 → 0987654321', $log->description);
        $this->assertStringContainsString('Lý do: Thành viên yêu cầu qua hotline', $log->description);
        $this->assertSame(['full_name' => 'Bùi Thị Hợi', 'phone' => '0912345678', 'email' => 'hoi@example.com'], $log->changes['old']);

        // Đăng nhập bằng số mới, số cũ không dùng được
        $this->post(route('member.login.store'), ['phone' => '0912345678', 'password' => 'matkhau123']);
        $this->assertGuest('member');
        $this->post(route('member.login.store'), ['phone' => '0987654321', 'password' => 'matkhau123']);
        $this->assertAuthenticatedAs($member->fresh(), 'member');

        // Xóa email (để trống)
        auth('member')->logout();
        $this->update($ops, $member, ['full_name' => 'Bùi Thị Hời', 'phone' => '0987654321', 'email' => ''])->assertSessionHas('success');
        $this->assertNull($member->fresh()->email);

        // Không đổi gì
        $this->update($ops, $member, ['full_name' => 'Bùi Thị Hời', 'phone' => '0987654321', 'email' => ''])->assertSessionHas('error');
    }

    public function test_validation_duplicates_and_reason(): void
    {
        Member::factory()->create(['phone' => '0911111111', 'email' => 'dang.dung@example.com']);
        $member = Member::factory()->create(['full_name' => 'Trần Văn Bình', 'phone' => '0922222222', 'email' => null]);
        $cskh = $this->staff('CSKH');
        $base = ['full_name' => 'Trần Văn Bình', 'phone' => '0922222222', 'email' => ''];

        $this->update($cskh, $member, [...$base, 'phone' => '0911111111'])->assertSessionHasErrors(['phone' => 'Số điện thoại này đã là tài khoản của thành viên khác.']);
        $this->update($cskh, $member, [...$base, 'phone' => '0123'])->assertSessionHasErrors('phone');
        $this->update($cskh, $member, [...$base, 'email' => 'DANG.DUNG@example.com'])->assertSessionHasErrors(['email' => 'Email này đã được dùng cho thành viên khác.']);
        $this->update($cskh, $member, [...$base, 'email' => 'khong-hop-le'])->assertSessionHasErrors('email');
        $this->update($cskh, $member, [...$base, 'full_name' => ' '])->assertSessionHasErrors('full_name');
        $this->update($cskh, $member, [...$base, 'full_name' => 'Trần Văn Bính', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('Trần Văn Bình', $member->fresh()->full_name);

        // Giữ nguyên SĐT của chính mình không bị báo trùng
        $this->update($cskh, $member, [...$base, 'full_name' => 'Trần Văn Bính'])->assertSessionHas('success');
        $this->assertSame('Trần Văn Bính', $member->fresh()->full_name);
    }

    public function test_requires_edit_permission(): void
    {
        $member = Member::factory()->create(['full_name' => 'Lê Văn Cường', 'phone' => '0933333333']);
        $viewer = User::factory()->create(['group_id' => Group::create(['name' => 'Chỉ xem thành viên', 'permission_data' => ['backend_access', 'member']])->id]);

        $this->actingAs($viewer, 'web')->get(route('backend.members.show', $member))->assertOk()
            ->assertDontSee('id="edit-info-form"', false)->assertDontSee('id="edit-info-link"', false);
        $this->update($viewer, $member, ['full_name' => 'Đổi Tên', 'phone' => '0933333333'])->assertForbidden();
        $this->assertSame('Lê Văn Cường', $member->fresh()->full_name);

        // Kế toán mặc định không có quyền sửa thông tin thành viên
        $this->assertFalse($this->staff('Kế toán')->can('member/edit'));
        $this->assertTrue($this->staff('CSKH')->can('member/edit'));
    }
}
