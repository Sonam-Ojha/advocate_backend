<?php

namespace Tests\Feature\Dashboard;

use App\Enums\MembershipRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 15 (D3): the `messages` widget on both dashboards: unread total and the five latest
 * conversations (uuid, title, type, unread), never message text.
 */
class MessagesWidgetTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, MessagingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function widget(array $headers, string $dashboard): array
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($headers)->getJson("/api/v1/dashboard/{$dashboard}")->assertOk()->json('data.widgets.messages');
    }

    public function test_the_advocate_sees_unread_counts_and_titles_without_message_text(): void
    {
        $owner = $this->practiceOwner();
        $first = $this->portalUser($this->clientOf($owner), ['name' => 'Meena Joshi']);
        $second = $this->portalUser($this->clientOf($owner), ['name' => 'Ravi Kumar']);
        $a = $this->directWith($first, $owner);
        $this->say($first, $a, 'Confidential first message')->assertCreated();
        $this->say($first, $a, 'Confidential second message')->assertCreated();
        $b = $this->directWith($second, $owner);
        $this->say($second, $b, 'Another secret')->assertCreated();

        $widget = $this->widget($this->bearer($owner), 'advocate');
        $this->assertSame('ready', $widget['status']);
        $this->assertNull($widget['module']);
        $this->assertSame(3, $widget['data']['unread_total']);
        $this->assertSame(['uuid', 'title', 'type', 'unread'], array_keys($widget['data']['conversations'][0]));
        $byUuid = collect($widget['data']['conversations'])->keyBy('uuid');
        $this->assertSame(['uuid' => $a, 'title' => 'Meena Joshi', 'type' => 'direct', 'unread' => 2], $byUuid[$a]);
        $this->assertSame(1, $byUuid[$b]['unread']);
        $this->assertStringNotContainsString('Confidential', json_encode($widget));
        $this->assertStringNotContainsString('secret', json_encode($widget));

        // The sender has nothing unread.
        $this->assertSame(0, $this->widget($this->bearer($first), 'client')['data']['unread_total']);
    }

    public function test_at_most_five_conversations_are_listed(): void
    {
        $owner = $this->practiceOwner();
        foreach (range(1, 7) as $i) {
            $portal = $this->portalUser($this->clientOf($owner), ['name' => "Client {$i}"]);
            $this->say($portal, $this->directWith($portal, $owner), 'Hi')->assertCreated();
        }

        $data = $this->widget($this->bearer($owner), 'advocate')['data'];
        $this->assertSame(7, $data['unread_total']);
        $this->assertCount(5, $data['conversations']);
    }

    public function test_the_client_dashboard_shows_the_conversation_with_their_advocate(): void
    {
        $owner = $this->practiceOwner(['name' => 'Asha Verma']);
        $portal = $this->portalUser($this->clientOf($owner));
        $conversation = $this->directWith($portal, $owner);
        $this->say($owner, $conversation, 'Your hearing moved')->assertCreated();

        $widget = $this->widget($this->bearer($portal), 'client');
        $this->assertSame('ready', $widget['status']);
        $this->assertSame([['uuid' => $conversation, 'title' => 'Asha Verma', 'type' => 'direct', 'unread' => 1]], $widget['data']['conversations']);
        $this->assertSame(1, $widget['data']['unread_total']);
    }

    public function test_a_case_thread_drops_out_when_the_case_is_no_longer_visible(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $case = $this->chamberCase($chamber, $member, [], ['title' => 'Sharma v. Union']);
        $thread = $this->withHeaders($this->inPractice($member, $chamber))->postJson("/api/v1/chat/cases/{$case->uuid}/conversation")
            ->assertOk()->json('data.uuid');

        $titles = collect($this->widget($this->bearer($member), 'advocate')['data']['conversations'])->pluck('title', 'uuid');
        $this->assertSame('Sharma v. Union', $titles[$thread]);

        $case->forceFill(['advocate_id' => $owner->id])->save();
        $this->assertArrayNotHasKey($thread, collect($this->widget($this->bearer($member), 'advocate')['data']['conversations'])->keyBy('uuid')->all());
    }

    public function test_the_widget_is_unavailable_when_messaging_is_off(): void
    {
        config(['legalworkspace.features.messaging' => false]);
        $owner = $this->practiceOwner();

        $this->assertSame(['status' => 'unavailable', 'module' => 'messaging', 'data' => null], $this->widget($this->bearer($owner), 'advocate'));
        $portal = $this->portalUser($this->clientOf($owner));
        $this->assertSame(['status' => 'unavailable', 'module' => 'messaging', 'data' => null], $this->widget($this->bearer($portal), 'client'));
    }
}
