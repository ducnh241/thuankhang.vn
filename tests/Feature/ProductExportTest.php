<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Group;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Xuất Excel danh sách sản phẩm (backend/product/export, Laravel Excel): đúng các cột, mỗi biến thể một dòng, theo bộ lọc
 * đang xem, sản phẩm đã xóa không có; chữ không bao giờ thành công thức; chỉ người có quyền xem sản phẩm; ghi nhật ký.
 */
class ProductExportTest extends TestCase
{
    use RefreshDatabase;

    private User $ops;

    /** @var list<Spreadsheet> file đã mở — giải phóng ở tearDown (PhpSpreadsheet giữ nhiều bộ nhớ) */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Storage::fake('public');
        $this->ops = User::factory()->create(['group_id' => Group::where('name', 'Vận hành')->value('id')]);
    }

    /** Mở file .xlsx đã tải bằng PhpSpreadsheet. */
    private function sheet($response): Worksheet
    {
        $base = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $base);

        $this->opened[] = $spreadsheet = IOFactory::load($base->getFile()->getPathname());

        return $spreadsheet->getActiveSheet();
    }

    protected function tearDown(): void
    {
        foreach ($this->opened as $spreadsheet) {
            $spreadsheet->disconnectWorksheets();
        }
        $this->opened = [];
        parent::tearDown();
    }

    /** Các dòng dữ liệu (bỏ tiêu đề), giá trị đúng như lưu trong ô. */
    private function rows(Worksheet $sheet): array
    {
        return array_slice($sheet->toArray(null, false, false, false), 1);
    }

    public function test_admin_exports_all_products_one_row_per_variant(): void
    {
        $skin = Category::factory()->create(['type' => Category::TYPE_PRODUCT, 'name' => 'Chăm sóc da']);
        $home = Category::factory()->create(['type' => Category::TYPE_PRODUCT, 'name' => 'Gia dụng']);
        $a = Product::factory()->create(['category_id' => $skin->id, 'name' => 'Sữa rửa mặt iDr.Shin 120ml', 'sku' => 'IDRSHINCS120', 'unit' => 'Chai', 'brand' => 'iDr.Shin', 'origin' => 'Hàn Quốc', 'price' => 650000, 'sort_order' => 1]);
        ProductImage::create(['product_id' => $a->id, 'path' => 'products/a-1.webp', 'sort_order' => 0]);
        ProductImage::create(['product_id' => $a->id, 'path' => 'products/a-2.webp', 'sort_order' => 1]);
        // Sản phẩm có biến thể: mã / ảnh / giá riêng (trống thì lấy của sản phẩm), biến thể ngừng bán vẫn có dòng
        $row = Product::factory()->create(['category_id' => $home->id, 'name' => 'Nước giặt xả ROW 3.6kg', 'sku' => 'ROWNGX36', 'unit' => 'Can', 'brand' => 'ROW Home Care', 'origin' => 'Việt Nam', 'price' => 210000, 'sort_order' => 2, 'variant_label' => 'Loại']);
        $cover = ProductImage::create(['product_id' => $row->id, 'path' => 'products/row-cover.png', 'sort_order' => 0]);
        $comforts = ProductImage::create(['product_id' => $row->id, 'path' => 'products/row-comforts.png', 'sort_order' => 1]);
        ProductVariant::create(['product_id' => $row->id, 'name' => 'Hương Baccarat', 'sku' => 'ROWNGX36BACCAR', 'image_id' => $cover->id, 'sort_order' => 0]);
        ProductVariant::create(['product_id' => $row->id, 'name' => 'Hương Comforts', 'sku' => 'ROWNGX36COMFOR', 'price' => 200000, 'image_id' => $comforts->id, 'sort_order' => 1]);
        ProductVariant::create(['product_id' => $row->id, 'name' => 'Phơi trong nhà', 'sku' => null, 'sort_order' => 2, 'active' => false]);
        // Tên bắt đầu bằng "=" và có ký tự HTML: vẫn là chữ; sản phẩm ẩn, không ảnh, không mã
        Product::factory()->create(['category_id' => $home->id, 'name' => '=HYPERLINK("http://x","bấm") & <b>"Đặc biệt"</b>', 'sku' => null, 'price' => 1200000, 'status' => false, 'sort_order' => 3]);
        Product::factory()->create(['category_id' => $home->id, 'name' => 'Đã xóa', 'sort_order' => 4])->delete();

        // Nút trên danh sách
        $this->actingAs($this->ops)->get(route('backend.products.index'))->assertOk()
            ->assertSee('href="'.route('backend.products.export').'"', false)->assertSee('Xuất Excel');

        $response = $this->get(route('backend.products.export'))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertMatchesRegularExpression('/attachment; filename=san-pham-\d{8}-\d{4}\.xlsx/', $response->headers->get('Content-Disposition'));
        $sheet = $this->sheet($response);

        $this->assertSame('Sản phẩm', $sheet->getTitle());
        $this->assertSame(['Tên sản phẩm', 'Biến thể', 'Mã sản phẩm', 'Đơn vị tính', 'Danh mục', 'Thương hiệu', 'Xuất xứ', 'Ảnh', 'Giá (đ)', 'Trạng thái'],
            $sheet->rangeToArray('A1:J1', null, false, false)[0]);
        $link = fn (string $path) => url(Storage::disk('public')->url($path));
        $this->assertStringStartsWith('http', $link('x'));
        $this->assertSame([
            ['Sữa rửa mặt iDr.Shin 120ml', null, 'IDRSHINCS120', 'Chai', 'Chăm sóc da', 'iDr.Shin', 'Hàn Quốc', $link('products/a-1.webp'), 650000, 'Đang bán'],
            ['Nước giặt xả ROW 3.6kg', 'Hương Baccarat', 'ROWNGX36BACCAR', 'Can', 'Gia dụng', 'ROW Home Care', 'Việt Nam', $link('products/row-cover.png'), 210000, 'Đang bán'],
            ['Nước giặt xả ROW 3.6kg', 'Hương Comforts', 'ROWNGX36COMFOR', 'Can', 'Gia dụng', 'ROW Home Care', 'Việt Nam', $link('products/row-comforts.png'), 200000, 'Đang bán'],
            ['Nước giặt xả ROW 3.6kg', 'Phơi trong nhà', 'ROWNGX36', 'Can', 'Gia dụng', 'ROW Home Care', 'Việt Nam', $link('products/row-cover.png'), 210000, 'Ngừng bán'],
            ['=HYPERLINK("http://x","bấm") & <b>"Đặc biệt"</b>', null, null, null, 'Gia dụng', null, null, null, 1200000, 'Đang ẩn'],
        ], $this->rows($sheet));

        // Chữ "=..." không thành công thức; giá là số định dạng #,##0; ảnh là liên kết bấm được
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A6')->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('I2')->getDataType());
        $this->assertSame('#,##0', $sheet->getStyle('I2')->getNumberFormat()->getFormatCode());
        $this->assertSame($link('products/a-1.webp'), $sheet->getCell('H2')->getHyperlink()->getUrl());
        $this->assertFalse($sheet->getCell('H6')->hasHyperlink());
        // Tiêu đề in đậm, cố định khi cuộn, có nút lọc
        $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        $this->assertSame('A2', $sheet->getFreezePane());
        $this->assertSame('A1:J6', $sheet->getAutoFilter()->getRange());

        $this->assertSame('Xuất Excel 3 sản phẩm, 5 dòng', AuditLog::where('action', 'exported')->sole()->description);
    }

    public function test_export_follows_the_current_list_filter_and_needs_permission(): void
    {
        $parent = Category::factory()->create(['type' => Category::TYPE_PRODUCT, 'name' => 'Mỹ phẩm']);
        $child = Category::factory()->create(['type' => Category::TYPE_PRODUCT, 'name' => 'Son môi', 'parent_id' => $parent->id]);
        $other = Category::factory()->create(['type' => Category::TYPE_PRODUCT, 'name' => 'Gia dụng']);
        Product::factory()->create(['category_id' => $child->id, 'name' => 'Son dưỡng WSKIN', 'sku' => 'WSKIN-R', 'status' => true]);
        Product::factory()->create(['category_id' => $parent->id, 'name' => 'Kem dưỡng', 'sku' => 'KEM-1', 'status' => false]);
        Product::factory()->create(['category_id' => $other->id, 'name' => 'Nước giặt ROW', 'sku' => 'ROW-NGX', 'status' => true]);
        $names = fn ($response) => array_column($this->rows($this->sheet($response)), 0);

        // Danh mục cha gồm cả danh mục con; tab; từ khóa (tên hoặc mã)
        $this->actingAs($this->ops);
        $this->assertEqualsCanonicalizing(['Son dưỡng WSKIN', 'Kem dưỡng'], $names($this->get(route('backend.products.export', ['category_id' => $parent->id]))));
        $this->assertEqualsCanonicalizing(['Son dưỡng WSKIN', 'Nước giặt ROW'], $names($this->get(route('backend.products.export', ['tab' => 'on_sale']))));
        $this->assertSame(['Nước giặt ROW'], $names($this->get(route('backend.products.export', ['q' => 'row-ngx']))));
        $this->assertSame('Xuất Excel 1 sản phẩm, 1 dòng (lọc: từ khóa "row-ngx")', AuditLog::where('action', 'exported')->latest('id')->value('description'));
        // Nút trên danh sách mang theo bộ lọc đang xem
        $this->get(route('backend.products.index', ['tab' => 'hidden', 'q' => 'kem']))->assertOk()
            ->assertSee('href="'.e(route('backend.products.export', ['q' => 'kem', 'tab' => 'hidden'])).'"', false);
        // Không khớp gì: vẫn là file hợp lệ, chỉ có dòng tiêu đề
        $this->assertSame([], $names($this->get(route('backend.products.export', ['q' => 'khong-co']))));

        // Không có quyền xem sản phẩm / chưa đăng nhập
        $accountant = User::factory()->create(['group_id' => Group::where('name', 'Kế toán')->value('id')]);
        $this->actingAs($accountant)->get(route('backend.products.export'))->assertForbidden();
        auth('web')->logout();
        $this->get(route('backend.products.export'))->assertRedirect();
    }
}
