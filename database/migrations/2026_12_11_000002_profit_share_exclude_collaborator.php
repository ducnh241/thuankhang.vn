<?php

use App\Models\AuditLog;
use App\Models\Level;
use App\Services\ProfitShare;
use App\Support\AffiliateSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Đồng chia chỉ tính gói từ 3tr — BỎ nhóm Cộng tác viên (chủ dự án chốt 11/12/2026, đảo lại phần "mở nhóm Cộng tác viên" của
 * migration 2026_12_10_000002): "Mốc gói nhỏ nhất tính đồng chia" về 3.000.000 đ → nhóm còn Đại lý 3tr–15tr · Đại lý cấp 1
 * 15tr–100tr · Nhà phân phối từ 100tr. Chỉ đổi khi tham số đang thấp hơn 3tr (đặt cao hơn thì giữ).
 * Không động tới tiền: chưa tháng nào được duyệt thì chưa có suất / bút toán nào; đơn 1tr–dưới 3tr đơn giản là không còn vào gói.
 */
return new class extends Migration
{
    private const MIN_AMOUNT = 3_000_000;

    public function up(): void
    {
        DB::transaction(function () {
            $old = (int) AffiliateSettings::get('profit_share_min_amount');
            if ($old >= self::MIN_AMOUNT) {
                return;
            }
            AffiliateSettings::save(['profit_share_min_amount' => self::MIN_AMOUNT]);

            $bands = collect(ProfitShare::bands())->map(fn (array $band) => $band['level']->name.' '.number_format($band['min'], 0, ',', '.'))->implode(' · ');
            AuditLog::record('updated', Level::class, [
                'old' => ['profit_share_min_amount' => $old], 'new' => ['profit_share_min_amount' => self::MIN_AMOUNT],
            ], "Đồng chia chỉ tính gói từ 3.000.000 đ (bỏ nhóm Cộng tác viên): {$bands}");
        });
    }

    public function down(): void
    {
        // Không khôi phục: chủ dự án chốt bỏ nhóm Cộng tác viên
    }
};
