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
            ];
        }
    }

    $currentValue = old($name, $selected ?? '');
    $selectedBank = collect($normalizedBanks)->first(
        fn (array $b) => strtoupper($b['code']) === strtoupper((string) $currentValue)
    );
@endphp

<div class="account-bank-picker space-y-1.5" data-bank-picker data-placeholder="{{ $placeholder }}">
    <label for="{{ $id }}_trigger" class="block text-sm font-semibold text-slate-800">
        {{ $label }}
        @if ($required)
            <span class="text-[#EE4D2D]" aria-hidden="true">*</span>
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
            @if ($error) aria-describedby="{{ $id }}_error" @endif
            @disabled($disabled)
            class="field-input flex items-center justify-between gap-2 text-left disabled:bg-slate-100 disabled:text-slate-400 disabled:cursor-not-allowed {{ $error ? 'border-[#DC2626]' : '' }}"
        >
            <span
                data-bank-trigger-label
                class="truncate {{ $selectedBank ? 'text-slate-900 font-medium' : 'text-slate-400' }}"
            >
                @if ($selectedBank)
                    {{ $selectedBank['shortName'] }} — {{ $selectedBank['name'] }}
                @else
                    {{ $placeholder }}
                @endif
            </span>

            <span class="inline-flex items-center gap-2 shrink-0">
                <span
                    data-bank-trigger-bin
                    class="{{ $selectedBank ? '' : 'hidden' }} font-mono text-[11px] font-medium px-2 py-0.5 rounded bg-slate-100 text-slate-600"
                >
                    @if ($selectedBank)
                        BIN {{ $selectedBank['bin'] }}
                    @endif
                </span>
                <svg class="w-4 h-4 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                </svg>
            </span>
        </button>

        {{-- Dropdown Panel --}}
        <div
            id="{{ $id }}_panel"
            data-bank-panel
            class="hidden absolute left-0 right-0 mt-1.5 z-30 rounded-xl border border-slate-200 bg-white shadow-xl p-2 space-y-2"
        >
            <div class="relative">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                </svg>
                <input
                    type="search"
                    data-bank-search
                    role="combobox"
                    aria-label="Tìm ngân hàng theo tên, mã hoặc BIN"
                    aria-autocomplete="list"
                    aria-expanded="false"
                    aria-controls="{{ $id }}_list"
                    placeholder="Gõ tên ngân hàng hoặc mã BIN..."
                    autocomplete="off"
                    class="w-full min-h-[40px] pl-9 pr-3 py-2 text-sm rounded-lg border border-slate-200 bg-slate-50 focus:bg-white focus:border-[#EE4D2D] focus:outline-none"
                />
            </div>

            <div id="{{ $id }}_list" data-bank-list role="listbox" aria-label="Ngân hàng phù hợp" class="max-h-60 overflow-y-auto space-y-0.5 pr-0.5"></div>

            <p data-bank-empty role="status" aria-live="polite" class="hidden py-4 text-center text-xs text-slate-500">
                Không tìm thấy ngân hàng phù hợp.
            </p>
        </div>
    </div>

    <script type="application/json" data-banks-json>@json($normalizedBanks)</script>

    @if ($error)
        <p id="{{ $id }}_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $error }}</p>
    @endif
</div>
