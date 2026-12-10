<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\KpiBonusLine;
use App\Models\KpiBonusPeriod;
use App\Models\KpiTier;
use App\Models\KpiYearTier;
use App\Models\Member;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\KpiBonus;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Thưởng KPI (chủ dự án chốt 10/12/2026): thưởng tháng theo nhóm nhỏ (nhánh lớn giữ chênh lệch sang tháng sau, cần đủ F1,
 * 100% ví rút tiền); thưởng cuối năm theo nhóm nhỏ cả năm tính một lần (không cần F1, chia như hoa hồng); chỉ cộng ví khi kế
 * toán duyệt (từ ngày 1 kỳ sau, không hạn chót); cấu hình bậc năm ở trang KPI.
 */
class KpiBonusTest extends TestCase
{
    use RefreshDatabase;

    private Member $boss;

    private Member $left;

    private Member $right;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->seed(RoleSeeder::class);
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo(Carbon::create(2026, 9, 1, 9));

        // Bậc tháng mặc định: 10tr–100tr 3% · 100tr–500tr 5% · … (cần 5 F1). Chủ: 2 F1 hai nhánh + 3 F1 nữa (vào nhánh A).
        $this->boss = $this->member('Chủ');
        $this->left = $this->member('Trái', $this->boss, 'L');
        $this->right = $this->member('Phải', $this->boss, 'R');
        foreach (['F1 ba', 'F1 bốn', 'F1 năm'] as $name) {
            $this->member($name, $this->boss, 'L');
        }
    }

    private function member(string $name, ?Member $referrer = null, ?string $side = null, array $attributes = []): Member
    {
        return Member::factory()->create([
            'full_name' => $name, 'referrer_id' => $referrer?->id, 'sponsor_side' => $side, 'activated_at' => now(), ...$attributes,
        ])->fresh();
    }

    private function paid(Member $member, int $amount, string $paidAt): Order
    {
        return Order::factory()->status(Order::STATUS_PAID)->create([
            'member_id' => $member->id, 'goods_amount' => $amount, 'total_amount' => $amount, 'paid_amount' => $amount, 'paid_at' => Carbon::parse($paidAt),
        ]);
    }

    private function row(array $sheet, Member $member): ?array
    {
        return $sheet['rows']->firstWhere('member_id', $member->id);
    }

    private function staff(string $group): User
    {
        return User::factory()->create(['group_id' => Group::where('name', $group)->value('id')]);
    }

    /** Tháng 10: A 30tr / B 12tr; tháng 11: chỉ B thêm 20tr; tháng 12: không có đơn. Đơn của chính Chủ không tính. */
    private function seedOrders(): void
    {
        $grandchild = $this->member('Cháu trái', $this->left, 'L');
        $this->paid($this->left, 10_000_000, '2026-10-03 10:00');
        $this->paid($grandchild, 20_000_000, '2026-10-15 10:00');
        $this->paid($this->right, 12_000_000, '2026-10-20 10:00');
        $this->paid($this->boss, 99_000_000, '2026-10-21 10:00');
        $this->paid($this->right, 20_000_000, '2026-11-10 10:00');
    }

    public function test_month_small_group_carries_the_big_leg_difference_and_needs_enough_f1(): void
    {
        $this->seedOrders();
        $this->travelTo(Carbon::create(2026, 12, 5, 9));
        $sheets = KpiBonus::monthSheets('2026-12');

        // Tháng 10: A = 10 + 20 (cộng dồn tới lá) = 30tr, B = 12tr → nhóm nhỏ 12tr × 3% = 360.000; A giữ 18tr sang tháng 11
        $oct = $this->row($sheets['2026-10'], $this->boss);
        $this->assertSame([['L' => 30_000_000, 'R' => 12_000_000], 12_000_000, 'R', 5, '3.00', 360_000, KpiBonus::STATUS_PAID, ['L' => 18_000_000, 'R' => 0]],
            [$oct['total'], $oct['small'], $oct['small_side'], $oct['f1_count'], $oct['rate'], $oct['amount'], $oct['status'], $oct['carry_out']]);
        $this->assertSame([360_000, 1], [$sheets['2026-10']['total_amount'], $sheets['2026-10']['paid_count']]);

        // Tháng 11: A = 18tr chuyển sang + 0, B = 0 + 20tr → nhóm nhỏ 18tr × 3% = 540.000; B giữ 2tr
        $nov = $this->row($sheets['2026-11'], $this->boss);
        $this->assertSame([['L' => 18_000_000, 'R' => 0], ['L' => 0, 'R' => 20_000_000], 18_000_000, 540_000, ['L' => 0, 'R' => 2_000_000]],
            [$nov['carry_in'], $nov['new'], $nov['small'], $nov['amount'], $nov['carry_out']]);

        // Tháng 12: chỉ còn 2tr chuyển sang ở B → nhóm nhỏ 0, giữ nguyên 2tr
        $dec = $this->row($sheets['2026-12'], $this->boss);
        $this->assertSame([0, KpiBonus::STATUS_NO_TIER, ['L' => 0, 'R' => 2_000_000]], [$dec['small'], $dec['status'], $dec['carry_out']]);

        // Thiếu F1: một F1 chưa kích hoạt → còn 4/5, tháng đạt bậc vẫn đối trừ như thường
        Member::where('full_name', 'F1 năm')->update(['activated_at' => null]);
        $sheets = KpiBonus::monthSheets('2026-11');
        $oct = $this->row($sheets['2026-10'], $this->boss);
        $this->assertSame([4, 5, KpiBonus::STATUS_F1_SHORT, 0, ['L' => 18_000_000, 'R' => 0]], [$oct['f1_count'], $oct['required_f1'], $oct['status'], $oct['amount'], $oct['carry_out']]);
        $this->assertSame(0, $this->row($sheets['2026-11'], $this->boss)['amount']);

        // Bị khóa: không thưởng
        Member::where('full_name', 'F1 năm')->update(['activated_at' => Carbon::create(2026, 9, 1)]);
        $this->boss->update(['status' => Member::STATUS_LOCKED]);
        $this->assertSame(KpiBonus::STATUS_LOCKED, $this->row(KpiBonus::sheet('2026-10'), $this->boss)['status']);
    }

    public function test_accountant_approves_a_month_into_the_cash_wallet_only_after_it_ends(): void
    {
        $this->seedOrders();
        $this->travelTo(Carbon::create(2026, 10, 25, 9));
        $accountant = $this->staff('Kế toán');
        $fingerprint = KpiBonus::sheet('2026-10')['fingerprint'];
        $this->assertStringContainsString('chưa kết thúc', KpiBonus::approve('2026-10', $fingerprint, $accountant));

        $this->travelTo(Carbon::create(2027, 3, 1, 9)); // không hạn chót
        $this->actingAs($accountant, 'web')->get(route('backend.kpi-bonus.show', '2026-10'))->assertOk()
            ->assertSee('Chờ duyệt')->assertSee('approve-form', false)
            ->assertSeeTextInOrder(['Chủ', '30.000.000 đ', '12.000.000 đ', '12.000.000 đ', '3%', '360.000 đ', 'Được thưởng', 'Cách tính',
                'Nhánh A', 'Trái', 'Cháu trái', '20.000.000 đ', 'Tổng Nhánh A', '30.000.000 đ', 'Nhánh B', 'Phải', '12.000.000 đ',
                'Nhóm nhỏ = min(30.000.000 đ, 12.000.000 đ) = 12.000.000 đ', 'F1 đã kích hoạt trước khi hết tháng: 5 / cần 5',
                'Thưởng = 12.000.000 đ × 3% = 360.000 đ', 'Chuyển sang tháng sau: Nhánh A 30.000.000 đ − 12.000.000 đ = 18.000.000 đ']);

        $this->actingAs($accountant, 'web')->post(route('backend.kpi-bonus.approve', '2026-10'), ['fingerprint' => str_repeat('0', 64)])
            ->assertSessionHas('error');
        $this->assertSame(0, KpiBonusPeriod::count());

        $this->actingAs($accountant, 'web')->post(route('backend.kpi-bonus.approve', '2026-10'), ['fingerprint' => KpiBonus::sheet('2026-10')['fingerprint']])
            ->assertSessionHas('success');
        $tx = WalletTransaction::where('member_id', $this->boss->id)->sole();
        $this->assertSame([WalletTransaction::WALLET_CASH, WalletTransaction::TYPE_KPI_MONTH, 360_000, 360_000],
            [$tx->wallet, $tx->type, $tx->amount, $tx->balance_after]);
        $line = KpiBonusLine::findOrFail($tx->kpi_bonus_line_id);
        $this->assertSame([12_000_000, 'R', 18_000_000, KpiBonus::STATUS_PAID], [$line->small_amount, $line->small_side, $line->carry_out_left, $line->status]);
        $this->assertStringContainsString('Thưởng tháng 10/2026', $tx->note);

        // Duyệt lần hai bị chặn; trang hiện ảnh chụp đã duyệt; tháng 11 vẫn dùng phần chuyển sang
        $this->assertStringContainsString('đã được duyệt', KpiBonus::approve('2026-10', $line->period->fingerprint, $accountant));
        $this->actingAs($accountant, 'web')->get(route('backend.kpi-bonus.show', '2026-10'))->assertOk()
            ->assertSee('Đã duyệt lúc')->assertDontSee('approve-form', false)->assertSee('số dư sau: 360.000 đ', false);
        $this->assertSame(540_000, $this->row(KpiBonus::sheet('2026-11'), $this->boss)['amount']);
        $this->actingAs($accountant, 'web')->get(route('backend.kpi-bonus.index'))->assertOk()
            ->assertSeeInOrder(['Thưởng tháng', 'Tháng 11/2026', '540.000 đ', 'Tháng 10/2026', 'Đã duyệt', '360.000 đ', 'Thưởng cuối năm', 'Năm 2026']);
    }

    public function test_year_bonus_uses_whole_year_small_group_once_and_splits_like_commission(): void
    {
        $this->seedOrders();
        // Bậc năm thấp để thử: từ 20tr 1% (mặc định 1 tỷ / 3 tỷ / 5 tỷ)
        KpiYearTier::query()->delete();
        KpiYearTier::create(['min_amount' => 20_000_000, 'max_amount' => null, 'rate_percent' => '1.00']);
        KpiTier::query()->update(['min_f1' => 99]); // thưởng năm không cần F1

        $this->travelTo(Carbon::create(2026, 12, 31, 20));
        $sheet = KpiBonus::sheet('2026');
        $row = $this->row($sheet, $this->boss);
        // Cả năm: A 30tr, B 12 + 20 = 32tr → nhóm nhỏ 30tr (không chuyển sang) × 1% = 300.000 → 210.000 / 60.000 / 30.000
        $this->assertSame([['L' => 30_000_000, 'R' => 32_000_000], 30_000_000, 'L', 300_000, 210_000, 60_000, 30_000, KpiBonus::STATUS_PAID],
            [$row['total'], $row['small'], $row['small_side'], $row['amount'], $row['cash'], $row['reconsume'], $row['tax'], $row['status']]);
        $accountant = $this->staff('Kế toán');
        $this->assertStringContainsString('chưa kết thúc', KpiBonus::approve('2026', $sheet['fingerprint'], $accountant));

        $this->travelTo(Carbon::create(2027, 1, 2, 9));
        $this->actingAs($accountant, 'web')->get(route('backend.kpi-bonus.show', '2026'))->assertOk()
            ->assertSee('Thưởng cuối năm 2026')->assertSee('ví rút tiền 210.000 đ · ví tái tiêu dùng 60.000 đ · thuế TNCN 30.000 đ');
        $this->actingAs($accountant, 'web')->post(route('backend.kpi-bonus.approve', '2026'), ['fingerprint' => KpiBonus::sheet('2026')['fingerprint']])
            ->assertSessionHas('success');
        $this->assertSame([210_000, 60_000], [$this->boss->walletBalance(WalletTransaction::WALLET_CASH), $this->boss->walletBalance(WalletTransaction::WALLET_RECONSUME)]);
        $this->assertSame([WalletTransaction::TYPE_KPI_YEAR], WalletTransaction::where('member_id', $this->boss->id)->distinct()->pluck('type')->all());
        $this->assertSame([KpiBonusPeriod::TYPE_YEAR, 300_000, 30_000], [KpiBonusPeriod::sole()->type, KpiBonusPeriod::sole()->total_amount, KpiBonusPeriod::sole()->tax_total]);
    }

    public function test_view_only_roles_cannot_approve(): void
    {
        $this->seedOrders();
        $this->travelTo(Carbon::create(2026, 12, 5, 9));
        $director = $this->staff('Giám đốc');
        $this->actingAs($director, 'web')->get(route('backend.kpi-bonus.show', '2026-10'))->assertOk()
            ->assertSee('Chỉ xem')->assertDontSee('approve-form', false);
        $this->actingAs($director, 'web')->post(route('backend.kpi-bonus.approve', '2026-10'), ['fingerprint' => KpiBonus::sheet('2026-10')['fingerprint']])
            ->assertForbidden();
        $this->actingAs($this->staff('CSKH'), 'web')->get(route('backend.kpi-bonus.index'))->assertForbidden();
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_year_tiers_are_configured_on_the_kpi_page(): void
    {
        $root = User::factory()->create(['is_super_admin' => true]);
        $this->assertSame([[1_000_000_000, 3_000_000_000, '1.00'], [3_000_000_000, 5_000_000_000, '2.00'], [5_000_000_000, null, '3.00']],
            KpiYearTier::orderBy('min_amount')->get()->map(fn ($t) => [$t->min_amount, $t->max_amount, $t->rate_percent])->all());

        $tiers = KpiTier::orderBy('min_amount')->get()->map(fn ($t) => [
            'min_amount' => (string) $t->min_amount, 'max_amount' => (string) $t->max_amount, 'rate_percent' => (string) $t->rate_percent, 'min_f1' => (string) $t->min_f1,
        ])->all();
        $put = fn (array $year) => $this->actingAs($root)->put('/backend/affiliate/kpi', ['tiers' => $tiers, 'year_tiers_form' => '1', 'year_tiers' => $year, 'kpi_pay_day' => '10']);

        $put([['min_amount' => '2.000.000.000', 'max_amount' => '', 'rate_percent' => '4'], ['min_amount' => '500.000.000', 'max_amount' => '2.000.000.000', 'rate_percent' => '1,5']])
            ->assertSessionHasNoErrors();
        $this->assertSame([[500_000_000, 2_000_000_000, '1.50'], [2_000_000_000, null, '4.00']],
            KpiYearTier::orderBy('min_amount')->get()->map(fn ($t) => [$t->min_amount, $t->max_amount, $t->rate_percent])->all());
        $this->assertSame(4, KpiTier::count());

        $put([['min_amount' => '0', 'max_amount' => '100', 'rate_percent' => '1'], ['min_amount' => '50', 'max_amount' => '', 'rate_percent' => '2']])
            ->assertSessionHasErrors('year_tiers.1.min_amount');
        $this->assertSame(2, KpiYearTier::count());

        $this->actingAs($root)->get('/backend/affiliate/kpi')->assertOk()->assertSee('Bậc thưởng cuối năm')->assertSee('value="500.000.000"', false);
    }
}
