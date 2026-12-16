<dialog id="{{ $id }}" class="admin-security-dialog" aria-labelledby="{{ $id }}-title"
    @isset($description) aria-describedby="{{ $id }}-description" @endisset>
    <div class="admin-security-dialog-header">
        <h2 id="{{ $id }}-title">{{ $title }}</h2>
        @isset($description)
            <p class="admin-security-muted" id="{{ $id }}-description">{{ $description }}</p>
        @endisset
    </div>
    <form data-admin-passkey="{{ $mode }}" @isset($optionsUrl) data-options-url="{{ $optionsUrl }}" @endisset
        @if ($hardRedirect ?? false) data-passkey-hard-redirect="true" @endif
        action="{{ $action }}" method="post" class="admin-security-form">
        @csrf
        @isset($enabled)
            <input type="hidden" name="enabled" value="{{ $enabled ? '1' : '0' }}">
        @endisset
        <fieldset class="admin-security-form">
            @isset($name)
                <label class="admin-security-field">
                    <span>Tên passkey</span>
                    <x-filament::input.wrapper>
                        <x-filament::input name="name" :value="$name" maxlength="80"
                            placeholder="Ví dụ Windows Hello trên laptop" required autofocus />
                    </x-filament::input.wrapper>
                </label>
            @endisset
            <label class="admin-security-field">
                <span>Mật khẩu quản trị hiện tại</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="password" name="confirmation_password" autocomplete="current-password"
                        maxlength="4096" required :autofocus="! isset($name) && ! ($danger ?? false)" />
                </x-filament::input.wrapper>
            </label>
        </fieldset>
        <p role="status" aria-live="polite" data-passkey-status class="admin-security-status"></p>
        <div class="admin-security-dialog-actions">
            <x-filament::button type="button" color="gray" outlined data-passkey-close :autofocus="$danger ?? false">Hủy</x-filament::button>
            <x-filament::button type="submit" :color="($danger ?? false) ? 'danger' : 'primary'" class="admin-btn-inline">
                <span class="admin-btn-inline__label">{{ $submitLabel }}</span>
                <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
            </x-filament::button>
        </div>
    </form>
</dialog>
