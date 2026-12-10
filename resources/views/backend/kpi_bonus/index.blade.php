@extends('layouts.backend')

@section('title', 'Thưởng KPI')

{{-- Thưởng KPI: bảng các tháng + bảng các năm (mới nhất trước) — trạng thái, doanh số kỳ, số người có nhóm nhỏ, số người /
     tiền thưởng. Kỳ chưa duyệt là số tạm tính trực tiếp. Bấm dòng mở bảng tính chi tiết. --}}
@php
    use App\Services\KpiBonus;
    use App\Support\Money;

    $muted = 'text-[rgba(0,0,0,0.45)]';
    $right = 'style="text-align: right"';
    $tags = ['approved' => ['green', 'Đã duyệt'], 'open' => ['gold', 'Chờ duyệt'], 'current' => ['blue', 'Đang diễn ra (tạm tính)']];
    $tables = [
        ['id' => 'kpi-months', 'title' => 'Thưởng tháng', 'hint' => 'Nhóm nhỏ trong tháng (gồm phần nhánh lớn chuyển sang từ tháng trước) × % theo bảng KPI tháng, cần đủ F1. 100% vào ví rút tiền.', 'rows' => $months],
        ['id' => 'kpi-years', 'title' => 'Thưởng cuối năm', 'hint' => 'Nhóm nhỏ cả năm (cộng doanh số cả năm của từng nhánh, lấy nhánh thấp hơn) × % theo bảng KPI năm. Chia ví rút tiền / ví tái tiêu dùng / thuế TNCN như hoa hồng.', 'rows' => $years],
    ];
@endphp

@section('content')
<div class="mx-auto flex max-w-[1200px] flex-col gap-4">
  <div class="ant-alert ant-alert-info">
    <div class="ant-alert-content"><div class="ant-alert-message">
      Doanh số nhánh = tiền hàng các đơn đã thanh toán của mọi người trong nhánh, cộng dồn từ dưới cùng lên tới vị trí của thành
      viên (không gồm đơn của chính họ); nhóm nhỏ = nhánh thấp hơn. Tiền chỉ vào ví khi kế toán bấm <strong>Duyệt</strong>, duyệt
      được từ ngày 1 của kỳ sau, không có hạn chót.
      @can('affiliate_kpi') Bậc thưởng: <a href="{{ route('backend.affiliate.kpi.index') }}">Affiliate → KPI tháng / năm</a>.@endcan
    </div></div>
  </div>

  @foreach ($tables as $table)
    <div class="ant-card ant-card-bordered product-index" id="{{ $table['id'] }}">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">
        {{ $table['title'] }}<div class="text-xs font-normal whitespace-normal {{ $muted }}">{{ $table['hint'] }}</div>
      </div></div></div>
      <div class="ant-table-wrapper"><div class="ant-table ant-table-small"><div class="ant-table-container"><div class="ant-table-content" style="overflow: auto hidden">
        <table class="product-table" style="table-layout: auto">
          <thead class="ant-table-thead">
            <tr>
              <th class="ant-table-cell">Kỳ</th>
              <th class="ant-table-cell">Trạng thái</th>
              <th class="ant-table-cell max-md:hidden" {!! $right !!}>Doanh số kỳ</th>
              <th class="ant-table-cell max-sm:hidden" {!! $right !!}>Có nhóm nhỏ</th>
              <th class="ant-table-cell" {!! $right !!}>Được thưởng</th>
              <th class="ant-table-cell" {!! $right !!}>Tiền thưởng</th>
            </tr>
          </thead>
          <tbody class="ant-table-tbody">
            @foreach ($table['rows'] as $row)
              @php $href = route('backend.kpi-bonus.show', $row['period']); [$color, $label] = $tags[$row['state']]; @endphp
              <tr class="ant-table-row product-row" data-href="{{ $href }}" data-period="{{ $row['period'] }}">
                <td class="ant-table-cell"><a href="{{ $href }}" class="product-name">{{ KpiBonus::label($row['period']) }}</a></td>
                <td class="ant-table-cell">
                  <span class="ant-tag ant-tag-{{ $color }} m-0">{{ $label }}</span>
                  @if ($row['record'])<div class="text-xs {{ $muted }}">{{ $row['record']->approved_at->format('d/m/Y H:i') }} · {{ $row['record']->approver?->name }}</div>@endif
                </td>
                <td class="ant-table-cell tabular-nums whitespace-nowrap max-md:hidden" {!! $right !!}>{{ Money::format($row['sales_total']) }} đ</td>
                <td class="ant-table-cell tabular-nums max-sm:hidden" {!! $right !!}>{{ $row['small_count'] }} người</td>
                <td class="ant-table-cell tabular-nums" {!! $right !!}>{{ $row['paid_count'] }} người</td>
                <td class="ant-table-cell tabular-nums whitespace-nowrap" {!! $right !!}><strong>{{ Money::format($row['total_amount']) }} đ</strong></td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div></div></div></div>
    </div>
  @endforeach
</div>
@endsection
