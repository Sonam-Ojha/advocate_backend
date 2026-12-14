<?php

namespace App\Services\Dashboard;

use App\Enums\CaseStatus;
use App\Enums\DashboardModule;
use App\Enums\HearingStatus;
use App\Models\Document;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Documents\DocumentAccess;
use App\Services\Features\FeatureGate;
use App\Services\Finance\ClientFeeAccess;
use App\Services\Hearings\HearingAccess;
use App\Services\Practice\ClientPortalAccess;
use Illuminate\Http\Request;

/**
 * Client dashboard. Cases, the next hearing date, case status counts and
 * the advocates come from the cases linked to this account through accepted
 * invitations (ClientPortalAccess: same scope as GET /my/cases). Documents
 * and payments stay "unavailable" until those modules exist.
 */
class ClientDashboard extends DashboardBuilder
{
    public const LIST_LIMIT = 5;

    public function __construct(
        private readonly ClientPortalAccess $access,
        private readonly DocumentAccess $documents,
        private readonly HearingAccess $hearings,
        private readonly ClientFeeAccess $fees,
    ) {}

    public function build(User $user, Request $request): array
    {
        $today = now((string) config('legalworkspace.practice.default_timezone'))->toDateString();
        $linked = $user->clientRecords()->whereNull('archived_at')->exists();

        $counts = $this->access->cases($user)
            ->selectRaw('cases.status AS status, COUNT(*) AS aggregate')
            ->groupBy('cases.status')
            ->toBase()
            ->pluck('aggregate', 'status');

        $cases = $this->access->cases($user)
            ->with(['advocate', 'organization'])
            ->orderByRaw('CASE WHEN cases.next_hearing_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('cases.next_hearing_date')
            ->orderByDesc('cases.updated_at')
            ->get();

        // Next scheduled hearing on the client's cases (Phase 07: hearings table, with time and courtroom).
        $next = $this->hearings->forClient($user)
            ->with('legalCase')
            ->where('hearings.status', HearingStatus::Scheduled->value)
            ->whereDate('hearings.hearing_date', '>=', $today)
            ->whereHas('legalCase', fn ($c) => $c->where('cases.status', '!=', CaseStatus::Closed->value))
            ->orderBy('hearings.hearing_date')
            ->orderByRaw('CASE WHEN hearings.hearing_time IS NULL THEN 1 ELSE 0 END')
            ->orderBy('hearings.hearing_time')
            ->first();

        $advocates = $cases
            ->filter(fn (LegalCase $case) => $case->advocate !== null)
            ->unique('advocate_id')
            ->map(fn (LegalCase $case) => [
                'name' => $case->advocate->name,
                'practice' => $case->organization?->name,
                'phone' => $case->advocate->phone,
                'email' => $case->advocate->email,
            ])->values();

        return [
            'user' => ['name' => $user->name],
            'widgets' => [
                'cases' => $this->ready([
                    'linked' => $linked,
                    'total' => (int) $counts->sum(),
                    'items' => $cases->take(self::LIST_LIMIT)->map(fn (LegalCase $case) => [
                        'uuid' => $case->uuid,
                        'title' => $case->title,
                        'case_number' => $case->case_number,
                        'status' => $case->status?->value,
                        'court_name' => $case->court_name,
                        'next_hearing_date' => $case->next_hearing_date?->toDateString(),
                    ])->values()->all(),
                ]),
                'next_hearing' => $this->ready([
                    'case' => $next ? [
                        'uuid' => $next->legalCase->uuid,
                        'title' => $next->legalCase->title,
                        'case_number' => $next->legalCase->case_number,
                        'court_name' => $next->court_name,
                        'courtroom' => $next->courtroom,
                        'purpose' => $next->purpose,
                        'date' => $next->hearing_date->toDateString(),
                        'time' => $next->time(),
                    ] : null,
                ]),
                'case_status' => $this->ready([
                    'active' => (int) ($counts[CaseStatus::Active->value] ?? 0),
                    'pending' => (int) ($counts[CaseStatus::Pending->value] ?? 0),
                    'closed' => (int) ($counts[CaseStatus::Closed->value] ?? 0),
                ]),
                'documents' => $this->sharedDocuments($user),
                'advocate' => $this->ready(['items' => $advocates->all()]),
                'payments' => app(FeatureGate::class)->enabled('billing', $user)
                    ? $this->ready($this->fees->summary($user))
                    : $this->unavailable(DashboardModule::Billing),
                'messages' => $this->messages($user),
                'notifications' => $this->notifications($user, $request),
                'account_setup' => $this->accountSetup($user, advocate: false),
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Documents shared with the client (DocumentAccess::forClient, same scope as GET /my/documents).
     *
     * @return array<string, mixed>
     */
    private function sharedDocuments(User $user): array
    {
        $recent = $this->documents->forClient($user)
            ->with(['legalCase', 'currentVersion'])
            ->orderByDesc('documents.updated_at')
            ->orderByDesc('documents.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return $this->ready([
            'total' => $this->documents->forClient($user)->count(),
            'recent' => $recent->map(fn (Document $document) => [
                'uuid' => $document->uuid,
                'title' => $document->title,
                'category' => $document->category->value,
                'extension' => $document->currentVersion?->extension,
                'case' => ['uuid' => $document->legalCase->uuid, 'title' => $document->legalCase->title],
                'updated_at' => $document->updated_at?->toIso8601String(),
            ])->all(),
        ]);
    }
}
