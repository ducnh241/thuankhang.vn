<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thành viên nội bộ (31/12/2026, App\Services\InternalMembers): quản trị chọn ở Affiliate → Thành viên nội bộ. Không cần
 * mua gói hay có F1 — được kích hoạt + lên thẳng cấp cấu hình (mặc định Đại lý), hưởng hoa hồng như thường.
 * Chỉ thêm cột; không sửa dữ liệu nào.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'internal_at')) {
            Schema::table('members', function (Blueprint $table) {
                $table->timestamp('internal_at')->nullable()->after('activated_at')->index()
                    ->comment('Thành viên nội bộ từ lúc này (null = không phải nội bộ)');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('members', 'internal_at')) {
            Schema::table('members', function (Blueprint $table) {
                $table->dropIndex(['internal_at']);
                $table->dropColumn('internal_at');
            });
        }
    }
};
