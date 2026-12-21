<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\CommissionRate;
use App\Models\Group;
use App\Models\Level;
use App\Models\Member;
use App\Models\Order;
use App\Models\ProfitSharePeriod;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\CommissionEngine;
use App\Services\ProfitShare;
use App\Support\AffiliateSettings;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Chính sách 10/12/2026: bỏ F2, chỉ còn hoa hồng giới thiệu F1; mốc cấp 1tr / 3tr / 15tr / 100tr; F1 10 / 15 / 20 / 25%.
 *   - Migration 2026_12_10_000001 (tự chạy khi deploy): đổi mốc, thêm phiên bản tỉ lệ, xét lại cấp (chỉ lên), cố định đồng chia.
 *   - Lệnh commissions:recalculate (chạy tay): tính lại mọi đơn cũ theo bảng mới, giữ dòng cũ (superseded), điều chỉnh ví.
 *
 * Dữ liệu "live" giả lập theo chính sách cũ (mốc 3tr / 15tr / 150tr / 300tr; F1 CTV 10% · Đại lý 20%; F2 7%), chia ví 70/20/10:
 *   30 ngày trước  A (không có người giới thiệu) mua 16.000.000  → A lên Đại lý
 *   25 ngày trước  B (A giới thiệu) mua 4.000.000               → F1 A (Đại lý 20%) 760.000; B lên Cộng tác viên
 *   20 ngày trước  C (B giới thiệu) mua 2.000.000               → F1 B (CTV 10%) 190.000; F2 A (Đại lý 7%) 133.000
 *   15 ngày trước  D (C giới thiệu) mua 1.000.000               → F1 C (Nhân viên 0%) không nhận; F2 B (CTV 7%) 66.500
 */
class CommissionPolicyF1Test extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_10_000001_commission_policy_f1_only.php';

    private int $reference = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->seed(RoleSeeder::class);
        // Cấu hình như live trước 10/12/2026: mốc cũ + một phiên bản tỉ lệ cũ (bỏ phiên bản mặc định mới của seeder)
        $this->setUpperLevelThresholds(self::PRE_2026_12_THRESHOLDS);
        DB::table('commission_rates')->delete();
        foreach (['Nhân viên' => 0, 'Cộng tác viên' => 10, 'Đại lý' => 20, 'VP tỉnh cấp 1' => 20, 'VP tỉnh cấp 2' => 20] as $name => $f1) {
            CommissionRate::create(['level_id' => $this->level($name), 'tier' => 'F1', 'rate_percent' => $f1, 'effective_from' => now()->subDays(90)]);
        }
    }

    private function level(string $name): int
    {
        return Level::where('name', $name)->value('id');
    }

    private function pay(Member $buyer, int $goods): Order
    {
        $order = Order::factory()->create(['member_id' => $buyer->id, 'goods_amount' => $goods, 'vat_amount' => 0, 'shipping_fee' => 0, 'total_amount' => $goods]);
        $accountant = User::factory()->create(['group_id' => Group::where('name', 'Kế toán')->value('id')]);
        $this->actingAs($accountant, 'web')->post(route('backend.orders.confirm-payment', $order), ['payment_reference' => 'FT'.(++$this->reference), 'paid_amount' => (string) $goods])
            ->assertSessionHas('success');

        return $order->fresh();
    }

    /** Dòng F2 + bút toán ví như engine cũ đã ghi. */
    private function oldF2(Order $order, Member $beneficiary, string $level, int $amount): void
    {
        $f1 = Commission::where('order_id', $order->id)->sole();
        $split = CommissionEngine::split($amount);
        $line = Commission::create([
            ...$f1->only(['order_id', 'buyer_id', 'goods_amount', 'fee_percent', 'base_amount']),
            'beneficiary_id' => $beneficiary->id, 'tier' => 'F2', 'level_id' => $this->level($level), 'level_name' => $level, 'rate_percent' => '7.00',
            'amount' => $amount, 'reconsume_percent' => $split['reconsume_percent'], 'tax_percent' => $split['tax_percent'],
            'cash_amount' => $split['cash'], 'reconsume_amount' => $split['reconsume'], 'tax_amount' => $split['tax'],
            'status' => Commission::STATUS_CREDITED, 'created_at' => $order->paid_at,
        ]);
        foreach ([WalletTransaction::WALLET_CASH => $split['cash'], WalletTransaction::WALLET_RECONSUME => $split['reconsume']] as $wallet => $value) {
            WalletTransaction::create(['member_id' => $beneficiary->id, 'wallet' => $wallet, 'type' => WalletTransaction::TYPE_COMMISSION, 'amount' => $value,
                'balance_after' => $beneficiary->walletBalance($wallet) + $value, 'commission_id' => $line->id, 'order_id' => $order->id,
                'note' => "Hoa hồng F2 đơn {$order->code}", 'created_at' => $order->paid_at]);
        }
    }

    /** @return array{0: Member, 1: Member, 2: Member, 3: Member, 4: array<string, Order>} */
    private function liveData(): array
    {
        $now = now();
        $a = Member::factory()->create(['full_name' => 'Trần Văn An']);
        $b = Member::factory()->create(['full_name' => 'Lê Thị Bình', 'referrer_id' => $a->id]);
        $c = Member::factory()->create(['full_name' => 'Phạm Văn Cường', 'referrer_id' => $b->id]);
        $d = Member::factory()->create(['full_name' => 'Đỗ Thị Dung', 'referrer_id' => $c->id]);
        $orders = [];
        $this->travelTo($now->copy()->subDays(30));
        $orders['a'] = $this->pay($a, 16_000_000);
        $this->travelTo($now->copy()->subDays(25));
        $orders['b'] = $this->pay($b, 4_000_000);
        $this->travelTo($now->copy()->subDays(20));
        $orders['c'] = $this->pay($c, 2_000_000);
        $this->oldF2($orders['c'], $a, 'Đại lý', 133_000);
        $this->travelTo($now->copy()->subDays(15));
        $orders['d'] = $this->pay($d, 1_000_000);
        $this->oldF2($orders['d'], $b, 'Cộng tác viên', 66_500);
        $this->travelTo($now);

        return [$a->fresh(), $b->fresh(), $c->fresh(), $d->fresh(), $orders];
    }

    private function applyPolicy(): void
    {
        (require database_path(self::MIGRATION))->applyPolicy();
    }

    /** [cấp, tỉ lệ, tiền, trạng thái, revision] của dòng F1 hiện hành. */
    private function current(Order $order): ?array
    {
        $line = Commission::where('order_id', $order->id)->where('tier', 'F1')->first();

        return $line ? [$line->beneficiary_id, $line->level_name, $line->rate_percent, $line->amount, $line->status, $line->revision] : null;
    }

    private function wallets(Member $member): array
    {
        return [$member->walletBalance(), $member->walletBalance(WalletTransaction::WALLET_RECONSUME)];
    }

    public function test_old_data_as_on_live_before_the_policy_change(): void
    {
        [$a, $b, $c, $d, $orders] = $this->liveData();

        $this->assertSame(['Đại lý', 'Cộng tác viên', 'Nhân viên', 'Nhân viên'], [$a->level->name, $b->level->name, $c->level->name, $d->level->name]);
        $this->assertSame([$a->id, 'Đại lý', '20.00', 760_000, 'credited', 1], $this->current($orders['b']));
        $this->assertSame([$b->id, 'Cộng tác viên', '10.00', 190_000, 'credited', 1], $this->current($orders['c']));
        $this->assertSame([$c->id, 'Nhân viên', '0.00', 0, 'skipped', 1], $this->current($orders['d']));
        $this->assertSame(5, Commission::count());
        // 70 / 20 / 10: A = 760.000 + 133.000; B = 190.000 + 66.500
        $this->assertSame([532_000 + 93_100, 152_000 + 26_600], $this->wallets($a));
        $this->assertSame([133_000 + 46_550, 38_000 + 13_300], $this->wallets($b));
    }

    public function test_migration_lowers_thresholds_adds_f1_rates_raises_members_and_freezes_profit_share(): void
    {
        [$a, $b, $c, $d] = $this->liveData();
        $locked = Member::factory()->create(['level_id' => $this->level('VP tỉnh cấp 2'), 'activated_at' => now()->subDays(40), 'cumulative_amount' => 500_000]);
        $bandsBefore = collect(ProfitShare::bands())->map(fn ($band) => [$band['level']->name, $band['min'], $band['max'], $band['cap']])->all();
        $this->assertSame([['Cộng tác viên', 3_000_000, 15_000_000, 3_000_000], ['Đại lý', 15_000_000, 150_000_000, 15_000_000],
            ['VP tỉnh cấp 1', 150_000_000, 300_000_000, 150_000_000], ['VP tỉnh cấp 2', 300_000_000, null, 300_000_000]], $bandsBefore);
        $walletsBefore = [WalletTransaction::count(), Commission::count()];

        $this->applyPolicy();

        // Mốc mới (theo thứ tự mốc; tên cấp giữ nguyên)
        $this->assertSame([0, 1, 1_000_000, 3_000_000, 15_000_000, 100_000_000], Level::orderBy('threshold_amount')->pluck('threshold_amount')->map(fn ($v) => (int) $v)->all());
        // Phiên bản tỉ lệ mới có hiệu lực ngay, chỉ F1
        $this->assertSame(['0.00', '10.00', '15.00', '20.00', '25.00'],
            collect(['Nhân viên', 'Cộng tác viên', 'Đại lý', 'VP tỉnh cấp 1', 'VP tỉnh cấp 2'])->map(fn ($name) => CommissionRate::rateFor($this->level($name), 'F1', now()))->all());
        $this->assertSame(0, CommissionRate::where('tier', 'F2')->count());

        // Chỉ lên cấp theo tiền đã mua: A 16tr → VP tỉnh cấp 1; B 4tr → Đại lý; C 2tr, D 1tr → Cộng tác viên; người cấp cao hơn tiền mua giữ nguyên
        $this->assertSame(['VP tỉnh cấp 1', 'Đại lý', 'Cộng tác viên', 'Cộng tác viên', 'VP tỉnh cấp 2'],
            [$a->fresh()->level->name, $b->fresh()->level->name, $c->fresh()->level->name, $d->fresh()->level->name, $locked->fresh()->level->name]);
        $this->assertSame(4, DB::table('level_histories')->where('note', 'Đổi mốc cấp bậc 10/12/2026 (theo tiền đã mua)')->count());
        $history = DB::table('level_histories')->where('member_id', $a->id)->whereNull('order_id')->sole();
        $this->assertSame([$this->level('Đại lý'), $this->level('VP tỉnh cấp 1'), 16_000_000],
            [(int) $history->from_level_id, (int) $history->to_level_id, (int) $history->cumulative_after]);

        // Đồng chia giữ nguyên nhóm + mốc cũ
        $this->assertSame($bandsBefore, collect(ProfitShare::bands())->map(fn ($band) => [$band['level']->name, $band['min'], $band['max'], $band['cap']])->all());

        // Không đụng tới tiền
        $this->assertSame($walletsBefore, [WalletTransaction::count(), Commission::count()]);
        $this->assertTrue(AuditLog::where('auditable_type', Level::class)->where('description', 'like', 'Chính sách hoa hồng mới: bỏ F2%4 thành viên lên cấp%')->exists());

        // Chạy lại: không thêm phiên bản tỉ lệ, không thêm lịch sử lên cấp, đồng chia vẫn vậy
        $rates = CommissionRate::count();
        $this->applyPolicy();
        $this->assertSame([$rates, 4], [CommissionRate::count(), DB::table('level_histories')->whereNull('order_id')->count()]);
        $this->assertSame($bandsBefore, collect(ProfitShare::bands())->map(fn ($band) => [$band['level']->name, $band['min'], $band['max'], $band['cap']])->all());
    }

    private const BANDS_MIGRATION = 'migrations/2026_12_10_000002_profit_share_new_bands.php';

    private function bandRows(): array
    {
        return collect(ProfitShare::bands())->map(fn ($band) => [$band['level']->name, $band['min'], $band['max'], $band['cap']])->all();
    }

    public function test_profit_share_follows_new_thresholds_then_drops_the_collaborator_group(): void
    {
        $this->liveData();
        $this->applyPolicy();
        $this->assertSame(3_000_000, AffiliateSettings::get('profit_share_min_amount'));

        $this->assertTrue((require database_path(self::BANDS_MIGRATION))->apply());

        // Nhóm theo mốc cấp mới, có nhóm Cộng tác viên 1tr (mốc gói nhỏ nhất 3tr → 1tr); "Nhân viên" (1 đ) không chia
        $this->assertNull(DB::table('settings')->where('key', ProfitShare::FROZEN_BANDS_KEY)->value('value'));
        $this->assertSame(1_000_000, AffiliateSettings::get('profit_share_min_amount'));
        $this->assertSame([['Cộng tác viên', 1_000_000, 3_000_000, 1_000_000], ['Đại lý', 3_000_000, 15_000_000, 3_000_000],
            ['VP tỉnh cấp 1', 15_000_000, 100_000_000, 15_000_000], ['VP tỉnh cấp 2', 100_000_000, null, 100_000_000]], $this->bandRows());
        $this->assertTrue(AuditLog::where('auditable_type', Level::class)->where('description', 'like', 'Đồng chia theo mốc cấp mới (mở nhóm Cộng tác viên): Cộng tác viên 1.000.000%')->exists());

        // Chạy lại: không làm gì
        $this->assertFalse((require database_path(self::BANDS_MIGRATION))->apply());
        $this->assertSame(1_000_000, AffiliateSettings::get('profit_share_min_amount'));
        // 11/12/2026 chủ dự án đổi lại: chỉ tính gói từ 3tr, bỏ nhóm Cộng tác viên
        $exclude = require database_path('migrations/2026_12_11_000002_profit_share_exclude_collaborator.php');
        $exclude->up();
        $this->assertSame(3_000_000, AffiliateSettings::get('profit_share_min_amount'));
        $this->assertSame([['Đại lý', 3_000_000, 15_000_000, 3_000_000], ['VP tỉnh cấp 1', 15_000_000, 100_000_000, 15_000_000],
            ['VP tỉnh cấp 2', 100_000_000, null, 100_000_000]], $this->bandRows());
        $this->assertTrue(AuditLog::where('description', 'like', 'Đồng chia chỉ tính gói từ 3.000.000 đ (bỏ nhóm Cộng tác viên): Đại lý 3.000.000%')->exists());

        // Đơn 1tr–dưới 3tr không còn vào gói; quản trị đặt mốc cao hơn 3tr thì migration giữ nguyên
        $buyer = Member::factory()->create(['activated_at' => now()]);
        Order::factory()->status(Order::STATUS_PAID)->create(['member_id' => $buyer->id, 'goods_amount' => 1_150_000, 'total_amount' => 1_150_000, 'paid_at' => now()]);
        $this->assertSame(0, ProfitShare::calculate(now()->format('Y-m'))['pool_total']);
        AffiliateSettings::save(['profit_share_min_amount' => 15_000_000]);
        $exclude->up();
        $this->assertSame(15_000_000, AffiliateSettings::get('profit_share_min_amount'));
    }

    public function test_profit_share_bands_stay_frozen_when_a_month_was_already_approved_or_min_amount_was_customised(): void
    {
        $this->applyPolicy();
        $frozen = $this->bandRows();
        ProfitSharePeriod::create(['period' => '2026-11', 'fee_percent' => '5.00', 'share_percent' => '5.00', 'slots' => 100, 'order_total' => 0,
            'pool_total' => 0, 'distributed_total' => 0, 'paid_count' => 0, 'fingerprint' => str_repeat('0', 64), 'approved_at' => now()]);

        $this->assertFalse((require database_path(self::BANDS_MIGRATION))->apply());
        $this->assertSame($frozen, $this->bandRows());

        // Quản trị đã tự đặt mốc gói nhỏ nhất khác 3tr: bỏ nhóm cũ nhưng giữ mốc đã đặt
        ProfitSharePeriod::query()->delete();
        AffiliateSettings::save(['profit_share_min_amount' => 3_000_001]);
        $this->assertTrue((require database_path(self::BANDS_MIGRATION))->apply());
        $this->assertSame(3_000_001, AffiliateSettings::get('profit_share_min_amount'));
        $this->assertSame([['VP tỉnh cấp 1', 15_000_000, 100_000_000, 15_000_000], ['VP tỉnh cấp 2', 100_000_000, null, 100_000_000]], $this->bandRows());
    }

    public function test_migration_stops_without_changes_when_thresholds_are_unexpected(): void
    {
        Level::where('name', 'Cộng tác viên')->first()->forceFill(['threshold_amount' => 2_000_000])->saveQuietly();
        $before = [Level::orderBy('id')->pluck('threshold_amount')->all(), CommissionRate::count(), DB::table('settings')->where('key', ProfitShare::FROZEN_BANDS_KEY)->count()];

        $this->assertThrows(fn () => $this->applyPolicy(), RuntimeException::class, 'Mốc cấp bậc hiện tại (2000000, 15000000, 150000000, 300000000) khác mốc cũ dự kiến');
        $this->assertSame($before, [Level::orderBy('id')->pluck('threshold_amount')->all(), CommissionRate::count(), DB::table('settings')->where('key', ProfitShare::FROZEN_BANDS_KEY)->count()]);
    }

    public function test_recalculate_previews_then_applies_f1_only_and_adjusts_wallets(): void
    {
        [$a, $b, $c, $d, $orders] = $this->liveData();
        // A đã chuyển bớt tiền đi: sau khi trừ phần F2 thì ví rút tiền của A âm
        WalletTransaction::create(['member_id' => $a->id, 'wallet' => 'cash', 'type' => WalletTransaction::TYPE_TRANSFER_OUT, 'amount' => -600_000,
            'balance_after' => 25_100, 'counterpart_id' => $d->id, 'note' => 'Chuyển ví']);
        $this->applyPolicy();
        $snapshot = fn () => [Commission::withSuperseded()->count(), Commission::withSuperseded()->whereNotNull('superseded_at')->count(), WalletTransaction::count(), $this->wallets($a), $this->wallets($b), $this->wallets($c)];
        $before = $snapshot();

        // Xem trước: liệt kê đơn đổi + ví trước → sau, không ghi gì
        $this->artisan('commissions:recalculate')
            ->expectsOutputToContain($orders['c']->code)
            ->expectsOutputToContain('cũ  F2  #'.$a->id.' Trần Văn An (Đại lý 7%) +133.000 đ')
            ->expectsOutputToContain('mới F1  #'.$b->id.' Lê Thị Bình (Đại lý 15%) +285.000 đ')
            ->expectsOutputToContain('Ví rút tiền: 25.100 → -68.000 (-93.100 đ)  ⚠ ÂM')
            ->expectsOutputToContain('XEM TRƯỚC — chưa ghi gì. 2 đơn thay đổi, tổng chênh lệch ví -8.550 đ, 1 ví bị âm.')
            ->assertSuccessful();
        $this->assertSame($before, $snapshot());

        $this->artisan('commissions:recalculate --apply')
            ->expectsOutputToContain('mới F1  #'.$c->id.' Phạm Văn Cường (Cộng tác viên 10%) +95.000 đ')
            ->expectsOutputToContain('Đã tính lại hoa hồng: 2 đơn thay đổi, tổng chênh lệch ví -8.550 đ, 1 ví bị âm.')
            ->assertSuccessful();

        // Dòng hiện hành: chỉ F1, cấp lúc thanh toán theo mốc mới, tỉ lệ bảng mới; giữ tỉ lệ chia ví 70 / 20 / 10
        $this->assertNull($this->current($orders['a']));
        // Đơn B: theo mốc mới A là VP tỉnh cấp 1 nhưng vẫn 20%, cùng số tiền → giữ nguyên dòng cũ (không tính lại chỉ vì đổi tên cấp)
        $this->assertSame([$a->id, 'Đại lý', '20.00', 760_000, 'credited', 1], $this->current($orders['b']));
        $this->assertSame([$b->id, 'Đại lý', '15.00', 285_000, 'credited', 2], $this->current($orders['c']));          // B đã mua 4tr
        $this->assertSame([$c->id, 'Cộng tác viên', '10.00', 95_000, 'credited', 2], $this->current($orders['d']));    // C đã mua 2tr
        $this->assertSame(0, Commission::where('tier', 'F2')->count());
        $this->assertSame([3, 7, 4], [Commission::count(), Commission::withSuperseded()->count(), Commission::withSuperseded()->whereNotNull('superseded_at')->count()]);
        $line = Commission::where('order_id', $orders['c']->id)->sole();
        $this->assertSame([199_500, 57_000, 28_500, '20.00', '10.00'], [$line->cash_amount, $line->reconsume_amount, $line->tax_amount, $line->reconsume_percent, $line->tax_percent]);
        $this->assertTrue($line->created_at->equalTo($orders['c']->paid_at));

        // Ví: A mất phần F2; B +95.000 F1 − F2 cũ; C nhận F1 mới
        $this->assertSame([25_100 - 93_100, 178_600 - 26_600], $this->wallets($a));
        $this->assertSame([199_500, 57_000], $this->wallets($b));
        $this->assertSame([66_500, 19_000], $this->wallets($c));
        $adjust = WalletTransaction::where('type', WalletTransaction::TYPE_COMMISSION_ADJUST)->orderBy('id')->get();
        $this->assertSame(8, $adjust->count());   // mỗi đơn × mỗi ví có chênh: A (đơn C) 2, B (đơn C, D) 4, C (đơn D) 2
        $this->assertSame(0, $adjust->where('order_id', $orders['b']->id)->count());
        $this->assertSame([-93_100, -68_000, "Tính lại hoa hồng đơn {$orders['c']->code} theo chính sách mới (chỉ F1)"],
            [$adjust->firstWhere('member_id', $a->id)->amount, $adjust->firstWhere('member_id', $a->id)->balance_after, $adjust->firstWhere('member_id', $a->id)->note]);
        $this->assertSame(2, AuditLog::where('auditable_type', Order::class)->where('description', 'like', 'Tính lại hoa hồng đơn %')->count());

        // Chạy lại: không còn gì để làm
        $after = $snapshot();
        $this->artisan('commissions:recalculate --apply')->expectsOutputToContain('Đã tính lại hoa hồng: 0 đơn thay đổi, tổng chênh lệch ví 0 đ.')->assertSuccessful();
        $this->assertSame($after, $snapshot());

        // Admin đối chiếu: đơn ghi rõ đã tính lại; sổ hoa hồng của A có bộ lọc "Đã tính lại"
        $admin = User::factory()->create(['group_id' => Group::where('name', 'Kế toán')->value('id')]);
        $this->actingAs($admin, 'web')->get(route('backend.orders.show', $orders['c']))->assertOk()
            ->assertSeeInOrder(['Lê Thị Bình', 'Đại lý · 15% × 1.900.000 đ', '+285.000 đ', 'Đã tính lại theo chính sách mới ngày', 'F1 Lê Thị Bình +190.000 đ, F2 Trần Văn An +133.000 đ'], false);
        $this->get(route('backend.members.commissions', $a))->assertOk()->assertSee('Đã tính lại (1)')->assertSee($orders['b']->code)->assertDontSee($orders['c']->code);
        $this->get(route('backend.members.commissions', [$a, 'view' => 'superseded']))->assertOk()
            ->assertSee($orders['c']->code)->assertSee('data-superseded', false)
            // Dòng F2 cũ của A không có dòng thay thế: ghi rõ đã thu hồi, số tiền gạch ngang
            ->assertSee('Đã thu hồi')->assertSee('−93.100 đ thu hồi')->assertSee('−26.600 đ thu hồi')->assertSee('line-through', false)->assertDontSee('data-replaced', false);
        // Dòng F1 cũ của B ở đơn C được thay bằng dòng mới (cấp mới, tỉ lệ cao hơn): ghi số tiền dòng mới
        $html = $this->get(route('backend.members.commissions', [$b, 'view' => 'superseded']))->assertOk()->getContent();
        preg_match('/<tr class="ant-table-row" data-commission="\d+">(?:(?!<\/tr>).)*'.$orders['c']->code.'(?:(?!<\/tr>).)*<\/tr>/s', $html, $row);
        $this->assertStringContainsString('Thay bằng dòng mới:', $row[0]);
        $this->assertStringContainsString('285.000 đ', $row[0]);
        $this->assertStringNotContainsString('data-revoked', $row[0]);
    }

    public function test_recalculate_stops_while_paid_orders_are_not_counted_yet(): void
    {
        Order::factory()->create(['status' => Order::STATUS_PAID, 'paid_at' => now()->subDay(), 'goods_amount' => 1_000_000, 'total_amount' => 1_000_000]);

        $this->artisan('commissions:recalculate')->expectsOutputToContain('Còn 1 đơn đã thanh toán chưa được cộng doanh số hoặc chưa tính hoa hồng.')->assertFailed();
    }
}
