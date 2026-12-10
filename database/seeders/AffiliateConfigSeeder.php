<?php

namespace Database\Seeders;

use App\Models\CommissionRate;
use App\Models\KpiTier;
use App\Models\KpiYearTier;
use App\Models\Level;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Cấu hình affiliate mặc định theo đặc tả mục 2 (cấp bậc, hoa hồng, KPI). Chỉ nạp vào bảng còn trống: chạy lại không
 * ghi đè cấu hình admin đã sửa. Tham số chung (A5) không cần seed — dùng mặc định trong App\Support\AffiliateSettings.
 */
class AffiliateConfigSeeder extends Seeder
{
    /**
     * [tên, thứ tự, mốc (đ), là VP]. Mốc theo chính sách 10/12/2026: có đơn đầu tiên → cấp hưởng thấp nhất (0%); mua từ 1tr
     * Cộng tác viên, 3tr Đại lý, 15tr / 100tr hai cấp VP (trên live đặt tên "Đại lý cấp 1" / "Nhà phân phối"). Tên sửa được.
     */
    public const LEVELS = [
        ['Chưa kích hoạt', 0, 0, false],
        ['Nhân viên', 1, 1, false],
        ['Cộng tác viên', 2, 1_000_000, false],
        ['Đại lý', 3, 3_000_000, false],
        ['VP tỉnh cấp 1', 4, 15_000_000, true],
        ['VP tỉnh cấp 2', 5, 100_000_000, true],
    ];

    /** Tỉ lệ hoa hồng giới thiệu F1 mặc định theo tên cấp (chính sách 10/12/2026); cấp khác = 0. Không còn F2. */
    public const F1_RATES = ['Cộng tác viên' => '10.00', 'Đại lý' => '15.00', 'VP tỉnh cấp 1' => '20.00', 'VP tỉnh cấp 2' => '25.00'];

    /** [từ (đ), đến (đ) | null, %, số F1 tối thiểu] — đặc tả mục 2.6. */
    /** Bậc thưởng cuối năm (doanh số nhóm nhỏ cả năm): [từ, đến (null = không giới hạn), %]. */
    public const KPI_YEAR_TIERS = [[1_000_000_000, 3_000_000_000, '1.00'], [3_000_000_000, 5_000_000_000, '2.00'], [5_000_000_000, null, '3.00']];

    public const KPI_TIERS = [
        [10_000_000, 100_000_000, '3.00', 5],
        [100_000_000, 500_000_000, '5.00', 5],
        [500_000_000, 1_000_000_000, '7.00', 5],
        [1_000_000_000, null, '9.00', 5],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            if (! Level::exists()) {
                foreach (self::LEVELS as [$name, $order, $threshold, $vp]) {
                    Level::create(['name' => $name, 'sort_order' => $order, 'threshold_amount' => $threshold, 'is_vp' => $vp]);
                }
            }

            if (! CommissionRate::exists()) {
                $now = now()->startOfMinute();
                foreach (Level::earning() as $level) {
                    foreach (array_keys(CommissionRate::TIERS) as $tier) {
                        CommissionRate::create([
                            'level_id' => $level->id, 'tier' => $tier, 'effective_from' => $now,
                            'rate_percent' => $tier === 'F1' ? (self::F1_RATES[$level->name] ?? '0.00') : '0.00',
                        ]);
                    }
                }
            }

            if (! KpiTier::exists()) {
                foreach (self::KPI_TIERS as [$min, $max, $rate, $minF1]) {
                    KpiTier::create(['min_amount' => $min, 'max_amount' => $max, 'rate_percent' => $rate, 'min_f1' => $minF1]);
                }
            }
            if (! KpiYearTier::exists()) {
                foreach (self::KPI_YEAR_TIERS as [$min, $max, $rate]) {
                    KpiYearTier::create(['min_amount' => $min, 'max_amount' => $max, 'rate_percent' => $rate]);
                }
            }
        });
    }
}
