<?php

namespace App\Http\Controllers\Api\V1\Admin\People;

use App\Enums\PlatformRole;
use App\Models\User;
use App\Services\People\PeopleDirectory;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Client portal account management (Phase 16, group A): list (search, status, reported, joined dates), detail (account, number
 * of linked advocates, report counts by reason, restrictions, notes, sign-in history), suspend / restore / sign out
 * everywhere, notes, bulk actions and CSV export. Never the client's cases, documents, fees or messages, and never the names
 * of the advocates or practices they work with (D7).
 */
class ClientAdminController extends PeopleAdminController
{
    protected function role(): PlatformRole
    {
        return PlatformRole::Client;
    }

    protected function module(): string
    {
        return 'clients';
    }

    protected function filterRules(): array
    {
        return PeopleDirectory::clientFilterRules();
    }

    protected function query(array $filters): Builder
    {
        return $this->directory->clients($filters);
    }

    /** GET /api/v1/admin/clients */
    public function index(Request $request): JsonResponse
    {
        $page = $this->query($request->validate($this->filterRules()))->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (User $u) => $this->payloads->clientRow($u)));
    }

    /** GET /api/v1/admin/clients/{user} */
    public function show(string $user): JsonResponse
    {
        $client = $this->accounts->find($user, PlatformRole::Client);
        $this->recordViewed($client);

        return ApiResponse::success([
            ...$this->detailCommon($client),
            'counts' => [
                'linked_advocates' => (int) DB::table('clients')->where('user_id', $client->id)->distinct()->count('advocate_id'),
            ],
        ]);
    }

    protected function exportHeader(): array
    {
        return ['uuid', 'name', 'email', 'phone', 'status', 'linked_advocates', 'open_reports', 'last_login_at', 'joined_at'];
    }

    protected function exportRows(iterable $users): iterable
    {
        foreach ($users as $u) {
            $row = $this->payloads->clientRow($u);
            yield [$row['uuid'], $row['name'], $row['email'], $row['phone'], $row['status'], $row['linked_advocates'],
                $row['open_reports'], $row['last_login_at'], $row['created_at']];
        }
    }
}
