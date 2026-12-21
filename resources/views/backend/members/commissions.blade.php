@extends('layouts.backend')

{{-- Sổ hoa hồng của một thành viên (mở từ nút "Xem sổ hoa hồng" ở trang chi tiết) — để quản trị đối chiếu với ví thành viên
     thấy trên website. Mỗi dòng = hoa hồng giới thiệu (F1) của một đơn đã thanh toán: đơn, người mua, cấp + tỉ lệ của người hưởng
     lúc tính, tiền hàng → cơ sở (trừ phí doanh nghiệp) → hoa hồng → chia ví rút tiền / tái tiêu dùng / thuế TNCN. Dòng không được
     nhận (chưa kích hoạt / bị khóa / tỉ lệ 0%) vẫn hiện kèm lý do. Lọc ?status; ?view=superseded = dòng cũ đã tính lại theo
     chính sách mới 10/12/2026 (có cả F2 — đã bỏ): số tiền gạch ngang + ghi "Đã thu hồi" (không còn dòng mới / dòng mới không
     được nhận — tiền đã bị trừ lại khỏi ví lúc tính lại) hoặc "Thay bằng dòng mới …" (ví chỉ điều chỉnh phần chênh lệch). --}}
@php
    use App\Models\Commission;
    use App\Support\Money;

    $muted = 'text-[rgba(0,0,0,0.45)]';
    $count = fn ($n) => number_format((int) $n, 0, ',', '.');
    $url = fn (array $change) => route('backend.members.commissions', [$member, ...array_filter([...$filter, ...$change], fn ($v) => $v !== '' && $v !== null)]);
@endphp

@section('title', 'Sổ hoa hồng - '.$member->full_name)

@section('topbar')
  <div class="page-topbar-left">
    @can('member')
      <a href="{{ route('backend.members.index') }}" class="page-topbar-crumb max-md:hidden" title="Về danh sách thành viên">Thành viên</a>
      <span class="page-topbar-sep max-md:hidden" aria-hidden="true">/</span>
      <a href="{{ route('backend.members.show', $member) }}" class="page-topbar-crumb" title="Về trang chi tiết">{{ $member->full_name }}</a>
    @else
      <span class="page-topbar-crumb">{{ $member->full_name }}</span>
    @endcan
    <span class="page-topbar-sep" aria-hidden="true">/</span>
    <h1 class="page-topbar-title">Sổ hoa hồng</h1>
  </div>
  <div class="page-topbar-right"></div>
@endsection

@section('content')
<div class="mx-auto flex w-full max-w-[1400px] flex-col gap-4">
  <div class="ant-card ant-card-bordered" data-card="wallet-summary">
    {{-- Lưới nằm trong một div riêng: .ant-card-body có ::before / ::after (clearfix) sẽ chiếm ô nếu đặt grid thẳng lên nó --}}
    <div class="ant-card-body"><div class="grid grid-cols-2 gap-x-6 gap-y-4 md:grid-cols-4 xl:grid-cols-7">
      <div>
        <div class="text-xs {{ $muted }}">Ví rút tiền</div>
        <div class="text-xl font-semibold tabular-nums" data-wallet-balance>{{ Money::format($wallet['balance']) }} đ</div>
      </div>
      <div>
        <div class="text-xs {{ $muted }}">Ví tái tiêu dùng</div>
        <div class="text-xl font-semibold tabular-nums" data-wallet-reconsume>{{ Money::format($wallet['reconsume']) }} đ</div>
      </div>
      <div>
        <div class="text-xs {{ $muted }}">Thuế TNCN đã trừ</div>
        <div class="text-xl font-semibold tabular-nums" data-wallet-tax>{{ Money::format($wallet['tax']) }} đ</div>
      </div>
      <div>
        <div class="text-xs {{ $muted }}">Tổng hoa hồng đã nhận</div>
        <div class="text-xl font-semibold tabular-nums" data-wallet-total>{{ Money::format($wallet['total']) }} đ</div>
      </div>
      <div>
        <div class="text-xs {{ $muted }}">Tháng {{ now()->format('m/Y') }}</div>
        <div class="text-xl font-semibold tabular-nums">{{ Money::format($wallet['month']) }} đ</div>
      </div>
    </div></div>
    <div class="border-t border-[#f0f0f0] px-6 py-3 text-xs {{ $muted }}">
      Cấp hiện tại: <strong class="text-[rgba(0,0,0,0.85)]">{{ $member->level?->name ?? '—' }}</strong> ·
      Hoa hồng = floor(cơ sở × tỉ lệ theo cấp của người hưởng lúc đơn được thanh toán). Cơ sở = tiền hàng của đơn (giá bán đã gồm thuế) × (1 − phí doanh nghiệp, hiện {{ Commission::percentLabel($feePercent) }}), không tính phí giao hàng.
      Mỗi khoản hoa hồng chia: ví rút tiền = hoa hồng − tái tiêu dùng − thuế TNCN; ví tái tiêu dùng = floor(hoa hồng × tỉ lệ); thuế TNCN = floor(hoa hồng × thuế) — tỉ lệ ở Tham số chung, lưu theo từng dòng.
      Hoa hồng giới thiệu: đơn của người do thành viên này trực tiếp giới thiệu (F1). Từ 10/12/2026 không còn hoa hồng F2.
    </div>
  </div>

  <div class="ant-card ant-card-bordered" data-card="commission-lines">
    <div class="flex flex-wrap items-center gap-x-6 gap-y-2 px-6 py-3">
      <div class="flex items-center gap-2">
        <span class="{{ $muted }}">Hiển thị:</span>
        <div class="ant-btn-group" role="group" aria-label="Dòng đang hiệu lực hay đã tính lại">
          <a href="{{ $url(['view' => null, 'page' => null]) }}" @class(['ant-btn ant-btn-sm', 'ant-btn-primary' => $filter['view'] === ''])>Đang hiệu lực</a>
          <a href="{{ $url(['view' => 'superseded', 'page' => null]) }}" @class(['ant-btn ant-btn-sm', 'ant-btn-primary' => $filter['view'] === 'superseded']) title="Dòng cũ đã được tính lại theo chính sách mới (giữ để đối chiếu)">Đã tính lại ({{ $count($supersededCount) }})</a>
        </div>
      </div>
      <div class="flex items-center gap-2">
        <span class="{{ $muted }}">Trạng thái:</span>
        <div class="ant-btn-group" role="group" aria-label="Lọc theo trạng thái">
          <a href="{{ $url(['status' => null, 'page' => null]) }}" @class(['ant-btn ant-btn-sm', 'ant-btn-primary' => $filter['status'] === ''])>Tất cả</a>
          @foreach (Commission::STATUSES as $status => $label)
            <a href="{{ $url(['status' => $status, 'page' => null]) }}" @class(['ant-btn ant-btn-sm', 'ant-btn-primary' => $filter['status'] === $status])>{{ $label }}</a>
          @endforeach
        </div>
      </div>
      <span class="ml-auto {{ $muted }}">{{ $count($wallet['lines']) }} dòng đã cộng ví{{ $wallet['skipped'] ? ' · '.$count($wallet['skipped']).' dòng không được nhận' : '' }}</span>
    </div>
    <div class="ant-table ant-table-small">
      <div class="ant-table-container"><div class="ant-table-content overflow-x-auto">
        <table style="table-layout: auto">
          <thead class="ant-table-thead">
            <tr>
              <th class="ant-table-cell">Thời gian</th>
              <th class="ant-table-cell">Đơn</th>
              <th class="ant-table-cell">Người mua</th>
              <th class="ant-table-cell">Tầng</th>
              <th class="ant-table-cell">Cấp lúc tính</th>
              <th class="ant-table-cell" style="text-align: right">Tiền hàng</th>
              <th class="ant-table-cell" style="text-align: right">Cơ sở</th>
              <th class="ant-table-cell" style="text-align: right">Tỉ lệ</th>
              <th class="ant-table-cell" style="text-align: right">Hoa hồng</th>
              <th class="ant-table-cell" style="text-align: right">Ví rút tiền</th>
              <th class="ant-table-cell" style="text-align: right">Ví tái tiêu dùng</th>
              <th class="ant-table-cell" style="text-align: right">Thuế TNCN</th>
            </tr>
          </thead>
          <tbody class="ant-table-tbody" data-commission-rows>
            @forelse ($lines as $line)
              @php
                $old = $line->isSuperseded();
                $replacement = $old ? $replacements->get($line->id) : null;
                $revoked = $old && $line->isCredited() && ! $replacement?->isCredited();
                $strike = $old ? ' line-through text-[rgba(0,0,0,0.45)]' : '';
              @endphp
              <tr class="ant-table-row" data-commission="{{ $line->id }}">
                <td class="ant-table-cell tabular-nums whitespace-nowrap {{ $muted }}">{{ $line->created_at?->format('d/m/Y H:i') }}</td>
                <td class="ant-table-cell whitespace-nowrap">
                  @can('order')<a href="{{ route('backend.orders.show', $line->order) }}" class="font-mono">{{ $line->order?->code }}</a>@else<span class="font-mono">{{ $line->order?->code }}</span>@endcan
                </td>
                <td class="ant-table-cell whitespace-nowrap">@can('member')<a href="{{ route('backend.members.show', $line->buyer_id) }}">{{ $line->buyer?->full_name }}</a>@else{{ $line->buyer?->full_name }}@endcan</td>
                <td class="ant-table-cell whitespace-nowrap"><span class="ant-tag ant-tag-{{ $line->tier === 'F1' ? 'blue' : 'purple' }} m-0" title="{{ $line->tierLabel() }}">{{ $line->tier }}</span>@if ($line->isSuperseded())<div class="text-xs {{ $muted }}" data-superseded>Đã tính lại {{ $line->superseded_at->format('d/m/Y') }}</div>@endif</td>
                <td class="ant-table-cell whitespace-nowrap">{{ $line->level_name ?? '—' }}</td>
                <td class="ant-table-cell tabular-nums whitespace-nowrap" style="text-align: right">{{ Money::format($line->goods_amount) }} đ</td>
                <td class="ant-table-cell tabular-nums whitespace-nowrap" style="text-align: right" title="Tiền hàng − {{ Commission::percentLabel($line->fee_percent) }} phí doanh nghiệp">{{ Money::format($line->base_amount) }} đ</td>
                <td class="ant-table-cell tabular-nums" style="text-align: right">{{ Commission::percentLabel($line->rate_percent) }}</td>
                @if ($line->isCredited())
                  <td class="ant-table-cell tabular-nums whitespace-nowrap" style="text-align: right">
                    <span class="font-semibold{{ $strike }}">{{ Money::format($line->amount) }} đ</span>
                    @if ($revoked)
                      <div class="mt-1" data-revoked><span class="ant-tag ant-tag-red m-0" title="Tiền dòng này đã bị trừ lại khỏi ví khi tính lại ngày {{ $line->superseded_at->format('d/m/Y') }}">Đã thu hồi {{ $line->superseded_at->format('d/m') }}</span></div>
                    @elseif ($old && $replacement)
                      <div class="mt-1 text-xs {{ $muted }}" data-replaced>Thay bằng dòng mới: <strong class="text-[rgba(0,0,0,0.85)]">{{ Money::format($replacement->amount) }} đ</strong>@if ($replacement->amount === $line->amount) (không đổi)@endif</div>
                    @endif
                  </td>
                  @if ($line->tax_percent !== null)
                    <td class="ant-table-cell tabular-nums whitespace-nowrap" style="text-align: right" data-line-cash><span class="{{ $strike }}">+{{ Money::format($line->cash_amount) }} đ</span>@if ($revoked && $line->cash_amount)<div class="text-xs text-[#cf1322]" data-revoked-cash>−{{ Money::format($line->cash_amount) }} đ thu hồi</div>@else<div class="text-xs {{ $muted }}">{{ Commission::percentLabel($line->cashPercent()) }}</div>@endif</td>
                    <td class="ant-table-cell tabular-nums whitespace-nowrap" style="text-align: right" data-line-reconsume><span class="{{ $strike }}">+{{ Money::format($line->reconsume_amount) }} đ</span>@if ($revoked && $line->reconsume_amount)<div class="text-xs text-[#cf1322]" data-revoked-reconsume>−{{ Money::format($line->reconsume_amount) }} đ thu hồi</div>@else<div class="text-xs {{ $muted }}">{{ Commission::percentLabel($line->reconsume_percent) }}</div>@endif</td>
                    <td class="ant-table-cell tabular-nums whitespace-nowrap" style="text-align: right" data-line-tax><span class="{{ $strike }}">−{{ Money::format($line->tax_amount) }} đ</span><div class="text-xs {{ $muted }}">{{ Commission::percentLabel($line->tax_percent) }}</div></td>
                  @else
                    <td class="ant-table-cell {{ $muted }}" colspan="3" style="text-align: right">Chưa chia ví</td>
                  @endif
                @else
                  <td class="ant-table-cell whitespace-nowrap" colspan="4" style="text-align: right">
                    <span class="ant-tag m-0">Không được nhận</span>
                    <div class="text-xs {{ $muted }}">{{ $line->skip_reason }}</div>
                    @if ($old && $replacement?->isCredited())
                      <div class="mt-1" data-replaced><span class="ant-tag ant-tag-green m-0">Tính lại {{ $line->superseded_at->format('d/m') }}: được nhận {{ Money::format($replacement->amount) }} đ ({{ $replacement->level_name ?? '—' }} · {{ Commission::percentLabel($replacement->rate_percent) }})</span></div>
                    @elseif ($old && $replacement)
                      <div class="mt-1 text-xs {{ $muted }}" data-replaced>Tính lại {{ $line->superseded_at->format('d/m') }}: vẫn không được nhận</div>
                    @endif
                  </td>
                @endif
              </tr>
            @empty
              <tr class="ant-table-placeholder">
                <td colspan="12" class="ant-table-cell">
                  <div class="ant-empty ant-empty-normal">
                    <div class="ant-empty-image">{{ ant_icon('wallet', '', 'font-size: 40px; color: rgba(0, 0, 0, 0.25)') }}</div>
                    @if ($filter['view'] !== '' || $filter['status'] !== '')
                      <p class="ant-empty-description"><strong class="block text-[rgba(0,0,0,0.85)]">Không có dòng nào khớp bộ lọc</strong></p>
                      <div class="ant-empty-footer"><a href="{{ route('backend.members.commissions', $member) }}" class="ant-btn"><span>Bỏ lọc</span></a></div>
                    @else
                      <p class="ant-empty-description"><strong class="block text-[rgba(0,0,0,0.85)]">Chưa có hoa hồng nào</strong>Hoa hồng được ghi khi đơn của người do thành viên này giới thiệu (F1) được xác nhận thanh toán.</p>
                    @endif
                  </div>
                </td>
              </tr>
            @endforelse
          </tbody>
        </table>
      </div></div>
    </div>
    @if ($lines->total())
      <div class="product-index-footer">
        <span class="{{ $muted }}">Hiển thị {{ $count($lines->firstItem()) }}–{{ $count($lines->lastItem()) }} / {{ $count($lines->total()) }} dòng</span>
        {{ $lines->links('backend.partials.pagination') }}
      </div>
    @endif
  </div>
</div>
@endsection
