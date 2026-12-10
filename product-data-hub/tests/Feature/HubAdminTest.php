<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\HubSetting;
use App\Models\Product;
use App\Models\User;
use App\Services\ShopeeOpenApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HubAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_guards_the_admin_and_administrator_can_log_out(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $user = User::factory()->create();
        $this->post('/admin/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('Lịch sử đồng bộ');
        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->get('/admin/settings')->assertRedirect('/admin/login');
    }

    public function test_admin_issues_key_once_and_can_disable_or_change_its_limit(): void
    {
        $this->actingAs(User::factory()->create());
        $response = $this->post('/admin/keys', ['name' => 'Extension', 'scopes' => ['ingest'], 'rate_limit_per_minute' => 60]);
        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(1, preg_match('/shub_[a-f0-9]{64}/', $response->getContent(), $matches));
        $plain = $matches[0];
        $key = ApiKey::firstOrFail();
        $this->assertSame(hash('sha256', $plain), $key->key_hash);
        $this->assertSame(substr($plain, 0, 15), $key->key_prefix);
        $this->get('/admin/keys')->assertOk()->assertSee('Extension')->assertDontSee($plain)->assertDontSee($key->key_hash);
        $this->patch('/admin/keys/'.$key->id, ['is_active' => '0', 'rate_limit_per_minute' => '5'])->assertRedirect('/admin/keys');
        $this->assertDatabaseHas('api_keys', ['id' => $key->id, 'is_active' => false, 'rate_limit_per_minute' => 5]);
    }

    public function test_settings_keep_secret_encrypted_and_probe_saved_credentials(): void
    {
        $this->actingAs(User::factory()->create());
        $secret = 'local-test-shopee-secret';
        $this->put('/admin/settings', ['open_api_app_id' => '1234', 'open_api_secret' => $secret, 'cache_ttl_hours' => 8])
            ->assertRedirect('/admin/settings');
        $this->assertNotSame($secret, DB::table('hub_settings')->value('open_api_secret'));
        $this->get('/admin/settings')->assertOk()->assertDontSee($secret);
        $this->put('/admin/settings', ['open_api_app_id' => '1234', 'open_api_secret' => '', 'cache_ttl_hours' => 4])
            ->assertRedirect('/admin/settings');
        $this->assertSame($secret, HubSetting::current()->open_api_secret);
        $this->assertSame(14400, HubSetting::ttlSeconds());

        Http::preventStrayRequests();
        Http::fake([ShopeeOpenApi::ENDPOINT => Http::response(['data' => ['productOfferV2' => ['nodes' => []]]])]);
        $this->post('/admin/settings/test', ['item_id' => '45364504028'])
            ->assertRedirect('/admin/settings')->assertSessionHas('status');
        Http::assertSentCount(1);
        $this->assertDatabaseHas('sync_logs', ['source' => 'open_api', 'status' => 'not_found', 'records_updated' => 0]);
    }

    public function test_admin_imports_searches_and_updates_products_for_the_api(): void
    {
        $this->actingAs(User::factory()->create());
        $file = UploadedFile::fake()->createWithContent('feed.csv', "Item ID,Item Name,Shop Name\n42,Phiên bản CSV,Shop\n");
        $this->post('/admin/products/import', ['file' => $file])->assertRedirect('/admin/products');
        $product = Product::firstOrFail();
        $this->get('/admin/products?q=42')->assertOk()->assertSee('Phiên bản CSV');
        $this->get('/admin/products?q=CSV')->assertOk()->assertSee('Phiên bản CSV');
        $this->get('/admin/products/'.$product->id.'/edit')->assertOk()->assertSee('Phiên bản CSV');
        $this->put('/admin/products/'.$product->id, ['product_name' => 'Bản sửa', 'price_vnd' => 133000])
            ->assertRedirect('/admin/products/'.$product->id.'/edit');
        $this->getJson('/api/v1/product?item_id=42', ['X-API-Key' => ApiKey::issue(['name' => 'Web', 'scopes' => ['read']])])
            ->assertOk()->assertJsonPath('productInfo.dataSource', 'cache')->assertJsonPath('productInfo.productName', 'Bản sửa');
    }
}
