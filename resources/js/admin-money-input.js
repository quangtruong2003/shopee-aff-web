function formatVndInputValue(value) {
    const text = String(value ?? '').trim();
    const negative = text.startsWith('-');
    const digits = text.replace(/\D+/g, '').replace(/^0+(?=\d)/, '');

    if (!digits) {
        return negative ? '-' : '';
    }

    return (negative ? '-' : '') + digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function formatVndInput(input) {
    if (!(input instanceof HTMLInputElement) || !input.matches('input[data-vn-money]')) {
        return;
    }

    const formatted = formatVndInputValue(input.value);

    if (formatted !== input.value) {
        input.value = formatted;
    }
}

function formatAllVndInputs(root = document) {
    root.querySelectorAll('input[data-vn-money]').forEach(formatVndInput);
}

document.addEventListener('input', (event) => {
    const target = event.target;

    if (target instanceof HTMLInputElement && target.matches('input[data-vn-money]')) {
        formatVndInput(target);
    }
}, true);

document.addEventListener('DOMContentLoaded', () => formatAllVndInputs());
document.addEventListener('livewire:navigated', () => formatAllVndInputs());

if (document.readyState !== 'loading') {
    formatAllVndInputs();
}
