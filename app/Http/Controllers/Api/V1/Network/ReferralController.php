<?php

namespace App\Http\Controllers\Api\V1\Network;

use App\Enums\CaseCategory;
use App\Enums\ReferralStatus;
use App\Http\Controllers\Controller;
use App\Models\CaseReferral;
use App\Rules\DocumentFile;
use App\Services\Network\NetworkPayloads;
use App\Services\Network\NetworkProfiles;
use App\Services\Network\Referrals;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Case referrals between advocates (Phase 13). All rules live in App\Services\Network\Referrals. */
class ReferralController extends Controller
{
    private const WITH = ['sender.networkProfile.items', 'sender.advocateProfile', 'recipient.networkProfile.items', 'recipient.advocateProfile', 'files'];

    public function __construct(
        private readonly Referrals $referrals,
        private readonly NetworkProfiles $profiles,
        private readonly NetworkPayloads $payloads,
        private readonly PracticeAccess $practice,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'box' => ['nullable', Rule::in(['received', 'sent'])],
            'status' => ['nullable', Rule::in(ReferralStatus::values())],
        ]);
        $user = $request->user();
        $query = ($data['box'] ?? 'received') === 'sent' ? $this->referrals->sent($user) : $this->referrals->received($user);
        $page = $query->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(self::WITH)->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (CaseReferral $referral) => $this->payloads->referral($referral, $user)),
            'dashboard' => $this->referrals->dashboard($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'advocate' => ['required', 'uuid'],
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'case_reference' => ['nullable', 'string', 'max:120'],
            'court' => ['nullable', 'string', 'max:200'],
            'case_type' => ['required', Rule::in(CaseCategory::values())],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'case' => ['nullable', 'uuid'],
            'documents' => ['nullable', 'array', 'max:10'],
            'documents.*' => ['uuid', 'distinct'],
            'consent_confirmed' => ['required', 'accepted'],
            'consent_note' => ['nullable', 'string', 'max:300'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => [new DocumentFile],
        ]);
        $user = $request->user();
        $to = $this->profiles->advocates()->where('users.uuid', $data['advocate'])->firstOrFail();
        // The practice named by X-Practice, only when a case of it is linked.
        $context = ! empty($data['case']) ? $this->practice->context($user) : null;
        $referral = $this->referrals->create($user, $to, [...$data, 'consent_confirmed' => true], (array) $request->file('files', []), $context);

        return ApiResponse::success($this->payloads->referral($referral->load(self::WITH), $user, true), __('network.referral_sent'), 201);
    }

    public function show(Request $request, string $referral): JsonResponse
    {
        $user = $request->user();
        $record = $this->referrals->find($user, $referral);
        $this->referrals->markViewed($record, $user);

        return ApiResponse::success($this->payloads->referral($record->load([...self::WITH, 'legalCase']), $user, true));
    }

    public function accept(Request $request, string $referral): JsonResponse
    {
        return $this->answer($request, $referral, true);
    }

    public function reject(Request $request, string $referral): JsonResponse
    {
        return $this->answer($request, $referral, false);
    }

    public function withdraw(Request $request, string $referral): JsonResponse
    {
        $record = $this->referrals->withdraw($request->user(), $referral);

        return ApiResponse::success($this->payloads->referral($record->load(self::WITH), $request->user(), true), __('network.referral_withdrawn'));
    }

    public function complete(Request $request, string $referral): JsonResponse
    {
        $record = $this->referrals->complete($request->user(), $referral);

        return ApiResponse::success($this->payloads->referral($record->load(self::WITH), $request->user(), true), __('network.referral_completed'));
    }

    public function storeFile(Request $request, string $referral): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required_without:document', new DocumentFile],
            'title' => ['nullable', 'string', 'max:200'],
            'document' => ['required_without:file', 'uuid'],
        ]);
        $user = $request->user();
        $file = $request->hasFile('file')
            ? $this->referrals->addUpload($user, $referral, $request->file('file'), $data['title'] ?? null)
            : $this->referrals->addCaseDocument($user, $referral, (string) $data['document'], $this->practice->contextOrNull($user));

        return ApiResponse::success($this->payloads->file($file), __('network.file_added'), 201);
    }

    public function destroyFile(Request $request, string $referral, string $file): JsonResponse
    {
        $this->referrals->removeFile($request->user(), $referral, $file);

        return ApiResponse::success(null, __('network.file_removed'));
    }

    public function file(Request $request, string $referral, string $file): StreamedResponse
    {
        return $this->referrals->download($request->user(), $referral, $file, $request->boolean('inline'));
    }

    private function answer(Request $request, string $referral, bool $accept): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $record = $this->referrals->respond($request->user(), $referral, $accept, $data['note'] ?? null);

        return ApiResponse::success(
            $this->payloads->referral($record->load(self::WITH), $request->user(), true),
            $accept ? __('network.referral_accepted') : __('network.referral_rejected'),
        );
    }
}
