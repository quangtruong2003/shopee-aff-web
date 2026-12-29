@if (filament()->auth()->check())
    @php
        $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
    @endphp

    <template id="admin-spa-skeleton-templates">
        {{-- 1. Dashboard (/admin) --}}
        <div data-archetype="dashboard" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải tổng quan vận hành">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 14rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: min(32rem, 88%); height: 0.9rem;"></div>
                </div>
            </div>
            <div class="admin-skel-kpi-grid">
                @for ($i = 0; $i < 4; $i++)
                    <div class="admin-shimmer--card admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 58%; height: 0.85rem;"></div>
                        <div class="admin-shimmer" style="width: 72%; height: 1.7rem;"></div>
                        <div class="admin-shimmer" style="width: 82%; height: 0.78rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-skel-ops-grid">
                <div class="admin-shimmer--card admin-skel-card-pad">
                    <div class="admin-skel-head">
                        <div class="admin-skel-head-copy">
                            <div class="admin-shimmer" style="width: 11rem; height: 1rem;"></div>
                            <div class="admin-shimmer" style="width: 8.5rem; height: 1.55rem;"></div>
                        </div>
                        <div class="admin-shimmer" style="width: 7.5rem; height: 2.25rem;"></div>
                    </div>
                    <div class="admin-skel-chart-bars" aria-hidden="true">
                        @foreach ([34, 58, 46, 76, 62, 88, 52, 70, 94, 60, 48, 80] as $barHeight)
                            <span class="admin-shimmer" style="height: {{ $barHeight }}%;"></span>
                        @endforeach
                    </div>
                </div>
                <div class="admin-shimmer--card admin-skel-card-pad">
                    <div class="admin-skel-head">
                        <div class="admin-shimmer" style="width: 8.5rem; height: 1.05rem;"></div>
                        <div class="admin-shimmer" style="width: 6.5rem; height: 0.85rem;"></div>
                    </div>
                    <div class="admin-skel-list">
                        @for ($i = 0; $i < 4; $i++)
                            <div class="admin-skel-list-row">
                                <div style="display: flex; flex-direction: column; gap: 0.35rem; flex: 1;">
                                    <div class="admin-shimmer" style="width: 55%; height: 0.85rem;"></div>
                                    <div class="admin-shimmer" style="width: 38%; height: 0.72rem;"></div>
                                </div>
                                <div class="admin-shimmer admin-shimmer--pill" style="width: 5.5rem; height: 1.25rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-skel-integrations-grid">
                    @for ($i = 0; $i < 3; $i++)
                        <div class="admin-skel-list-row">
                            <div class="admin-shimmer admin-shimmer--circle" style="width: 2rem; height: 2rem; flex: none;"></div>
                            <div style="display: flex; flex-direction: column; gap: 0.35rem; flex: 1;">
                                <div class="admin-shimmer" style="width: 65%; height: 0.85rem;"></div>
                                <div class="admin-shimmer" style="width: 82%; height: 0.72rem;"></div>
                            </div>
                        </div>
                    @endfor
                </div>
            </div>
        </div>

        {{-- 2. Table (All 21 Resource index routes) --}}
        <div data-archetype="table" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải danh sách dữ liệu">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs">
                        <div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div>
                        <div class="admin-shimmer" style="width: 6.5rem; height: 0.78rem;"></div>
                    </div>
                    <div class="admin-shimmer" style="width: 14rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs" data-admin-skel-tabs hidden>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 5.5rem; height: 2.1rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 7rem; height: 2.1rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 6.5rem; height: 2.1rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 7.5rem; height: 2.1rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-table-card">
                <div class="admin-skel-table-toolbar">
                    <div class="admin-shimmer" style="width: min(19rem, 100%); height: 2.35rem;"></div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 6.5rem; height: 2.2rem;"></div>
                        <div class="admin-shimmer" style="width: 2.2rem; height: 2.2rem;"></div>
                    </div>
                </div>
                <div class="admin-skel-table-head" aria-hidden="true">
                    <div class="admin-shimmer" style="width: 62%; height: 0.75rem;"></div>
                    <div class="admin-shimmer" style="width: 70%; height: 0.75rem;"></div>
                    <div class="admin-shimmer" style="width: 58%; height: 0.75rem;"></div>
                    <div class="admin-shimmer" style="width: 65%; height: 0.75rem;"></div>
                    <div class="admin-shimmer" style="width: 60%; height: 0.75rem;"></div>
                    <div class="admin-shimmer" style="width: 55%; height: 0.75rem;"></div>
                </div>
                @foreach ([82, 74, 88, 68, 79, 72] as $rowW)
                    <div class="admin-skel-table-row" aria-hidden="true">
                        <div class="admin-shimmer" style="width: {{ $rowW }}%; height: 0.9rem;"></div>
                        <div class="admin-shimmer" style="width: {{ max(56, $rowW - 8) }}%; height: 0.9rem;"></div>
                        <div class="admin-shimmer admin-shimmer--pill" style="width: 5.5rem; height: 1.4rem;"></div>
                        <div class="admin-shimmer" style="width: 72%; height: 0.9rem;"></div>
                        <div class="admin-shimmer" style="width: 66%; height: 0.85rem;"></div>
                        <div class="admin-shimmer" style="width: 4.5rem; height: 1.75rem;"></div>
                    </div>
                @endforeach
                <div class="admin-skel-table-footer">
                    <div class="admin-shimmer" style="width: 11rem; height: 0.85rem;"></div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 6rem; height: 2rem;"></div>
                        <div class="admin-shimmer" style="width: 9rem; height: 2rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 3. Form / Infolist (Resource /create, /{id}/edit, /{id}) --}}
        <div data-archetype="form" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải chi tiết biểu mẫu">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs">
                        <div class="admin-shimmer" style="width: 7rem; height: 0.78rem;"></div>
                        <div class="admin-shimmer" style="width: 8rem; height: 0.78rem;"></div>
                        <div class="admin-shimmer" style="width: 5rem; height: 0.78rem;"></div>
                    </div>
                    <div class="admin-shimmer" style="width: 16rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 7.5rem; height: 2.35rem;"></div>
                </div>
            </div>
            @for ($s = 0; $s < 2; $s++)
                <div class="admin-shimmer--card admin-skel-card-pad">
                    <div style="display: flex; flex-direction: column; gap: 0.45rem;">
                        <div class="admin-shimmer" style="width: 13rem; height: 1.05rem;"></div>
                        <div class="admin-shimmer" style="width: min(28rem, 85%); height: 0.8rem;"></div>
                    </div>
                    <div class="admin-skel-form-grid">
                        @for ($f = 0; $f < 4; $f++)
                            <div class="admin-skel-field">
                                <div class="admin-shimmer" style="width: 44%; height: 0.82rem;"></div>
                                <div class="admin-shimmer" style="width: 100%; height: 2.5rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            @endfor
            <div class="admin-shimmer--card admin-skel-sticky-bar">
                <div class="admin-shimmer admin-shimmer--pill" style="width: 11rem; height: 1.55rem;"></div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 6.5rem; height: 2.4rem;"></div>
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.4rem;"></div>
                </div>
            </div>
        </div>

        {{-- 4a. Settings Full (Navigating INTO /admin/manage-settings* from outside) --}}
        <div data-archetype="settings" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải trung tâm cài đặt">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs">
                        <div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div>
                        <div class="admin-shimmer" style="width: 7rem; height: 0.78rem;"></div>
                        <div class="admin-shimmer" style="width: 6rem; height: 0.78rem;"></div>
                    </div>
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: min(34rem, 90%); height: 0.88rem;"></div>
                </div>
            </div>
            <div class="admin-skel-settings-grid">
                <div class="admin-shimmer--card admin-skel-subnav" aria-hidden="true">
                    @for ($g = 0; $g < 4; $g++)
                        <div class="admin-skel-subnav-group">
                            <div class="admin-shimmer" style="width: 60%; height: 0.75rem;"></div>
                            <div class="admin-shimmer" style="width: 92%; height: 2rem;"></div>
                            <div class="admin-shimmer" style="width: 85%; height: 2rem;"></div>
                        </div>
                    @endfor
                </div>
                <div class="admin-skel-stack">
                    <div class="admin-shimmer--card admin-skel-status-banner">
                        <div class="admin-shimmer" style="width: 14rem; height: 0.95rem;"></div>
                        <div class="admin-shimmer" style="width: 78%; height: 0.8rem;"></div>
                    </div>
                    <div class="admin-shimmer--card admin-skel-card-pad">
                        <div class="admin-shimmer" style="width: 14rem; height: 1.05rem;"></div>
                        <div class="admin-skel-form-grid">
                            @for ($f = 0; $f < 4; $f++)
                                <div class="admin-skel-field">
                                    <div class="admin-shimmer" style="width: 48%; height: 0.82rem;"></div>
                                    <div class="admin-shimmer" style="width: 100%; height: 2.5rem;"></div>
                                    <div class="admin-shimmer" style="width: 74%; height: 0.72rem;"></div>
                                </div>
                            @endfor
                        </div>
                    </div>
                    <div class="admin-shimmer--card admin-skel-sticky-bar">
                        <div class="admin-shimmer admin-shimmer--pill" style="width: 12rem; height: 1.65rem;"></div>
                        <div class="admin-shimmer" style="width: 9rem; height: 2.55rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 4b. Settings Inner Pane ONLY (Navigating BETWEEN /admin/manage-settings/* sections) --}}
        <div data-archetype="settings-pane" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang chuyển mục cài đặt">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-shimmer--card admin-skel-status-banner">
                <div class="admin-shimmer" style="width: 14rem; height: 0.95rem;"></div>
                <div class="admin-shimmer" style="width: 76%; height: 0.8rem;"></div>
            </div>
            @for ($s = 0; $s < 2; $s++)
                <div class="admin-shimmer--card admin-skel-card-pad">
                    <div style="display: flex; flex-direction: column; gap: 0.45rem;">
                        <div class="admin-shimmer" style="width: 15rem; height: 1.05rem;"></div>
                        <div class="admin-shimmer" style="width: min(30rem, 85%); height: 0.8rem;"></div>
                    </div>
                    <div class="admin-skel-form-grid">
                        @for ($f = 0; $f < 4; $f++)
                            <div class="admin-skel-field">
                                <div class="admin-shimmer" style="width: 46%; height: 0.82rem;"></div>
                                <div class="admin-shimmer" style="width: 100%; height: 2.5rem;"></div>
                                <div class="admin-shimmer" style="width: 70%; height: 0.72rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            @endfor
            <div class="admin-shimmer--card admin-skel-sticky-bar">
                <div class="admin-shimmer admin-shimmer--pill" style="width: 12rem; height: 1.65rem;"></div>
                <div class="admin-shimmer" style="width: 9rem; height: 2.55rem;"></div>
            </div>
        </div>

        {{-- 5. Analytics & Tools (/admin/analytics, /admin/executive-profit, /admin/seo-center, /admin/import-shopee-report, /admin/addlivetag-tools) --}}
        <div data-archetype="analytics-tools" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải công cụ phân tích">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs">
                        <div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div>
                        <div class="admin-shimmer" style="width: 8rem; height: 0.78rem;"></div>
                    </div>
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 9rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 10rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 9rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.4rem;"></div>
            </div>
            <div class="admin-skel-kpi-grid">
                @for ($i = 0; $i < 4; $i++)
                    <div class="admin-shimmer--card admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 60%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.65rem;"></div>
                        <div class="admin-shimmer" style="width: 75%; height: 0.75rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 11.5rem;"></div>
            </div>
        </div>

        {{-- 6. Compact Card (/admin/gmail-smtp, /admin/shopee-browser-worker, /admin/passkeys) --}}
        <div data-archetype="compact-card" class="admin-skel-stack admin-skel-compact-wrap" role="status" aria-busy="true" aria-label="Đang tải cấu hình">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs">
                        <div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div>
                        <div class="admin-shimmer" style="width: 7rem; height: 0.78rem;"></div>
                    </div>
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8rem; height: 2.35rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div style="display: flex; flex-direction: column; gap: 0.45rem;">
                    <div class="admin-shimmer" style="width: 11rem; height: 1.05rem;"></div>
                    <div class="admin-shimmer" style="width: min(30rem, 90%); height: 0.82rem;"></div>
                </div>
                <div class="admin-skel-list-row">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 7.5rem; height: 1.5rem;"></div>
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 10rem; height: 1.35rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 9rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.55rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 8rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.55rem;"></div>
                    <div class="admin-shimmer" style="width: 78%; height: 0.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 11rem; height: 2.45rem;"></div>
                    <div class="admin-shimmer" style="width: 9rem; height: 1rem;"></div>
                </div>
            </div>
        </div>

        {{-- 7. Analytics (/admin/analytics) --}}
        <div data-archetype="analytics" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải thống kê">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs"><div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div></div>
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions"><div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div></div>
            </div>
            <div class="admin-skel-kpi-grid">
                @for ($i = 0; $i < 7; $i++)
                    <div class="admin-shimmer--card admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 60%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.65rem;"></div>
                        <div class="admin-shimmer" style="width: 75%; height: 0.75rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 13rem;"></div>
            </div>
        </div>

        {{-- 8. Executive Profit (/admin/executive-profit) --}}
        <div data-archetype="profit" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải báo cáo lợi nhuận">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs"><div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div></div>
                    <div class="admin-shimmer" style="width: 17rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions"><div class="admin-shimmer" style="width: 8rem; height: 2.35rem;"></div></div>
            </div>
            <div class="admin-skel-kpi-grid">
                @for ($i = 0; $i < 6; $i++)
                    <div class="admin-shimmer--card admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 62%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 70%; height: 1.65rem;"></div>
                        <div class="admin-shimmer" style="width: 78%; height: 0.75rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 12rem;"></div>
            </div>
        </div>

        {{-- 9. SEO Center (/admin/seo-center) --}}
        <div data-archetype="seo-center" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải trung tâm SEO">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs"><div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div></div>
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 9rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 12rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 10rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 9rem; height: 2.4rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 8rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 6rem;"></div>
            </div>
        </div>

        {{-- 10. Import Report (/admin/import-shopee-report) --}}
        <div data-archetype="import-report" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải import báo cáo">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs"><div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div></div>
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 6rem;"></div>
                <div class="admin-skel-list-row"><div class="admin-shimmer admin-shimmer--pill" style="width: 12rem; height: 1.5rem;"></div><div class="admin-shimmer" style="width: 9rem; height: 2.4rem;"></div></div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 10rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 9rem;"></div>
            </div>
        </div>

        {{-- 11. AddLiveTag Tools (/admin/addlivetag-tools) --}}
        <div data-archetype="addlivetag" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải công cụ AddLiveTag">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs"><div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div></div>
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 9rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 10rem; height: 2.4rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.4rem;"></div>
            </div>
            <div class="admin-skel-kpi-grid">
                @for ($i = 0; $i < 4; $i++)
                    <div class="admin-shimmer--card admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 60%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.65rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 12rem;"></div>
            </div>
        </div>

        {{-- 12. Passkeys (/admin/passkeys) --}}
        <div data-archetype="passkeys" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải khóa truy cập">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs"><div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div></div>
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions"><div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div></div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: min(30rem, 90%); height: 0.82rem;"></div>
                <div class="admin-skel-list-row"><div class="admin-shimmer admin-shimmer--pill" style="width: 8rem; height: 1.5rem;"></div><div class="admin-shimmer" style="width: 10rem; height: 2.4rem;"></div></div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 10rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 4.5rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 8rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 3.5rem;"></div>
            </div>
        </div>

        {{-- 13. Shopee Browser Worker (/admin/shopee-browser-worker) --}}
        <div data-archetype="worker" class="admin-skel-stack" role="status" aria-busy="true" aria-label="Đang tải trình duyệt Shopee">
            <span class="fi-sr-only">Đang tải nội dung trang…</span>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-skel-breadcrumbs"><div class="admin-shimmer" style="width: 7.5rem; height: 0.78rem;"></div></div>
                    <div class="admin-shimmer" style="width: 14rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: min(30rem, 90%); height: 0.82rem;"></div>
                <div class="admin-skel-list-row"><div class="admin-shimmer admin-shimmer--pill" style="width: 7.5rem; height: 1.5rem;"></div></div>
            </div>
            <div class="admin-shimmer--card admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 10rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 5rem;"></div>
            </div>
        </div>

        {{-- Error / Timeout Recovery Template --}}
        <div data-archetype="error" class="admin-skel-recovery" role="alert">
            <span class="admin-skel-recovery__badge">Kết nối bị gián đoạn</span>
            <h2 class="admin-skel-recovery__title">Không thể tải trang</h2>
            <p class="admin-skel-recovery__body" data-admin-skel-error-detail>
                Trang quản trị phản hồi quá lâu hoặc kết nối mạng tạm thời gián đoạn. Vui lòng thử lại hoặc tải lại toàn bộ trang.
            </p>
            <div class="admin-skel-recovery__actions">
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-retry>
                    Thử lại
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-reload>
                    Tải lại trang
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-dismiss>
                    Đóng
                </button>
            </div>
        </div>
    </template>

    <script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        (() => {
            if (window.__shopeeAdminSkeletonBound) {
                window.__shopeeAdminSkeleton?.attachTables?.();
                return;
            }
            window.__shopeeAdminSkeletonBound = true;

            const DELAY_MS = 0;
            const TABLE_DELAY_MS = 0;
            const MIN_SHOW_MS = 180;
            const FADE_MS = 150;
            const TIMEOUT_MS = 15000;
            const PORTAL_ID = 'admin-spa-skeleton-portal';

            const TABBED_TABLE_SLUGS = new Set([
                'cashback-orders',
                'privacy-requests',
                'withdrawals',
            ]);

            const RESOURCE_SLUGS = new Set([
                'admin-audit-logs',
                'affiliate-accounts',
                'article-categories',
                'articles',
                'cashback-orders',
                'converted-links',
                'flash-campaigns',
                'import-batches',
                'legal-documents',
                'missions',
                'privacy-requests',
                'promo-codes',
                'referral-commissions',
                'referrals',
                'seo-metadata',
                'seo-redirects',
                'users',
                'vip-plans',
                'vip-subscriptions',
                'wallet-transactions',
                'withdrawals',
            ]);

            const SLUG_ARCHETYPES = {
                'analytics': 'analytics',
                'executive-profit': 'profit',
                'seo-center': 'seo-center',
                'import-shopee-report': 'import-report',
                'addlivetag-tools': 'addlivetag',
                'passkeys': 'passkeys',
                'shopee-browser-worker': 'worker',
            };

            const ANALYTICS_TOOLS_SLUGS = new Set([
                'addlivetag-tools',
                'analytics',
                'executive-profit',
                'import-shopee-report',
                'seo-center',
            ]);

            const COMPACT_CARD_SLUGS = new Set([
                'gmail-smtp',
                'passkeys',
                'shopee-browser-worker',
            ]);

            const normalizePath = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const clean = parsed.pathname.replace(/\/+$/, '');
                    return clean === '' ? '/' : clean;
                } catch {
                    return '/admin';
                }
            };

            const resolveRoute = (targetUrl, currentUrl = window.location.href) => {
                const targetPath = normalizePath(targetUrl);
                const currentPath = normalizePath(currentUrl);

                if (targetPath === '/admin') {
                    return { archetype: 'dashboard', scope: 'main', hasTabs: false };
                }

                if (targetPath === '/admin/manage-settings' || targetPath.startsWith('/admin/manage-settings/')) {
                    const isSettingsInner = currentPath === '/admin/manage-settings'
                        || currentPath.startsWith('/admin/manage-settings/');
                    return {
                        archetype: isSettingsInner ? 'settings-pane' : 'settings',
                        scope: isSettingsInner ? 'settings-pane' : 'main',
                        hasTabs: false,
                    };
                }

                const match = targetPath.match(/^\/admin\/([^/]+)(?:\/(.+))?$/);
                if (! match) {
                    return { archetype: 'table', scope: 'main', hasTabs: false };
                }

                const slug = match[1];
                const rest = match[2] || '';

                if (SLUG_ARCHETYPES[slug]) {
                    return { archetype: SLUG_ARCHETYPES[slug], scope: 'main', hasTabs: false };
                }

                if (ANALYTICS_TOOLS_SLUGS.has(slug)) {
                    return { archetype: 'analytics-tools', scope: 'main', hasTabs: false };
                }

                if (COMPACT_CARD_SLUGS.has(slug)) {
                    return { archetype: 'compact-card', scope: 'main', hasTabs: false };
                }

                if (RESOURCE_SLUGS.has(slug)) {
                    if (rest !== '') {
                        return { archetype: 'form', scope: 'main', hasTabs: false };
                    }
                    return {
                        archetype: 'table',
                        scope: 'main',
                        hasTabs: TABBED_TABLE_SLUGS.has(slug),
                    };
                }

                return {
                    archetype: rest !== '' ? 'form' : 'table',
                    scope: 'main',
                    hasTabs: false,
                };
            };

            const isReducedMotion = () => Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches);

            const getTemplateNode = (archetype) => {
                const tpl = document.getElementById('admin-spa-skeleton-templates');
                if (! tpl || ! tpl.content) {
                    return null;
                }
                const source = tpl.content.querySelector(`[data-archetype="${archetype}"]`);
                return source ? source.cloneNode(true) : null;
            };

            const getTargetContainer = (scope) => {
                if (scope === 'settings-pane') {
                    const pane = document.querySelector('.fi-page-has-sub-navigation .fi-page-content');
                    if (pane) {
                        return pane;
                    }
                }
                return document.querySelector('main.fi-main') || document.querySelector('.fi-main-ctn');
            };

            const positionPortal = (portal, scope) => {
                const target = getTargetContainer(scope);
                const topbar = document.querySelector('.fi-topbar-ctn');
                const topbarBottom = topbar ? Math.max(0, Math.round(topbar.getBoundingClientRect().bottom)) : 0;

                if (! target) {
                    portal.style.top = `${topbarBottom}px`;
                    portal.style.left = '0px';
                    portal.style.width = '100vw';
                    portal.style.bottom = '0px';
                    return;
                }

                const rect = target.getBoundingClientRect();
                const top = Math.max(topbarBottom, Math.round(rect.top));
                const left = Math.max(0, Math.round(rect.left));
                const width = Math.max(240, Math.round(rect.width));

                portal.style.top = `${top}px`;
                portal.style.left = `${left}px`;
                portal.style.width = `${width}px`;
                portal.style.bottom = '0px';
            };

            let state = {
                seq: 0,
                phase: 'idle',
                targetUrl: '',
                route: null,
                delayTimer: null,
                timeoutTimer: null,
                hideTimer: null,
                fadeTimer: null,
                failCheckTimer: null,
                shownAt: 0,
                nprogressObserver: null,
            };

            const clearTimers = () => {
                clearTimeout(state.delayTimer);
                clearTimeout(state.timeoutTimer);
                clearTimeout(state.hideTimer);
                clearTimeout(state.fadeTimer);
                clearTimeout(state.failCheckTimer);
                state.delayTimer = null;
                state.timeoutTimer = null;
                state.hideTimer = null;
                state.fadeTimer = null;
                state.failCheckTimer = null;
                if (state.nprogressObserver) {
                    state.nprogressObserver.disconnect();
                    state.nprogressObserver = null;
                }
            };

            const getOrCreatePortal = (scope) => {
                let portal = document.getElementById(PORTAL_ID);
                if (! portal) {
                    portal = document.createElement('div');
                    portal.id = PORTAL_ID;
                    document.documentElement.appendChild(portal);
                }
                portal.classList.remove('is-leaving');
                portal.dataset.adminSkeletonScope = scope;
                positionPortal(portal, scope);
                return portal;
            };

            const removePortalImmediately = () => {
                const portal = document.getElementById(PORTAL_ID);
                if (portal) {
                    portal.remove();
                }
                state.shownAt = 0;
            };

            const mountArchetype = (route) => {
                const node = getTemplateNode(route.archetype);
                if (! node) {
                    return;
                }

                const tabsEl = node.querySelector('[data-admin-skel-tabs]');
                if (tabsEl) {
                    tabsEl.hidden = ! route.hasTabs;
                }

                const portal = getOrCreatePortal(route.scope);
                portal.dataset.adminSkeletonArchetype = route.archetype;
                portal.replaceChildren(node);
                if (! state.shownAt) {
                    state.shownAt = performance.now();
                }
            };

            const showRecovery = (targetUrl, reasonText) => {
                const activeUrl = targetUrl || state.targetUrl || window.location.href;
                clearTimers();
                state.phase = 'error';

                const node = getTemplateNode('error');
                if (! node) {
                    removePortalImmediately();
                    return;
                }

                const detail = node.querySelector('[data-admin-skel-error-detail]');
                if (detail && reasonText) {
                    detail.textContent = reasonText;
                }

                const retryBtn = node.querySelector('[data-admin-skel-retry]');
                if (retryBtn) {
                    retryBtn.addEventListener('click', () => {
                        removePortalImmediately();
                        state.phase = 'idle';
                        if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                            window.Livewire.navigate(activeUrl);
                        } else {
                            window.location.assign(activeUrl);
                        }
                    });
                }

                const reloadBtn = node.querySelector('[data-admin-skel-reload]');
                if (reloadBtn) {
                    reloadBtn.addEventListener('click', () => {
                        window.location.assign(activeUrl);
                    });
                }

                const dismissBtn = node.querySelector('[data-admin-skel-dismiss]');
                if (dismissBtn) {
                    dismissBtn.addEventListener('click', () => {
                        removePortalImmediately();
                        state.phase = 'idle';
                    });
                }

                const scope = state.route?.scope || 'main';
                const portal = getOrCreatePortal(scope);
                portal.dataset.adminSkeletonArchetype = 'error';
                portal.replaceChildren(node);
            };

            const applyRevealFade = (scope) => {
                if (isReducedMotion()) {
                    return;
                }
                const target = getTargetContainer(scope);
                if (! target) {
                    return;
                }
                target.classList.remove('admin-shimmer-fade-in');
                void target.offsetWidth;
                target.classList.add('admin-shimmer-fade-in');
                setTimeout(() => target.classList.remove('admin-shimmer-fade-in'), FADE_MS + 40);
            };

            const dismissAfterMinShow = (seq) => {
                const portal = document.getElementById(PORTAL_ID);
                const scope = state.route?.scope || 'main';

                if (! portal || ! state.shownAt) {
                    clearTimers();
                    state.phase = 'idle';
                    applyRevealFade(scope);
                    return;
                }

                const elapsed = performance.now() - state.shownAt;
                const holdMs = isReducedMotion() ? 0 : Math.max(0, MIN_SHOW_MS - elapsed);

                state.hideTimer = setTimeout(() => {
                    if (seq !== state.seq) {
                        return;
                    }
                    const currentPortal = document.getElementById(PORTAL_ID);
                    if (! currentPortal) {
                        state.phase = 'idle';
                        state.shownAt = 0;
                        return;
                    }

                    applyRevealFade(scope);

                    if (isReducedMotion()) {
                        removePortalImmediately();
                        state.phase = 'idle';
                        return;
                    }

                    currentPortal.classList.add('is-leaving');
                    state.fadeTimer = setTimeout(() => {
                        if (seq !== state.seq) {
                            return;
                        }
                        removePortalImmediately();
                        state.phase = 'idle';
                    }, FADE_MS);
                }, holdMs);
            };

            const isLivewireNavigateFetch = (input, init) => {
                const headers = init?.headers ?? (input instanceof Request ? input.headers : null);
                if (! headers) {
                    return false;
                }
                if (typeof Headers !== 'undefined' && headers instanceof Headers) {
                    return headers.get('X-Livewire-Navigate') === '1'
                        || headers.get('x-livewire-navigate') === '1';
                }
                if (Array.isArray(headers)) {
                    return headers.some(([k, v]) => String(k).toLowerCase() === 'x-livewire-navigate' && String(v) === '1');
                }
                if (typeof headers === 'object') {
                    return Object.keys(headers).some((k) => k.toLowerCase() === 'x-livewire-navigate' && String(headers[k]) === '1');
                }
                return false;
            };

            if (! window.__shopeeAdminSkeletonFetchWrapped && typeof window.fetch === 'function') {
                window.__shopeeAdminSkeletonFetchWrapped = true;
                const nativeFetch = window.fetch.bind(window);
                window.fetch = (input, init) => {
                    const isNav = isLivewireNavigateFetch(input, init);
                    const navSeq = isNav ? state.seq : 0;
                    const navTarget = isNav ? (state.targetUrl || (typeof input === 'string' ? input : input?.url || '')) : '';

                    const promise = nativeFetch(input, init);
                    if (! isNav) {
                        return promise;
                    }

                    return promise.then((response) => {
                        if (response && response.status >= 500 && navSeq === state.seq && state.phase === 'fetching') {
                            showRecovery(
                                navTarget,
                                `Máy chủ quản trị gặp lỗi (${response.status}). Vui lòng thử lại hoặc tải lại toàn bộ trang.`
                            );
                            throw new Error(`Admin SPA HTTP ${response.status}`);
                        }
                        return response;
                    }, (error) => {
                        const aborted = error?.name === 'AbortError' || init?.signal?.aborted;
                        if (! aborted && navSeq === state.seq && state.phase === 'fetching') {
                            showRecovery(
                                navTarget,
                                'Không thể kết nối tới máy chủ quản trị. Vui lòng kiểm tra mạng và thử lại.'
                            );
                        }
                        throw error;
                    });
                };
            }

            const watchLivewireFailure = (seq, targetUrl) => {
                if (state.nprogressObserver) {
                    state.nprogressObserver.disconnect();
                }

                let sawProgress = Boolean(document.getElementById('nprogress'));
                state.nprogressObserver = new MutationObserver(() => {
                    if (seq !== state.seq || state.phase !== 'fetching') {
                        return;
                    }
                    const hasProgress = Boolean(document.getElementById('nprogress'));
                    if (hasProgress) {
                        sawProgress = true;
                        return;
                    }
                    if (sawProgress) {
                        clearTimeout(state.failCheckTimer);
                        state.failCheckTimer = setTimeout(() => {
                            if (seq === state.seq && state.phase === 'fetching') {
                                showRecovery(
                                    targetUrl,
                                    'Không nhận được phản hồi hợp lệ từ máy chủ quản trị. Kiểm tra kết nối mạng và thử lại.'
                                );
                            }
                        }, 180);
                    }
                });

                state.nprogressObserver.observe(document.documentElement, {
                    childList: true,
                    subtree: true,
                });
            };

            const applyOptimisticActiveNav = (rawUrl) => {
                const targetPath = normalizePath(rawUrl);

                const mainNav = document.querySelector('.fi-main-sidebar .fi-sidebar-nav');
                if (mainNav) {
                    const links = Array.from(mainNav.querySelectorAll('.fi-sidebar-item a[href]'));
                    let matchedLink = links.find((link) => normalizePath(link.getAttribute('href') || '') === targetPath);
                    if (! matchedLink && targetPath.startsWith('/admin/manage-settings/')) {
                        matchedLink = links.find((link) => normalizePath(link.getAttribute('href') || '') === '/admin/manage-settings');
                    }
                    if (! matchedLink) {
                        const slugMatch = targetPath.match(/^(\/admin\/[^/]+)\/.+$/);
                        if (slugMatch) {
                            matchedLink = links.find((link) => normalizePath(link.getAttribute('href') || '') === slugMatch[1]);
                        }
                    }

                    if (matchedLink) {
                        mainNav.querySelectorAll('.fi-sidebar-item.fi-active').forEach((item) => {
                            item.classList.remove('fi-active');
                            item.querySelectorAll('a[aria-current]').forEach((link) => link.removeAttribute('aria-current'));
                        });
                        mainNav.querySelectorAll('.fi-sidebar-group.fi-active').forEach((group) => group.classList.remove('fi-active'));

                        const targetItem = matchedLink.closest('.fi-sidebar-item');
                        if (targetItem) {
                            targetItem.classList.add('fi-active');
                            matchedLink.setAttribute('aria-current', 'page');
                        }
                        const targetGroup = matchedLink.closest('.fi-sidebar-group');
                        if (targetGroup) {
                            targetGroup.classList.add('fi-active');
                            targetGroup.classList.remove('fi-collapsed');
                            const itemsList = targetGroup.querySelector('.fi-sidebar-group-items');
                            if (itemsList) {
                                itemsList.style.removeProperty('display');
                            }
                            const label = targetGroup.dataset.groupLabel;
                            const store = window.Alpine?.store?.('sidebar');
                            if (label && store && typeof store.groupIsCollapsed === 'function' && store.groupIsCollapsed(label)) {
                                store.toggleCollapsedGroup(label);
                            }
                        }
                    }
                }

                const subNav = document.querySelector('.fi-page-sub-navigation-sidebar');
                if (subNav && (targetPath === '/admin/manage-settings' || targetPath.startsWith('/admin/manage-settings/'))) {
                    const effectiveSettingsPath = targetPath === '/admin/manage-settings' ? '/admin/manage-settings/general' : targetPath;
                    const subLinks = Array.from(subNav.querySelectorAll('.fi-sidebar-item a[href]'));
                    const matchedSub = subLinks.find((link) => {
                        const lp = normalizePath(link.getAttribute('href') || '');
                        return lp === targetPath || lp === effectiveSettingsPath;
                    });
                    if (matchedSub) {
                        subNav.querySelectorAll('.fi-sidebar-item.fi-active').forEach((item) => {
                            item.classList.remove('fi-active');
                            item.querySelectorAll('a[aria-current]').forEach((link) => link.removeAttribute('aria-current'));
                        });
                        const targetSub = matchedSub.closest('.fi-sidebar-item');
                        if (targetSub) {
                            targetSub.classList.add('fi-active');
                            matchedSub.setAttribute('aria-current', 'page');
                        }
                    }
                }
            };

            document.addEventListener('livewire:navigate', (event) => {
                if (event.defaultPrevented) {
                    return;
                }

                const detail = event.detail || {};
                if (detail.cached) {
                    clearTimers();
                    removePortalImmediately();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                    return;
                }

                const rawUrl = detail.url instanceof URL ? detail.url.href : String(detail.url || '');
                if (! rawUrl) {
                    return;
                }

                try {
                    const dest = new URL(rawUrl, window.location.origin);
                    if (dest.origin !== window.location.origin) {
                        return;
                    }
                    if (
                        dest.pathname === window.location.pathname
                        && dest.search === window.location.search
                        && dest.hash !== ''
                    ) {
                        return;
                    }
                    if (dest.pathname !== '/admin' && ! dest.pathname.startsWith('/admin/')) {
                        return;
                    }
                } catch {
                    return;
                }

                const seq = ++state.seq;
                const route = resolveRoute(rawUrl, window.location.href);

                clearTimers();
                state.phase = 'fetching';
                state.targetUrl = rawUrl;
                state.route = route;

                applyOptimisticActiveNav(rawUrl);

                if (DELAY_MS <= 0) {
                    mountArchetype(route);
                } else {
                    const alreadyVisible = Boolean(document.getElementById(PORTAL_ID)) && state.shownAt > 0;
                    if (alreadyVisible) {
                        mountArchetype(route);
                    } else {
                        state.delayTimer = setTimeout(() => {
                            if (seq !== state.seq || state.phase !== 'fetching') {
                                return;
                            }
                            mountArchetype(route);
                        }, DELAY_MS);
                    }
                }

                state.timeoutTimer = setTimeout(() => {
                    if (seq !== state.seq || state.phase !== 'fetching') {
                        return;
                    }
                    showRecovery(
                        rawUrl,
                        'Trang phản hồi quá 15 giây. Bạn có thể thử điều hướng lại hoặc tải lại toàn bộ trang.'
                    );
                }, TIMEOUT_MS);

                watchLivewireFailure(seq, rawUrl);
            });

            document.addEventListener('livewire:navigating', () => {
                if (state.phase === 'fetching') {
                    state.phase = 'swapping';
                    if (state.nprogressObserver) {
                        state.nprogressObserver.disconnect();
                        state.nprogressObserver = null;
                    }
                    clearTimeout(state.failCheckTimer);
                }
            });

            document.addEventListener('livewire:navigated', () => {
                const seq = state.seq;
                clearTimeout(state.delayTimer);
                clearTimeout(state.timeoutTimer);
                clearTimeout(state.failCheckTimer);
                if (state.nprogressObserver) {
                    state.nprogressObserver.disconnect();
                    state.nprogressObserver = null;
                }

                if (state.phase === 'fetching' || state.phase === 'swapping') {
                    dismissAfterMinShow(seq);
                } else {
                    clearTimers();
                    removePortalImmediately();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                }

                attachAllTables();
            });

            window.addEventListener('offline', () => {
                if (state.phase === 'fetching') {
                    showRecovery(
                        state.targetUrl,
                        'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.'
                    );
                }
            });

            window.addEventListener('resize', () => {
                const portal = document.getElementById(PORTAL_ID);
                if (portal && state.route) {
                    positionPortal(portal, state.route.scope);
                }
            }, { passive: true });

            /* ================================================================
               In-Page Filament Table Body Skeleton (All 21 Resources)
               - Smart Threshold: 120ms delay + 200ms min-show + 150ms fade
               - Overlays ONLY tbody below thead: NEVER steals search/filter focus
               ================================================================ */
            const observedTables = new WeakSet();
            const tableStates = new WeakMap();

            const buildTableOverlay = (ctn) => {
                const table = ctn.querySelector('.fi-ta-table');
                const thead = table?.querySelector('thead');
                const tbody = table?.querySelector('tbody');
                const headerCells = thead ? Array.from(thead.querySelectorAll('tr:first-child > th')) : [];

                const colCount = Math.max(3, Math.min(8, headerCells.length || 5));
                const colWidths = headerCells.length
                    ? headerCells.slice(0, colCount).map((th) => {
                        const w = Math.round(th.getBoundingClientRect().width);
                        return w > 40 ? `${w}px` : 'minmax(4rem, 1fr)';
                    })
                    : Array.from({ length: colCount }, () => 'minmax(0, 1fr)');

                const ctnRect = ctn.getBoundingClientRect();
                const theadBottom = thead ? thead.getBoundingClientRect().bottom : ctnRect.top;
                const topOffset = Math.max(0, Math.round(theadBottom - ctnRect.top));
                const tbodyHeight = tbody ? Math.round(tbody.getBoundingClientRect().height) : 280;
                const rowCount = Math.max(4, Math.min(8, Math.round(tbodyHeight / 52) || 5));

                const overlay = document.createElement('div');
                overlay.className = 'admin-ta-skeleton-overlay';
                overlay.setAttribute('role', 'status');
                overlay.setAttribute('aria-busy', 'true');
                overlay.setAttribute('aria-label', 'Đang tải dữ liệu bảng');
                overlay.style.top = `${topOffset}px`;
                overlay.style.minHeight = `${Math.max(200, tbodyHeight)}px`;

                const sr = document.createElement('span');
                sr.className = 'fi-sr-only';
                sr.textContent = 'Đang tải dữ liệu bảng…';
                overlay.appendChild(sr);

                const widthsCycle = [78, 66, 86, 62, 74, 82, 58, 70];
                for (let r = 0; r < rowCount; r += 1) {
                    const row = document.createElement('div');
                    row.className = 'admin-ta-skeleton-row';
                    row.style.gridTemplateColumns = colWidths.join(' ');
                    for (let c = 0; c < colCount; c += 1) {
                        const bar = document.createElement('div');
                        const isBadgeCol = c === 2;
                        bar.className = isBadgeCol ? 'admin-shimmer admin-shimmer--pill' : 'admin-shimmer';
                        bar.style.height = isBadgeCol ? '1.35rem' : '0.88rem';
                        bar.style.width = isBadgeCol ? 'min(5.5rem, 85%)' : `${widthsCycle[(r + c) % widthsCycle.length]}%`;
                        row.appendChild(bar);
                    }
                    overlay.appendChild(row);
                }

                return overlay;
            };

            const attachTableObserver = (ctn) => {
                if (observedTables.has(ctn)) {
                    return;
                }
                observedTables.add(ctn);

                const tState = {
                    delayTimer: null,
                    hideTimer: null,
                    fadeTimer: null,
                    shownAt: 0,
                    overlay: null,
                };
                tableStates.set(ctn, tState);

                const clearTableTimers = () => {
                    clearTimeout(tState.delayTimer);
                    clearTimeout(tState.hideTimer);
                    clearTimeout(tState.fadeTimer);
                    tState.delayTimer = null;
                    tState.hideTimer = null;
                    tState.fadeTimer = null;
                };

                const removeTableOverlay = () => {
                    if (tState.overlay) {
                        tState.overlay.remove();
                        tState.overlay = null;
                    }
                    tState.shownAt = 0;
                    delete ctn.dataset.adminTaSkel;
                };

                const isTableBusy = () => (ctn.hasAttribute('aria-busy') && ctn.getAttribute('aria-busy') !== 'false')
                    || ctn.classList.contains('fi-ta-content-loading');

                const syncTableLoading = () => {
                    const busy = isTableBusy();

                    if (busy) {
                        clearTimeout(tState.hideTimer);
                        clearTimeout(tState.fadeTimer);
                        if (tState.overlay) {
                            tState.overlay.classList.remove('is-leaving');
                            return;
                        }
                        if (tState.delayTimer) {
                            return;
                        }
                        const mountTableOverlay = () => {
                            const stillBusy = ctn.isConnected && isTableBusy();
                            if (! stillBusy) {
                                return;
                            }
                            const overlay = buildTableOverlay(ctn);
                            ctn.dataset.adminTaSkel = 'visible';
                            ctn.appendChild(overlay);
                            tState.overlay = overlay;
                            tState.shownAt = performance.now();
                        };
                        if (TABLE_DELAY_MS <= 0) {
                            mountTableOverlay();
                        } else {
                            tState.delayTimer = setTimeout(() => {
                                tState.delayTimer = null;
                                mountTableOverlay();
                            }, TABLE_DELAY_MS);
                        }
                        return;
                    }

                    clearTimeout(tState.delayTimer);
                    tState.delayTimer = null;

                    if (! tState.overlay) {
                        return;
                    }

                    const elapsed = performance.now() - tState.shownAt;
                    const holdMs = isReducedMotion() ? 0 : Math.max(0, MIN_SHOW_MS - elapsed);

                    tState.hideTimer = setTimeout(() => {
                        if (! tState.overlay) {
                            return;
                        }
                        const records = ctn.querySelector('.fi-ta-records');
                        if (records && ! isReducedMotion()) {
                            records.classList.remove('admin-shimmer-fade-in');
                            void records.offsetWidth;
                            records.classList.add('admin-shimmer-fade-in');
                            setTimeout(() => records.classList.remove('admin-shimmer-fade-in'), FADE_MS + 40);
                        }

                        if (isReducedMotion()) {
                            removeTableOverlay();
                            return;
                        }

                        tState.overlay.classList.add('is-leaving');
                        tState.fadeTimer = setTimeout(() => {
                            removeTableOverlay();
                        }, FADE_MS);
                    }, holdMs);
                };

                const observer = new MutationObserver(syncTableLoading);
                observer.observe(ctn, {
                    attributes: true,
                    attributeFilter: ['aria-busy', 'class'],
                });
            };

            const attachAllTables = () => {
                document.querySelectorAll('.fi-ta-content-ctn').forEach(attachTableObserver);
            };

            attachAllTables();
            document.addEventListener('alpine:initialized', attachAllTables, { once: true });

            window.__shopeeAdminSkeleton = {
                resolveRoute,
                showRecovery,
                hide: () => {
                    clearTimers();
                    removePortalImmediately();
                    state.phase = 'idle';
                },
                attachTables: attachAllTables,
                timing: { DELAY_MS, TABLE_DELAY_MS, MIN_SHOW_MS, FADE_MS, TIMEOUT_MS },
            };
        })();
    </script>
@endif
