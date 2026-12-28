<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Services\OrderHistoryService;
use App\Services\ProfileSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LegalCenterController extends Controller
{
    public function privacy(): View
    {
        return $this->document('privacy');
    }

    public function terms(): View
    {
        return $this->document('terms');
    }

    private function document(string $kind): View
    {
        $document = LegalDocument::current($kind);

        return view('seo.legal-document', [
            'document' => $document,
            'currentVersion' => $document->version,
            'isArchived' => false,
            'versions' => $this->publishedVersions($kind),
            'appSetting' => AppSetting::current(),
        ]);
    }

    public function version(string $kind, string $version): View
    {
        $document = LegalDocument::query()
            ->where('kind', $kind)
            ->where('version', $version)
            ->whereNotNull('published_at')
            ->where('effective_at', '<=', now())
            ->firstOrFail();

        $current = LegalDocument::current($kind);

        return view('seo.legal-document', [
            'document' => $document,
            'currentVersion' => $current->version,
            'isArchived' => $document->version !== $current->version,
            'versions' => $this->publishedVersions($kind),
            'appSetting' => AppSetting::current(),
        ]);
    }

    public function center(Request $request): View
    {
        $terms = LegalDocument::current('terms');
        $user = $request->user();
        $accepted = $user ? DB::table('legal_acceptances')->where('user_id', $user->id)->pluck('accepted_at', 'legal_document_id') : collect();
        $requests = $user ? PrivacyRequest::query()->where('user_id', $user->id)->latest()->paginate(10) : null;

        $history = LegalDocument::query()->whereIn('id', $accepted->keys())->get();
        $exportAuthorized = $user && app(ProfileSecurity::class)->authorized($request, 'privacy');
        $appSetting = AppSetting::current();
        $privacyNotifications = $user
            ? $user->unreadNotifications()->where('type', 'privacy_request_update')->latest()->limit(5)->get()
            : collect();
        if ($privacyNotifications->isNotEmpty()) {
            $user->unreadNotifications()->whereIn('id', $privacyNotifications->pluck('id'))->update(['read_at' => now()]);
        }

        return view('seo.privacy-center', compact('terms', 'accepted', 'requests', 'history', 'exportAuthorized', 'appSetting', 'privacyNotifications'));
    }

    public function accept(Request $request): RedirectResponse
    {
        $validated = $request->validate(
            [
                'document_id' => ['required', 'integer'],
                'accept_terms' => ['accepted'],
            ],
            [
                'document_id.required' => 'Thiếu thông tin phiên bản điều khoản cần xác nhận.',
                'document_id.integer' => 'Phiên bản điều khoản không hợp lệ.',
                'accept_terms.accepted' => 'Vui lòng đánh dấu đồng ý với điều khoản sử dụng trước khi xác nhận.',
            ],
        );

        DB::transaction(function () use ($request, $validated): void {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            LegalDocument::recordAcceptance($user, (int) $validated['document_id']);
            if ($user->legal_registration_pending) {
                $user->forceFill(['legal_registration_pending' => false])->save();
            }
        });

        return redirect()->route('seo.privacy-center')->with('success', 'Đã ghi nhận phiên bản điều khoản bạn chấp thuận.');
    }

    public function submit(Request $request): RedirectResponse
    {
        $validated = $request->validate(
            [
                'kind' => ['required', Rule::in(array_keys(PrivacyRequest::KINDS))],
                'privacy_message' => ['required', 'string', 'max:3000'],
            ],
            [
                'kind.required' => 'Vui lòng chọn loại yêu cầu dữ liệu cá nhân.',
                'kind.in' => 'Loại yêu cầu không hợp lệ.',
                'privacy_message.required' => 'Vui lòng nhập nội dung yêu cầu của bạn.',
                'privacy_message.string' => 'Nội dung yêu cầu không hợp lệ.',
                'privacy_message.max' => 'Nội dung yêu cầu không được vượt quá 3.000 ký tự.',
            ],
        );

        $record = PrivacyRequest::submit($request->user(), $validated['kind'], $validated['privacy_message']);

        return redirect()->route('privacy.requests.show', $record->reference)->with('success', 'Yêu cầu đã được tiếp nhận.');
    }

    public function export(Request $request, ProfileSecurity $security, OrderHistoryService $csv, string $format): StreamedResponse
    {
        $security->require($request, 'privacy');
        $user = $request->user()->fresh();
        $headers = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];
        $datasets = [
            'orders' => ['query' => $user->cashbackOrders(), 'columns' => ['id', 'order_id', 'item_name', 'order_amount_vnd', 'cashback_amount_vnd', 'payout_status', 'ordered_at']],
            'wallet' => ['query' => $user->walletTransactions(), 'columns' => ['id', 'type', 'balance_bucket', 'amount_vnd', 'balance_before', 'balance_after', 'created_at']],
            'withdrawals' => ['query' => $user->withdrawals(), 'columns' => ['id', 'amount_vnd', 'fee_vnd', 'net_amount_vnd', 'bank_code', 'bank_account_number', 'bank_account_name', 'status', 'processed_at', 'created_at']],
            'links' => ['query' => $user->convertedLinks(), 'columns' => ['id', 'item_id', 'product_name', 'clean_landing_url', 'source', 'ip_address', 'created_at']],
            'requests' => ['query' => PrivacyRequest::query()->where('user_id', $user->id), 'columns' => ['id', 'reference', 'kind', 'status', 'message', 'created_at']],
        ];
        if ($format !== 'json') {
            abort_unless(in_array($format, ['orders', 'wallet', 'withdrawals'], true), 404);
            $dataset = $datasets[$format];
            $numericColumns = match ($format) {
                'orders' => ['order_amount_vnd', 'cashback_amount_vnd'],
                'wallet' => ['amount_vnd', 'balance_before', 'balance_after'],
                'withdrawals' => ['amount_vnd', 'fee_vnd', 'net_amount_vnd'],
            };

            return response()->streamDownload(function () use ($dataset, $csv, $numericColumns): void {
                $output = fopen('php://output', 'wb');
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, $dataset['columns'], ',', '"', '');
                foreach ($dataset['query']->select($dataset['columns'])->lazyById(100) as $row) {
                    fputcsv($output, array_map(
                        fn ($column) => in_array($column, $numericColumns, true)
                            ? $row->getAttribute($column)
                            : $csv->csvCell((string) $row->getAttribute($column)),
                        $dataset['columns'],
                    ), ',', '"', '');
                }
                fclose($output);
            }, 'personal-'.$format.'.csv', $headers + ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->streamDownload(function () use ($user, $datasets): void {
            $encode = static fn ($data): string => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            echo '{"account":'.$encode($user->only(['id', 'name', 'email', 'email_verified_at', 'google_id', 'google_avatar_url', 'telegram_id', 'telegram_username', 'telegram_avatar_url', 'pending_balance', 'available_balance', 'bank_code', 'bank_account_number', 'bank_account_name', 'created_at']));
            foreach ($datasets as $name => $dataset) {
                echo ','.$encode($name).':[';
                $first = true;
                foreach ($dataset['query']->select($dataset['columns'])->lazyById(100) as $row) {
                    echo ($first ? '' : ',').$encode($row->only($dataset['columns']));
                    $first = false;
                }
                echo ']';
            }
            $acceptances = DB::table('legal_acceptances')->join('legal_documents', 'legal_documents.id', '=', 'legal_acceptances.legal_document_id')
                ->where('legal_acceptances.user_id', $user->id)->get(['legal_documents.version', 'legal_documents.kind', 'legal_acceptances.accepted_at']);
            echo ',"acceptances":'.$encode($acceptances).'}';
        }, 'personal-data.json', $headers + ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    public function show(Request $request, string $reference): View
    {
        $record = PrivacyRequest::query()->where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
        $events = $record->events()->orderBy('id')->get();

        return view('seo.privacy-request', compact('record', 'events'));
    }

    /**
     * @return Collection<int, LegalDocument>
     */
    private function publishedVersions(string $kind): Collection
    {
        return LegalDocument::query()
            ->where('kind', $kind)
            ->whereNotNull('published_at')
            ->where('effective_at', '<=', now())
            ->orderByDesc('effective_at')
            ->get(['id', 'version', 'effective_at']);
    }
}
