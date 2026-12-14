<?php

namespace App\Http\Controllers\Api\V1\Network;

use App\Enums\AdvocateAvailability;
use App\Enums\CaseCategory;
use App\Enums\ContactVisibility;
use App\Http\Controllers\Controller;
use App\Rules\DocumentFile;
use App\Services\Network\NetworkProfiles;
use App\Support\Api\ApiResponse;
use App\Support\UploadLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The signed-in advocate's own network profile (Phase 13). */
class ProfileController extends Controller
{
    public function __construct(private readonly NetworkProfiles $profiles) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->profiles->own($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $max = (int) config('legalworkspace.network.profile_max_items', 12);
        $year = (int) now()->format('Y');
        $list = fn (int $length) => ['sometimes', 'array', 'max:'.$max];
        $data = $request->validate([
            'is_listed' => ['sometimes', 'boolean'],
            'headline' => ['sometimes', 'nullable', 'string', 'max:160'],
            'about' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', 'max:100'],
            'practicing_since' => ['sometimes', 'nullable', 'integer', 'min:1950', 'max:'.$year],
            'availability' => ['sometimes', Rule::in(AdvocateAvailability::values())],
            'availability_note' => ['sometimes', 'nullable', 'string', 'max:160'],
            'phone_visibility' => ['sometimes', Rule::in(ContactVisibility::values())],
            'email_visibility' => ['sometimes', Rule::in(ContactVisibility::values())],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{6,20}$/'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'office_address' => ['sometimes', 'nullable', 'string', 'max:300'],
            'practice_areas' => $list(30),
            'practice_areas.*' => ['string', 'distinct', Rule::in(CaseCategory::values())],
            'courts' => $list(200),
            'courts.*' => ['string', 'max:200'],
            'qualifications' => $list(200),
            'qualifications.*' => ['string', 'max:200'],
            'languages' => $list(60),
            'languages.*' => ['string', 'max:60'],
        ]);

        $profile = $this->profiles->update($request->user(), $data);
        // A listed profile must say where the advocate practises and in what: otherwise search cannot place it.
        if ($profile->is_listed && ! $this->profiles->isComplete($profile)) {
            $profile->forceFill(['is_listed' => false])->save();
            throw ValidationException::withMessages(['is_listed' => __('network.errors.profile_incomplete')]);
        }

        return ApiResponse::success($this->profiles->own($request->user()), __('network.profile_saved'));
    }

    public function storePhoto(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => ['required', new DocumentFile(imagesOnly: true), 'max:'.(UploadLimits::mb('photo') * 1024)],
        ]);
        $this->profiles->setPhoto($request->user(), $request->file('photo'));

        return ApiResponse::success($this->profiles->own($request->user()), __('network.photo_saved'));
    }

    public function destroyPhoto(Request $request): JsonResponse
    {
        $this->profiles->removePhoto($request->user());

        return ApiResponse::success($this->profiles->own($request->user()), __('network.photo_removed'));
    }
}
