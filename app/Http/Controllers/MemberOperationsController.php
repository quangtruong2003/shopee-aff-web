<?php

namespace App\Http\Controllers;

use App\Models\LegalDocument;
use App\Models\MemberSupportRequest;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Services\CanonicalAccount;
use App\Services\MemberNotificationOutbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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

        return $this->json(['items' => $rows->items(), 'has_more' => $rows->hasMorePages()]);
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
        $items = $rows->getCollection()->map(fn (MemberSupportRequest $row) => [
            'reference' => $row->reference, 'kind' => $row->kind, 'status' => $row->status,
            'label' => MemberSupportRequest::STATUSES[$row->status], 'details' => $row->details, 'reply' => $row->reply,
            'has_evidence' => (bool) $row->evidence_path, 'created_at' => $row->created_at?->toIso8601String(),
        ]);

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
            'evidence' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
        ]);
        $path = null;
        if ($request->hasFile('evidence')) {
            $file = $request->file('evidence');
            $path = 'support-evidence/'.Str::uuid().'.enc';
            abort_unless(Storage::disk('local')->put($path, Crypt::encryptString($file->get())), 503, 'Không lưu được ảnh.');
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

    public function privacy(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return $this->json(['kinds' => PrivacyRequest::KINDS, 'items' => PrivacyRequest::query()->where('user_id', $user->id)->latest('id')->limit(20)->get(['reference', 'kind', 'status', 'created_at'])]);
    }

    public function submitPrivacy(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(PrivacyRequest::KINDS))], 'privacy_message' => ['required', 'string', 'max:3000']]);
        $record = PrivacyRequest::submit($this->user($request), $data['kind'], $data['privacy_message']);

        return $this->json(['reference' => $record->reference, 'status' => $record->status], 201);
    }

    private function user(Request $request): User
    {
        $identity = $request->attributes->get('telegram_mini_user') ?? $request->user();
        abort_unless($identity instanceof User, 401);
        $user = User::query()->whereKey($identity->id)->whereNull('merged_into_user_id')->firstOrFail();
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
