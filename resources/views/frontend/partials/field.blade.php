{{-- Ô nhập của form website. Biến: $name, $label, $type (text), $value, $required, $hint, $attrs (chuỗi thuộc tính thêm).
     type = password: có nút con mắt hiện / ẩn mật khẩu (JS [data-password-toggle]). --}}
@php $id = 'f_'.$name; $hasError = $errors->has($name); @endphp
<div>
  <label for="{{ $id }}" class="mb-1.5 block text-sm font-medium text-slate-700">{{ $label }}@if (! empty($required))<span class="text-rose-500"> *</span>@endif</label>
  @php $isPassword = ($type ?? 'text') === 'password'; @endphp
  @if ($isPassword)<div class="relative" data-password-field>@endif
  <input id="{{ $id }}" name="{{ $name }}" type="{{ $type ?? 'text' }}" value="{{ $value ?? '' }}" {!! $attrs ?? '' !!}
    @if ($hasError) aria-invalid="true" aria-describedby="{{ $id }}_error" @endif
    @class(['w-full rounded-lg', 'pr-11' => $isPassword, 'border bg-white px-3 py-2.5 text-sm outline-none transition focus:ring-2',
      'border-rose-400 focus:border-rose-500 focus:ring-rose-100' => $hasError,
      'border-slate-300 focus:border-brand-500 focus:ring-brand-100' => ! $hasError]) />
  @if ($isPassword)
    <button type="button" data-password-toggle aria-controls="{{ $id }}" aria-pressed="false" aria-label="Hiện mật khẩu" title="Hiện mật khẩu"
      class="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-lg text-slate-400 hover:text-slate-600 focus-visible:text-brand-600 focus-visible:outline-none">
      <svg data-eye-show class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
      <svg data-eye-hide class="hidden h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-3.2 4.2M6.6 6.6C3.7 8.4 2 12 2 12s3.6 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="m3 3 18 18"/></svg>
    </button>
  </div>
  @endif
  @if ($hasError)<p id="{{ $id }}_error" class="mt-1 text-sm text-rose-600">{{ $errors->first($name) }}</p>@endif
  @if (! empty($hint))<p class="mt-1 text-xs text-slate-500">{!! $hint !!}</p>@endif
</div>
