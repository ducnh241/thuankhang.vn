@extends('layouts.backend')

{{-- Bảng thưởng KPI một tháng / một năm để kế toán đối soát: trạng thái + nút Duyệt (từ ngày 1 kỳ sau), tổng, bậc thưởng đang
     dùng, cách tính chung; mỗi người có nhóm nhỏ: hai nhánh (chuyển sang + mới = tổng), nhóm nhỏ, F1, bậc, thưởng, phần chuyển
     sang kỳ sau — bấm "Cách tính" mở chi tiết: ai trong từng nhánh góp bao nhiêu, công thức từng bước. Người chỉ có doanh số
     một nhánh (nhóm nhỏ 0) xếp riêng ở cuối. Kỳ đã duyệt: ảnh chụp lúc duyệt. --}}
@php
    use App\Models\KpiBonusPeriod;
    use App\Models\WalletTransaction;
    use App\Services\BinaryTree;
    use App\Services\KpiBonus;
    use App\Support\Money;

    $muted = 'text-[rgba(0,0,0,0.45)]';
    $right = 'style="text-align: right"';
    $money = fn ($v) => Money::format((int) $v).' đ';
    $pct = fn ($v) => KpiBonus::percentLabel($v === null ? null : (string) $v);
    $isYear = $type === KpiBonusPeriod::TYPE_YEAR;
    $label = KpiBonus::label($period);
    $next = $isYear ? 'năm sau' : 'tháng sau';
    [$start, $end] = [$sheet['start'], $sheet['end']];
    $tags = ['approved' => ['green', 'Đã duyệt'], 'open' => ['gold', 'Chờ duyệt'], 'current' => ['blue', 'Đang diễn ra — tạm tính']];
    [$tagColor, $tagLabel] = $tags[$state];
    $canApprove = auth()->user()->can('kpi_bonus/approve');
    $statusColors = [
        KpiBonus::STATUS_PAID => 'green', KpiBonus::STATUS_NO_TIER => 'default', KpiBonus::STATUS_F1_SHORT => 'orange',
        KpiBonus::STATUS_INACTIVE => 'default', KpiBonus::STATUS_LOCKED => 'red',
    ];
    $tierOf = function (int $amount) use ($sheet) {
        foreach (array_reverse($sheet['tiers']) as $tier) {
            if ($amount > 0 && $amount >= $tier['min'] && ($tier['max'] === null || $amount < $tier['max'])) {
                return $tier;
            }
        }

        return null;
    };
    $range = fn (array $t) => $t['max'] === null ? 'từ '.$money($t['min']) : 'từ '.$money($t['min']).' đến dưới '.$money($t['max']);
    $person = fn ($m) => $m ? e($m->full_name).' <span class="font-mono text-xs '.$muted.'">'.e($m->referral_code).'</span>' : '<span class="'.$muted.'">—</span>';
@endphp

@section('title', 'Thưởng KPI — '.$label)

@section('topbar')
  <div class="page-topbar-left">
    <a href="{{ route('backend.kpi-bonus.index') }}" class="page-topbar-crumb" title="Về danh sách kỳ">Thưởng KPI</a>
    <span class="page-topbar-sep" aria-hidden="true">/</span>
    <h1 class="page-topbar-title">{{ $isYear ? 'Thưởng cuối năm '.$period : 'Thưởng '.mb_strtolower($label) }}</h1>
    <span class="ant-tag ant-tag-{{ $tagColor }} m-0" id="kpi-bonus-state">{{ $tagLabel }}</span>
  </div>
  <div class="page-topbar-right"></div>
@endsection

@section('content')
<div class="mx-auto flex max-w-[1400px] flex-col gap-4">
  {{-- Trạng thái + duyệt --}}
  <div class="ant-card ant-card-bordered" data-card="status">
    <div class="ant-card-body flex flex-col gap-3">
      @if ($state === 'approved')
        <div class="ant-alert ant-alert-success"><div class="ant-alert-content"><div class="ant-alert-message">
          Đã duyệt lúc <strong>{{ $record->approved_at->format('H:i d/m/Y') }}</strong> bởi <strong>{{ $record->approver?->name ?? '—' }}</strong>:
          đã cộng {{ $money($record->total_amount) }} cho {{ $record->paid_count }} người. Bảng dưới là số liệu lúc duyệt.
        </div></div></div>
      @elseif ($state === 'open')
        <div class="ant-alert ant-alert-warning"><div class="ant-alert-content"><div class="ant-alert-message">
          Chờ duyệt — {{ mb_strtolower($label) }} đã kết thúc. Số liệu tính trực tiếp từ đơn hàng và cây nhị phân hiện tại; đối soát xong bấm Duyệt để cộng ví (không có hạn chót).
        </div></div></div>
      @else
        <div class="ant-alert ant-alert-info"><div class="ant-alert-content"><div class="ant-alert-message">
          Kỳ đang diễn ra — số liệu <strong>tạm tính</strong> tới thời điểm này, còn thay đổi khi có đơn mới. Duyệt được từ {{ $end->format('d/m/Y') }}.
        </div></div></div>
      @endif

      <dl @class(['m-0 grid grid-cols-2 gap-x-6 gap-y-3', 'md:grid-cols-4' => ! $isYear, 'md:grid-cols-6' => $isYear]) data-summary>
        <div><dt class="text-xs {{ $muted }}">Doanh số toàn hệ thống trong kỳ</dt><dd class="m-0 text-lg font-semibold tabular-nums">{{ $money($sheet['sales_total']) }}</dd></div>
        <div><dt class="text-xs {{ $muted }}">Người có nhóm nhỏ</dt><dd class="m-0 text-lg font-semibold tabular-nums">{{ $main->count() }}</dd></div>
        <div><dt class="text-xs {{ $muted }}">{{ $state === 'approved' ? 'Đã thưởng' : 'Được thưởng' }}</dt><dd class="m-0 text-lg font-semibold tabular-nums" data-paid-count>{{ $sheet['paid_count'] }} người</dd></div>
        <div><dt class="text-xs {{ $muted }}">Tổng tiền thưởng</dt><dd class="m-0 text-lg font-semibold tabular-nums text-[#389e0d]" data-total>{{ $money($sheet['total_amount']) }}</dd></div>
        @if ($isYear)
          <div><dt class="text-xs {{ $muted }}">Vào ví rút tiền / tái tiêu dùng</dt><dd class="m-0 text-lg font-semibold tabular-nums">{{ $money($sheet['cash_total']) }} / {{ $money($sheet['reconsume_total']) }}</dd></div>
          <div><dt class="text-xs {{ $muted }}">Thuế TNCN khấu trừ</dt><dd class="m-0 text-lg font-semibold tabular-nums">{{ $money($sheet['tax_total']) }}</dd></div>
        @endif
      </dl>
      <div class="text-xs {{ $muted }}">
        Kỳ tính: {{ $start->format('d/m/Y') }} – {{ $end->copy()->subDay()->format('d/m/Y') }}, theo thời điểm đơn được xác nhận thanh toán.
        {{ $isYear ? 'Thưởng chia như hoa hồng: '.($sheet['split']['cash_percent'] ?? '70').'% ví rút tiền · '.$pct($sheet['split']['reconsume_percent'] ?? null).' ví tái tiêu dùng · '.$pct($sheet['split']['tax_percent'] ?? null).' thuế TNCN.' : 'Thưởng tháng vào 100% ví rút tiền, không trừ thuế.' }}
      </div>

      @if ($state === 'open' && $canApprove)
        <form method="POST" action="{{ route('backend.kpi-bonus.approve', $period) }}" id="approve-form" class="flex flex-wrap items-center gap-3 border-t border-[#f0f0f0] pt-3"
          onsubmit="return confirm('Duyệt {{ $isYear ? 'thưởng cuối năm '.$period : 'thưởng '.mb_strtolower($label) }}: cộng {{ $money($sheet['total_amount']) }} cho {{ $sheet['paid_count'] }} người. Không hoàn tác được. Tiếp tục?')">
          @csrf
          <input type="hidden" name="fingerprint" value="{{ $sheet['fingerprint'] }}" />
          <button type="submit" class="ant-btn ant-btn-primary">{{ ant_icon('check-circle') }}<span>Duyệt và cộng ví</span></button>
          <span class="text-xs {{ $muted }}">Không hoàn tác được. Nếu số liệu thay đổi sau khi mở trang (đơn mới, khóa / mở tài khoản, đổi bậc KPI…), hệ thống từ chối và yêu cầu tải lại trang.</span>
        </form>
      @endif

      <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1 border-t border-[#f0f0f0] pt-3 text-xs {{ $muted }}" data-approvers>
        @unless ($canApprove)
          <span class="ant-tag m-0" data-view-only>Chỉ xem</span>
          <span>Bạn chỉ có quyền xem bảng thưởng. Tiền chỉ được cộng vào ví khi người có quyền duyệt bấm Duyệt.</span>
        @endunless
        <span>Người có quyền duyệt:
          @forelse ($approvers as $approver)
            <strong class="text-[rgba(0,0,0,0.85)]">{{ $approver->name }}</strong> ({{ $approver->group?->name }})@if (! $loop->last), @endif
          @empty
            <strong class="text-[#cf1322]">chưa có ai</strong> — vào Nhóm quyền, tick "Duyệt bảng thưởng, cộng ví" cho nhóm phụ trách.
          @endforelse
        </span>
      </div>
    </div>
  </div>

  {{-- Cách tính + bậc --}}
  <div class="ant-card ant-card-bordered" data-card="rules">
    <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Cách tính</div></div></div>
    <div class="ant-card-body grid gap-6 lg:grid-cols-[3fr_2fr]">
      <ol class="m-0 flex flex-col gap-1.5 pl-5">
        <li><strong>Doanh số một nhánh</strong> = tiền hàng (nguyên giá, không trừ phí, không gồm ship) các đơn đã thanh toán trong kỳ của
          <em>mọi người</em> trong nhánh đó — cộng dồn từ người dưới cùng lên tới vị trí của thành viên. Đơn của chính thành viên không tính.</li>
        @if ($isYear)
          <li>Cộng doanh số <strong>cả năm</strong> (01/01 – 31/12) của Nhánh A và Nhánh B. <strong>Nhóm nhỏ</strong> = nhánh thấp hơn — tính một lần, không chuyển sang năm sau.</li>
          <li>Nhóm nhỏ rơi vào bậc nào thì thưởng = <strong>% của bậc × toàn bộ nhóm nhỏ</strong> (không lũy tiến). Không cần F1 tối thiểu.</li>
          <li>Thưởng chia như hoa hồng: ví rút tiền / ví tái tiêu dùng / thuế TNCN khấu trừ.</li>
        @else
          <li>Mỗi nhánh = <strong>phần chuyển sang từ tháng trước + doanh số mới trong tháng</strong>. <strong>Nhóm nhỏ</strong> = nhánh thấp hơn.</li>
          <li>Nhóm nhỏ rơi vào bậc nào thì thưởng = <strong>% của bậc × toàn bộ nhóm nhỏ</strong> (không lũy tiến), cần đủ số F1 đã kích hoạt (trước khi hết tháng) của bậc đó.</li>
          <li><strong>Sang tháng sau</strong>: nhánh nhỏ về 0, nhánh lớn giữ phần chênh lệch (lớn − nhỏ). Tháng không đạt bậc cũng đối trừ như vậy.</li>
          <li>Thưởng tháng vào 100% ví rút tiền.</li>
        @endif
        <li>Người nhận phải đã kích hoạt trước khi hết kỳ và không bị khóa. Làm tròn xuống tới đồng.</li>
      </ol>
      <div>
        <div class="mb-2 font-medium">Bậc thưởng {{ $isYear ? 'cuối năm' : 'tháng' }}{{ $state === 'approved' ? ' (lúc duyệt)' : '' }}</div>
        <div class="ant-table ant-table-small"><div class="ant-table-container"><div class="ant-table-content">
          <table style="table-layout: auto" data-tiers>
            <thead class="ant-table-thead"><tr>
              <th class="ant-table-cell">Nhóm nhỏ</th><th class="ant-table-cell" {!! $right !!}>Thưởng</th>
              @unless ($isYear)<th class="ant-table-cell" {!! $right !!}>F1 tối thiểu</th>@endunless
            </tr></thead>
            <tbody class="ant-table-tbody">
              @forelse ($sheet['tiers'] as $tier)
                <tr class="ant-table-row">
                  <td class="ant-table-cell tabular-nums">{{ $range($tier) }}</td>
                  <td class="ant-table-cell tabular-nums" {!! $right !!}>{{ $pct($tier['rate']) }}</td>
                  @unless ($isYear)<td class="ant-table-cell tabular-nums" {!! $right !!}>{{ $tier['min_f1'] }}</td>@endunless
                </tr>
              @empty
                <tr><td colspan="3" class="ant-table-cell {{ $muted }}">Chưa cấu hình bậc nào.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div></div></div>
      </div>
    </div>
  </div>

  {{-- Bảng thưởng --}}
  <div class="ant-card ant-card-bordered" data-card="rows">
    <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">
      Thành viên có nhóm nhỏ ({{ $main->count() }})
      <div class="text-xs font-normal whitespace-normal {{ $muted }}">Bấm "Cách tính" ở từng dòng để xem ai trong nhánh góp bao nhiêu và công thức từng bước.</div>
    </div></div></div>
    @if ($main->isEmpty())
      <div class="ant-card-body {{ $muted }}">Chưa có ai có doanh số ở cả hai nhánh trong kỳ này.</div>
    @else
      <div class="ant-table ant-table-small"><div class="ant-table-container"><div class="ant-table-content overflow-x-auto">
        <table style="table-layout: auto" data-bonus-rows>
          <thead class="ant-table-thead"><tr>
            <th class="ant-table-cell">Thành viên</th>
            <th class="ant-table-cell" {!! $right !!}>Nhánh A</th>
            <th class="ant-table-cell" {!! $right !!}>Nhánh B</th>
            <th class="ant-table-cell" {!! $right !!}>Nhóm nhỏ</th>
            @unless ($isYear)<th class="ant-table-cell" {!! $right !!}>F1</th>@endunless
            <th class="ant-table-cell" {!! $right !!}>Bậc</th>
            <th class="ant-table-cell" {!! $right !!}>Thưởng</th>
            @unless ($isYear)<th class="ant-table-cell" {!! $right !!}>Chuyển sang {{ $next }}</th>@endunless
            <th class="ant-table-cell">Kết quả</th>
            <th class="ant-table-cell"></th>
          </tr></thead>
          @foreach ($main as $r)
            @php
              $tier = $tierOf($r['small']);
              $legs = $breakdown[$r['member_id']] ?? [];
              $cols = $isYear ? 8 : 10;
            @endphp
            <tbody class="ant-table-tbody" data-member="{{ $r['member_id'] }}">
              <tr class="ant-table-row">
                <td class="ant-table-cell">
                  @can('member')<a href="{{ route('backend.members.show', $r['member_id']) }}" class="font-medium">{{ $r['member']?->full_name }}</a>@else<span class="font-medium">{{ $r['member']?->full_name }}</span>@endcan
                  <div class="text-xs {{ $muted }}"><span class="font-mono">{{ $r['member']?->referral_code }}</span> · {{ $r['member']?->level?->name }}</div>
                </td>
                @foreach ([BinaryTree::LEFT, BinaryTree::RIGHT] as $side)
                  <td class="ant-table-cell tabular-nums whitespace-nowrap" {!! $right !!}>
                    <span @class(['font-semibold' => $r['small_side'] === $side && $r['small'] > 0])>{{ $money($r['total'][$side]) }}</span>
                    @if (! $isYear && $r['carry_in'][$side] > 0)<div class="text-xs {{ $muted }}">{{ $money($r['carry_in'][$side]) }} chuyển sang + {{ $money($r['new'][$side]) }}</div>@endif
                  </td>
                @endforeach
                <td class="ant-table-cell tabular-nums whitespace-nowrap" {!! $right !!}><strong>{{ $money($r['small']) }}</strong><div class="text-xs {{ $muted }}">{{ BinaryTree::SIDES[$r['small_side']] ?? '' }}</div></td>
                @unless ($isYear)
                  <td class="ant-table-cell tabular-nums whitespace-nowrap" {!! $right !!}>
                    <span @class(['text-[#d46b08]' => $r['required_f1'] !== null && $r['f1_count'] < $r['required_f1']])>{{ $r['f1_count'] }}</span>@if ($r['required_f1'] !== null)<span class="{{ $muted }}"> / {{ $r['required_f1'] }}</span>@endif
                  </td>
                @endunless
                <td class="ant-table-cell tabular-nums" {!! $right !!}>{{ $r['rate'] === null ? '—' : $pct($r['rate']) }}</td>
                <td class="ant-table-cell tabular-nums whitespace-nowrap" {!! $right !!}>
                  <strong @class(['text-[#389e0d]' => $r['amount'] > 0])>{{ $money($r['amount']) }}</strong>
                  @if ($isYear && $r['amount'] > 0)<div class="text-xs {{ $muted }}">ví rút {{ $money($r['cash']) }} · TTD {{ $money($r['reconsume']) }}</div>@endif
                </td>
                @unless ($isYear)
                  <td class="ant-table-cell tabular-nums whitespace-nowrap text-xs" {!! $right !!}>
                    @if ($r['carry_out']['L'] + $r['carry_out']['R'] === 0)<span class="{{ $muted }}">—</span>@else{{ $r['carry_out']['L'] > 0 ? 'A '.$money($r['carry_out']['L']) : 'B '.$money($r['carry_out']['R']) }}@endif
                  </td>
                @endunless
                <td class="ant-table-cell">
                  <span class="ant-tag ant-tag-{{ $statusColors[$r['status']] ?? 'default' }} m-0">{{ KpiBonus::STATUSES[$r['status']] ?? $r['status'] }}</span>
                  @if ($r['note'])<div class="text-xs {{ $muted }} max-w-[240px]">{{ $r['note'] }}</div>@endif
                </td>
                <td class="ant-table-cell"><button type="button" class="ant-btn ant-btn-link ant-btn-sm px-0" data-calc-toggle onclick="this.closest('tbody').querySelector('[data-calc]').hidden ^= true">Cách tính</button></td>
              </tr>
              <tr class="ant-table-row" data-calc hidden>
                <td class="ant-table-cell bg-[#fafafa]" colspan="{{ $cols }}">
                  <div class="grid gap-4 py-2 md:grid-cols-2">
                    @foreach ([BinaryTree::LEFT, BinaryTree::RIGHT] as $side)
                      @php $leg = $legs[$side] ?? ['head' => null, 'rows' => [], 'more' => 0]; @endphp
                      <div data-leg="{{ $side }}">
                        <div class="mb-1 font-medium">{{ BinaryTree::SIDES[$side] }} <span class="text-xs font-normal {{ $muted }}">— đứng đầu nhánh: {!! $person($leg['head']) !!}</span></div>
                        <dl class="m-0 grid grid-cols-[1fr_auto] gap-x-4 gap-y-0.5 tabular-nums">
                          @unless ($isYear)<dt>Chuyển sang từ tháng trước</dt><dd class="m-0 text-right">{{ $money($r['carry_in'][$side]) }}</dd>@endunless
                          <dt>Doanh số {{ $isYear ? 'cả năm' : 'mới trong tháng' }} của cả nhánh</dt><dd class="m-0 text-right">{{ $money($r['new'][$side]) }}</dd>
                        </dl>
                        @if ($leg['rows'] !== [])
                          <table class="mt-1 w-full text-xs tabular-nums" data-contributors>
                            <thead><tr class="{{ $muted }}"><th class="py-0.5 text-left font-normal">Tầng</th><th class="py-0.5 text-left font-normal">Người mua trong nhánh</th><th class="py-0.5 text-right font-normal">Tiền hàng</th></tr></thead>
                            <tbody>
                              @foreach ($leg['rows'] as $c)
                                <tr><td class="py-0.5">{{ $c['depth'] }}</td><td class="py-0.5">{!! $person($c['member']) !!}@if ($c['member']?->level) <span class="{{ $muted }}">· {{ $c['member']->level->name }}</span>@endif</td><td class="py-0.5 text-right">{{ $money($c['amount']) }}</td></tr>
                              @endforeach
                              @if ($leg['more'] > 0)<tr><td colspan="3" class="py-0.5 {{ $muted }}">… và {{ $leg['more'] }} người khác</td></tr>@endif
                            </tbody>
                          </table>
                        @elseif ($r['new'][$side] === 0)
                          <div class="text-xs {{ $muted }}">Không ai trong nhánh có đơn trong kỳ.</div>
                        @endif
                        <div class="mt-1 flex justify-between border-t border-[#f0f0f0] pt-1 font-medium tabular-nums"><span>Tổng {{ BinaryTree::SIDES[$side] }}</span><span>{{ $money($r['total'][$side]) }}</span></div>
                      </div>
                    @endforeach
                  </div>
                  <ol class="m-0 mb-2 flex flex-col gap-0.5 pl-5 tabular-nums" data-steps>
                    <li>Nhóm nhỏ = min({{ $money($r['total']['L']) }}, {{ $money($r['total']['R']) }}) = <strong>{{ $money($r['small']) }}</strong> ({{ BinaryTree::SIDES[$r['small_side']] ?? '—' }})</li>
                    <li>Bậc: @if ($tier) nhóm nhỏ {{ $range($tier) }} → <strong>{{ $pct($tier['rate']) }}</strong>@else chưa tới bậc thấp nhất{{ $sheet['tiers'] ? ' ('.$money($sheet['tiers'][0]['min']).')' : '' }} → không thưởng @endif</li>
                    @if (! $isYear && $tier)
                      <li>F1 đã kích hoạt trước khi hết tháng: {{ $r['f1_count'] }} / cần {{ $tier['min_f1'] }} → {!! $r['f1_count'] >= $tier['min_f1'] ? '<span class="text-[#389e0d]">đạt</span>' : '<span class="text-[#d46b08]">chưa đạt</span>' !!}</li>
                    @endif
                    @if ($r['status'] === KpiBonus::STATUS_PAID)
                      <li>Thưởng = {{ $money($r['small']) }} × {{ $pct($r['rate']) }} = <strong class="text-[#389e0d]">{{ $money($r['amount']) }}</strong>
                        @if ($isYear) → ví rút tiền {{ $money($r['cash']) }} · ví tái tiêu dùng {{ $money($r['reconsume']) }} · thuế TNCN {{ $money($r['tax']) }}@else → 100% ví rút tiền @endif</li>
                    @else
                      <li>Thưởng = 0 đ — {{ $r['note'] ?? KpiBonus::STATUSES[$r['status']] }}</li>
                    @endif
                    @unless ($isYear)
                      <li>Chuyển sang tháng sau: Nhánh A {{ $money($r['total']['L']) }} − {{ $money($r['small']) }} = {{ $money($r['carry_out']['L']) }} · Nhánh B {{ $money($r['total']['R']) }} − {{ $money($r['small']) }} = {{ $money($r['carry_out']['R']) }}</li>
                    @endunless
                    @foreach ($r['transactions'] ?? [] as $tx)
                      <li class="{{ $muted }}">Đã cộng {{ $money($tx->amount) }} vào {{ WalletTransaction::WALLETS[$tx->wallet] ?? $tx->wallet }} — số dư sau: {{ $money($tx->balance_after) }}</li>
                    @endforeach
                  </ol>
                </td>
              </tr>
            </tbody>
          @endforeach
        </table>
      </div></div></div>
    @endif
  </div>

  @if ($oneLeg->isNotEmpty())
    <details class="ant-card ant-card-bordered" data-card="one-leg">
      <summary class="cursor-pointer px-6 py-4 font-medium">
        Chỉ có doanh số ở một nhánh — nhóm nhỏ 0 đ ({{ $oneLeg->count() }} người)
        @unless ($isYear)<span class="text-xs font-normal {{ $muted }}">· nhánh có doanh số được giữ nguyên sang tháng sau</span>@endunless
      </summary>
      <div class="ant-table ant-table-small"><div class="ant-table-container"><div class="ant-table-content overflow-x-auto">
        <table style="table-layout: auto">
          <thead class="ant-table-thead"><tr>
            <th class="ant-table-cell">Thành viên</th>
            <th class="ant-table-cell" {!! $right !!}>Nhánh A</th>
            <th class="ant-table-cell" {!! $right !!}>Nhánh B</th>
            @unless ($isYear)<th class="ant-table-cell" {!! $right !!}>Chuyển sang {{ $next }}</th>@endunless
          </tr></thead>
          <tbody class="ant-table-tbody">
            @foreach ($oneLeg as $r)
              <tr class="ant-table-row">
                <td class="ant-table-cell">{!! $person($r['member']) !!}</td>
                <td class="ant-table-cell tabular-nums" {!! $right !!}>{{ $money($r['total']['L']) }}</td>
                <td class="ant-table-cell tabular-nums" {!! $right !!}>{{ $money($r['total']['R']) }}</td>
                @unless ($isYear)<td class="ant-table-cell tabular-nums text-xs" {!! $right !!}>{{ $r['carry_out']['L'] > 0 ? 'A '.$money($r['carry_out']['L']) : 'B '.$money($r['carry_out']['R']) }}</td>@endunless
              </tr>
            @endforeach
          </tbody>
        </table>
      </div></div></div>
    </details>
  @endif

  @if ($history->isNotEmpty())
    <div class="ant-card ant-card-bordered" data-card="history">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Lịch sử</div></div></div>
      <div class="ant-card-body">
        @foreach ($history as $log)
          <div @class(['flex flex-wrap gap-x-2 text-sm', 'mt-2' => ! $loop->first])>
            <span class="tabular-nums {{ $muted }}">{{ $log->created_at?->format('d/m/Y H:i') }}</span>
            <span class="font-medium">{{ $log->actorName() }}</span>
            <span>{{ $log->description }}</span>
          </div>
        @endforeach
      </div>
    </div>
  @endif
</div>
@endsection
