<?php

namespace App\Http\Controllers;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\AdminPasskeys;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\User;
use App\Services\AdminNotificationService;
use App\Services\CloudflareAdminAccess;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use RuntimeException;
use Webauthn\Exception\WebauthnException;

class AdminPasskeyController extends Controller
{
    public function loginOptions(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        $user = $this->selectedLoginUser($request);

        $options = $generate($user);
        $request->session()->put([
            'passkey.verification_options' => WebAuthn::toJson($options),
            'admin.passkey_login_expires' => now()->addMinute()->timestamp,
        ]);

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function login(PasskeyVerificationRequest $request, VerifyPasskey $verify): JsonResponse
    {
        $this->requireChallenge($request->session()->pull('admin.passkey_login_expires'));
        $selected = $this->selectedLoginUser($request);
        $passkey = $verify($request->credential(), $request->verificationOptions(), $selected);
        $account = $request->session()->get('admin.passkey_account');
        $user = $selected->fresh();
        if (! $user instanceof User || ! $user->canAccessPanel(Filament::getCurrentPanel())
            || ! $user->adminPasskeysEnabled() || $user->id !== ($account['id'] ?? null)
            || (int) $user->admin_passkey_version !== ($account['version'] ?? null)) {
            throw ValidationException::withMessages(['credential' => 'Không thể đăng nhập bằng passkey này.']);
        }

        Filament::auth()->login($user, false);
        $request->session()->regenerate(true);
        $request->session()->forget(['admin.passkey_registration', 'passkey.registration_options', 'passkey.verification_options', 'admin.passkey_account']);
        AdminSessionSecurity::record($request->session(), $user, (int) $passkey->getKey());

        return response()->json(['redirect' => Filament::getUrl()]);
    }

    public function registrationOptions(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        $user = $this->managementUser();
        $this->confirmPassword($request);
        $options = $generate($user);
        $request->session()->put([
            'passkey.registration_options' => WebAuthn::toJson($options),
            'admin.passkey_registration' => ['user' => $user->id, 'expires' => now()->addMinute()->timestamp],
        ]);

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function register(PasskeyRegistrationRequest $request, StorePasskey $store): JsonResponse
    {
        $user = $this->managementUser();
        $registration = $request->session()->pull('admin.passkey_registration');
        $this->requireChallenge(($registration['user'] ?? null) === $user->id ? ($registration['expires'] ?? null) : null);
        $request->validate(['name' => ['required', 'string', 'max:80']]);

        try {
            $passkey = DB::transaction(function () use ($user, $request, $store): Passkey {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $firstPasskey = ! $locked->passkeys()->exists();
                $passkey = $store($locked, $request->string('name')->toString(), $request->credential(), $request->registrationOptions());

                if ($firstPasskey && $locked->admin_passkey_disabled_at !== null) {
                    $locked->forceFill([
                        'admin_passkey_disabled_at' => null,
                        'admin_passkey_version' => (int) $locked->admin_passkey_version + 1,
                    ])->save();
                }

                return $passkey;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['credential' => 'Passkey này đã được đăng ký. Hãy chọn thiết bị hoặc nơi lưu khác.']);
        } catch (WebauthnException) {
            throw ValidationException::withMessages(['credential' => 'Không thể đăng ký passkey. Vui lòng thử lại.']);
        }

        Log::notice('Admin passkey registered.', ['admin_id' => $user->id, 'passkey_id' => $passkey->id]);
        app(AdminNotificationService::class)->send('Đã thêm passkey quản trị', 'Tài khoản quản trị vừa đăng ký một passkey mới.', 'warning', AdminPasskeys::getUrl());
        Notification::make()->success()->title('Đã thêm passkey')->send();

        return response()->json(['redirect' => AdminPasskeys::getUrl()], 201);
    }

    public function rename(Request $request, int $key): JsonResponse
    {
        $user = $this->managementUser();
        $this->confirmPassword($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $user->passkeys()->findOrFail($key)->update(['name' => $data['name']]);
        Notification::make()->success()->title('Đã đổi tên passkey')->send();

        return response()->json(['redirect' => AdminPasskeys::getUrl()]);
    }

    public function revoke(Request $request, int $key, DeletePasskey $delete): JsonResponse
    {
        $user = $this->managementUser();
        $this->confirmPassword($request);

        DB::transaction(function () use ($user, $key, $delete): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $passkey = $locked->passkeys()->findOrFail($key);
            if ($locked->adminPasskeysEnabled() && $locked->passkeys()->count() <= 1) {
                throw ValidationException::withMessages(['credential' => 'Hãy thêm passkey dự phòng trước khi thu hồi khóa cuối cùng.']);
            }
            $delete($locked, $passkey);
        });
        Log::notice('Admin passkey revoked.', ['admin_id' => $user->id, 'passkey_id' => $key]);
        app(AdminNotificationService::class)->send('Đã thu hồi passkey quản trị', 'Một passkey quản trị đã bị thu hồi.', 'warning', AdminPasskeys::getUrl());
        Notification::make()->success()->title('Đã xóa passkey')->send();

        return response()->json(['redirect' => AdminPasskeys::getUrl()]);
    }

    public function updateStatus(Request $request): JsonResponse
    {
        $user = $this->managementUser();
        $this->confirmPassword($request);
        $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = $request->boolean('enabled');

        DB::transaction(function () use ($request, $user, $enabled): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($enabled && ! $locked->passkeys()->exists()) {
                throw ValidationException::withMessages(['enabled' => 'Hãy thêm ít nhất một passkey trước khi bật.']);
            }

            if (($locked->admin_passkey_disabled_at === null) === $enabled) {
                return;
            }

            // Recovery sessions cannot downgrade an active passkey requirement.
            if (! $enabled && $locked->adminPasskeysEnabled() && ! AdminSessionSecurity::hasRecentPasskey($request->session())) {
                throw ValidationException::withMessages(['enabled' => 'Đăng nhập lại bằng passkey trong vòng 5 phút trước khi tắt.']);
            }

            $locked->forceFill([
                'admin_passkey_disabled_at' => $enabled ? null : now(),
                'admin_passkey_version' => (int) $locked->admin_passkey_version + 1,
            ])->save();
        });

        Log::notice('Admin passkey policy changed.', ['admin_id' => $user->id, 'enabled' => $enabled]);
        app(AdminNotificationService::class)->send('Thay đổi chính sách passkey', $enabled ? 'Đã bật đăng nhập bằng passkey.' : 'Đã tắt đăng nhập bằng passkey.', 'warning', AdminPasskeys::getUrl());

        if (! $enabled && $request->session()->has('admin.authentication.passkey')) {
            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $request->session()->flash('passkeyDisabled', true);

            return response()->json(['redirect' => Filament::getLoginUrl()]);
        }

        Notification::make()->success()->title($enabled ? 'Đã bật đăng nhập bằng passkey' : 'Đã tắt đăng nhập bằng passkey')->send();

        return response()->json(['redirect' => AdminPasskeys::getUrl()]);
    }

    public function updateCloudflareAccess(Request $request, CloudflareAdminAccess $access): JsonResponse
    {
        $user = $this->managementUser();
        abort_unless($access->canManage($user), 403);
        $this->confirmPassword($request);
        $request->validate(['enabled' => ['required', 'boolean']]);
        if (! $user->adminPasskeysEnabled() || ! AdminSessionSecurity::hasRecentPasskey($request->session())) {
            throw ValidationException::withMessages(['enabled' => 'Đăng nhập lại bằng passkey trong vòng 5 phút để thay đổi Cloudflare Access.']);
        }

        $enabled = $request->boolean('enabled');
        try {
            $access->setEnabled($user, $enabled);
        } catch (RuntimeException|ConnectionException|LockTimeoutException) {
            throw ValidationException::withMessages(['enabled' => 'Không thể xác minh thay đổi Cloudflare Access. Kiểm tra trạng thái tại Cloudflare Zero Trust.']);
        }

        Log::notice('Admin Cloudflare Access policy changed.', ['admin_id' => $user->id, 'enabled' => $enabled]);
        app(AdminNotificationService::class)->send('Thay đổi Cloudflare Access', $enabled ? 'Đã bật Cloudflare Access.' : 'Đã tắt Cloudflare Access.', 'warning', AdminPasskeys::getUrl());
        Notification::make()->success()->title($enabled ? 'Đã bật Cloudflare Access' : 'Đã tắt Cloudflare Access')->send();

        return response()->json(['redirect' => AdminPasskeys::getUrl()]);
    }

    private function selectedLoginUser(Request $request): User
    {
        $account = $request->session()->get('admin.passkey_account');
        $this->requireChallenge($account['expires'] ?? null, 'Phiên đăng nhập đã hết hạn. Chọn Đổi tài khoản để nhập lại email.');
        $user = User::query()->whereKey($account['id'] ?? null)->where('is_admin', true)->first();
        if (! $user || ! $user->adminPasskeysEnabled()
            || (int) $user->admin_passkey_version !== ($account['version'] ?? null)) {
            throw ValidationException::withMessages(['credential' => 'Passkey của tài khoản đã thay đổi. Chọn Đổi tài khoản để nhập lại email.']);
        }

        return $user;
    }

    private function managementUser(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User && $user->is_admin, 403);

        return $user;
    }

    private function confirmPassword(Request $request): void
    {
        $user = $this->managementUser();
        $ip = (string) $request->ip();

        AdminStepUp::assertNotThrottled($user, $ip);

        try {
            $request->validate(
                ['confirmation_password' => ['required', 'string', 'max:4096', 'current_password:admin']],
                ['confirmation_password.current_password' => 'Mật khẩu quản trị không đúng. Vui lòng thử lại.'],
            );
        } catch (ValidationException $e) {
            // ponytail: counts every failed validation on this field (incl.
            // missing password), matching the Filament throttle rule which
            // only sees submitted passwords. Upgrade: split required/string
            // failures from current_password failures if spec tightens.
            AdminStepUp::recordFailure($user, $ip);

            throw $e;
        }

        // ponytail: no clearFailures() on success — window expires naturally
        // (spec: 5 fails/15min, no reset-on-success rule). Same decision as
        // Task 3 funnel; one line to add if product wants reset-on-success.
    }

    private function requireChallenge(mixed $expires, string $message = 'Yêu cầu passkey đã hết hạn. Vui lòng thử lại.'): void
    {
        if (! is_int($expires) || $expires <= now()->timestamp) {
            throw ValidationException::withMessages(['credential' => $message]);
        }
    }
}
