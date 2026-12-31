@if (filament()->auth()->check())
    @php
        $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
    @endphp

    {{-- These six labels are static page metadata; no page is mounted and no record is read. --}}
    <template id="admin-skel-page-descriptions">
        @foreach ([
            'analytics' => \App\Filament\Pages\Analytics::class,
            'profit' => \App\Filament\Pages\ExecutiveProfit::class,
            'import-report' => \App\Filament\Pages\ImportShopeeReport::class,
            'passkeys' => \App\Filament\Pages\AdminPasskeys::class,
            'seo-center' => \App\Filament\Pages\SeoCenter::class,
            'addlivetag' => \App\Filament\Pages\AddLiveTagTools::class,
        ] as $family => $pageClass)
            <span data-family="{{ $family }}">{{ (new $pageClass)->getSubheading() }}</span>
        @endforeach
    </template>

    <template id="admin-skel-settings-descriptions">
        @foreach (\App\Filament\Pages\ManageSettings::paletteEntries() as $entry)
            @php
                $slug = basename(parse_url($entry['url'], PHP_URL_PATH));
                $settingsMeta = new \App\Filament\Pages\ManageSettings;
                $settingsMeta->section = $slug;
            @endphp
            <span data-section="{{ $slug }}">{{ $settingsMeta->getSubheading() }}</span>
        @endforeach
    </template>
    <template id="admin-spa-skeleton-templates">
        {{-- Shared single live status region (one per mounted portal) --}}
        <div data-archetype="status" class="admin-skel-status fi-sr-only" role="status" aria-live="polite" aria-atomic="true">Đang tải nội dung trang…</div>

        {{-- 1. Dashboard (/admin — V2 2-column Operations Overview) --}}
        <div data-archetype="dashboard" class="admin-skel-stack admin-skel-overview" aria-hidden="true">
            <div class="admin-skel-ov-cols">
                <div class="admin-skel-ov-main">
                    <div class="admin-skel-head">
                        <div class="admin-skel-head-copy">
                            <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                            <div class="admin-shimmer" style="width: 12rem; height: 0.85rem;"></div>
                        </div>
                    </div>

                    <div class="admin-skel-notice-bar">
                        <div class="admin-shimmer admin-shimmer--circle" style="width: 1.1rem; height: 1.1rem; flex: none;"></div>
                        <div class="admin-shimmer" style="width: min(22rem, 62%); height: 0.9rem;"></div>
                        <div class="admin-shimmer" style="width: 7.5rem; height: 0.85rem; margin-left: auto;"></div>
                    </div>

                    <div class="admin-skel-section-head">
                        <div class="admin-shimmer" style="width: 9.5rem; height: 1.1rem;"></div>
                        <div class="admin-shimmer" style="width: 7rem; height: 0.85rem;"></div>
                    </div>

                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-tasks">
                        <div class="admin-skel-task-row admin-skel-task-row--hdr">
                            <div class="admin-shimmer" style="width: 5.5rem; height: 0.72rem;"></div>
                            <div class="admin-shimmer" style="width: 4.5rem; height: 0.72rem;"></div>
                            <div class="admin-shimmer" data-align="right" style="width: 4.5rem; height: 0.72rem;"></div>
                            <span></span>
                        </div>
                        @foreach ([78, 72, 64, 58, 66, 74, 62] as $rowW)
                            <div class="admin-skel-task-row">
                                <div class="admin-shimmer" style="width: {{ $rowW }}%; height: 0.9rem;"></div>
                                <div class="admin-shimmer" style="width: 4.25rem; height: 0.88rem;"></div>
                                <div class="admin-shimmer" data-align="right" style="width: min(8.5rem, 85%); height: 0.88rem;"></div>
                                <div class="admin-shimmer" style="width: 0.85rem; height: 0.85rem;"></div>
                            </div>
                        @endforeach
                    </div>

                    <div class="admin-skel-report-bar">
                        <div class="admin-shimmer" style="width: 6.5rem; height: 1.1rem;"></div>
                        <div class="admin-skel-segment">
                            @for ($p = 0; $p < 4; $p++)
                                <div class="admin-shimmer" style="width: 4.1rem; height: 1.85rem;"></div>
                            @endfor
                        </div>
                    </div>

                    <div class="admin-skel-section-head">
                        <div class="admin-shimmer" style="width: 11rem; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 6rem; height: 0.82rem;"></div>
                    </div>

                    @for ($plot = 0; $plot < 2; $plot++)
                        <div class="admin-shimmer--card admin-skel-sheet admin-skel-plot-card">
                            <div class="admin-skel-section-head">
                                <div class="admin-shimmer" style="width: 10.5rem; height: 0.88rem;"></div>
                                <div class="admin-shimmer" style="width: 7.5rem; height: 1.25rem;"></div>
                            </div>
                            <div class="admin-shimmer admin-skel-plot-area"></div>
                        </div>
                    @endfor

                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-profit-strip">
                        <div class="admin-skel-head-copy">
                            <div class="admin-shimmer" style="width: 6.5rem; height: 0.8rem;"></div>
                            <div class="admin-shimmer" style="width: 9.5rem; height: 1.35rem;"></div>
                        </div>
                        <div class="admin-shimmer" style="width: 9.5rem; height: 0.9rem;"></div>
                    </div>
                </div>

                <div class="admin-skel-ov-rail">
                    <div class="admin-skel-rail-section">
                        <div class="admin-shimmer" style="width: 8.5rem; height: 1.05rem;"></div>
                        @for ($r = 0; $r < 4; $r++)
                            <div class="admin-skel-rail-row">
                                <div class="admin-shimmer" style="width: 48%; height: 0.85rem;"></div>
                                <div class="admin-shimmer" style="width: 32%; height: 0.85rem;"></div>
                            </div>
                        @endfor
                    </div>
                    <div class="admin-skel-rail-section">
                        <div class="admin-shimmer" style="width: 9.5rem; height: 1.05rem;"></div>
                        @for ($r = 0; $r < 3; $r++)
                            <div class="admin-skel-rail-row">
                                <div class="admin-shimmer" style="width: 44%; height: 0.85rem;"></div>
                                <div class="admin-shimmer" style="width: 36%; height: 0.85rem;"></div>
                            </div>
                        @endfor
                    </div>
                    <div class="admin-skel-rail-section">
                        <div class="admin-shimmer" style="width: 7.5rem; height: 1.05rem;"></div>
                        @for ($r = 0; $r < 4; $r++)
                            <div class="admin-skel-rail-row">
                                <div class="admin-shimmer" style="width: 62%; height: 0.88rem;"></div>
                                <div class="admin-shimmer" style="width: 0.9rem; height: 0.9rem;"></div>
                            </div>
                        @endfor
                    </div>
                    <div class="admin-skel-rail-section">
                        <div class="admin-shimmer" style="width: 8.5rem; height: 1.05rem;"></div>
                        <div class="admin-shimmer" style="width: 90%; height: 0.84rem;"></div>
                        <div class="admin-shimmer" style="width: 64%; height: 0.84rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 2. Table (All 21 Resource index routes — desktop table + <=760px stacked label-value cards) --}}
        <div data-archetype="table" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13.5rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs" data-admin-skel-tabs hidden>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 5.5rem; height: 2.05rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 7rem; height: 2.05rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 6.5rem; height: 2.05rem;"></div>
                <div class="admin-shimmer admin-shimmer--pill" style="width: 7rem; height: 2.05rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-table-card">
                <div class="admin-skel-table-toolbar">
                    <div class="admin-shimmer" style="width: min(17.5rem, 100%); height: 2.15rem;"></div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 5.5rem; height: 2.15rem;"></div>
                        <div class="admin-shimmer" style="width: 5.5rem; height: 2.15rem;"></div>
                    </div>
                </div>
                <div class="admin-skel-table-desktop">
                    <div class="admin-skel-table-head">
                        <div class="admin-shimmer" style="width: min(16rem, 36%);"></div>
                    </div>
                    @foreach ([56, 43, 62, 48, 54, 41] as $width)
                        <div class="admin-skel-table-row">
                            <div class="admin-shimmer" style="width: {{ $width }}%;"></div>
                        </div>
                    @endforeach
                </div>
                <div class="admin-skel-table-mobile">
                    @for ($m = 0; $m < 4; $m++)
                        <div class="admin-skel-mobile-card" data-admin-skel-mobile-card>
                            <div class="admin-skel-mobile-card__head">
                                <div class="admin-shimmer" style="width: 46%; height: 0.95rem;"></div>
                                <div class="admin-shimmer admin-shimmer--pill" style="width: 5.25rem; height: 1.35rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__kv">
                                <div class="admin-shimmer" style="width: 34%; height: 0.78rem;"></div>
                                <div class="admin-shimmer" style="width: 48%; height: 0.86rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__kv">
                                <div class="admin-shimmer" style="width: 30%; height: 0.78rem;"></div>
                                <div class="admin-shimmer" style="width: 40%; height: 0.86rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__kv">
                                <div class="admin-shimmer" style="width: 36%; height: 0.78rem;"></div>
                                <div class="admin-shimmer" style="width: 38%; height: 0.86rem;"></div>
                            </div>
                            <div class="admin-skel-mobile-card__foot">
                                <div class="admin-shimmer" style="width: 5.5rem; height: 1.8rem;"></div>
                            </div>
                        </div>
                    @endfor
                </div>
                <div class="admin-skel-table-footer">
                    <div class="admin-shimmer" style="width: 10.5rem; height: 0.82rem;"></div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 5.5rem; height: 1.9rem;"></div>
                        <div class="admin-shimmer" style="width: 8.5rem; height: 1.9rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 3a. Detail (Read-only Resource /{id} infolist) --}}
        <div data-archetype="detail" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 16rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: 12rem; height: 0.86rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 7rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-skel-resource-grid">
                @for ($s = 0; $s < 2; $s++)
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                        <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                        <div class="admin-skel-kv-grid">
                            @for ($f = 0; $f < 6; $f++)
                                <div class="admin-skel-kv-item">
                                    <div class="admin-shimmer" style="width: 42%; height: 0.76rem;"></div>
                                    <div class="admin-shimmer" style="width: 76%; height: 0.96rem;"></div>
                                </div>
                            @endfor
                        </div>
                    </div>
                @endfor
            </div>
        </div>

        {{-- 3b. Withdrawal Detail (/admin/withdrawals/{id} — R3 safe verification order) --}}
        <div data-archetype="withdrawal-detail" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 17rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: 11rem; height: 0.86rem;"></div>
                </div>
            </div>
            <div class="admin-skel-resource-grid">
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-shimmer" style="width: 11rem; height: 1rem;"></div>
                    <div class="admin-skel-kv-grid">
                        @for ($f = 0; $f < 3; $f++)
                            <div class="admin-skel-kv-item">
                                <div class="admin-shimmer" style="width: 44%; height: 0.76rem;"></div>
                                <div class="admin-shimmer" style="width: 72%; height: 0.98rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-shimmer" style="width: 12.5rem; height: 1rem;"></div>
                    <div class="admin-skel-kv-grid">
                        @for ($f = 0; $f < 3; $f++)
                            <div class="admin-skel-kv-item">
                                <div class="admin-shimmer" style="width: 48%; height: 0.76rem;"></div>
                                <div class="admin-shimmer" style="width: 78%; height: 0.98rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-shimmer" style="width: 11.5rem; height: 1rem;"></div>
                    <div class="admin-skel-amounts-grid">
                        @for ($a = 0; $a < 3; $a++)
                            <div class="admin-skel-kv-item">
                                <div class="admin-shimmer" style="width: 54%; height: 0.78rem;"></div>
                                <div class="admin-shimmer" style="width: 68%; height: 1.25rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad" data-admin-skel-withdrawal-risk>
                    <div class="admin-shimmer" style="width: 11rem; height: 1rem;"></div>
                    <div class="admin-skel-kv-item"><div class="admin-shimmer" style="width: 70%; height: .95rem;"></div></div>
                </div>
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-shimmer" style="width: 13rem; height: 1rem;"></div>
                    <div class="admin-skel-vietqr-grid">
                        <div class="admin-skel-stack">
                            <div class="admin-shimmer" style="width: 82%; height: 0.92rem;"></div>
                            <div class="admin-shimmer" style="width: 68%; height: 0.92rem;"></div>
                            <div class="admin-shimmer" style="width: 74%; height: 0.92rem;"></div>
                        </div>
                        <div class="admin-shimmer admin-skel-qr-box"></div>
                    </div>
                </div>
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-decision-bar">
                    <div class="admin-shimmer" style="width: 10.5rem; height: 2.35rem;"></div>
                    <div class="admin-shimmer" style="width: 11.5rem; height: 2.35rem;"></div>
                </div>
            </div>
        </div>

        {{-- 3c. Form (Resource /create, /{id}/edit) --}}
        <div data-archetype="form" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 16rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 7.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-skel-resource-grid">
                @for ($s = 0; $s < 2; $s++)
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                        <div class="admin-skel-head-copy">
                            <div class="admin-shimmer" style="width: 13rem; height: 1.05rem;"></div>
                            <div class="admin-shimmer" style="width: min(26rem, 85%); height: 0.8rem;"></div>
                        </div>
                        <div class="admin-skel-form-grid">
                            @for ($f = 0; $f < 4; $f++)
                                <div class="admin-skel-field">
                                    <div class="admin-shimmer" style="width: 44%; height: 0.82rem;"></div>
                                    <div class="admin-shimmer" style="width: 100%; height: 2.35rem;"></div>
                                </div>
                            @endfor
                        </div>
                    </div>
                @endfor
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-sticky-bar">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 10.5rem; height: 1.45rem;"></div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 6.5rem; height: 2.25rem;"></div>
                        <div class="admin-shimmer" style="width: 8.5rem; height: 2.25rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 4a. Admin Personal Settings (/admin/admin-settings — left rows + right sticky preview card) --}}
        <div data-archetype="admin-settings" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 12rem; height: 1.75rem;"></div>
                    <div class="admin-skel-heading-meta"><span class="admin-shimmer" style="width: 14rem; height: 0.75rem;"></span></div>
                </div>
            </div>
            <div class="admin-skel-admin-settings-grid">
                <div class="admin-skel-settings-rows">
                    @foreach ([5, 3, 2] as $rowCount)
                        <div class="admin-skel-settings-group">
                            <div class="admin-shimmer" style="width: 8.5rem; height: 1.1rem;"></div>
                            @for ($r = 0; $r < $rowCount; $r++)
                                <div class="admin-skel-setting-row">
                                    <div class="admin-skel-head-copy">
                                        <div class="admin-shimmer" style="width: 9rem; height: 0.92rem;"></div>
                                        <div class="admin-shimmer" style="width: 14rem; height: 0.78rem;"></div>
                                    </div>
                                    <div class="admin-shimmer" style="width: 13.5rem; height: 2.15rem;"></div>
                                </div>
                            @endfor
                        </div>
                    @endforeach
                    <div class="admin-skel-savebar">
                        <div class="admin-shimmer" style="width: 10rem; height: 2rem;"></div>
                        <div class="admin-skel-head-actions">
                            <div class="admin-shimmer" style="width: 4.5rem; height: 2.2rem;"></div>
                            <div class="admin-shimmer" style="width: 7.5rem; height: 2.2rem;"></div>
                        </div>
                    </div>
                </div>
                <div class="admin-skel-settings-preview">
                    <div class="admin-shimmer" style="width: 7rem; height: 1.1rem;"></div>
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-preview-card">
                        <div class="admin-skel-head-copy">
                            <div class="admin-shimmer" style="width: 8rem; height: 1rem;"></div>
                            <div class="admin-shimmer" style="width: 13rem; height: 0.8rem;"></div>
                        </div>
                        <div class="admin-skel-rail-row">
                            <div class="admin-shimmer" style="width: 40%; height: 0.84rem;"></div>
                            <div class="admin-shimmer admin-shimmer--pill" style="width: 5rem; height: 1.25rem;"></div>
                        </div>
                        <div class="admin-skel-rail-row">
                            <div class="admin-shimmer" style="width: 36%; height: 0.84rem;"></div>
                            <div class="admin-shimmer" style="width: 5.5rem; height: 0.92rem;"></div>
                        </div>
                        <div class="admin-shimmer" style="width: 100%; height: 2.2rem;"></div>
                        <div class="admin-skel-rail-row">
                            <div class="admin-shimmer" style="width: 6.2rem; height: 2.15rem;"></div>
                            <div class="admin-shimmer" style="width: 6.5rem; height: 0.86rem;"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 4b. System Settings Full (Navigating INTO /admin/manage-settings* from outside) --}}
        <div data-archetype="settings" class="admin-skel-stack" aria-hidden="true">
            <div class="fi-page-sub-navigation-dropdown admin-skel-settings-picker"><div class="fi-dropdown-trigger"><x-filament::button color="gray" tag="span" tabindex="-1"><span class="admin-shimmer" style="width:7rem;height:.85rem"></span></x-filament::button></div></div>
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                    <div class="admin-shimmer" style="width: min(32rem, 88%); height: 0.88rem;"></div>
                </div>
            </div>
            <div class="admin-skel-settings-grid">
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-subnav">
                    @foreach (collect(\App\Filament\Pages\ManageSettings::paletteEntries())->groupBy('group') as $settingsGroup)
                        <div class="admin-skel-subnav-group">
                            <div class="admin-shimmer" style="width: 60%; height: 0.75rem;"></div>
                            @foreach ($settingsGroup as $sectionItem)
                                <div class="admin-shimmer" style="width: 88%; height: 2rem;"></div>
                            @endforeach
                        </div>
                    @endforeach
                </div>

                <div class="admin-skel-stack">
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-status-banner">
                        <div class="admin-shimmer" style="width: 14rem; height: 0.95rem;"></div>
                        <div class="admin-shimmer" style="width: 78%; height: 0.8rem;"></div>
                    </div>
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                        <div class="admin-shimmer" style="width: 14rem; height: 1.05rem;"></div>
                        <div class="admin-skel-form-grid">
                            @for ($f = 0; $f < 4; $f++)
                                <div class="admin-skel-field">
                                    <div class="admin-shimmer" style="width: 48%; height: 0.82rem;"></div>
                                    <div class="admin-shimmer" style="width: 100%; height: 2.35rem;"></div>
                                    <div class="admin-shimmer" style="width: 74%; height: 0.72rem;"></div>
                                </div>
                            @endfor
                        </div>
                    </div>
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-sticky-bar">
                        <div class="admin-shimmer admin-shimmer--pill" style="width: 12rem; height: 1.65rem;"></div>
                        <div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 4c. System Settings Inner Pane ONLY (Navigating BETWEEN /admin/manage-settings/* sections) --}}
        <div data-archetype="settings-pane" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head admin-skel-pane-heading"><div class="admin-skel-head-copy"><div class="admin-shimmer" style="width:13rem;height:1.75rem"></div></div></div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-status-banner">
                <div class="admin-shimmer" style="width: 14rem; height: 0.95rem;"></div>
                <div class="admin-shimmer" style="width: 76%; height: 0.8rem;"></div>
            </div>
            @for ($s = 0; $s < 2; $s++)
                <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 15rem; height: 1.05rem;"></div>
                        <div class="admin-shimmer" style="width: min(30rem, 85%); height: 0.8rem;"></div>
                    </div>
                    <div class="admin-skel-form-grid">
                        @for ($f = 0; $f < 4; $f++)
                            <div class="admin-skel-field">
                                <div class="admin-shimmer" style="width: 46%; height: 0.82rem;"></div>
                                <div class="admin-shimmer" style="width: 100%; height: 2.35rem;"></div>
                                <div class="admin-shimmer" style="width: 70%; height: 0.72rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            @endfor
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-sticky-bar">
                <div class="admin-shimmer admin-shimmer--pill" style="width: 12rem; height: 1.65rem;"></div>
                <div class="admin-shimmer" style="width: 9rem; height: 2.35rem;"></div>
            </div>
        </div>

        {{-- 5. Shopee API & Data (/admin/shopee-api-data — context + 4 tabs + query inputs + results) --}}
        <div data-archetype="shopee-api" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-head">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 12.5rem; height: 1rem;"></div>
                        <div class="admin-skel-head-actions">
                            <div class="admin-shimmer admin-shimmer--pill" style="width: 10rem; height: 1.4rem;"></div>
                            <div class="admin-shimmer admin-shimmer--pill" style="width: 9.5rem; height: 1.4rem;"></div>
                        </div>
                    </div>
                    <div class="admin-shimmer" style="width: 10rem; height: 1rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 5.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 6.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 6.5rem; height: 2.2rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1.02rem;"></div>
                <div class="admin-skel-api-filters">
                    @for ($f = 0; $f < 4; $f++)
                        <div class="admin-skel-field">
                            <div class="admin-shimmer" style="width: 52%; height: 0.78rem;"></div>
                            <div class="admin-shimmer" style="width: 100%; height: 2.3rem;"></div>
                        </div>
                    @endfor
                </div>
                <div class="admin-shimmer" style="width: 10rem; height: 2.25rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 7.5rem;"></div>
            </div>
        </div>

        {{-- 6. Shopee Commission Check (/admin/shopee-commission-check) --}}
        <div data-archetype="commission-check" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 16rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-list-row">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 11rem; height: 0.92rem;"></div>
                        <div class="admin-shimmer" style="width: 16rem; height: 0.78rem;"></div>
                    </div>
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 9rem; height: 1.4rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 10rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.45rem;"></div>
                </div>
                <div class="admin-shimmer" style="width: 10.5rem; height: 2.3rem;"></div>
                <div class="admin-skel-kv-grid">
                    <div class="admin-skel-kv-item">
                        <div class="admin-shimmer" style="width: 55%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.4rem;"></div>
                    </div>
                    <div class="admin-skel-kv-item">
                        <div class="admin-shimmer" style="width: 58%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.4rem;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 7. Analytics & Tools (compat fallback archetype) --}}
        <div data-archetype="analytics-tools" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 9.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
            </div>
            <div class="admin-skel-kpi-grid">
                @for ($i = 0; $i < 4; $i++)
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 60%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.5rem;"></div>
                        <div class="admin-shimmer" style="width: 75%; height: 0.75rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 11rem;"></div>
            </div>
        </div>

        {{-- 8. Compact Card (/admin/gmail-smtp) --}}
        <div data-archetype="compact-card" class="admin-skel-stack admin-skel-compact-wrap" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 11rem; height: 1.05rem;"></div>
                    <div class="admin-shimmer" style="width: min(30rem, 90%); height: 0.82rem;"></div>
                </div>
                <div class="admin-skel-list-row">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 7.5rem; height: 1.45rem;"></div>
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 10rem; height: 1.35rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 9rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.4rem;"></div>
                </div>
                <div class="admin-skel-field">
                    <div class="admin-shimmer" style="width: 8rem; height: 0.85rem;"></div>
                    <div class="admin-shimmer" style="width: 100%; height: 2.4rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 10.5rem; height: 2.3rem;"></div>
                </div>
            </div>
        </div>

        {{-- 9. Analytics (/admin/analytics) --}}
        <div data-archetype="analytics" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 9rem; height: 2.2rem;"></div>
                </div>
            </div>
            @include('filament.partials.admin-skeleton-report-period', ['heading' => 'Khoảng thời gian'])
            <div class="shopee-admin-analytics__metrics">
                @for ($i = 0; $i < 7; $i++)
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 60%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 68%; height: 1.55rem;"></div>
                        <div class="admin-shimmer" style="width: 75%; height: 0.75rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 12.5rem;"></div>
            </div>
        </div>

        {{-- 10. Executive Profit (/admin/executive-profit) --}}
        <div data-archetype="profit" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 17rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="shopee-admin-settings__status admin-shimmer--card" data-admin-skel-margin>
                <div class="shopee-admin-settings__status-header">
                    <span class="admin-shimmer" style="width: 38%; height: 1.3rem;"></span>
                    <span class="admin-shimmer" style="width: 24%; height: 1.3rem;"></span>
                </div>
                <span class="admin-shimmer" style="width: 65%; height: 1.3rem;"></span>
            </div>
            @include('filament.partials.admin-skeleton-report-period', ['heading' => 'Kỳ báo cáo & Xuất dữ liệu'])
            <div class="shopee-admin-analytics__metrics">
                @for ($i = 0; $i < 6; $i++)
                    <div class="admin-shimmer--card admin-skel-sheet admin-skel-kpi-card">
                        <div class="admin-shimmer" style="width: 62%; height: 0.82rem;"></div>
                        <div class="admin-shimmer" style="width: 70%; height: 1.55rem;"></div>
                        <div class="admin-shimmer" style="width: 78%; height: 0.75rem;"></div>
                    </div>
                @endfor
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 11.5rem;"></div>
            </div>
        </div>

        {{-- 11. SEO Center (/admin/seo-center) --}}
        <div data-archetype="seo-center" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 9rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 11.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 9.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 8rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 6rem;"></div>
            </div>
        </div>

        {{-- 12. Import Report (/admin/import-shopee-report) --}}
        <div data-archetype="import-report" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 5.5rem;"></div>
                <div class="admin-skel-list-row">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 11.5rem; height: 1.45rem;"></div>
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.25rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 10rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 8.5rem;"></div>
            </div>
        </div>

        {{-- 13. AddLiveTag Tools (/admin/addlivetag-tools) --}}
        <div data-archetype="addlivetag" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 15rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-skel-tabs">
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 9.5rem; height: 2.2rem;"></div>
                <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-api-filters">
                    @for ($f = 0; $f < 3; $f++)
                        <div class="admin-skel-field">
                            <div class="admin-shimmer" style="width: 48%; height: 0.8rem;"></div>
                            <div class="admin-shimmer" style="width: 100%; height: 2.3rem;"></div>
                        </div>
                    @endfor
                </div>
                <div class="admin-shimmer" style="width: 100%; height: 10.5rem;"></div>
            </div>
        </div>

        {{-- 14. Passkeys (/admin/passkeys) --}}
        <div data-archetype="passkeys" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
                <div class="admin-skel-head-actions">
                    <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 12rem; height: 1.05rem;"></div>
                <div class="admin-shimmer" style="width: min(30rem, 90%); height: 0.82rem;"></div>
                <div class="admin-skel-list-row">
                    <div class="admin-shimmer admin-shimmer--pill" style="width: 8rem; height: 1.45rem;"></div>
                    <div class="admin-shimmer" style="width: 9.5rem; height: 2.25rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 10rem; height: 1rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 4.5rem;"></div>
            </div>
        </div>

        {{-- 15. Shopee Browser Worker (/admin/shopee-browser-worker) --}}
        <div data-archetype="worker" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 14rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-skel-head">
                    <div class="admin-skel-head-copy">
                        <div class="admin-shimmer" style="width: 12.5rem; height: 1.02rem;"></div>
                        <div class="admin-skel-head-actions">
                            <div class="admin-shimmer admin-shimmer--pill" style="width: 8rem; height: 1.45rem;"></div>
                            <div class="admin-shimmer admin-shimmer--pill" style="width: 7rem; height: 1.45rem;"></div>
                        </div>
                    </div>
                    <div class="admin-skel-head-actions">
                        <div class="admin-shimmer" style="width: 8.5rem; height: 2.2rem;"></div>
                        <div class="admin-shimmer" style="width: 7.5rem; height: 2.2rem;"></div>
                    </div>
                </div>
                <div class="admin-shimmer" style="width: min(26rem, 90%); height: 0.82rem;"></div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-card-pad">
                <div class="admin-shimmer" style="width: 11rem; height: 1.02rem;"></div>
                <div class="admin-shimmer" style="width: 100%; height: 4.5rem;"></div>
            </div>
        </div>

        {{-- 16. Minimal Fallback (unknown admin routes) --}}
        <div data-archetype="minimal" class="admin-skel-stack" aria-hidden="true">
            <div class="admin-skel-head">
                <div class="admin-skel-head-copy">
                    <div class="admin-shimmer" style="width: 13rem; height: 1.75rem;"></div>
                </div>
            </div>
            <div class="admin-shimmer--card admin-skel-sheet admin-skel-minimal-card">
                <div class="admin-shimmer" style="width: min(22rem, 75%); height: 0.95rem;"></div>
                <div class="admin-shimmer" style="width: min(32rem, 92%); height: 0.82rem;"></div>
                <div class="admin-shimmer" style="width: min(18rem, 60%); height: 0.82rem;"></div>
            </div>
        </div>

        {{-- Error / Timeout / Session-Expired Recovery Template --}}
        <div data-archetype="error" class="admin-skel-recovery" role="alert" tabindex="-1">
            <span class="admin-skel-recovery__badge" data-admin-skel-error-badge>Kết nối bị gián đoạn</span>
            <h2 class="admin-skel-recovery__title" data-admin-skel-error-title>Không thể tải trang</h2>
            <p class="admin-skel-recovery__body" data-admin-skel-error-detail>
                Trang quản trị phản hồi quá lâu hoặc kết nối mạng tạm thời gián đoạn. Vui lòng thử lại hoặc tải lại toàn bộ trang.
            </p>
            <div class="admin-skel-recovery__actions">
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-retry>
                    Thử lại
                </button>
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-login hidden>
                    Đăng nhập lại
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

            const DELAY_MS = 150;
            const TABLE_DELAY_MS = 150;
            const MIN_SHOW_MS = 0;
            const FADE_MS = 120;
            const LONG_LOAD_MS = 5000;
            const TIMEOUT_MS = 15000;
            const PORTAL_ID = 'admin-spa-skeleton-portal';

            const TABBED_TABLE_SLUGS = new Set([
                'cashback-orders',
                'privacy-requests',
                'referrals',
                'vip-subscriptions',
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
                'admin-settings': 'admin-settings',
                'analytics': 'analytics',
                'executive-profit': 'profit',
                'seo-center': 'seo-center',
                'import-shopee-report': 'import-report',
                'addlivetag-tools': 'addlivetag',
                'passkeys': 'passkeys',
                'shopee-browser-worker': 'worker',
                'shopee-api-data': 'shopee-api',
                'shopee-commission-check': 'commission-check',
                'gmail-smtp': 'compact-card',
            };

            const ARCHETYPE_STATUS_LABELS = {
                'dashboard': 'Đang tải tổng quan vận hành…',
                'table': 'Đang tải danh sách dữ liệu…',
                'detail': 'Đang tải chi tiết bản ghi…',
                'withdrawal-detail': 'Đang tải chi tiết lệnh rút tiền…',
                'form': 'Đang tải biểu mẫu…',
                'admin-settings': 'Đang tải cài đặt admin…',
                'settings': 'Đang tải trung tâm cài đặt…',
                'settings-pane': 'Đang chuyển mục cài đặt…',
                'shopee-api': 'Đang tải API và dữ liệu Shopee…',
                'commission-check': 'Đang tải công cụ tra cứu hoa hồng…',
                'analytics': 'Đang tải thống kê tăng trưởng…',
                'profit': 'Đang tải báo cáo lợi nhuận…',
                'seo-center': 'Đang tải trung tâm SEO…',
                'import-report': 'Đang tải nhập báo cáo Shopee…',
                'addlivetag': 'Đang tải công cụ AddLiveTag…',
                'passkeys': 'Đang tải bảo mật tài khoản…',
                'worker': 'Đang tải trình duyệt Shopee…',
                'compact-card': 'Đang tải cấu hình…',
                'minimal': 'Đang tải nội dung trang…',
            };

            const makeAbortError = (message = 'Admin SPA navigation aborted') => {
                try {
                    return new DOMException(message, 'AbortError');
                } catch {
                    const err = new Error(message);
                    err.name = 'AbortError';
                    return err;
                }
            };

            const isAbortError = (error) => Boolean(error && error.name === 'AbortError');

            const normalizePath = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const clean = parsed.pathname.replace(/\/+$/, '');
                    return clean === '' ? '/' : clean;
                } catch {
                    return '/admin';
                }
            };

            const normalizeUri = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const cleanPath = parsed.pathname.replace(/\/+$/, '') || '/';
                    return cleanPath + parsed.search;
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
                    return { archetype: 'minimal', scope: 'main', hasTabs: false };
                }

                const slug = match[1];
                const rest = match[2] || '';

                if (SLUG_ARCHETYPES[slug]) {
                    return { archetype: SLUG_ARCHETYPES[slug], scope: 'main', hasTabs: false };
                }

                if (RESOURCE_SLUGS.has(slug)) {
                    if (rest === '') {
                        return {
                            archetype: 'table',
                            scope: 'main',
                            hasTabs: TABBED_TABLE_SLUGS.has(slug),
                        };
                    }
                    if (rest === 'create' || rest.endsWith('/edit')) {
                        return { archetype: 'form', scope: 'main', hasTabs: false };
                    }
                    if (slug === 'withdrawals') {
                        return { archetype: 'withdrawal-detail', scope: 'main', hasTabs: false };
                    }
                    return { archetype: 'detail', scope: 'main', hasTabs: false };
                }

                return { archetype: 'minimal', scope: 'main', hasTabs: false };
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
                return document.getElementById('fi-main-content')
                    || document.querySelector('main.fi-main')
                    || document.querySelector('.fi-main-ctn');
            };

            const inFlightByUri = new Map();
            const suppressFallbackCounts = new Map();
            const recentPrefetchErrors = new Map();
            const lockedTargets = new Set();

            const state = {
                seq: 0,
                phase: 'idle',
                activeIntent: null,
                recoveryHistory: null,
                recoveryAction: 0,
                targetUrl: '',
                route: null,
                lastCommittedUrl: window.location.href,
                triggerElement: null,
                delayTimer: null,
                longLoadTimer: null,
                timeoutTimer: null,
                fadeTimer: null,
                shownAt: 0,
                resizeObserver: null,
            };

            const clearTimers = () => {
                clearTimeout(state.delayTimer);
                clearTimeout(state.longLoadTimer);
                clearTimeout(state.timeoutTimer);
                clearTimeout(state.fadeTimer);
                state.delayTimer = null;
                state.longLoadTimer = null;
                state.timeoutTimer = null;
                state.fadeTimer = null;
            };

            const disconnectResizeObserver = () => {
                if (state.resizeObserver) {
                    state.resizeObserver.disconnect();
                    state.resizeObserver = null;
                }
            };

            let lockedMobileSettingsHeader = null;
            const unlockAllTargets = () => {
                if (lockedMobileSettingsHeader) {
                    lockedMobileSettingsHeader.inert = false;
                    lockedMobileSettingsHeader = null;
                }
                lockedTargets.forEach((el) => {
                    if (! el) {
                        return;
                    }
                    el.inert = false;
                    el.removeAttribute('inert');
                    el.removeAttribute('aria-busy');
                    delete el.dataset.adminSkelLocked;
                    delete el.dataset.adminSkelBusy;
                });
                lockedTargets.clear();

                document.querySelectorAll('[data-admin-skel-locked], [data-admin-skel-busy]').forEach((el) => {
                    el.inert = false;
                    el.removeAttribute('inert');
                    el.removeAttribute('aria-busy');
                    delete el.dataset.adminSkelLocked;
                    delete el.dataset.adminSkelBusy;
                });
            };

            const markBusyOnly = (scope) => {
                const target = getTargetContainer(scope);
                if (! target) {
                    return null;
                }
                target.setAttribute('aria-busy', 'true');
                target.dataset.adminSkelBusy = 'true';
                lockedTargets.add(target);
                return target;
            };

            const lockTargetRegion = (scope, focusTarget) => {
                const target = getTargetContainer(scope);
                if (! target) {
                    return null;
                }

                // On mobile the target section's action bar also changes, but the picker stays usable.
                const mobileHead = scope === 'settings-pane' && window.matchMedia('(max-width: 767px)').matches
                    ? document.querySelector('.fi-page-has-sub-navigation .fi-header') : null;
                // Move focus OUT of the covered region BEFORE setting inert = true.
                const active = document.activeElement;
                if (active && (target.contains(active) || mobileHead?.contains(active))) {
                    if (focusTarget && typeof focusTarget.focus === 'function') {
                        focusTarget.focus({ preventScroll: true });
                    } else if (active instanceof HTMLElement) {
                        active.blur();
                    }
                }

                target.setAttribute('aria-busy', 'true');
                target.dataset.adminSkelBusy = 'true';
                target.dataset.adminSkelLocked = 'true';
                if (mobileHead && !mobileHead.inert) {
                    mobileHead.inert = true;
                    lockedMobileSettingsHeader = mobileHead;
                }
                target.inert = true;
                lockedTargets.add(target);
                return target;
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
                const pane = scope === 'settings-pane';
                // Desktop retains its separate sidebar. On mobile the reusable picker precedes
                // the section-specific heading/actions; cover that heading and the fields, not the picker.
                const mobileHeader = pane && window.matchMedia('(max-width: 767px)').matches
                    ? document.querySelector('.fi-page-has-sub-navigation .fi-header') : null;
                const top = pane ? Math.max(topbarBottom, mobileHeader?.getBoundingClientRect().top ?? rect.top) : topbarBottom;
                portal.style.top = `${top}px`;
                portal.style.left = `${Math.max(0, rect.left)}px`;
                portal.style.width = `${Math.max(0, rect.width)}px`;
                portal.style.bottom = pane ? `${Math.max(0, window.innerHeight - rect.bottom)}px` : '0px';
            };

            const observeTargetGeometry = (portal, scope) => {
                disconnectResizeObserver();
                if (typeof ResizeObserver !== 'function') {
                    return;
                }
                const target = getTargetContainer(scope);
                if (! target) {
                    return;
                }
                state.resizeObserver = new ResizeObserver(() => {
                    const current = document.getElementById(PORTAL_ID);
                    if (current && state.route) {
                        positionPortal(current, state.route.scope);
                    }
                });
                state.resizeObserver.observe(target);
            };

            const getPortalHost = () => document.body || document.documentElement;

            const getOrCreatePortal = (scope) => {
                let portal = document.getElementById(PORTAL_ID);
                const host = getPortalHost();
                if (! portal) {
                    portal = document.createElement('div');
                    portal.id = PORTAL_ID;
                    portal.className = 'admin-spa-skeleton-portal';
                    portal.setAttribute('tabindex', '-1');
                    host.appendChild(portal);
                } else if (portal.parentNode !== host) {
                    host.appendChild(portal);
                }
                portal.classList.remove('is-leaving');
                delete portal.dataset.adminSkelLong;
                portal.dataset.adminSkeletonScope = scope;
                positionPortal(portal, scope);
                observeTargetGeometry(portal, scope);
                return portal;
            };

            const removePortalImmediately = () => {
                disconnectResizeObserver();
                const portal = document.getElementById(PORTAL_ID);
                if (portal) {
                    portal.remove();
                }
                state.shownAt = 0;
            };

            const addFallbackSuppression = (uri) => {
                const next = (suppressFallbackCounts.get(uri) || 0) + 1;
                suppressFallbackCounts.set(uri, next);
                setTimeout(() => {
                    const cur = suppressFallbackCounts.get(uri) || 0;
                    if (cur <= 1) {
                        suppressFallbackCounts.delete(uri);
                    } else {
                        suppressFallbackCounts.set(uri, cur - 1);
                    }
                }, 400);
            };

            const consumeFallbackSuppression = (uri) => {
                const cur = suppressFallbackCounts.get(uri) || 0;
                if (cur <= 0) {
                    return false;
                }
                if (cur === 1) {
                    suppressFallbackCounts.delete(uri);
                } else {
                    suppressFallbackCounts.set(uri, cur - 1);
                }
                return true;
            };

            const cancelTrackedEntry = (entry) => {
                if (! entry || entry.cancelled) {
                    return;
                }
                entry.cancelled = true;
                if (entry.startedAsPrefetch) {
                    addFallbackSuppression(entry.uri);
                }
                try {
                    entry.controller.abort();
                } catch {
                    // Ignore controller abort errors.
                }
                entry.cancelReject(makeAbortError());
            };

            const cancelIntent = (intent) => {
                if (! intent || intent.cancelled) {
                    return;
                }
                intent.cancelled = true;
                intent.entries.forEach((entry) => cancelTrackedEntry(entry));
                intent.entries.clear();
            };

            const cancelActiveIntent = () => {
                if (state.activeIntent) {
                    cancelIntent(state.activeIntent);
                    state.activeIntent = null;
                }
            };

            const bindExistingPrefetchesToIntent = (intent) => {
                const set = inFlightByUri.get(intent.uri);
                if (! set) {
                    return;
                }
                set.forEach((entry) => {
                    if (! entry.cancelled && ! entry.intent) {
                        entry.intent = intent;
                        intent.entries.add(entry);
                    }
                });
            };

            const recordPrefetchFailure = (uri, info) => {
                recentPrefetchErrors.set(uri, {
                    ...info,
                    expiresAt: performance.now() + 650,
                });
            };

            const consumePrefetchFailure = (uri) => {
                const hit = recentPrefetchErrors.get(uri);
                if (! hit) {
                    return null;
                }
                recentPrefetchErrors.delete(uri);
                if (performance.now() > hit.expiresAt) {
                    return null;
                }
                return hit;
            };

            // Ephemeral layout only: never retain header text, row values or user records.
            // A target not seen in this tab gets a neutral row group, not six invented columns.
            const knownShapes = new Map();
            const shapeKey = (url) => normalizePath(url) + '|' + window.innerWidth
                + '|' + (document.querySelector('main.fi-main')?.clientWidth || 0)
                + '|' + getComputedStyle(document.body).fontSize;

            const rememberShape = (key, shape) => {
                knownShapes.delete(key);
                if (knownShapes.size >= 64) knownShapes.delete(knownShapes.keys().next().value);
                knownShapes.set(key, { ...shape, seenAt: performance.now() });
            };

            const rememberVisibleShape = () => {
                if (document.getElementById(PORTAL_ID)) {
                    return;
                }
                const main = getTargetContainer('main');
                if (! main) {
                    return;
                }
                // Native back/forward can update location before Livewire swaps the old page.
                const key = shapeKey(state.lastCommittedUrl || window.location.href);
                const overview = main.querySelector('[data-admin-page="overview"]');
                if (overview) {
                    rememberShape(key, { hasNotice: Boolean(overview.querySelector('.admin-notice')) });
                    return;
                }
                const table = main.querySelector('.fi-ta-content-ctn .fi-ta-table');
                if (! table?.tHead || ! table.tBodies.length) {
                    return;
                }
                const headers = Array.from(table.tHead.rows).reverse()
                    .map((row) => Array.from(row.cells).filter((c) => c.getBoundingClientRect().width > 2))
                    .find((cells) => cells.length);
                if (! headers) {
                    return;
                }
                const sample = Array.from(table.tBodies[0].rows[0]?.cells || [])
                    .filter((cell) => cell.getBoundingClientRect().width > 2);
                const columns = headers.map((cell, i) => ({
                    width: cell.getBoundingClientRect().width,
                    right: isRightAlignedCell(cell, sample[i]),
                    badge: isBadgeCell(sample[i]),
                }));
                const tabWidths = Array.from(main.querySelectorAll('.fi-tabs .fi-tabs-item'))
                    .map((tab) => tab.getBoundingClientRect().width).filter((width) => width > 2);
                const actions = Array.from(main.querySelectorAll('.fi-header .fi-header-actions-ctn .fi-btn'))
                    .map(button => button.getBoundingClientRect()).filter(rect => rect.width > 2 && rect.height > 2)
                    .map(({width,height}) => ({width,height}));
                rememberShape(key, { columns, tabWidths, actions });
            };

            window.addEventListener('livewire:navigate', rememberVisibleShape, true);

            const applyKnownShape = (visual, archetype, tabs) => {
                const shape = knownShapes.get(shapeKey(state.targetUrl || window.location.href));
                const fresh = shape && performance.now() - shape.seenAt < 300000;
                if (archetype === 'dashboard') {
                    if (! fresh || ! shape.hasNotice) {
                        visual.querySelector('.admin-skel-notice-bar')?.remove();
                    }
                    return;
                }
                if (archetype !== 'table') {
                    return;
                }
                const columns = fresh && shape.columns?.length ? shape.columns : [];
                const tabWidths = fresh ? shape.tabWidths : null;
                if (fresh && shape.actions) {
                    const group = visual.querySelector(':scope > .admin-skel-head > .admin-skel-head-actions');
                    if (group) {
                        if (!shape.actions.length) group.remove();
                        else {
                            group.parentElement.dataset.adminRealActions = '';
                            group.replaceChildren(...shape.actions.map(({width,height}) => {
                                const placeholder = document.createElement('span');
                                placeholder.className = 'admin-shimmer';
                                placeholder.style.cssText = `width:${width}px;height:${height}px`;
                                return placeholder;
                            }));
                        }
                    }
                }
                if (tabs && tabWidths) {
                    tabs.hidden = ! tabWidths.length;
                    tabs.replaceChildren(...tabWidths.map((width) => {
                        const bar = document.createElement('div');
                        bar.className = 'admin-shimmer admin-shimmer--pill';
                        bar.style.cssText = `width:${width}px;height:2.05rem`;
                        return bar;
                    }));
                }
                visual.querySelectorAll('.admin-skel-table-head, .admin-skel-table-row').forEach((row) => {
                    if (! columns.length) {
                        return;
                    }
                    row.dataset.observedColumns = 'true';
                    row.style.gridTemplateColumns = columns.map(({width}) => width + 'px').join(' ');
                    const header = row.classList.contains('admin-skel-table-head');
                    row.replaceChildren(...columns.map(({right, badge}) => {
                        const bar = document.createElement('div');
                        bar.className = !header && badge ? 'admin-shimmer admin-shimmer--pill' : 'admin-shimmer';
                        if (right) bar.dataset.align = 'right';
                        return bar;
                    }));
                });
            };

            const mountArchetype = (route) => {
                const visual = getTemplateNode(route.archetype) || getTemplateNode('minimal');
                if (! visual) {
                    return;
                }

                const tabsEl = visual.querySelector('[data-admin-skel-tabs]');
                if (tabsEl) {
                    tabsEl.hidden = ! route.hasTabs;
                }

                const isSettings = ['settings','settings-pane'].includes(route.archetype);
                const section = isSettings ? normalizePath(state.targetUrl || window.location.href).split('/').pop() : '';
                const head = visual.querySelector(':scope > .admin-skel-head');
                if (head && (['worker','seo-center'].includes(route.archetype) || (isSettings && section === 'telegram'))) {
                    // These pages have a dedicated header control group, unlike read-only reports.
                    // The visual is inert: never evaluate worker state or invoke action callbacks.
                    head.dataset.adminRealActions = '';
                    const actions = document.createElement('div');
                    actions.className = 'admin-skel-head-actions';
                    for (let i=0; i<(route.archetype === 'seo-center' ? 2 : 1); i++) {
                        const button = document.createElement('span');
                        button.className = 'fi-btn admin-skel-real-action';
                        button.textContent = '\u00a0'; // native button line box, without actionable content
                        actions.appendChild(button);
                    }
                    head.appendChild(actions);
                }
                const copy = head?.querySelector('.admin-skel-head-copy');
                const descriptions = document.getElementById('admin-skel-page-descriptions')?.content;
                const wording = isSettings
                    ? Array.from(document.getElementById('admin-skel-settings-descriptions')?.content.children || [])
                        .find(el => el.dataset.section === (section === 'manage-settings' ? 'general' : section))?.textContent
                    : descriptions?.querySelector(`[data-family="${route.archetype}"]`)?.textContent;
                if (copy && wording) {
                    if (isSettings) copy.querySelector(':scope > .admin-shimmer:nth-child(2)')?.remove();
                    const description = document.createElement('div');
                    description.className = 'admin-skel-description';
                    const lines = document.createElement('span');
                    lines.textContent = wording;
                    description.appendChild(lines);
                    copy.appendChild(description);
                }
                applyKnownShape(visual, route.archetype, tabsEl);

                const statusNode = getTemplateNode('status') || (() => {
                    const el = document.createElement('div');
                    el.className = 'admin-skel-status fi-sr-only';
                    el.setAttribute('role', 'status');
                    el.setAttribute('aria-live', 'polite');
                    el.setAttribute('aria-atomic', 'true');
                    return el;
                })();
                statusNode.textContent = ARCHETYPE_STATUS_LABELS[route.archetype] || 'Đang tải nội dung trang…';

                const longBanner = document.createElement('div');
                longBanner.className = 'admin-skel-long-banner';
                longBanner.dataset.adminSkelLongBanner = 'true';
                longBanner.hidden = true;
                longBanner.setAttribute('aria-hidden', 'true');
                longBanner.innerHTML = '<span class="admin-skel-long-dot" aria-hidden="true"></span><span>Đang chờ phản hồi từ máy chủ…</span>';

                const frame = document.createElement('div');
                frame.className = 'admin-skel-frame';
                frame.appendChild(longBanner);
                if (route.archetype === 'admin-settings' || (route.scope === 'main'
                    && window.__adminPrefsHasOverviewReturnLink?.(state.targetUrl || window.location.href))) {
                    const slot = document.createElement('div');
                    slot.className = 'admin-back-slot';
                    slot.setAttribute('aria-hidden', 'true');
                    const back = document.createElement('span');
                    back.className = 'admin-back-link';
                    const mark = document.createElement('span');
                    mark.className = 'admin-shimmer';
                    mark.style.cssText = 'width:3.8rem;height:0.75rem';
                    back.appendChild(mark);
                    slot.appendChild(back);
                    frame.appendChild(slot);
                }
                frame.appendChild(visual);

                const portal = getOrCreatePortal(route.scope);
                portal.dataset.adminSkeletonArchetype = route.archetype;
                portal.replaceChildren(statusNode, frame);

                lockTargetRegion(route.scope, portal);

                if (! state.shownAt) {
                    state.shownAt = performance.now();
                }
            };

            const restoreTriggerFocus = () => {
                const trigger = state.triggerElement;
                state.triggerElement = null;
                if (trigger && trigger.isConnected) {
                    const rect = trigger.getBoundingClientRect();
                    if (rect.width > 0 && rect.height > 0 && ! trigger.closest('[inert]')) {
                        trigger.focus({ preventScroll: true });
                        return;
                    }
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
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

                    mainNav.querySelectorAll('.fi-sidebar-item.fi-active').forEach((item) => {
                        item.classList.remove('fi-active');
                        item.querySelectorAll('a[aria-current]').forEach((link) => link.removeAttribute('aria-current'));
                    });
                    mainNav.querySelectorAll('.fi-sidebar-group.fi-active').forEach((group) => group.classList.remove('fi-active'));

                    if (matchedLink) {
                        const targetItem = matchedLink.closest('.fi-sidebar-item');
                        if (targetItem) {
                            targetItem.classList.add('fi-active');
                            matchedLink.setAttribute('aria-current', 'page');
                        }
                        matchedLink.closest('.fi-sidebar-group')?.classList.add('fi-active');
                    }

                    const footerSettings = document.querySelector('[data-admin-footer-settings]');
                    if (footerSettings) {
                        const isAdminSettings = targetPath === '/admin/admin-settings';
                        footerSettings.classList.toggle('is-active', isAdminSettings);
                        if (isAdminSettings) {
                            footerSettings.setAttribute('aria-current', 'page');
                        } else {
                            footerSettings.removeAttribute('aria-current');
                        }
                    }

                    document.querySelectorAll('.admin-pinned-link').forEach((pinLink) => {
                        const active = normalizePath(pinLink.getAttribute('href') || '') === targetPath;
                        pinLink.classList.toggle('is-active', active);
                        if (active) {
                            pinLink.setAttribute('aria-current', 'page');
                        } else {
                            pinLink.removeAttribute('aria-current');
                        }
                    });

                    window.__shopeeSyncSidebarHierarchy?.();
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

            const finishDismissRecovery = () => {
                cancelActiveIntent();
                clearTimers();
                removePortalImmediately();
                unlockAllTargets();
                state.phase = 'idle';
                state.targetUrl = '';
                state.route = null;
                state.recoveryHistory = null;
                applyOptimisticActiveNav(state.lastCommittedUrl || window.location.href);
                restoreTriggerFocus();
            };

            const dismissRecovery = () => {
                const historyRead = state.recoveryHistory;
                const seq = state.seq;
                if (! historyRead) {
                    finishDismissRecovery();
                    return;
                }
                const action = ++state.recoveryAction;
                historyRead.ready.then(() => {
                    if (state.phase === 'error' && state.seq === seq && state.recoveryHistory === historyRead && state.recoveryAction === action) {
                        finishDismissRecovery();
                    }
                }).catch(() => {
                    // Keep recovery available if restoring the actual entry failed.
                });
            };

            const showRecovery = (targetUrl, reasonText, options = {}) => {
                const {
                    badge = 'Kết nối bị gián đoạn',
                    title = 'Không thể tải trang',
                    sessionExpired = false,
                    loginUrl = '/admin/login',
                } = options;
                const activeUrl = targetUrl || state.targetUrl || window.location.href;
                const scope = state.route?.scope || 'main';

                cancelActiveIntent();
                clearTimers();
                state.phase = 'error';
                // Native uncached history reads already moved the URL before the
                // fetch. Restore the existing committed entry, not a new push.
                state.recoveryHistory = window.__adminPrefsRecoverHistoryRead?.(activeUrl) || null;
                const historyRead = state.recoveryHistory;
                const recoverySeq = state.seq;

                const node = getTemplateNode('error');
                if (! node) {
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                    return;
                }

                const badgeEl = node.querySelector('[data-admin-skel-error-badge]');
                if (badgeEl) {
                    badgeEl.textContent = badge;
                }

                const titleEl = node.querySelector('[data-admin-skel-error-title]');
                if (titleEl) {
                    titleEl.textContent = title;
                }

                const detail = node.querySelector('[data-admin-skel-error-detail]');
                if (detail && reasonText) {
                    detail.textContent = reasonText;
                }

                const retryBtn = node.querySelector('[data-admin-skel-retry]');
                const loginBtn = node.querySelector('[data-admin-skel-login]');

                if (sessionExpired) {
                    if (retryBtn) {
                        retryBtn.hidden = true;
                    }
                    if (loginBtn) {
                        loginBtn.hidden = false;
                        loginBtn.addEventListener('click', () => {
                            window.location.assign(loginUrl);
                        });
                    }
                } else if (retryBtn) {
                    const retry = () => {
                        if (state.phase !== 'error' || state.seq !== recoverySeq || state.recoveryHistory !== historyRead) {
                            return;
                        }
                        if (historyRead && ! historyRead.retry()) {
                            // The target entry disappeared; only the explicit full
                            // reload can leave this page without inventing history.
                            return;
                        }
                        cancelActiveIntent();
                        clearTimers();
                        removePortalImmediately();
                        unlockAllTargets();
                        state.phase = 'idle';
                        state.recoveryHistory = null;
                        const retryUri = normalizeUri(activeUrl);
                        recentPrefetchErrors.delete(retryUri);

                        if (historyRead) {
                            suppressFallbackCounts.delete(retryUri);
                            return; // retry() schedules the original native traversal.
                        }
                        // Queue on next microtask so any aborted prefetch fallback settles first.
                        queueMicrotask(() => {
                            suppressFallbackCounts.delete(retryUri);
                            if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                                window.Livewire.navigate(activeUrl);
                            } else {
                                window.location.assign(activeUrl);
                            }
                        });
                    };
                    retryBtn.addEventListener('click', () => {
                        if (historyRead) {
                            const action = ++state.recoveryAction;
                            historyRead.ready.then(() => {
                                if (state.recoveryAction === action) retry();
                            }).catch(() => {});
                        } else {
                            retry();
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
                        dismissRecovery();
                    });
                }

                const frame = document.createElement('div');
                frame.className = 'admin-skel-frame';
                frame.appendChild(node);

                const portal = getOrCreatePortal(scope);
                portal.dataset.adminSkeletonArchetype = 'error';
                portal.replaceChildren(frame);

                const primaryFocus = sessionExpired
                    ? (loginBtn || reloadBtn || node)
                    : (retryBtn || reloadBtn || node);
                lockTargetRegion(scope, primaryFocus);
                if (primaryFocus && typeof primaryFocus.focus === 'function') {
                    primaryFocus.focus({ preventScroll: true });
                }
            };

            const isLivewireNavigateFetch = (input, init) => {
                const method = String(init?.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
                if (method !== 'GET') {
                    return false;
                }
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

            const describeStatusRecovery = (status) => {
                if (status === 401 || status === 419) {
                    return {
                        badge: 'Phiên đã hết hạn',
                        title: 'Phiên đăng nhập quản trị đã hết hạn',
                        reason: 'Vui lòng đăng nhập lại để tiếp tục thao tác an toàn.',
                        sessionExpired: true,
                        loginUrl: '/admin/login',
                    };
                }
                if (status === 403) {
                    return {
                        badge: 'Không đủ quyền',
                        title: 'Không có quyền truy cập trang này',
                        reason: 'Tài khoản quản trị hiện tại không có quyền mở trang yêu cầu (403).',
                        sessionExpired: false,
                    };
                }
                if (status === 404) {
                    return {
                        badge: 'Không tìm thấy',
                        title: 'Trang không tồn tại',
                        reason: 'Đường dẫn quản trị yêu cầu không còn tồn tại hoặc đã bị thay đổi (404).',
                        sessionExpired: false,
                    };
                }
                return {
                    badge: `Lỗi máy chủ (${status})`,
                    title: 'Không thể tải trang',
                    reason: `Máy chủ quản trị gặp lỗi (${status}). Vui lòng thử lại hoặc tải lại toàn bộ trang.`,
                    sessionExpired: false,
                };
            };

            if (! window.__shopeeAdminSkeletonFetchWrapped && typeof window.fetch === 'function') {
                window.__shopeeAdminSkeletonFetchWrapped = true;
                const nativeFetch = window.fetch.bind(window);

                window.fetch = (input, init) => {
                    if (! isLivewireNavigateFetch(input, init)) {
                        return nativeFetch(input, init);
                    }

                    const rawUrl = input instanceof Request ? input.url : String(input);
                    const requested = new URL(rawUrl, document.baseURI);
                    if (requested.origin !== location.origin || ! /^\/admin(?:\/|$)/.test(requested.pathname)) {
                        return nativeFetch(input, init);
                    }
                    const uri = normalizeUri(requested.href);

                    const matchesActiveIntent = Boolean(
                        state.activeIntent
                        && ! state.activeIntent.cancelled
                        && state.phase === 'fetching'
                        && state.activeIntent.uri === uri
                    );

                    // Drop Livewire prefetch.js synchronous whenFailed() fallback for aborted/superseded intents.
                    if (! matchesActiveIntent && consumeFallbackSuppression(uri)) {
                        return Promise.reject(makeAbortError('Suppressed stale navigate fallback'));
                    }

                    const controller = new AbortController();
                    const upstreamSignal = init?.signal ?? (input instanceof Request ? input.signal : null);
                    const abortFromUpstream = () => controller.abort();
                    if (upstreamSignal?.aborted) {
                        abortFromUpstream();
                    } else {
                        upstreamSignal?.addEventListener('abort', abortFromUpstream, { once: true });
                    }

                    let cancelReject;
                    const cancelPromise = new Promise((_, reject) => {
                        cancelReject = reject;
                    });
                    // Prevent unhandled rejection if cancelReject fires after nativeFetch already settled.
                    cancelPromise.catch(() => {});

                    const entry = {
                        uri,
                        rawUrl,
                        controller,
                        cancelled: false,
                        startedAsPrefetch: ! matchesActiveIntent,
                        intent: matchesActiveIntent ? state.activeIntent : null,
                        cancelReject,
                    };

                    if (entry.intent) {
                        entry.intent.entries.add(entry);
                    }

                    let uriSet = inFlightByUri.get(uri);
                    if (! uriSet) {
                        uriSet = new Set();
                        inFlightByUri.set(uri, uriSet);
                    }
                    uriSet.add(entry);

                    const cleanupEntry = () => {
                        upstreamSignal?.removeEventListener('abort', abortFromUpstream);
                        const set = inFlightByUri.get(uri);
                        if (set) {
                            set.delete(entry);
                            if (set.size === 0) {
                                inFlightByUri.delete(uri);
                            }
                        }
                        if (entry.intent) {
                            entry.intent.entries.delete(entry);
                        }
                    };

                    const mergedInit = { ...(init || {}), signal: controller.signal };
                    const fetchPromise = nativeFetch(input, mergedInit);
                    // Suppress unhandled rejection if cancelPromise wins the race first.
                    fetchPromise.catch(() => {});

                    const stale = () => entry.cancelled
                        || Boolean(entry.intent && (entry.intent.cancelled || entry.intent !== state.activeIntent));
                    const active = () => ! stale() && Boolean(entry.intent) && state.phase === 'fetching';

                    // On an accepted prefetch Livewire invokes whenFailed synchronously
                    // and falls back to a second GET. Arm its one-shot guard before the
                    // failed request leaves the intent, not after showing recovery.
                    const finishFailedRead = () => {
                        if (active() && entry.startedAsPrefetch) {
                            addFallbackSuppression(uri);
                        }
                        cleanupEntry();
                    };
                    const handleFailure = (error) => {
                        finishFailedRead();
                        if (stale() || isAbortError(error) || controller.signal.aborted) {
                            throw makeAbortError();
                        }

                        const info = {
                            badge: 'Mất kết nối',
                            title: 'Không thể tải trang',
                            reason: navigator.onLine === false
                                ? 'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.'
                                : 'Không thể kết nối tới máy chủ quản trị. Vui lòng kiểm tra mạng và thử lại.',
                            sessionExpired: false,
                        };
                        if (active()) {
                            showRecovery(entry.intent.targetUrl || rawUrl, info.reason, info);
                        } else {
                            recordPrefetchFailure(uri, info);
                        }
                        throw makeAbortError('Admin SPA network error');
                    };

                    return Promise.race([fetchPromise, cancelPromise]).then((response) => {
                        if (stale()) {
                            cleanupEntry();
                            throw makeAbortError();
                        }
                        if (response?.redirected && normalizePath(response.url) === '/admin/login') {
                            finishFailedRead();
                            if (active()) {
                                cancelActiveIntent();
                                clearTimers();
                                removePortalImmediately();
                                unlockAllTargets();
                                state.phase = 'idle';
                                window.location.assign(response.url);
                            } else {
                                recordPrefetchFailure(uri, describeStatusRecovery(401));
                            }
                            throw makeAbortError('Admin login required');
                        }
                        if (response && ([401, 403, 404, 419].includes(response.status) || response.status >= 500)) {
                            finishFailedRead();
                            const info = describeStatusRecovery(response.status);
                            if (active()) {
                                showRecovery(entry.intent.targetUrl || rawUrl, info.reason, info);
                            } else {
                                recordPrefetchFailure(uri, info);
                            }
                            throw makeAbortError(`Admin SPA HTTP ${response.status}`);
                        }

                        // A mousedown prefetch can have its headers before mouseup assigns an
                        // intent. Keep it bindable/cancellable until Livewire consumes the body.
                        const read = response.text.bind(response);
                        response.text = () => Promise.race([read(), cancelPromise]).then((html) => {
                            if (stale()) {
                                throw makeAbortError();
                            }
                            return html;
                        }).catch(handleFailure).finally(cleanupEntry);
                        return response;
                    }, handleFailure);
                };
            }

            // Bubble on window so ALL document-level guards (admin-preferences-head capture + Filament unsaved-changes-alert) run first.
            window.addEventListener('livewire:navigate', (event) => {
                if (event.defaultPrevented) {
                    return;
                }

                const detail = event.detail || {};
                const rawUrl = detail.url instanceof URL ? detail.url.href : String(detail.url || '');
                if (! rawUrl) {
                    return;
                }

                let dest;
                try {
                    dest = new URL(rawUrl, window.location.origin);
                    if (dest.origin !== window.location.origin) {
                        return;
                    }
                    // On Back/Forward the address bar has changed before this event.
                    // A hash can denote a different cached page, not a same-page anchor.
                    const from = new URL(detail.history
                        ? (state.lastCommittedUrl || window.location.href)
                        : window.location.href);
                    if (
                        dest.pathname === from.pathname
                        && dest.search === from.search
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

                const uri = normalizeUri(dest.href);
                const route = resolveRoute(dest.href, state.lastCommittedUrl || window.location.href);
                state.recoveryHistory = null;

                if (detail.cached) {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    // A cached snapshot can contain the next visit's optimistic menu.
                    // Keep a commit identity without entering loading or changing history.
                    state.activeIntent = {
                        seq: ++state.seq, uri, targetUrl: dest.href, route,
                        fromPath: normalizePath(state.lastCommittedUrl || ''),
                        toPath: normalizePath(dest.href), cached: true,
                        entries: new Set(), cancelled: false,
                    };
                    state.phase = 'restoring';
                    state.targetUrl = dest.href;
                    state.route = route;
                    return;
                }

                // A superseding route may cover a different region (e.g. main
                // → system-settings pane). Release the former scope before any
                // new lock/recovery; otherwise the pane's reusable menu remains inert.
                if (state.route && state.route.scope !== route.scope) {
                    unlockAllTargets();
                }

                // If mousedown prefetch for this exact click just failed (500/network/401/419), show recovery immediately without double-fetching.
                const prefetchFailure = consumePrefetchFailure(uri);
                if (prefetchFailure) {
                    event.preventDefault();
                    cancelActiveIntent();
                    state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                    state.targetUrl = dest.href;
                    state.route = route;
                    showRecovery(dest.href, prefetchFailure.reason, prefetchFailure);
                    return;
                }

                cancelActiveIntent();
                clearTimers();

                const seq = ++state.seq;
                const intent = {
                    seq,
                    uri,
                    targetUrl: dest.href,
                    route,
                    fromPath: normalizePath(detail.history
                        ? (state.lastCommittedUrl || window.location.href)
                        : window.location.pathname),
                    toPath: normalizePath(dest.href),
                    entries: new Set(),
                    cancelled: false,
                };

                state.activeIntent = intent;
                state.phase = 'fetching';
                state.targetUrl = dest.href;
                state.route = route;
                state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;

                bindExistingPrefetchesToIntent(intent);
                applyOptimisticActiveNav(dest.href);
                markBusyOnly(route.scope);

                const alreadyVisible = Boolean(document.getElementById(PORTAL_ID)) && state.shownAt > 0;
                if (alreadyVisible) {
                    mountArchetype(route);
                } else {
                    state.delayTimer = setTimeout(() => {
                        if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                            return;
                        }
                        mountArchetype(route);
                    }, DELAY_MS);
                }

                state.longLoadTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    const portal = document.getElementById(PORTAL_ID);
                    if (! portal) {
                        return;
                    }
                    portal.dataset.adminSkelLong = 'true';
                    const banner = portal.querySelector('[data-admin-skel-long-banner]');
                    if (banner) {
                        banner.hidden = false;
                    }
                    const statusNode = portal.querySelector('.admin-skel-status');
                    if (statusNode) {
                        statusNode.textContent = 'Đang chờ phản hồi từ máy chủ…';
                    }
                }, LONG_LOAD_MS);

                state.timeoutTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    showRecovery(
                        dest.href,
                        'Trang phản hồi quá 15 giây. Bạn có thể thử điều hướng lại hoặc tải lại toàn bộ trang.',
                        {
                            badge: 'Phản hồi quá chậm',
                            title: 'Không thể tải trang',
                        }
                    );
                }, TIMEOUT_MS);
            });

            window.addEventListener('popstate', () => {
                if (state.activeIntent && state.phase === 'fetching') {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                }
            }, true);

            document.addEventListener('livewire:navigating', (event) => {
                const intent = state.activeIntent;
                const seq = state.seq;

                if (state.phase === 'fetching') {
                    state.phase = 'swapping';
                    clearTimers();
                }
                // onSwap belongs to this navigation; the later navigated event does
                // not identify its origin and may fire after another intent begins.
                event.detail?.onSwap?.(() => {
                    if (seq !== state.seq || (intent && (intent.cancelled || state.activeIntent !== intent))) {
                        return;
                    }
                    state.lastCommittedUrl = window.location.href;
                    state.activeIntent = null;
                    state.recoveryHistory = null;
                    state.triggerElement = null;
                    state.targetUrl = '';
                    state.route = null;
                    unlockAllTargets();

                    // The old body's covering layer is obsolete. Never reattach it
                    // above ready data while new body scripts occupy the main thread.
                    removePortalImmediately();
                    state.phase = 'idle';
                    if (intent?.cached) {
                        applyOptimisticActiveNav(state.lastCommittedUrl);
                    }
                    placePostNavigationFocus(intent);
                });
            });

            const placePostNavigationFocus = (intent) => {
                if (! intent || intent.fromPath === intent.toPath) {
                    return;
                }
                const params = new URLSearchParams(window.location.search);
                if (intent.toPath === '/admin/admin-settings' && params.has('section')) {
                    return;
                }
                const active = document.activeElement;
                if (active && active !== document.body && active !== document.documentElement && active.matches?.('[autofocus], input, textarea, select')) {
                    return;
                }
                const container = getTargetContainer(intent.route?.scope || 'main');
                const heading = container?.querySelector('h1') || document.querySelector('main.fi-main h1');
                if (heading instanceof HTMLElement) {
                    if (! heading.hasAttribute('tabindex')) {
                        heading.setAttribute('tabindex', '-1');
                    }
                    heading.focus({ preventScroll: true });
                    return;
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
            };

            document.addEventListener('livewire:navigated', () => {
                // Initialization can complete out of order while a head script loads.
                // Never let this unscoped notification unlock, focus, or finish a request.
                cleanupDetachedTables();
                attachAllTables();
            });

            // Keyboard protection while covered by loading overlay or recovery card.
            document.addEventListener('keydown', (event) => {
                const portal = document.getElementById(PORTAL_ID);
                if (! portal) {
                    return;
                }
                if (event.key === 'Escape' && state.phase === 'error') {
                    event.preventDefault();
                    dismissRecovery();
                    return;
                }
                const active = document.activeElement;
                if (state.phase === 'fetching') {
                    if (active === portal && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        return;
                    }
                    const locked = document.querySelector('[data-admin-skel-locked="true"]');
                    if (locked && active && locked.contains(active) && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }
                }
            }, true);

            window.addEventListener('offline', () => {
                if (state.phase === 'fetching') {
                    showRecovery(
                        state.targetUrl,
                        'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.',
                        {
                            badge: 'Ngoại tuyến',
                            title: 'Không có kết nối mạng',
                        }
                    );
                }
            });

            const syncPortalOnViewportChange = () => {
                const portal = document.getElementById(PORTAL_ID);
                if (portal && state.route) {
                    positionPortal(portal, state.route.scope);
                }
            };

            window.addEventListener('resize', syncPortalOnViewportChange, { passive: true });
            window.addEventListener('orientationchange', syncPortalOnViewportChange, { passive: true });
            let paneScrollFrame = 0;
            window.addEventListener('scroll', () => {
                if (state.route?.scope !== 'settings-pane' || paneScrollFrame || ! document.getElementById(PORTAL_ID)) return;
                paneScrollFrame = window.requestAnimationFrame(() => {
                    paneScrollFrame = 0;
                    syncPortalOnViewportChange();
                });
            }, { capture: true, passive: true });

            /* ================================================================
               In-Page Filament Table Body Skeleton (All 21 Resources)
               - 150ms delay threshold, 0ms artificial hold, 120ms single fade
               - Matches real column widths, alignment, and badges (no hardcoded col 2)
               - Mobile stacked cards (<=760px) and full observer cleanup
               ================================================================ */
            const observedTables = new WeakSet();
            const activeTableTrackers = new Set();

            const isRightAlignedCell = (th, td) => {
                const sample = td || th;
                if (! sample) {
                    return false;
                }
                if (sample.classList.contains('fi-align-end') || sample.querySelector('.fi-align-end, .money, .admin-num')) {
                    return true;
                }
                const align = window.getComputedStyle(sample).textAlign;
                if (align === 'right' || align === 'end') {
                    return true;
                }
                const text = (td?.textContent || '').trim();
                return /[₫đ]\s*$/.test(text);
            };

            const isBadgeCell = (td) => Boolean(td && td.querySelector('.fi-badge, .admin-dot, [data-admin-badge]'));

            const buildTableOverlay = (ctn) => {
                const table = ctn.querySelector('.fi-ta-table');
                const thead = table?.querySelector('thead');
                const tbody = table?.querySelector('tbody');
                const theadRect = thead ? thead.getBoundingClientRect() : null;
                const isStackedMobile = window.innerWidth <= 760
                    || ! theadRect
                    || theadRect.height < 4;

                const ctnRect = ctn.getBoundingClientRect();
                const topOffset = (! isStackedMobile && theadRect)
                    ? Math.max(0, Math.round(theadRect.bottom - ctnRect.top))
                    : 0;
                const records = tbody ? Array.from(tbody.rows) : Array.from(ctn.querySelectorAll(':scope > .fi-ta-content > *'));
                const rowsInView = records.map(el => ({ el, rect:el.getBoundingClientRect() }))
                    .filter(row => row.rect.height > 1 && row.rect.width > 1);
                const tbodyHeight = tbody?.getBoundingClientRect().height ?? Math.max(0,ctnRect.height - topOffset);

                const overlay = document.createElement('div');
                overlay.className = 'admin-ta-skeleton-overlay';
                overlay.dataset.adminTaLayout = isStackedMobile ? 'stacked' : 'table';
                overlay.style.top = `${topOffset}px`;
                // Overlay the live record area; a one-row or empty result is not an invented 180px floor.
                if (tbodyHeight > 0) overlay.style.height = `${tbodyHeight}px`;

                const sr = document.createElement('span');
                sr.className = 'fi-sr-only';
                sr.setAttribute('role', 'status');
                sr.setAttribute('aria-live', 'polite');
                sr.textContent = 'Đang tải dữ liệu bảng…';
                overlay.appendChild(sr);

                if (isStackedMobile) {
                    const cardCount = Math.min(rowsInView.length, 12) || 1;
                    const list = document.createElement('div');
                    list.className = 'admin-skel-table-mobile admin-ta-skeleton-mobile';
                    list.setAttribute('aria-hidden', 'true');
                    for (let i = 0; i < cardCount; i += 1) {
                        const card = document.createElement('div');
                        card.className = 'admin-skel-mobile-card';
                        const source = rowsInView[i]?.el;
                        const fieldCount = source ? Math.max(0,Array.from(source.children)
                            .filter(cell => cell.getBoundingClientRect().width > 2).length - 1) : 0;
                        card.innerHTML = ''
                            + '<div class="admin-skel-mobile-card__head">'
                            + '<div class="admin-shimmer" style="width: 44%; height: 0.92rem;"></div>'
                            + '<div class="admin-shimmer admin-shimmer--pill" style="width: 5rem; height: 1.3rem;"></div>'
                            + '</div>'
                            + Array.from({length:fieldCount}, () => '<div class="admin-skel-mobile-card__kv"><div class="admin-shimmer" style="width:32%;height:.78rem"></div><div class="admin-shimmer" style="width:46%;height:.84rem"></div></div>').join('');
                        list.appendChild(card);
                    }
                    overlay.appendChild(list);
                    return overlay;
                }

                const headerCells = Array.from(thead.querySelectorAll('tr:first-child > th')).filter(
                    (th) => th.getBoundingClientRect().width > 2
                );
                const firstRowCells = tbody
                    ? Array.from(tbody.querySelectorAll('tr:first-child > td')).filter((td) => td.getBoundingClientRect().width > 2)
                    : [];

                // Track every displayed column, including narrow controls and optional columns.
                // Geometry comes from the rendered table, not a guessed column count/density.
                const cells = headerCells.length ? headerCells : firstRowCells;
                const colCount = cells.length;
                const colMeta = cells.map((cell, idx) => ({
                    width: `${cell.getBoundingClientRect().width}px`,
                    right: isRightAlignedCell(headerCells[idx], firstRowCells[idx]),
                    badge: isBadgeCell(firstRowCells[idx]),
                }));

                const rowCount = Math.min(rowsInView.length, 24) || 1;
                const widthsCycle = [76, 64, 84, 60, 72, 80, 56, 68];

                const rowsWrap = document.createElement('div');
                rowsWrap.className = 'admin-ta-skeleton-rows';
                rowsWrap.setAttribute('aria-hidden', 'true');

                for (let r = 0; r < rowCount; r += 1) {
                    const row = document.createElement('div');
                    row.className = 'admin-ta-skeleton-row';
                    if (rowsInView[r]) row.style.minHeight = `${rowsInView[r].rect.height}px`;
                    row.style.gridTemplateColumns = colMeta.map((c) => c.width).join(' ');
                    for (let c = 0; c < colCount; c += 1) {
                        const meta = colMeta[c];
                        const bar = document.createElement('div');
                        bar.className = meta.badge ? 'admin-shimmer admin-shimmer--pill' : 'admin-shimmer';
                        if (meta.right) {
                            bar.dataset.align = 'right';
                        }
                        bar.style.height = meta.badge ? '1.3rem' : '0.86rem';
                        bar.style.width = meta.badge
                            ? 'min(5.25rem, 85%)'
                            : (meta.right ? 'min(5.5rem, 75%)' : `${widthsCycle[(r + c) % widthsCycle.length]}%`);
                        row.appendChild(bar);
                    }
                    rowsWrap.appendChild(row);
                }

                overlay.appendChild(rowsWrap);
                return overlay;
            };

            const cleanupDetachedTables = () => {
                activeTableTrackers.forEach((tracker) => {
                    if (! tracker.ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                    }
                });
            };

            const attachTableObserver = (ctn) => {
                if (observedTables.has(ctn)) {
                    return;
                }
                observedTables.add(ctn);

                const tState = { delayTimer: null, overlay: null };
                const lockedRows = new Set();
                let parkedAtContainer = false;
                const restoreRows = () => {
                    for (const row of lockedRows) row.inert = false;
                    lockedRows.clear();
                    if (parkedAtContainer && ctn.getAttribute('tabindex') === '-1') {
                        ctn.removeAttribute('tabindex');
                    }
                    parkedAtContainer = false;
                };
                const guardResults = () => {
                    // Filament manages a delayed inert on its tbody/card list. Own the children,
                    // not that attribute, so an existing lock is never removed by our cleanup.
                    const rows = Array.from(ctn.querySelectorAll(':scope > .fi-ta-table > tbody > tr, :scope > .fi-ta-content > *, :scope > .fi-ta-empty-state'));
                    if (rows.some(row => row.contains(document.activeElement))) {
                        const bar = ctn.closest('.fi-ta') || ctn.closest('.fi-ta-ctn');
                        const search = bar?.querySelector('.fi-ta-search-field input:not(:disabled)');
                        if (search && !search.closest('[inert]') && search.getBoundingClientRect().width > 0) {
                            search.focus({preventScroll:true});
                        } else {
                            if (! ctn.hasAttribute('tabindex')) {
                                ctn.setAttribute('tabindex', '-1');
                                parkedAtContainer = true;
                            }
                            ctn.focus({preventScroll:true});
                        }
                    }
                    for (const row of rows) {
                        if (row.inert) continue;
                        row.inert = true;
                        lockedRows.add(row);
                    }
                };

                const clearTableTimers = () => {
                    clearTimeout(tState.delayTimer);
                    tState.delayTimer = null;
                };

                const removeTableOverlay = () => {
                    if (tState.overlay) {
                        tState.overlay.remove();
                        tState.overlay = null;
                    }
                    delete ctn.dataset.adminTaSkel;
                };

                const isTableBusy = () => (ctn.hasAttribute('aria-busy') && ctn.getAttribute('aria-busy') !== 'false')
                    || ctn.classList.contains('fi-ta-content-loading');

                const syncTableLoading = () => {
                    if (! ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                        return;
                    }

                    const busy = isTableBusy();
                    if (busy) {
                        guardResults();
                        if (tState.overlay) return;
                        if (tState.delayTimer) {
                            return;
                        }
                        tState.delayTimer = setTimeout(() => {
                            tState.delayTimer = null;
                            if (! ctn.isConnected || ! isTableBusy()) {
                                return;
                            }
                            const overlay = buildTableOverlay(ctn);
                            ctn.dataset.adminTaSkel = 'visible';
                            ctn.appendChild(overlay);
                            tState.overlay = overlay;
                        }, TABLE_DELAY_MS);
                        return;
                    }

                    clearTimeout(tState.delayTimer);
                    tState.delayTimer = null;
                    restoreRows();

                    if (! tState.overlay) {
                        return;
                    }

                    // The rows are ready now; a delayed exit would keep valid records covered.
                    removeTableOverlay();
                };

                const observer = new MutationObserver(syncTableLoading);
                observer.observe(ctn, { attributes:true, attributeFilter:['aria-busy','class'] });
                const recordsObserver = new MutationObserver(mutations => {
                    // Livewire can morph a page of rows before its busy flags settle.
                    if (isTableBusy() && mutations.some(m => Array.from(m.addedNodes).some(n => n.nodeType === 1
                        && !n.classList.contains('admin-ta-skeleton-overlay')))) guardResults();
                });
                recordsObserver.observe(ctn,{childList:true,subtree:true});

                const tracker = {
                    ctn,
                    destroy: () => {
                        observer.disconnect();
                        recordsObserver.disconnect();
                        clearTableTimers();
                        restoreRows();
                        removeTableOverlay();
                    },
                };
                activeTableTrackers.add(tracker);
                // A morphed table may already be loading before this observer was attached.
                if (isTableBusy()) syncTableLoading();
            };

            const attachAllTables = () => {
                cleanupDetachedTables();
                document.querySelectorAll('.fi-ta-content-ctn').forEach(attachTableObserver);
            };

            attachAllTables();
            document.addEventListener('alpine:initialized', attachAllTables, { once: true });

            window.__shopeeAdminSkeleton = {
                resolveRoute,
                showRecovery,
                cancelActiveNavigation: () => {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                hide: () => {
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                attachTables: attachAllTables,
                timing: { DELAY_MS, TABLE_DELAY_MS, MIN_SHOW_MS, FADE_MS, LONG_LOAD_MS, TIMEOUT_MS },
            };
        })();
    </script>
@endif
