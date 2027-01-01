@props([
    'target',
    'alternate' => null,
    'retainFailure' => false,
    'validationFields' => [],
    'alternateValidationFields' => null,
    'announcement' => 'Đang tra cứu dữ liệu.',
])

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
    async submitQuery(method = @js($target)) {
        const state = this.taskState;
        if (state.checking || typeof method !== 'string' || ! [@js($target), @js($alternate)].includes(method)) return;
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
            await wire[method]();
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
