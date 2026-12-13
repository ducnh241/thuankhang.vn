<?php

use App\Models\AuditLog;
use App\Models\Group;
use Illuminate\Database\Migrations\Migration;

/**
 * Đặt lại mật khẩu thành viên ở trang quản trị (13/12/2026): quyền mới member/reset_password. Tự tick cho nhóm đang có quyền
 * khóa / mở tài khoản thành viên (member/lock — mặc định Vận hành, CSKH); nhóm khác quản trị tự tick trong trang Nhóm quyền.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            if (in_array('member/lock', $keys, true) && ! in_array('member/reset_password', $keys, true)) {
                $group->forceFill(['permission_data' => [...$keys, 'member/reset_password']])->saveQuietly();
                AuditLog::record('updated', $group, null, "Thêm quyền đặt lại mật khẩu thành viên cho nhóm {$group->name}");
            }
        }
    }

    public function down(): void
    {
        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            if (in_array('member/reset_password', $keys, true)) {
                $group->forceFill(['permission_data' => array_values(array_diff($keys, ['member/reset_password']))])->saveQuietly();
            }
        }
    }
};
