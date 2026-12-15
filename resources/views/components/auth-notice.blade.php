@if(session('success'))<p class="auth-notice" data-tone="success" role="status">{{ session('success') }}</p>@endif
@if(session('warning') || session('error'))<p class="auth-notice" data-tone="error" role="alert">{{ session('warning') ?? session('error') }}</p>@endif
