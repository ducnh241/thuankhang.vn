@extends('frontend.layouts.app')

{{-- Rút tiền từ ví rút tiền (14/12/2026 — App\Services\Withdrawals): danh sách điều kiện (đạt / chưa đạt), tài khoản nhận (từ
     KYC đã duyệt), form số tiền + mật khẩu đăng nhập (chỉ hiện khi đủ điều kiện), các lệnh đã tạo (hủy được khi còn chờ duyệt). --}}
@php
    use App\Models\MemberKyc;
    use App\Models\Withdrawal;
    use App\Support\Money;

    $input = 'w-full rounded-lg border bg-white px-3 py-2.5 text-sm outline-none transition focus:ring-2';
    $fieldState = fn (string $field) => $errors->has($field) ? 'border-rose-400 focus:border-rose-500 focus:ring-rose-100' : 'border-slate-300 focus:border-brand-500 focus:ring-brand-100';
    $kyc = $state['kyc'];
    $open = $state['open'];
    $conditions = [
        'kyc' => [$state['kyc_approved'], 'Đã xác minh tài khoản (KYC)', match ($kyc?->status) {
            MemberKyc::STATUS_PENDING => 'Hồ sơ đang chờ duyệt.',
            MemberKyc::STATUS_REJECTED => 'Hồ sơ chưa được duyệt — hãy sửa và gửi lại.',
            MemberKyc::STATUS_APPROVED => null,
            default => 'Bạn chưa gửi hồ sơ KYC.',
        }],
        'balance' => [$state['balance'] >= $state['min'], 'Ví rút tiền có từ '.Money::format($state['min']).'đ', 'Hiện có '.Money::format($state['balance']).'đ.'],
        'open' => [$open === null, 'Không có lệnh rút đang chờ xử lý', $open ? 'Lệnh '.$open->code.' ('.Money::format($open->amount).'đ) đang ở bước “'.$open->statusLabel().'”.' : null],
    ];
    $tagClass = [
        Withdrawal::STATUS_PENDING => 'bg-amber-100 text-amber-800', Withdrawal::STATUS_APPROVED => 'bg-sky-100 text-sky-800',
        Withdrawal::STATUS_PAID => 'bg-brand-100 text-brand-800', Withdrawal::STATUS_REJECTED => 'bg-rose-100 text-rose-700',
        Withdrawal::STATUS_CANCELLED => 'bg-slate-100 text-slate-600',
    ];
@endphp
@section('title', 'Rút tiền')
@section('robots', 'noindex, nofollow')

@section('content')
  <div class="mx-auto max-w-xl px-4 pt-8">
    <a href="{{ route('member.wallet') }}" class="text-sm text-brand-700 hover:underline">‹ Ví</a>
    <h1 class="mt-2 text-2xl font-bold text-slate-900">Rút tiền</h1>
    <p class="mt-1 text-sm text-slate-600">Rút từ ví rút tiền về tài khoản ngân hàng đã xác minh. Không mất phí; thuế TNCN đã được khấu trừ lúc nhận hoa hồng nên bạn nhận đủ số tiền rút.</p>

    <div class="mt-5 rounded-2xl border border-brand-100 bg-brand-50 p-5">
      <div class="text-xs font-medium tracking-wide text-brand-800 uppercase">Ví rút tiền</div>
      <div class="mt-1 text-2xl font-bold text-brand-800 tabular-nums" data-wallet-balance>{{ Money::format($state['balance']) }}đ</div>
    </div>

    @if ($state['locked'])
      <div class="mt-5 rounded-2xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-700" data-withdraw-locked>Tài khoản của bạn đang bị khóa nên chưa rút tiền được. Vui lòng liên hệ hotline.</div>
    @else
      <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-5" data-withdraw-conditions>
        <h2 class="font-semibold text-slate-900">Điều kiện rút tiền</h2>
        <ul class="mt-3 space-y-2 text-sm">
          @foreach ($conditions as $key => [$ok, $label, $hint])
            <li class="flex gap-2" data-condition="{{ $key }}" data-ok="{{ $ok ? '1' : '0' }}">
              <span @class(['mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-xs font-bold', 'bg-brand-100 text-brand-700' => $ok, 'bg-slate-100 text-slate-400' => ! $ok]) aria-hidden="true">{{ $ok ? '✓' : '·' }}</span>
              <div>
                <div @class(['font-medium', 'text-slate-900' => $ok, 'text-slate-600' => ! $ok])>{{ $label }}</div>
                @if (! $ok && $hint)
                  <div class="text-xs text-slate-500">{{ $hint }}
                    @if ($key === 'kyc' && $kyc?->status !== MemberKyc::STATUS_PENDING)<a href="{{ route('member.kyc') }}" class="font-semibold text-brand-700 underline">Xác minh tài khoản</a>@endif
                  </div>
                @endif
              </div>
            </li>
          @endforeach
        </ul>
      </section>

      @if ($state['can'])
        <form method="POST" action="{{ route('member.withdrawals.store') }}" class="mt-5 rounded-2xl border border-slate-200 bg-white p-5 md:p-6" novalidate data-withdraw-form>
          @csrf
          <h2 class="font-semibold text-slate-900">Tạo lệnh rút</h2>
          <dl class="mt-3 grid grid-cols-[110px_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm" data-withdraw-bank>
            <dt class="text-slate-500">Ngân hàng</dt><dd class="text-slate-900">{{ $kyc->bankName() }}</dd>
            <dt class="text-slate-500">Số tài khoản</dt><dd class="font-mono text-slate-900">{{ $kyc->maskedAccountNumber() }}</dd>
            <dt class="text-slate-500">Chủ tài khoản</dt><dd class="text-slate-900 uppercase">{{ $kyc->bank_account_name }}</dd>
          </dl>
          <div class="mt-4">
            <label for="amount" class="mb-1.5 block text-sm font-medium text-slate-700">Số tiền rút (đ) <span class="text-rose-500">*</span></label>
            <input id="amount" name="amount" value="{{ old('amount') }}" inputmode="numeric" autocomplete="off" placeholder="Từ {{ Money::format($state['min']) }} đến {{ Money::format($state['balance']) }}" class="{{ $input }} {{ $fieldState('amount') }} tabular-nums" />
            @error('amount')<p class="mt-1 text-sm text-rose-600" role="alert">{{ $message }}</p>@enderror
            <button type="button" class="mt-1.5 text-xs font-semibold text-brand-700 hover:underline" onclick="document.getElementById('amount').value = '{{ $state['balance'] }}'" data-withdraw-all>Rút hết {{ Money::format($state['balance']) }}đ</button>
          </div>
          <div class="mt-4">
            <label for="password" class="mb-1.5 block text-sm font-medium text-slate-700">Mật khẩu đăng nhập <span class="text-rose-500">*</span></label>
            <input id="password" name="password" type="password" autocomplete="current-password" class="{{ $input }} {{ $fieldState('password') }}" />
            @error('password')<p class="mt-1 text-sm text-rose-600" role="alert">{{ $message }}</p>@enderror
          </div>
          <p class="mt-3 text-xs text-slate-500">Số tiền được tạm trừ khỏi ví rút tiền ngay khi tạo lệnh. Nếu lệnh bị từ chối hoặc bạn hủy khi còn chờ duyệt, tiền được trả lại ví.</p>
          <button type="submit" class="mt-4 rounded-full bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white shadow hover:bg-brand-700">Rút tiền</button>
        </form>
      @elseif ($state['kyc_approved'] && ! $open && $errors->has('amount'))
        <p class="mt-3 text-sm text-rose-600" role="alert">{{ $errors->first('amount') }}</p>
      @endif
    @endif

    <section class="mt-8" data-withdraw-list>
      <h2 class="text-lg font-bold text-slate-900">Lệnh rút của bạn</h2>
      @if ($withdrawals->isEmpty())
        <div class="mt-3 rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-10 text-center text-sm text-slate-500">Chưa có lệnh rút nào.</div>
      @else
        <div class="mt-3 divide-y divide-slate-100 overflow-hidden rounded-2xl border border-slate-200 bg-white">
          @foreach ($withdrawals as $item)
            <div class="p-4" data-withdrawal="{{ $item->code }}">
              <div class="flex items-start gap-x-4">
                <div class="min-w-0 flex-1">
                  <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span class="font-mono text-sm font-medium text-slate-900">{{ $item->code }}</span>
                    <span class="rounded-full px-2 py-0.5 text-xs {{ $tagClass[$item->status] ?? 'bg-slate-100 text-slate-600' }}" data-withdrawal-status>{{ $item->statusLabel() }}</span>
                  </div>
                  <div class="mt-1 text-xs text-slate-500">
                    {{ $item->created_at?->format('d/m/Y H:i') }} · {{ $item->bank_name }} {{ $item->maskedAccountNumber() }}
                    @if ($item->paid_at) · đã chuyển {{ $item->paid_at->format('d/m/Y H:i') }}@endif
                  </div>
                  @if ($item->status === Withdrawal::STATUS_REJECTED)
                    <div class="mt-1 text-xs text-rose-700">Lý do: {{ $item->reject_reason }} — tiền đã trả lại ví rút tiền.</div>
                  @elseif ($item->status === Withdrawal::STATUS_CANCELLED)
                    <div class="mt-1 text-xs text-slate-500">Bạn đã hủy — tiền đã trả lại ví rút tiền.</div>
                  @endif
                </div>
                <div class="text-right font-semibold whitespace-nowrap text-slate-900 tabular-nums">{{ Money::format($item->amount) }}đ</div>
              </div>
              @if ($item->status === Withdrawal::STATUS_PENDING)
                <form method="POST" action="{{ route('member.withdrawals.cancel', $item) }}" class="mt-2" onsubmit="return confirm('Hủy lệnh rút {{ $item->code }}? Tiền sẽ trả lại ví rút tiền.')">
                  @csrf
                  <button type="submit" class="text-xs font-semibold text-rose-600 hover:underline" data-withdrawal-cancel>Hủy lệnh</button>
                </form>
              @endif
            </div>
          @endforeach
        </div>
        {{ $withdrawals->links('frontend.partials.pagination') }}
      @endif
    </section>
  </div>
@endsection
