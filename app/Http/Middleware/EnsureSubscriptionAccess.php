<?php

namespace App\Http\Middleware;

use App\Enums\AiConversationKind;
use App\Enums\MembershipRole;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Models\AiConversation;
use App\Models\Organization;
use App\Models\User;
use App\Services\Billing\AccessState;
use App\Services\Billing\PlanLimits;
use App\Services\Billing\SubscriptionAccess;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Subscription enforcement at the API (Phase 11), on every advocate and AI
 * endpoint. The UI only mirrors this.
 *
 *  - Read-only mode (trial or subscription and grace ended, or no
 *    subscription): every request that is not GET / HEAD / OPTIONS is
 *    refused with 402 `subscription_read_only`. Viewing cases, hearings,
 *    clients, documents (including downloads) and old AI conversations
 *    keeps working, and so does the data export (a billing endpoint).
 *  - Full access: a write that needs a premium feature the plan does not
 *    include is refused with 402 `feature_not_in_plan`, and a new case or
 *    client beyond the plan's limit with 402 `plan_limit_reached`.
 *
 * Chamber and practice permissions are checked afterwards by the
 * controllers exactly as before: this middleware only ever refuses, it
 * never grants anything. Clients and the Super Admin have no subscription
 * and pass through. Hearing reminders are sent by the scheduler and are
 * not affected.
 */
class EnsureSubscriptionAccess
{
    /** Writes that stay possible in read-only mode: they only end the advocate's own membership or decline an invitation. */
    private const READ_ONLY_ALLOWED = [
        'chambers.leave', 'chamber-invitations.reject',
        // Phase 13: declining or ending something that involves another advocate must never wait for a payment.
        'network.connections.reject', 'network.connections.destroy', 'referrals.reject', 'referrals.withdraw',
        // Phase 14: reading, privacy and safety in chat never wait for a payment.
        'chat.conversations.read', 'chat.conversations.delivered', 'chat.conversations.typing', 'chat.conversations.settings',
        'chat.heartbeat', 'chat.settings.update', 'chat.blocks.store', 'chat.blocks.destroy', 'chat.groups.leave',
        'chat.invitations.answer', 'reports.store',
    ];

    /** Route name (without "api.v1.") → premium feature(s) the write needs. */
    private const FEATURES = [
        'ai.conversations.store' => PlanFeature::AiAssistant,
        'ai.conversations.messages.store' => PlanFeature::AiAssistant,
        'chambers.store' => PlanFeature::Chambers,
        'chambers.invitations.store' => PlanFeature::Chambers,
        // Phase 13. Editing one's own network profile and answering "no" need no feature.
        'network.connections.store' => PlanFeature::Networking,
        'network.connections.accept' => PlanFeature::Networking,
        // Phase 17 D3: case referrals are their own feature, on top of networking.
        'referrals.store' => [PlanFeature::Networking, PlanFeature::CaseReferrals],
        'referrals.accept' => [PlanFeature::Networking, PlanFeature::CaseReferrals],
        'referrals.complete' => [PlanFeature::Networking, PlanFeature::CaseReferrals],
        'referrals.files.store' => [PlanFeature::Networking, PlanFeature::CaseReferrals],
        // Phase 14: one-to-one and case chat are in every plan; creating groups and posting in the community are not.
        // Phase 17 D3: creating a group is the `groups` feature.
        'chat.groups.store' => PlanFeature::Groups,
        'community.posts.store' => PlanFeature::Community,
        'community.posts.comments.store' => PlanFeature::Community,
    ];

    /** Route name prefix → premium feature every write under it needs (Phase 13; Phase 17: court tracker). */
    private const FEATURE_PREFIXES = [
        'finance.' => PlanFeature::Finance,
        'courts.' => PlanFeature::CourtTracker,
        'cases.court.' => PlanFeature::CourtTracker,
    ];

    /**
     * Phase 17 D3: reads that are premium features themselves (checked only with full access: read-only mode keeps
     * every read open).
     */
    private const READ_FEATURES = [
        'finance.report' => [PlanFeature::Finance, PlanFeature::FinanceReports],
        'finance.export' => [PlanFeature::Finance, PlanFeature::FinanceReports],
        'ai.library.index' => PlanFeature::LegalKnowledge,
        'ai.library.show' => PlanFeature::LegalKnowledge,
    ];

    /** Route name → plan limit checked before the write. */
    private const LIMITS = [
        'cases.store' => PlanLimit::ActiveCases,
        'cases.restore' => PlanLimit::ActiveCases,
        'clients.store' => PlanLimit::Clients,
        'clients.restore' => PlanLimit::Clients,
        // Phase 17 D3.
        'chat.groups.store' => PlanLimit::Groups,
        'referrals.store' => PlanLimit::CaseReferralsMonthly,
    ];

    /** Phase 17 D3: uploads counted against `storage_mb` (document versions). */
    private const STORAGE_ROUTES = ['cases.documents.store', 'cases.documents.scan', 'documents.versions.store'];

    public function __construct(
        private readonly SubscriptionAccess $access,
        private readonly PlanLimits $limits,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $state = $user !== null ? $this->access->for($user) : null;

        if ($state === null || ! $state->enforced) {
            return $next($request);
        }

        $route = Str::after((string) $request->route()?->getName(), 'api.v1.');

        if ($request->isMethodSafe()) {
            // Phase 17: premium reads, only while access is full (read-only mode keeps every read open).
            if (! $state->readOnly && ($refused = $this->missingFeature($state, self::list(self::READ_FEATURES[$route] ?? [])))) {
                return $refused;
            }

            return $next($request);
        }

        if ($state->readOnly) {
            if (in_array($route, self::READ_ONLY_ALLOWED, true)) {
                return $next($request);
            }

            return ApiResponse::error(
                __('billing.errors.subscription_read_only'), 'subscription_read_only', 402, null, [],
                ['status' => $state->status->value],
            );
        }

        if ($refused = $this->missingFeature($state, $this->featuresFor($request, $route))) {
            return $refused;
        }

        // Thrown in a middleware, the response exception is not unwrapped by the router: return it here.
        try {
            if (isset(self::LIMITS[$route])) {
                $this->limits->ensureRoom($user, $state, self::LIMITS[$route]);
            }
            if ($route === 'chambers.invitations.store') {
                $this->chamberSeats($request, $user, $state);
            }
            if (in_array($route, self::STORAGE_ROUTES, true)) {
                $this->limits->ensureStorage($user, $state, $this->incomingBytes($request->allFiles()));
            }
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }

        return $next($request);
    }

    /** @return array<int, PlanFeature> (an enum cast to array would give its properties) */
    private static function list(PlanFeature|array $features): array
    {
        return is_array($features) ? $features : [$features];
    }

    /** @param  array<int, PlanFeature>  $features */
    private function missingFeature(AccessState $state, array $features): ?Response
    {
        foreach ($features as $feature) {
            if (! $state->has($feature)) {
                return ApiResponse::error(
                    __('billing.errors.feature_not_in_plan'), 'feature_not_in_plan', 402, null, [],
                    ['feature' => $feature->value],
                );
            }
        }

        return null;
    }

    /**
     * Phase 17 D3: chamber seats follow the chamber owner's plan (`chamber_members`, and `junior_advocates` for a
     * junior advocate invitation), whoever sends the invitation.
     */
    private function chamberSeats(Request $request, User $user, AccessState $state): void
    {
        $ownerId = Organization::query()->toBase()->where('uuid', (string) $request->route('chamber'))->value('owner_id');
        $owner = $ownerId !== null && $ownerId !== $user->id ? User::query()->find($ownerId) : $user;
        $ownerState = $owner === null ? null : ($owner->is($user) ? $state : $this->access->for($owner, false));
        if ($owner === null || $ownerState === null) {
            return;
        }
        $this->limits->ensureRoom($owner, $ownerState, PlanLimit::ChamberMembers);
        if ($request->input('role') === MembershipRole::JuniorAdvocate->value) {
            $this->limits->ensureRoom($owner, $ownerState, PlanLimit::JuniorAdvocates);
        }
    }

    /** @param  array<mixed>  $files */
    private function incomingBytes(array $files): int
    {
        $bytes = 0;
        array_walk_recursive($files, function ($file) use (&$bytes) {
            if ($file instanceof UploadedFile) {
                $bytes += (int) $file->getSize();
            }
        });

        return $bytes;
    }

    /** @return array<int, PlanFeature> */
    private function featuresFor(Request $request, string $route): array
    {
        $feature = self::FEATURES[$route] ?? null;
        foreach (self::FEATURE_PREFIXES as $prefix => $prefixFeature) {
            $feature ??= str_starts_with($route, $prefix) ? $prefixFeature : null;
        }
        if ($feature === null) {
            return [];
        }
        $feature = self::list($feature);

        // Case and document AI is its own feature, on top of the assistant.
        $kind = match ($route) {
            'ai.conversations.store' => (string) $request->input('kind', ''),
            'ai.conversations.messages.store' => (string) AiConversation::query()->toBase()
                ->where('uuid', (string) $request->route('conversation'))
                ->where('user_id', $request->user()->id)
                ->value('kind'),
            default => '',
        };

        return AiConversationKind::tryFrom($kind)?->confidential() ? [...$feature, PlanFeature::LegalAi] : $feature;
    }
}
