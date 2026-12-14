<?php

namespace App\Http\Controllers\Api\V1\Account\People;

use App\Enums\VerificationDocumentKind;
use App\Http\Controllers\Controller;
use App\Models\AdvocateVerificationDocument;
use App\Models\AdvocateVerificationRequest;
use App\Models\User;
use App\Rules\VerificationFile;
use App\Services\People\AdvocateVerification;
use App\Services\People\PeoplePayloads;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\UploadLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The advocate's own verification (Phase 16, D6; web and app): status and history, submit a request with documents (one open
 * request at a time), add documents when the reviewer asks, cancel, and open their own files. Verification is manual.
 */
class VerificationController extends Controller
{
    public function __construct(
        private readonly AdvocateVerification $verification,
        private readonly PeoplePayloads $payloads,
    ) {}

    /** GET /api/v1/account/verification */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->state($request->user()));
    }

    /** POST /api/v1/account/verification (multipart: roll details + documents[i][file], documents[i][kind]) */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bar_council' => ['required', 'string', 'min:2', 'max:120'],
            'enrollment_number' => ['required', 'string', 'min:2', 'max:50'],
            'enrollment_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'name_on_roll' => ['required', 'string', 'min:2', 'max:150'],
            'note' => ['nullable', 'string', 'max:1000'],
            ...$this->documentRules(true),
        ]);
        $this->verification->submit($request->user(), $data, $data['documents']);

        return ApiResponse::success($this->state($request->user()), __('admin_people.messages.verification_submitted'), 201);
    }

    /** POST /api/v1/account/verification/documents (multipart) — only while the reviewer has asked for more. */
    public function addDocuments(Request $request): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000'], ...$this->documentRules(true)]);
        $this->verification->addDocuments($this->openRequest($request->user()), $data['documents'], $data['note'] ?? null);

        return ApiResponse::success($this->state($request->user()), __('admin_people.messages.verification_resubmitted'));
    }

    /** POST /api/v1/account/verification/cancel */
    public function cancel(Request $request): JsonResponse
    {
        $this->verification->cancel($this->openRequest($request->user()));

        return ApiResponse::success($this->state($request->user()), __('admin_people.messages.verification_cancelled'));
    }

    /** GET /api/v1/account/verification/documents/{document} — the advocate's own file only (404 otherwise). */
    public function document(Request $request, string $document): StreamedResponse
    {
        $file = AdvocateVerificationDocument::query()->where('uuid', $document)->where('user_id', $request->user()->id)->firstOrFail();

        return $this->verification->response($file);
    }

    /** @return array<string, mixed> */
    private function state(User $advocate): array
    {
        $profile = $this->verification->profile($advocate);
        $requests = AdvocateVerificationRequest::query()->with('documents')->where('user_id', $advocate->id)->orderByDesc('id')->limit(20)->get();
        $current = $requests->first();
        $config = config('legalworkspace.people.verification');

        return [
            'method' => 'manual',
            'status' => $profile->verification_status->value,
            'profile' => ['enrollment_number' => $profile->enrollment_number, 'bar_council' => $profile->bar_council],
            'current' => $current === null ? null : $this->payloads->verificationRequest($current),
            'can_submit' => $profile->verification_status->value !== 'verified' && ($current === null || ! $current->isOpen()),
            'history' => $requests->map(fn (AdvocateVerificationRequest $r) => $this->payloads->verificationRequest($r))->values(),
            'limits' => [
                'max_documents' => (int) $config['max_documents'],
                'max_file_mb' => UploadLimits::mb('verification'),
                'types' => array_keys((array) $config['types']),
            ],
            'document_kinds' => VerificationDocumentKind::values(),
        ];
    }

    /** @return array<string, mixed> */
    private function documentRules(bool $required): array
    {
        $max = max(1, (int) config('legalworkspace.people.verification.max_documents', 5));

        return [
            'documents' => [$required ? 'required' : 'nullable', 'array', 'min:1', "max:{$max}"],
            'documents.*.file' => ['required', new VerificationFile],
            'documents.*.kind' => ['required', Rule::enum(VerificationDocumentKind::class)],
        ];
    }

    private function openRequest(User $advocate): AdvocateVerificationRequest
    {
        return $this->verification->open($advocate)
            ?? ApiAbort::with(__('admin_people.errors.no_open_request'), 'no_open_request', 404);
    }
}
