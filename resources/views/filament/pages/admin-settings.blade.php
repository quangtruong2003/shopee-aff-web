<x-filament-panels::page>
    <div class="admin-settings admin-settings--workspace" data-admin-page="admin-settings">
        <div class="admin-formgrid">
            <div class="admin-settingsarea">
                <div class="admin-pref-sections">
                    <section id="nhom-giao-dien" class="admin-pref-section" data-settings-section="theme" aria-labelledby="admin-pref-appearance-title" tabindex="-1">
                        <div class="admin-pref-section-head">
                            <h2 id="admin-pref-appearance-title">Giao diện</h2>
                            <p>Hiển thị và khả năng đọc</p>
                        </div>

                        <div class="admin-setting" data-setting-row="mode">
                            <div class="admin-setting__desc">
                                <b>Chế độ</b>
                                <p>Theo máy: tự đổi theo hệ thống.</p>
                            </div>
                            <div class="admin-segment" role="group" aria-label="Chế độ">
                                <button type="button" class="admin-seg-btn" data-admin-setting="mode" data-value="light" aria-pressed="false">
                                    <x-filament::icon icon="heroicon-o-sun" />Sáng
                                </button>
                                <button type="button" class="admin-seg-btn" data-admin-setting="mode" data-value="dark" aria-pressed="false">
                                    <x-filament::icon icon="heroicon-o-moon" />Tối
                                </button>
                                <button type="button" class="admin-seg-btn" data-admin-setting="mode" data-value="system" aria-pressed="true">
                                    <x-filament::icon icon="heroicon-o-computer-desktop" />Theo máy
                                </button>
                            </div>
                        </div>

                        <div class="admin-setting" data-setting-row="fontSize">
                            <div class="admin-setting__desc">
                                <b id="admin-label-fontSize">Cỡ chữ</b>
                                <p>13–20 px.</p>
                            </div>
                            <div class="admin-sizes" role="group" aria-labelledby="admin-label-fontSize">
                                <button type="button" class="admin-ico-btn" data-admin-action="font-dec" aria-label="Giảm cỡ chữ">
                                    <x-filament::icon icon="heroicon-o-minus" />
                                </button>
                                <output id="admin-font-size-value" aria-live="polite">15 px</output>
                                <button type="button" class="admin-ico-btn" data-admin-action="font-inc" aria-label="Tăng cỡ chữ">
                                    <x-filament::icon icon="heroicon-o-plus" />
                                </button>
                            </div>
                        </div>

                        <div class="admin-setting" data-setting-row="fontFamily">
                            <div class="admin-setting__desc">
                                <b>Phông</b>
                            </div>
                            <div class="admin-pref-select-wrap">
                                <select class="admin-select" data-admin-setting="fontFamily" aria-label="Phông chữ">
                                    <option value="inter" selected>Inter Variable</option>
                                    <option value="vn">Be Vietnam Pro</option>
                                    <option value="system">Hệ thống</option>
                                </select>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="admin-pref-select-chevron" aria-hidden="true" />
                            </div>
                        </div>

                        <div class="admin-setting" data-setting-row="density">
                            <div class="admin-setting__desc">
                                <b>Khoảng cách</b>
                                <p>Mật độ hàng bảng và biểu mẫu.</p>
                            </div>
                            <div class="admin-segment" role="group" aria-label="Khoảng cách">
                                <button type="button" class="admin-seg-btn" data-admin-setting="density" data-value="compact" aria-pressed="false">Gọn</button>
                                <button type="button" class="admin-seg-btn" data-admin-setting="density" data-value="standard" aria-pressed="true">Tiêu chuẩn</button>
                                <button type="button" class="admin-seg-btn" data-admin-setting="density" data-value="loose" aria-pressed="false">Thoáng</button>
                            </div>
                        </div>

                        <div class="admin-setting" data-setting-row="accent">
                            <div class="admin-setting__desc">
                                <b>Màu nhấn</b>
                                <p>Áp dụng cho nút và liên kết.</p>
                            </div>
                            <div class="admin-swatches" role="group" aria-label="Màu nhấn">
                                <button type="button" class="admin-swatch" data-admin-setting="accent" data-value="blue" aria-pressed="true" aria-label="Xanh dương">
                                    <i style="background:#065fd6" aria-hidden="true"><x-filament::icon icon="heroicon-o-check" /></i>
                                    <span class="admin-swatch__full-label">Xanh dương</span>
                                    <span class="admin-swatch__compact-label">Xanh</span>
                                </button>
                                <button type="button" class="admin-swatch" data-admin-setting="accent" data-value="indigo" aria-pressed="false" aria-label="Chàm">
                                    <i style="background:#5848c5" aria-hidden="true"><x-filament::icon icon="heroicon-o-check" /></i>Chàm
                                </button>
                                <button type="button" class="admin-swatch" data-admin-setting="accent" data-value="clay" aria-pressed="false" aria-label="Cam đất">
                                    <i style="background:#b04712" aria-hidden="true"><x-filament::icon icon="heroicon-o-check" /></i>
                                    <span class="admin-swatch__full-label">Cam đất</span>
                                    <span class="admin-swatch__compact-label">Cam</span>
                                </button>
                            </div>
                        </div>
                    </section>

                    <section id="nhom-dieu-huong" class="admin-pref-section" data-settings-section="navigation" aria-labelledby="admin-pref-navigation-title">
                        <div class="admin-pref-section-head">
                            <h2 id="admin-pref-navigation-title">Điều hướng</h2>
                            <p>Thanh bên và trang mở đầu</p>
                        </div>

                        <div class="admin-setting" data-setting-row="sidebarDesktop">
                            <div class="admin-setting__desc">
                                <b>Thanh bên</b>
                                <p>Dành cho màn hình máy tính.</p>
                            </div>
                            <div class="admin-segment" role="group" aria-label="Thanh bên">
                                <button type="button" class="admin-seg-btn" data-admin-setting="sidebarDesktop" data-value="expanded" aria-pressed="true">Mở rộng</button>
                                <button type="button" class="admin-seg-btn" data-admin-setting="sidebarDesktop" data-value="collapsed" aria-pressed="false">Thu gọn</button>
                            </div>
                        </div>

                        <div class="admin-setting" data-setting-row="groupBehavior">
                            <div class="admin-setting__desc">
                                <b>Nhóm menu</b>
                            </div>
                            <div class="admin-segment" role="group" aria-label="Nhóm menu">
                                <button type="button" class="admin-seg-btn" data-admin-setting="groupBehavior" data-value="remember" aria-pressed="true">Ghi nhớ</button>
                                <button type="button" class="admin-seg-btn" data-admin-setting="groupBehavior" data-value="expand_all" aria-pressed="false">Mở tất cả</button>
                            </div>
                        </div>

                        <div class="admin-setting" data-setting-row="startPage">
                            <div class="admin-setting__desc">
                                <b>Trang mở đầu</b>
                                <p>Khi bắt đầu phiên quản trị mới.</p>
                            </div>
                            <div class="admin-pref-select-wrap">
                                <select class="admin-select" id="admin-setting-start-page" data-admin-setting="startPage" aria-label="Trang mở đầu">
                                    @foreach ($startPages as $page)
                                        <option value="{{ $page['key'] }}" @selected($page['key'] === 'overview')>{{ $page['label'] }}</option>
                                    @endforeach
                                </select>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="admin-pref-select-chevron" aria-hidden="true" />
                            </div>
                        </div>
                    </section>

                    <section id="nhom-bang" class="admin-pref-section" data-settings-section="tables" aria-labelledby="admin-pref-tables-title">
                        <div class="admin-pref-section-head">
                            <h2 id="admin-pref-tables-title">Bảng dữ liệu</h2>
                            <p>Tùy chọn khi mở và làm việc với bảng</p>
                        </div>

                        <div class="admin-setting" data-setting-row="pageSize">
                            <div class="admin-setting__desc">
                                <b>Số dòng mỗi trang</b>
                                <p>Áp dụng khi mở một bảng mới.</p>
                            </div>
                            <div class="admin-pref-select-wrap">
                                <select class="admin-select" data-admin-setting="pageSize" aria-label="Số dòng mỗi trang">
                                    <option value="5">5 dòng</option>
                                    <option value="10" selected>10 dòng</option>
                                    <option value="25">25 dòng</option>
                                    <option value="50">50 dòng</option>
                                </select>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="admin-pref-select-chevron" aria-hidden="true" />
                            </div>
                        </div>

                        <div class="admin-setting" data-setting-row="columns">
                            <div class="admin-setting__desc">
                                <b>Cột hiển thị</b>
                                <p>Chọn Cột tại từng bảng để ẩn, hiện hoặc đặt lại.</p>
                            </div>
                            @if ($usersTableUrl)
                                <a class="admin-jump admin-jump--inline" href="{{ $usersTableUrl }}" wire:navigate>
                                    Thử trên bảng thành viên
                                    <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                                </a>
                            @else
                                <span class="admin-small admin-muted">Mở Cột tại từng bảng để ẩn, hiện hoặc đặt lại.</span>
                            @endif
                        </div>
                    </section>
                </div>

                <div class="admin-savebar" id="admin-save-bar" role="region" aria-label="Lưu thay đổi cài đặt">
                    <button type="button" class="admin-subtle admin-savebar__reset" data-admin-action="open-restore">
                        <x-filament::icon icon="heroicon-o-arrow-path" />
                        Khôi phục mặc định
                    </button>
                    <button type="button" class="admin-btn admin-btn--control admin-savebar__cancel" data-admin-action="cancel-settings" disabled>Hủy</button>
                    <button type="button" class="admin-btn admin-btn--primary admin-savebar__save" data-admin-action="save-settings" disabled>Lưu thay đổi</button>
                </div>
            </div>

            <aside id="admin-preferences-preview" class="admin-preview" aria-labelledby="admin-pref-preview-title" tabindex="-1">
                <div class="admin-pref-preview-head">
                    <div>
                        <h2 id="admin-pref-preview-title">Xem trước trực tiếp</h2>
                        <p class="admin-pref-preview-meta" id="admin-preview-meta">Cỡ chữ, phông, mật độ và màu đang dùng.</p>
                    </div>
                    <a class="admin-pref-jump admin-pref-return" href="#nhom-giao-dien">Về cài đặt <x-filament::icon icon="heroicon-m-arrow-up" aria-hidden="true" /></a>
                </div>
                <div class="admin-sheet admin-previewbox">
                    <div class="admin-pref-example-banner">
                        <x-filament::icon icon="heroicon-o-beaker" aria-hidden="true" />
                        <span>Mẫu minh họa · Không phát sinh giao dịch</span>
                    </div>
                    <div class="admin-pref-example-identity">
                        <h3>Lệnh rút tiền</h3>
                        <div class="admin-small admin-muted" id="admin-preview-example-code">RT-0837 · Lê Hoàng Phương Thảo</div>
                    </div>
                    <div class="admin-pref-example-values">
                        <div class="admin-example admin-pref-example-amount">
                            <span>Số tiền</span>
                            <strong class="money">500.000 ₫</strong>
                        </div>
                        <div class="admin-example">
                            <span>Trạng thái</span>
                            <span class="admin-dot admin-dot--attn">Chờ duyệt</span>
                        </div>
                    </div>
                    <label class="admin-small" for="admin-demo-input">Tìm lệnh mẫu
                        <input id="admin-demo-input" class="admin-input" value="RT-0837" autocomplete="off">
                    </label>
                    <button type="button" class="admin-btn admin-btn--primary admin-btn--control" data-admin-action="open-example-dialog" data-admin-readonly-view="true">Xem lệnh</button>
                    <p class="admin-small admin-muted admin-previewhint" id="admin-preview-hint">Mẫu dùng cùng cỡ chữ và màu với giao diện hiện tại.</p>
                </div>
                @if ($withdrawalsPendingUrl)
                    <div class="admin-pref-live-link">
                        <span>Đi đến dữ liệu thật</span>
                        <a class="admin-jump admin-jump--inline" href="{{ $withdrawalsPendingUrl }}" wire:navigate>
                            Tất cả lệnh chờ
                            <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                        </a>
                    </div>
                @endif
            </aside>
        </div>
    </div>

    <dialog id="admin-example-dialog" class="admin-dialog" aria-labelledby="admin-example-title">
        <div class="admin-dialog__panel">
            <div class="admin-dialog__head">
                <h2 class="admin-dialog__title" id="admin-example-title">Lệnh rút ví dụ</h2>
                <button type="button" class="admin-ico-btn" data-admin-action="close-example-dialog" aria-label="Đóng hộp thoại ví dụ">
                    <x-filament::icon icon="heroicon-o-x-mark" />
                </button>
            </div>
            <div class="admin-dialog__body admin-dialog__stats">
                <div class="admin-rail-stat"><span>Mã ví dụ</span><strong class="admin-num" id="admin-example-dialog-code">RT-0837</strong></div>
                <div class="admin-rail-stat"><span>Trạng thái</span><span class="admin-dot admin-dot--attn">Chờ duyệt</span></div>
                <div class="admin-rail-stat"><span>Số tiền</span><strong class="money">500.000 ₫</strong></div>
                <p class="admin-small admin-muted">Đây là ví dụ minh họa trong khối Xem trước. Không phát sinh giao dịch hay mở bản ghi thật.</p>
            </div>
            <div class="admin-dialog__foot">
                <button type="button" class="admin-btn admin-btn--control" data-admin-action="close-example-dialog">Đóng</button>
            </div>
        </div>
    </dialog>

    <dialog id="admin-restore-dialog" class="admin-dialog" aria-labelledby="admin-restore-title">
        <div class="admin-dialog__panel">
            <div class="admin-dialog__head">
                <h2 class="admin-dialog__title" id="admin-restore-title">Khôi phục mặc định?</h2>
            </div>
            <div class="admin-dialog__body">
                <p class="admin-dialog__desc">Các lựa chọn giao diện và điều hướng sẽ được đưa vào bản nháp. Bạn vẫn xem lại được trước khi Lưu.</p>
                <ul class="admin-dialog__list">
                    <li>Đưa về mặc định: 15 px, Inter Variable, Tiêu chuẩn, Theo máy, Xanh dương, Mở rộng, Ghi nhớ, Tổng quan, 10 dòng mỗi trang.</li>
                    <li>Giữ nguyên: trang đã ghim, lịch sử tìm kiếm, lựa chọn cột từng bảng và cấu hình website / Cài đặt hệ thống.</li>
                    <li>Chưa áp dụng cho tới khi bạn chọn Lưu thay đổi.</li>
                </ul>
            </div>
            <div class="admin-dialog__foot">
                <button type="button" class="admin-btn admin-btn--control" data-admin-action="cancel-restore">Hủy</button>
                <button type="button" class="admin-btn admin-btn--primary" data-admin-action="confirm-restore">Đưa mặc định vào bản nháp</button>
            </div>
        </div>
    </dialog>

    <dialog id="admin-leave-dialog" class="admin-dialog" aria-labelledby="admin-leave-title">
        <div class="admin-dialog__panel">
            <div class="admin-dialog__head">
                <h2 class="admin-dialog__title" id="admin-leave-title">Bỏ thay đổi chưa lưu?</h2>
            </div>
            <div class="admin-dialog__body">
                <p class="admin-dialog__desc">Giao diện sẽ trở lại thiết lập đã lưu trên trình duyệt này.</p>
            </div>
            <div class="admin-dialog__foot">
                <button type="button" class="admin-btn admin-btn--control" data-admin-action="leave-stay">Ở lại</button>
                <button type="button" class="admin-btn admin-btn--primary" data-admin-action="leave-discard">Bỏ thay đổi</button>
            </div>
        </div>
    </dialog>

    <div class="admin-toast" id="admin-toast-region" role="status" aria-live="polite" hidden></div>
</x-filament-panels::page>
