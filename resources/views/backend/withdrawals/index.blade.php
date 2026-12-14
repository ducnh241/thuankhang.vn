@extends('layouts.backend')

@section('title', 'Rút tiền')

{{-- Lệnh rút tiền (A13), dựng như danh sách nạp ví: tab trạng thái (mặc định "Chờ duyệt" — lệnh tạo trước nằm trên), ô tìm (mã lệnh /
     mã giao dịch / tên / SĐT / mã giới thiệu), nút Xuất Excel theo tab đang xem (withdrawal/export), bảng, phân trang. --}}
@php
    use App\Http\Controllers\Backend\WithdrawalController;
    use App\Models\Withdrawal;
    use App\Support\Money;

    $muted = 'text-[rgba(0,0,0,0.45)]';
    $count = fn ($n) => number_format((int) $n, 0, ',', '.');
    $url = fn (array $changes = []) => route('backend.withdrawals.index', array_filter([...array_filter($filter), ...$changes], fn ($v) => $v !== null && $v !== ''));
@endphp

@section('actions')
  @can('withdrawal/export')
    {{-- Xuất Excel theo đúng tab + từ khóa đang xem (tab "Chờ chuyển khoản" = danh sách cần chuyển) --}}
    <a href="{{ route('backend.withdrawals.export', array_filter($filter, fn ($v) => $v !== '')) }}" class="ant-btn" id="withdrawal-export" title="Tải file Excel các lệnh đang hiển thị" aria-label="Xuất Excel">{{ ant_icon('download') }}<span class="max-sm:hidden">Xuất Excel</span></a>
  @endcan
@endsection

@section('content')
<div id="withdrawal-list" class="mx-auto max-w-[1200px]" data-list>
  <div class="ant-card ant-card-bordered product-index">
    <div class="product-index-bar">
      <div class="product-views" role="tablist" aria-label="Trạng thái">
        @foreach (WithdrawalController::TABS as $key => $label)
          <a href="{{ $url(['tab' => $key]) }}" role="tab" aria-selected="{{ $filter['tab'] === $key ? 'true' : 'false' }}" @class(['product-view', 'is-active' => $filter['tab'] === $key])>{{ $label }} <span class="product-view-count">{{ $count($counts[$key]) }}</span></a>
        @endforeach
      </div>
    </div>
    <div class="px-4 pt-3 text-sm {{ $muted }}" data-open-total>Đang tạm giữ (chờ duyệt + chờ chuyển khoản): <strong class="tabular-nums text-[rgba(0,0,0,0.85)]">{{ Money::format($openTotal) }} đ</strong></div>

    <div class="product-search">
      <form method="GET" action="{{ route('backend.withdrawals.index') }}" role="search">
        <input type="hidden" name="tab" value="{{ $filter['tab'] }}" />
        <span class="ant-input-affix-wrapper">
          <span class="ant-input-prefix">{{ ant_icon('search') }}</span>
          <input type="text" name="q" value="{{ $filter['q'] }}" class="ant-input" id="withdrawal-search" placeholder="Tìm theo mã lệnh, mã giao dịch, tên, số điện thoại, mã giới thiệu" aria-label="Tìm lệnh rút" />
          @if ($filter['q'] !== '')
            <span class="ant-input-suffix"><a href="{{ $url(['q' => null]) }}" class="ant-input-clear-icon" aria-label="Xóa từ khóa">{{ ant_icon('close-circle') }}</a></span>
          @endif
        </span>
      </form>
    </div>

    <div class="ant-table-wrapper">
      <div class="ant-table ant-table-small">
        <div class="ant-table-container">
          <div class="ant-table-content" style="overflow: auto hidden">
            <table @class(['product-table', 'min-w-0' => $withdrawals->isEmpty()]) style="table-layout: auto">
              <thead class="ant-table-thead">
                <tr>
                  <th class="ant-table-cell">Mã lệnh</th>
                  <th class="ant-table-cell">Thành viên</th>
                  <th class="ant-table-cell max-md:hidden">Tài khoản nhận</th>
                  <th class="ant-table-cell" style="text-align: right">Số tiền</th>
                  <th class="ant-table-cell">Trạng thái</th>
                  <th class="ant-table-cell max-sm:hidden">Tạo lúc</th>
                </tr>
              </thead>
              <tbody class="ant-table-tbody" id="withdrawal-rows">
                @forelse ($withdrawals as $withdrawal)
                  @php $href = route('backend.withdrawals.show', $withdrawal); @endphp
                  <tr data-row-key="{{ $withdrawal->id }}" class="ant-table-row product-row" data-href="{{ $href }}">
                    <td class="ant-table-cell"><a href="{{ $href }}" class="product-name font-mono">{{ $withdrawal->code }}</a>
                      @if ($withdrawal->payment_reference)<div class="text-xs {{ $muted }} font-mono">GD {{ $withdrawal->payment_reference }}</div>@endif
                    </td>
                    <td class="ant-table-cell">
                      {{ $withdrawal->member?->full_name }}
                      <div class="text-xs {{ $muted }} tabular-nums">{{ $withdrawal->member?->phone }} · <span class="font-mono">{{ $withdrawal->member?->referral_code }}</span></div>
                    </td>
                    <td class="ant-table-cell max-md:hidden">
                      {{ $withdrawal->bank_name }} <span class="font-mono tabular-nums">{{ $withdrawal->bank_account_number }}</span>
                      <div class="text-xs {{ $muted }} uppercase">{{ $withdrawal->bank_account_name }}</div>
                    </td>
                    <td class="ant-table-cell tabular-nums whitespace-nowrap" style="text-align: right">{{ Money::format($withdrawal->amount) }} đ</td>
                    <td class="ant-table-cell"><span class="ant-tag ant-tag-{{ Withdrawal::STATUS_COLORS[$withdrawal->status] ?? 'default' }} m-0">{{ $withdrawal->statusLabel() }}</span></td>
                    <td class="ant-table-cell tabular-nums whitespace-nowrap max-sm:hidden">{{ $withdrawal->created_at?->format('d/m/Y H:i') }}</td>
                  </tr>
                @empty
                  <tr class="ant-table-placeholder">
                    <td colspan="6" class="ant-table-cell">
                      <div class="ant-empty ant-empty-normal">
                        <div class="ant-empty-image">{{ ant_icon('wallet', '', 'font-size: 40px; color: rgba(0, 0, 0, 0.25)') }}</div>
                        @if ($filter['q'] !== '')
                          <p class="ant-empty-description"><strong class="block text-[rgba(0,0,0,0.85)]">Không tìm thấy lệnh nào</strong>Thử từ khóa khác hoặc xem tab khác.</p>
                          <div class="ant-empty-footer"><a href="{{ $url(['q' => null]) }}" class="ant-btn"><span>Xóa từ khóa</span></a></div>
                        @elseif ($filter['tab'] === Withdrawal::STATUS_PENDING)
                          <p class="ant-empty-description"><strong class="block text-[rgba(0,0,0,0.85)]">Không có lệnh nào chờ duyệt</strong>Lệnh rút thành viên tạo ở trang Ví sẽ hiện ở đây.</p>
                        @else
                          <p class="ant-empty-description"><strong class="block text-[rgba(0,0,0,0.85)]">Chưa có lệnh nào</strong></p>
                        @endif
                      </div>
                    </td>
                  </tr>
                @endforelse
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    @if ($withdrawals->total())
      <div class="product-index-footer">
        <span class="{{ $muted }}">Hiển thị {{ $count($withdrawals->firstItem()) }}–{{ $count($withdrawals->lastItem()) }} / {{ $count($withdrawals->total()) }} lệnh</span>
        {{ $withdrawals->links('backend.partials.pagination') }}
      </div>
    @endif
  </div>
</div>
@endsection
