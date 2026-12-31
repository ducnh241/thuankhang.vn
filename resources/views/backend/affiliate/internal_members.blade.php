@extends('layouts.backend')

@section('title', 'Thành viên nội bộ - Cấu hình affiliate')
@section('inline-errors', '1')

{{-- Thành viên nội bộ (App\Services\InternalMembers): chọn cấp nội bộ, thêm người theo SĐT / mã giới thiệu, bỏ khỏi danh sách. --}}
@php
    $muted = 'text-[rgba(0,0,0,0.45)]';
@endphp

@section('topbar')
  <div class="page-topbar-left">
    <span class="page-topbar-crumb">Cấu hình affiliate</span>
    <span class="page-topbar-sep" aria-hidden="true">/</span>
    <h1 class="page-topbar-title">Thành viên nội bộ</h1>
  </div>
  <div class="page-topbar-right"></div>
@endsection

@section('content')
<div class="mx-auto flex max-w-[960px] flex-col gap-4" data-internal-members>
  @include('backend.affiliate._readonly')

  <div class="ant-alert ant-alert-info" role="alert">
    <span class="ant-alert-icon">{{ ant_icon('info-circle') }}</span>
    <div class="ant-alert-content"><div class="ant-alert-message text-sm">
      Thành viên nội bộ <strong>không cần mua gói hay có F1</strong>: được kích hoạt và lên thẳng cấp bên dưới, hưởng hoa hồng, ví, KPI như thành viên cùng cấp
      (rút tiền vẫn cần KYC). Khi thêm, các đơn F1 đã thanh toán trước đó mà họ “không được nhận” (chưa kích hoạt / cấp 0%) được <strong>cấp bù</strong> theo cấp này.
      Bỏ khỏi danh sách chỉ bỏ nhãn — giữ nguyên cấp và hoa hồng đã nhận.
    </div></div>
  </div>

  <div class="ant-card ant-card-bordered">
    <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Cấp của thành viên nội bộ</div></div></div>
    <div class="ant-card-body">
      <form method="POST" action="{{ route('backend.affiliate.internal-members.level') }}" class="ant-form flex flex-wrap items-start gap-3" @unless ($canEdit) inert @endunless>
        @csrf
        @method('PUT')
        <div class="ant-form-item mb-0{{ $errors->has('level_id') ? ' ant-form-item-has-error' : '' }}">
          <select id="internal_level_id" name="level_id" class="ant-input min-w-[220px]" aria-label="Cấp của thành viên nội bộ">
            @unless ($level)<option value="">— Chọn cấp —</option>@endunless
            @foreach ($levels as $option)
              <option value="{{ $option->id }}" @selected($level?->id === $option->id)>{{ $option->name }} (mốc {{ \App\Support\Money::format($option->threshold_amount) }} đ)</option>
            @endforeach
          </select>
          {{ ant_form_error($errors->first('level_id')) }}
        </div>
        @if ($canEdit)<button type="submit" class="ant-btn"><span>Lưu cấp</span></button>@endif
        <div class="basis-full text-xs {{ $muted }}">Đổi cấp: ai trong danh sách đang thấp hơn sẽ được nâng lên cấp mới; chọn cấp thấp hơn không hạ cấp ai. Hoa hồng đơn đã tính giữ nguyên.</div>
      </form>
    </div>
  </div>

  <div class="ant-card ant-card-bordered">
    <div class="ant-card-head"><div class="ant-card-head-wrapper">
      <div class="ant-card-head-title">Danh sách <span class="{{ $muted }} font-normal">· {{ $members->count() }} người</span></div>
    </div></div>
    <div class="ant-card-body">
      @if ($canEdit)
        <form method="POST" action="{{ route('backend.affiliate.internal-members.store') }}" class="ant-form mb-4 flex flex-wrap items-start gap-3" novalidate autocomplete="off" data-internal-add>
          @csrf
          <div class="ant-form-item mb-0 w-[260px]{{ $errors->has('member') ? ' ant-form-item-has-error ant-form-item-with-help' : '' }}">
            <input type="text" name="member" value="{{ old('member') }}" class="ant-input" placeholder="Số điện thoại hoặc mã giới thiệu" aria-label="Số điện thoại hoặc mã giới thiệu" />
            {{ ant_form_error($errors->first('member')) }}
          </div>
          <div class="ant-form-item mb-0 min-w-[200px] flex-1">
            <input type="text" name="note" value="{{ old('note') }}" maxlength="300" class="ant-input" placeholder="Ghi chú (VD: nhân viên kinh doanh) — không bắt buộc" aria-label="Ghi chú" />
          </div>
          <button type="submit" class="ant-btn ant-btn-primary" @disabled(! $level)>{{ ant_icon('plus') }}<span>Thêm</span></button>
        </form>
      @endif

      <div class="ant-table ant-table-small">
        <div class="ant-table-container"><div class="ant-table-content overflow-x-auto">
          <table style="table-layout: auto">
            <thead class="ant-table-thead"><tr>
              <th class="ant-table-cell">Thành viên</th>
              <th class="ant-table-cell">Cấp hiện tại</th>
              <th class="ant-table-cell">Nội bộ từ</th>
              @if ($canEdit)<th class="ant-table-cell" style="width: 60px"></th>@endif
            </tr></thead>
            <tbody class="ant-table-tbody">
              @forelse ($members as $member)
                <tr class="ant-table-row" data-internal-row="{{ $member->id }}">
                  <td class="ant-table-cell">
                    <a href="{{ route('backend.members.show', $member) }}">{{ $member->full_name }}</a>
                    @if ($member->isLocked())<span class="ant-tag ant-tag-red ml-1">Đang khóa</span>@endif
                    <div class="text-xs {{ $muted }}">{{ $member->phone }} · <span class="font-mono">{{ $member->referral_code }}</span></div>
                  </td>
                  <td class="ant-table-cell">{{ $member->level?->name ?? '—' }}</td>
                  <td class="ant-table-cell tabular-nums">{{ $member->internal_at->format('d/m/Y H:i') }}</td>
                  @if ($canEdit)
                    <td class="ant-table-cell text-right">
                      <button type="button" class="ant-btn ant-btn-text ant-btn-dangerous ant-btn-sm ant-btn-icon-only" aria-label="Bỏ khỏi danh sách nội bộ" title="Bỏ khỏi danh sách"
                        data-delete-url="{{ route('backend.affiliate.internal-members.destroy', $member) }}" data-delete-title="Bỏ {{ $member->full_name }} khỏi danh sách nội bộ?"
                        data-delete-content="Giữ nguyên cấp {{ $member->level?->name }} và hoa hồng đã nhận; chỉ bỏ nhãn nội bộ.">{{ ant_icon('delete') }}</button>
                    </td>
                  @endif
                </tr>
              @empty
                <tr class="ant-table-placeholder"><td class="ant-table-cell text-center {{ $muted }}" colspan="4">Chưa có thành viên nội bộ.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div></div>
      </div>
    </div>
  </div>
</div>
@if ($canEdit)@include('backend.partials.delete-confirm')@endif
@endsection
