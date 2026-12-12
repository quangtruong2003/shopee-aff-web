<?php

namespace App\Http\Controllers;

use App\Filament\Pages\AdminPasskeys;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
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
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\Exception\WebauthnException;

class AdminPasskeyController extends Controller
{
    public function loginOptions(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        $options = $generate();
        $request->session()->put([
            'passkey.verification_options' => WebAuthn::toJson($options),
            'admin.passkey_login_expires' => now()->addMinute()->timestamp,
        ]);

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function login(PasskeyVerificationRequest $request, VerifyPasskey $verify): JsonResponse
    {
        $this->requireChallenge($request->session()->pull('admin.passkey_login_expires'));
        $passkey = $verify($request->credential(), $request->verificationOptions());
        $user = $passkey->user;
        if (! $user instanceof User || ! $user->canAccessPanel(Filament::getCurrentPanel()) || blank($user->getAppAuthenticationSecret())) {
            throw ValidationException::withMessages(['credential' => 'Không thể đăng nhập bằng passkey này.']);
        }

        Filament::auth()->login($user, false);
        $request->session()->regenerate(true);
        $request->session()->forget(['admin.passkey_registration', 'passkey.registration_options']);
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
            $passkey = $store($user, $request->string('name')->toString(), $request->credential(), $request->registrationOptions());
        } catch (WebauthnException|UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['credential' => 'Không thể đăng ký passkey. Vui lòng thử lại.']);
        }

        Log::notice('Admin passkey registered.', ['admin_id' => $user->id, 'passkey_id' => $passkey->id]);

        return response()->json(['redirect' => AdminPasskeys::getUrl()], 201);
    }

    public function rename(Request $request, int $key): JsonResponse
    {
        $user = $this->managementUser();
        $this->confirmPassword($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $user->passkeys()->findOrFail($key)->update(['name' => $data['name']]);

        return response()->json(['redirect' => AdminPasskeys::getUrl()]);
    }

    public function revoke(Request $request, int $key, DeletePasskey $delete): JsonResponse
    {
        $user = $this->managementUser();
        $this->confirmPassword($request);

        DB::transaction(function () use ($user, $key, $delete): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $passkey = $locked->passkeys()->findOrFail($key);
            if ($locked->passkeys()->count() <= 1) {
                throw ValidationException::withMessages(['credential' => 'Hãy thêm passkey dự phòng trước khi thu hồi khóa cuối cùng.']);
            }
            $delete($locked, $passkey);
        });
        Log::notice('Admin passkey revoked.', ['admin_id' => $user->id, 'passkey_id' => $key]);

        return response()->json(['redirect' => AdminPasskeys::getUrl()]);
    }

    private function managementUser(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User && filled($user->getAppAuthenticationSecret()), 403);

        return $user;
    }

    private function confirmPassword(Request $request): void
    {
        $request->validate(['confirmation_password' => ['required', 'string', 'max:4096', 'current_password:admin']]);
    }

    private function requireChallenge(mixed $expires): void
    {
        if (! is_int($expires) || $expires <= now()->timestamp) {
            throw ValidationException::withMessages(['credential' => 'Yêu cầu passkey đã hết hạn. Vui lòng thử lại.']);
        }
    }
}
