<?php

namespace App\Exports;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Danh sách sản phẩm (nút "Xuất Excel" ở backend/product). MỖI BIẾN THỂ MỘT DÒNG: sản phẩm có biến thể ra nhiều dòng (cột
 * Biến thể = tên biến thể; mã = mã biến thể, chưa đặt thì mã sản phẩm; ảnh = ảnh của biến thể, chưa gắn thì ảnh đại diện;
 * giá = giá riêng của biến thể, chưa đặt thì giá sản phẩm). Sản phẩm không có biến thể: một dòng, cột Biến thể trống.
 */
class ProductsExport extends BaseExport implements FromQuery, WithColumnFormatting, WithColumnWidths, WithTitle
{
    public function __construct(private readonly Builder $products) {}

    public function query(): Builder
    {
        return (clone $this->products)->with(['category:id,name', 'cover', 'variants.image']);
    }

    public function title(): string
    {
        return 'Sản phẩm';
    }

    public function headings(): array
    {
        return ['Tên sản phẩm', 'Biến thể', 'Mã sản phẩm', 'Đơn vị tính', 'Danh mục', 'Thương hiệu', 'Xuất xứ', 'Ảnh', 'Giá (đ)', 'Trạng thái'];
    }

    /** @param  Product  $product */
    public function map(mixed $product): array
    {
        $row = fn (?ProductVariant $variant) => [
            $product->name,
            $variant?->name,
            $variant?->sku ?: $product->sku,
            $product->unit,
            $product->category?->name,
            $product->brand,
            $product->origin,
            ($image = $variant?->image ?? $product->cover) ? url($image->url()) : null, // link đầy đủ để bấm mở được
            (int) ($variant ? $variant->effectivePrice($product) : $product->price),
            match (true) {
                ! $product->status => 'Đang ẩn',
                $variant && ! $variant->active => 'Ngừng bán',
                default => 'Đang bán',
            },
        ];

        return $product->variants->isEmpty() ? [$row(null)] : $product->variants->map($row)->all();
    }

    protected function linkColumns(): array
    {
        return ['H'];
    }

    public function columnFormats(): array
    {
        return ['I' => '#,##0'];
    }

    public function columnWidths(): array
    {
        return ['A' => 55, 'B' => 24, 'C' => 18, 'D' => 12, 'E' => 30, 'F' => 24, 'G' => 14, 'H' => 70, 'I' => 14, 'J' => 12];
    }

    /** Số dòng sẽ ghi (không tính tiêu đề): sản phẩm không có biến thể + số biến thể. */
    public static function rowCount(Builder $products): int
    {
        $ids = (clone $products)->reorder()->select('products.id');

        return (clone $products)->doesntHave('variants')->count() + ProductVariant::whereIn('product_id', $ids)->count();
    }
}
