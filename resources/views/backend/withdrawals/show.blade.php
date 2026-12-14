@extends('layouts.backend')

{{-- Chi tiết lệnh rút (A13, dựng như chi tiết lệnh nạp): thông tin chuyển khoản cho thành viên (có nút sao chép), lịch sử; cột phụ:
     thành viên + KYC, duyệt (withdrawal/approve), đã chuyển khoản (withdrawal/paid), từ chối kèm lý do (withdrawal/approve).
     Nhiều form: lỗi phân biệt bằng trường ẩn _form. --}}
@php
    use App\Models\MemberKyc;
    use App\Models\Withdrawal;
    use App\Support\Money;

    $muted = 'text-[rgba(0,0,0,0.45)]';
    $me = auth()->user();
    $status = $withdrawal->status;
    $member = $withdrawal->member;
    $form = old('_form');
    $hasError = fn (string $name, string $field) => $form === $name && $errors->has($field) ? ' ant-form-item-has-error ant-form-item-with-help' : '';
    $fieldError = fn (string $name, string $field) => $form === $name ? ant_form_error($errors->first($field)) : '';
    $old = fn (string $name, string $field, $default = '') => $form === $name && is_string(old($field)) ? old($field) : $default;
    $copy = fn (string $text) => '<button type="button" class="ant-btn ant-btn-sm ant-btn-text" data-copy-text="'.e($text).'" title="Sao chép" aria-label="Sao chép">'.ant_icon('copy').'</button>';
    $timeline = array_filter([
        'Thành viên tạo lệnh, trừ ví rút tiền' => $withdrawal->created_at,
        ($status === Withdrawal::STATUS_REJECTED ? 'Từ chối' : 'Duyệt').($withdrawal->reviewer ? ' · '.$withdrawal->reviewer->name : '') => $withdrawal->reviewed_at,
        'Đã chuyển khoản'.($withdrawal->payer ? ' · '.$withdrawal->payer->name : '') => $withdrawal->paid_at,
        'Thành viên hủy lệnh' => $withdrawal->cancelled_at,
    ]);
    $kyc = $member?->kyc;
    // Tài khoản trong KYC hiện tại khác với tài khoản chụp lúc tạo lệnh (KYC được duyệt lại sau đó) → nhắc đối chiếu
    $bankChanged = $kyc && ($kyc->bank_code !== $withdrawal->bank_code || $kyc->bank_account_number !== $withdrawal->bank_account_number);
@endphp

@section('title', 'Lệnh rút '.$withdrawal->code)
@section('inline-errors', '1')

@section('topbar')
  <div class="page-topbar-left">
    <a href="{{ route('backend.withdrawals.index') }}" class="page-topbar-crumb" title="Về danh sách lệnh rút">Rút tiền</a>
    <span class="page-topbar-sep" aria-hidden="true">/</span>
    <h1 class="page-topbar-title font-mono">{{ $withdrawal->code }}</h1>
    <span class="ant-tag ant-tag-{{ Withdrawal::STATUS_COLORS[$status] ?? 'default' }} m-0" id="withdrawal-status">{{ $withdrawal->statusLabel() }}</span>
  </div>
  <div class="page-topbar-right"></div>
@endsection

@section('content')
<div class="mx-auto grid max-w-[1200px] grid-cols-1 items-start gap-4 lg:grid-cols-3">
  <div class="flex min-w-0 flex-col gap-4 lg:col-span-2">
    <div class="ant-card ant-card-bordered" data-card="withdrawal">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Chuyển khoản cho thành viên</div></div></div>
      <div class="ant-card-body">
        <dl class="profile-facts m-0" data-transfer-info>
          <dt>Số tiền</dt><dd class="text-base font-semibold tabular-nums">{{ Money::format($withdrawal->amount) }} đ {!! $copy((string) $withdrawal->amount) !!}</dd>
          <dt>Ngân hàng</dt><dd>{{ $withdrawal->bank_name }}</dd>
          <dt>Số tài khoản</dt><dd class="font-mono tabular-nums" data-account-number>{{ $withdrawal->bank_account_number }} {!! $copy($withdrawal->bank_account_number) !!}</dd>
          <dt>Chủ tài khoản</dt><dd class="uppercase">{{ $withdrawal->bank_account_name }} {!! $copy(mb_strtoupper($withdrawal->bank_account_name)) !!}</dd>
          <dt>Nội dung chuyển khoản</dt><dd class="font-mono">{{ $withdrawal->code }} {!! $copy($withdrawal->code) !!}</dd>
          @if ($withdrawal->paid_at)
            <dt>Mã giao dịch</dt><dd class="font-mono">{{ $withdrawal->payment_reference }}</dd>
            <dt>Chuyển lúc</dt><dd>{{ $withdrawal->paid_at->format('d/m/Y H:i') }} · {{ $withdrawal->payer?->name ?? '—' }}</dd>
            @if ($withdrawal->payment_note)<dt>Ghi chú</dt><dd>{{ $withdrawal->payment_note }}</dd>@endif
          @elseif ($status === Withdrawal::STATUS_REJECTED)
            <dt>Lý do từ chối</dt><dd>{{ $withdrawal->reject_reason }}</dd>
          @endif
        </dl>
        @if ($bankChanged)
          <div class="ant-alert ant-alert-warning mt-3"><div class="ant-alert-content"><div class="ant-alert-message">Tài khoản ngân hàng trong hồ sơ KYC hiện tại ({{ $kyc->bankName() }} {{ $kyc->bank_account_number }}) khác với tài khoản lúc tạo lệnh. Đối chiếu lại trước khi chuyển.</div></div></div>
        @endif
        <p class="m-0 mt-3 text-xs {{ $muted }}">Tài khoản lấy từ hồ sơ KYC đã duyệt lúc thành viên tạo lệnh. Không trừ thuế / phí: thuế TNCN đã khấu trừ lúc hoa hồng vào ví — chuyển đúng số tiền trên.</p>
      </div>
    </div>

    <div class="ant-card ant-card-bordered" data-card="history">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Lịch sử</div></div></div>
      <div class="ant-card-body">
        @foreach ($timeline as $label => $time)
          <div @class(['flex flex-wrap gap-x-2 text-sm', 'mt-2' => ! $loop->first])><span class="tabular-nums {{ $muted }}">{{ $time->format('d/m/Y H:i') }}</span><span>{{ $label }}</span></div>
        @endforeach
        @foreach ($withdrawal->walletTransactions as $tx)
          <div class="mt-2 flex flex-wrap gap-x-2 text-sm" data-wallet-tx="{{ $tx->type }}">
            <span class="tabular-nums {{ $muted }}">{{ $tx->created_at?->format('d/m/Y H:i') }}</span>
            <span>Ví rút tiền {{ $tx->amount >= 0 ? '+' : '−' }}{{ Money::format(abs($tx->amount)) }} đ ({{ $tx->typeLabel() }}) · số dư sau {{ Money::format($tx->balance_after) }} đ</span>
          </div>
        @endforeach
      </div>
    </div>

    @if ($previous->isNotEmpty())
      <div class="ant-card ant-card-bordered" data-card="previous">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Lệnh rút khác của thành viên</div></div></div>
        <div class="ant-card-body">
          @foreach ($previous as $item)
            <div @class(['flex flex-wrap items-center gap-x-2 text-sm', 'mt-2' => ! $loop->first])>
              <a href="{{ route('backend.withdrawals.show', $item) }}" class="font-mono">{{ $item->code }}</a>
              <span class="tabular-nums">{{ Money::format($item->amount) }} đ</span>
              <span class="ant-tag ant-tag-{{ Withdrawal::STATUS_COLORS[$item->status] ?? 'default' }} m-0">{{ $item->statusLabel() }}</span>
              <span class="tabular-nums {{ $muted }}">{{ $item->created_at?->format('d/m/Y H:i') }}</span>
            </div>
          @endforeach
        </div>
      </div>
    @endif
  </div>

  <div class="flex min-w-0 flex-col gap-4">
    <div class="ant-card ant-card-bordered" data-card="member">
      <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Thành viên</div></div></div>
      <div class="ant-card-body">
        @if ($member)
          <div class="font-medium">
            @can('member')<a href="{{ route('backend.members.show', $member) }}">{{ $member->full_name }}</a>@else{{ $member->full_name }}@endcan
            @if ($member->isLocked())<span class="ant-tag ant-tag-red m-0 ml-1">Đang khóa</span>@endif
          </div>
          <div class="text-xs {{ $muted }}"><span class="tabular-nums">{{ $member->phone }}</span> · <span class="font-mono">{{ $member->referral_code }}</span> · {{ $member->level?->name }}</div>
          <div class="mt-2 text-sm">Ví rút tiền hiện còn: <strong class="tabular-nums">{{ Money::format($cash) }} đ</strong></div>
          <div class="mt-1 text-sm">KYC:
            @if ($kyc)
              <span class="ant-tag ant-tag-{{ MemberKyc::STATUS_COLORS[$kyc->status] ?? 'default' }} m-0">{{ $kyc->statusLabel() }}</span>
              @can('kyc')<a href="{{ route('backend.kyc.show', $kyc) }}" class="ml-1">Xem hồ sơ</a>@endcan
            @else
              <span class="{{ $muted }}">chưa có</span>
            @endif
          </div>
          @if ($member->hasQr())
            <div class="mt-1 text-sm"><a href="{{ route('backend.members.qr', $member) }}" target="_blank" rel="noopener">Xem mã QR nhận tiền</a></div>
          @endif
        @endif
      </div>
    </div>

    @if ($status === Withdrawal::STATUS_PENDING && $me->can('withdrawal/approve'))
      <div class="ant-card ant-card-bordered" data-card="approve">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Duyệt lệnh</div></div></div>
        <div class="ant-card-body">
          <p class="mt-0 mb-3 {{ $muted }}">Kiểm tra thành viên và tài khoản nhận. Duyệt xong thì chuyển khoản rồi bấm “Đã chuyển khoản”.</p>
          <form method="POST" action="{{ route('backend.withdrawals.approve', $withdrawal) }}" id="approve-withdrawal-form">
            @csrf
            <button type="submit" class="ant-btn ant-btn-primary">{{ ant_icon('check-circle') }}<span>Duyệt lệnh rút</span></button>
          </form>
        </div>
      </div>
    @endif

    @if ($status === Withdrawal::STATUS_APPROVED && $me->can('withdrawal/paid'))
      <div class="ant-card ant-card-bordered" data-card="paid">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Đã chuyển khoản</div></div></div>
        <div class="ant-card-body">
          <form method="POST" action="{{ route('backend.withdrawals.paid', $withdrawal) }}" class="ant-form ant-form-vertical" novalidate id="paid-withdrawal-form">
            @csrf
            <input type="hidden" name="_form" value="paid" />
            <p class="mt-0 mb-3 {{ $muted }}">Chuyển {{ Money::format($withdrawal->amount) }} đ tới {{ $withdrawal->bank_name }} {{ $withdrawal->bank_account_number }}, nội dung <span class="font-mono">{{ $withdrawal->code }}</span>, rồi nhập mã giao dịch.</p>
            <div class="ant-row ant-form-item{{ $hasError('paid', 'payment_reference') }}">
              <div class="ant-col ant-form-item-label"><label for="payment_reference" class="ant-form-item-required" title="Mã giao dịch">Mã giao dịch ngân hàng</label></div>
              <div class="ant-col ant-form-item-control">
                <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                  <input type="text" id="payment_reference" name="payment_reference" value="{{ $old('paid', 'payment_reference') }}" maxlength="100" class="ant-input [&:not(:placeholder-shown)]:uppercase" placeholder="VD: FT24315ABC123" />
                </div></div>
                {{ $fieldError('paid', 'payment_reference') }}
              </div>
            </div>
            <div class="ant-row ant-form-item{{ $hasError('paid', 'payment_note') }}">
              <div class="ant-col ant-form-item-label"><label for="payment_note" title="Ghi chú">Ghi chú</label></div>
              <div class="ant-col ant-form-item-control">
                <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                  <textarea id="payment_note" name="payment_note" rows="2" maxlength="300" class="ant-input">{{ $old('paid', 'payment_note') }}</textarea>
                </div></div>
                {{ $fieldError('paid', 'payment_note') }}
              </div>
            </div>
            <button type="submit" class="ant-btn ant-btn-primary">{{ ant_icon('check-circle') }}<span>Đã chuyển khoản</span></button>
            <div class="mt-2 text-xs {{ $muted }}">Không hoàn tác được.</div>
          </form>
        </div>
      </div>
    @endif

    @if ($withdrawal->isOpen() && $me->can('withdrawal/approve'))
      <div class="ant-card ant-card-bordered" data-card="reject">
        <div class="ant-card-head"><div class="ant-card-head-wrapper"><div class="ant-card-head-title">Từ chối lệnh</div></div></div>
        <div class="ant-card-body">
          <form method="POST" action="{{ route('backend.withdrawals.reject', $withdrawal) }}" class="ant-form ant-form-vertical" novalidate id="reject-withdrawal-form">
            @csrf
            <input type="hidden" name="_form" value="reject" />
            <p class="mt-0 mb-3 {{ $muted }}">Hoàn {{ Money::format($withdrawal->amount) }} đ vào ví rút tiền của thành viên. Thành viên thấy lý do ở trang Rút tiền.</p>
            <div class="ant-row ant-form-item{{ $hasError('reject', 'reason') }}">
              <div class="ant-col ant-form-item-label"><label for="reject_reason" class="ant-form-item-required" title="Lý do">Lý do</label></div>
              <div class="ant-col ant-form-item-control">
                <div class="ant-form-item-control-input"><div class="ant-form-item-control-input-content">
                  <textarea id="reject_reason" name="reason" rows="2" maxlength="300" class="ant-input" placeholder="VD: Tài khoản ngân hàng không nhận được tiền">{{ $old('reject', 'reason') }}</textarea>
                </div></div>
                {{ $fieldError('reject', 'reason') }}
              </div>
            </div>
            <button type="submit" class="ant-btn ant-btn-dangerous">{{ ant_icon('close-circle') }}<span>Từ chối, hoàn ví</span></button>
          </form>
        </div>
      </div>
    @endif
  </div>
</div>
@endsection
