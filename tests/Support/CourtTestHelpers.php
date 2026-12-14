<?php

namespace Tests\Support;

use App\Enums\CourtDataSource;
use App\Enums\CourtProviderKey;
use App\Enums\CourtType;
use App\Models\CauseListItem;
use App\Models\Court;
use App\Models\CourtDataProvider;
use App\Models\Courtroom;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Court tracker fixtures for Phase 12 tests (use with AuthTestHelpers,
 * PracticeTestHelpers and HearingTestHelpers::freezeNow()). No provider is
 * enabled by default, exactly like a fresh installation.
 */
trait CourtTestHelpers
{
    protected function court(string $name = 'Delhi High Court', string $city = 'New Delhi', CourtType $type = CourtType::HighCourt): Court
    {
        $court = new Court;
        $court->fill(['name' => $name, 'type' => $type->value, 'city' => $city, 'state' => 'Delhi']);
        $court->lookup_key = Court::lookupKey($name, $city);
        $court->save();

        return $court;
    }

    protected function courtroom(?Court $court = null, string $name = 'Court No. 5'): Courtroom
    {
        $court ??= $this->court();
        $room = new Courtroom;
        $room->court_id = $court->id;
        $room->name = $name;
        $room->lookup_key = Courtroom::lookupKey($name);
        $room->save();

        return $room->setRelation('court', $court);
    }

    /** Lists the case in the room on a day (default: today in the court timezone). */
    protected function listCase(LegalCase $case, Courtroom $room, int $item, ?string $date = null): CauseListItem
    {
        $entry = new CauseListItem;
        $entry->organization_id = $case->organization_id;
        $entry->case_id = $case->id;
        $entry->courtroom_id = $room->id;
        $entry->list_date = $date ?? now('Asia/Kolkata')->toDateString();
        $entry->item_number = $item;
        $entry->source = CourtDataSource::Manual;
        $entry->save();

        return $entry;
    }

    /** A report from the room by $advocate through the API. */
    protected function reportRoom(User $advocate, Courtroom $room, array $data): TestResponse
    {
        return $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/courts/board/{$room->uuid}/updates", $data);
    }

    protected function enableCourtProvider(CourtProviderKey $key = CourtProviderKey::Mock, array $attributes = []): CourtDataProvider
    {
        return CourtDataProvider::query()->updateOrCreate(['key' => $key->value], ['enabled' => true, ...$attributes]);
    }

    /** The authorized API provider, pointed at a host the test fakes with Http::fake(). */
    protected function enableAuthorizedCourtApi(string $baseUrl = 'https://court-api.test/v1'): CourtDataProvider
    {
        return $this->enableCourtProvider(CourtProviderKey::AuthorizedApi, ['base_url' => $baseUrl, 'api_key' => 'test-court-key-123456']);
    }
}
