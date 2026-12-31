<?php

namespace App\Filament\Auth;

use App\Filament\Pages\AdminPasskeys;
use App\Http\Middleware\AdminSessionSecurity;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class AdminLogin extends Login
{
    /**
     * @var array<string, string>
     */
    protected array $extraBodyAttributes = [
        'class' => 'admin-auth-page',
        'data-admin-auth' => 'login',
    ];

    #[Locked]
    public string $stage = 'identifier';

    #[Locked]
    public string $selectedEmail = '';

    #[Locked]
    public bool $passkeyUnavailable = false;

    #[Unexposed]
    public function mount(): void
    {
        session()->forget(['admin.passkey_account', 'admin.passkey_login_expires', 'passkey.verification_options']);
        parent::mount();
    }

    #[Unexposed]
    public function getTitle(): string
    {
        return __('filament-panels::auth/pages/login.title', [], 'vi');
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getHeading();
        }

        return __('filament-panels::auth/pages/login.heading', [], 'vi');
    }

    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()
            ->label('Email quản trị')
            ->autocomplete('username')
            ->maxLength(254)
            ->visible(fn (): bool => $this->stage === 'identifier')
            ->dehydratedWhenHidden();
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()
            ->label('Mật khẩu')
            ->visible(fn (): bool => $this->stage === 'password')
            ->autofocus(fn (): bool => $this->stage === 'password');
    }

    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->hidden()->dehydrated(false);
    }

    protected function getAuthenticateFormAction(): Action
    {
        return parent::getAuthenticateFormAction()
            ->label(fn (): string => $this->stage === 'identifier' ? 'Tiếp tục' : 'Đăng nhập');
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages(['data.password' => 'Email hoặc mật khẩu chưa đúng.']);
    }

    #[Unexposed]
    public function getFormContentComponent(): Component
    {
        return parent::getFormContentComponent()
            ->visible(fn (): bool => $this->stage !== 'passkey' && blank($this->userUndertakingMultiFactorAuthentication));
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.auth.passkey-login')->viewData(fn (): array => [
                'stage' => $this->stage,
                'selectedEmail' => $this->selectedEmail,
                'passkeyUnavailable' => $this->passkeyUnavailable,
                'challenging' => filled($this->userUndertakingMultiFactorAuthentication),
            ]),
            $this->getFormContentComponent(),
            $this->getMultiFactorChallengeFormContentComponent(),
        ]);
    }

    #[Exposed]
    public function usePassword(bool $passkeyUnavailable = false): void
    {
        if ($this->stage !== 'passkey') {
            return;
        }

        session()->forget(['admin.passkey_account', 'passkey.verification_options']);
        $this->stage = 'password';
        $this->passkeyUnavailable = $passkeyUnavailable;
    }

    #[Exposed]
    public function usePasskeyLogin(): void
    {
        if ($this->stage !== 'password') {
            return;
        }

        $expires = session('admin.passkey_login_expires');
        if (! is_int($expires) || $expires <= now()->timestamp) {
            $this->stage = 'identifier';
            $this->addError('data.email', 'Phiên đăng nhập đã hết hạn. Vui lòng nhập lại email quản trị.');

            return;
        }

        $this->passkeyUnavailable = false;
        $this->stage = 'passkey';
    }

    #[Exposed]
    public function startOver(): void
    {
        session()->forget(['admin.passkey_account', 'admin.passkey_login_expires', 'passkey.verification_options']);
        $this->stage = 'identifier';
        $this->selectedEmail = '';
        $this->passkeyUnavailable = false;
        $this->userUndertakingMultiFactorAuthentication = null;
        $this->resetValidation();
        $this->form->fill();
    }

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        if ($this->stage === 'identifier') {
            $this->validate(['data.email' => ['required', 'email', 'max:254']]);

            $this->selectedEmail = trim((string) $this->data['email']);
            $ip = (string) request()->ip();
            $emailKey = 'admin-login-identifier-email:'.hash('sha256', strtolower($this->selectedEmail).'|'.$ip);

            if (! RateLimiter::attempt('admin-login-identifier:'.$ip, 10, fn (): bool => true, 60)
                || ! RateLimiter::attempt($emailKey, 5, fn (): bool => true, 60)) {
                throw ValidationException::withMessages(['data.email' => 'Bạn đã thử quá nhiều lần. Vui lòng thử lại sau.']);
            }

            $this->data = ['email' => $this->selectedEmail, 'password' => ''];
            session()->forget(['admin.passkey_account', 'admin.passkey_login_expires', 'passkey.verification_options']);
            // Neutral continuation: every identifier reaches the same password/passkey screen.
            session()->put('admin.passkey_login_expires', now()->addMinutes(5)->timestamp);
            $this->stage = 'password';

            return null;
        }

        if ($this->stage !== 'password') {
            return null;
        }

        $this->data['email'] = $this->selectedEmail;
        $response = parent::authenticate();

        if ($response !== null) {
            $user = Filament::auth()->user();
            AdminSessionSecurity::record(session()->driver(), $user);
            AdminStepUp::recordProof($user);
            session()->put('admin.login_entry', true);

            if (! $user->passkeys()->exists() && $user->admin_passkey_disabled_at === null) {
                Notification::make()
                    ->title('Đăng nhập an toàn hơn với passkey')
                    ->body('Dùng vân tay, Face ID hoặc Windows Hello thay cho mật khẩu. Bạn có thể thiết lập bất cứ lúc nào.')
                    ->actions([Action::make('setup')->label('Thiết lập passkey')->url(AdminPasskeys::getUrl())])
                    ->persistent()
                    ->send();
            }
        }

        return $response;
    }
}
