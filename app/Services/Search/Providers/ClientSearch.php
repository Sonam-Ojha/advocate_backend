<?php

namespace App\Services\Search\Providers;

use App\Models\Client;
use App\Services\Practice\PracticeAccess;
use App\Services\Preferences\Capabilities;
use App\Services\Search\BaseProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Clients of the selected practice (PracticeAccess, same match as GET /clients?q=): name, email, phone digits. */
class ClientSearch extends BaseProvider
{
    public function __construct(private readonly PracticeAccess $practice) {}

    public function type(): string
    {
        return 'clients';
    }

    public function available(Capabilities $can): bool
    {
        return $can->practice !== null;
    }

    public function query(Capabilities $can, string $term): Builder
    {
        $digits = (string) preg_replace('/\D/', '', $term);

        return $this->practice->clients($can->practice)
            ->with('latestInvitation')
            ->where(function (Builder $w) use ($term, $digits) {
                $this->orLike($w, ['clients.name', 'clients.email'], $term);
                if (strlen($digits) >= 3) {
                    $this->orLike($w, ['clients.phone', 'clients.alternate_phone'], $digits);
                }
            })
            ->orderByRaw('CASE WHEN clients.archived_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('clients.name')
            ->orderBy('clients.id');
    }

    public function item(Model $row, Capabilities $can): array
    {
        /** @var Client $row */
        return $this->make($row->uuid, (string) $row->name, $row->phone, [
            'phone' => $row->phone,
            'email' => $row->email,
            'portal_status' => $row->portalStatus()->value,
            'archived' => $row->archived_at !== null,
        ], ['type' => 'client', 'client' => $row->uuid]);
    }
}
