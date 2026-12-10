<?php

use App\Models\AuditLog;
use App\Models\CommissionRate;
use App\Models\Level;
use App\Services\ProfitShare;
use App\Support\AffiliateSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chính sách hoa hồng mới (chủ dự án chốt 10/12/2026): BỎ hoa hồng F2, chỉ còn hoa hồng giới thiệu F1; hạ mốc cấp bậc.
 *
 *   Cấp (theo thứ tự mốc)   Mốc cũ → mới (tiền tự mua cộng dồn)   F1 cũ → mới   F2 cũ → mới
 *   Khách hàng             đơn đầu tiên (không đổi)              0%  → 0%      0% → bỏ
 *   Cộng tác viên          3.000.000   → 1.000.000                10% → 10%     7% → bỏ
 *   Đại lý                 15.000.000  → 3.000.000                20% → 15%     7% → bỏ
 *   Đại lý cấp 1           150.000.000 → 15.000.000               20% → 20%     7% → bỏ
 *   Nhà phân phối          300.000.000 → 100.000.000              20% → 25%     7% → bỏ
 *
 * Migration này (chạy tự động khi deploy) chỉ đổi CẤU HÌNH + cấp thành viên, KHÔNG động tới tiền:
 *   1. Đồng chia giữ nguyên (chủ dự án sẽ tính lại sau): lưu các nhóm đồng chia hiện tại (cấp + mốc cũ) vào settings
 *      aff_profit_share_bands TRƯỚC khi đổi mốc — App\Services\ProfitShare::bands() dùng danh sách này.
 *   2. Đổi mốc 4 cấp trên "Khách hàng" (xác định theo thứ tự mốc, không theo tên — tên cấp sửa được).
 *   3. Thêm phiên bản ma trận hoa hồng mới, hiệu lực ngay: chỉ F1 (đơn thanh toán từ giờ dùng bảng mới).
 *   4. Xét lại cấp mọi thành viên theo tiền tự mua cộng dồn với mốc mới — chỉ LÊN cấp (mốc thấp đi nên không ai bị hạ), mỗi
 *      người lên cấp có một dòng lịch sử lên cấp.
 *   5. Sổ hoa hồng có thêm revision + superseded_at để lệnh `php artisan commissions:recalculate` (chạy TAY, có xem trước)
 *      tính lại hoa hồng các đơn cũ theo bảng mới: dòng cũ được đánh dấu đã thay (vẫn giữ), dòng mới có revision tăng dần.
 */
return new class extends Migration
{
    private const OLD_THRESHOLDS = [3_000_000, 15_000_000, 150_000_000, 300_000_000];

    private const NEW_THRESHOLDS = [1_000_000, 3_000_000, 15_000_000, 100_000_000];

    /** Tỉ lệ F1 mới của 4 cấp trên theo thứ tự mốc; cấp "Khách hàng" (mốc ≤ 1 đ) = 0%. */
    private const NEW_F1_RATES = ['10.00', '15.00', '20.00', '25.00'];

    public function up(): void
    {
        // Phần cấu trúc có kiểm tra trước: nếu phần dữ liệu bên dưới dừng (mốc lạ), sửa cấu hình rồi chạy lại migrate được
        if (! Schema::hasColumn('commission_ledger', 'revision')) {
            Schema::table('commission_ledger', function (Blueprint $table) {
                $table->unsignedSmallInteger('revision')->default(1)->after('tier')->comment('Lần tính: 1 = lúc thanh toán; 2, 3… = tính lại');
                $table->timestamp('superseded_at')->nullable()->after('skip_reason')->comment('Đã bị dòng tính lại thay thế (giữ để đối chiếu)');
                $table->index(['order_id', 'superseded_at']);
            });
            Schema::table('commission_ledger', function (Blueprint $table) {
                $table->unique(['order_id', 'tier', 'revision']);
            });
            Schema::table('commission_ledger', function (Blueprint $table) {
                $table->dropUnique(['order_id', 'tier']);
            });
        }

        $this->applyPolicy();
    }

    /**
     * Đổi mốc + thêm phiên bản tỉ lệ + xét lại cấp. Mốc hiện tại phải là bộ mốc cũ (hoặc đã là bộ mốc mới — khi đó không
     * đổi mốc / không cố định đồng chia, chỉ thêm tỉ lệ nếu đang khác và xét lại cấp). Mốc khác cả hai: dừng, không ghi gì.
     */
    public function applyPolicy(): void
    {
        DB::transaction(function () {
            $upper = DB::table('levels')->where('threshold_amount', '>', 1)->orderBy('threshold_amount')->get(['id', 'name', 'threshold_amount']);
            $current = $upper->pluck('threshold_amount')->map(fn ($v) => (int) $v)->all();
            if ($upper->isEmpty()) {
                return; // cài mới, chưa có cấp: AffiliateConfigSeeder đã dùng bảng mới
            }
            if ($current !== self::OLD_THRESHOLDS && $current !== self::NEW_THRESHOLDS) {
                throw new RuntimeException('Mốc cấp bậc hiện tại ('.implode(', ', $current).') khác mốc cũ dự kiến ('
                    .implode(', ', self::OLD_THRESHOLDS).'). Kiểm tra lại cấu hình cấp bậc trước khi chạy migration này.');
            }

            if ($current === self::OLD_THRESHOLDS) {
                $this->freezeProfitShareBands();
                foreach ($upper->values() as $i => $level) {
                    DB::table('levels')->where('id', $level->id)->update(['threshold_amount' => self::NEW_THRESHOLDS[$i], 'updated_at' => now()]);
                }
            }

            $now = now()->startOfSecond();
            $rates = [];
            $changed = false;
            foreach (DB::table('levels')->where('threshold_amount', '>', 0)->orderBy('threshold_amount')->get(['id', 'threshold_amount']) as $level) {
                $index = array_search((int) $level->threshold_amount, self::NEW_THRESHOLDS, true);
                $rate = $index === false ? '0.00' : self::NEW_F1_RATES[$index];
                $changed = $changed || CommissionRate::rateFor((int) $level->id, 'F1', $now) !== $rate;
                $rates[] = ['level_id' => $level->id, 'tier' => 'F1', 'rate_percent' => $rate, 'effective_from' => $now, 'created_by' => null, 'created_at' => $now];
            }
            if ($changed) {
                DB::table('commission_rates')->insert($rates);
            }

            $raised = $this->relevelMembers();

            AuditLog::record('updated', Level::class, [
                'old' => ['thresholds' => $current], 'new' => ['thresholds' => self::NEW_THRESHOLDS, 'f1_rates' => self::NEW_F1_RATES, 'f2' => 'bỏ'],
            ], 'Chính sách hoa hồng mới: bỏ F2, mốc cấp 1tr / 3tr / 15tr / 100tr, F1 10% / 15% / 20% / 25%; '
                .count($raised).' thành viên lên cấp theo mốc mới');
        });
    }

    public function down(): void
    {
        // Không tự hoàn tác: cấu hình cấp / tỉ lệ sửa lại được ở Affiliate → Levels / Hoa hồng; sổ hoa hồng chỉ ghi thêm.
    }

    private function freezeProfitShareBands(): void
    {
        if (DB::table('settings')->where('key', ProfitShare::FROZEN_BANDS_KEY)->exists()) {
            return;
        }
        $min = (int) AffiliateSettings::get('profit_share_min_amount');
        $bands = DB::table('levels')->where('active', true)->where('threshold_amount', '>=', $min)->orderBy('threshold_amount')
            ->get(['id', 'threshold_amount'])->map(fn ($l) => ['level_id' => (int) $l->id, 'min' => (int) $l->threshold_amount])->values()->all();
        DB::table('settings')->insert(['key' => ProfitShare::FROZEN_BANDS_KEY, 'value' => json_encode($bands), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<int> id thành viên được nâng cấp */
    private function relevelMembers(): array
    {
        $levels = DB::table('levels')->where('active', true)->orderBy('threshold_amount')->get(['id', 'name', 'threshold_amount']);
        $all = DB::table('levels')->pluck('threshold_amount', 'id');
        $raised = [];
        foreach (DB::table('members')->where('cumulative_amount', '>', 0)->orderBy('id')->get(['id', 'level_id', 'cumulative_amount']) as $member) {
            $target = $levels->filter(fn ($l) => (int) $l->threshold_amount <= (int) $member->cumulative_amount)->last();
            if (! $target || (int) $target->threshold_amount <= (int) ($all[$member->level_id] ?? 0)) {
                continue;
            }
            DB::table('members')->where('id', $member->id)->update(['level_id' => $target->id, 'updated_at' => now()]);
            DB::table('level_histories')->insert([
                'member_id' => $member->id, 'from_level_id' => $member->level_id, 'to_level_id' => $target->id, 'order_id' => null,
                'cumulative_after' => (int) $member->cumulative_amount, 'note' => 'Đổi mốc cấp bậc 10/12/2026 (theo tiền đã mua)', 'created_at' => now(),
            ]);
            $raised[] = $member->id;
        }

        return $raised;
    }
};
