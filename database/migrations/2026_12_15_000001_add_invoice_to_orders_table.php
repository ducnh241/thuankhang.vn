<?php

use App\Models\AuditLog;
use App\Models\Group;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hoá đơn điện tử của đơn hàng (15/12/2026): link file hoá đơn do phần mềm xuất hoá đơn sinh ra, nhập tay ở trang chi tiết đơn.
 * Có link = "đã xuất hoá đơn" (lọc ở danh sách đơn). Chỉ thêm cột (nullable) — không đụng dữ liệu đơn cũ.
 * Quyền mới order/invoice: tự tick cho nhóm đang có quyền xác nhận thanh toán (order/confirm_payment — mặc định Kế toán).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('invoice_url', 1000)->nullable()->after('payment_note');
            $table->timestamp('invoiced_at')->nullable()->after('invoice_url')->index();
            $table->foreignId('invoiced_by')->nullable()->after('invoiced_at')->constrained('users')->nullOnDelete();
        });

        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            if (in_array('order/confirm_payment', $keys, true) && ! in_array('order/invoice', $keys, true)) {
                $group->forceFill(['permission_data' => [...$keys, 'order/invoice']])->saveQuietly();
                AuditLog::record('updated', $group, null, "Thêm quyền nhập link hoá đơn đơn hàng cho nhóm {$group->name}");
            }
        }
    }

    public function down(): void
    {
        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            if (in_array('order/invoice', $keys, true)) {
                $group->forceFill(['permission_data' => array_values(array_diff($keys, ['order/invoice']))])->saveQuietly();
            }
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoiced_by');
            $table->dropColumn(['invoice_url', 'invoiced_at']);
        });
    }
};
