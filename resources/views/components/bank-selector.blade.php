@props([
    'banks' => [],
    'name' => 'bank_code',
    'id' => 'bank_code',
    'label' => 'Ngân hàng nhận tiền (VietQR)',
    'selected' => null,
    'required' => false,
    'disabled' => false,
    'error' => null,
    'placeholder' => 'Chọn ngân hàng',
])

@php
    $normalizedBanks = [];
    foreach ($banks as $key => $bank) {
        if (is_array($bank)) {
            $code = (string) ($bank['code'] ?? (is_string($key) ? $key : ''));
            $normalizedBanks[] = [
                'code' => $code,
                'bin' => (string) ($bank['bin'] ?? ''),
                'shortName' => (string) ($bank['shortName'] ?? $bank['short_name'] ?? $code),
                'name' => (string) ($bank['name'] ?? $bank['shortName'] ?? $code),
                'logo' => \App\Support\VietnamBanks::logoUrl($code),
                'color' => \App\Support\VietnamBanks::brandColor($code),
            ];
        }
    }

    $currentValue = old($name, $selected ?? '');
    $selectedBank = collect($normalizedBanks)->first(
        fn (array $b) => strtoupper($b['code']) === strtoupper((string) $currentValue)
    );
@endphp

<div class="bank-picker form-field" data-bank-picker data-placeholder="{{ $placeholder }}">
    <label for="{{ $id }}_trigger">
        {{ $label }}
        @if ($required)
            <span class="text-primary" aria-hidden="true">*</span>
        @endif
    </label>

    <div class="relative">
        <input
            type="hidden"
            id="{{ $id }}"
            name="{{ $name }}"
            value="{{ $currentValue }}"
            data-bank-value
            @if ($selectedBank)
                data-bank-label="{{ $selectedBank['shortName'] }} ({{ $selectedBank['code'] }})"
                data-bank-bin="{{ $selectedBank['bin'] }}"
            @endif
        />

        <button
            type="button"
            id="{{ $id }}_trigger"
            data-bank-trigger
            aria-haspopup="listbox"
            aria-expanded="false"
            aria-controls="{{ $id }}_panel"
            aria-invalid="{{ $error ? 'true' : 'false' }}"
            @if ($required) aria-required="true" @endif
            @if ($error) aria-describedby="{{ $id }}_error" @endif
            @disabled($disabled)
            class="field-input bank-trigger"
        >
            <span class="bank-trigger-main">
                <span
                    data-bank-trigger-logo
                    class="bank-logo-box bank-logo-box--sm {{ $selectedBank ? '' : 'hidden' }}"
                    @if ($selectedBank) style="--bank-brand: {{ $selectedBank['color'] }};" @endif
                    aria-hidden="true"
                >
                    @if ($selectedBank)
                        <img src="{{ $selectedBank['logo'] }}" alt="" width="36" height="22" class="bank-logo-img" loading="lazy" decoding="async"
                            data-image-fallback>
                        <span class="bank-logo-fallback" data-image-placeholder hidden>{{ mb_substr($selectedBank['code'], 0, 4) }}</span>
                    @endif
                </span>
                <span
                    data-bank-trigger-label
                    class="truncate {{ $selectedBank ? 'text-foreground font-medium' : 'text-muted-foreground' }}"
                >
                    @if ($selectedBank)
                        {{ $selectedBank['shortName'] }} · {{ $selectedBank['name'] }}
                    @else
                        {{ $placeholder }}
                    @endif
                </span>
            </span>

            <span class="inline-flex shrink-0 items-center gap-2 text-muted-foreground">
                <span
                    data-bank-trigger-bin
                    class="{{ $selectedBank ? '' : 'hidden' }} bank-bin num-tabular text-xs"
                >
                    @if ($selectedBank)
                        BIN {{ $selectedBank['bin'] }}
                    @endif
                </span>
                <x-ui-icon name="chevron" />
            </span>
        </button>

        <div id="{{ $id }}_panel" data-bank-panel class="bank-panel hidden">
            <div class="bank-search">
                <x-ui-icon name="search" />
                <input
                    type="search"
                    data-bank-search
                    role="combobox"
                    aria-label="Tìm ngân hàng theo tên, mã hoặc BIN"
                    aria-autocomplete="list"
                    aria-expanded="false"
                    aria-controls="{{ $id }}_list"
                    placeholder="Tên ngân hàng hoặc mã BIN"
                    autocomplete="off"
                    class="field-input"
                />
            </div>

            <div id="{{ $id }}_list" data-bank-list role="listbox" aria-label="Ngân hàng phù hợp" class="bank-list"></div>

            <p data-bank-empty role="status" aria-live="polite" class="field-hint hidden px-2 py-3">
                Không tìm thấy ngân hàng phù hợp.
            </p>
        </div>
    </div>

    <script type="application/json" data-banks-json>@json($normalizedBanks)</script>

    @if ($error)
        <p id="{{ $id }}_error" class="account-form-error" role="alert">{{ $error }}</p>
    @endif
</div>
