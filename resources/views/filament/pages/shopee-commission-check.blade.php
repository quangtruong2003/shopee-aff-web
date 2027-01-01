<x-filament-panels::page>
    @php
        $account = $this->accountContext;
        $result = $commissionResult;
        $money = static fn ($value) => $value === null ? 'Chưa xác định' : number_format((int) $value, 0, ',', '.').' đ';
        $percent = static fn ($value) => $value === null ? 'Chưa xác định' : rtrim(rtrim(number_format((float) $value, 5, ',', '.'), '0'), ',').'%';
        $sourceLabels = [
            'portal_cookie' => 'Shopee Affiliate · Portal Cookie',
            'lg_worker' => 'Shopee Affiliate · LG Browser Worker',
            'open_api' => 'API Shopee',
            'data_api' => 'AddLiveTag',
            'slug' => 'Thông tin từ liên kết',
            'id_only' => 'Chưa có dữ liệu ưu đãi',
        ];
        $reasonLabels = [
            'access_refused' => 'Shopee từ chối truy cập dữ liệu tài khoản. Chưa xác định nguyên nhân cụ thể.',
            'verification_required' => 'Shopee yêu cầu xác minh phiên. Hãy hoàn tất xác minh hợp lệ trước khi kiểm tra lại.',
            'authentication_required' => 'Cần đăng nhập hợp lệ vào tài khoản Shopee đã kết nối.',
            'verification_or_access_refused' => 'Nguồn ghi nhận phiên cần xác minh hoặc truy cập bị từ chối. Chưa xác định trường hợp cụ thể.',
            'csrf_rejected' => 'Phiên tài khoản chưa sẵn sàng cho truy vấn. Hãy kiểm tra lại trạng thái kết nối hợp lệ.',
            'operator_required' => 'Cần quản trị viên kiểm tra kết nối Shopee trước khi thử lại.',
            'session_unverified' => 'Chưa xác minh được phiên của tài khoản.',
            'session_changed' => 'Phiên tài khoản đã thay đổi trong lúc tra cứu.',
            'cookie_unavailable' => 'Nguồn Portal Cookie chưa sẵn sàng.',
            'bridge_unconfigured' => 'Nguồn LG Browser Worker chưa được cấu hình.',
            'worker_busy' => 'LG Browser Worker đang xử lý yêu cầu khác. Vui lòng thử lại sau.',
            'worker_connecting' => 'LG Browser Worker đang kết nối. Vui lòng thử lại sau.',
            'account_mismatch' => 'Tài khoản trả về không khớp với tài khoản Affiliate đang sử dụng.',
            'rate_limited' => 'Shopee đang giới hạn yêu cầu. Hãy kiểm tra lại sau.',
            'cooldown' => 'Nguồn dữ liệu đang tạm nghỉ. Hãy kiểm tra lại sau.',
            'deadline_exhausted' => 'Chưa nhận được phản hồi trong thời gian chờ.',
            'lock_busy' => 'Đang có truy vấn ưu đãi khác. Hãy kiểm tra lại sau.',
            'cap_unverified' => 'Chưa có căn cứ xác minh trần áp dụng cho phần Shopee.',
            'cap_malformed' => 'Dữ liệu trần hoa hồng không hợp lệ.',
            'commission_detail_missing' => 'Nguồn chưa trả đủ chi tiết hoa hồng tài khoản.',
            'invalid_rates' => 'Tỷ lệ hoa hồng trả về không hợp lệ.',
            'no_offer' => 'Nguồn chưa trả ưu đãi cho sản phẩm này.',
            'negative_cache' => 'Dữ liệu chưa khả dụng ở lần kiểm tra gần đây.',
            'account_unconfigured' => 'Chưa cấu hình tài khoản Affiliate để đối chiếu.',
            'not_configured' => 'Nguồn dữ liệu tài khoản chưa được cấu hình.',
        ];
        $stageLabels = ['lookup' => 'Nhận diện hoặc đối chiếu sản phẩm', 'transport' => 'Kết nối nguồn dữ liệu', 'direct' => 'Portal Cookie', 'worker' => 'LG Browser Worker'];
        $sessionLabels = [
            'ready' => 'Đã ghi nhận trạng thái sẵn sàng',
            'verified' => 'Đã ghi nhận phiên hợp lệ',
            'valid' => 'Đã ghi nhận phiên hợp lệ',
            'unverified' => 'Chưa xác minh',
            'unconfigured' => 'Chưa cấu hình',
            'login_required' => 'Cần đăng nhập',
            'verification_required' => 'Ghi nhận cần xác minh hoặc bị từ chối truy cập',
            'rate_limited' => 'Đang giới hạn yêu cầu',
            'cooldown' => 'Đang tạm nghỉ',
            'access_refused' => 'Truy cập bị từ chối',
            'offline' => 'Chưa kết nối',
            'cookie_expired' => 'Phiên đã hết hạn',
            'needs_login' => 'Cần đăng nhập lại',
            'account_mismatch' => 'Tài khoản không khớp',
            'operator_required' => 'Cần kiểm tra kết nối',
        ];
        $hasResult = $result !== null && ! $commissionError;
        $hasProduct = $hasResult && (($result['product_name'] ?? null) || ($result['item_id'] ?? null));
        $status = $result['status'] ?? null;
        $verified = $status === 'verified' && in_array($result['source'] ?? null, ['portal_cookie', 'lg_worker'], true);
    @endphp

    <div class="admin-commission-inspector" x-data="{
        dirty: false, checking: false, showPending: false, transportFailed: false, revealTimer: null,
        destroy() { clearTimeout(this.revealTimer) }
    }">
        <x-filament::section class="admin-commission-panel">
            <x-slot name="heading">Tra cứu sản phẩm</x-slot>
            <x-slot name="description">Chỉ đọc ưu đãi của tài khoản; không tạo short link hay thay đổi đơn hàng.</x-slot>

            <div class="admin-commission-panel-body" data-commission-inspector>
                <div class="admin-commission-account" data-commission-context>
                    <div class="admin-commission-account__headline">
                        <p class="admin-commission-account__label">Tài khoản đối chiếu</p>
                        <p class="admin-commission-account__identity">
                            <bdi>{{ $account['affiliate_masked'] ?? 'Chưa xác định Affiliate ID' }}</bdi>{{ ($account['account_kind'] ?? null) === 'fallback' ? ' · Tài khoản dự phòng' : '' }}
                        </p>
                        <x-filament::badge color="gray">{{ $sessionLabels[$account['session_status'] ?? ''] ?? 'Chưa có trạng thái phiên' }}</x-filament::badge>
                    </div>
                    <p class="admin-commission-account__caution">Trạng thái phiên không xác nhận ưu đãi của sản phẩm.</p>
                </div>

                <form x-on:submit.prevent="
                    if (checking) return
                    checking = true
                    transportFailed = false
                    revealTimer = setTimeout(() => { showPending = true }, 150)
                    try {
                        await $wire.testCommission()
                        dirty = false
                    } catch {
                        transportFailed = true
                    } finally {
                        clearTimeout(revealTimer)
                        revealTimer = null
                        showPending = false
                        checking = false
                    }
                " class="admin-commission-form">
                    <div class="admin-commission-form__field">
                        <label for="commission-product-input" class="block text-sm font-semibold text-gray-950 dark:text-white">Link sản phẩm Shopee</label>
                        <x-filament::input.wrapper :valid="! $errors->has('productInput')">
                            <x-filament::input
                                id="commission-product-input"
                                type="text"
                                wire:model="productInput"
                                wire:loading.attr="readonly"
                                wire:target="testCommission"
                                x-on:input="dirty = true; transportFailed = false"
                                inputmode="url"
                                autocomplete="off"
                                spellcheck="false"
                                placeholder="Link Shopee đầy đủ"
                                maxlength="2048"
                                aria-describedby="commission-input-hint{{ $errors->has('productInput') ? ' commission-input-error' : '' }}"
                                :aria-invalid="$errors->has('productInput') ? 'true' : 'false'"
                            />
                        </x-filament::input.wrapper>
                        @error('productInput')
                            <p id="commission-input-error" role="alert" class="text-sm font-medium text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>
                    <x-filament::button type="submit" icon="heroicon-o-magnifying-glass" class="admin-commission-submit" wire:loading.attr="disabled" wire:target="testCommission" x-bind:disabled="checking">
                        Kiểm tra hoa hồng
                    </x-filament::button>
                </form>

                <p
                    role="status"
                    data-commission-loading-announcement
                    x-text="checking ? 'Đang tra cứu kết quả hoa hồng.' : ''"
                    style="position:absolute;inline-size:1px;block-size:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap"
                ></p>

                <div class="admin-commission-result-slot" data-commission-result-slot x-bind:aria-busy="checking ? 'true' : 'false'">
                    <div x-cloak x-show="dirty && !checking && !transportFailed" role="status" class="admin-commission-result-notice rounded-xl border border-gray-200 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        Liên kết đã thay đổi. Chọn Kiểm tra hoa hồng để xem kết quả mới.
                    </div>

                    <p x-cloak x-show="transportFailed && !checking" role="alert" class="admin-commission-result-notice rounded-xl border border-danger-300 bg-danger-50 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">Không nhận được kết quả mới. Hãy kiểm tra kết nối rồi thử lại.</p>

                    @unless ($hasResult)
                        <div x-show="!dirty && !checking && !transportFailed">
                            @if ($commissionError)
                                <div role="alert" class="admin-commission-result-notice rounded-xl border border-danger-300 bg-danger-50 text-sm text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">
                                    {{ $commissionError }}
                                </div>
                            @else
                                <p class="admin-commission-result-notice rounded-xl border border-dashed border-gray-300 text-sm text-gray-600 dark:border-white/15 dark:text-gray-300" role="status">Chưa kiểm tra sản phẩm nào. Hệ thống chỉ truy vấn khi chọn nút kiểm tra.</p>
                            @endif
                        </div>
                    @endunless

                    <div
                        wire:key="commission-result-display"
                        class="admin-commission-result"
                        x-cloak
                        x-show="showPending || (!checking && !dirty && !transportFailed && $wire.commissionResult !== null && !$wire.commissionError)"
                        x-bind:aria-hidden="(checking || dirty || transportFailed) ? 'true' : null"
                        x-bind:inert="checking || dirty || transportFailed"
                        @if ($hasResult)
                            role="region"
                            aria-label="Kết quả kiểm tra hoa hồng"
                            data-commission-result
                        @endif
                    >
                        @php
                            $summaryTone = match (true) {
                                $hasResult && $verified => 'border-success-300 bg-success-50 dark:border-success-500/40 dark:bg-success-500/10',
                                $hasResult => 'border-warning-300 bg-warning-50 dark:border-warning-500/40 dark:bg-warning-500/10',
                                default => 'border-gray-200 dark:border-white/10',
                            };
                        @endphp
                        <div class="admin-commission-result-summary rounded-xl border"
                             x-bind:class="checking ? 'border-gray-200 dark:border-white/10' : @js($summaryTone)">
                            <div class="admin-commission-result-lead" role="status">
                                <dl class="admin-commission-result-total">
                                    <dt class="admin-commission-result-label">
                                        <x-admin.pending-value target="testCommission" size="long" pending="checking" visible="showPending">
                                            @if ($hasResult)
                                                <span>{{ $verified ? 'Tổng hoa hồng dự kiến' : ($status === 'reference' ? 'Hoa hồng tham khảo' : 'Tổng hoa hồng chưa xác minh') }}</span>@if ($verified)<span class="admin-commission-result-qualifier">, chưa đối soát</span>@elseif ($status === 'reference')<span class="admin-commission-result-qualifier">, chưa đối chiếu tài khoản</span>@endif
                                            @endif
                                        </x-admin.pending-value>
                                    </dt>
                                    <dd class="admin-commission-result-amount {{ $verified ? 'text-success-700 dark:text-success-300' : 'text-gray-950 dark:text-white' }} {{ $hasResult && (! ($verified || $status === 'reference') || ($result['total_commission_vnd'] ?? null) === null) ? 'admin-commission-result-amount--unknown' : '' }}" data-commission-value="total">
                                        <x-admin.pending-value target="testCommission" size="short" pending="checking" visible="showPending">
                                            @if ($hasResult)
                                                {{ $money(($verified || $status === 'reference') ? ($result['total_commission_vnd'] ?? null) : null) }}
                                            @endif
                                        </x-admin.pending-value>
                                    </dd>
                                </dl>
                                <div class="admin-commission-result-status">
                                    <x-admin.pending-value target="testCommission" size="long" pending="checking" visible="showPending" class="text-xs">
                                        @if ($hasResult)
                                            <x-filament::badge :color="$verified ? 'success' : 'warning'" :icon="$verified ? 'heroicon-o-check-circle' : 'heroicon-o-information-circle'">
                                                {{ $verified ? 'Đã đối chiếu với tài khoản' : ($status === 'reference' ? 'Dữ liệu tham khảo' : 'Chưa lấy được dữ liệu tài khoản') }}
                                            </x-filament::badge>
                                        @endif
                                    </x-admin.pending-value>
                                    @if ($hasResult && ($result['checked_at'] ?? null))
                                        <span x-show="!checking" class="admin-commission-result-checked">Kiểm tra: {{ $result['checked_at'] }}</span>
                                    @endif
                                </div>
                            </div>
                            @if ($hasResult)
                                <div x-show="!checking" class="contents">
                                    @if ($verified)
                                        <p class="admin-commission-result-rate">Tổng tỷ lệ: {{ $percent($result['total_rate_percent'] ?? null) }} trước giới hạn trần</p>
                                    @elseif ($status === 'reference' && ($result['total_rate_percent'] ?? null) !== null)
                                        <p class="admin-commission-result-rate">Tỷ lệ tham khảo: {{ $percent($result['total_rate_percent']) }}</p>
                                    @endif
                                    @if ($result['affiliate_masked'] ?? null)
                                        <p class="mt-2 text-xs font-medium text-gray-700 dark:text-gray-200">Tài khoản của kết quả: {{ $result['affiliate_masked'] }}</p>
                                    @endif
                                    @if ($verified)
                                        <p class="mt-2 text-sm text-gray-800 dark:text-gray-100">Nguồn: {{ $sourceLabels[$result['source']] }}. Đây là ưu đãi được ghi nhận cho tài khoản, chưa phải hoa hồng đã đối soát.</p>
                                        @if ($result['cache_hit'] ?? false)
                                            <p class="mt-1 text-xs text-gray-700 dark:text-gray-200">Sử dụng kết quả tài khoản đã xác minh trong bộ nhớ đệm (tối đa 2 phút), không phải truy vấn mới trực tiếp.</p>
                                        @endif
                                    @else
                                        <p class="mt-2 text-sm text-gray-800 dark:text-gray-100">{{ $reasonLabels[$result['reason'] ?? ''] ?? 'Chưa xác minh được ưu đãi của tài khoản cho sản phẩm này.' }}</p>
                                        @if (isset($stageLabels[$result['reason_stage'] ?? '']))
                                            <p class="mt-1 text-xs text-gray-700 dark:text-gray-200">Giai đoạn: {{ $stageLabels[$result['reason_stage']] }}.</p>
                                        @endif
                                        @if ($result['cache_hit'] ?? false)
                                            <p class="mt-1 text-xs text-gray-700 dark:text-gray-200">Sử dụng kết quả tra cứu tài khoản gần nhất từ bộ nhớ đệm, không gửi yêu cầu mới tới tài khoản.</p>
                                        @endif
                                        @if ($status === 'reference')
                                            <p class="mt-1 text-sm text-gray-800 dark:text-gray-100">Nguồn tham khảo: {{ $sourceLabels[$result['source'] ?? ''] ?? 'Chưa xác định' }}. Không dùng số liệu này để xác nhận hoa hồng thực nhận.</p>
                                        @endif
                                    @endif
                                </div>
                            @endif
                        </div>

                        <div class="admin-commission-product-summary rounded-xl border border-gray-200 dark:border-white/10">
                            <div class="min-w-0" @unless ($hasProduct) x-show="showPending" @endunless>
                                <h3 class="break-words text-base font-semibold text-gray-950 dark:text-white">
                                    <x-admin.pending-value target="testCommission" size="long" pending="checking" visible="showPending">
                                        @if ($hasProduct)
                                            {{ $result['product_name'] ?? 'Sản phẩm đã nhận diện' }}
                                        @endif
                                    </x-admin.pending-value>
                                </h3>
                                <p class="mt-1 break-all text-xs text-gray-600 dark:text-gray-300">
                                    <x-admin.pending-value target="testCommission" pending="checking" visible="showPending">
                                        @if ($hasProduct)
                                            Shop: {{ $result['shop_id'] ?? '—' }} · Sản phẩm: {{ $result['item_id'] ?? '—' }}
                                        @endif
                                    </x-admin.pending-value>
                                </p>
                            </div>
                            <dl class="admin-commission-product-price" @unless ($hasProduct) x-bind:style="showPending ? null : 'grid-column:1/-1'" @endunless>
                                <dt class="text-sm text-gray-600 dark:text-gray-300">Giá sản phẩm ghi nhận</dt>
                                <dd class="break-words text-xl font-semibold tabular-nums text-gray-950 dark:text-white" data-commission-value="price">
                                    <x-admin.pending-value target="testCommission" size="short" pending="checking" visible="showPending">@if ($hasResult){{ $money($result['price_vnd'] ?? null) }}@endif</x-admin.pending-value>
                                </dd>
                            </dl>
                        </div>

                        @if ($hasResult)
                            <div x-show="!checking" class="contents">
                                @if ($verified)
                                    <div class="space-y-3" data-commission-breakdown>
                                        <h4 class="text-sm font-semibold text-gray-950 dark:text-white">Chi tiết hoa hồng tài khoản</h4>
                                        <dl class="admin-commission-detail-grid grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2">
                                            <div class="min-w-0 space-y-2 rounded-xl border border-gray-200 p-3 sm:p-4 dark:border-white/10">
                                                <dt class="text-sm font-medium text-gray-950 dark:text-white">Hoa hồng sàn Shopee</dt>
                                                <dd class="break-words text-lg font-semibold tabular-nums text-gray-950 dark:text-white" data-commission-value="platform">{{ $money($result['platform_amount_vnd'] ?? null) }}</dd>
                                                <dd class="admin-commission-detail-subpair text-sm text-gray-600 dark:text-gray-300"><span>Tỷ lệ:</span> <span data-commission-value="platform-rate">{{ $percent($result['platform_rate_percent'] ?? null) }}</span></dd>
                                                <dd class="admin-commission-detail-subpair text-sm text-gray-600 dark:text-gray-300"><span>Trần sàn:</span> <span data-commission-value="cap">{{ $money($result['cap_vnd'] ?? null) }}</span></dd>
                                                @if ($result['is_capped'] ?? false)
                                                    <dd class="text-xs font-semibold text-warning-700 dark:text-warning-300">Đã áp dụng giới hạn trần sàn.</dd>
                                                @endif
                                            </div>
                                            <div class="min-w-0 space-y-2 rounded-xl border border-gray-200 p-3 sm:p-4 dark:border-white/10">
                                                <dt class="text-sm font-medium text-gray-950 dark:text-white">Hoa hồng XTRA</dt>
                                                <dd class="break-words text-lg font-semibold tabular-nums text-gray-950 dark:text-white" data-commission-value="seller">{{ $money($result['seller_amount_vnd'] ?? null) }}</dd>
                                                <dd class="admin-commission-detail-subpair text-sm text-gray-600 dark:text-gray-300"><span>Tỷ lệ:</span> <span data-commission-value="seller-rate">{{ $percent($result['seller_rate_percent'] ?? null) }}</span></dd>
                                                <dd class="text-xs text-gray-600 dark:text-gray-300">Phần XTRA không áp trần hoa hồng sàn.</dd>
                                            </div>
                                        </dl>
                                        <dl class="admin-commission-detail-grid grid min-w-0 grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-gray-50 p-3 sm:grid-cols-2 sm:p-4 dark:border-white/10 dark:bg-white/5">
                                            <div class="min-w-0">
                                                <dt class="text-sm text-gray-600 dark:text-gray-300">Tiền hoàn dự kiến ({{ $percent($result['cashback_rate_percent'] ?? null) }} hoa hồng)</dt>
                                                <dd class="mt-1 break-words text-lg font-semibold tabular-nums text-gray-950 dark:text-white" data-commission-value="cashback">{{ $money($result['cashback_vnd'] ?? null) }}</dd>
                                            </div>
                                            <div class="min-w-0">
                                                <dt class="text-sm text-gray-600 dark:text-gray-300">Phần còn lại trước giới thiệu &amp; chi phí</dt>
                                                <dd class="mt-1 break-words text-lg font-semibold tabular-nums text-gray-950 dark:text-white" data-commission-value="retained">{{ $money($result['retained_vnd'] ?? null) }}</dd>
                                            </div>
                                        </dl>
                                        <p class="text-xs leading-relaxed text-gray-600 dark:text-gray-300">Đây là mô phỏng theo giá ghi nhận và tỷ lệ hoàn tiền mặc định đang cấu hình. Hoa hồng được duyệt còn phụ thuộc vào phân loại, đơn hàng đủ điều kiện và kết quả đối soát.</p>
                                    </div>
                                @else
                                    <p class="text-xs leading-relaxed text-gray-600 dark:text-gray-300">Chưa hiển thị phân bổ hoa hồng sàn/XTRA, trần sàn hay số tiền hoàn vì chưa có căn cứ xác nhận ưu đãi tài khoản.</p>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                <p id="commission-input-hint" class="admin-commission-form__hint">Dán link đầy đủ của sản phẩm Shopee Việt Nam. Với link rút gọn, mở Shopee rồi sao chép địa chỉ sản phẩm đầy đủ.</p>

                <div class="admin-commission-connection" data-commission-connection>
                    <p class="admin-commission-connection__timestamp">
                        @if ($account['last_checked_at'] ?? null)
                            Trạng thái lần trước: <bdi>{{ $account['last_checked_at'] }}</bdi>.
                        @else
                            Chưa ghi nhận lần xác minh gần nhất.
                        @endif
                    </p>
                    <x-filament::button tag="a" color="gray" outlined icon="heroicon-o-arrow-right" icon-position="after" class="admin-commission-connect" :href="\App\Filament\Pages\ShopeeBrowserWorker::getUrl()">Quản lý kết nối Shopee</x-filament::button>
                </div>

            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
