<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Group;
use App\Models\Level;
use App\Models\LevelHistory;
use App\Models\Member;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\InternalMembers;
use App\Support\AffiliateSettings;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Thành viên nội bộ (31/12/2026): lên thẳng cấp nội bộ (mặc định Đại lý) không cần mua gói, hưởng hoa hồng như thường,
 * cấp bù đơn F1 cũ "không được nhận"; bỏ khỏi danh sách giữ cấp; đổi cấp nội bộ nâng cả danh sách.
 */
class InternalMembersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    private function pay(Member $buyer, int $amount, string $ref): Order
    {
        $order = Order::factory()->create(['member_id' => $buyer->id, 'goods_amount' => $amount, 'vat_amount' => 0, 'shipping_fee' => 0, 'total_amount' => $amount]);
        $accountant = User::factory()->create(['group_id' => Group::where('name', 'Kế toán')->value('id')]);
        $this->actingAs($accountant, 'web')->post(route('backend.orders.confirm-payment', $order), ['payment_reference' => $ref, 'paid_amount' => (string) $amount])
            ->assertSessionHas('success');
        auth('web')->logout();

        return $order->fresh();
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create();
    }

    public function test_adding_activates_raises_to_dai_ly_and_back_pays_skipped_f1_lines(): void
    {
        $staff = Member::factory()->create(['full_name' => 'Nhân viên A', 'phone' => '0900000001', 'referral_code' => 'NVA0001', 'activated_at' => null]);
        $buyer = Member::factory()->create(['referrer_id' => $staff->id]);
        $old = $this->pay($buyer, 10_000_000, 'FT1');
        $this->assertSame('Người hưởng chưa kích hoạt tài khoản', Commission::where('order_id', $old->id)->sole()->skip_reason);

        $this->actingAs($this->admin(), 'web')
            ->post(route('backend.affiliate.internal-members.store'), ['member' => 'nva0001', 'note' => 'Nhân viên kinh doanh'])
            ->assertRedirect(route('backend.affiliate.internal-members.index'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'cấp Đại lý') && str_contains($m, 'Cấp bù hoa hồng 1 đơn cũ: 1.425.000 đ'));

        $staff->refresh();
        $this->assertTrue($staff->isInternal());
        $this->assertTrue($staff->isActivated());
        $this->assertSame('Đại lý', $staff->level->name);
        $this->assertSame(0, (int) $staff->cumulative_amount);
        $this->assertSame('Thành viên nội bộ', LevelHistory::where('member_id', $staff->id)->latest('id')->value('note'));

        // Đơn cũ: dòng skipped được thay bằng dòng 15% (10tr × 95% × 15% = 1.425.000), cộng ví 70% / 20%
        $lines = Commission::withSuperseded()->where('order_id', $old->id)->orderBy('revision')->get();
        $this->assertCount(2, $lines);
        $this->assertNotNull($lines[0]->superseded_at);
        $this->assertSame([Commission::STATUS_CREDITED, 'Đại lý', '15.00', 1_425_000], [$lines[1]->status, $lines[1]->level_name, (string) $lines[1]->rate_percent, $lines[1]->amount]);
        $this->assertSame([997_500, 285_000], [$staff->walletBalance(), $staff->walletBalance(WalletTransaction::WALLET_RECONSUME)]);
        $this->assertSame([WalletTransaction::TYPE_COMMISSION_ADJUST], WalletTransaction::where('member_id', $staff->id)->pluck('type')->unique()->values()->all());

        // Đơn mới sau đó: tính như Đại lý bình thường
        $new = $this->pay($buyer, 2_000_000, 'FT2');
        $line = Commission::where('order_id', $new->id)->sole();
        $this->assertSame([Commission::STATUS_CREDITED, 'Đại lý', 285_000], [$line->status, $line->level_name, $line->amount]);

        // Thêm lại: không cấp bù lần nữa
        $this->assertTrue(InternalMembers::add($staff)['already']);
        $this->assertSame(2, Commission::withSuperseded()->where('order_id', $old->id)->count());
        $this->assertSame(1, AuditLog::where('description', 'like', 'Thêm vào danh sách thành viên nội bộ%Nhân viên kinh doanh')->count());

        // Trang danh sách + nhãn ở hồ sơ
        $this->actingAs($this->admin(), 'web')->get(route('backend.affiliate.internal-members.index'))->assertOk()->assertSee('Nhân viên A')->assertSee('NVA0001');
        $this->get(route('backend.members.show', $staff))->assertOk()->assertSee('data-internal-badge', false);
    }

    public function test_internal_member_keeps_higher_level_and_still_levels_up_by_buying(): void
    {
        $npp = Level::where('threshold_amount', 100_000_000)->firstOrFail();
        $big = Member::factory()->create(['level_id' => $npp->id, 'activated_at' => now()->subYear()]);
        InternalMembers::add($big);
        $this->assertSame($npp->id, $big->fresh()->level_id);

        $staff = Member::factory()->create(['activated_at' => null]);
        InternalMembers::add($staff);
        $this->pay($staff, 15_000_000, 'FT3');
        $this->assertSame(15_000_000, $staff->fresh()->level->threshold_amount);
    }

    public function test_removing_keeps_level_and_commissions(): void
    {
        $staff = Member::factory()->create(['activated_at' => null]);
        InternalMembers::add($staff);
        $this->actingAs($this->admin(), 'web')->delete(route('backend.affiliate.internal-members.destroy', $staff))->assertSessionHas('success');

        $staff->refresh();
        $this->assertFalse($staff->isInternal());
        $this->assertSame('Đại lý', $staff->level->name);
        $this->assertTrue($staff->isActivated());
    }

    public function test_changing_internal_level_raises_everyone_below_it(): void
    {
        $a = Member::factory()->create(['activated_at' => null]);
        $b = Member::factory()->create(['activated_at' => null]);
        InternalMembers::add($a);
        InternalMembers::add($b);
        $outsider = Member::factory()->create(['activated_at' => null]);

        $dl1 = Level::where('threshold_amount', 15_000_000)->firstOrFail();
        $this->actingAs($this->admin(), 'web')->put(route('backend.affiliate.internal-members.level'), ['level_id' => $dl1->id])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Đã nâng 2 người'));
        $this->assertSame($dl1->id, AffiliateSettings::get('internal_level_id'));
        $this->assertSame([$dl1->id, $dl1->id], [$a->fresh()->level_id, $b->fresh()->level_id]);
        $this->assertNotSame($dl1->id, $outsider->fresh()->level_id);

        // Hạ cấp nội bộ: không hạ ai; người thêm mới vào cấp mới
        $dl = Level::where('name', 'Đại lý')->firstOrFail();
        InternalMembers::setLevel($dl);
        $this->assertSame($dl1->id, $a->fresh()->level_id);
        $c = Member::factory()->create(['activated_at' => null]);
        InternalMembers::add($c);
        $this->assertSame('Đại lý', $c->fresh()->level->name);
    }

    public function test_add_validates_lookup_and_requires_edit_permission(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'web')->post(route('backend.affiliate.internal-members.store'), ['member' => '0999999999'])
            ->assertSessionHasErrors('member');
        $this->post(route('backend.affiliate.internal-members.store'), ['member' => ''])->assertSessionHasErrors('member');

        $accountant = User::factory()->create(['group_id' => Group::where('name', 'Kế toán')->value('id')]);
        $member = Member::factory()->create(['phone' => '0900000009']);
        $this->actingAs($accountant, 'web')->post(route('backend.affiliate.internal-members.store'), ['member' => '0900000009'])->assertForbidden();
        $this->assertFalse($member->fresh()->isInternal());
    }
}
