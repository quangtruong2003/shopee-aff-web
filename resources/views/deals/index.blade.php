@extends('layouts.app')

@section('title', 'Săn deal hoàn tiền | ' . ($appSetting->brand_name ?: config('app.name')))
@section('description', 'Tìm sản phẩm, chiến dịch và thương hiệu Shopee có hoa hồng cao — bấm mở Shopee là có ngay hoàn tiền.')

@section('content')
    <div class="deals-page" data-deals-root>
        <header class="deals-intro">
            <div class="deals-intro-main">
                <div class="deals-intro-copy">
                    <h1 class="page-title">Săn deal <span>hoàn tiền</span></h1>
                    <p class="page-description">Khám phá sản phẩm và ưu đãi Shopee, kiểm tra giá và điều kiện nhận hoàn tiền trước khi mua sắm.</p>
                </div>
                <span class="deals-rate-pill num-tabular">
                    <x-ui-icon name="spark" />
                    @if ($isAdmin)
                        Admin · Hoàn <strong>{{ $cashbackRate }}%</strong> hoa hồng
                    @else
                        Hoàn tiền cho đơn đủ điều kiện
                    @endif
                </span>
            </div>
            @guest
                <p class="deals-guest-note">
                    <x-ui-icon name="info" />
                    <span><a class="text-link" href="{{ route('login') }}">Đăng nhập</a> trước khi mở Shopee để tiền hoàn được ghi nhận vào ví của bạn.</span>
                </p>
            @endguest
        </header>

        <section class="deals-workspace" data-ajax-container="deals" data-sync-url="true" aria-label="Danh sách ưu đãi Shopee">
            <div class="deals-header-bar">
                <nav data-ajax-tabs class="stone-tabs" aria-label="Loại ưu đãi">
                    @foreach ([
                        ['products', 'Sản phẩm hoàn cao', 'spark'],
                        ['campaigns', 'Chiến dịch Shopee', 'tag'],
                        ['shops', 'Shop / Brand', 'store'],
                    ] as [$tabKey, $tabLabel, $tabIcon])
                        <a href="{{ route('deals.index', ['tab' => $tabKey]) }}"
                            data-ajax-link
                            data-active="{{ $tab === $tabKey ? 'true' : 'false' }}"
                            @if ($tab === $tabKey) aria-current="page" @endif>
                            <x-ui-icon :name="$tabIcon" /> {{ $tabLabel }}
                        </a>
                    @endforeach
                </nav>
            </div>

            <div data-ajax-stage class="deals-stage">
                <div data-ajax-content>
                    @include('deals._grid')
                </div>

                {{-- Variant 1: Products & Shop Products (exact Shopee Search + Sidebar + Sort Bar + 5-col Product Card) --}}
                <div data-ajax-skeleton data-skeleton-variant="products" hidden class="sp-deals-skeleton" aria-hidden="true">
                    <div class="sp-search-bar sp-skel-search">
                        <div class="shimmer-soft sp-skel-search-input"></div>
                        <div class="shimmer sp-skel-search-btn"></div>
                    </div>

                    <div class="sp-storefront">
                        <aside class="sp-sidebar sp-skel-sidebar">
                            <div class="sp-side-block">
                                <div class="shimmer sp-skel-line" style="height: 15px; width: 74%; margin-bottom: 14px;"></div>
                                <div class="shimmer-soft sp-skel-line" style="height: 12px; width: 52%; margin-bottom: 10px;"></div>
                                <div class="sp-price-inputs" style="margin-bottom: 8px;">
                                    <div class="shimmer-soft" style="height: 32px;"></div>
                                    <span style="opacity: .4;">–</span>
                                    <div class="shimmer-soft" style="height: 32px;"></div>
                                </div>
                                <div class="shimmer" style="height: 32px; margin-bottom: 10px;"></div>
                                <div class="sp-price-presets" style="margin-bottom: 16px;">
                                    <div class="shimmer-soft" style="height: 26px; width: 68px;"></div>
                                    <div class="shimmer-soft" style="height: 26px; width: 78px;"></div>
                                    <div class="shimmer-soft" style="height: 26px; width: 72px;"></div>
                                    <div class="shimmer-soft" style="height: 26px; width: 62px;"></div>
                                </div>
                                <div class="shimmer-soft sp-skel-line" style="height: 12px; width: 58%; margin-bottom: 9px;"></div>
                                <div class="grid gap-2">
                                    <div class="shimmer-soft" style="height: 16px; width: 82%;"></div>
                                    <div class="shimmer-soft" style="height: 16px; width: 86%;"></div>
                                    <div class="shimmer-soft" style="height: 16px; width: 78%;"></div>
                                </div>
                            </div>
                        </aside>

                        <div class="sp-main">
                            <div class="sp-sort-bar sp-skel-sort-bar">
                                <div class="sp-sort-buttons">
                                    <div class="shimmer" style="height: 34px; width: 82px;"></div>
                                    <div class="shimmer-soft" style="height: 34px; width: 106px; background: #fff;"></div>
                                    <div class="shimmer-soft" style="height: 34px; width: 86px; background: #fff;"></div>
                                    <div class="shimmer-soft" style="height: 34px; width: 132px; background: #fff;"></div>
                                </div>
                                <div class="sp-mini-pager">
                                    <div class="shimmer-soft" style="height: 16px; width: 52px;"></div>
                                    <div class="sp-mini-arrows">
                                        <div class="shimmer-soft" style="height: 34px; width: 34px; background: #fff;"></div>
                                        <div class="shimmer-soft" style="height: 34px; width: 34px; background: #fff;"></div>
                                    </div>
                                </div>
                            </div>

                            <div class="sp-grid">
                                @for ($i = 0; $i < 10; $i++)
                                    <div class="sp-card sp-card--skel">
                                        <div class="sp-card-media">
                                            <div class="shimmer" style="width: 100%; height: 100%; border-radius: 0;"></div>
                                            <span class="sp-skel-rate-corner shimmer-soft"></span>
                                        </div>
                                        <div class="sp-card-body">
                                            <div class="sp-skel-title">
                                                <div class="shimmer" style="height: 12px; width: 96%;"></div>
                                                <div class="shimmer-soft" style="height: 12px; width: 70%;"></div>
                                            </div>
                                            <div class="sp-card-tags">
                                                <div class="shimmer-soft" style="height: 18px; width: 82px; border-radius: 2px;"></div>
                                            </div>
                                            <div class="sp-card-meta">
                                                <div class="shimmer" style="height: 16px; width: 68px;"></div>
                                                <div class="shimmer-soft" style="height: 11px; width: 48px;"></div>
                                            </div>
                                        </div>
                                        <div class="sp-card-foot sp-skel-card-foot">
                                            <div class="shimmer-soft" style="height: 13px; width: 68px;"></div>
                                            <div class="sp-copy-btn"><span class="shimmer-soft" style="width: 14px; height: 14px;"></span></div>
                                        </div>
                                    </div>
                                @endfor
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Variant 2: Campaigns (exact Shopee Voucher-Ticket 3-col Grid) --}}
                <div data-ajax-skeleton data-skeleton-variant="campaigns" hidden class="sp-deals-skeleton" aria-hidden="true">
                    <div class="sp-search-bar sp-skel-search">
                        <div class="shimmer-soft sp-skel-search-input"></div>
                        <div class="shimmer sp-skel-search-btn"></div>
                    </div>
                    <div class="sp-sort-bar sp-sort-bar--standalone sp-skel-sort-bar">
                        <div class="sp-sort-buttons">
                            <div class="shimmer" style="height: 34px; width: 82px;"></div>
                            <div class="shimmer-soft" style="height: 34px; width: 106px; background: #fff;"></div>
                        </div>
                    </div>
                    <div class="sp-campaign-grid">
                        @for ($i = 0; $i < 6; $i++)
                            <div class="sp-ticket sp-ticket--skel">
                                <div class="sp-ticket-stub">
                                    <div class="sp-ticket-icon-box">
                                        <div class="shimmer" style="width: 44px; height: 44px; border-radius: 6px;"></div>
                                    </div>
                                    <div class="shimmer" style="height: 17px; width: 64px; border-radius: 2px;"></div>
                                </div>
                                <div class="sp-ticket-body">
                                    <div class="sp-ticket-top">
                                        <div class="shimmer-soft" style="height: 18px; width: 86px; border-radius: 2px;"></div>
                                        <div class="shimmer-soft" style="height: 12px; width: 72px;"></div>
                                    </div>
                                    <div class="grid gap-1.5" style="min-height: 2.35rem; align-content: start;">
                                        <div class="shimmer" style="height: 13px; width: 94%;"></div>
                                        <div class="shimmer-soft" style="height: 13px; width: 68%;"></div>
                                    </div>
                                    <div class="sp-ticket-foot">
                                        <div class="shimmer-soft" style="height: 12px; width: 66px;"></div>
                                        <div class="sp-ticket-actions">
                                            <div class="shimmer" style="height: 30px; width: 88px; border-radius: 3px;"></div>
                                            <div class="shimmer-soft" style="height: 30px; width: 30px; border-radius: 3px;"></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endfor
                    </div>
                </div>

                {{-- Variant 3: Shops / Brands (exact Shopee Brand 3-col Grid) --}}
                <div data-ajax-skeleton data-skeleton-variant="shops" hidden class="sp-deals-skeleton" aria-hidden="true">
                    <div class="sp-search-bar sp-skel-search">
                        <div class="shimmer-soft sp-skel-search-input"></div>
                        <div class="shimmer sp-skel-search-btn"></div>
                    </div>
                    <div class="sp-sort-bar sp-sort-bar--standalone sp-skel-sort-bar">
                        <div class="sp-sort-buttons">
                            <div class="shimmer" style="height: 34px; width: 82px;"></div>
                            <div class="shimmer-soft" style="height: 34px; width: 106px; background: #fff;"></div>
                        </div>
                    </div>
                    <div class="sp-shop-grid">
                        @for ($i = 0; $i < 6; $i++)
                            <div class="sp-shop-card">
                                <div class="sp-shop-top">
                                    <div class="sp-shop-avatar shimmer" style="border-radius: 999px; border: 0;"></div>
                                    <div class="grid gap-1.5 min-w-0">
                                        <div class="shimmer" style="height: 14px; width: 85%;"></div>
                                        <div class="shimmer-soft" style="height: 11px; width: 64%;"></div>
                                    </div>
                                    <div class="shimmer-soft" style="height: 22px; width: 52px; border-radius: 2px;"></div>
                                </div>
                                <div class="sp-shop-foot">
                                    <div class="shimmer" style="height: 34px; border-radius: 3px;"></div>
                                    <div class="shimmer-soft" style="height: 34px; width: 96px; border-radius: 3px;"></div>
                                </div>
                            </div>
                        @endfor
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
