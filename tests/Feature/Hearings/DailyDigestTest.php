<?php

namespace Tests\Feature\Hearings;

use App\Enums\HearingStatus;
use App\Enums\TaskStatus;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\Phase15TestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class DailyDigestTest extends TestCase
{
    use AuthTestHelpers, HearingTestHelpers, Phase15TestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sendDigest(): void
    {
        $this->artisan('legalworkspace:send-daily-digest')->assertSuccessful();
    }

    /** @return list<string> titles of the advocate's in-app notifications, newest first */
    private function titles($user): array
    {
        return collect($this->withHeaders($this->bearer($user))->getJson('/api/v1/account/notifications')->assertOk()->json('data'))
            ->pluck('title')->all();
    }

    public function test_the_morning_summary_lists_todays_hearings_and_asks_for_missing_next_dates(): void
    {
        $this->freezeNow('2026-12-08 08:05');
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $other = $this->caseOf($advocate, [], ['title' => 'Rao v. State']);
        $this->hearingOn($case, ['hearing_date' => '2026-12-08', 'hearing_time' => '14:00', 'status' => HearingStatus::Scheduled, 'court_name' => 'High Court', 'courtroom' => null, 'purpose' => null]);
        $this->hearingOn($case, ['hearing_date' => '2026-12-08', 'hearing_time' => '10:30', 'status' => HearingStatus::Scheduled, 'court_name' => 'District Court', 'courtroom' => 'Court 4', 'purpose' => null]);
        $this->hearingOn($other, ['hearing_date' => '2026-12-05', 'status' => HearingStatus::Scheduled]); // no outcome yet
        $this->hearingOn($other, ['hearing_date' => '2026-12-04', 'status' => HearingStatus::Held]); // outcome recorded
        $this->hearingOn($other, ['hearing_date' => '2026-10-01', 'status' => HearingStatus::Scheduled]); // too old to ask about
        $this->hearingOn($other, ['hearing_date' => '2026-12-09', 'status' => HearingStatus::Scheduled]); // tomorrow
        $this->taskFor($advocate, ['title' => 'File reply', 'due_date' => '2026-12-08', 'status' => TaskStatus::Open]);
        $this->taskFor($advocate, ['title' => 'Done already', 'due_date' => '2026-12-08', 'status' => TaskStatus::Completed]);
        $stranger = $this->practiceOwner();

        $this->sendDigest();

        $this->assertEqualsCanonicalizing(['Add the next date: Rao v. State', '2 hearings today'], $this->titles($advocate));
        $bodies = collect($this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/notifications')->json('data'))->pluck('body')->all();
        $this->assertEqualsCanonicalizing([
            'What happened at the hearing of 05/12/2026? Add it and the next date in one tap.',
            "First: {$case->title} — 08/12/2026 · 10:30 · District Court · Court 4. Tasks due today: 1.",
        ], $bodies);
        $this->assertSame([], $this->titles($stranger));

        // Later runs the same morning send nothing new.
        $deliveries = NotificationDelivery::query()->count();
        Carbon::setTestNow(Carbon::parse('2026-12-08 09:20', 'Asia/Kolkata')->utc());
        $this->sendDigest();
        $this->assertSame($deliveries, NotificationDelivery::query()->count());
    }

    public function test_nothing_is_sent_before_the_digest_time_or_after_the_window(): void
    {
        $advocate = $this->practiceOwner();
        $this->hearingOn($this->caseOf($advocate), ['hearing_date' => '2026-12-08', 'status' => HearingStatus::Scheduled]);

        $this->freezeNow('2026-12-08 07:50');
        $this->sendDigest();
        $this->freezeNow('2026-12-08 12:10');
        $this->sendDigest();

        $this->assertSame(0, NotificationDelivery::query()->count());
    }

    public function test_a_day_with_only_tasks_names_the_first_task_and_a_quiet_day_sends_nothing(): void
    {
        $this->freezeNow('2026-12-08 08:00');
        $busy = $this->practiceOwner();
        $quiet = $this->practiceOwner();
        $this->taskFor($busy, ['title' => 'Call the client', 'due_date' => '2026-12-08', 'due_time' => '11:00', 'status' => TaskStatus::Open]);
        $this->taskFor($quiet, ['title' => 'Next week', 'due_date' => '2026-12-15', 'status' => TaskStatus::Open]);

        $this->sendDigest();

        $this->assertSame(['1 task due today'], $this->titles($busy));
        $this->assertSame([], $this->titles($quiet));
    }

    public function test_the_summary_follows_the_advocates_language(): void
    {
        $this->freezeNow('2026-12-08 08:00');
        $advocate = $this->practiceOwner();
        $advocate->forceFill(['preferred_locale' => 'hi'])->save();
        $case = $this->caseOf($advocate);
        $this->hearingOn($case, ['hearing_date' => '2026-12-08', 'status' => HearingStatus::Scheduled]);
        $this->hearingOn($case, ['hearing_date' => '2026-12-08', 'status' => HearingStatus::Scheduled]);
        $this->hearingOn($case, ['hearing_date' => '2026-12-08', 'status' => HearingStatus::Scheduled]);

        $this->sendDigest();

        $title = $this->withHeaders([...$this->bearer($advocate), 'Accept-Language' => 'hi'])->getJson('/api/v1/account/notifications')->json('data.0.title');
        $this->assertSame('आज 3 सुनवाई', $title);
    }
}
