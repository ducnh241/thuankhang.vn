<?php

namespace App\Http\Controllers\Backend;

use App\Exports\ProductsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Backend\ProductRequest;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\ProductVariantSync;
use App\Support\AffiliateSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Sản phẩm (A6): danh sách (tab đang bán / đang ẩn, tìm theo tên / mã, lọc danh mục gồm cả danh mục con), xuất Excel theo
 * bộ lọc đang xem, trang thêm / sửa (giá bán, ảnh nhiều tấm, mô tả soạn bằng trình soạn thảo). Xóa = xóa mềm (đơn hàng còn tham chiếu).
 */
class ProductController extends Controller
{
    public const TABS = ['' => 'Tất cả', 'on_sale' => 'Đang bán', 'hidden' => 'Đang ẩn'];

    public function index(Request $request): View|RedirectResponse
    {
        [$base, $filter, $categories] = $this->listQuery($request);

        $byStatus = (clone $base)->selectRaw('status, COUNT(*) as cnt')->groupBy('status')->pluck('cnt', 'status');
        $counts = ['' => (int) $byStatus->sum(), 'on_sale' => (int) ($byStatus[1] ?? 0), 'hidden' => (int) ($byStatus[0] ?? 0)];

        $products = $this->withTab($base, $filter)
            ->with(['category:id,name', 'cover', 'activeVariants'])
            ->orderBy('sort_order')->orderByDesc('id')
            ->paginate(30)
            ->withQueryString();

        if ($products->isEmpty() && $products->currentPage() > 1) {
            return redirect($products->url($products->lastPage()));
        }

        return view('backend.products.index', compact('products', 'filter', 'counts', 'categories'));
    }

    /**
     * Xuất Excel (.xlsx) các sản phẩm đang có (chưa xóa) theo đúng bộ lọc đang xem ở danh sách (tab, từ khóa, danh mục —
     * không lọc gì = tất cả), cùng thứ tự; mỗi biến thể một dòng (App\Exports\ProductsExport). Ghi một dòng nhật ký.
     */
    public function export(Request $request): BinaryFileResponse|RedirectResponse
    {
        if (! ProductsExport::available()) {
            return back()->with('error', 'Máy chủ thiếu phần mở rộng zip của PHP nên chưa xuất được file Excel. Hãy nhờ bên hosting bật "zip".');
        }
        [$base, $filter] = $this->listQuery($request);
        $products = $this->withTab($base, $filter)->orderBy('sort_order')->orderByDesc('id');

        $applied = array_filter([
            $filter['tab'] !== '' ? 'tab '.self::TABS[$filter['tab']] : null,
            $filter['q'] !== '' ? 'từ khóa "'.$filter['q'].'"' : null,
            $filter['category_id'] !== '' ? 'danh mục #'.$filter['category_id'] : null,
        ]);
        AuditLog::record('exported', Product::class, null, 'Xuất Excel '.(clone $products)->count().' sản phẩm, '
            .ProductsExport::rowCount($products).' dòng'.($applied ? ' (lọc: '.implode(', ', $applied).')' : ''));

        return Excel::download(new ProductsExport($products), 'san-pham-'.now()->format('Ymd-Hi').'.xlsx');
    }

    public function create(): View
    {
        return $this->form(new Product);
    }

    public function store(ProductRequest $request): RedirectResponse
    {
        $product = DB::transaction(function () use ($request) {
            $product = Product::create($request->productData());
            ProductVariantSync::sync($product, $request->variantRows());
            $added = $this->addImages($product, $request->file('images') ?? [], 0);
            $this->applyImageOrder($product, $request->imageOrder(), $added);

            return $product;
        });

        return ($request->user()->can('product/edit')
            ? redirect()->route('backend.products.edit', $product)
            : redirect()->route('backend.products.index'))->with('success', "Đã tạo sản phẩm {$product->name}.");
    }

    public function edit(Product $product): View
    {
        return $this->form($product->load(['images', 'variants']));
    }

    public function update(ProductRequest $request, Product $product): RedirectResponse
    {
        $removed = DB::transaction(function () use ($request, $product) {
            $product->update($request->productData());
            ProductVariantSync::sync($product, $request->variantRows());

            // Ảnh: giữ đúng các ảnh còn trong form theo thứ tự mới, bỏ ảnh đã gỡ, thêm ảnh mới vào cuối
            $keep = $request->keptImageIds();
            $removed = $product->images()->whereNotIn('id', $keep)->get();
            $removed->each->delete();
            foreach ($keep as $i => $id) {
                ProductImage::whereKey($id)->where('sort_order', '!=', $i)->first()?->update(['sort_order' => $i]);
            }
            $added = $this->addImages($product, $request->file('images') ?? [], count($keep));
            $this->applyImageOrder($product, $request->imageOrder(), $added);

            return $removed;
        });
        // Tệp ảnh chỉ xóa sau khi lưu xong
        $removed->each(fn (ProductImage $image) => $this->deleteFile($image->path));

        return redirect()->route('backend.products.edit', $product)->with('success', 'Đã lưu sản phẩm.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $product->delete();

        $back = url()->previous();
        $toList = $back === route('backend.products.edit', $product) || ! str_starts_with($back, route('backend.products.index'));

        return ($toList ? redirect()->route('backend.products.index') : back())->with('success', "Đã xóa sản phẩm {$product->name}.");
    }

    /** Xóa nhiều sản phẩm đã chọn ở danh sách (xóa mềm từng sản phẩm — nhật ký ghi từng dòng). */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        $ids = array_values(array_filter((array) $request->input('ids', []), fn ($id) => is_string($id) && ctype_digit($id)));
        $products = Product::whereIn('id', $ids)->get();
        DB::transaction(fn () => $products->each->delete());
        $back = back(fallback: route('backend.products.index'));

        return $products->isEmpty()
            ? $back->with('error', 'Chưa chọn sản phẩm nào.')
            : $back->with('success', 'Đã xóa '.$products->count().' sản phẩm.');
    }

    private function form(Product $product): View
    {
        return view('backend.products.form', [
            'product' => $product,
            'categories' => Category::tree(Category::TYPE_PRODUCT),
            'businessFee' => AffiliateSettings::get('business_fee_percent'),
        ]);
    }

    /** @return list<ProductImage> ảnh vừa thêm, theo thứ tự trong images[] */
    private function addImages(Product $product, array $files, int $start): array
    {
        $added = [];
        foreach (array_values($files) as $i => $file) {
            $added[] = $product->images()->create(['path' => $file->store(Product::IMAGE_DIRECTORY, 'public'), 'sort_order' => $start + $i]);
        }

        return $added;
    }

    /**
     * Sắp lại thứ tự ảnh theo kéo thả (image_order). Mục không hợp lệ (ảnh của sản phẩm khác, ảnh đã bỏ, ảnh mới không có)
     * bị bỏ qua; ảnh còn lại không có trong danh sách giữ thứ tự cũ, xếp sau.
     */
    private function applyImageOrder(Product $product, array $order, array $added): void
    {
        if ($order === []) {
            return;
        }
        $images = $product->images()->get()->keyBy('id');
        $ids = [];
        foreach ($order as [$kind, $n]) {
            $id = $kind === 'k' ? ($images->has($n) ? $n : null) : ($added[$n]->id ?? null);
            if ($id !== null && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        $ids = [...$ids, ...$images->keys()->diff($ids)->all()];
        foreach (array_values($ids) as $i => $id) {
            if ($images[$id]->sort_order !== $i) {
                $images[$id]->update(['sort_order' => $i]);
            }
        }
    }

    private function deleteFile(string $path): void
    {
        if (str_starts_with($path, Product::IMAGE_DIRECTORY.'/')) {
            Storage::disk('public')->delete($path);
        }
    }

    /** Id danh mục và mọi danh mục con cháu của nó (cây đã nạp sẵn). */
    /**
     * Bộ lọc của danh sách (dùng chung cho trang danh sách và file xuất): truy vấn đã lọc từ khóa (tên / mã) + danh mục (gồm
     * danh mục con) nhưng CHƯA lọc tab, bộ lọc đã chuẩn hóa, cây danh mục sản phẩm.
     *
     * @return array{0: Builder, 1: array{q: string, tab: string, category_id: string}, 2: Collection}
     */
    private function listQuery(Request $request): array
    {
        $tab = $this->queryString($request, 'tab');
        $categories = Category::tree(Category::TYPE_PRODUCT);
        $categoryId = $this->queryString($request, 'category_id');
        $filter = [
            'q' => $this->queryString($request, 'q'),
            'tab' => array_key_exists($tab, self::TABS) ? $tab : '',
            'category_id' => ctype_digit($categoryId) && $categories->contains('id', (int) $categoryId) ? $categoryId : '',
        ];

        $base = Product::query()
            ->when($filter['q'] !== '', function (Builder $query) use ($filter) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filter['q']).'%';
                // Tìm theo tên hoặc mã (mã sản phẩm, mã biến thể)
                $query->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhere(fn ($c) => $c->whereCode($filter['q'])));
            })
            ->when($filter['category_id'] !== '', fn ($q) => $q->whereIn('category_id', $this->subtreeIds($categories, (int) $filter['category_id'])));

        return [$base, $filter, $categories];
    }

    private function withTab(Builder $base, array $filter): Builder
    {
        return (clone $base)->when($filter['tab'] !== '', fn ($q) => $q->where('status', $filter['tab'] === 'on_sale'));
    }

    private function subtreeIds(Collection $categories, int $rootId): array
    {
        $ids = [$rootId];
        $byParent = $categories->groupBy(fn ($c) => $c->parent_id ?? 0);
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($byParent[$ids[$i]] ?? [] as $child) {
                if (! in_array($child->id, $ids, true)) {
                    $ids[] = $child->id;
                }
            }
        }

        return $ids;
    }
}
