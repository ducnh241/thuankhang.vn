@extends('frontend.layouts.app')

{{-- Trang chủ cửa hàng (S1), theo luồng Shoplife: thẻ thành viên / lời mời đăng ký → nổi bật (slider) → chip danh mục →
     mỗi danh mục gốc một khối 10 sản phẩm (lượt bán, nút "+" thêm nhanh vào giỏ) + "Xem tất cả" sang trang danh mục. --}}
@php use App\Support\Money; @endphp

@section('content')
  <div class="mx-auto max-w-7xl px-4 pt-5 md:pt-8">
    {{-- Gợi ý cài ứng dụng (chỉ hiện trên điện thoại, khi chưa mở ở chế độ ứng dụng) --}}
    @include('frontend.partials.install-app', ['class' => 'mb-4'])
    {{-- Thẻ thành viên (đã đăng nhập) / lời mời tham gia --}}
    @if ($member)
      <section class="rounded-2xl bg-gradient-to-br from-brand-700 via-brand-600 to-emerald-500 p-5 text-white shadow-sm md:p-6" data-member-card>
        {{-- Điện thoại: xếp dọc (chào → mã giới thiệu → 2 nút chia đôi); từ md: một hàng --}}
        <div class="flex flex-col gap-4 md:flex-row md:items-center md:gap-6">
          <div class="flex min-w-0 items-center gap-3 md:flex-1">
            <span class="flex size-12 shrink-0 items-center justify-center rounded-full bg-white/20 text-lg font-bold">{{ mb_strtoupper(mb_substr($member->full_name, 0, 1)) }}</span>
            <div class="min-w-0">
              <div class="truncate font-semibold">Xin chào, {{ $member->full_name }}</div>
              <div class="mt-0.5 flex flex-wrap items-center gap-2 text-sm text-brand-50">
                <span class="rounded-full bg-white/20 px-2.5 py-0.5 text-xs font-semibold tracking-wide uppercase">{{ $member->level?->name }}</span>
                @unless ($member->isActivated())<span class="text-xs">Mua đơn đầu tiên để kích hoạt và nhận hoa hồng</span>@endunless
              </div>
            </div>
          </div>
          <div class="flex flex-col gap-3 text-sm md:shrink-0 md:flex-row md:items-center">
            <span class="whitespace-nowrap text-brand-50">Mã giới thiệu <strong class="font-mono text-base text-white">{{ $member->referral_code }}</strong></span>
            <div class="flex gap-2">
              <button type="button" class="flex-1 rounded-full bg-white px-4 py-2 font-semibold whitespace-nowrap text-brand-800 hover:bg-brand-50 md:flex-none md:py-1.5" data-copy="{{ $member->referralLink() }}">Sao chép link mời</button>
              <a href="{{ route('member.account') }}" class="flex-1 rounded-full border border-white/60 px-4 py-2 text-center font-semibold whitespace-nowrap hover:bg-white/10 md:flex-none md:py-1.5">Đội nhóm</a>
            </div>
          </div>
        </div>
        @if ($pendingOrders)
          <a href="{{ route('member.orders.index') }}" class="mt-4 flex items-center justify-between gap-3 rounded-xl bg-white/15 px-4 py-2.5 text-sm hover:bg-white/20" data-pending-orders>
            <span>Bạn có <strong>{{ $pendingOrders }}</strong> đơn chờ thanh toán</span><span aria-hidden="true">›</span>
          </a>
        @endif
      </section>
    @else
      <section class="flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-gradient-to-br from-brand-700 via-brand-600 to-emerald-500 p-5 text-white shadow-sm md:p-7" data-join-card>
        <div class="max-w-2xl">
          <h1 class="text-xl leading-snug font-bold md:text-3xl">{{ $site['seo_title'] ?: 'Mua sắm thông minh, giới thiệu bạn bè nhận hoa hồng' }}</h1>
          <p class="mt-2 text-sm text-brand-50/90 md:text-base">{{ $site['seo_description'] ?: 'Thanh toán QR tiện lợi, giao tận nơi hoặc nhận tại văn phòng tỉnh. Mời bạn bè mua hàng để nhận hoa hồng giới thiệu.' }}</p>
        </div>
        <div class="flex gap-3">
          <a href="{{ route('member.register') }}" class="rounded-full bg-white px-6 py-2.5 text-sm font-semibold text-brand-800 shadow hover:bg-brand-50">Đăng ký</a>
          <a href="{{ route('member.login') }}" class="rounded-full border border-white/60 px-6 py-2.5 text-sm font-semibold hover:bg-white/10">Đăng nhập</a>
        </div>
      </section>
    @endif

    {{-- Nổi bật: hàng cuộn ngang --}}
    @if ($featured->isNotEmpty())
      {{-- Slider: vuốt (điện thoại), kéo chuột / nút ‹ › (máy tính) — JS [data-slider] trong frontend/js/app.js --}}
      <section class="pt-8" id="noi-bat" data-slider>
        <div class="flex items-center justify-between gap-3">
          <h2 class="text-lg font-bold text-slate-900 md:text-xl">Sản phẩm nổi bật</h2>
          <div class="flex gap-2" data-slider-nav hidden>
            <button type="button" class="flex size-9 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-700 shadow-sm transition hover:border-brand-500 hover:text-brand-700 disabled:cursor-default disabled:opacity-40 disabled:hover:border-slate-200 disabled:hover:text-slate-700" data-slider-prev aria-label="Sản phẩm trước">
              <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" /></svg>
            </button>
            <button type="button" class="flex size-9 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-700 shadow-sm transition hover:border-brand-500 hover:text-brand-700 disabled:cursor-default disabled:opacity-40 disabled:hover:border-slate-200 disabled:hover:text-slate-700" data-slider-next aria-label="Sản phẩm tiếp">
              <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m9 18 6-6-6-6" /></svg>
            </button>
          </div>
        </div>
        {{-- Cùng lề, cùng khoảng cách và số cột với lưới sản phẩm bên dưới (2 / 3 / 4 / 5 cột) --}}
        <div class="mt-4 flex snap-x snap-mandatory scroll-smooth gap-3 overflow-x-auto pt-1 pb-2 [scrollbar-width:none] md:gap-4 [&.is-dragging]:cursor-grabbing [&.is-dragging]:snap-none [&.is-dragging]:scroll-auto" data-featured data-slider-track>
          @foreach ($featured as $product)
            <div class="w-[calc((100%-0.75rem)/2)] shrink-0 snap-start sm:w-[calc((100%-1.5rem)/3)] md:w-[calc((100%-2rem)/3)] lg:w-[calc((100%-3rem)/4)] xl:w-[calc((100%-4rem)/5)]" data-slider-item>@include('frontend.partials.product-card')</div>
          @endforeach
        </div>
      </section>
    @endif

    {{-- Danh mục gốc: chip nhảy tới khối danh mục ngay trên trang chủ --}}
    <section class="scroll-mt-32 pt-8" id="san-pham">
      @if ($sections->isEmpty())
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-16 text-center text-slate-500">Cửa hàng đang cập nhật sản phẩm, mời bạn quay lại sau.</div>
      @else
        <nav class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none]" aria-label="Danh mục sản phẩm" data-group-tabs>
          @foreach ($sections as $section)
            <a href="#danh-muc-{{ $section['category']->slug }}" data-group="{{ $section['category']->slug }}" class="shrink-0 rounded-full border border-slate-200 bg-white px-4 py-2 text-sm font-medium whitespace-nowrap text-slate-700 transition hover:border-brand-500 hover:text-brand-700">{{ $section['category']->name }}</a>
          @endforeach
        </nav>
      @endif
    </section>

    {{-- Mỗi danh mục gốc một khối: tối đa 10 sản phẩm (cả danh mục con), thứ tự theo trang quản trị Danh mục (kéo thả) --}}
    @foreach ($sections as $section)
      @php $category = $section['category']; @endphp
      <section class="scroll-mt-32 pt-8" id="danh-muc-{{ $category->slug }}" data-home-category="{{ $category->slug }}">
        <div class="flex items-center justify-between gap-3">
          <h2 class="text-lg font-bold text-slate-900 md:text-xl"><a href="{{ $category->url() }}" class="hover:text-brand-700">{{ $category->name }}</a></h2>
          <a href="{{ $category->url() }}" class="shrink-0 text-sm font-medium text-brand-700 hover:underline" data-category-all>Xem tất cả ({{ Money::format($section['total']) }}) ›</a>
        </div>
        <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 md:gap-4 lg:grid-cols-4 xl:grid-cols-5">
          @foreach ($section['products'] as $product)
            @include('frontend.partials.product-card')
          @endforeach
        </div>
      </section>
    @endforeach
  </div>
@endsection
