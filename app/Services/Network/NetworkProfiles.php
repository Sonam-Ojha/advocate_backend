<?php

namespace App\Services\Network;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\CaseCategory;
use App\Enums\ContactVisibility;
use App\Enums\PlatformRole;
use App\Enums\ProfileItemKind;
use App\Enums\ReferralStatus;
use App\Models\AdvocateNetworkProfile;
use App\Models\CaseReferral;
use App\Models\User;
use App\Services\Documents\DocumentFiles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Professional profiles of advocates for other advocates (Phase 13).
 *
 * Rules kept here, not in controllers:
 *  - a profile is seen only by signed-in advocates, and only when its owner
 *    listed it or already has a relation with the reader (a connection, a
 *    request between them, or a referral between them);
 *  - phone and email follow the owner's choice (nobody / connections / every
 *    advocate on the platform) and are otherwise not in the payload at all;
 *  - the verification badge comes from advocate_profiles.verification_status
 *    (Phase 03): only `verified` is ever reported as verified.
 */
class NetworkProfiles
{
    public function __construct(
        private readonly Connections $connections,
        private readonly DocumentFiles $files,
    ) {}

    public function for(User $user): AdvocateNetworkProfile
    {
        $profile = AdvocateNetworkProfile::query()->where('user_id', $user->id)->first();
        if ($profile === null) {
            $profile = new AdvocateNetworkProfile;
            $profile->forceFill(['user_id' => $user->id])->save();
            $profile->refresh();
        }

        return $profile;
    }

    /** The owner's own view: everything, including the privacy choices. */
    public function own(User $user): array
    {
        $profile = $this->for($user)->load('items');

        return [
            ...$this->base($user, $profile),
            'is_listed' => $profile->is_listed,
            'about' => $profile->about,
            'availability_note' => $profile->availability_note,
            'qualifications' => $this->items($profile, ProfileItemKind::Qualification),
            'languages' => $this->items($profile, ProfileItemKind::Language),
            'office_address' => $profile->office_address,
            'contact_phone' => $profile->contact_phone,
            'contact_email' => $profile->contact_email,
            'phone_visibility' => $profile->phone_visibility->value,
            'email_visibility' => $profile->email_visibility->value,
            'account_phone' => $user->phone,
            'account_email' => $user->email,
            'complete' => $this->isComplete($profile),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated
     */
    public function update(User $user, array $data): AdvocateNetworkProfile
    {
        $profile = $this->for($user);

        return DB::transaction(function () use ($profile, $data) {
            $profile->fill(array_intersect_key($data, array_flip([
                'headline', 'about', 'city', 'state', 'practicing_since', 'availability', 'availability_note',
                'phone_visibility', 'email_visibility', 'contact_phone', 'contact_email', 'office_address', 'is_listed',
            ])));
            if (array_key_exists('city', $data)) {
                $profile->city_key = $this->key($data['city']);
            }
            if (array_key_exists('state', $data)) {
                $profile->state_key = $this->key($data['state']);
            }
            $profile->save();

            foreach ([
                'practice_areas' => ProfileItemKind::PracticeArea,
                'courts' => ProfileItemKind::Court,
                'qualifications' => ProfileItemKind::Qualification,
                'languages' => ProfileItemKind::Language,
            ] as $field => $kind) {
                if (array_key_exists($field, $data)) {
                    $this->replaceItems($profile, $kind, (array) $data[$field]);
                }
            }

            return $profile->load('items');
        });
    }

    public function setPhoto(User $user, UploadedFile $file): AdvocateNetworkProfile
    {
        $profile = $this->for($user);
        $disk = (string) config('legalworkspace.documents.disk', 'documents');
        $extension = mb_strtolower($file->getClientOriginalExtension());
        // Generated name: the uploaded file name is never part of the path.
        $path = 'network/photos/'.$user->uuid.'/'.Str::uuid()->toString().'.'.$extension;
        $this->files->disk($disk)->putFileAs(dirname($path), $file, basename($path));

        $old = [$profile->photo_disk, $profile->photo_path];
        $profile->forceFill([
            'photo_disk' => $disk,
            'photo_path' => $path,
            'photo_mime' => (string) $file->getMimeType(),
            'photo_updated_at' => now(),
        ])->save();
        if ($old[1] !== null) {
            $this->files->disk($old[0])->delete($old[1]);
        }

        return $profile;
    }

    public function removePhoto(User $user): void
    {
        $profile = $this->for($user);
        if ($profile->photo_path !== null) {
            $this->files->disk($profile->photo_disk)->delete($profile->photo_path);
            $profile->forceFill(['photo_disk' => null, 'photo_path' => null, 'photo_mime' => null, 'photo_updated_at' => now()])->save();
        }
    }

    /** The advocate another advocate asked for, if they may see the profile; otherwise "not found". */
    public function findVisible(User $viewer, string $uuid): User
    {
        $advocate = $this->advocates()->where('users.uuid', $uuid)->first();
        if ($advocate === null || ! $this->canSee($viewer, $advocate)) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }

        return $advocate;
    }

    public function canSee(User $viewer, User $advocate): bool
    {
        if ($viewer->id === $advocate->id) {
            return true;
        }
        if ($this->for($advocate)->is_listed) {
            return true;
        }
        if ($this->connections->state($viewer->id, $advocate->id) !== 'none') {
            return true;
        }

        return CaseReferral::query()
            ->whereIn('status', [ReferralStatus::Pending->value, ReferralStatus::Accepted->value, ReferralStatus::Completed->value])
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('from_user_id', $viewer->id)->where('to_user_id', $advocate->id))
                ->orWhere(fn ($w) => $w->where('from_user_id', $advocate->id)->where('to_user_id', $viewer->id)))
            ->exists();
    }

    /** Active advocate accounts (the only people the network knows). */
    public function advocates()
    {
        return User::query()->role(PlatformRole::Advocate->value)->where('users.status', 'active');
    }

    /** Short public card: lists, search results, the people of a referral. */
    public function card(User $advocate, User $viewer, ?AdvocateNetworkProfile $profile = null): array
    {
        $profile ??= $advocate->relationLoaded('networkProfile') && $advocate->networkProfile ? $advocate->networkProfile : $this->for($advocate);
        $profile->loadMissing('items');

        return [
            ...$this->base($advocate, $profile),
            'connection' => $this->connections->summary($viewer->id, $advocate->id),
        ];
    }

    /** Full profile as another advocate may see it. */
    public function detail(User $advocate, User $viewer): array
    {
        $profile = $this->for($advocate)->load('items');
        $connected = $viewer->id === $advocate->id || $this->connections->state($viewer->id, $advocate->id) === 'connected';
        $phone = $this->visible($profile->phone_visibility, $connected) ? ($profile->contact_phone ?: $advocate->phone) : null;
        $email = $this->visible($profile->email_visibility, $connected) ? ($profile->contact_email ?: $advocate->email) : null;

        return [
            ...$this->card($advocate, $viewer, $profile),
            'about' => $profile->about,
            'availability_note' => $profile->availability_note,
            'qualifications' => $this->items($profile, ProfileItemKind::Qualification),
            'languages' => $this->items($profile, ProfileItemKind::Language),
            'office_address' => $profile->office_address,
            'contact' => [
                'phone' => $phone,
                'email' => $email,
                // Tells the reader why a detail is missing, never the detail itself.
                'phone_visibility' => $profile->phone_visibility->value,
                'email_visibility' => $profile->email_visibility->value,
            ],
        ];
    }

    public function photoResponse(User $advocate): StreamedResponse
    {
        $profile = $this->for($advocate);
        if ($profile->photo_path === null || ! $this->files->disk($profile->photo_disk)->exists($profile->photo_path)) {
            throw (new ModelNotFoundException)->setModel(AdvocateNetworkProfile::class);
        }

        return $this->files->disk($profile->photo_disk)->response($profile->photo_path, 'photo', [
            'Content-Type' => (string) $profile->photo_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ], 'inline');
    }

    public function isComplete(AdvocateNetworkProfile $profile): bool
    {
        $profile->loadMissing('items');

        return $profile->city !== null && $profile->state !== null
            && $profile->items->contains(fn ($item) => $item->kind === ProfileItemKind::PracticeArea);
    }

    public function key(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_strtolower(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /** @return array<string, mixed> */
    private function base(User $advocate, AdvocateNetworkProfile $profile): array
    {
        $status = $advocate->advocateProfile?->verification_status ?? AdvocateVerificationStatus::Unverified;
        $year = (int) CarbonImmutable::now()->format('Y');

        return [
            'uuid' => $advocate->uuid,
            'name' => $advocate->name,
            'headline' => $profile->headline,
            'city' => $profile->city,
            'state' => $profile->state,
            'practice_areas' => $this->items($profile, ProfileItemKind::PracticeArea),
            'courts' => $this->items($profile, ProfileItemKind::Court),
            'practicing_since' => $profile->practicing_since,
            'experience_years' => $profile->practicing_since ? max(0, $year - $profile->practicing_since) : null,
            'availability' => $profile->availability->value,
            'verification' => [
                'status' => $status->value,
                // Only a reviewed profile gets the badge; everything else is labelled as it is.
                'verified' => $status === AdvocateVerificationStatus::Verified,
            ],
            'has_photo' => $profile->hasPhoto(),
            'photo_version' => $profile->photo_updated_at?->getTimestamp(),
        ];
    }

    /** @return array<int, string> */
    private function items(AdvocateNetworkProfile $profile, ProfileItemKind $kind): array
    {
        return $profile->items->filter(fn ($item) => $item->kind === $kind)->sortBy('position')->pluck('value')->values()->all();
    }

    /** @param  array<int, mixed>  $values */
    private function replaceItems(AdvocateNetworkProfile $profile, ProfileItemKind $kind, array $values): void
    {
        $profile->items()->where('kind', $kind->value)->delete();
        $seen = [];
        $position = 0;
        foreach ($values as $value) {
            $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
            $key = $kind === ProfileItemKind::PracticeArea ? $value : (string) $this->key($value);
            if ($value === '' || isset($seen[$key])) {
                continue;
            }
            if ($kind === ProfileItemKind::PracticeArea && CaseCategory::tryFrom($value) === null) {
                continue;
            }
            $seen[$key] = true;
            $profile->items()->create(['kind' => $kind, 'value' => $value, 'lookup_key' => $key, 'position' => $position++]);
        }
    }

    private function visible(ContactVisibility $visibility, bool $connected): bool
    {
        return match ($visibility) {
            ContactVisibility::Network => true,
            ContactVisibility::Connections => $connected,
            ContactVisibility::Hidden => false,
        };
    }
}
