<?php

namespace App\Services\Messaging;

use App\Enums\ConnectionStatus;
use App\Enums\MembershipStatus;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Enums\PlatformRole;
use App\Models\AdvocateConnection;
use App\Models\Client;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Practice\ClientPortalAccess;
use App\Services\Practice\PracticeAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who may start a conversation with whom (Phase 14, docs/MESSAGING_AND_COMMUNITY.md):
 *
 * - advocate ↔ client: the client has a portal account and is in a practice the advocate can see
 *   (PracticeAccess::clients, so a member sees only clients of their own cases);
 * - advocate ↔ advocate: an accepted connection (Phase 13) or an active chamber both belong to
 *   (covers a chamber head and their juniors);
 * - never client ↔ client, never the Super Admin, never anyone who blocked the other.
 */
class Contacts
{
    /** @var array<string, bool> */
    private array $memo = [];

    /** The request the memo belongs to (services can outlive a request, e.g. inside a reused controller). */
    private ?int $memoRequest = null;

    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ClientPortalAccess $portal,
    ) {}

    public function isAdvocate(User $user): bool
    {
        return $user->hasRole(PlatformRole::Advocate->value);
    }

    public function isClient(User $user): bool
    {
        return $user->hasRole(PlatformRole::Client->value);
    }

    public function blocked(User $a, User $b): bool
    {
        return UserBlock::query()
            ->where(fn ($q) => $q->where('blocker_id', $a->id)->where('blocked_id', $b->id))
            ->orWhere(fn ($q) => $q->where('blocker_id', $b->id)->where('blocked_id', $a->id))
            ->exists();
    }

    public function canMessage(User $me, User $other): bool
    {
        if ($me->id === $other->id || ! $me->isActive() || ! $other->isActive() || $this->blocked($me, $other)) {
            return false;
        }

        return $this->related($me, $other);
    }

    /** The relationship alone (no block or status check): also decides "my contacts" for presence. */
    public function related(User $me, User $other): bool
    {
        $key = min($me->id, $other->id).':'.max($me->id, $other->id);
        $request = spl_object_id(request());
        if ($this->memoRequest !== $request) {
            $this->memo = [];
            $this->memoRequest = $request;
        }
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $meAdvocate = $this->isAdvocate($me);
        $otherAdvocate = $this->isAdvocate($other);

        $result = match (true) {
            $meAdvocate && $otherAdvocate => $this->connected($me, $other) || $this->shareChamber($me, $other),
            $meAdvocate && $this->isClient($other) => $this->advocateSeesClientUser($me, $other),
            $otherAdvocate && $this->isClient($me) => $this->advocateSeesClientUser($other, $me),
            default => false,
        };

        return $this->memo[$key] = $result;
    }

    public function connected(User $a, User $b): bool
    {
        return AdvocateConnection::query()
            ->where('pair_key', AdvocateConnection::pairKey($a->id, $b->id))
            ->where('status', ConnectionStatus::Accepted->value)
            ->exists();
    }

    public function shareChamber(User $a, User $b): bool
    {
        return DB::table('organization_user as mine')
            ->join('organization_user as theirs', 'theirs.organization_id', '=', 'mine.organization_id')
            ->join('organizations', 'organizations.id', '=', 'mine.organization_id')
            ->where('mine.user_id', $a->id)->where('mine.status', MembershipStatus::Active->value)
            ->where('theirs.user_id', $b->id)->where('theirs.status', MembershipStatus::Active->value)
            ->where('organizations.type', OrganizationType::Chamber->value)
            ->where('organizations.status', OrganizationStatus::Active->value)
            ->exists();
    }

    /** Whether one of the advocate's practices shows a client record linked to this portal account. */
    public function advocateSeesClientUser(User $advocate, User $clientUser): bool
    {
        foreach ($this->practice->activeMemberships($advocate)->get() as $organization) {
            $context = $this->practice->contextFor($advocate, $organization);
            if ($this->practice->clients($context)->where('clients.user_id', $clientUser->id)->whereNull('clients.archived_at')->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * People the user may start a conversation with, with how they are related.
     *
     * @return Collection<int, array{user: User, relation: string}>
     */
    public function list(User $me, ?string $search = null, int $limit = 50): Collection
    {
        $found = collect();

        if ($this->isAdvocate($me)) {
            foreach ($this->practice->activeMemberships($me)->get() as $organization) {
                $context = $this->practice->contextFor($me, $organization);
                $ids = $this->practice->clients($context)->whereNotNull('clients.user_id')->whereNull('clients.archived_at')->pluck('clients.user_id');
                $ids->each(fn ($id) => $found->put($id, $found->get($id, 'client')));
            }

            AdvocateConnection::query()->where('status', ConnectionStatus::Accepted->value)
                ->where(fn ($q) => $q->where('requester_id', $me->id)->orWhere('addressee_id', $me->id))
                ->get()->each(fn (AdvocateConnection $c) => $found->put($c->otherId($me->id), 'connection'));

            DB::table('organization_user as mine')
                ->join('organization_user as theirs', 'theirs.organization_id', '=', 'mine.organization_id')
                ->join('organizations', 'organizations.id', '=', 'mine.organization_id')
                ->where('mine.user_id', $me->id)->where('mine.status', MembershipStatus::Active->value)
                ->where('theirs.status', MembershipStatus::Active->value)->where('theirs.user_id', '!=', $me->id)
                ->where('organizations.type', OrganizationType::Chamber->value)
                ->where('organizations.status', OrganizationStatus::Active->value)
                ->pluck('theirs.user_id')->each(fn ($id) => $found->put($id, 'chamber'));
        } elseif ($this->isClient($me)) {
            $cases = $this->portal->cases($me)->get(['cases.id', 'cases.advocate_id']);
            $cases->pluck('advocate_id')->filter()->each(fn ($id) => $found->put($id, 'advocate'));
            DB::table('case_members')->whereIn('case_id', $cases->pluck('id'))->pluck('user_id')
                ->each(fn ($id) => $found->put($id, 'advocate'));
        }

        $found->forget($me->id);
        if ($found->isEmpty()) {
            return collect();
        }

        $blocked = UserBlock::query()->where('blocker_id', $me->id)->pluck('blocked_id')
            ->merge(UserBlock::query()->where('blocked_id', $me->id)->pluck('blocker_id'));

        return User::query()
            ->whereIn('id', $found->keys()->diff($blocked))
            ->where('status', 'active')
            ->when($search !== null && trim($search) !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->orderBy('name')->limit($limit)->get()
            ->map(fn (User $user) => ['user' => $user, 'relation' => (string) $found->get($user->id)]);
    }

    /** Client records are matched by account; kept here for the case thread's participants. */
    public static function clientUserIds(iterable $clientIds): Collection
    {
        return Client::query()->whereIn('id', collect($clientIds))->whereNull('archived_at')->whereNotNull('user_id')->pluck('user_id');
    }
}
