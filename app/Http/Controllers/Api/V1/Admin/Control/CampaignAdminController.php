<?php

namespace App\Http\Controllers\Api\V1\Admin\Control;

use App\Enums\CampaignStatus;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Services\Admin\AdminSearch;
use App\Services\Platform\Campaigns\Campaigns;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Notification campaigns and templates (Phase 18, D9). Sending and scheduling need `notifications.send` and re-auth; the people
 * picker shows masked contacts only. Reports are counts by channel and status, never message text per person.
 */
class CampaignAdminController extends Controller
{
    public function __construct(private readonly Campaigns $campaigns) {}

    /** GET /api/v1/admin/campaigns?status=&search=&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(CampaignStatus::values())],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $page = NotificationCampaign::query()->with(['creator', 'sender'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['search'] ?? null, fn ($q, $term) => $q->where('title_en', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request));
        $counts = NotificationCampaign::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return ApiResponse::success([
            ...Paginated::make($page, fn (NotificationCampaign $c) => $this->campaigns->present($c)),
            'summary' => array_combine(CampaignStatus::values(), array_map(fn ($s) => (int) ($counts[$s] ?? 0), CampaignStatus::values())),
            'available_channels' => $this->campaigns->availableChannels(),
        ]);
    }

    /** GET /api/v1/admin/campaigns/{uuid} */
    public function show(string $campaign): JsonResponse
    {
        return ApiResponse::success($this->campaigns->present($this->find($campaign), detail: true));
    }

    /** POST /api/v1/admin/campaigns */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $template = isset($data['template']) ? NotificationTemplate::query()->where('uuid', $data['template'])->whereNull('archived_at')->firstOrFail() : null;
        if ($template === null && (! isset($data['title_en']) || ! isset($data['body_en']))) {
            throw ValidationException::withMessages(['title_en' => __('validation.required', ['attribute' => 'title_en'])]);
        }
        $campaign = $this->campaigns->save(null, $data, $request->user(), $template);

        return ApiResponse::success($this->campaigns->present($campaign->refresh(), detail: true), __('campaigns.created'), 201);
    }

    /** PATCH /api/v1/admin/campaigns/{uuid} */
    public function update(Request $request, string $campaign): JsonResponse
    {
        $record = $this->campaigns->save($this->find($campaign), $this->validated($request, partial: true), $request->user());

        return ApiResponse::success($this->campaigns->present($record->refresh(), detail: true), __('campaigns.updated'));
    }

    /** POST /api/v1/admin/campaigns/{uuid}/send {scheduled_at?, reason} */
    public function send(Request $request, string $campaign): JsonResponse
    {
        $data = $request->validate([
            'scheduled_at' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $at = isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null;
        if ($at !== null && ($at->isPast() || $at->gt(now()->addDays(90)))) {
            throw ValidationException::withMessages(['scheduled_at' => __('campaigns.errors.schedule_past')]);
        }
        $record = $this->campaigns->send($this->find($campaign), $request->user(), $data['reason'], $at);

        return ApiResponse::success($this->campaigns->present($record->load(['creator', 'sender']), detail: true),
            __($record->status === CampaignStatus::Scheduled ? 'campaigns.scheduled' : 'campaigns.sent'));
    }

    /** POST /api/v1/admin/campaigns/{uuid}/cancel {reason} */
    public function cancel(Request $request, string $campaign): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $record = $this->campaigns->cancel($this->find($campaign), $data['reason'], $request->user());

        return ApiResponse::success($this->campaigns->present($record, detail: true), __('campaigns.cancelled'));
    }

    /** POST /api/v1/admin/campaigns/audience {audience, filters, users} — how many people a draft would reach. */
    public function audience(Request $request): JsonResponse
    {
        $data = $request->validate([
            'audience' => ['required', Rule::in(Campaigns::AUDIENCES)],
            'filters.verified_only' => ['sometimes', 'boolean'],
            'users' => ['sometimes', 'array', 'max:'.Campaigns::MAX_SELECTED],
            'users.*' => ['uuid'],
        ]);
        $ids = User::query()->whereIn('uuid', (array) ($data['users'] ?? []))->pluck('id')->all();

        return ApiResponse::success($this->campaigns->counts($data['audience'], (array) ($data['filters'] ?? []), $ids));
    }

    /** GET /api/v1/admin/campaigns/people?search=&role= — the people picker (masked contacts, active advocates and clients). */
    public function people(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['required', 'string', 'min:2', 'max:100'],
            'role' => ['nullable', Rule::in(['advocate', 'client'])],
        ]);
        $like = '%'.addcslashes($data['search'], '%_\\').'%';
        $audience = match ($data['role'] ?? null) {
            'advocate' => 'advocates',
            'client' => 'clients',
            default => 'all',
        };
        $people = $this->campaigns->audience($audience)->with('roles')
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like))
            ->orderBy('name')->limit(20)->get();

        return ApiResponse::success(['items' => $people->map(fn (User $u) => $this->person($u))->values()->all()]);
    }

    // Templates ---------------------------------------------------------------------------------------------------------------

    /** GET /api/v1/admin/notification-templates?archived= */
    public function templates(Request $request): JsonResponse
    {
        $request->validate(['archived' => ['nullable', 'boolean']]);
        $items = NotificationTemplate::query()
            ->when($request->boolean('archived'), fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('name')->limit(200)->get();

        return ApiResponse::success(['items' => $items->map(fn (NotificationTemplate $t) => $this->template($t))->values()->all()]);
    }

    /** POST /api/v1/admin/notification-templates */
    public function storeTemplate(Request $request): JsonResponse
    {
        $template = $this->campaigns->saveTemplate(null, $this->validatedTemplate($request), $request->user());

        return ApiResponse::success($this->template($template), __('campaigns.template_saved'), 201);
    }

    /** PATCH /api/v1/admin/notification-templates/{uuid} */
    public function updateTemplate(Request $request, string $template): JsonResponse
    {
        $record = NotificationTemplate::query()->where('uuid', $template)->firstOrFail();
        $record = $this->campaigns->saveTemplate($record, $this->validatedTemplate($request, partial: true), $request->user());

        return ApiResponse::success($this->template($record), __('campaigns.template_saved'));
    }

    /** POST /api/v1/admin/notification-templates/{uuid}/archive */
    public function archiveTemplate(Request $request, string $template): JsonResponse
    {
        $record = NotificationTemplate::query()->where('uuid', $template)->firstOrFail();

        return ApiResponse::success($this->template($this->campaigns->archiveTemplate($record, $request->user())), __('campaigns.template_archived'));
    }

    private function find(string $uuid): NotificationCampaign
    {
        return NotificationCampaign::query()->with(['creator', 'sender', 'template'])->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'nullable';

        return $request->validate([
            'template' => [$partial ? 'prohibited' : 'nullable', 'uuid'],
            'title_en' => [$req, 'string', 'min:3', 'max:150'],
            'title_hi' => ['sometimes', 'nullable', 'string', 'max:150'],
            'body_en' => [$req, 'string', 'min:3', 'max:1000'],
            'body_hi' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'audience' => [$partial ? 'sometimes' : 'required', Rule::in(Campaigns::AUDIENCES)],
            'filters' => ['sometimes', 'nullable', 'array:verified_only'],
            'filters.verified_only' => ['sometimes', 'boolean'],
            'channels' => ['sometimes', 'array'],
            'channels.*' => [Rule::in(Campaigns::CHANNELS)],
            'emergency' => ['sometimes', 'boolean'],
            'users' => ['sometimes', 'array', 'max:'.Campaigns::MAX_SELECTED],
            'users.*' => ['uuid'],
        ]);
    }

    /** @return array<string, mixed> */
    private function validatedTemplate(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'min:3', 'max:120'],
            'title_en' => [$req, 'string', 'min:3', 'max:150'],
            'title_hi' => ['sometimes', 'nullable', 'string', 'max:150'],
            'body_en' => [$req, 'string', 'min:3', 'max:1000'],
            'body_hi' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
    }

    /** @return array<string, mixed> */
    private function template(NotificationTemplate $t): array
    {
        return [
            'uuid' => $t->uuid, 'name' => $t->name, 'title_en' => $t->title_en, 'title_hi' => $t->title_hi,
            'body_en' => $t->body_en, 'body_hi' => $t->body_hi, 'archived' => $t->archived_at !== null,
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function person(User $u): array
    {
        $roles = $u->getRoleNames()->intersect([PlatformRole::Advocate->value, PlatformRole::Client->value])->values()->all();

        return [
            'uuid' => $u->uuid, 'name' => $u->name, 'roles' => $roles,
            'email' => AdminSearch::maskEmail($u->email), 'phone' => AdminSearch::maskPhone($u->phone),
        ];
    }
}
