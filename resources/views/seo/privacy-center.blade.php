@extends('layouts.app')
@section('title', 'Trung tâm quyền riêng tư')
@section('description', 'Quản lý lựa chọn thống kê, điều khoản và yêu cầu về dữ liệu cá nhân của bạn.')
@section('content')
@php
    $setting = $appSetting ?? \App\Models\AppSetting::current();
    $telegramBotUsername = $setting->effectiveTelegramBotUsername();
    $oldMessage = (string) old('privacy_message', '');
@endphp
<section class="mx-auto max-w-4xl space-y-6">
    <div class="space-y-3">
        <nav aria-label="Đường dẫn" class="stone-breadcrumb">
            <ol>
                <li><a href="{{ route('converter.index') }}">Trang chủ</a></li>
                <li aria-hidden="true">/</li>
                <li><span aria-current="page">Trung tâm quyền riêng tư</span></li>
            </ol>
        </nav>

        <header class="space-y-3 border-b border-[var(--border)] pb-5">
            <h1 class="page-title">Trung tâm quyền riêng tư</h1>
            <p class="page-description">Quản lý lựa chọn thống kê, điều khoản và yêu cầu về dữ liệu cá nhân của bạn.</p>
        </header>
    </div>

    @if(isset($privacyNotifications) && $privacyNotifications->isNotEmpty())
        <section class="stone-alert flex-col gap-2" data-tone="info" aria-label="Thông báo yêu cầu dữ liệu cá nhân">
            <h2 class="text-sm font-semibold">Thông báo mới</h2>
            <ul class="space-y-1">
                @foreach($privacyNotifications as $notification)
                    @php
                        $notice = is_array($notification->data) ? $notification->data : [];
                    @endphp
                    <li>
                        <a class="text-link inline-flex min-h-11 items-center" href="{{ route('privacy.requests.show', (string) ($notice['reference'] ?? '')) }}">
                            Yêu cầu dữ liệu cá nhân đã được cập nhật: {{ $notice['status_label'] ?? '' }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="legal-panel space-y-4">
        <h2 class="section-title">Lựa chọn quyền riêng tư</h2>
        <div class="privacy-setting">
            <div>
                <strong>Cookie thiết yếu</strong>
                <p>Duy trì phiên đăng nhập, bảo mật và vận hành.</p>
            </div>
            <span class="record-status" data-tone="success">Luôn bật</span>
        </div>
        <div class="privacy-setting">
            <div>
                <strong>Thống kê nội bộ</strong>
                <p>Số liệu tổng hợp, không tạo hồ sơ truy cập cá nhân.</p>
            </div>
            <span class="record-status" @if($setting->isInternalAnalyticsEnabled()) data-tone="success" @endif>{{ $setting->isInternalAnalyticsEnabled() ? 'Đang bật' : 'Đã tắt' }}</span>
        </div>
        <div class="space-y-2.5 border-t border-[var(--border)] pt-3">
            <h3 class="text-sm font-semibold text-[var(--foreground)]">Google Analytics tùy chọn</h3>
            @if(auth()->user()?->is_admin)
                <p class="text-sm text-[var(--muted-foreground)]">Analytics không áp dụng cho tài khoản quản trị.</p>
            @else
                <p class="text-sm text-[var(--muted-foreground)]">Lựa chọn áp dụng cho trình duyệt này. Từ chối không ảnh hưởng quyền hoàn tiền.</p>
                <button type="button" class="btn btn-secondary" data-analytics-preferences>Quản lý lựa chọn Analytics</button>
            @endif
        </div>
        <div class="border-t border-[var(--border)] pt-2">
            <a class="text-link inline-flex min-h-11 items-center text-sm" href="{{ route('seo.privacy') }}">Đọc chính sách bảo mật</a>
        </div>
    </section>

    @auth
        <section class="legal-panel space-y-3">
            <h2 class="section-title">Chấp thuận điều khoản</h2>
            <p class="field-hint">Bạn có thể xem và xác nhận tại đây nếu muốn. Không cần xác nhận lại để đăng nhập hoặc tạo link.</p>
            <p class="text-sm">Phiên bản hiện tại: <strong class="tabular-nums">{{ $terms->version }}</strong>. <a class="text-link" href="{{ route('seo.terms') }}">Đọc điều khoản</a></p>
            @if($accepted->has($terms->id))
                <p class="record-status" data-tone="success">
                    <x-ui-icon name="check" />
                    <span>Đã xác nhận phiên bản hiện tại.</span>
                </p>
            @else
                <form method="post" action="{{ route('legal.accept') }}" data-no-progress class="space-y-3">
                    @csrf
                    <input type="hidden" name="document_id" value="{{ $terms->id }}">
                    <label for="privacy-accept-terms" class="flex min-h-11 cursor-pointer items-start gap-3 py-2 text-sm leading-6">
                        <input id="privacy-accept-terms" type="checkbox" name="accept_terms" value="1" required class="mt-1 h-4 w-4 shrink-0 accent-[var(--primary)]" @error('accept_terms') aria-invalid="true" aria-describedby="privacy-terms-error" @enderror>
                        <span>Tôi đã đọc và đồng ý với điều khoản sử dụng phiên bản {{ $terms->version }}.</span>
                    </label>
                    @error('accept_terms')<p id="privacy-terms-error" class="account-form-error" role="alert">{{ $message }}</p>@enderror
                    <button class="btn btn-primary" type="submit">Xác nhận điều khoản</button>
                </form>
            @endif
            @if($accepted->isNotEmpty())
                <div class="space-y-2 border-t border-[var(--border)] pt-3">
                    <h3 class="text-sm font-semibold">Lịch sử chấp thuận</h3>
                    <ul class="divide-y divide-[var(--border)] text-sm">
                        @foreach($history as $item)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                <a class="text-link inline-flex min-h-11 items-center" href="{{ route('legal.version', ['kind' => $item->kind, 'version' => $item->version]) }}">Phiên bản {{ $item->version }}</a>
                                <span class="text-[var(--muted-foreground)] tabular-nums">{{ \Illuminate\Support\Carbon::parse($accepted[$item->id])->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>

        <section class="legal-panel space-y-4">
            <h2 class="section-title">Tải bản sao dữ liệu</h2>
            <p class="text-sm leading-relaxed text-[var(--muted-foreground)]">Bản xuất tự phục vụ gồm hồ sơ tài khoản, đơn, ví, lệnh rút, link, yêu cầu và lịch sử chấp thuận. Nếu cần thông tin bổ sung, hãy gửi yêu cầu truy cập. Tệp có thông tin cá nhân; chỉ lưu trên thiết bị tin cậy.</p>
            @if($exportAuthorized)
                <nav class="flex flex-wrap gap-2" aria-label="Tải dữ liệu">
                    @foreach(['json' => 'Dữ liệu JSON', 'orders' => 'Đơn hàng CSV', 'wallet' => 'Giao dịch CSV', 'withdrawals' => 'Rút tiền CSV'] as $format => $label)
                        <a class="btn btn-secondary" data-no-progress href="{{ route('privacy.export', $format) }}"><x-ui-icon name="download" /> {{ $label }}</a>
                    @endforeach
                </nav>
            @else
                <p class="text-sm">Xác minh lại danh tính để tải dữ liệu. Phiên xác minh có hiệu lực 5 phút.</p>
                <div class="space-y-3">
                    @if(auth()->user()->getAuthPassword())
                        <form method="post" action="{{ route('profile.reauth') }}" data-no-progress class="space-y-2.5 max-w-md">
                            @csrf
                            <input type="hidden" name="scope" value="privacy">
                            <div class="space-y-1.5">
                                <label class="field-label" for="privacy-password">Mật khẩu hiện tại</label>
                                <input id="privacy-password" name="current_password" type="password" autocomplete="current-password" required class="field-input w-full" @error('current_password') aria-invalid="true" aria-describedby="privacy-password-error" @enderror>
                            </div>
                            <button type="submit" class="btn btn-secondary">Xác minh</button>
                        </form>
                    @endif
                    @if((auth()->user()->google_id && $setting->isGoogleConfigured()) || (auth()->user()->telegram_id && $telegramBotUsername))
                        <div class="flex flex-wrap items-center gap-2 pt-1">
                            @if(auth()->user()->google_id && $setting->isGoogleConfigured())
                                <form method="post" action="{{ route('profile.reauth') }}" data-no-progress>@csrf<input type="hidden" name="scope" value="privacy"><input type="hidden" name="provider" value="google"><button type="submit" class="btn btn-secondary">Xác minh bằng Google</button></form>
                            @endif
                            @if(auth()->user()->telegram_id && $telegramBotUsername)
                                <form method="post" action="{{ route('profile.reauth') }}" data-no-progress>@csrf<input type="hidden" name="scope" value="privacy"><input type="hidden" name="provider" value="telegram"><button type="submit" class="btn btn-secondary">Bắt đầu xác minh Telegram</button></form>
                            @endif
                        </div>
                    @endif
                    @if(auth()->user()->telegram_id && $telegramBotUsername)
                        <div class="space-y-1">
                            <p class="field-hint">Sau khi bắt đầu, mở Bot, gửi /web và xác nhận liên kết trên cùng trình duyệt.</p>
                            <a class="text-link inline-flex min-h-11 items-center text-sm" href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer">Mở Bot Telegram <x-ui-icon name="external" /></a>
                        </div>
                    @endif
                </div>
                @error('current_password')<p id="privacy-password-error" class="account-form-error" role="alert">{{ $message }}</p>@enderror
                @error('reauth')<p class="account-form-error" role="alert">{{ $message }}</p>@enderror
            @endif
        </section>

        <section class="legal-panel space-y-4">
            <h2 class="section-title">Gửi yêu cầu hoặc khiếu nại</h2>
            <p class="text-sm leading-relaxed text-[var(--muted-foreground)]">Chọn quyền cần thực hiện. Việc gửi yêu cầu xóa không tự động xóa tài khoản, số dư hoặc giao dịch. Chúng tôi sẽ xác minh danh tính và xử lý theo quy định áp dụng.</p>
            <form method="post" action="{{ route('privacy.requests.store') }}" data-no-progress class="space-y-4">
                @csrf
                <div class="space-y-1.5">
                    <label for="privacy-kind" class="field-label">Loại yêu cầu</label>
                    <select id="privacy-kind" class="field-input w-full" name="kind" required @error('kind') aria-invalid="true" aria-describedby="privacy-kind-error" @enderror>
                        @foreach(\App\Models\PrivacyRequest::KINDS as $key => $label)
                            <option value="{{ $key }}" @selected(old('kind') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('kind')<p id="privacy-kind-error" class="account-form-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="space-y-1.5">
                    <div class="flex items-baseline justify-between gap-2">
                        <label for="privacy-message" class="field-label">Nội dung yêu cầu</label>
                        <span id="privacy-message-count" class="text-xs text-[var(--muted-foreground)] num-tabular">{{ number_format(mb_strlen($oldMessage), 0, ',', '.') }} / 3.000</span>
                    </div>
                    <textarea id="privacy-message" name="privacy_message" rows="5" maxlength="3000" required data-char-count="privacy-message-count" class="field-input w-full" aria-describedby="privacy-message-hint{{ $errors->has('privacy_message') ? ' privacy-message-error' : '' }}" @error('privacy_message') aria-invalid="true" @enderror>{{ $oldMessage }}</textarea>
                    <p id="privacy-message-hint" class="field-hint">Không gửi mật khẩu, OTP, giấy tờ tùy thân hoặc toàn bộ số tài khoản ngân hàng.</p>
                    @error('privacy_message')<p id="privacy-message-error" class="account-form-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="btn btn-primary">Gửi yêu cầu</button>
            </form>
        </section>

        <section class="legal-panel space-y-3">
            <h2 class="section-title">Yêu cầu của tôi</h2>
            @forelse($requests as $record)
                @php
                    $recordTone = match ($record->status) {
                        'closed' => 'success',
                        'responded' => 'info',
                        'reviewing' => 'warning',
                        default => null,
                    };
                @endphp
                <a class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--border)] py-3 first:pt-0 last:border-b-0 last:pb-0 text-link" href="{{ route('privacy.requests.show', $record->reference) }}">
                    <span class="min-w-0">
                        <span class="block font-semibold text-[var(--foreground)]">{{ \App\Models\PrivacyRequest::KINDS[$record->kind] }}</span>
                        <span class="mt-1 block text-xs font-normal text-[var(--muted-foreground)] tabular-nums">{{ $record->created_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</span>
                    </span>
                    <span class="record-status" @if($recordTone) data-tone="{{ $recordTone }}" @endif>{{ \App\Models\PrivacyRequest::STATUSES[$record->status] }}</span>
                </a>
            @empty
                <p class="text-sm text-[var(--muted-foreground)]">Chưa có yêu cầu nào.</p>
            @endforelse
            {{ $requests->links() }}
        </section>
    @else
        <section class="legal-panel space-y-4">
            <h2 class="section-title">Quyền đối với dữ liệu cá nhân</h2>
            <p class="text-sm leading-relaxed text-[var(--muted-foreground)]">Đăng nhập để gửi và theo dõi yêu cầu truy cập, chỉnh sửa, cung cấp, xóa dữ liệu hoặc khiếu nại. Nếu không thể đăng nhập hoặc là người đại diện, liên hệ trực tiếp để được hướng dẫn xác minh.</p>
            <div class="flex flex-wrap items-center gap-3">
                <a class="btn btn-primary" href="{{ route('login') }}">Đăng nhập</a>
                <a class="btn btn-secondary" href="{{ route('seo.contact') }}">Liên hệ hỗ trợ</a>
            </div>
        </section>
    @endauth
</section>
@endsection
