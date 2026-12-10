<?php

use App\Models\AuditLog;
use App\Models\Level;
use App\Models\ProfitSharePeriod;
use App\Services\ProfitShare;
use App\Support\AffiliateSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Đồng chia theo mốc cấp mới (chủ dự án chốt 10/12/2026, sau khi xem bảng tính lại tháng 11 / 12):
 *   - Bỏ danh sách nhóm đồng chia cũ đã cố định (setting aff_profit_share_bands — migration 2026_12_10_000001 lưu lại trước
 *     khi hạ mốc cấp) → ProfitShare::bands() lại theo mốc cấp hiện tại: Cộng tác viên 1tr · Đại lý 3tr · Đại lý cấp 1 15tr ·
 *     Nhà phân phối 100tr (mỗi nhóm: một đơn từ mốc đó tới dưới mốc kế; nhận đủ mốc thì ra).
 *   - MỞ nhóm Cộng tác viên: "Mốc gói nhỏ nhất tính đồng chia" 3tr (mốc Cộng tác viên cũ) → mốc thấp nhất của các cấp trên
 *     "Khách hàng" (1tr). Chỉ đổi khi tham số đang là 3tr — quản trị đã tự đặt số khác thì giữ.
 *   - Chỉ chạy khi CHƯA có tháng đồng chia nào được duyệt (suất đã lưu gắn với nhóm cũ); có rồi thì không làm gì.
 * Không động tới tiền: đồng chia chỉ cộng ví khi kế toán duyệt từng tháng.
 */
return new class extends Migration
{
    private const OLD_MIN_AMOUNT = 3_000_000;

    public function up(): void
    {
        $this->apply();
    }

    /** @return bool đã đổi cấu hình hay chưa */
    public function apply(): bool
    {
        return DB::transaction(function () {
            $frozen = DB::table('settings')->where('key', ProfitShare::FROZEN_BANDS_KEY)->lockForUpdate()->value('value');
            if ($frozen === null || ProfitSharePeriod::query()->exists()) {
                return false;
            }

            DB::table('settings')->where('key', ProfitShare::FROZEN_BANDS_KEY)->delete();

            $oldMin = (int) AffiliateSettings::get('profit_share_min_amount');
            $newMin = $oldMin;
            $lowest = (int) DB::table('levels')->where('active', true)->where('threshold_amount', '>', 1)->min('threshold_amount');
            if ($oldMin === self::OLD_MIN_AMOUNT && $lowest > 0 && $lowest < $oldMin) {
                $newMin = $lowest;
                AffiliateSettings::save(['profit_share_min_amount' => $newMin]);
            }

            $bands = collect(ProfitShare::bands())->map(fn (array $band) => $band['level']->name.' '.number_format($band['min'], 0, ',', '.'))->implode(' · ');
            AuditLog::record('updated', Level::class, [
                'old' => ['profit_share_bands' => json_decode($frozen, true), 'profit_share_min_amount' => $oldMin],
                'new' => ['profit_share_bands' => 'theo mốc cấp hiện tại', 'profit_share_min_amount' => $newMin],
            ], "Đồng chia theo mốc cấp mới (mở nhóm Cộng tác viên): {$bands}");

            return true;
        });
    }

    public function down(): void
    {
        // Không khôi phục: nhóm cũ chỉ là cấu hình tạm trước khi chủ dự án chốt đồng chia theo mốc mới
    }
};
