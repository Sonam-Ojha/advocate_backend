<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AnnouncementPriority;
use App\Enums\AnnouncementStatus;
use App\Enums\AnnouncementType;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\SubscriptionPlan;
use App\Services\Admin\AdminAudit;
use App\Services\Announcements\AnnouncementAudience;
use App\Services\Announcements\AnnouncementPayloads;
use App\Services\Announcements\Announcements;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Announcements in the Super Admin console (Phase 16, group C): list, create, edit, preview (what a user gets, per language),
 * publish (a future start = scheduled), archive, delete drafts, statistics. Every change is in the admin audit log.
 */
class AnnouncementAdminController extends Controller
{
    private const AUDITED = ['type', 'priority', 'status', 'title_en', 'audience_roles', 'audience_plans', 'verified_only',
        'starts_at', 'ends_at', 'requires_acknowledgement', 'dismissible', 'notify', 'placement', 'link_url'];

    public function __construct(
        private readonly Announcements $announcements,
        private readonly AnnouncementPayloads $payloads,
        private readonly AnnouncementAudience $audience,
        private readonly AdminAudit $audit,
    ) {}

    /** GET /api/v1/admin/announcements — filters: status, state, type, priority, search. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(AnnouncementStatus::values())],
            'state' => ['nullable', Rule::in(['draft', 'scheduled', 'active', 'ended', 'archived'])],
            'type' => ['nullable', Rule::in(AnnouncementType::values())],
            'priority' => ['nullable', Rule::in(AnnouncementPriority::values())],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $now = now();
        $query = Announcement::query()->with(['creator', 'publisher'])
            ->when($data['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            ->when($data['type'] ?? null, fn (Builder $q, $v) => $q->where('type', $v))
            ->when($data['priority'] ?? null, fn (Builder $q, $v) => $q->where('priority', $v))
            ->when(trim((string) ($data['search'] ?? '')) !== '', fn (Builder $q) => Like::any($q, ['title_en', 'title_hi'], trim((string) $data['search'])));
        match ($data['state'] ?? null) {
            'draft' => $query->where('status', AnnouncementStatus::Draft->value),
            'archived' => $query->where('status', AnnouncementStatus::Archived->value),
            'scheduled' => $query->where('status', AnnouncementStatus::Published->value)->where('starts_at', '>', $now),
            'ended' => $query->where('status', AnnouncementStatus::Published->value)->where('ends_at', '<=', $now),
            'active' => $query->where('status', AnnouncementStatus::Published->value)
                ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now)),
            default => null,
        };
        $page = $query->orderByDesc('id')->paginate(Paginated::perPage($request));
        $plans = $this->plans(collect($page->items())->flatMap(fn (Announcement $a) => (array) ($a->audience_plans ?? []))->all());

        return ApiResponse::success([
            ...Paginated::make($page, fn (Announcement $a) => $this->payloads->forAdmin($a, $plans)),
            'options' => $this->options(),
        ]);
    }

    /** POST /api/v1/admin/announcements — a new draft. */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $announcement = $this->announcements->create($data, $request->user());
        $this->audit->record('announcements.create', 'announcements', ['type' => 'announcement', 'uuid' => $announcement->uuid],
            null, $this->snapshot($announcement));

        return ApiResponse::success($this->detail($announcement), __('announcements.messages.saved'), 201);
    }

    /** GET /api/v1/admin/announcements/{announcement} */
    public function show(string $announcement): JsonResponse
    {
        $announcement = $this->find($announcement);

        return ApiResponse::success([...$this->detail($announcement), 'stats' => $this->announcements->stats($announcement)]);
    }

    /** PATCH /api/v1/admin/announcements/{announcement} — drafts and published ones (archived ones are final). */
    public function update(Request $request, string $announcement): JsonResponse
    {
        $announcement = $this->find($announcement);
        if ($announcement->status === AnnouncementStatus::Archived) {
            return ApiResponse::error(__('announcements.errors.archived'), 'announcement_archived', 409);
        }
        $data = $this->validated($request, $announcement);
        $before = $this->snapshot($announcement);
        $this->announcements->update($announcement, $data, $request->user());
        $this->audit->record('announcements.update', 'announcements', ['type' => 'announcement', 'uuid' => $announcement->uuid],
            $before, $this->snapshot($announcement));

        return ApiResponse::success($this->detail($announcement), __('announcements.messages.saved'));
    }

    /** GET /api/v1/admin/announcements/{announcement}/preview — the user payload in English and Hindi, and the audience size. */
    public function preview(string $announcement): JsonResponse
    {
        $announcement = $this->find($announcement);

        return ApiResponse::success([
            'state' => $this->announcements->state($announcement),
            'locales' => [
                'en' => $this->payloads->forUser($announcement, null, 'en'),
                'hi' => $this->payloads->forUser($announcement, null, 'hi'),
            ],
            'audience_estimate' => $this->audience->query($announcement)->count(),
        ]);
    }

    /** POST /api/v1/admin/announcements/{announcement}/publish */
    public function publish(Request $request, string $announcement): JsonResponse
    {
        $announcement = $this->find($announcement);
        if ($announcement->status !== AnnouncementStatus::Draft) {
            return ApiResponse::error(__('announcements.errors.not_draft'), 'announcement_not_draft', 409);
        }
        if ($announcement->ends_at !== null && $announcement->ends_at->isPast()) {
            return ApiResponse::error(__('announcements.errors.ended'), 'announcement_ended', 422);
        }
        $before = $this->snapshot($announcement);
        $this->announcements->publish($announcement, $request->user());
        $this->audit->record('announcements.publish', 'announcements', ['type' => 'announcement', 'uuid' => $announcement->uuid],
            $before, [...$this->snapshot($announcement), 'audience_estimate' => $this->audience->query($announcement)->count()]);

        return ApiResponse::success($this->detail($announcement), __('announcements.messages.published'));
    }

    /** POST /api/v1/admin/announcements/{announcement}/archive {reason?} */
    public function archive(Request $request, string $announcement): JsonResponse
    {
        $announcement = $this->find($announcement);
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:3', 'max:1000']]);
        if ($announcement->status === AnnouncementStatus::Archived) {
            return ApiResponse::error(__('announcements.errors.archived'), 'announcement_archived', 409);
        }
        $before = $this->snapshot($announcement);
        $this->announcements->archive($announcement, $request->user());
        $this->audit->record('announcements.archive', 'announcements', ['type' => 'announcement', 'uuid' => $announcement->uuid],
            $before, $this->snapshot($announcement), $data['reason'] ?? null);

        return ApiResponse::success($this->detail($announcement), __('announcements.messages.archived'));
    }

    /** DELETE /api/v1/admin/announcements/{announcement} — drafts only (published ones are archived instead). */
    public function destroy(string $announcement): JsonResponse
    {
        $announcement = $this->find($announcement);
        if ($announcement->status !== AnnouncementStatus::Draft) {
            return ApiResponse::error(__('announcements.errors.not_draft'), 'announcement_not_draft', 409);
        }
        $before = $this->snapshot($announcement);
        $uuid = $announcement->uuid;
        $this->announcements->delete($announcement);
        $this->audit->record('announcements.delete', 'announcements', ['type' => 'announcement', 'uuid' => $uuid], $before, null);

        return ApiResponse::success(null, __('announcements.messages.deleted'));
    }

    /** GET /api/v1/admin/announcements/{announcement}/stats — audience estimate, seen, acknowledged, dismissed. */
    public function stats(string $announcement): JsonResponse
    {
        return ApiResponse::success($this->announcements->stats($this->find($announcement)));
    }

    private function find(string $uuid): Announcement
    {
        return Announcement::query()->with(['creator', 'publisher'])->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function detail(Announcement $announcement): array
    {
        $announcement->loadMissing(['creator', 'publisher']);

        return $this->payloads->forAdmin($announcement, $this->plans((array) ($announcement->audience_plans ?? [])));
    }

    /**
     * @param  array<int, string>  $uuids
     * @return array<string, SubscriptionPlan>
     */
    private function plans(array $uuids): array
    {
        $uuids = array_values(array_unique($uuids));

        return $uuids === [] ? [] : SubscriptionPlan::query()->whereIn('uuid', $uuids)->get()->keyBy('uuid')->all();
    }

    /** @return array<string, mixed> */
    private function snapshot(Announcement $a): array
    {
        $out = [];
        foreach (self::AUDITED as $key) {
            $value = $a->{$key};
            $out[$key] = $value instanceof \BackedEnum ? $value->value : ($value instanceof Carbon ? $value->toIso8601String() : $value);
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    private function options(): array
    {
        return [
            'types' => AnnouncementType::values(),
            'priorities' => AnnouncementPriority::values(),
            'statuses' => AnnouncementStatus::values(),
            'roles' => AnnouncementAudience::ROLES,
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Announcement $current): array
    {
        $required = $current === null ? 'required' : 'sometimes';
        $config = config('legalworkspace.content.announcements');
        $data = $request->validate([
            'type' => [$required, Rule::in(AnnouncementType::values())],
            'priority' => ['sometimes', Rule::in(AnnouncementPriority::values())],
            'title_en' => [$required, 'string', 'min:3', 'max:'.(int) $config['max_title']],
            'title_hi' => ['sometimes', 'nullable', 'string', 'max:'.(int) $config['max_title']],
            'body_en' => [$required, 'string', 'min:3', 'max:'.(int) $config['max_body']],
            'body_hi' => ['sometimes', 'nullable', 'string', 'max:'.(int) $config['max_body']],
            'audience_roles' => [$required, 'array', 'min:1'],
            'audience_roles.*' => ['string', 'distinct', Rule::in(AnnouncementAudience::ROLES)],
            'audience_plans' => ['sometimes', 'nullable', 'array', 'max:50'],
            'audience_plans.*' => ['uuid', 'distinct', Rule::exists('subscription_plans', 'uuid')],
            'verified_only' => ['sometimes', 'boolean'],
            'requires_acknowledgement' => ['sometimes', 'boolean'],
            'dismissible' => ['sometimes', 'boolean'],
            'notify' => ['sometimes', 'boolean'],
            // Phase 18: placement and an optional https link (labels en + hi).
            'placement' => ['sometimes', Rule::in(['card', 'banner', 'popup'])],
            'link_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https'],
            'link_label_en' => ['sometimes', 'nullable', 'string', 'max:60'],
            'link_label_hi' => ['sometimes', 'nullable', 'string', 'max:60'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $link = array_key_exists('link_url', $data) ? $data['link_url'] : $current?->link_url;
        $label = array_key_exists('link_label_en', $data) ? $data['link_label_en'] : $current?->link_label_en;
        if (filled($link) && ! filled($label)) {
            throw ValidationException::withMessages(['link_label_en' => [__('validation.required', ['attribute' => 'link_label_en'])]]);
        }
        $starts = array_key_exists('starts_at', $data) ? $data['starts_at'] : $current?->starts_at;
        $ends = array_key_exists('ends_at', $data) ? $data['ends_at'] : $current?->ends_at;
        if ($starts !== null && $ends !== null && Carbon::parse($ends)->lessThanOrEqualTo(Carbon::parse($starts))) {
            throw ValidationException::withMessages(['ends_at' => [__('announcements.errors.ends_before_start')]]);
        }

        return $data;
    }
}
