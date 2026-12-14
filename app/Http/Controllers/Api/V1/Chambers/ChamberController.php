<?php

namespace App\Http\Controllers\Api\V1\Chambers;

use App\Enums\ChamberActivityType;
use App\Enums\ChamberPermission;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chambers\ChamberRequest;
use App\Http\Resources\Chambers\ChamberPresenter;
use App\Models\ChamberActivity;
use App\Services\Chambers\ChamberDashboard;
use App\Services\Chambers\ChamberMembership;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chambers (Phase 08): create, view, edit, leave, dashboard and audit log.
 * The chamber is named in the URL; non-members get 404 (PracticeAccess::chamberContext).
 */
class ChamberController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ChamberMembership $membership,
        private readonly ChamberPresenter $presenter,
    ) {}

    /** POST /api/v1/chambers */
    public function store(ChamberRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole(PlatformRole::Advocate->value)) {
            ApiAbort::with(__('chambers.invitations_advocates_only'), 'advocates_only', 403);
        }
        $organization = $this->membership->create($user, $request->validated());
        $context = $this->practice->chamberContext($user, $organization->uuid);

        return ApiResponse::success(['chamber' => $this->presenter->chamber($context)], __('chambers.chamber_created'), 201);
    }

    /** GET /api/v1/chambers/{chamber} */
    public function show(Request $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);

        return ApiResponse::success(['chamber' => $this->presenter->chamber($context)]);
    }

    /** PATCH /api/v1/chambers/{chamber} */
    public function update(ChamberRequest $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::ManageMembers);
        $this->membership->update($context, $request->validated());

        return ApiResponse::success(['chamber' => $this->presenter->chamber($context)], __('chambers.chamber_updated'));
    }

    /** POST /api/v1/chambers/{chamber}/leave */
    public function leave(Request $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $counts = $this->membership->leave($context);

        return ApiResponse::success(['reassigned' => $counts], __('chambers.left'));
    }

    /** GET /api/v1/chambers/{chamber}/dashboard */
    public function dashboard(Request $request, string $chamber, ChamberDashboard $dashboard): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::ViewStatistics);

        return ApiResponse::success($dashboard->build($context));
    }

    /** GET /api/v1/chambers/{chamber}/audit?type=&member=&page= */
    public function audit(Request $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::ViewAudit);
        $type = ChamberActivityType::tryFrom((string) $request->query('type', ''));
        $member = (string) $request->query('member', '');

        $page = ChamberActivity::query()
            ->where('organization_id', $context->organization->id)
            ->with(['actor', 'subjectUser'])
            ->when($type, fn (Builder $q) => $q->where('type', $type->value))
            ->when($member !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereHas('actor', fn (Builder $u) => $u->where('uuid', $member))
                ->orWhereHas('subjectUser', fn (Builder $u) => $u->where('uuid', $member))))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) config('legalworkspace.chambers.audit_per_page', 25))
            ->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (ChamberActivity $entry) => $this->presenter->audit($entry)));
    }
}
