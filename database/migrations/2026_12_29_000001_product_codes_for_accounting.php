<?php

use App\Models\AuditLog;
use App\Support\ProductCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mã hàng hoá khớp phần mềm kế toán (29/12/2026): kế toán chỉ nhận mã gồm chữ không dấu + số, không ký tự đặc biệt, tối đa
 * 15 ký tự (App\Support\ProductCode). Đồng thời thêm đơn vị tính của sản phẩm.
 *
 *   1. products.unit — đơn vị tính (Hộp, Chai, Cái…), quản trị nhập; biến thể dùng chung đơn vị của sản phẩm.
 *   2. Đổi HẲN mã không hợp lệ của sản phẩm + biến thể theo ProductCode::forProduct() (chủ dự án chốt không giữ mã cũ):
 *      VD GRAFINI-POLO-NAM → GRAFINIPOLONAM, biến thể GRAFINI-POLO-NAM-DEN-CAM → GRAPOLNAMDENCAM. Mã đã hợp lệ giữ
 *      nguyên; trùng thì thêm số cuối. Đơn hàng cũ vẫn giữ mã lúc đặt trong order_items.sku (ảnh chụp lúc mua, không sửa).
 *      Một dòng Nhật ký ghi danh sách mã trước / sau.
 *
 * down(): chỉ bỏ cột đơn vị tính — mã đã đổi không đổi ngược.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'unit')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('unit', 30)->nullable()->after('sku')->comment('Đơn vị tính (kế toán): Hộp, Chai, Cái…');
            });
        }

        DB::transaction(function () {
            // Đề xuất mã mới cho mọi sản phẩm (kể cả đã xoá mềm — mã vẫn chiếm chỗ trong unique) và biến thể
            $rows = [];
            $variants = DB::table('product_variants')->whereNotNull('sku')->orderBy('id')->get(['id', 'product_id', 'sku'])->groupBy('product_id');
            foreach (DB::table('products')->orderBy('id')->get(['id', 'sku']) as $product) {
                $own = $variants->get($product->id, collect());
                [$code, $variantCodes] = ProductCode::forProduct($product->sku, $own->pluck('sku', 'id')->all());
                if ($product->sku !== null) {
                    $rows[] = ['table' => 'products', 'id' => $product->id, 'old' => $product->sku, 'new' => $code];
                }
                foreach ($own as $variant) {
                    $rows[] = ['table' => 'product_variants', 'id' => $variant->id, 'old' => $variant->sku, 'new' => $variantCodes[$variant->id]];
                }
            }

            // Mã không đổi giữ chỗ trước; mã mới trùng (với nhau hoặc với mã giữ nguyên) thì thêm số cuối
            $used = [];
            foreach ($rows as $row) {
                if ($row['new'] === $row['old']) {
                    $used[$row['new']] = true;
                }
            }
            $changes = [];
            foreach ($rows as $row) {
                if ($row['new'] === $row['old']) {
                    continue;
                }
                $row['new'] = ProductCode::uniqueIn((string) $row['new'], $used);
                $used[$row['new']] = true;
                $changes[] = $row;
            }
            if ($changes === []) {
                return;
            }

            // Hai bước để không đụng unique giữa chừng: bỏ trống mã cũ, rồi ghi mã mới
            foreach ($changes as $row) {
                DB::table($row['table'])->where('id', $row['id'])->update(['sku' => null]);
            }
            foreach ($changes as $row) {
                DB::table($row['table'])->where('id', $row['id'])->update(['sku' => $row['new']]);
            }

            $count = collect($changes)->countBy('table');
            AuditLog::record('updated', 'Product', [
                'old' => ['sku' => collect($changes)->mapWithKeys(fn ($r) => ["{$r['table']}#{$r['id']}" => $r['old']])->all()],
                'new' => ['sku' => collect($changes)->mapWithKeys(fn ($r) => ["{$r['table']}#{$r['id']}" => $r['new']])->all()],
            ], 'Đổi mã hàng hoá theo chuẩn phần mềm kế toán (chữ + số, tối đa 15 ký tự): '
                .($count['products'] ?? 0).' sản phẩm, '.($count['product_variants'] ?? 0).' biến thể.');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'unit')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('unit'));
        }
    }
};
