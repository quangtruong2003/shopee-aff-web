@php
    $setting = \App\Models\AppSetting::current();
    $zaloNumber = $setting->effectiveContactZaloNumber();
    $contactEmail = $setting->effectiveContactEmail();
    $telegramBot = $setting->effectiveTelegramBotUsername();
    $sections = [
        'lien-he' => '1. Thông tin liên hệ',
        'chuan-bi' => '2. Chuẩn bị thông tin khi cần hỗ trợ',
    ];
@endphp
<x-document-layout title="Liên hệ hỗ trợ" :variant="($shell ?? false) ? 'contact' : null" :sections="$sections">
    <x-slot:description>Kênh hỗ trợ của nền tảng Mua Sắm Hoàn Tiền.</x-slot:description>

    <section id="lien-he" class="space-y-4">
        <h2 class="section-title">{{ $sections['lien-he'] }}</h2>
        <p class="legal-paragraph">Người vận hành: <a class="text-link" href="{{ route('seo.about') }}#nguoi-phu-trach">{{ $setting->effectiveContactOperatorName() }}</a></p>
        <div class="grid gap-4 sm:grid-cols-2">
            <section class="stone-card stone-card--interactive flex flex-col justify-between gap-4">
                <div class="space-y-2.5">
                    <div class="flex items-center gap-2.5">
                        <span class="grid h-9 w-9 shrink-0 place-items-center rounded-[10px] border border-[var(--border)] bg-[var(--surface-subtle)]" aria-hidden="true">
                            <img class="h-5 w-5 object-contain" src="{{ \App\Support\PublicAsset::url('brand/zalo.svg') }}" width="20" height="20" alt="">
                        </span>
                        <h3 class="font-semibold text-[var(--foreground)]">Zalo</h3>
                    </div>
                    <p class="text-base font-semibold tabular-nums text-[var(--foreground)]">{{ $zaloNumber }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a class="btn btn-primary btn-sm" href="https://zalo.me/{{ $zaloNumber }}" rel="noopener noreferrer" target="_blank">Nhắn tin qua Zalo <x-ui-icon name="external" /></a>
                    <button type="button" class="btn btn-secondary btn-sm" data-copy-text="{{ $zaloNumber }}" data-copy-done="Đã chép" data-copy-toast="Đã sao chép số Zalo hỗ trợ." aria-label="Sao chép số Zalo {{ $zaloNumber }}"><x-ui-icon name="copy" /><span data-copy-label>Sao chép</span></button>
                </div>
            </section>

            <section class="stone-card stone-card--interactive flex flex-col justify-between gap-4">
                <div class="space-y-2.5">
                    <div class="flex items-center gap-2.5">
                        <span class="grid h-9 w-9 shrink-0 place-items-center rounded-[10px] border border-[var(--border)] bg-[var(--surface-subtle)]" aria-hidden="true">
                            <img class="h-5 w-5 object-contain" src="{{ \App\Support\PublicAsset::url('brand/gmail.svg') }}" width="20" height="20" alt="">
                        </span>
                        <h3 class="font-semibold text-[var(--foreground)]">Email</h3>
                    </div>
                    <p class="break-all text-sm font-medium text-[var(--foreground)]"><a class="text-link" href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a class="btn btn-secondary btn-sm" href="mailto:{{ $contactEmail }}">Gửi email</a>
                    <button type="button" class="btn btn-secondary btn-sm" data-copy-text="{{ $contactEmail }}" data-copy-done="Đã chép" data-copy-toast="Đã sao chép email hỗ trợ." aria-label="Sao chép email {{ $contactEmail }}"><x-ui-icon name="copy" /><span data-copy-label>Sao chép</span></button>
                </div>
            </section>

            @if($telegramBot)
                <section class="stone-card stone-card--interactive flex flex-col justify-between gap-4 sm:col-span-2">
                    <div class="space-y-2.5">
                        <div class="flex items-center gap-2.5">
                            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-[10px] border border-[var(--border)] bg-[var(--surface-subtle)]" aria-hidden="true">
                                <img class="h-5 w-5 object-contain" src="{{ \App\Support\PublicAsset::url('brand/telegram.svg') }}" width="20" height="20" alt="">
                            </span>
                            <h3 class="font-semibold text-[var(--foreground)]">Bot Telegram</h3>
                        </div>
                        <p class="legal-paragraph">Nhắn nhanh với <strong>&#64;{{ $telegramBot }}</strong> để tạo link hoàn tiền và nhận thông báo trạng thái đơn.</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <a class="btn btn-secondary btn-sm" href="https://t.me/{{ $telegramBot }}" rel="noopener noreferrer" target="_blank">Mở Bot Telegram <x-ui-icon name="external" /></a>
                    </div>
                </section>
            @endif
        </div>
    </section>

    <section id="chuan-bi" class="space-y-4 border-t border-[var(--border)] pt-6">
        <h2 class="section-title">{{ $sections['chuan-bi'] }}</h2>
        <p class="legal-paragraph">Để kiểm tra đơn hoàn tiền, chuẩn bị mã đơn, ngày đặt hàng và trạng thái ghi nhận trong tài khoản. Khi báo lỗi nội dung, gửi đường dẫn bài viết và mô tả thông tin cần đính chính.</p>
        <div class="stone-alert" data-tone="warning">
            <x-ui-icon name="shield-alert" />
            <p>Không cung cấp OTP, mật khẩu hoặc toàn bộ thông tin ngân hàng qua tin nhắn.</p>
        </div>
        <nav class="flex flex-wrap gap-x-5 gap-y-2 border-t border-[var(--border)] pt-4" aria-label="Tài liệu hỗ trợ">
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.cashback-policy') }}">Xem điều kiện hoàn tiền</a>
            <a class="text-link inline-flex min-h-11 items-center" href="{{ route('seo.privacy-center') }}">Trung tâm quyền riêng tư</a>
        </nav>
    </section>
</x-document-layout>
