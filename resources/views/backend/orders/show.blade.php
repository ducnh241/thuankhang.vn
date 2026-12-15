@extends('layouts.backend')

{{-- Chi tiết đơn (A8): sản phẩm (snapshot lúc đặt) + tiền, thanh toán, nhận hàng, lịch sử; cột phụ: thành viên đặt, xác nhận
     đã thanh toán / chưa nhận được tiền (order/confirm_payment), chuyển Đang giao → Hoàn tất (order/status), hủy đơn chưa
     thanh toán (order/cancel, bắt buộc lý do), link hoá đơn điện tử (order/invoice, đơn đã thanh toán).
     Nhiều form trên trang: lỗi phân biệt bằng trường ẩn _form. --}}
@php
    use App\Models\Order;
    use App\Support\Money;

    $muted = 'text-[rgba(0,0,0,0.45)]';
    $status = $order->displayStatus();
    $next = $order->nextStatus();
    $me = auth()->user();
    $form = old('_form');
    $hasError = fn (string $name, string $field) => $form === $name && $errors->has($field) ? ' ant-form-item-has-error ant-form-item-with-help' : '';
    $fieldError = fn (string $name, string $field) => $form === $name ? ant_form_error($errors->first($field)) : '';
    $old = fn (string $name, string $field, $default = '') => $form === $name && is_string(old($field)) ? old($field) : $default;
    $timeline = array_filter([
        'Đặt hàng' => $order->created_at, 'Hạn thanh toán' => $order->status === Order::STATUS_NEW ? $order->expires_at : null,
        'Khách báo đã chuyển khoản' => $order->confirm_requested_at, 'Xác nhận thanh toán' => $order->paid_at,
        $order->isPickup() ? 'Hàng về VP, chờ khách nhận' : 'Bắt đầu giao' => $order->processing_at, 'Hoàn tất' => $order->completed_at,
        'Hủy' => $order->cancelled_at,
    ]);
@endphp

@section('title', 'Đơn '.$order->code)
@section('inline-errors', '1')

@section('topbar')
  <div class="page-topbar-left">
    <a href="{{ route('backend.orders.index') }}" class="page-topbar-crumb" title="Về danh sách đơn hàng">Đơn hàng</a>
    <span class="page-topbar-sep" aria-hidden="true">/</span>
    <h1 class="page-topbar-title font-mono">{{ $order->code }}</h1>
    <span class="ant-tag ant-tag-{{ Order::STATUS_COLORS[$status] }} m-0" id="order-status">{{ $order->statusLabel() }}</span>
    @if ($order->hasInvoice())<span class="ant-tag ant-tag-cyan m-0 max-sm:hidden" id="order-invoiced">Đã xuất hoá đơn</span>@endif
  </div>
  <div class="page-topbar-right">
    <a href="{{ route('backend.orders.preview', $order) }}" target="_blank" rel="noopener" class="ant-btn" id="order-preview" title="Xem đơn đúng như khách thấy trên website (chỉ xem)">{{ ant_icon('eye') }}<span class="max-sm:hidden">Xem trên website</span></a>
    @if ($order->canExchange() && $me->can('order/exchange'))
      <a href="{{ route('backend.orders.exchange', $order) }}" class="ant-btn ant-btn-primary" id="order-exchange">{{ ant_icon('swap-right') }}<span class="max-sm:hidden">Đổi sản phẩm</span></a>
    @endif
  </div>
@endsection

@section('content')
<div class="mx-auto grid max-w-[1200px] grid-cols-1 items-start gap-4 lg:grid-cols-3">
  <div class="flex min-w-0 flex-col gap-4 lg:col-span-2">
    <div class="ant-card ant-card-bordered" data-card="items">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Sản phẩm</div></div></div>
      <div class="ant-table ant-table-small">
        <div class="ant-table-container"><div class="ant-table-content overflow-x-auto">
          <table style="table-layout: auto">
            <thead class="ant-table-thead">
              <tr>
                <th class="ant-table-cell">Sản phẩm</th>
                <th class="ant-table-cell" style="text-align: right">Đơn giá</th>
                <th class="ant-table-cell" style="text-align: right">SL</th>
                <th class="ant-table-cell" style="text-align: right">Thành tiền</th>
              </tr>
            </thead>
            <tbody class="ant-table-tbody">
              @foreach ($order->items as $item)
                <tr class="ant-table-row">
                  <td class="ant-table-cell">
                    @php $thumb = $item->variant?->image ?? $item->product?->cover; @endphp
                    <div class="flex items-center gap-3">
                      <span class="flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-md border border-[#f0f0f0] bg-white text-[rgba(0,0,0,0.25)]" data-item-thumb>
                        @if ($thumb)<img src="{{ $thumb->url() }}" alt="" loading="lazy" class="size-full object-contain" />@else{{ ant_icon('picture') }}@endif
                      </span>
                      <div class="min-w-0">
                        @if ($item->product && ! $item->product->trashed() && auth()->user()->can('product/edit'))
                          <a href="{{ route('backend.products.edit', $item->product) }}">{{ $item->product_name }}</a>
                        @else
                          {{ $item->product_name }}
                        @endif
                        @if ($item->variant_name)<div class="text-xs" data-item-variant>Phân loại: {{ $item->variant_name }}</div>@endif
                        @if ($item->sku)<div class="text-xs font-mono {{ $muted }}">{{ $item->sku }}</div>@endif
                      </div>
                    </div>
                  </td>
                  <td class="ant-table-cell tabular-nums" style="text-align: right">{{ Money::format($item->unit_price) }} đ</td>
                  <td class="ant-table-cell tabular-nums" style="text-align: right">{{ $item->qty }}</td>
                  <td class="ant-table-cell tabular-nums" style="text-align: right">{{ Money::format($item->line_amount) }} đ</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div></div>
      </div>
      <div class="ant-card-body">
        <dl class="ml-auto grid max-w-xs grid-cols-[1fr_auto] gap-x-6 gap-y-1 m-0 tabular-nums">
          <dt class="{{ $muted }}">Tiền hàng</dt><dd class="m-0 text-right">{{ Money::format($order->goods_amount) }} đ</dd>
          @if ($order->shipping_fee > 0){{-- chỉ đơn cũ (trước 19/11/2026) có thu phí ship; đơn mới giao tận nơi trả ship COD --}}
            <dt class="{{ $muted }}">Phí giao hàng</dt><dd class="m-0 text-right">{{ Money::format($order->shipping_fee) }} đ</dd>
          @endif
          <dt class="font-medium">Tổng thanh toán</dt><dd class="m-0 text-right text-base font-semibold">{{ Money::format($order->total_amount) }} đ</dd>
        </dl>
      </div>
    </div>

    @if ($order->paid_at || $order->status === Order::STATUS_CANCELLED || $order->isOverdue())
      <div class="ant-card ant-card-bordered" data-card="payment">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">{{ $order->paid_at ? 'Thanh toán' : 'Hủy đơn' }}</div></div></div>
        <div class="ant-card-body">
          <dl class="profile-facts m-0">
            @if ($order->paid_at)
              <dt>Hình thức</dt><dd data-payment-method>{{ Order::PAYMENT_METHODS[$order->payment_method] ?? $order->payment_method }}@if ($order->isPaidByWallet()) <span class="text-xs {{ $muted }}">— đã trừ ví tái tiêu dùng của thành viên, không cần đối chiếu sao kê</span>@endif</dd>
              <dt>Mã giao dịch</dt><dd class="font-mono">{{ $order->payment_reference ?? '—' }}</dd>
              <dt>Số tiền thực nhận</dt>
              <dd class="tabular-nums">{{ $order->paid_amount !== null ? Money::format($order->paid_amount).' đ' : '—' }}
                @if ($order->paid_amount > $order->total_amount)<span class="ant-tag ant-tag-gold m-0 ml-1">Thừa {{ Money::format($order->paid_amount - $order->total_amount) }} đ</span>@endif
              </dd>
              <dt>Xác nhận</dt><dd>{{ $order->paid_at->format('d/m/Y H:i') }} · {{ $order->confirmer?->name ?? 'Hệ thống' }}</dd>
              @if ($order->payment_note)<dt>Ghi chú</dt><dd>{{ $order->payment_note }}</dd>@endif
              {{-- Email của thành viên đặt hàng (hồ sơ hiện tại, đơn không lưu email riêng) — để gửi hoá đơn --}}
              <dt>Email người đặt</dt><dd class="break-all" data-member-email>@if ($order->member?->email)<a href="mailto:{{ $order->member->email }}">{{ $order->member->email }}</a>@else<span class="{{ $muted }}">Chưa có email</span>@endif</dd>
            @else
              <dt>Nguồn hủy</dt><dd>{{ Order::CANCEL_SOURCES[$order->isOverdue() ? Order::CANCEL_EXPIRED : $order->cancel_source] ?? '—' }}</dd>
              <dt>Lý do</dt><dd>{{ $order->cancelReasonText() ?: '—' }}</dd>
            @endif
          </dl>
        </div>
      </div>
    @endif

    {{-- Hoa hồng giới thiệu (F1) của đơn (ghi lúc xác nhận thanh toán): người hưởng, cấp + tỉ lệ lúc tính, cơ sở, số tiền.
         Đơn đã được tính lại theo chính sách mới (10/12/2026) thì ghi thêm kết quả cũ để đối chiếu. --}}
    @if ($order->paid_at)
      <div class="ant-card ant-card-bordered" data-card="commissions">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Hoa hồng</div></div></div>
        <div class="ant-card-body">
          @forelse ($order->commissions as $line)
            <div @class(['flex flex-wrap items-baseline gap-x-2 text-sm', 'mt-2' => ! $loop->first]) data-commission="{{ $line->tier }}">
              <span class="ant-tag ant-tag-{{ $line->tier === 'F1' ? 'blue' : 'purple' }} m-0">{{ $line->tier }}</span>
              @canany(['member', 'commission'])<a href="{{ route('backend.members.commissions', $line->beneficiary_id) }}" class="font-medium" title="Mở sổ hoa hồng của người hưởng">{{ $line->beneficiary?->full_name }}</a>@else<span class="font-medium">{{ $line->beneficiary?->full_name }}</span>@endcanany
              <span class="text-[rgba(0,0,0,0.45)]">{{ $line->level_name ?? '—' }} · {{ \App\Models\Commission::percentLabel($line->rate_percent) }} × {{ Money::format($line->base_amount) }} đ</span>
              @if ($line->isCredited())
                <strong class="ml-auto tabular-nums">+{{ Money::format($line->amount) }} đ</strong>
                @if ($line->tax_percent !== null)
                  <span class="w-full text-xs text-[rgba(0,0,0,0.45)] tabular-nums" data-commission-split>Ví rút tiền +{{ Money::format($line->cash_amount) }} đ · tái tiêu dùng +{{ Money::format($line->reconsume_amount) }} đ · thuế TNCN −{{ Money::format($line->tax_amount) }} đ</span>
                @endif
              @else
                <span class="ml-auto"><span class="ant-tag m-0">Không được nhận</span></span>
                <span class="w-full text-xs text-[rgba(0,0,0,0.45)]">{{ $line->skip_reason }}</span>
              @endif
            </div>
          @empty
            <p class="m-0 text-[rgba(0,0,0,0.45)]">{{ $order->commissioned_at ? 'Người mua không có người giới thiệu nên đơn không phát sinh hoa hồng.' : 'Đơn thanh toán trước khi có tính hoa hồng — chưa được tính (tính bù bằng lệnh commissions:backfill).' }}</p>
          @endforelse
          @php $superseded = \App\Models\Commission::withSuperseded()->where('order_id', $order->id)->whereNotNull('superseded_at')->with('beneficiary:id,full_name')->orderBy('revision')->orderBy('tier')->get(); @endphp
          @if ($superseded->isNotEmpty())
            <p class="m-0 mt-3 text-xs text-[rgba(0,0,0,0.45)]" data-commission-superseded>
              Đã tính lại theo chính sách mới ngày {{ $superseded->max('superseded_at')->format('d/m/Y') }}. Trước đó:
              {{ $superseded->map(fn ($c) => $c->tier.' '.$c->beneficiary?->full_name.' '.($c->isCredited() ? '+'.Money::format($c->amount).' đ' : 'không nhận'))->implode(', ') }}.
            </p>
          @endif
          @if ($order->commissions->isNotEmpty())
            @php $first = $order->commissions->first(); @endphp
            <p class="m-0 mt-3 text-xs text-[rgba(0,0,0,0.45)]">Cơ sở = tiền hàng {{ Money::format($first->goods_amount) }} đ − {{ \App\Models\Commission::percentLabel($first->fee_percent) }} phí doanh nghiệp = {{ Money::format($first->base_amount) }} đ (không tính phí giao hàng).</p>
          @endif
        </div>
      </div>
    @endif

    <div class="ant-card ant-card-bordered" data-card="delivery">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Nhận hàng — {{ Order::DELIVERIES[$order->delivery_type] ?? $order->delivery_type }}</div></div></div>
      <div class="ant-card-body">
        <dl class="profile-facts m-0">
          <dt>Người nhận</dt><dd>{{ $order->recipient_name }}</dd>
          <dt>Số điện thoại</dt><dd class="tabular-nums">{{ $order->recipient_phone }}</dd>
          @if ($order->isPickup())
            <dt>Điểm nhận hàng</dt>
            <dd>
              @if ($order->pickupPoint)
                @if (! $order->pickupPoint->trashed() && auth()->user()->can('pickup_point/edit'))
                  <a href="{{ route('backend.pickup-points.edit', $order->pickupPoint) }}">{{ $order->pickupPoint->name }}</a>
                @else
                  {{ $order->pickupPoint->name }}
                @endif
                @if ($order->pickupPoint->trashed())<span class="ant-tag m-0 ml-1">Đã xóa</span>@endif
                <div class="text-xs {{ $muted }}">{{ $order->pickupPoint->address }}, {{ $order->pickupPoint->provinceName() }}</div>
              @else
                —
              @endif
            </dd>
          @else
            <dt>Địa chỉ giao</dt><dd>{{ $order->shippingAddress() }}</dd>
          @endif
          <dt>Ghi chú</dt><dd>{{ $order->note ?: '—' }}</dd>
        </dl>
      </div>
    </div>

    {{-- Lịch sử đổi sản phẩm (tổng tiền không đổi) --}}
    @if ($order->exchanges->isNotEmpty())
      <div class="ant-card ant-card-bordered" data-card="exchanges">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Lịch sử đổi sản phẩm ({{ $order->exchanges->count() }})</div></div></div>
        <div class="ant-card-body flex flex-col gap-4">
          @foreach ($order->exchanges as $ex)
            @php
              $change = $ex->changes();
              $label = fn (array $l) => $l['name'].($l['variant'] ? ' — '.$l['variant'] : '').' × '.$l['qty'].' ('.Money::format($l['line_amount']).' đ)';
            @endphp
            <div @class(['text-sm', 'border-t border-[#f0f0f0] pt-4' => ! $loop->first]) data-exchange="{{ $ex->id }}">
              <div class="flex flex-wrap gap-x-2"><span class="tabular-nums {{ $muted }}">{{ $ex->created_at?->format('d/m/Y H:i') }}</span><span class="font-medium">{{ $ex->actorName() }}</span><span>· Lý do: {{ $ex->reason }}</span></div>
              <div class="mt-2 grid grid-cols-1 gap-3 md:grid-cols-[1fr_auto_1fr] md:items-start">
                <div data-removed><div class="text-xs {{ $muted }}">Bớt / bỏ</div>@forelse ($change['removed'] as $l)<div class="text-[#cf1322]">− {{ $label($l) }}</div>@empty<div class="{{ $muted }}">—</div>@endforelse</div>
                <div class="hidden text-lg {{ $muted }} md:block">→</div>
                <div data-added><div class="text-xs {{ $muted }}">Thêm</div>@forelse ($change['added'] as $l)<div class="font-medium text-[#389e0d]">+ {{ $label($l) }}</div>@empty<div class="{{ $muted }}">—</div>@endforelse</div>
              </div>
              <div class="mt-1 text-xs {{ $muted }} tabular-nums">@if ($change['unchanged'])Giữ nguyên {{ $change['unchanged'] }} sản phẩm khác · @endif Tổng tiền hàng giữ nguyên {{ Money::format($ex->goods_amount) }} đ</div>
            </div>
          @endforeach
        </div>
      </div>
    @endif

    <div class="ant-card ant-card-bordered" data-card="history">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Lịch sử</div></div></div>
      <div class="ant-card-body">
        @php
          // Gộp mốc trạng thái + nhật ký + các lần đổi sản phẩm, mới nhất lên trên. Nhật ký đổi sản phẩm thay bằng bản tóm tắt
          // (chỉ phần thay đổi) lấy từ order_exchanges. Cùng một giây: xếp theo thứ tự ghi (seq), cái ghi sau ở trên, mốc trạng thái dưới cùng.
          $events = collect($timeline)->map(fn ($time, $label) => ['time' => $time, 'actor' => null, 'text' => $label])->values()
              ->map(fn ($e, $i) => [...$e, 'seq' => $i - 100]) // mốc trạng thái theo đúng thứ tự trong $timeline, dưới mọi nhật ký
              ->concat($history->reject(fn ($log) => str_starts_with((string) $log->description, 'Đổi sản phẩm đơn'))
                  ->map(fn ($log) => ['time' => $log->created_at, 'seq' => $log->id, 'actor' => $log->actorName(), 'text' => $log->description ?: $log->actionLabel()]))
              ->concat($order->exchanges->map(fn ($ex) => ['time' => $ex->created_at, 'seq' => PHP_INT_MAX, 'actor' => $ex->actorName(), 'text' => 'Đổi sản phẩm: '.$ex->summary().' · Lý do: '.$ex->reason]))
              ->filter(fn ($e) => $e['time'])->sort(fn ($a, $b) => [$b['time']->getTimestamp(), $b['seq']] <=> [$a['time']->getTimestamp(), $a['seq']])->values();
        @endphp
        @foreach ($events as $event)
          <div @class(['flex flex-wrap gap-x-2 text-sm', 'mt-2' => ! $loop->first]) data-event>
            <span class="tabular-nums {{ $muted }}">{{ $event['time']->format('d/m/Y H:i') }}</span>
            @if ($event['actor'])<span class="font-medium">{{ $event['actor'] }}</span>@endif
            <span>{{ $event['text'] }}</span>
          </div>
        @endforeach
      </div>
    </div>
  </div>

  <div class="flex min-w-0 flex-col gap-4">
    <div class="ant-card ant-card-bordered" data-card="member">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Thành viên đặt</div></div></div>
      <div class="ant-card-body">
        @if ($order->member)
          <div class="font-medium">
            @can('member')
              <a href="{{ route('backend.members.show', $order->member) }}">{{ $order->member->full_name }}</a>
            @else
              {{ $order->member->full_name }}
            @endcan
          </div>
          <div class="text-xs {{ $muted }}"><span class="tabular-nums">{{ $order->member->phone }}</span> · <span class="font-mono">{{ $order->member->referral_code }}</span> · {{ $order->member->level?->name }}</div>
        @endif
      </div>
    </div>

    {{-- Hoá đơn điện tử: link file do phần mềm xuất hoá đơn sinh ra, Kế toán dán vào (order/invoice). Có link = đã xuất hoá đơn. --}}
    @if ($order->canInvoice() || $order->hasInvoice())
      @php $canInvoice = $order->canInvoice() && $me->can('order/invoice'); @endphp
      <div class="ant-card ant-card-bordered" data-card="invoice">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Hoá đơn</div>
          <div class="ant-card-extra">@if ($order->hasInvoice())<span class="ant-tag ant-tag-cyan m-0">Đã xuất</span>@else<span class="ant-tag m-0">Chưa xuất</span>@endif</div>
        </div></div>
        <div class="ant-card-body">
          @if ($order->hasInvoice())
            <a href="{{ $order->invoice_url }}" target="_blank" rel="noopener noreferrer" class="ant-btn ant-btn-block" id="invoice-link" title="{{ $order->invoice_url }}">{{ ant_icon('file-text') }}<span>Mở hoá đơn</span></a>
            <div class="mt-2 text-xs {{ $muted }} break-all" data-invoice-host>{{ parse_url($order->invoice_url, PHP_URL_HOST) }}</div>
            <div class="text-xs {{ $muted }}">Nhập lúc {{ $order->invoiced_at?->format('H:i d/m/Y') }}@if ($order->invoicer) · {{ $order->invoicer->name }}@endif</div>
          @elseif (! $canInvoice)
            <p class="m-0 {{ $muted }}">Chưa xuất hoá đơn.</p>
          @endif
          @if ($canInvoice)
            <form method="POST" action="{{ route('backend.orders.invoice', $order) }}" @class(['ant-form ant-form-vertical', 'mt-4 border-t border-[#f0f0f0] pt-4' => $order->hasInvoice()]) novalidate id="invoice-form">
              @csrf
              @method('PUT')
              <input type="hidden" name="_form" value="invoice" />
              <div class="ant-row ant-form-item{{ $hasError('invoice', 'invoice_url') }}">
                <div class="ant-col ant-form-item-label"><label for="invoice_url" title="Link hoá đơn">{{ $order->hasInvoice() ? 'Sửa link hoá đơn' : 'Link hoá đơn' }}</label></div>
                <div class="ant-col ant-form-item-control">
                  <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                    <input type="url" id="invoice_url" name="invoice_url" value="{{ $old('invoice', 'invoice_url', $order->invoice_url ?? '') }}" maxlength="1000" inputmode="url" autocomplete="off" spellcheck="false" class="ant-input" placeholder="https://… (link file hoá đơn từ phần mềm hoá đơn điện tử)" />
                  </div></div>
                  {{ $fieldError('invoice', 'invoice_url') }}
                </div>
              </div>
              <button type="submit" class="ant-btn {{ $order->hasInvoice() ? '' : 'ant-btn-primary' }}">{{ ant_icon($order->hasInvoice() ? 'edit' : 'check-circle') }}<span>{{ $order->hasInvoice() ? 'Cập nhật hoá đơn' : 'Lưu hoá đơn' }}</span></button>
              @if ($order->hasInvoice())<div class="mt-2 text-xs {{ $muted }}">Xoá trống ô rồi bấm cập nhật để gỡ hoá đơn. Có ghi nhật ký.</div>@endif
            </form>
          @endif
        </div>
      </div>
    @endif

    {{-- Ảnh bill chuyển khoản khách tải lên khi bấm "Tôi đã chuyển khoản" — đối chiếu với sao kê trước khi xác nhận --}}
    @if ($order->hasBill())
      @php $billSrc = route('backend.orders.bill', $order).'?v='.$order->confirm_requested_at?->timestamp; @endphp
      <div class="ant-card ant-card-bordered" data-card="bill">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Ảnh bill chuyển khoản</div></div></div>
        <div class="ant-card-body">
          <a href="{{ $billSrc }}" target="_blank" rel="noopener" class="kyc-photo" style="aspect-ratio: 3 / 4; max-width: 280px" title="Mở ảnh cỡ đầy đủ ở tab mới"><img src="{{ $billSrc }}" alt="Ảnh bill chuyển khoản đơn {{ $order->code }}" loading="lazy" /></a>
          <div class="mt-2 text-xs {{ $muted }}">Khách gửi lúc {{ $order->confirm_requested_at?->format('H:i d/m/Y') }}. Ảnh do khách tự tải lên — vẫn phải đối chiếu với sao kê ngân hàng.</div>
        </div>
      </div>
    @endif

    {{-- Xác nhận thanh toán (Kế toán): đối chiếu sao kê rồi nhập mã giao dịch + số tiền thực nhận --}}
    @if ($order->canConfirmPayment() && $me->can('order/confirm_payment'))
      <div class="ant-card ant-card-bordered" data-card="confirm-payment">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Xác nhận thanh toán</div></div></div>
        <div class="ant-card-body">
          <form method="POST" action="{{ route('backend.orders.confirm-payment', $order) }}" class="ant-form ant-form-vertical" novalidate id="confirm-payment-form">
            @csrf
            <input type="hidden" name="_form" value="confirm" />
            @if ($status === Order::STATUS_CANCELLED)
              <div class="ant-alert ant-alert-warning mb-3"><div class="ant-alert-content"><div class="ant-alert-message">Đơn đã hủy. Chỉ xác nhận khi tiền về muộn — đơn sẽ được khôi phục thành “Đã thanh toán”.</div></div></div>
            @elseif ($status === Order::STATUS_AWAITING)
              <p class="mt-0 mb-3 {{ $muted }}">Khách báo đã chuyển lúc {{ $order->confirm_requested_at?->format('H:i d/m/Y') }}. Đối chiếu sao kê: số tiền {{ Money::format($order->total_amount) }} đ, nội dung <span class="font-mono">{{ $order->code }}</span>.</p>
            @else
              <p class="mt-0 mb-3 {{ $muted }}">Đối chiếu sao kê: số tiền {{ Money::format($order->total_amount) }} đ, nội dung <span class="font-mono">{{ $order->code }}</span>.</p>
            @endif
            <div class="ant-row ant-form-item{{ $hasError('confirm', 'payment_reference') }}">
              <div class="ant-col ant-form-item-label"><label for="payment_reference" class="ant-form-item-required" title="Mã giao dịch">Mã giao dịch ngân hàng</label></div>
              <div class="ant-col ant-form-item-control">
                <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                  <input type="text" id="payment_reference" name="payment_reference" value="{{ $old('confirm', 'payment_reference') }}" maxlength="100" class="ant-input [&:not(:placeholder-shown)]:uppercase" placeholder="VD: FT24315ABC123" />
                </div></div>
                {{ $fieldError('confirm', 'payment_reference') }}
              </div>
            </div>
            <div class="ant-row ant-form-item{{ $hasError('confirm', 'paid_amount') }}">
              <div class="ant-col ant-form-item-label"><label for="paid_amount" class="ant-form-item-required" title="Số tiền thực nhận">Số tiền thực nhận (đ)</label></div>
              <div class="ant-col ant-form-item-control">
                <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                  <input type="text" id="paid_amount" name="paid_amount" inputmode="numeric" value="{{ $old('confirm', 'paid_amount', Money::format($order->total_amount)) }}" class="ant-input tabular-nums" />
                </div></div>
                {{ $fieldError('confirm', 'paid_amount') }}
              </div>
            </div>
            <div class="ant-row ant-form-item{{ $hasError('confirm', 'payment_note') }}">
              <div class="ant-col ant-form-item-label"><label for="payment_note" @class(['ant-form-item-required' => $status === Order::STATUS_CANCELLED]) title="Ghi chú">Ghi chú</label></div>
              <div class="ant-col ant-form-item-control">
                <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                  <textarea id="payment_note" name="payment_note" rows="2" maxlength="300" class="ant-input">{{ $old('confirm', 'payment_note') }}</textarea>
                </div></div>
                {{ $fieldError('confirm', 'payment_note') }}
              </div>
            </div>
            <button type="submit" class="ant-btn ant-btn-primary">{{ ant_icon('check-circle') }}<span>Xác nhận đã thanh toán</span></button>
            <div class="mt-2 text-xs {{ $muted }}">Không hoàn tác được. Mỗi mã giao dịch chỉ dùng cho một đơn.</div>
          </form>

          @if ($status === Order::STATUS_AWAITING)
            <form method="POST" action="{{ route('backend.orders.reject-payment', $order) }}" class="ant-form ant-form-vertical mt-4 border-t border-[#f0f0f0] pt-4" novalidate id="reject-payment-form">
              @csrf
              <input type="hidden" name="_form" value="reject" />
              <p class="mt-0 mb-3 {{ $muted }}">Chưa thấy tiền về: trả đơn về “Đơn mới”, hạn thanh toán tính lại từ bây giờ.</p>
              <div class="ant-row ant-form-item{{ $hasError('reject', 'reason') }}">
                <div class="ant-col ant-form-item-label"><label for="reject_reason" class="ant-form-item-required" title="Lý do">Lý do</label></div>
                <div class="ant-col ant-form-item-control">
                  <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                    <textarea id="reject_reason" name="reason" rows="2" maxlength="300" class="ant-input" placeholder="VD: Sao kê đến 15:00 chưa có giao dịch">{{ $old('reject', 'reason') }}</textarea>
                  </div></div>
                  {{ $fieldError('reject', 'reason') }}
                </div>
              </div>
              <button type="submit" class="ant-btn">{{ ant_icon('reload') }}<span>Chưa nhận được tiền</span></button>
            </form>
          @endif
        </div>
      </div>
    @endif

    @if ($next && $me->can('order/status'))
      <div class="ant-card ant-card-bordered" data-card="status">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Cập nhật trạng thái</div></div></div>
        <div class="ant-card-body">
          <form method="POST" action="{{ route('backend.orders.status', $order) }}" id="status-form">
            @csrf
            <input type="hidden" name="to" value="{{ $next }}" />
            <p class="mt-0 mb-3 {{ $muted }}">
              @if ($next === Order::STATUS_PROCESSING)
                {{ $order->isPickup() ? 'Hàng đã chuyển tới VP: chuyển sang “Chờ nhận tại VP”.' : 'Bắt đầu soạn / giao hàng: chuyển sang “Đang giao”.' }}
              @else
                Khách đã nhận hàng: chuyển sang “Hoàn tất”.
              @endif
            </p>
            <button type="submit" class="ant-btn ant-btn-primary">{{ ant_icon('check-circle') }}<span>Chuyển sang “{{ Order::labelFor($next, $order->delivery_type) }}”</span></button>
          </form>
        </div>
      </div>
    @endif

    @if ($order->isCancellable() && $me->can('order/cancel'))
      <div class="ant-card ant-card-bordered" data-card="cancel">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Hủy đơn</div></div></div>
        <div class="ant-card-body">
          <form method="POST" action="{{ route('backend.orders.cancel', $order) }}" class="ant-form ant-form-vertical" novalidate id="cancel-form">
            @csrf
            <input type="hidden" name="_form" value="cancel" />
            <p class="mt-0 mb-3 {{ $muted }}">Chỉ hủy được đơn chưa thanh toán. Lý do hiện cho thành viên ở trang đơn hàng.</p>
            <div class="ant-row ant-form-item{{ $hasError('cancel', 'reason') }}">
              <div class="ant-col ant-form-item-label"><label for="cancel_reason" class="ant-form-item-required" title="Lý do">Lý do</label></div>
              <div class="ant-col ant-form-item-control">
                <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                  <textarea id="cancel_reason" name="reason" rows="2" maxlength="300" class="ant-input" placeholder="VD: Khách yêu cầu hủy qua hotline">{{ $old('cancel', 'reason') }}</textarea>
                </div></div>
                {{ $fieldError('cancel', 'reason') }}
              </div>
            </div>
            <button type="submit" class="ant-btn ant-btn-dangerous">{{ ant_icon('close-circle') }}<span>Hủy đơn</span></button>
          </form>
        </div>
      </div>
    @endif
  </div>
</div>
@endsection
