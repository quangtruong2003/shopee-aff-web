<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SplTempFileObject;
use Throwable;

class CsvProductImport
{
    private const COLUMNS = [
        'item_id' => ['itemid', 'productid', 'masanpham', 'idsanpham', 'mamathang'],
        'product_name' => ['itemname', 'productname', 'tensanpham', 'tenmathang'],
        'shop_id' => ['shopid', 'sellerid', 'magianhang', 'idgianhang', 'mashop', 'idshop'],
        'shop_name' => ['shopname', 'sellername', 'tenshop', 'tencuahang', 'tengianhang'],
    ];

    private const FILE_RULE = 'required|file|max:5120|extensions:csv,tsv|mimetypes:text/plain,text/csv,text/tab-separated-values,application/csv,application/vnd.ms-excel';

    public function __construct(private ProductStore $store) {}

    public function import(array $input): array
    {
        $started = hrtime(true);
        $updated = 0;

        try {
            $data = Validator::make($input, [
                'file' => self::FILE_RULE,
                'country' => 'nullable|alpha:ascii|lowercase|size:2',
            ])->validate();
            $country = $data['country'] ?? 'vn';
            [$records, $skipped] = $this->parse($data['file']);
            foreach ($records as $fields) {
                $item = (int) $fields['item_id'];
                unset($fields['item_id']);
                $this->store->write($country, $item, $fields, 'csv_import');
                $updated++;
            }
        } catch (ValidationException $error) {
            SyncLog::record('csv_import', $started, 'failed', $updated, $error->validator->errors()->first());

            throw $error;
        } catch (Throwable $error) {
            SyncLog::record('csv_import', $started, 'failed', $updated, 'Không hoàn tất lưu dữ liệu CSV.');

            throw $error;
        }

        SyncLog::record('csv_import', $started, $skipped ? 'partial' : 'success', $updated, $skipped ? "{$skipped} dòng không hợp lệ." : null);

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    private function parse(UploadedFile $upload): array
    {
        $content = $upload->get();
        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            $content = mb_convert_encoding($content, 'UTF-8', 'UTF-16');
        }

        if (! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw ValidationException::withMessages(['file' => 'Hãy tải tệp CSV mã hóa UTF-8 hoặc UTF-16 có BOM.']);
        }

        $csv = new SplTempFileObject;
        $csv->fwrite(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content);

        $columns = $this->readHeader($csv);
        $skipped = 0;
        $records = [];
        $rules = array_intersect_key(Product::fieldRules(), $columns);
        $rules['item_id'] = 'required|'.Product::ID_RULE;
        $rules['product_name'] = 'required|string|max:500';

        for ($line = 1; ! $csv->eof(); $line++) {
            $row = $csv->fgetcsv();
            if ($row === false || $row === [null]) {
                continue;
            }
            if ($line > 10000) {
                throw ValidationException::withMessages(['file' => 'Tệp CSV vượt quá 10.000 dòng dữ liệu.']);
            }

            $fields = [];
            foreach ($columns as $field => $index) {
                $value = trim((string) ($row[$index] ?? ''));
                if ($value !== '') {
                    $fields[$field] = $value;
                }
            }

            $validation = Validator::make($fields, $rules);
            if ($validation->fails()) {
                $skipped++;

                continue;
            }

            $item = (int) $fields['item_id'];
            $records[$item] = array_replace($records[$item] ?? [], $fields);
        }

        if ($records === []) {
            throw ValidationException::withMessages(['file' => 'Tệp CSV không có sản phẩm hợp lệ.']);
        }

        return [$records, $skipped];
    }

    private function readHeader(SplTempFileObject $csv): array
    {
        foreach ([',', ';', "\t"] as $delimiter) {
            $csv->rewind();
            $csv->setCsvControl($delimiter, '"', '');
            $columns = [];
            foreach ($csv->fgetcsv() ?: [] as $index => $column) {
                $normalized = preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii((string) $column)));
                foreach (self::COLUMNS as $field => $aliases) {
                    if (in_array($normalized, $aliases, true)) {
                        $columns[$field] ??= $index;
                    }
                }
            }

            if (isset($columns['item_id'], $columns['product_name'])) {
                return $columns;
            }
        }

        throw ValidationException::withMessages(['file' => 'CSV cần có cột Item ID và Product Name hoặc tiêu đề tiếng Việt tương ứng.']);
    }
}
