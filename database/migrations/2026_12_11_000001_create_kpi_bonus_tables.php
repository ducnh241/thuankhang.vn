<?php

use App\Models\AuditLog;
use App\Models\Group;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Thưởng KPI tháng + thưởng cuối năm theo doanh số nhóm nhỏ (cây nhị phân) — chủ dự án chốt 10/12/2026:
 *   - kpi_year_tiers: bậc thưởng cuối năm (doanh số nhóm nhỏ CẢ NĂM tính một lần, không cần F1 tối thiểu). Mặc định 1 tỷ 1% ·
 *     3 tỷ 2% · từ 5 tỷ 3%.
 *   - kpi_bonus_periods / kpi_bonus_lines: ẢNH CHỤP bảng thưởng một tháng / một năm lúc kế toán DUYỆT (chỉ ghi thêm). Chưa duyệt
 *     thì không lưu gì — App\Services\KpiBonus tính trực tiếp từ đơn hàng + cây nhị phân.
 *   - wallet_transactions.kpi_bonus_line_id: bút toán cộng ví của dòng thưởng (tháng: 100% ví rút tiền; năm: chia như hoa hồng).
 *   - Quyền kpi_bonus (xem) + kpi_bonus/approve (duyệt, cộng ví): tự tick duyệt cho nhóm đang xác nhận thanh toán đơn / duyệt
 *     đồng chia (Kế toán), chỉ xem cho nhóm đang xem đồng chia (Giám đốc, Quản lý phòng ban).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kpi_year_tiers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('min_amount');
            $table->unsignedBigInteger('max_amount')->nullable();
            $table->decimal('rate_percent', 5, 2);
            $table->timestamps();
        });
        $now = now();
        DB::table('kpi_year_tiers')->insert([
            ['min_amount' => 1_000_000_000, 'max_amount' => 3_000_000_000, 'rate_percent' => '1.00', 'created_at' => $now, 'updated_at' => $now],
            ['min_amount' => 3_000_000_000, 'max_amount' => 5_000_000_000, 'rate_percent' => '2.00', 'created_at' => $now, 'updated_at' => $now],
            ['min_amount' => 5_000_000_000, 'max_amount' => null, 'rate_percent' => '3.00', 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('kpi_bonus_periods', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10); // month | year
            $table->string('period', 7); // 2026-11 | 2026
            $table->json('tiers'); // bậc thưởng lúc duyệt
            $table->unsignedInteger('member_count')->default(0); // số người có doanh số nhánh
            $table->unsignedInteger('paid_count')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->unsignedBigInteger('cash_total')->default(0);
            $table->unsignedBigInteger('reconsume_total')->default(0);
            $table->unsignedBigInteger('tax_total')->default(0);
            $table->string('fingerprint', 64);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at');
            $table->timestamps();
            $table->unique(['type', 'period']);
        });

        Schema::create('kpi_bonus_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('kpi_bonus_periods')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->restrictOnDelete();
            $table->unsignedBigInteger('carry_in_left')->default(0);
            $table->unsignedBigInteger('carry_in_right')->default(0);
            $table->unsignedBigInteger('new_left')->default(0);
            $table->unsignedBigInteger('new_right')->default(0);
            $table->unsignedBigInteger('small_amount')->default(0);
            $table->string('small_side', 1)->nullable();
            $table->unsignedBigInteger('carry_out_left')->default(0);
            $table->unsignedBigInteger('carry_out_right')->default(0);
            $table->unsignedInteger('f1_count')->nullable();
            $table->unsignedInteger('required_f1')->nullable();
            $table->decimal('rate_percent', 5, 2)->nullable();
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('cash_amount')->default(0);
            $table->unsignedBigInteger('reconsume_amount')->default(0);
            $table->unsignedBigInteger('tax_amount')->default(0);
            $table->string('status', 20);
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['member_id', 'id']);
        });

        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->foreignId('kpi_bonus_line_id')->nullable()->after('profit_share_line_id')->constrained('kpi_bonus_lines')->restrictOnDelete();
        });

        // Duyệt: nhóm đang xác nhận thanh toán đơn hoặc duyệt đồng chia (Kế toán); xem: nhóm đang xem đồng chia (Giám đốc…)
        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            $approve = array_intersect(['order/confirm_payment', 'profit_share/approve'], $keys) !== [];
            $view = $approve || in_array('profit_share', $keys, true);
            $add = array_values(array_diff(array_filter([$view ? 'kpi_bonus' : null, $approve ? 'kpi_bonus/approve' : null]), $keys));
            if ($add !== []) {
                $group->forceFill(['permission_data' => array_values(array_unique([...$keys, ...$add]))])->saveQuietly();
                AuditLog::record('updated', $group, null, 'Tự thêm quyền Thưởng KPI ('.($approve ? 'xem + duyệt' : 'xem').") cho nhóm {$group->name}");
            }
        }
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', fn (Blueprint $table) => $table->dropConstrainedForeignId('kpi_bonus_line_id'));
        Schema::dropIfExists('kpi_bonus_lines');
        Schema::dropIfExists('kpi_bonus_periods');
        Schema::dropIfExists('kpi_year_tiers');
    }
};
