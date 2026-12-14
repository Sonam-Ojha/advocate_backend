<?php

namespace App\Http\Controllers\Api\V1\Chambers;

use App\Enums\OrganizationType;
use App\Http\Controllers\Controller;
use App\Http\Resources\Chambers\ChamberPresenter;
use App\Models\Organization;
use App\Services\Practice\PracticeAccess;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/practices — the practices the advocate can work in (X-Practice values). */
class PracticeController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ChamberPresenter $presenter,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $default = $this->practice->defaultPractice($user)?->uuid;
        $items = $this->practice->activeMemberships($user)->get()
            ->sortBy(fn (Organization $org) => [
                $org->type === OrganizationType::IndividualPractice && $org->owner_id === $user->id ? 0 : 1,
                mb_strtolower($org->name),
            ])
            ->values()
            ->map(fn (Organization $org) => $this->presenter->practice($this->practice->contextFor($user, $org), $default));

        return ApiResponse::success(['items' => $items->all(), 'default' => $default]);
    }
}
