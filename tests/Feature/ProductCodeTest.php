<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\ProductCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Mã hàng hoá theo chuẩn phần mềm kế toán (29/12/2026): chữ + số, tối đa 15 ký tự, không trùng giữa sản phẩm và biến thể;
 * migration 2026_12_29_000001 đổi hẳn mã cũ (không giữ mã cũ).
 */
class ProductCodeTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_29_000001_product_codes_for_accounting.php';

    public function test_normalize_and_shorten(): void
    {
        $this->assertSame('VITC1000', ProductCode::normalize(' vitc-1000 '));
        $this->assertSame('MACODAU', ProductCode::normalize('mã có dấu'));
        $this->assertNull(ProductCode::normalize(' - . '));
        $this->assertTrue(ProductCode::valid('ROWNGX36'));
        $this->assertFalse(ProductCode::valid('ROW-NGX-36'));
        $this->assertFalse(ProductCode::valid('ABCDEFGHIJKLMNOP'));   // 16 ký tự

        $this->assertSame('ROWNGX36', ProductCode::shorten('ROW-NGX-36'));
        // Bỏ chữ cái cuối của đoạn nhiều chữ nhất, giữ chữ số
        $this->assertSame('BRIOCOLLSHOW300', ProductCode::shorten('BRIONA-COLLAGEN-SHOWER-300'));
        $this->assertSame('VASTSPIRUVIEN60', ProductCode::shorten('VASTCOM-SPIRULINA-VIEN60'));

        // Biến thể: chung tiền tố của sản phẩm; vừa 15 thì giữ nguyên phần riêng
        [$product, $variants] = ProductCode::forProduct('GRAFINI-POLO-NAM', [1 => 'GRAFINI-POLO-NAM-DEN-CAM', 2 => 'GRAFINI-POLO-NAM-BE-CAM', 3 => null]);
        $this->assertSame(['GRAFINIPOLONAM', [1 => 'GRAPOLNAMDENCAM', 2 => 'GRAPOLNAMBECAM', 3 => null]], [$product, $variants]);
        [, $variants] = ProductCode::forProduct('WSKIN-R', [1 => 'WSKIN-R-401', 2 => 'WSKIN-R-402']);
        $this->assertSame([1 => 'WSKINR401', 2 => 'WSKINR402'], $variants);
        // Biến thể không chung gốc với sản phẩm: rút gọn riêng
        [, $variants] = ProductCode::forProduct('ABC', [1 => 'XYZ-1']);
        $this->assertSame([1 => 'XYZ1'], $variants);

        $this->assertSame('ABC2', ProductCode::uniqueIn('ABC', ['ABC' => true]));
        $this->assertSame('ABCDEFGHIJKLMN2', ProductCode::uniqueIn('ABCDEFGHIJKLMNO', ['ABCDEFGHIJKLMNO' => true]));
    }

    public function test_migration_converts_old_codes_and_keeps_them(): void
    {
        $category = Category::factory()->create(['type' => Category::TYPE_PRODUCT]);
        $polo = Product::factory()->create(['category_id' => $category->id, 'sku' => 'GRAFINI-POLO-NAM']);
        $den = ProductVariant::create(['product_id' => $polo->id, 'name' => 'Đen cam', 'sku' => 'GRAFINI-POLO-NAM-DEN-CAM']);
        $noCode = ProductVariant::create(['product_id' => $polo->id, 'name' => 'Không mã', 'sku' => null]);
        $valid = Product::factory()->create(['category_id' => $category->id, 'sku' => 'ROWNRC']);          // đã hợp lệ: giữ
        $clash = Product::factory()->create(['category_id' => $category->id, 'sku' => 'ROW-NRC']);         // đổi ra ROWNRC → trùng
        $trashed = Product::factory()->create(['category_id' => $category->id, 'sku' => 'MA-XOA']);
        $trashed->delete();
        $none = Product::factory()->create(['category_id' => $category->id, 'sku' => null]);

        (require database_path(self::MIGRATION))->up();

        $this->assertSame(['GRAFINIPOLONAM', 'GRAPOLNAMDENCAM', null, 'ROWNRC', 'ROWNRC2'],
            [$polo->fresh()->sku, $den->fresh()->sku, $noCode->fresh()->sku, $valid->fresh()->sku, $clash->fresh()->sku]);
        $this->assertFalse(Schema::hasColumn('products', 'legacy_sku'));
        $this->assertSame('MAXOA', Product::withTrashed()->find($trashed->id)->sku);
        $this->assertNull($none->fresh()->sku);
        $this->assertSame(1, AuditLog::where('description', 'like', 'Đổi mã hàng hoá theo chuẩn phần mềm kế toán%: 3 sản phẩm, 1 biến thể%')->count());

        // Chạy lại: mọi mã đã hợp lệ → không đổi gì
        (require database_path(self::MIGRATION))->up();
        $this->assertSame(1, AuditLog::where('description', 'like', 'Đổi mã hàng hoá%')->count());
        $this->assertSame('ROWNRC2', $clash->fresh()->sku);
    }

    public function test_admin_codes_are_unique_across_products_and_variants(): void
    {
        $root = User::factory()->superAdmin()->create();
        $category = Category::factory()->create(['type' => Category::TYPE_PRODUCT]);
        $other = Product::factory()->create(['category_id' => $category->id, 'sku' => 'KEM1']);
        ProductVariant::create(['product_id' => $other->id, 'name' => 'Nhỏ', 'sku' => 'KEM1NHO']);
        $form = fn (array $data) => ['name' => 'Kem mới', 'slug' => '', 'sku' => '', 'unit' => 'Tuýp', 'category_id' => (string) $category->id,
            'price' => '100.000', 'status' => '1', ...$data];

        $this->actingAs($root)->post('/backend/product', $form(['sku' => 'kem1-nho']))->assertSessionHasErrors('sku');
        $this->actingAs($root)->post('/backend/product', $form(['variants' => [['id' => '', 'name' => 'A', 'sku' => 'kem-1', 'active' => '1']]]))
            ->assertSessionHasErrors('variants.0.sku');
        $this->actingAs($root)->post('/backend/product', $form(['sku' => 'KEM2', 'variants' => [['id' => '', 'name' => 'A', 'sku' => 'kem 2', 'active' => '1']]]))
            ->assertSessionHasErrors('variants.0.sku');

        $this->actingAs($root)->post('/backend/product', $form(['sku' => 'kem-2', 'unit' => '  Tuýp ', 'variants' => [['id' => '', 'name' => 'A', 'sku' => 'kem-2-a', 'active' => '1']]]))
            ->assertSessionHasNoErrors();
        $product = Product::where('sku', 'KEM2')->sole();
        $this->assertSame(['Tuýp', ['KEM2A']], [$product->unit, $product->variants->pluck('sku')->all()]);

        // Danh sách: hiện mã + đơn vị; tìm được theo kiểu gõ cũ "kem-2" và theo mã biến thể
        $this->actingAs($root)->get('/backend/product?q=kem-2')->assertOk()->assertSee('Kem mới')->assertSee('KEM2</span> · Tuýp', false);
        $this->actingAs($root)->get('/backend/product?q=kem2a')->assertOk()->assertSee('Kem mới');
        // Sản phẩm chưa có đơn vị: nhắc trên danh sách
        $this->actingAs($root)->get('/backend/product')->assertSee('chưa có đơn vị tính');
        DB::table('products')->update(['unit' => 'Hộp']);
        $this->actingAs($root)->get('/backend/product')->assertDontSee('chưa có đơn vị tính');
    }
}
