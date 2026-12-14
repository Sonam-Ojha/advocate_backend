<?php

namespace App\Http\Controllers\Api\V1\Network;

use App\Enums\AdvocateAvailability;
use App\Enums\CaseCategory;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Network\Connections;
use App\Services\Network\NetworkDirectory;
use App\Services\Network\NetworkProfiles;
use App\Services\Network\Referrals;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Advocate search and profiles as other advocates see them (Phase 13). */
class DirectoryController extends Controller
{
    public function __construct(
        private readonly NetworkDirectory $directory,
        private readonly NetworkProfiles $profiles,
        private readonly Connections $connections,
        private readonly Referrals $referrals,
    ) {}

    /** Counts for the network home and what the filters offer. */
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $this->profiles->for($user);

        return ApiResponse::success([
            'profile' => ['is_listed' => $profile->is_listed, 'complete' => $this->profiles->isComplete($profile)],
            'connections' => $this->connections->counts($user),
            'referrals' => $this->referrals->dashboard($user),
            'options' => [
                'practice_areas' => CaseCategory::values(),
                'availability' => AdvocateAvailability::values(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'court' => ['nullable', 'string', 'max:200'],
            'practice_area' => ['nullable', Rule::in(CaseCategory::values())],
            'availability' => ['nullable', Rule::in(AdvocateAvailability::values())],
            'verified' => ['nullable', 'boolean'],
            'connected' => ['nullable', 'boolean'],
        ]);
        $viewer = $request->user();
        $page = $this->directory->search($viewer, $filters)->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (User $advocate) => $this->profiles->card($advocate, $viewer)));
    }

    public function show(Request $request, string $advocate): JsonResponse
    {
        $viewer = $request->user();

        return ApiResponse::success($this->profiles->detail($this->profiles->findVisible($viewer, $advocate), $viewer));
    }

    public function photo(Request $request, string $advocate): StreamedResponse
    {
        return $this->profiles->photoResponse($this->profiles->findVisible($request->user(), $advocate));
    }
}
