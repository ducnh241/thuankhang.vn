<?php

/*
|--------------------------------------------------------------------------
| Cây quyền backend
|--------------------------------------------------------------------------
|
| Mỗi module: 'label', (tuỳ chọn) 'items' là các quyền con, 'section' là nhóm dòng trong bảng quyền ở trang
| Nhóm quyền. backend_access (đăng nhập trang quản trị) hiện riêng thành công tắc trên bảng.
| Key quyền được sinh thành Gate: 'post', 'post/add', 'post/edit', ...
| Root admin (is_super_admin) luôn pass mọi Gate (xem AppServiceProvider).
|
*/

return [
    'backend_access' => [
        'label' => 'Truy cập backend',
    ],
    'news_category' => [
        'label' => 'Danh mục tin tức',
        'section' => 'Danh mục',
        'items' => [
            'add' => 'Thêm',
            'edit' => 'Sửa',
            'delete' => 'Xóa',
        ],
    ],
    'page' => [
        'label' => 'Trang',
        'section' => 'Website',
        'items' => [
            'add' => 'Thêm',
            'edit' => 'Sửa',
            'delete' => 'Xóa',
        ],
    ],
    'menu' => [
        'label' => 'Menu website',
        'section' => 'Website',
        'items' => [
            'add' => 'Thêm',
            'edit' => 'Sửa',
            'delete' => 'Xóa',
        ],
    ],
    'file' => [
        'label' => 'Quản lý file',
        'section' => 'Website',
        'items' => [
            'upload' => 'Tải lên',
            'delete' => 'Xóa',
        ],
    ],

    /*
     | Affiliate Phase 1 (đặc tả mục 6.1, màn hình A2–A14). Khai báo sẵn từ Step 0 để chốt ma trận vai trò
     | (database/seeders/RoleSeeder.php); route / menu của từng màn hình gắn Gate tương ứng ở step triển khai màn hình đó.
     */
    'affiliate_level' => [
        'label' => 'Cấu hình cấp bậc',
        'section' => 'Affiliate – Cấu hình',
        'items' => [
            'edit' => 'Sửa (thêm cấp, đổi mốc, sắp xếp, bật / tắt)',
        ],
    ],
    'affiliate_commission' => [
        'label' => 'Ma trận hoa hồng',
        'section' => 'Affiliate – Cấu hình',
        'items' => [
            'edit' => 'Lưu phiên bản tỉ lệ mới',
        ],
    ],
    'affiliate_kpi' => [
        'label' => 'Cấu hình KPI (tháng + năm)',
        'section' => 'Affiliate – Cấu hình',
        'items' => [
            'edit' => 'Sửa',
        ],
    ],
    'affiliate_setting' => [
        'label' => 'Tham số chung & thành viên nội bộ',
        'section' => 'Affiliate – Cấu hình',
        'items' => [
            'edit' => 'Sửa',
        ],
    ],
    'product' => [
        'label' => 'Sản phẩm & danh mục',
        'section' => 'Bán hàng',
        'items' => [
            'add' => 'Thêm',
            'edit' => 'Sửa',
            'delete' => 'Xóa',
        ],
    ],
    'pickup_point' => [
        'label' => 'VP tỉnh / điểm nhận hàng',
        'section' => 'Bán hàng',
        'items' => [
            'add' => 'Thêm',
            'edit' => 'Sửa',
            'delete' => 'Xóa',
        ],
    ],
    'order' => [
        'label' => 'Đơn hàng',
        'section' => 'Bán hàng',
        'items' => [
            'confirm_payment' => 'Xác nhận đã thanh toán / chưa nhận được tiền',
            'status' => 'Cập nhật Đang giao / Hoàn tất',
            'cancel' => 'Huỷ đơn chưa thanh toán',
            'exchange' => 'Đổi sản phẩm trong đơn (tổng tiền không đổi)',
            'invoice' => 'Nhập / sửa link hoá đơn điện tử',
        ],
    ],
    'review' => [
        'label' => 'Đánh giá sản phẩm',
        'section' => 'Bán hàng',
        'items' => [
            'moderate' => 'Ẩn / hiện đánh giá',
        ],
    ],
    'member' => [
        'label' => 'Thành viên',
        'section' => 'Thành viên',
        'items' => [
            'edit' => 'Sửa thông tin (họ tên, SĐT, email)',
            'lock' => 'Khoá / mở tài khoản',
            'activate' => 'Kích hoạt tài khoản thủ công',
            'referrer' => 'Sửa người giới thiệu',
            'reset_password' => 'Đặt lại mật khẩu',
        ],
    ],
    'kyc' => [
        'label' => 'KYC',
        'section' => 'Thành viên',
        'items' => [
            'view_document' => 'Xem ảnh CCCD',
            'review' => 'Duyệt / từ chối',
        ],
    ],
    'bank_transaction' => [
        'label' => 'Giao dịch ngân hàng',
        'section' => 'Tài chính',
        'items' => [
            'match' => 'Gán tay vào đơn',
        ],
    ],
    'commission' => [
        'label' => 'Sổ hoa hồng',
        'section' => 'Tài chính',
        'items' => [
            'export' => 'Xuất Excel',
        ],
    ],
    'wallet_topup' => [
        'label' => 'Nạp ví tái tiêu dùng',
        'section' => 'Tài chính',
        'items' => [
            'confirm' => 'Xác nhận đã nhận tiền / trả lệnh về / hủy lệnh',
        ],
    ],
    // Xem = xem bảng chia từng tháng (Giám đốc, Quản lý phòng ban, Kế toán); Duyệt = bấm duyệt để cộng ví tái tiêu dùng
    'profit_share' => [
        'label' => 'Đồng chia (xem bảng chia)',
        'section' => 'Tài chính',
        'items' => [
            'approve' => 'Duyệt bảng chia, cộng ví (ngày 1–5 hằng tháng)',
        ],
    ],
    // Thưởng KPI tháng / cuối năm theo doanh số nhóm nhỏ: Xem = bảng tính từng tháng / năm; Duyệt = cộng ví
    'kpi_bonus' => [
        'label' => 'Thưởng KPI tháng / năm (xem bảng tính)',
        'section' => 'Tài chính',
        'items' => [
            'approve' => 'Duyệt bảng thưởng, cộng ví',
        ],
    ],
    'withdrawal' => [
        'label' => 'Rút tiền',
        'section' => 'Tài chính',
        'items' => [
            'approve' => 'Duyệt / từ chối',
            'paid' => 'Đánh dấu đã chuyển',
            'export' => 'Xuất danh sách chuyển khoản',
        ],
    ],

    'user' => [
        'label' => 'Người dùng',
        'section' => 'Hệ thống',
        'items' => [
            'add' => 'Thêm',
            'edit' => 'Sửa',
            'delete' => 'Xóa',
        ],
    ],
    'group' => [
        'label' => 'Nhóm quyền',
        'section' => 'Hệ thống',
        'items' => [
            'add' => 'Thêm',
            'edit' => 'Sửa',
            'delete' => 'Xóa',
        ],
    ],
    'setting' => [
        'label' => 'Cài đặt website',
        'section' => 'Hệ thống',
        'items' => [
            'edit' => 'Sửa',
        ],
    ],
    'audit_log' => [
        'label' => 'Nhật ký hệ thống',
        'section' => 'Hệ thống',
    ],
];
