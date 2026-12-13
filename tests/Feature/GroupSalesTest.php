<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Member;
use App\Models\Order;
use App\Models\User;
use App\Services\KpiBonus;
use App\Support\Pv;
use Database\Seeders\AffiliateConfigSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Doanh số nhóm A / B ở trang Tài khoản (19/11/2026): tổng tiền hàng (giá bán đã gồm thuế, bỏ qua VAT), không ship các đơn đã thanh toán trong
 * tháng này của mọi người ở Nhánh A / Nhánh B bên dưới thành viên (cộng dồn tới lá), không gồm đơn của chính họ;
 * hiển thị PV (1 PV = 1.000.000 đ, tối đa 2 số lẻ, làm tròn xuống); chỉ ghi Nhóm A / Nhóm B (không nhãn "Yếu hơn", không dòng giải thích).
 */
class GroupSalesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AffiliateConfigSeeder::class);
        $this->travelTo(now()->setDate(2026, 11, 19)->setTime(10, 0));
    }

    /** Thành viên do $referrer giới thiệu, tự chọn nhánh $side (A = L, B = R). */
    private function member(string $name, ?Member $referrer = null, ?string $side = null): Member
    {
        return Member::factory()->create(['full_name' => $name, 'referrer_id' => $referrer?->id, 'sponsor_side' => $side])->fresh();
    }

    /** Đơn đã thanh toán: tiền hàng $goods (giá bán đã gồm thuế; vat_amount là dữ liệu cũ, không ảnh hưởng), ship 30.000. */
    private function paid(Member $member, int $goods, $paidAt = null, string $status = Order::STATUS_PAID): Order
    {
        return Order::factory()->status($status)->create([
            'member_id' => $member->id, 'goods_amount' => $goods, 'vat_amount' => intdiv($goods, 11),
            'shipping_fee' => 30000, 'total_amount' => $goods + 30000, 'paid_at' => $paidAt ?? now(),
        ]);
    }

    public function test_pv_format(): void
    {
        $this->assertSame(['50', '14,9', '14,15', '14,15', '0', '0,01', '1.234,5'],
            array_map(fn ($amount) => Pv::format($amount), [50_000_000, 14_900_000, 14_155_000, 14_159_999, 9_999, 10_000, 1_234_500_000]));
    }

    public function test_account_shows_group_a_and_b_sales_summed_down_to_the_leaves(): void
    {
        // Như hình vẽ: ID → A (Nhánh A) / B (Nhánh B); nhóm A = 10 + 10 + 10 + 10 + 10 = 50 PV, nhóm B = 15 + 15 = 30 PV
        $id = $this->member('Chủ tài khoản');
        $a = $this->member('A', $id, 'L');
        $b = $this->member('B', $id, 'R');
        $a1 = $this->member('A1', $a, 'L');
        $a2 = $this->member('A2', $a, 'R');
        $a1r = $this->member('A1 phải', $a1, 'R');
        $a1l = $this->member('A1 trái', $a1, 'L');
        $a2r = $this->member('A2 phải', $a2, 'R');
        $b2 = $this->member('B2', $b, 'R');
        $this->member('B1', $b, 'L');
        $this->member('B2 trái', $b2, 'L');
        $this->assertSame([$a->id, 'L', $a1->id, 'R'], [$a1->parent_id, $a1->position, $a1r->parent_id, $a1r->position]);

        foreach ([$a, $a1, $a2, $a1r, $a2r] as $member) {
            $this->paid($member, 10_000_000);
        }
        $this->paid($b, 15_000_000);
        $this->paid($b2, 15_000_000);

        // Không tính: đơn của chính mình, đơn chưa thanh toán. Đơn tháng trước (7tr ở nhánh A, nhánh B tháng trước 0) → chuyển
        // sang cả 7tr (13/12/2026: giữ chênh lệch)
        $this->paid($id, 99_000_000);
        $this->paid($a1l, 7_000_000, now()->subMonth());
        Order::factory()->create(['member_id' => $a1l->id, 'goods_amount' => 5_500_000, 'vat_amount' => 500_000]);

        $this->actingAs($id, 'member')->get('/tai-khoan')->assertOk()
            ->assertSee('Doanh số nhóm tháng 11/2026')
            ->assertSeeInOrder(['data-group="A"', 'Nhóm A', 'data-group-pv>57 PV<', 'Gồm 7 PV tháng trước chuyển sang', 'data-group="B"', 'Nhóm B', 'data-group-pv>30 PV<'], false)
            ->assertDontSee('Yếu hơn')->assertDontSee('Tổng tiền hàng (giá bán')->assertDontSee('1 PV = 1.000.000đ')
            ->assertDontSee('Chưa có thành viên');

        // Xem từ A: nhóm A = A1 + A1 phải + 7 PV A1 trái tháng trước chuyển sang = 27 PV, nhóm B = A2 + A2 phải = 20 PV
        $this->actingAs($a, 'member')->get('/tai-khoan')->assertOk()
            ->assertSeeInOrder(['data-group-pv>27 PV<', 'data-group-pv>20 PV<'], false);

        // Lá: hai nhóm trống
        $this->actingAs($a2r, 'member')->get('/tai-khoan')->assertOk()
            ->assertSeeInOrder(['Nhóm A', '0 PV', 'Chưa có thành viên', 'Nhóm B', '0 PV', 'Chưa có thành viên']);
    }

    public function test_pv_uses_goods_amount_ignoring_vat_and_rounds_down_to_two_decimals(): void
    {
        $id = $this->member('Chủ tài khoản');
        $a = $this->member('A', $id, 'L');
        $this->paid($a, 15_000_000);                                       // VD Chung Nguyễn: 15tr → 15 PV (không trừ VAT)
        $this->paid($a, 155_999, status: Order::STATUS_COMPLETED);

        $this->actingAs($id, 'member')->get('/tai-khoan')->assertOk()
            ->assertSeeInOrder(['Nhóm A', 'data-group-pv>15,15 PV<', 'Nhóm B', 'data-group-pv>0 PV<', 'Chưa có thành viên'], false);
    }

    /**
     * Phản hồi của khách 13/12/2026: doanh số nhóm lớn sang tháng mới phải giữ phần chênh lệch, không xóa hết.
     * VD chủ dự án: Nhánh A 10tr, Nhánh B 30tr → sang tháng mới nhánh A về 0, nhánh B còn 20tr. Tháng không có đơn không đổi gì.
     * Cùng số với phần chuyển sang của thưởng KPI tháng (KpiBonus::monthSheets).
     */
    public function test_bigger_group_keeps_the_difference_into_next_months(): void
    {
        $id = $this->member('Chủ tài khoản');
        $a = $this->member('A', $id, 'L');
        $b = $this->member('B', $id, 'R');
        $b1 = $this->member('B1', $b, 'L');

        // Tháng 10: A 10tr, B 30tr (của B1 — người bên dưới B cũng tính)
        $this->paid($a, 10_000_000, now()->setDate(2026, 10, 3));
        $this->paid($b1, 30_000_000, now()->setDate(2026, 10, 28));

        // Tháng 11 (hôm nay 19/11): chưa có đơn mới → A 0, B 20 (chênh lệch)
        $this->actingAs($id, 'member')->get('/tai-khoan')->assertOk()
            ->assertSeeInOrder(['Nhóm A', 'data-group-pv>0 PV<', 'Nhóm B', 'data-group-pv>20 PV<', 'Gồm 20 PV tháng trước chuyển sang'], false);
        $this->assertSame(['L' => 0, 'R' => 20_000_000], KpiBonus::carryIn($id));

        // Trong tháng 11 có thêm A 5tr → A 5, B 20 (giữ nguyên tới hết tháng, chưa trừ)
        $this->paid($a, 5_000_000);
        $this->actingAs($id, 'member')->get('/tai-khoan')->assertOk()
            ->assertSeeInOrder(['Nhóm A', 'data-group-pv>5 PV<', 'Nhóm B', 'data-group-pv>20 PV<'], false);

        // Sang tháng 12: trừ 5 → A 0, B 15; có đơn A 3tr trong tháng → A 3, B 15
        $this->travelTo(now()->setDate(2026, 12, 5));
        $this->paid($a, 3_000_000);
        $this->actingAs($id, 'member')->get('/tai-khoan')->assertOk()
            ->assertSee('Doanh số nhóm tháng 12/2026')
            ->assertSeeInOrder(['Nhóm A', 'data-group-pv>3 PV<', 'Nhóm B', 'data-group-pv>15 PV<', 'Gồm 15 PV tháng trước chuyển sang'], false);

        // Tháng 1 không có đơn, tháng 2: B còn 15 − 3 = 12, tháng 1 không làm thay đổi
        $this->travelTo(now()->setDate(2027, 2, 10));
        $this->actingAs($id, 'member')->get('/tai-khoan')->assertOk()
            ->assertSeeInOrder(['Nhóm A', 'data-group-pv>0 PV<', 'Nhóm B', 'data-group-pv>12 PV<'], false);
        $this->assertSame(['L' => 0, 'R' => 12_000_000], KpiBonus::carryIn($id));

        // Khớp với thưởng KPI tháng (admin)
        $row = collect(KpiBonus::monthSheets('2027-02')['2027-02']['rows'])->firstWhere('member_id', $id->id);
        $this->assertSame(['L' => 0, 'R' => 12_000_000], $row['carry_in']);
        $rowB = collect(KpiBonus::monthSheets('2027-02')['2027-02']['rows'])->firstWhere('member_id', $b->id);
        $this->assertSame(KpiBonus::carryIn($b), $rowB['carry_in'] ?? ['L' => 0, 'R' => 0]);

        // Quản trị: trang thành viên ghi doanh số nhóm = chuyển sang + tháng này
        $this->seed(RoleSeeder::class);
        $ops = User::factory()->create(['group_id' => Group::where('name', 'Vận hành')->value('id')]);
        $this->actingAs($ops, 'web')->get(route('backend.members.show', $id))->assertOk()
            ->assertSeeInOrder(['data-leg="R"', 'Doanh số nhóm', '12.000.000 đ', 'tháng trước chuyển sang', '12.000.000 đ', 'tháng này', '0 đ'], false);
    }
}
