<?php

namespace App\Services\Platform;

use App\Enums\FeatureRequestStatus;
use App\Enums\PlatformRole;
use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\FeedbackItem;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The feature board (Phase 18, docs/PHASE_18_PLAN.md D7; docs/FEATURE_BOARD.md): the only writer of `feature_requests` and
 * `feature_votes`. Advocates and clients see the visible items meant for their role and vote once per item (the unique index makes
 * a double click harmless). Admins create items (or promote a feedback item), change status and merge duplicates: votes move to the
 * target without counting anyone twice. `votes_count` is always recounted from the votes, never incremented.
 */
class FeatureBoard
{
    public const AUDIENCES = ['advocates', 'clients', 'both'];

    public function __construct(private readonly AdminAudit $audit) {}

    /** @return Builder<FeatureRequest> visible items for this person's role */
    public function visibleTo(User $user): Builder
    {
        $audience = $user->hasRole(PlatformRole::Client->value) && ! $user->hasRole(PlatformRole::Advocate->value) ? 'clients' : 'advocates';

        return FeatureRequest::query()
            ->whereNotIn('status', [FeatureRequestStatus::Merged->value, FeatureRequestStatus::Declined->value])
            ->whereIn('audience', [$audience, 'both']);
    }

    public function findVisible(User $user, string $uuid): FeatureRequest
    {
        return $this->visibleTo($user)->where('uuid', $uuid)->firstOrFail();
    }

    public function vote(User $user, FeatureRequest $request): FeatureRequest
    {
        if (! $request->status->votable()) {
            ApiAbort::with(__('feature_board.errors.not_votable'), 'not_votable', 422);
        }
        try {
            FeatureVote::query()->firstOrCreate(['feature_request_id' => $request->id, 'user_id' => $user->id]);
        } catch (UniqueConstraintViolationException) {
            // A parallel click already voted.
        }

        return $this->recount($request);
    }

    public function unvote(User $user, FeatureRequest $request): FeatureRequest
    {
        FeatureVote::query()->where('feature_request_id', $request->id)->where('user_id', $user->id)->delete();

        return $this->recount($request);
    }

    /** @return list<int> ids of the given items this person voted for */
    public function votedIds(User $user, array $ids): array
    {
        return FeatureVote::query()->where('user_id', $user->id)->whereIn('feature_request_id', $ids)
            ->pluck('feature_request_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $actor, ?FeedbackItem $source = null): FeatureRequest
    {
        $request = FeatureRequest::query()->create([
            ...$this->fields($data),
            'status' => FeatureRequestStatus::Open,
            'source_feedback_id' => $source?->id,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
        $this->audit->record($source ? 'feature_board.promoted' : 'feature_board.created', 'feature_board',
            ['type' => 'feature_request', 'uuid' => $request->uuid], null, $this->snapshot($request), $data['reason'] ?? null, actor: $actor);

        return $request;
    }

    /** @param  array<string, mixed>  $data */
    public function update(FeatureRequest $request, array $data, User $actor): FeatureRequest
    {
        $before = $this->snapshot($request);
        $request->forceFill([...$this->fields($data, partial: true), 'updated_by' => $actor->id])->save();
        $this->audit->record('feature_board.updated', 'feature_board', ['type' => 'feature_request', 'uuid' => $request->uuid],
            $before, $this->snapshot($request), $data['reason'] ?? null, actor: $actor);

        return $request;
    }

    public function setStatus(FeatureRequest $request, FeatureRequestStatus $status, string $reason, User $actor): FeatureRequest
    {
        if ($status === FeatureRequestStatus::Merged || $request->status === FeatureRequestStatus::Merged) {
            ApiAbort::with(__('feature_board.errors.use_merge'), 'use_merge', 422);
        }
        $before = $this->snapshot($request);
        $request->forceFill([
            'status' => $status,
            'released_at' => $status === FeatureRequestStatus::Released ? ($request->released_at ?? now()) : null,
            'coming_soon' => $status === FeatureRequestStatus::Released || $status === FeatureRequestStatus::Declined ? false : $request->coming_soon,
            'updated_by' => $actor->id,
        ])->save();
        $this->audit->record('feature_board.status', 'feature_board', ['type' => 'feature_request', 'uuid' => $request->uuid],
            $before, $this->snapshot($request), $reason, actor: $actor);

        return $request;
    }

    /** Moves the votes of $source to $target (people who voted for both count once) and hides $source. */
    public function merge(FeatureRequest $source, FeatureRequest $target, string $reason, User $actor): FeatureRequest
    {
        if ($source->is($target) || $source->status === FeatureRequestStatus::Merged || $target->status === FeatureRequestStatus::Merged) {
            ApiAbort::with(__('feature_board.errors.merge_invalid'), 'merge_invalid', 422);
        }

        $previous = $source->status->value;
        DB::transaction(function () use ($source, $target, $reason, $actor, $previous) {
            $already = FeatureVote::query()->where('feature_request_id', $target->id)->pluck('user_id')->all();
            FeatureVote::query()->where('feature_request_id', $source->id)->whereIn('user_id', $already)->delete();
            FeatureVote::query()->where('feature_request_id', $source->id)->update(['feature_request_id' => $target->id, 'updated_at' => now()]);
            $source->forceFill(['status' => FeatureRequestStatus::Merged, 'merged_into_id' => $target->id, 'coming_soon' => false, 'updated_by' => $actor->id])->save();
            $this->recount($source);
            $this->recount($target);
            $this->audit->record('feature_board.merged', 'feature_board', ['type' => 'feature_request', 'uuid' => $source->uuid],
                ['status' => $previous], ['status' => 'merged', 'merged_into' => $target->uuid], $reason, actor: $actor);
        });

        return $target->refresh();
    }

    public function recount(FeatureRequest $request): FeatureRequest
    {
        $request->forceFill(['votes_count' => FeatureVote::query()->where('feature_request_id', $request->id)->count()])->saveQuietly();

        return $request;
    }

    /** @return array<string, mixed> */
    public function present(FeatureRequest $request, bool $voted = false, bool $admin = false): array
    {
        $out = [
            'uuid' => $request->uuid,
            'title' => $request->localizedTitle(),
            'description' => $request->localizedDescription(),
            'status' => $request->status->value,
            'coming_soon' => $request->coming_soon,
            'expected' => $request->expected,
            'votes' => $request->votes_count,
            'voted' => $voted,
            'votable' => $request->status->votable(),
            'released_at' => $request->released_at?->toIso8601String(),
        ];
        if ($admin) {
            $out += [
                'title_en' => $request->title_en,
                'title_hi' => $request->title_hi,
                'description_en' => $request->description_en,
                'description_hi' => $request->description_hi,
                'audience' => $request->audience,
                'merged_into' => $request->mergedInto?->uuid,
                'source_feedback' => $request->sourceFeedback === null ? null : ['uuid' => $request->sourceFeedback->uuid, 'title' => $request->sourceFeedback->title],
                'created_at' => $request->created_at?->toIso8601String(),
                'updated_at' => $request->updated_at?->toIso8601String(),
            ];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data */
    private function fields(array $data, bool $partial = false): array
    {
        $keys = ['title_en', 'title_hi', 'description_en', 'description_hi', 'audience', 'coming_soon', 'expected'];
        $out = [];
        foreach ($keys as $key) {
            if (! $partial || array_key_exists($key, $data)) {
                $out[$key] = $data[$key] ?? ($key === 'audience' ? 'both' : ($key === 'coming_soon' ? false : null));
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function snapshot(FeatureRequest $request): array
    {
        return [
            'title_en' => $request->title_en, 'status' => $request->status->value, 'audience' => $request->audience,
            'coming_soon' => $request->coming_soon, 'expected' => $request->expected,
        ];
    }
}
