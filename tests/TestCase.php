<?php

namespace Tests;

use App\Models\Level;
use App\Models\MemberKyc;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    /**
     * Dữ liệu form "Tôi đã chuyển khoản": ảnh bill chuyển khoản (bắt buộc). Dùng disk giả để test không ghi file thật —
     * mỗi lần gọi là một disk giả mới (xóa file của lần gọi trước).
     */
    /**
     * Đặt mốc (theo thứ tự) cho các cấp phía trên cấp "có đơn đầu tiên" (mốc > 1 đ). Dùng cho test kiểm tra CƠ CHẾ với một
     * bộ mốc cố định, không phụ thuộc mốc mặc định của AffiliateConfigSeeder (chính sách đổi mốc 10/12/2026).
     */
    protected function setUpperLevelThresholds(array $thresholds): void
    {
        $levels = Level::where('threshold_amount', '>', 1)->orderBy('threshold_amount')->get();
        foreach ($levels->values() as $i => $level) {
            if (isset($thresholds[$i])) {
                $level->forceFill(['threshold_amount' => $thresholds[$i]])->saveQuietly();
            }
        }
    }

    /** Bộ mốc trước 10/12/2026 (3tr / 15tr / 150tr / 300tr) — các test cơ chế viết theo các con số này. */
    protected const PRE_2026_12_THRESHOLDS = [3_000_000, 15_000_000, 150_000_000, 300_000_000];

    protected function billUpload(string $name = 'bill.jpg'): array
    {
        Storage::fake(MemberKyc::DISK);

        return ['bill' => UploadedFile::fake()->image($name, 600, 900)];
    }
}
