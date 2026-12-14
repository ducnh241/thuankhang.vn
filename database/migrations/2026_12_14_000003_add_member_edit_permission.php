<?php

use App\Models\AuditLog;
use App\Models\Group;
use Illuminate\Database\Migrations\Migration;

/**
 * Sửa thông tin thành viên ở trang quản trị (14/12/2026): quyền mới member/edit (họ tên, SĐT, email). Tự tick cho nhóm đang
 * có quyền khóa / mở tài khoản thành viên (member/lock — mặc định Vận hành, CSKH); nhóm khác quản trị tự tick ở trang Nhóm quyền.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            if (in_array('member/lock', $keys, true) && ! in_array('member/edit', $keys, true)) {
                $group->forceFill(['permission_data' => [...$keys, 'member/edit']])->saveQuietly();
                AuditLog::record('updated', $group, null, "Thêm quyền sửa thông tin thành viên cho nhóm {$group->name}");
            }
        }
    }

    public function down(): void
    {
        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            if (in_array('member/edit', $keys, true)) {
                $group->forceFill(['permission_data' => array_values(array_diff($keys, ['member/edit']))])->saveQuietly();
            }
        }
    }
};
