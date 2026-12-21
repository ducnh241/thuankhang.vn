<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Group;
use App\Models\Level;
use App\Models\Member;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Migration 2026_12_21_000001: cấp bù hoa hồng F1 đơn TKESWQ96NE (người hưởng kích hoạt sau khi đơn được thanh toán) theo
 * cấp hiện tại Đại lý 15%; dòng cũ giữ lại, đánh dấu đã tính lại; chạy lại không cộng thêm.
 */
class GrantCommissionTkeswq96neMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_21_000001_grant_commission_order_tkeswq96ne.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    /** @return array{0: Member, 1: Order} */
    private function scenario(): array
    {
        $referrer = Member::factory()->create(['full_name' => 'Lê Ngọc Huyền', 'referral_code' => 'K4RX6WA', 'activated_at' => null]);
        $buyer = Member::factory()->create(['referrer_id' => $referrer->id]);
        $order = Order::factory()->create(['code' => 'TKESWQ96NE', 'member_id' => $buyer->id, 'goods_amount' => 15_000_000, 'vat_amount' => 0, 'shipping_fee' => 0, 'total_amount' => 15_000_000]);
        $accountant = User::factory()->create(['group_id' => Group::where('name', 'Kế toán')->value('id')]);
        $this->actingAs($accountant, 'web')->post(route('backend.orders.confirm-payment', $order), ['payment_reference' => 'FT1', 'paid_amount' => '15000000'])
            ->assertSessionHas('success');
        auth('web')->logout();

        // 7 phút sau người giới thiệu kích hoạt, nay ở cấp Đại lý
        $referrer->forceFill(['activated_at' => now()->addMinutes(7), 'level_id' => Level::where('name', 'Đại lý')->value('id')])->save();
        $this->assertSame('Người hưởng chưa kích hoạt tài khoản', Commission::where('order_id', $order->id)->sole()->skip_reason);

        return [$referrer->fresh(), $order->fresh()];
    }

    private function migrate(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    public function test_grants_f1_commission_at_current_level_and_is_idempotent(): void
    {
        [$referrer, $order] = $this->scenario();
        $this->migrate();

        $lines = Commission::withSuperseded()->where('order_id', $order->id)->orderBy('revision')->get();
        $this->assertCount(2, $lines);
        $this->assertNotNull($lines[0]->superseded_at);
        $this->assertSame(Commission::STATUS_SKIPPED, $lines[0]->status);

        $new = $lines[1];
        $this->assertNull($new->superseded_at);
        $this->assertSame([2, Commission::STATUS_CREDITED, 'Đại lý', '15.00', 14_250_000, 2_137_500, 1_496_250, 427_500, 213_750],
            [$new->revision, $new->status, $new->level_name, (string) $new->rate_percent, $new->base_amount, $new->amount, $new->cash_amount, $new->reconsume_amount, $new->tax_amount]);
        $this->assertTrue($new->created_at->equalTo($order->paid_at));

        $this->assertSame([1_496_250, 427_500], [$referrer->walletBalance(), $referrer->walletBalance(WalletTransaction::WALLET_RECONSUME)]);
        $tx = WalletTransaction::where('member_id', $referrer->id)->orderBy('id')->get();
        $this->assertSame([WalletTransaction::TYPE_COMMISSION_ADJUST], $tx->pluck('type')->unique()->values()->all());
        $this->assertSame([$new->id], $tx->pluck('commission_id')->unique()->values()->all());
        $this->assertStringContainsString('Cấp bù hoa hồng F1 đơn TKESWQ96NE', $tx->first()->note);
        $this->assertSame(1, AuditLog::where('description', 'like', 'Cấp bù hoa hồng F1 đơn TKESWQ96NE%')->count());

        $summary = $referrer->walletSummary();
        $this->assertSame([2_137_500, 1, 0], [$summary['total'], $summary['lines'], $summary['skipped']]);

        // Sổ hoa hồng, chế độ "Đã tính lại": dòng "không được nhận" cũ ghi rõ lần tính lại đã được nhận bao nhiêu
        $admin = User::factory()->create(['group_id' => Group::where('name', 'Kế toán')->value('id')]);
        $this->actingAs($admin, 'web')->get(route('backend.members.commissions', [$referrer, 'view' => 'superseded']))->assertOk()
            ->assertSee('Tính lại '.now()->format('d/m').': được nhận 2.137.500 đ (Đại lý · 15%)')->assertDontSee('data-revoked', false);

        // Chạy lại: không còn dòng "chưa kích hoạt" hiện hành → không làm gì
        $this->migrate();
        $this->assertSame(2, Commission::withSuperseded()->where('order_id', $order->id)->count());
        $this->assertSame(2, WalletTransaction::where('member_id', $referrer->id)->count());
        $this->assertSame(1_496_250, $referrer->walletBalance());
    }

    public function test_skips_when_current_rate_differs_from_approved(): void
    {
        [$referrer, $order] = $this->scenario();
        $referrer->forceFill(['level_id' => Level::where('name', 'Cộng tác viên')->value('id')])->save();
        $this->migrate();

        $this->assertSame(1, Commission::withSuperseded()->where('order_id', $order->id)->count());
        $this->assertSame(0, WalletTransaction::where('member_id', $referrer->id)->count());
    }

    public function test_does_nothing_without_the_order(): void
    {
        $this->migrate();
        $this->assertSame(0, Commission::withSuperseded()->count());
        $this->assertSame(0, WalletTransaction::count());
    }
}
