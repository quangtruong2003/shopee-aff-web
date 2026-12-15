<?php

namespace App\Http\Controllers;

use App\Models\LegalDocument;
use App\Models\MemberSupportRequest;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\CanonicalAccount;
use App\Services\MemberNotificationOutbox;
use App\Services\OrderHistoryService;
use App\Services\ProfileSecurity;
use App\Services\WalletHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MemberOperationsController extends Controller
{
    public function page(): Response
    {
        return response()->view('profile.member-operations')->withHeaders($this->headers());
    }

    public function inbox(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $rows = DB::table('member_notifications')->where('user_id', $user->id)->where('status', '!=', 'suppressed')->orderByDesc('id')
            ->simplePaginate(20, ['id', 'kind', 'body', 'read_at', 'created_at']);

        $items = $rows->getCollection()->map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'kind' => (string) $row->kind,
            'body' => (string) $row->body,
            'read_at' => $row->read_at !== null ? Carbon::parse((string) $row->read_at)->toIso8601String() : null,
            'created_at' => $row->created_at !== null ? Carbon::parse((string) $row->created_at)->toIso8601String() : null,
        ])->values();

        return $this->json(['items' => $items, 'has_more' => $rows->hasMorePages()]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        $query = DB::table('member_notifications')->where('user_id', $this->user($request)->id)->where('id', $id)->where('status', '!=', 'suppressed');
        abort_unless((clone $query)->exists(), 404);
        $query->whereNull('read_at')->update(['read_at' => now()]);

        return $this->json(['read' => true]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return $this->json(app(MemberNotificationOutbox::class)->preferences($this->user($request)));
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['orders' => ['required', 'boolean'], 'wallet' => ['required', 'boolean'], 'email_fallback' => ['required', 'boolean']]);
        DB::transaction(function () use ($user, $data): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($locked);
            abort_if($data['email_fallback'] && (! $locked->email || ! $locked->email_verified_at), 422, 'Cần xác minh email trước.');
            DB::table('member_notification_preferences')->updateOrInsert(['user_id' => $user->id], [...$data, 'updated_at' => now()]);
        });

        return $this->preferences($request);
    }

    public function support(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $rows = MemberSupportRequest::query()->where('user_id', $user->id)->latest('id')->simplePaginate(15);
        $items = $rows->getCollection()->map(fn (MemberSupportRequest $row): array => [
            'reference' => $row->reference, 'kind' => $row->kind, 'status' => $row->status,
            'label' => MemberSupportRequest::STATUSES[$row->status], 'details' => $row->details, 'reply' => $row->reply,
            'has_evidence' => (bool) $row->evidence_path,
            'created_at' => $row->created_at?->toIso8601String(),
            'updated_at' => $row->updated_at?->toIso8601String(),
        ])->values();

        return $this->json(['items' => $items, 'has_more' => $rows->hasMorePages()]);
    }

    public function submitSupport(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['missing_order', 'general'])],
            'order_code' => ['required_if:kind,missing_order', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,80}$/D'],
            'ordered_on' => ['required_if:kind,missing_order', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'product' => ['required_if:kind,missing_order', 'nullable', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=2560,max_height=2560'],
        ]);
        $path = null;
        if ($request->hasFile('evidence')) {
            $path = $this->storeSanitizedEvidence($request->file('evidence'));
        }
        unset($data['evidence']);
        try {
            $reference = DB::transaction(function () use ($user, $data, $path): string {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                CanonicalAccount::assertActive($locked);
                abort_unless(LegalDocument::hasAccepted($locked), 403);
                abort_if(MemberSupportRequest::query()->where('user_id', $locked->id)->where('status', '!=', 'resolved')->count() >= 5, 409, 'Bạn có 5 yêu cầu chưa hoàn tất.');
                if ($data['kind'] === 'missing_order') {
                    $duplicate = MemberSupportRequest::query()->where('user_id', $locked->id)->where('kind', 'missing_order')->where('status', '!=', 'resolved')->get()->contains(fn ($record) => strcasecmp($record->details['order_code'] ?? '', $data['order_code']) === 0);
                    abort_if($duplicate, 409, 'Đơn hàng đã có yêu cầu hỗ trợ.');
                }
                $ref = (string) Str::uuid();
                $row = new MemberSupportRequest;
                $row->forceFill(['reference' => $ref, 'user_id' => $locked->id, 'kind' => $data['kind'], 'status' => 'received', 'details' => $data, 'evidence_path' => $path])->save();

                return $ref;
            });
        } catch (Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return $this->json(['reference' => $reference, 'status' => 'received'], 201);
    }

    public function replySupport(Request $request, string $reference): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=2560,max_height=2560'],
        ]);

        $path = null;
        if ($request->hasFile('evidence')) {
            $path = $this->storeSanitizedEvidence($request->file('evidence'));
        }

        try {
            $updated = DB::transaction(function () use ($user, $reference, $data, $path): MemberSupportRequest {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                CanonicalAccount::assertActive($locked);
                abort_unless(LegalDocument::hasAccepted($locked), 403);

                $row = MemberSupportRequest::query()
                    ->where('reference', $reference)
                    ->where('user_id', $locked->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless($row->status === 'needs_info', 409, 'Yêu cầu hỗ trợ hiện không ở trạng thái cần bổ sung thông tin.');

                $details = is_array($row->details) ? $row->details : [];
                $followUps = is_array($details['followups'] ?? null) ? $details['followups'] : [];
                $followUps[] = [
                    'message' => trim((string) $data['message']),
                    'has_evidence' => $path !== null,
                    'created_at' => now()->toIso8601String(),
                ];
                $details['followups'] = $followUps;

                $previousEvidence = $row->evidence_path;
                $updates = [
                    'details' => $details,
                    'status' => 'reviewing',
                ];
                if ($path !== null) {
                    $updates['evidence_path'] = $path;
                }
                $row->forceFill($updates)->save();

                if ($path !== null && $previousEvidence !== null && $previousEvidence !== $path) {
                    DB::afterCommit(static function () use ($previousEvidence): void {
                        Storage::disk('local')->delete($previousEvidence);
                    });
                }

                return $row;
            });
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return $this->json([
            'reference' => $updated->reference,
            'status' => $updated->status,
            'label' => MemberSupportRequest::STATUSES[$updated->status],
            'has_evidence' => (bool) $updated->evidence_path,
        ]);
    }

    public function privacy(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $items = PrivacyRequest::query()->where('user_id', $user->id)->latest('id')->limit(20)
            ->get(['reference', 'kind', 'status', 'created_at'])
            ->map(static fn (PrivacyRequest $row): array => [
                'reference' => $row->reference,
                'kind' => $row->kind,
                'status' => $row->status,
                'created_at' => $row->created_at?->toIso8601String(),
            ])->values();

        return $this->json(['kinds' => PrivacyRequest::KINDS, 'items' => $items]);
    }

    public function submitPrivacy(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(PrivacyRequest::KINDS))], 'privacy_message' => ['required', 'string', 'max:3000']]);
        $record = PrivacyRequest::submit($this->user($request), $data['kind'], $data['privacy_message']);

        return $this->json(['reference' => $record->reference, 'status' => $record->status], 201);
    }

    public function exportPrivacy(Request $request, OrderHistoryService $csv, string $format): StreamedResponse
    {
        if (! $request->attributes->has('telegram_mini_user')) {
            app(ProfileSecurity::class)->require($request, 'privacy');
        }
        $user = $this->user($request)->fresh();
        abort_if($user === null || $user->merged_into_user_id !== null, 401, 'Phiên không còn hợp lệ.');

        $headers = $this->headers() + ['X-Content-Type-Options' => 'nosniff'];
        $ledgerOwners = CanonicalAccount::ledgerOwners($user);
        $datasets = [
            'orders' => ['query' => $user->cashbackOrders(), 'columns' => ['id', 'order_id', 'item_name', 'order_amount_vnd', 'cashback_amount_vnd', 'payout_status', 'ordered_at']],
            'wallet' => ['query' => WalletTransaction::query()->whereIn('user_id', $ledgerOwners), 'columns' => ['id', 'user_id', 'type', 'balance_bucket', 'amount_vnd', 'balance_before', 'balance_after', 'created_at']],
            'withdrawals' => ['query' => $user->withdrawals(), 'columns' => ['id', 'amount_vnd', 'fee_vnd', 'net_amount_vnd', 'bank_code', 'bank_account_number', 'bank_account_name', 'status', 'processed_at', 'created_at']],
            'links' => ['query' => $user->convertedLinks(), 'columns' => ['id', 'item_id', 'product_name', 'clean_landing_url', 'source', 'created_at']],
            'requests' => ['query' => PrivacyRequest::query()->where('user_id', $user->id), 'columns' => ['id', 'reference', 'kind', 'status', 'message', 'created_at']],
        ];

        $formatRow = static function (string $name, object $row, array $columns): array {
            $data = $row->only($columns);
            if ($name === 'withdrawals' && isset($data['bank_account_number']) && filled($data['bank_account_number'])) {
                $data['bank_account_number'] = WalletHistoryService::mask((string) $data['bank_account_number']);
            }

            return $data;
        };

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($datasets, $csv): void {
                $output = fopen('php://output', 'wb');
                fputcsv($output, ['section', 'id', 'reference', 'summary', 'amount_vnd', 'status', 'created_at'], ',', '"', '');
                foreach ($datasets['orders']['query']->select($datasets['orders']['columns'])->lazyById(100) as $row) {
                    fputcsv($output, array_map(fn ($value) => $csv->csvCell((string) $value), [
                        'orders', $row->id, $row->order_id, $row->item_name ?? '', $row->cashback_amount_vnd, $row->payout_status, $row->ordered_at?->toIso8601String() ?? '',
                    ]), ',', '"', '');
                }
                foreach ($datasets['wallet']['query']->select($datasets['wallet']['columns'])->lazyById(100) as $row) {
                    fputcsv($output, array_map(fn ($value) => $csv->csvCell((string) $value), [
                        'wallet', $row->id, $row->balance_bucket, $row->type, $row->amount_vnd, (string) $row->balance_after, $row->created_at?->toIso8601String() ?? '',
                    ]), ',', '"', '');
                }
                foreach ($datasets['withdrawals']['query']->select($datasets['withdrawals']['columns'])->lazyById(100) as $row) {
                    fputcsv($output, array_map(fn ($value) => $csv->csvCell((string) $value), [
                        'withdrawals', $row->id, $row->bank_code ?? '', 'withdrawal', $row->net_amount_vnd, $row->status, $row->created_at?->toIso8601String() ?? '',
                    ]), ',', '"', '');
                }
                foreach ($datasets['links']['query']->select($datasets['links']['columns'])->lazyById(100) as $row) {
                    fputcsv($output, array_map(fn ($value) => $csv->csvCell((string) $value), [
                        'links', $row->id, $row->item_id ?? '', $row->product_name ?? '', '', $row->source ?? '', $row->created_at?->toIso8601String() ?? '',
                    ]), ',', '"', '');
                }
                foreach ($datasets['requests']['query']->select($datasets['requests']['columns'])->lazyById(100) as $row) {
                    fputcsv($output, array_map(fn ($value) => $csv->csvCell((string) $value), [
                        'requests', $row->id, $row->reference ?? '', $row->message ?? '', '', $row->status ?? '', $row->created_at?->toIso8601String() ?? '',
                    ]), ',', '"', '');
                }
                fclose($output);
            }, 'personal-data.csv', $headers + ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        if ($format !== 'json') {
            abort_unless(in_array($format, ['orders', 'wallet', 'withdrawals'], true), 404);
            $dataset = $datasets[$format];

            return response()->streamDownload(function () use ($dataset, $format, $formatRow, $csv): void {
                $output = fopen('php://output', 'wb');
                fputcsv($output, $dataset['columns'], ',', '"', '');
                foreach ($dataset['query']->select($dataset['columns'])->lazyById(100) as $row) {
                    $formatted = $formatRow($format, $row, $dataset['columns']);
                    fputcsv($output, array_map(fn ($column) => $csv->csvCell((string) ($formatted[$column] ?? '')), $dataset['columns']), ',', '"', '');
                }
                fclose($output);
            }, 'personal-'.$format.'.csv', $headers + ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->streamDownload(function () use ($user, $datasets, $formatRow): void {
            $encode = static fn ($data): string => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $account = $user->only(['id', 'name', 'email', 'email_verified_at', 'google_id', 'google_avatar_url', 'telegram_id', 'telegram_username', 'telegram_avatar_url', 'pending_balance', 'available_balance', 'bank_code', 'bank_account_number', 'bank_account_name', 'created_at']);
            if (filled($account['bank_account_number'] ?? null)) {
                $account['bank_account_number'] = WalletHistoryService::mask((string) $account['bank_account_number']);
            }
            echo '{"account":'.$encode($account);
            foreach ($datasets as $name => $dataset) {
                echo ','.$encode($name).':[';
                $first = true;
                foreach ($dataset['query']->select($dataset['columns'])->lazyById(100) as $row) {
                    echo ($first ? '' : ',').$encode($formatRow($name, $row, $dataset['columns']));
                    $first = false;
                }
                echo ']';
            }
            $acceptances = DB::table('legal_acceptances')->join('legal_documents', 'legal_documents.id', '=', 'legal_acceptances.legal_document_id')
                ->where('legal_acceptances.user_id', $user->id)->get(['legal_documents.version', 'legal_documents.kind', 'legal_acceptances.accepted_at']);
            echo ',"acceptances":'.$encode($acceptances).'}';
        }, 'personal-data.json', $headers + ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    private function storeSanitizedEvidence(UploadedFile $file): string
    {
        $raw = $file->get();
        abort_unless(is_string($raw) && $raw !== '', 422, 'Ảnh chứng minh không hợp lệ.');

        $info = @getimagesizefromstring($raw);
        abort_unless(is_array($info), 422, 'Ảnh chứng minh không hợp lệ.');

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        $type = (int) ($info[2] ?? 0);
        abort_unless(
            $width >= 1
            && $width <= 2560
            && $height >= 1
            && $height <= 2560
            && ($width * $height) <= 6_000_000
            && in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true),
            422,
            'Chỉ chấp nhận ảnh JPG hoặc PNG tối đa 2560x2560 pixel (6 megapixel).',
        );

        $sanitized = $this->reencodeImageBytes($file, $raw, $width, $height, $type);
        abort_unless($sanitized !== null && $sanitized !== '', 422, 'Không thể xác minh ảnh chứng minh.');

        $path = 'support-evidence/'.Str::uuid().'.enc';
        abort_unless(Storage::disk('local')->put($path, Crypt::encryptString($sanitized)), 503, 'Không lưu được ảnh.');

        return $path;
    }

    private function reencodeImageBytes(UploadedFile $file, string $raw, int $width, int $height, int $type): ?string
    {
        if (function_exists('imagecreatetruecolor') && function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng')) {
            $realPath = $file->getRealPath();
            if (! is_string($realPath) || $realPath === '') {
                return null;
            }
            $source = $type === IMAGETYPE_JPEG ? @imagecreatefromjpeg($realPath) : @imagecreatefrompng($realPath);
            if ($source === false) {
                return null;
            }
            $canvas = @imagecreatetruecolor($width, $height);
            if ($canvas === false) {
                return null;
            }

            if ($type === IMAGETYPE_PNG) {
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
                $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
                if ($transparent !== false) {
                    imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
                }
            }
            if (! imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height)) {
                return null;
            }

            ob_start();
            $ok = $type === IMAGETYPE_JPEG ? imagejpeg($canvas, null, 85) : imagepng($canvas, null, 6);
            $bytes = ob_get_clean();

            return $ok && is_string($bytes) && $bytes !== '' ? $bytes : null;
        }

        return $type === IMAGETYPE_PNG ? self::stripPngMetadata($raw) : self::stripJpegMetadata($raw);
    }

    public static function stripPngMetadata(string $raw): ?string
    {
        $signature = "\x89PNG\r\n\x1a\n";
        if (! str_starts_with($raw, $signature)) {
            return null;
        }

        $offset = 8;
        $length = strlen($raw);
        $clean = $signature;
        $sawIhdr = false;
        $sawIdat = false;
        $chunks = 0;
        $allowed = ['IHDR', 'PLTE', 'IDAT', 'tRNS', 'IEND'];

        while ($offset + 12 <= $length) {
            $chunks++;
            if ($chunks > 256) {
                return null;
            }
            $chunkLen = unpack('N', substr($raw, $offset, 4))[1];
            $chunkType = substr($raw, $offset + 4, 4);
            $totalChunk = 12 + $chunkLen;
            if ($chunkLen < 0 || $offset + $totalChunk > $length) {
                return null;
            }
            if ($chunks === 1 && ($chunkType !== 'IHDR' || $chunkLen !== 13)) {
                return null;
            }
            if ($chunks > 1 && $chunkType === 'IHDR') {
                return null;
            }
            $chunkBody = substr($raw, $offset + 8, $chunkLen);
            $expectedCrc = unpack('N', substr($raw, $offset + 8 + $chunkLen, 4))[1];
            $actualCrc = crc32($chunkType.$chunkBody) & 0xFFFFFFFF;
            if ($actualCrc !== $expectedCrc) {
                return null;
            }

            if (in_array($chunkType, $allowed, true)) {
                if ($chunkType === 'IEND') {
                    if ($chunkLen !== 0 || ! $sawIhdr || ! $sawIdat) {
                        return null;
                    }

                    return $clean.substr($raw, $offset, $totalChunk);
                }
                $clean .= substr($raw, $offset, $totalChunk);
                if ($chunkType === 'IHDR') {
                    $sawIhdr = true;
                } elseif ($chunkType === 'IDAT') {
                    $sawIdat = true;
                }
            }

            $offset += $totalChunk;
        }

        return null;
    }

    public static function stripJpegMetadata(string $raw): ?string
    {
        $length = strlen($raw);
        if ($length < 4 || substr($raw, 0, 2) !== "\xFF\xD8") {
            return null;
        }

        $clean = "\xFF\xD8";
        $offset = 2;
        $sawSos = false;
        $segments = 0;

        while ($offset + 2 <= $length) {
            if (++$segments > 512) {
                return null;
            }
            if (ord($raw[$offset]) !== 0xFF) {
                return null;
            }
            while ($offset < $length && ord($raw[$offset]) === 0xFF) {
                $offset++;
            }
            if ($offset >= $length) {
                return null;
            }
            $marker = ord($raw[$offset]);
            $offset++;

            if ($marker === 0xD9) {
                return $sawSos ? $clean."\xFF\xD9" : null;
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $clean .= "\xFF".chr($marker);

                continue;
            }
            if ($offset + 2 > $length) {
                return null;
            }
            $segLen = unpack('n', substr($raw, $offset, 2))[1];
            if ($segLen < 2 || $offset + $segLen > $length) {
                return null;
            }
            $segment = substr($raw, $offset, $segLen);
            $offset += $segLen;

            // Strip APP0..APP15 (EXIF/GPS/XMP/ICC/IPTC) and COM (comments) across all scans.
            if (($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE) {
                continue;
            }

            $clean .= "\xFF".chr($marker).$segment;

            if ($marker === 0xDA) {
                $sawSos = true;
                $scanStart = $offset;
                $foundNextMarker = false;
                while ($offset + 1 < $length) {
                    if (ord($raw[$offset]) === 0xFF) {
                        $next = ord($raw[$offset + 1]);
                        if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                            $offset += 2;

                            continue;
                        }
                        if ($next === 0xFF) {
                            $offset++;

                            continue;
                        }
                        // Reached the next structural marker (EOI 0xD9 or another scan/marker in progressive JPEG).
                        $clean .= substr($raw, $scanStart, $offset - $scanStart);
                        $foundNextMarker = true;
                        break;
                    }
                    $offset++;
                }

                if (! $foundNextMarker) {
                    return null;
                }
            }
        }

        return null;
    }

    private function user(Request $request): User
    {
        $identity = $request->attributes->get('telegram_mini_user') ?? $request->user();
        abort_unless($identity instanceof User, 401);
        $user = User::query()->whereKey($identity->id)->whereNull('merged_into_user_id')->first();
        abort_if($user === null, 401, 'Phiên không còn hợp lệ.');
        abort_unless(LegalDocument::hasAccepted($user), 403, 'Vui lòng chấp thuận điều khoản.');

        return $user;
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, $this->headers());
    }
}
