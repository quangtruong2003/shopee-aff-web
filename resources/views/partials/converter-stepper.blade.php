<ol class="converter-stepper" aria-label="Tiến trình đổi link">
    @foreach (['Dán link', 'Tạo link', 'Mua hàng'] as $index => $label)
        @php($step = $index + 1)
        <li data-converter-step="{{ $step }}" data-state="{{ $step === ($currentStep ?? 1) ? 'active' : ($step < ($currentStep ?? 1) ? 'complete' : 'pending') }}" @if($step === ($currentStep ?? 1)) aria-current="step" @endif>
            <span class="converter-step-number" aria-hidden="true"><span>{{ $step }}</span><x-ui-icon name="check" /></span>
            <span>{{ $label }}</span>
        </li>
    @endforeach
</ol>
