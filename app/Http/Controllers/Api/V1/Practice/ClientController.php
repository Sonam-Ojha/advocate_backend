<?php

namespace App\Http\Controllers\Api\V1\Practice;

use App\Enums\ChamberPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Practice\ClientRequest;
use App\Http\Resources\Practice\CaseResource;
use App\Http\Resources\Practice\ClientResource;
use App\Http\Resources\Practice\InvitationResource;
use App\Models\Client;
use App\Services\Practice\AdvocateStatistics;
use App\Services\Practice\ClientInvitations;
use App\Services\Practice\PracticeAccess;
use App\Services\Reminders\HearingReminders;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Client management for advocates. Every query goes through PracticeAccess
 * (organization + responsible-advocate scope); out-of-scope uuids are 404.
 */
class ClientController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $access,
        private readonly AdvocateStatistics $statistics,
    ) {}

    /**
     * GET /api/v1/clients
     * q (name, phone, email), state=active|archived|all, portal=linked|invited|none,
     * sort=name|recent|created, page, per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $context = $this->access->context($request->user());
        $q = trim((string) $request->query('q', ''));
        $state = (string) $request->query('state', 'active');
        $portal = (string) $request->query('portal', '');
        $sort = (string) $request->query('sort', 'name');

        $query = $this->access->clients($context)
            ->with(['latestInvitation', 'advocate'])
            ->withCount(['cases' => fn (Builder $c) => $c->whereNull('cases.archived_at')])
            ->when($q !== '', function (Builder $query) use ($q) {
                $digits = (string) preg_replace('/\D/', '', $q);
                $query->where(function (Builder $w) use ($q, $digits) {
                    Like::any($w, ['clients.name', 'clients.email'], $q);
                    if (strlen($digits) >= 3) {
                        $w->orWhere('clients.phone', 'like', '%'.$digits.'%')
                            ->orWhere('clients.alternate_phone', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->when($state === 'active', fn (Builder $q) => $q->whereNull('clients.archived_at'))
            ->when($state === 'archived', fn (Builder $q) => $q->whereNotNull('clients.archived_at'))
            ->when($portal === 'linked', fn (Builder $q) => $q->whereNotNull('clients.user_id'))
            ->when($portal === 'invited', fn (Builder $q) => $q->whereNull('clients.user_id')->whereHas('invitations', fn (Builder $i) => $i
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())))
            ->when($portal === 'none', fn (Builder $q) => $q->whereNull('clients.user_id')->whereDoesntHave('invitations', fn (Builder $i) => $i
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())));

        match ($sort) {
            'recent' => $query->orderByDesc('clients.updated_at')->orderByDesc('clients.id'),
            'created' => $query->orderByDesc('clients.created_at')->orderByDesc('clients.id'),
            default => $query->orderBy('clients.name')->orderBy('clients.id'),
        };

        $page = $query->paginate(Paginated::perPage($request))->withQueryString();

        return ApiResponse::success(Paginated::make($page, fn (Client $client) => ClientResource::make($client)->resolve($request)));
    }

    /** POST /api/v1/clients */
    public function store(ClientRequest $request): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);

        $client = new Client($request->validated());
        $client->organization_id = $context->organization->id;
        $client->advocate_id = $context->user->id;
        $client->preferred_locale ??= config('app.locale');
        $client->save();

        $this->statistics->refresh($context->user->id);

        return ApiResponse::success($this->detail($client, $request), __('practice.client_created'), 201);
    }

    /** GET /api/v1/clients/{client} — profile, case history and invitations. */
    public function show(Request $request, string $client): JsonResponse
    {
        $context = $this->access->context($request->user());

        return ApiResponse::success($this->detail($this->access->findClient($context, $client), $request));
    }

    /** PATCH /api/v1/clients/{client} */
    public function update(ClientRequest $request, string $client): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findClient($context, $client);
        if ($record->isArchived()) {
            ApiAbort::with(__('practice.client_archived'), 'client_archived', 409);
        }

        $data = $request->validated();
        $contactChanged = (array_key_exists('phone', $data) && $data['phone'] !== $record->phone)
            || (array_key_exists('email', $data) && $data['email'] !== $record->email);
        $record->fill($data)->save();

        // An open invitation was addressed to the old contact details.
        if ($contactChanged && $record->user_id === null) {
            app(ClientInvitations::class)->revokeOpen($record);
        }

        return ApiResponse::success($this->detail($record, $request), __('practice.client_updated'));
    }

    /** POST /api/v1/clients/{client}/archive — hides the client and ends portal access; cases stay. */
    public function archive(Request $request, string $client): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findClient($context, $client);

        if (! $record->isArchived()) {
            $record->forceFill(['archived_at' => now()])->save();
            app(ClientInvitations::class)->revokeOpen($record);
            app(HearingReminders::class)->planClient($record);
            $this->statistics->refresh($record->advocate_id);
        }

        return ApiResponse::success($this->detail($record, $request), __('practice.client_archived_done'));
    }

    /** POST /api/v1/clients/{client}/restore */
    public function restore(Request $request, string $client): JsonResponse
    {
        $context = $this->access->contextWith($request->user(), ChamberPermission::ManageCases);
        $record = $this->access->findClient($context, $client);

        if ($record->isArchived()) {
            $record->forceFill(['archived_at' => null])->save();
            app(HearingReminders::class)->planClient($record);
            $this->statistics->refresh($record->advocate_id);
        }

        return ApiResponse::success($this->detail($record, $request), __('practice.client_restored'));
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Client $client, Request $request): array
    {
        $client->load(['latestInvitation', 'advocate']);
        $cases = $client->cases()
            ->with('advocate')
            ->orderByRaw('CASE WHEN cases.archived_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('cases.updated_at')
            ->limit(100)
            ->get();
        $invitations = $client->invitations()->latest('id')->limit(10)->get();

        return [
            'client' => ClientResource::make($client)->resolve($request),
            'cases' => CaseResource::collection($cases)->resolve($request),
            'invitations' => InvitationResource::collection($invitations)->resolve($request),
        ];
    }
}
