@php
    $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<div
    id="admin-livewire-error-toast"
    class="admin-livewire-error-toast"
    role="alert"
    aria-live="assertive"
    aria-atomic="true"
    hidden
>
    <div class="admin-livewire-error-toast__body">
        <strong class="admin-livewire-error-toast__title" data-admin-error-title></strong>
        <p class="admin-livewire-error-toast__message" data-admin-error-message></p>
    </div>
    <div class="admin-livewire-error-toast__actions">
        <button
            type="button"
            class="admin-livewire-error-toast__retry"
            data-admin-error-retry
        >
            Thử lại
        </button>
        <button
            type="button"
            class="admin-livewire-error-toast__close"
            data-admin-error-close
            aria-label="Đóng thông báo lỗi"
        >
            <svg width="18" height="18" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                <path d="M5 5l10 10M15 5L5 15" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
            </svg>
        </button>
    </div>
</div>
<script data-navigate-once @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    (() => {
        if (window.__adminLivewireErrorHandlerBound) {
            return;
        }
        window.__adminLivewireErrorHandlerBound = true;

        let retryMode = 'navigate';

        const getToast = () => document.getElementById('admin-livewire-error-toast');

        const clearStuckBusyState = () => {
            document.querySelectorAll('.fi-panel-admin [aria-busy="true"]').forEach((element) => {
                element.removeAttribute('aria-busy');
            });
            document.querySelectorAll('.fi-panel-admin .fi-ta-content-loading').forEach((element) => {
                element.classList.remove('fi-ta-content-loading');
            });
        };

        const isNotificationsComponentRequest = (request) => {
            try {
                const payload = request?.payload;
                if (!payload || !Array.isArray(payload.components) || payload.components.length !== 1) {
                    return false;
                }

                return payload.components.every((component) => {
                    const snapshot = typeof component.snapshot === 'string'
                        ? JSON.parse(component.snapshot)
                        : component.snapshot;

                    if (snapshot?.data?.isFilamentNotificationsComponent) {
                        return true;
                    }

                    const name = String(snapshot?.memo?.name ?? '');
                    const isNotificationName = name === 'database-notifications'
                        || name.endsWith('.database-notifications')
                        || name === 'notifications'
                        || name.endsWith('.notifications');

                    if (!isNotificationName) {
                        return false;
                    }

                    const calls = Array.isArray(component.calls) ? component.calls : [];

                    return calls.length === 0
                        || calls.every((call) => call?.method === '$refresh' || call?.method === 'refresh');
                });
            } catch {
                return false;
            }
        };

        const hideToast = () => {
            const toast = getToast();
            if (!toast) {
                return;
            }

            toast.classList.remove('is-visible');
            toast.hidden = true;
        };

        const showToast = ({ title, message, mode = 'navigate' }) => {
            clearStuckBusyState();

            const toast = getToast();
            if (!toast) {
                return;
            }

            retryMode = mode;

            const titleEl = toast.querySelector('[data-admin-error-title]');
            const messageEl = toast.querySelector('[data-admin-error-message]');
            if (titleEl) {
                titleEl.textContent = title;
            }
            if (messageEl) {
                messageEl.textContent = message;
            }

            toast.hidden = false;
            requestAnimationFrame(() => {
                toast.classList.add('is-visible');
            });
        };

        const describeHttpError = (status) => {
            if (status === 419) {
                return {
                    title: 'Phiên làm việc đã hết hạn',
                    message: 'Vui lòng tải lại trang để tiếp tục thao tác an toàn.',
                    mode: 'reload',
                };
            }

            if (status === 401) {
                return {
                    title: 'Phiên đăng nhập quản trị đã hết hạn',
                    message: 'Vui lòng tải lại để đăng nhập lại vào trang quản trị.',
                    mode: 'reload',
                };
            }

            if (status === 403) {
                return {
                    title: 'Không đủ quyền thực hiện thao tác',
                    message: 'Vui lòng kiểm tra phiên quản trị hoặc tải lại trang.',
                    mode: 'reload',
                };
            }

            if (status === 429) {
                return {
                    title: 'Bạn thao tác quá nhanh',
                    message: 'Vui lòng chờ vài giây rồi bấm Thử lại.',
                    mode: 'navigate',
                };
            }

            if (navigator.onLine === false) {
                return {
                    title: 'Mất kết nối mạng',
                    message: 'Kiểm tra kết nối Internet rồi bấm Thử lại.',
                    mode: 'navigate',
                };
            }

            return {
                title: 'Không thể kết nối máy chủ',
                message: 'Hệ thống gặp sự cố tạm thời. Dữ liệu của bạn chưa bị mất, hãy bấm Thử lại.',
                mode: 'navigate',
            };
        };

        const handleStatusFailure = (status, preventDefault) => {
            if (status === 422 || (status >= 200 && status < 400)) {
                return;
            }

            if (typeof preventDefault === 'function') {
                preventDefault();
            }

            showToast(describeHttpError(status));
        };

        const registerLivewireInterceptors = () => {
            if (window.__adminLivewireErrorHookRegistered || !window.Livewire) {
                return;
            }

            if (typeof window.Livewire.interceptRequest === 'function') {
                window.__adminLivewireErrorHookRegistered = true;
                window.Livewire.interceptRequest(({ request, onError, onFailure }) => {
                    onError(({ response, preventDefault }) => {
                        if (isNotificationsComponentRequest(request)) {
                            if (typeof preventDefault === 'function') {
                                preventDefault();
                            }

                            return;
                        }

                        const status = Number(response?.status ?? 0);
                        handleStatusFailure(status, preventDefault);
                    });

                    onFailure(() => {
                        if (isNotificationsComponentRequest(request)) {
                            return;
                        }

                        showToast(describeHttpError(0));
                    });
                });

                return;
            }

            if (typeof window.Livewire.hook === 'function') {
                window.__adminLivewireErrorHookRegistered = true;
                window.Livewire.hook('request', ({ fail }) => {
                    fail(({ status, preventDefault }) => {
                        handleStatusFailure(Number(status ?? 0), preventDefault);
                    });
                });
            }
        };

        document.addEventListener('click', (event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }

            if (target.closest('[data-admin-error-close]')) {
                hideToast();
                return;
            }

            if (target.closest('[data-admin-error-retry]')) {
                hideToast();

                if (retryMode === 'reload') {
                    window.location.reload();
                    return;
                }

                if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                    window.Livewire.navigate(window.location.href);
                    return;
                }

                window.location.reload();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') {
                return;
            }

            const toast = getToast();
            if (toast && !toast.hidden) {
                hideToast();
            }
        });

        document.addEventListener('livewire:init', registerLivewireInterceptors);
        document.addEventListener('livewire:navigated', () => {
            hideToast();
            registerLivewireInterceptors();
        });

        registerLivewireInterceptors();
    })();
</script>
