@props([
    'target',
    'alternate' => null,
    'allowedArguments' => null,
    'retainFailure' => false,
    'validationFields' => [],
    'alternateValidationFields' => null,
    'announcement' => 'Đang tra cứu dữ liệu.',
])

@php
    if ($allowedArguments !== null) {
        if (! is_array($allowedArguments) || ! array_is_list($allowedArguments)
            || $allowedArguments === [] || count($allowedArguments) > 16
            || collect($allowedArguments)->contains(fn ($argument) => ! is_string($argument)
                || strlen($argument) < 1 || strlen($argument) > 32
                || preg_match('/[[:cntrl:]]/', $argument) === 1)
            || count(array_unique($allowedArguments, SORT_STRING)) !== count($allowedArguments)) {
            throw new InvalidArgumentException('A pending query requires a bounded, unique static argument allowlist.');
        }
    }
@endphp

{{-- The task owns one explicit Livewire action. Its optional parent memory survives native tab remounts. --}}
<div {{ $attributes }} x-data="{
    taskState: {
        sequence: 0, checking: false, startedAt: 0,
        showPending: false, longPending: false, retainSettledShape: false,
        requestRejected: false, transportFailed: false,
    },
    revealTimer: null,
    longTimer: null,
    init() {
        @if ($retainFailure)
            const key = @js($target);
            adminQueryTasks[key] ??= this.taskState;
            this.taskState = adminQueryTasks[key];
        @endif
        this.$watch('taskState.checking', value => {
            if (value) this.armTimers(this.taskState.sequence);
            else this.clearTimers();
        });
        if (this.checking) this.armTimers(this.taskState.sequence);
    },
    get checking() { return this.taskState.checking },
    get showPending() { return this.taskState.showPending },
    get longPending() { return this.taskState.longPending },
    get retainSettledShape() { return this.taskState.retainSettledShape },
    get requestRejected() { return this.taskState.requestRejected },
    get transportFailed() { return this.taskState.transportFailed },
    clearTimers() {
        clearTimeout(this.revealTimer);
        clearTimeout(this.longTimer);
        this.revealTimer = null;
        this.longTimer = null;
    },
    armTimers(token) {
        this.clearTimers();
        const state = this.taskState;
        if (!state.checking || state.sequence !== token) return;
        const elapsed = Math.max(0, performance.now() - state.startedAt);
        const arm = (timer, flag, delay) => {
            if (state[flag]) return;
            const remaining = delay - elapsed;
            if (remaining <= 0) { state[flag] = true; return; }
            this[timer] = setTimeout(() => {
                if (state.checking && state.sequence === token) state[flag] = true;
            }, remaining);
        };
        arm('revealTimer', 'showPending', 150);
        arm('longTimer', 'longPending', 15000);
    },
    async submitQuery(method = @js($target), ...args) {
        const state = this.taskState;
        const primary = @js($target);
        const alternate = @js($alternate);
        const allowed = @js($allowedArguments);
        const exactPrimary = method === primary && (allowed === null
            ? args.length === 0
            : args.length === 1 && typeof args[0] === 'string' && allowed.includes(args[0]));
        const exactAlternate = typeof alternate === 'string' && method === alternate && args.length === 0;
        if (state.checking || typeof method !== 'string' || !(exactPrimary || exactAlternate)) return;
        const token = ++state.sequence;
        state.retainSettledShape = !state.requestRejected;
        state.requestRejected = true;
        state.transportFailed = false;
        state.showPending = false;
        state.longPending = false;
        state.startedAt = performance.now();
        state.checking = true;
        this.armTimers(token);
        let merged = false;
        let removeObserver = () => {};
        const wire = $wire;
        try {
            removeObserver = wire.$interceptMessage(method, ({ onSuccess }) => {
                onSuccess(({ onSync }) => { onSync(() => { merged = true; }); });
            });
            await wire[method](...args);
            if (state.sequence !== token) return;
            const fields = method === @js($target) ? @js($validationFields) : @js($alternateValidationFields ?? $validationFields);
            const invalid = wire.$errors.keys().some(key => fields.some(field =>
                key === field || (field.endsWith('.*') && key.startsWith(field.slice(0, -1)))));
            state.requestRejected = !merged || invalid;
            state.transportFailed = !merged;
        } catch (failure) {
            if (state.sequence !== token) return;
            state.requestRejected = true;
            state.transportFailed = failure?.status !== 422;
        } finally {
            removeObserver();
            if (state.sequence === token) {
                state.showPending = false;
                state.longPending = false;
                state.retainSettledShape = false;
                state.checking = false;
                this.clearTimers();
            }
        }
    },
    destroy() { this.clearTimers() },
}" x-bind:data-admin-query-long="checking && longPending ? 'true' : null">
    <p
        role="status"
        x-text="checking ? (longPending ? 'Yêu cầu vẫn đang chờ phản hồi; chưa có kết quả mới.' : @js($announcement)) : ''"
        style="position:absolute;inline-size:1px;block-size:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap"
    ></p>
    {{ $slot }}
</div>
