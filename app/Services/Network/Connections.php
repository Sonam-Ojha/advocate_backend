<?php

namespace App\Services\Network;

use App\Enums\ConnectionStatus;
use App\Models\AdvocateConnection;
use App\Models\AdvocateNetworkProfile;
use App\Models\User;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Connections between advocates (Phase 13). A pair of advocates shares one
 * row (unique `pair_key`), so two requests can never exist side by side and a
 * repeated request changes nothing. Requests are limited per day, and a
 * rejected request cannot be sent again for a while.
 */
class Connections
{
    public function __construct(private readonly NetworkNotices $notices) {}

    public function between(int $a, int $b): ?AdvocateConnection
    {
        return AdvocateConnection::query()->where('pair_key', AdvocateConnection::pairKey($a, $b))->first();
    }

    /** none | pending_sent | pending_received | connected (as seen by $viewerId). */
    public function state(int $viewerId, int $otherId): string
    {
        return $this->summary($viewerId, $otherId)['state'];
    }

    /** @return array{state: string, uuid: ?string} */
    public function summary(int $viewerId, int $otherId): array
    {
        $row = $viewerId === $otherId ? null : $this->between($viewerId, $otherId);

        return match (true) {
            $row === null => ['state' => $viewerId === $otherId ? 'self' : 'none', 'uuid' => null],
            $row->status === ConnectionStatus::Accepted => ['state' => 'connected', 'uuid' => $row->uuid],
            $row->status === ConnectionStatus::Pending => [
                'state' => $row->requester_id === $viewerId ? 'pending_sent' : 'pending_received', 'uuid' => $row->uuid,
            ],
            default => ['state' => 'none', 'uuid' => null],
        };
    }

    public function areConnected(int $a, int $b): bool
    {
        return $this->between($a, $b)?->status === ConnectionStatus::Accepted;
    }

    /** @return Builder<AdvocateConnection> */
    public function accepted(User $user): Builder
    {
        return AdvocateConnection::query()->where('status', ConnectionStatus::Accepted->value)
            ->where(fn (Builder $q) => $q->where('requester_id', $user->id)->orWhere('addressee_id', $user->id));
    }

    /** @return Builder<AdvocateConnection> */
    public function received(User $user): Builder
    {
        return AdvocateConnection::query()->where('status', ConnectionStatus::Pending->value)->where('addressee_id', $user->id);
    }

    /** @return Builder<AdvocateConnection> */
    public function sent(User $user): Builder
    {
        return AdvocateConnection::query()->where('status', ConnectionStatus::Pending->value)->where('requester_id', $user->id);
    }

    /** @return array{connections: int, received: int, sent: int} */
    public function counts(User $user): array
    {
        return [
            'connections' => $this->accepted($user)->count(),
            'received' => $this->received($user)->count(),
            'sent' => $this->sent($user)->count(),
        ];
    }

    /** @return array{0: AdvocateConnection, 1: bool} the row and whether a new request was made */
    public function request(User $from, User $to, ?string $message): array
    {
        if ($from->id === $to->id) {
            ApiAbort::with(__('network.errors.connect_self'), 'connection_self', 422);
        }
        $listed = AdvocateNetworkProfile::query()->where('user_id', $to->id)->where('is_listed', true)->exists();
        $existing = $this->between($from->id, $to->id);
        // An unlisted advocate cannot be approached; whether they exist is not revealed.
        if (! $listed && $existing === null) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }

        $limit = (int) config('legalworkspace.network.daily_requests', 30);
        $today = AdvocateConnection::query()->where('requester_id', $from->id)
            ->where('requested_at', '>=', CarbonImmutable::now()->subDay())->count();
        if ($today >= $limit) {
            ApiAbort::with(__('network.errors.request_limit', ['count' => $limit]), 'connection_request_limit', 429);
        }

        try {
            $result = DB::transaction(function () use ($from, $to, $message) {
                $row = AdvocateConnection::query()->where('pair_key', AdvocateConnection::pairKey($from->id, $to->id))->lockForUpdate()->first();
                if ($row !== null) {
                    if ($row->status === ConnectionStatus::Accepted) {
                        ApiAbort::with(__('network.errors.already_connected'), 'already_connected', 409);
                    }
                    if ($row->status === ConnectionStatus::Pending) {
                        // The same request again changes nothing; a request the other way waits for this advocate's answer.
                        if ($row->requester_id === $from->id) {
                            return [$row, false];
                        }
                        ApiAbort::with(__('network.errors.request_waiting'), 'connection_request_waiting', 409);
                    }
                    $days = (int) config('legalworkspace.network.rerequest_days', 30);
                    if ($row->status === ConnectionStatus::Rejected && $row->requester_id === $from->id
                        && $row->responded_at !== null && $row->responded_at->greaterThan(CarbonImmutable::now()->subDays($days))) {
                        ApiAbort::with(__('network.errors.request_cooldown', ['days' => $days]), 'connection_request_cooldown', 409);
                    }
                }
                $row ??= new AdvocateConnection;
                $row->forceFill([
                    'pair_key' => AdvocateConnection::pairKey($from->id, $to->id),
                    'requester_id' => $from->id,
                    'addressee_id' => $to->id,
                    'status' => ConnectionStatus::Pending,
                    'message' => $message !== null && trim($message) !== '' ? trim($message) : null,
                    'requested_at' => now(),
                    'responded_at' => null,
                    'ended_by' => null,
                ])->save();

                return [$row, true];
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests at the same moment: the first one stands.
            return [$this->between($from->id, $to->id), false];
        }

        if ($result[1]) {
            $this->notices->connectionRequested($result[0], $from, $to);
        }

        return $result;
    }

    public function accept(User $user, string $uuid): AdvocateConnection
    {
        $row = $this->answer($user, $uuid, ConnectionStatus::Accepted);
        $this->notices->connectionAccepted($row, $user, $row->requester);

        return $row;
    }

    public function reject(User $user, string $uuid): AdvocateConnection
    {
        return $this->answer($user, $uuid, ConnectionStatus::Rejected);
    }

    /** The requester takes a pending request back, or either side ends a connection. */
    public function end(User $user, string $uuid): AdvocateConnection
    {
        return DB::transaction(function () use ($user, $uuid) {
            $row = $this->mine($user, $uuid)->lockForUpdate()->firstOrFail();
            $to = match (true) {
                $row->status === ConnectionStatus::Accepted => ConnectionStatus::Removed,
                $row->status === ConnectionStatus::Pending && $row->requester_id === $user->id => ConnectionStatus::Cancelled,
                default => null,
            };
            if ($to === null) {
                ApiAbort::with(__('network.errors.connection_not_open'), 'connection_not_open', 409);
            }
            $row->forceFill(['status' => $to, 'responded_at' => now(), 'ended_by' => $user->id])->save();

            return $row;
        });
    }

    /** @return Builder<AdvocateConnection> */
    private function mine(User $user, string $uuid): Builder
    {
        return AdvocateConnection::query()->where('uuid', $uuid)
            ->where(fn (Builder $q) => $q->where('requester_id', $user->id)->orWhere('addressee_id', $user->id));
    }

    private function answer(User $user, string $uuid, ConnectionStatus $status): AdvocateConnection
    {
        return DB::transaction(function () use ($user, $uuid, $status) {
            // Only the advocate who was asked may answer; for anyone else the request does not exist.
            $row = AdvocateConnection::query()->where('uuid', $uuid)->where('addressee_id', $user->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== ConnectionStatus::Pending) {
                ApiAbort::with(__('network.errors.connection_not_open'), 'connection_not_open', 409);
            }
            $row->forceFill(['status' => $status, 'responded_at' => now()])->save();

            return $row->load('requester');
        });
    }
}
