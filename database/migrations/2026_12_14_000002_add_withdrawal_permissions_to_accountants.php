<?php

use App\Models\AuditLog;
use App\Models\Group;
use Illuminate\Database\Migrations\Migration;

/**
 * Rút tiền (14/12/2026): nhóm đang xác nhận nạp ví (wallet_topup/confirm — mặc định Kế toán) được tick thêm withdrawal,
 * withdrawal/approve, withdrawal/paid, withdrawal/export nếu còn thiếu. Chỉ thêm quyền; down() không gỡ vì nhóm có thể đã có
 * các quyền này từ trước (RoleSeeder).
 */
return new class extends Migration
{
    private const KEYS = ['withdrawal', 'withdrawal/approve', 'withdrawal/paid', 'withdrawal/export'];

    public function up(): void
    {
        foreach (Group::all() as $group) {
            $keys = $group->permission_data ?? [];
            $missing = array_values(array_diff(self::KEYS, $keys));
            if (in_array('wallet_topup/confirm', $keys, true) && $missing) {
                $group->forceFill(['permission_data' => [...$keys, ...$missing]])->saveQuietly();
                AuditLog::record('updated', $group, null, 'Thêm quyền rút tiền ('.implode(', ', $missing).") cho nhóm {$group->name}");
            }
        }
    }

    public function down(): void {}
};
