<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudflareAdminAccess
{
    private const BYPASS_NAME = 'Shopee Cashback - temporary admin Access bypass';

    public function canManage(User $user): bool
    {
        $credentials = $this->credentials();

        return $user->is_admin && $credentials !== null
            && strcasecmp($user->email, $credentials['owner_email']) === 0;
    }

    public function enabled(User $user): ?bool
    {
        if (! $this->canManage($user)) {
            return null;
        }

        try {
            return $this->state()['bypass'] === null;
        } catch (RuntimeException|ConnectionException) {
            return null;
        }
    }

    public function setEnabled(User $user, bool $enabled): void
    {
        if (! $this->canManage($user)) {
            throw new RuntimeException('Cloudflare Access management is not configured for this account.');
        }

        Cache::lock('admin-cloudflare-access-policy', 30)->block(5, function () use ($enabled): void {
            $state = $this->state();
            if ($enabled === ($state['bypass'] === null)) {
                return;
            }

            $client = $this->client();
            $path = $this->path().'/policies';
            if ($enabled) {
                $response = $client->delete($path.'/'.$state['bypass']['id']);
            } else {
                $response = $client->post($path, [
                    'name' => self::BYPASS_NAME,
                    'decision' => 'bypass',
                    'include' => [['everyone' => (object) []]],
                    'exclude' => [],
                    'require' => [],
                    'precedence' => $state['precedence'] + 1,
                ]);
            }

            if (! $response->successful() || $response->json('success') !== true
                || $enabled !== ($this->state()['bypass'] === null)) {
                throw new RuntimeException('Cloudflare did not confirm the requested policy state.');
            }
        });
    }

    /**
     * @return array{bypass: array{id: string}|null, precedence: int}
     */
    private function state(): array
    {
        $client = $this->client();
        $path = $this->path();
        $app = $client->get($path);
        $domain = parse_url(config('app.url'), PHP_URL_HOST).'/admin';

        if (! $app->successful() || $app->json('success') !== true
            || $app->json('result.type') !== 'self_hosted'
            || $app->json('result.domain') !== $domain) {
            throw new RuntimeException('Cloudflare application does not match the admin panel.');
        }

        $response = $client->get($path.'/policies', ['per_page' => 100]);
        $policies = $response->json('result');
        if (! $response->successful() || $response->json('success') !== true || ! is_array($policies)
            || (int) $response->json('result_info.total_pages', 1) > 1) {
            throw new RuntimeException('Unable to verify Cloudflare application policies.');
        }

        $bypass = null;
        $precedence = 0;
        $hasAllow = false;

        foreach ($policies as $policy) {
            $precedence = max($precedence, (int) ($policy['precedence'] ?? 0));
            $hasAllow = $hasAllow || ($policy['decision'] ?? null) === 'allow';

            if (($policy['decision'] ?? null) !== 'bypass') {
                continue;
            }

            if ($bypass !== null || ($policy['name'] ?? null) !== self::BYPASS_NAME
                || ! preg_match('/^[0-9a-f-]{36}$/i', (string) ($policy['id'] ?? ''))
                || count($policy['include'] ?? []) !== 1
                || ! array_key_exists('everyone', $policy['include'][0] ?? [])
                || ! empty($policy['exclude']) || ! empty($policy['require'])) {
                throw new RuntimeException('Unmanaged Cloudflare bypass policy detected.');
            }

            $bypass = ['id' => $policy['id']];
        }

        if (! $hasAllow) {
            throw new RuntimeException('No existing allow policy to restore.');
        }

        return ['bypass' => $bypass, 'precedence' => $precedence];
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://api.cloudflare.com/client/v4')
            ->acceptJson()
            ->withToken($this->credentials()['token'] ?? '')
            ->connectTimeout(3)
            ->timeout(5);
    }

    private function path(): string
    {
        $credentials = $this->credentials();
        if ($credentials === null) {
            throw new RuntimeException('Cloudflare Access credentials are unavailable.');
        }

        return '/accounts/'.$credentials['account_id'].'/access/apps/'.$credentials['app_id'];
    }

    /**
     * @return array{account_id: string, app_id: string, owner_email: string, token: string}|null
     */
    private function credentials(): ?array
    {
        $file = config('services.cloudflare_admin_access.credentials_file');
        if (! is_string($file) || ! is_readable($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data)
            || ! is_string($data['account_id'] ?? null) || ! preg_match('/^[a-f0-9]{32}$/i', $data['account_id'])
            || ! is_string($data['app_id'] ?? null) || ! preg_match('/^[0-9a-f-]{36}$/i', $data['app_id'])
            || ! is_string($data['owner_email'] ?? null) || ! filter_var($data['owner_email'], FILTER_VALIDATE_EMAIL)
            || ! is_string($data['token'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{20,200}$/', $data['token'])) {
            return null;
        }

        return $data;
    }
}
