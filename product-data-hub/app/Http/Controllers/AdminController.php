<?php

namespace App\Http\Controllers;

use App\Models\ApiKey;
use App\Models\HubSetting;
use App\Models\Product;
use App\Services\CsvProductImport;
use App\Services\ProductStore;
use App\Services\ShopeeOpenApi;
use App\Services\SyncLog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:72']);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => 'Email hoặc mật khẩu không đúng.']);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login');
    }

    public function dashboard(): View
    {
        $today = now()->toDateString();
        $usage = DB::table('hub_usage_daily')->whereBetween('day', [now()->subDays(6)->toDateString(), $today])
            ->selectRaw('SUM(CASE WHEN day = ? THEN requests ELSE 0 END) AS today, SUM(requests) AS week, SUM(lookups) AS lookups, SUM(cache_hits) AS hits', [$today])
            ->first();

        return view('admin.dashboard', [
            'productCount' => Product::count(),
            'today' => (int) $usage->today,
            'week' => (int) $usage->week,
            'hitRate' => $usage->lookups ? number_format(100 * $usage->hits / $usage->lookups, 1, ',', '.').'%' : '—',
            'logs' => DB::table('sync_logs')->latest('id')->paginate(20),
        ]);
    }

    public function products(Request $request): View
    {
        $query = $request->validate(['q' => 'nullable|string|max:200'])['q'] ?? '';
        $products = Product::query()->when($query !== '', function ($builder) use ($query): void {
            if (filter_var($query, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $builder->where('item_id', $query);
            } else {
                $builder->whereLike('product_name', '%'.$query.'%');
            }
        })->latest('id')->paginate(25)->withQueryString();

        return view('admin.products', ['products' => $products, 'query' => $query]);
    }

    public function editProduct(Product $product): View
    {
        return view('admin.product', ['product' => $product]);
    }

    public function updateProduct(Request $request, Product $product, ProductStore $store): RedirectResponse
    {
        $fields = $request->validate(['product_name' => 'required|string|max:500'] + Product::fieldRules());
        $store->write($product->country, $product->item_id, $fields, 'manual', allowClearing: true);

        return to_route('admin.products.edit', $product)->with('status', 'Đã lưu sản phẩm.');
    }

    public function import(Request $request, CsvProductImport $import): RedirectResponse
    {
        $result = $import->import($request->only(['file', 'country']));

        return to_route('admin.products')->with('status', "Đã lưu {$result['updated']} sản phẩm. Bỏ qua {$result['skipped']} dòng.");
    }

    public function keys(): View
    {
        return view('admin.keys', ['keys' => ApiKey::latest('id')->paginate(25)]);
    }

    public function createKey(Request $request): Response
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'scopes' => 'required|array|list|min:1|max:3',
            'scopes.*' => ['required', 'distinct', Rule::in(ApiKey::SCOPES)],
            'rate_limit_per_minute' => 'required|integer|between:1,100000',
        ]);

        return response()->view('admin.key-created', ['plainKey' => ApiKey::issue($data)])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function updateKey(Request $request, ApiKey $key): RedirectResponse
    {
        $key->update($request->validate([
            'is_active' => 'required|boolean',
            'rate_limit_per_minute' => 'required|integer|between:1,100000',
        ]));

        return to_route('admin.keys')->with('status', 'Đã cập nhật API Key.');
    }

    public function settings(): View
    {
        return view('admin.settings', ['settings' => HubSetting::current()]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'open_api_app_id' => 'nullable|string|max:100|regex:/\A[a-zA-Z0-9_-]+\z/',
            'open_api_secret' => 'nullable|string|max:500',
            'clear_credentials' => 'sometimes|accepted',
            'cache_ttl_hours' => 'required|integer|between:1,720',
        ]);
        $settings = HubSetting::current();
        $appId = $data['open_api_app_id'] ?? null;
        $secret = $data['open_api_secret'] ?? null;
        $changes = ['cache_ttl_hours' => $data['cache_ttl_hours']];

        if ($request->boolean('clear_credentials')) {
            $changes += ['open_api_app_id' => null, 'open_api_secret' => null];
        } elseif ($appId !== null || $secret !== null) {
            if ($appId === null || ($secret === null && ($appId !== $settings->open_api_app_id || ! $settings->open_api_secret))) {
                throw ValidationException::withMessages(['open_api_secret' => 'Nhập App ID và Secret khi thiết lập hoặc đổi App ID.']);
            }

            $changes += ['open_api_app_id' => $appId];
            if ($secret !== null) {
                $changes += ['open_api_secret' => $secret];
            }
        }

        $settings->update($changes);
        Cache::forget('hub:ttl-hours');

        return to_route('admin.settings')->with('status', 'Đã lưu cấu hình.');
    }

    public function testConnection(Request $request, ShopeeOpenApi $openApi): RedirectResponse
    {
        $data = $request->validate(['item_id' => 'required|'.Product::ID_RULE]);
        $started = hrtime(true);
        $result = $openApi->fetch((int) $data['item_id'], null, HubSetting::current());
        $connected = in_array($result['status'], ['success', 'not_found'], true);
        SyncLog::record('open_api', $started, $result['status'], error: $connected ? null : $result['message']);

        return to_route('admin.settings')->with($connected ? 'status' : 'failure', $result['message']);
    }
}
