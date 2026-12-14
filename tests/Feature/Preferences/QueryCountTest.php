<?php

namespace Tests\Feature\Preferences;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\Phase15TestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 15 (D11): the dashboards and the universal search run a fixed number of queries, whatever
 * the amount of data (no N+1). Both data sets have more than five matches of every type, so the
 * search overview counts every group in both runs. The figures are printed for
 * docs/PERFORMANCE_REPORT.md (before Phase 15: advocate dashboard 71 queries, client dashboard 19).
 */
class QueryCountTest extends TestCase
{
    use AuthTestHelpers, MessagingTestHelpers, Phase15TestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** Adds $n of every record type to the owner's practice, each one matching "Sharma". */
    private function fill(User $owner, int $n, int $from): void
    {
        for ($i = $from; $i < $from + $n; $i++) {
            $client = $this->clientOf($owner, ['name' => "Sharma client {$i}"]);
            $case = $this->caseOf($owner, [$client], ['title' => "Sharma v. State {$i}"]);
            $this->hearingOn($case, ['hearing_date' => now('Asia/Kolkata')->addDays($i + 1)->toDateString()]);
            $this->taskFor($owner, ['title' => "Sharma task {$i}", 'due_date' => now()->addDays($i)->toDateString()], $case);
            $this->documentOn($case, $owner, ['title' => "Sharma affidavit {$i}"], $client);
            $this->noteOn($case, $owner, "Call Sharma about witness {$i}");
            $portal = $this->portalUser($client, ['name' => "Sharma portal {$i}"]);
            $this->say($portal, $this->directWith($portal, $owner), 'Hello')->assertCreated();
        }
    }

    /** @return array{dashboard: int, client: int, search: int, search_cases: int, search_chats: int, preferences: int} */
    private function measure(User $owner, User $clientUser): array
    {
        // Sanctum writes last_used_at only when the second changes: freeze the clock so that write never varies.
        $this->freezeSecond();
        $headers = $this->bearer($owner);
        $clientHeaders = $this->bearer($clientUser);
        $get = function (array $h, string $url): int {
            $this->app['auth']->forgetGuards();

            return $this->queriesFor(fn () => $this->withHeaders($h)->getJson($url)->assertOk());
        };

        return [
            'dashboard' => $get($headers, '/api/v1/dashboard/advocate'),
            'client' => $get($clientHeaders, '/api/v1/dashboard/client'),
            'search' => $get($headers, '/api/v1/search?q=sharma'),
            'search_cases' => $get($headers, '/api/v1/search?q=sharma&type=cases'),
            'search_chats' => $get($headers, '/api/v1/search?q=sharma&type=chats'),
            'preferences' => $get($headers, '/api/v1/account/preferences'),
        ];
    }

    public function test_dashboards_and_search_do_not_grow_with_the_data(): void
    {
        $owner = $this->practiceOwner(['name' => 'Asha Verma']);
        $this->fill($owner, 6, 0);
        $clientUser = User::query()->where('name', 'Sharma portal 0')->firstOrFail();
        $small = $this->measure($owner, $clientUser);

        $this->fill($owner, 12, 6);
        $large = $this->measure($owner, $clientUser);

        fwrite(STDERR, "\n[query counts] 6 of each=".json_encode($small).' 18 of each='.json_encode($large)."\n");
        $this->assertSame($small, $large);
        // Guard rails: a change that adds a query per widget or per result fails here.
        $this->assertLessThanOrEqual(75, $large['dashboard']);
        $this->assertLessThanOrEqual(30, $large['client']);
        $this->assertLessThanOrEqual(50, $large['search']);
    }
}
