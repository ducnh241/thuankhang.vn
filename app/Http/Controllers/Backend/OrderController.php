<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Member;
use App\Models\Order;
use App\Models\PickupPoint;
use App\Models\Product;
use App\Services\OrderExchanger;
use App\Services\OrderPayment;
use App\Support\AffiliateSettings;
use App\Support\Money;
use App\Support\VietQr;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Đơn hàng (A8): danh sách (tab trạng thái, tìm mã đơn / tên / SĐT, lọc điểm nhận hàng, hình thức, thời gian), chi tiết,
 * xác nhận đã thanh toán / chưa nhận được tiền (order/confirm_payment — Kế toán), chuyển Đã thanh toán → Đang giao → Hoàn tất
 * (order/status), hủy đơn chưa thanh toán có lý do (order/cancel), link hoá đơn điện tử + lọc đã / chưa xuất (order/invoice).
 * Mỗi thao tác ghi một dòng nhật ký (Order nằm trong AuditLog::MANUAL_SUBJECTS — không qua observer).
 */
class OrderController extends Controller
{
    public const PERIODS = ['today' => 'Hôm nay', '7d' => '7 ngày qua', '30d' => '30 ngày qua', 'month' => 'Tháng này'];

    public const INVOICE_FILTERS = ['yes' => 'Đã xuất hoá đơn', 'no' => 'Chưa xuất hoá đơn'];

    public function index(Request $request): View|RedirectResponse
    {
        $points = PickupPoint::withTrashed()->orderBy('province')->orderBy('name')->get(['id', 'name', 'province', 'deleted_at']);
        $tab = $this->queryString($request, 'tab');
        $pointId = $this->queryString($request, 'pickup_point_id');
        $delivery = $this->queryString($request, 'delivery');
        $period = $this->queryString($request, 'period');
        $invoice = $this->queryString($request, 'invoice');
        $filter = [
            'q' => $this->queryString($request, 'q'),
            'tab' => array_key_exists($tab, Order::STATUSES) ? $tab : '',
            'pickup_point_id' => ctype_digit($pointId) && $points->contains('id', (int) $pointId) ? $pointId : '',
            'delivery' => array_key_exists($delivery, Order::DELIVERIES) ? $delivery : '',
            'period' => array_key_exists($period, self::PERIODS) ? $period : '',
            'invoice' => array_key_exists($invoice, self::INVOICE_FILTERS) ? $invoice : '',
        ];

        $base = Order::query()
            ->when($filter['q'] !== '', function (Builder $query) use ($filter) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filter['q']).'%';
                $phone = Member::normalizePhone($filter['q']);
                $query->where(fn ($q) => $q->whereRaw("code LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("payment_reference LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("recipient_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("recipient_phone LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('member', fn ($m) => $m->whereRaw("full_name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$like])
                        ->when($phone, fn ($m) => $m->orWhere('phone', $phone)))
                    ->when($phone, fn ($q) => $q->orWhere('recipient_phone', $phone)));
            })
            ->when($filter['pickup_point_id'] !== '', fn ($q) => $q->where('pickup_point_id', (int) $filter['pickup_point_id']))
            ->when($filter['delivery'] !== '', fn ($q) => $q->where('delivery_type', $filter['delivery']))
            ->when($filter['period'] !== '', fn ($q) => $q->where('created_at', '>=', match ($filter['period']) {
                'today' => today(), '7d' => today()->subDays(6), '30d' => today()->subDays(29), 'month' => today()->startOfMonth(),
            }))
            // "Chưa xuất" chỉ tính đơn đã thanh toán (đơn chưa thu tiền thì chưa xuất hoá đơn được) — danh sách việc cần làm của Kế toán
            ->when($filter['invoice'] === 'yes', fn ($q) => $q->invoiced())
            ->when($filter['invoice'] === 'no', fn ($q) => $q->invoiced(false)->whereNotNull('paid_at'));

        $counts = ['' => (clone $base)->count()];
        foreach (array_keys(Order::STATUSES) as $status) {
            $counts[$status] = (clone $base)->whereDisplayStatus($status)->count();
        }

        $orders = (clone $base)
            ->when($filter['tab'] !== '', fn ($q) => $q->whereDisplayStatus($filter['tab']))
            ->with(['member:id,full_name,phone', 'pickupPoint:id,name'])
            ->withCount('items')
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString();

        if ($orders->isEmpty() && $orders->currentPage() > 1) {
            return redirect($orders->url($orders->lastPage()));
        }

        return view('backend.orders.index', compact('orders', 'filter', 'counts', 'points'));
    }

    public function show(Order $order): View
    {
        $order->load(['member.level', 'items.product.cover', 'items.variant.image', 'pickupPoint', 'confirmer', 'invoicer', 'commissions.beneficiary:id,full_name', 'exchanges']);

        return view('backend.orders.show', [
            'order' => $order,
            'history' => AuditLog::where('auditable_type', Order::class)->where('auditable_id', $order->id)->latest('id')->limit(30)->get(),
        ]);
    }

    /**
     * Đổi sản phẩm (order/exchange): bớt / bỏ sản phẩm đang có, thêm sản phẩm khác (giá bán hiện tại); tổng tiền hàng mới phải
     * bằng đúng tổng cũ (App\Services\OrderExchanger). Danh sách sản phẩm để chọn: đang bán, mỗi biến thể đang bán một dòng.
     */
    public function exchangeForm(Order $order): View|RedirectResponse
    {
        if (! $order->canExchange()) {
            return redirect()->route('backend.orders.show', $order)->with('error', 'Đơn ở trạng thái “'.$order->statusLabel().'” không đổi sản phẩm được.');
        }
        // Danh sách để chọn (bộ chọn có tìm kiếm, order-exchange.js): giá bán hiện tại, tồn kho, ảnh
        $options = Product::with(['activeVariants.image', 'cover'])->where('status', true)->orderBy('name')->get(['id', 'name', 'price', 'stock', 'status'])
            ->flatMap(fn (Product $p) => $p->hasVariants()
                ? $p->activeVariants->map(fn ($v) => ['value' => $p->id.':'.$v->id, 'label' => $p->name.' — '.$v->name, 'price' => $v->effectivePrice($p),
                    'stock' => $v->stock, 'thumb' => ($v->image ?? $p->cover)?->url()])
                : [['value' => (string) $p->id, 'label' => $p->name, 'price' => (int) $p->price, 'stock' => $p->stock, 'thumb' => $p->cover?->url()]])
            ->values();

        return view('backend.orders.exchange', ['order' => $order->load(['items.product.cover', 'items.variant.image']), 'options' => $options]);
    }

    public function exchange(Request $request, Order $order): RedirectResponse
    {
        $keep = is_array($request->input('keep')) ? $request->input('keep') : [];
        $adds = collect(is_array($request->input('adds')) ? $request->input('adds') : [])->filter(fn ($row) => is_array($row))->map(function (array $row) {
            [$product, $variant] = array_pad(explode(':', is_string($row['product'] ?? null) ? $row['product'] : '', 2), 2, null);

            return ['product_id' => $product, 'variant_id' => $variant, 'qty' => is_scalar($row['qty'] ?? null) ? $row['qty'] : null];
        })->values()->all();
        $reason = is_string($request->input('reason')) ? $request->input('reason') : '';

        $result = OrderExchanger::exchange($order, $keep, $adds, $reason, $request->user('web'));
        if (is_string($result)) {
            return back()->withInput()->with('error', $result);
        }

        return redirect()->route('backend.orders.show', $order)->with('success', "Đã đổi sản phẩm đơn {$order->code}. Tổng tiền hàng giữ nguyên ".Money::format($order->goods_amount).' đ.');
    }

    /** Xem đơn như khách thấy trên website (chỉ xem, không có nút thao tác) — để đối chiếu, vd sau khi đổi sản phẩm. */
    public function preview(Order $order): View
    {
        $bank = VietQr::bank();

        return view('frontend.orders.show', [
            'order' => $order->load(['items.product.cover', 'items.variant.image', 'pickupPoint', 'exchanges']),
            'bank' => $bank,
            'qr' => $order->isAwaitingPayment() ? VietQr::qr($order->total_amount, $order->code, $bank) : null,
            'adminPreview' => true,
        ]);
    }

    /** Ảnh bill chuyển khoản khách tải lên khi bấm "Tôi đã chuyển khoản" (đã giải mã) — để đối chiếu trước khi xác nhận. */
    public function bill(Order $order): Response
    {
        $image = $order->billImage();
        abort_if($image === null, 404);

        return response($image['contents'], 200, [
            'Content-Type' => $image['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Xác nhận đã thanh toán sau khi đối chiếu sao kê: bắt buộc mã giao dịch ngân hàng (duy nhất toàn hệ thống) và số tiền thực
     * nhận (không thấp hơn tổng đơn). Đơn đã hủy (tiền về muộn) được khôi phục, bắt buộc ghi chú.
     * Cùng transaction: LevelEngine::orderPaid() cộng doanh số cộng dồn, kích hoạt tài khoản ở đơn đầu, xét lên cấp (Step 7).
     * Step 8: ghi hoa hồng giới thiệu (F1) vào ví người giới thiệu. Toàn bộ nằm trong App\Services\OrderPayment::confirm().
     */
    public function confirmPayment(Request $request, Order $order): RedirectResponse
    {
        $request->merge([
            'paid_amount' => is_string($request->input('paid_amount')) ? Money::parse($request->input('paid_amount')) : $request->input('paid_amount'),
            'payment_reference' => is_string($request->input('payment_reference')) ? strtoupper(trim($request->input('payment_reference'))) : $request->input('payment_reference'),
        ]);
        $data = $request->validate([
            'payment_reference' => ['required', 'string', 'max:100', Rule::unique('orders', 'payment_reference')->ignore($order->id),
                Rule::unique('wallet_topups', 'payment_reference'), 'not_regex:/^'.preg_quote(Order::WALLET_REFERENCE_PREFIX, '/').'/'],
            'paid_amount' => ['required', 'integer', 'min:'.$order->total_amount, 'max:100000000000'],
            'payment_note' => [Rule::requiredIf($order->status === Order::STATUS_CANCELLED), 'nullable', 'string', 'max:300'],
        ], [
            'payment_reference.required' => 'Nhập mã giao dịch ngân hàng.',
            'payment_reference.unique' => 'Mã giao dịch này đã dùng để xác nhận đơn khác / lệnh nạp ví.',
            'payment_reference.not_regex' => 'Mã bắt đầu bằng “'.Order::WALLET_REFERENCE_PREFIX.'” dành cho đơn trả bằng ví.',
            'paid_amount.required' => 'Nhập số tiền thực nhận.',
            'paid_amount.integer' => 'Số tiền không hợp lệ.',
            'paid_amount.min' => 'Số tiền thực nhận thấp hơn tổng đơn ('.Money::format($order->total_amount).' đ). Chờ khách chuyển bù hoặc liên hệ khách.',
            'payment_note.required' => 'Đơn đã hủy: ghi chú lý do khôi phục (VD: tiền về sau khi quá hạn).',
        ], ['payment_reference' => 'mã giao dịch', 'paid_amount' => 'số tiền', 'payment_note' => 'ghi chú']);

        $done = OrderPayment::confirm($order, $data, $request->user('web')->id);
        if ($done === false) {
            return back()->with('error', 'Đơn đã được thanh toán hoặc đang ở trạng thái không xác nhận được.');
        }

        $commissions = $done['commissions']->map(fn (Commission $line) => $line->tier.' '.$line->beneficiary->full_name.' '
            .($line->isCredited() ? '+'.Money::format($line->amount).' đ' : 'không nhận'))->implode(', ');

        return back()->with('success', "Đã xác nhận thanh toán đơn {$order->code}."
            .($done['level']['activated'] ? ' Tài khoản thành viên được kích hoạt.' : '')
            .($done['level']['to'] ? ' Thành viên lên cấp '.$done['level']['to']->name.'.' : '')
            .($commissions !== '' ? " Hoa hồng: {$commissions}." : ''));
    }

    /** Khách báo đã chuyển nhưng chưa thấy tiền: trả về "Đơn mới", tính lại hạn thanh toán từ bây giờ. */
    public function rejectPayment(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']],
            ['reason.required' => 'Nhập lý do.', 'reason.min' => 'Lý do quá ngắn (ít nhất 5 ký tự).'], ['reason' => 'lý do']);

        $done = DB::transaction(function () use ($order, $data) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->status !== Order::STATUS_AWAITING) {
                return false;
            }
            $order->forceFill([
                'status' => Order::STATUS_NEW, 'confirm_requested_at' => null,
                'expires_at' => now()->addHours((int) AffiliateSettings::get('payment_expiry_hours')),
            ])->save();
            AuditLog::record('updated', $order, ['old' => ['status' => Order::STATUS_AWAITING], 'new' => ['status' => Order::STATUS_NEW]],
                "Đơn {$order->code}: chưa nhận được tiền, trả về Đơn mới. Lý do: ".trim($data['reason']));

            return true;
        });

        return $done
            ? back()->with('success', "Đã trả đơn {$order->code} về “Đơn mới”, hạn thanh toán tính lại.")
            : back()->with('error', 'Đơn không còn ở trạng thái chờ xác nhận.');
    }

    /** Chuyển sang trạng thái kế tiếp (to phải đúng bước kế tiếp — chống bấm 2 lần / tab cũ). */
    public function status(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', 'string']]);

        $result = DB::transaction(function () use ($order, $data) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $next = $order->nextStatus();
            if ($next === null || $next !== $data['to']) {
                return null;
            }
            $old = $order->status;
            $order->forceFill(['status' => $next, $next === Order::STATUS_PROCESSING ? 'processing_at' : 'completed_at' => now()])->save();
            AuditLog::record('updated', $order, ['old' => ['status' => $old], 'new' => ['status' => $next]],
                'Đơn '.$order->code.': '.Order::labelFor($old, $order->delivery_type).' → '.Order::labelFor($next, $order->delivery_type));

            return $next;
        });

        return $result
            ? back()->with('success', 'Đã chuyển đơn '.$order->code.' sang “'.Order::labelFor($result, $order->delivery_type).'”.')
            : back()->with('error', 'Đơn đã đổi trạng thái trước đó. Vui lòng tải lại trang.');
    }

    /**
     * Link hoá đơn điện tử (order/invoice): dán link file hoá đơn do phần mềm xuất hoá đơn sinh ra. Chỉ đơn đã thanh toán.
     * Để trống = gỡ hoá đơn (đơn về "chưa xuất hoá đơn"). Chỉ nhận http/https — link mở ở tab mới.
     */
    public function invoice(Request $request, Order $order): RedirectResponse
    {
        $request->merge(['invoice_url' => is_string($request->input('invoice_url')) ? trim($request->input('invoice_url')) : $request->input('invoice_url')]);
        $data = $request->validate([
            'invoice_url' => ['nullable', 'string', 'max:1000', 'url:http,https'],
        ], [
            'invoice_url.url' => 'Link hoá đơn không hợp lệ (phải bắt đầu bằng http:// hoặc https://).',
            'invoice_url.max' => 'Link hoá đơn quá dài (tối đa 1000 ký tự).',
        ], ['invoice_url' => 'link hoá đơn']);
        $url = $data['invoice_url'] ?: null;

        $result = DB::transaction(function () use ($order, $url, $request) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! $order->canInvoice()) {
                return 'unpaid';
            }
            $old = $order->invoice_url;
            if ($old === $url) {
                return 'same';
            }
            $order->forceFill([
                'invoice_url' => $url,
                'invoiced_at' => $url ? now() : null,
                'invoiced_by' => $url ? $request->user('web')->id : null,
            ])->save();
            AuditLog::record('updated', $order, ['old' => ['invoice_url' => $old], 'new' => ['invoice_url' => $url]],
                'Đơn '.$order->code.': '.match (true) {
                    $url === null => 'gỡ hoá đơn (link cũ: '.Str::limit($old, 200).').',
                    $old === null => 'xuất hoá đơn — '.Str::limit($url, 200),
                    default => 'cập nhật link hoá đơn — '.Str::limit($url, 200),
                });

            return $url === null ? 'removed' : ($old === null ? 'added' : 'updated');
        });

        return match ($result) {
            'unpaid' => back()->with('error', 'Chỉ nhập hoá đơn cho đơn đã thanh toán.'),
            'same' => back()->with('error', 'Link hoá đơn không thay đổi.'),
            'removed' => back()->with('success', "Đã gỡ hoá đơn của đơn {$order->code}."),
            default => back()->with('success', ($result === 'added' ? 'Đã lưu' : 'Đã cập nhật')." hoá đơn cho đơn {$order->code}."),
        };
    }

    /** Hủy đơn chưa thanh toán (bắt buộc lý do — hiện cho thành viên ở trang đơn). */
    public function cancel(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']],
            ['reason.required' => 'Nhập lý do hủy.', 'reason.min' => 'Lý do quá ngắn (ít nhất 5 ký tự).'], ['reason' => 'lý do']);

        $done = DB::transaction(function () use ($order, $data) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! $order->isCancellable()) {
                return false;
            }
            $old = $order->status;
            $reason = trim($data['reason']);
            $order->forceFill(['status' => Order::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancel_source' => Order::CANCEL_ADMIN, 'cancel_reason' => $reason])->save();
            $order->load('items')->releaseStock();
            AuditLog::record('updated', $order, ['old' => ['status' => $old], 'new' => ['status' => Order::STATUS_CANCELLED]],
                'Hủy đơn '.$order->code.'. Lý do: '.$reason);

            return true;
        });

        return $done
            ? back()->with('success', 'Đã hủy đơn '.$order->code.'.')
            : back()->with('error', 'Chỉ hủy được đơn chưa thanh toán.');
    }
}
