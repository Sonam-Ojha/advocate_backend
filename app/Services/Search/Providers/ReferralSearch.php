<?php

namespace App\Services\Search\Providers;

use App\Models\CaseReferral;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Referrals the advocate sent or received (the Referrals rule: only its two parties). */
class ReferralSearch extends BaseProvider
{
    public function type(): string
    {
        return 'referrals';
    }

    public function available(Capabilities $can): bool
    {
        return $can->feature('network');
    }

    public function query(Capabilities $can, string $term): Builder
    {
        $me = $can->user->id;

        return CaseReferral::query()
            ->where(fn (Builder $q) => $q->where('case_referrals.from_user_id', $me)->orWhere('case_referrals.to_user_id', $me))
            ->where(fn (Builder $w) => $this->orLike($w, [
                'case_referrals.title', 'case_referrals.reference', 'case_referrals.case_reference', 'case_referrals.court',
            ], $term))
            ->with(['sender', 'recipient'])
            ->orderByDesc('case_referrals.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var CaseReferral $row */
        $sent = $row->from_user_id === $can->user->id;

        return $this->make($row->uuid, (string) $row->title, $row->reference, [
            'reference' => $row->reference,
            'status' => $row->status->value,
            'direction' => $sent ? 'sent' : 'received',
            'other' => ($sent ? $row->recipient : $row->sender)?->name,
            'created_at' => $row->created_at?->toIso8601String(),
        ], ['type' => 'referral', 'referral' => $row->uuid]);
    }
}
