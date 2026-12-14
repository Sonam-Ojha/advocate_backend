<?php

namespace Tests\Feature\Preferences;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\Client;
use App\Models\LegalCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\Phase15TestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 15 (D6): the onboarding checklist. Action steps are detected from real records the person
 * can see (never created), intro steps are marked seen; dismiss, resume, replay and complete.
 */
class OnboardingTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, MessagingTestHelpers, Phase15TestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** @return array<string, bool> step key → done */
    private function steps(array $headers): array
    {
        $this->app['auth']->forgetGuards();

        return collect($this->withHeaders($headers)->getJson('/api/v1/account/preferences')->assertOk()->json('data.onboarding.steps'))
            ->pluck('done', 'key')->all();
    }

    private function onboarding(array $headers, array $body)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($headers)->patchJson('/api/v1/account/onboarding', $body);
    }

    public function test_advocate_action_steps_follow_real_records_and_nothing_is_created(): void
    {
        $owner = $this->practiceOwner();
        $headers = $this->bearer($owner);

        $data = $this->withHeaders($headers)->getJson('/api/v1/account/preferences')->assertOk()->json('data.onboarding');
        $this->assertSame([
            'welcome', 'profile', 'dashboard_tour', 'first_client', 'first_case', 'first_hearing', 'first_document',
            'ai_intro', 'chat_intro', 'notification_settings',
        ], array_column($data['steps'], 'key'));
        $this->assertSame(['key' => 'first_client', 'kind' => 'action', 'done' => false], $data['steps'][3]);
        $this->assertSame(['done' => 0, 'total' => 10], $data['progress']);
        $this->assertSame(0, Client::query()->count());
        $this->assertSame(0, LegalCase::query()->count());

        $client = $this->clientOf($owner);
        $this->assertTrue($this->steps($headers)['first_client']);
        $this->assertFalse($this->steps($headers)['first_case']);

        $case = $this->caseOf($owner, [$client], ['next_hearing_date' => null]);
        $this->hearingOn($case);
        $this->documentOn($case, $owner);
        $owner->advocateProfile()->updateOrCreate([], ['enrollment_number' => 'D/1/2020', 'bar_council' => 'Delhi']);

        $steps = $this->steps($headers);
        foreach (['profile', 'first_client', 'first_case', 'first_hearing', 'first_document'] as $key) {
            $this->assertTrue($steps[$key], $key);
        }
        $this->assertFalse($steps['welcome']);
    }

    public function test_a_chamber_member_counts_only_records_they_can_see(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $this->chamberCase($chamber, $owner, [$this->chamberClient($chamber, $owner)]);

        $steps = $this->steps($this->inPractice($member, $chamber));
        $this->assertFalse($steps['first_case']);
        $this->assertFalse($steps['first_client']);

        $this->assertTrue($this->steps($this->inPractice($owner, $chamber))['first_case']);
    }

    public function test_intro_steps_and_tips_are_marked_seen(): void
    {
        $headers = $this->bearer($this->practiceOwner());

        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'welcome'])->assertOk()
            ->assertJsonPath('data.onboarding.steps.0', ['key' => 'welcome', 'kind' => 'seen', 'done' => true])
            ->assertJsonPath('data.onboarding.progress.done', 1)
            ->assertJsonPath('data.onboarding.seen_tips', []);
        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'search_shortcut'])->assertOk()
            ->assertJsonPath('data.onboarding.seen_tips', ['search_shortcut']);
        // Repeating is harmless.
        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'search_shortcut'])->assertOk()
            ->assertJsonPath('data.onboarding.seen_tips', ['search_shortcut']);

        // A step done by a real action can never be ticked off.
        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'first_case'])->assertUnprocessable()
            ->assertJsonValidationErrors(['tip' => __('preferences.errors.action_step')]);
        $this->onboarding($headers, ['action' => 'seen'])->assertUnprocessable()->assertJsonValidationErrors(['tip']);
        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'Bad Tip!'])->assertUnprocessable()->assertJsonValidationErrors(['tip']);
        $this->onboarding($headers, ['action' => 'explode'])->assertUnprocessable()->assertJsonValidationErrors(['action']);
        $this->assertFalse($this->steps($headers)['first_case']);
    }

    public function test_dismiss_resume_complete_and_replay(): void
    {
        $owner = $this->practiceOwner();
        $headers = $this->bearer($owner);
        $this->clientOf($owner);
        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'ai_intro'])->assertOk();
        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'dashboard_customize'])->assertOk();

        $this->assertNotNull($this->onboarding($headers, ['action' => 'dismiss'])->assertOk()->json('data.onboarding.dismissed_at'));
        $this->onboarding($headers, ['action' => 'resume'])->assertOk()->assertJsonPath('data.onboarding.dismissed_at', null);
        $this->assertNotNull($this->onboarding($headers, ['action' => 'complete'])->assertOk()->json('data.onboarding.completed_at'));

        $replayed = $this->onboarding($headers, ['action' => 'replay'])->assertOk()->json('data.onboarding');
        $this->assertNull($replayed['completed_at']);
        $this->assertSame([], $replayed['seen_tips']);
        $steps = collect($replayed['steps'])->pluck('done', 'key');
        $this->assertFalse($steps['ai_intro']);
        // Real work stays done.
        $this->assertTrue($steps['first_client']);
    }

    public function test_client_steps_follow_linked_cases_and_conversations(): void
    {
        $owner = $this->practiceOwner();
        $user = $this->makeUser(PlatformRole::Client);
        $headers = $this->bearer($user);

        $data = $this->withHeaders($headers)->getJson('/api/v1/account/preferences')->assertOk()->json('data.onboarding');
        $this->assertSame('client', $data['role']);
        $this->assertSame(['profile', 'case_access', 'hearing_info', 'advocate_chat', 'documents_notifications'], array_column($data['steps'], 'key'));
        $this->assertSame(['done' => 0, 'total' => 5], $data['progress']);

        $client = $this->clientOf($owner);
        $this->caseOf($owner, [$client], ['next_hearing_date' => null]);
        $this->assertFalse($this->steps($headers)['case_access'], 'not linked yet');
        $client->forceFill(['user_id' => $user->id])->save();
        $this->assertTrue($this->steps($headers)['case_access']);

        $this->assertFalse($this->steps($headers)['advocate_chat']);
        $this->directWith($user, $owner);
        $this->assertTrue($this->steps($headers)['advocate_chat']);

        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'profile'])->assertOk();
        $this->assertTrue($this->steps($headers)['profile']);
        $this->onboarding($headers, ['action' => 'seen', 'tip' => 'case_access'])->assertUnprocessable();
        $this->assertSame(1, User::query()->role(PlatformRole::Client->value)->count());
    }
}
