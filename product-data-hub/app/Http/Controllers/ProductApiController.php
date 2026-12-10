<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\CsvProductImport;
use App\Services\ProductStore;
use App\Services\ShopeeLink;
use App\Services\SyncLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductApiController extends Controller
{
    public function show(Request $request, ShopeeLink $links, ProductStore $store): JsonResponse
    {
        $parameters = Validator::make($request->query(), [
            'item_id' => 'required_without:url|prohibits:url|'.Product::ID_RULE,
            'shop_id' => 'nullable|missing_with:url|'.Product::ID_RULE,
            'country' => 'nullable|missing_with:url|alpha:ascii|lowercase|size:2',
            'url' => 'required_without:item_id|string|max:4096',
        ])->validate();

        if (isset($parameters['url'])) {
            $parameters = $links->resolve($parameters['url']);
        }

        $request->attributes->set('hub_lookup', true);
        try {
            $product = $store->lookup(
                $parameters['country'] ?? 'vn',
                (int) $parameters['item_id'],
                isset($parameters['shop_id']) ? (int) $parameters['shop_id'] : null,
                $parameters['name'] ?? null,
            );
        } catch (LockTimeoutException) {
            return response()->json(['status' => 'error', 'message' => 'Sản phẩm đang được đồng bộ.'], 503)
                ->header('Retry-After', '1');
        }

        if ($product === null) {
            return response()->json(['status' => 'error', 'message' => 'Không tìm thấy sản phẩm.'], 404);
        }

        $request->attributes->set('hub_cache_hit', $product['dataSource'] === 'cache');

        return response()->json(['status' => 'success', 'productInfo' => $product]);
    }

    public function ingest(Request $request, ProductStore $store): JsonResponse
    {
        $started = hrtime(true);
        $updated = 0;

        try {
            $input = $request->all();
            $batch = array_is_list($input) ? $input : ($input['products'] ?? [$input]);
            $rules = [
                'products' => 'required|array|list|max:200',
                'products.*' => 'required|array',
                'products.*.item_id' => 'required|'.Product::ID_RULE,
                'products.*.country' => 'nullable|alpha:ascii|lowercase|size:2',
            ];

            $fieldRules = Product::fieldRules();
            foreach ($fieldRules as $field => $rule) {
                $rules['products.*.'.$field] = $rule;
            }

            $products = Validator::make(['products' => $batch], $rules)->validate()['products'];
            foreach ($products as $position => $fields) {
                $updates = array_filter(array_intersect_key($fields, $fieldRules), fn ($value) => $value !== null && $value !== '');
                if ($updates === []) {
                    throw ValidationException::withMessages(["products.{$position}" => 'Cần ít nhất một trường có giá trị để đồng bộ.']);
                }

                if (isset($fields['shop_id'], $fields['product_name'])) {
                    continue;
                }

                if (! Product::where(['country' => $fields['country'] ?? 'vn', 'item_id' => $fields['item_id']])->exists()) {
                    throw ValidationException::withMessages(["products.{$position}" => 'Sản phẩm mới cần shop_id và product_name.']);
                }
            }

            foreach ($products as $fields) {
                $country = $fields['country'] ?? 'vn';
                $item = (int) $fields['item_id'];
                unset($fields['country'], $fields['item_id']);
                $store->write($country, $item, $fields, 'extension_sync');
                $updated++;
            }
        } catch (ValidationException $error) {
            SyncLog::record('extension_sync', $started, 'failed', $updated, 'Dữ liệu ingest không hợp lệ.');

            throw $error;
        } catch (Throwable $error) {
            SyncLog::record('extension_sync', $started, 'failed', $updated, 'Không hoàn tất lưu dữ liệu ingest.');

            throw $error;
        }

        SyncLog::record('extension_sync', $started, 'success', $updated);

        return response()->json(['status' => 'success', 'updated' => $updated]);
    }

    public function import(Request $request, CsvProductImport $import): JsonResponse
    {
        return response()->json(['status' => 'success', ...$import->import($request->only(['file', 'country']))]);
    }
}
