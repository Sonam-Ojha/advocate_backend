<?php

namespace Tests\Feature\Practice;

use App\Enums\MembershipRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class CaseNotesAndTimelineTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_private_and_client_visible_notes(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $headers = $this->bearer($advocate);
        $url = "/api/v1/cases/{$case->uuid}/notes";

        $this->withHeaders($headers)->postJson($url, ['body' => 'Strategy: seek adjournment.', 'visibility' => 'private'])
            ->assertCreated()->assertJsonPath('data.visibility', 'private')->assertJsonPath('data.can_edit', true);
        $this->withHeaders($headers)->postJson($url, ['body' => 'Please bring the original sale deed.', 'visibility' => 'client'])
            ->assertCreated();
        $this->withHeaders($headers)->postJson($url, ['body' => '', 'visibility' => 'public'])
            ->assertUnprocessable()->assertJsonValidationErrors(['body', 'visibility']);

        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonPath('data.pagination.total', 2);
        $this->withHeaders($headers)->getJson($url.'?visibility=client')->assertJsonPath('data.items.0.body', 'Please bring the original sale deed.')
            ->assertJsonPath('data.pagination.total', 1);

        // Sharing a note is a client-visible timeline entry; the private note is not on the timeline.
        $types = collect($this->withHeaders($headers)->getJson("/api/v1/cases/{$case->uuid}/timeline")->json('data.items'))->pluck('type')->all();
        $this->assertSame(['note_shared'], $types);
    }

    public function test_only_the_author_edits_or_deletes_a_note(): void
    {
        $owner = $this->practiceOwner();
        $admin = $this->practiceMember($owner, MembershipRole::Admin);
        $case = $this->caseOf($owner, [$this->clientOf($owner)]);
        $uuid = $this->withHeaders($this->bearer($owner))->postJson("/api/v1/cases/{$case->uuid}/notes", ['body' => 'Owner note', 'visibility' => 'private'])->json('data.uuid');

        $adminHeaders = $this->bearer($admin);
        $this->withHeaders($adminHeaders)->getJson("/api/v1/cases/{$case->uuid}/notes")->assertJsonPath('data.items.0.can_edit', false);
        $this->withHeaders($adminHeaders)->patchJson("/api/v1/cases/{$case->uuid}/notes/{$uuid}", ['body' => 'Edited'])->assertForbidden();
        $this->withHeaders($adminHeaders)->deleteJson("/api/v1/cases/{$case->uuid}/notes/{$uuid}")->assertForbidden();

        $ownerHeaders = $this->bearer($owner);
        $this->withHeaders($ownerHeaders)->patchJson("/api/v1/cases/{$case->uuid}/notes/{$uuid}", ['visibility' => 'client'])
            ->assertOk()->assertJsonPath('data.visibility', 'client')->assertJsonPath('data.body', 'Owner note');
        $this->withHeaders($ownerHeaders)->deleteJson("/api/v1/cases/{$case->uuid}/notes/{$uuid}")->assertOk();
        $this->assertDatabaseMissing('case_notes', ['uuid' => $uuid]);
    }

    public function test_note_from_another_case_is_not_found(): void
    {
        $advocate = $this->practiceOwner();
        $first = $this->caseOf($advocate);
        $second = $this->caseOf($advocate);
        $headers = $this->bearer($advocate);
        $uuid = $this->withHeaders($headers)->postJson("/api/v1/cases/{$first->uuid}/notes", ['body' => 'x', 'visibility' => 'private'])->json('data.uuid');

        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$second->uuid}/notes/{$uuid}", ['body' => 'y'])->assertNotFound();
    }

    public function test_advocate_adds_timeline_events(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $headers = $this->bearer($advocate);
        $url = "/api/v1/cases/{$case->uuid}/timeline";

        $this->withHeaders($headers)->postJson($url, [
            'title' => 'Written statement filed', 'description' => 'Filed with 3 annexures.', 'occurred_on' => '2026-11-20', 'client_visible' => true,
        ])->assertCreated()
            ->assertJsonPath('data.type', 'event')
            ->assertJsonPath('data.title', 'Written statement filed')
            ->assertJsonPath('data.client_visible', true)
            ->assertJsonPath('data.occurred_at', '2026-11-20T12:00:00+00:00');

        $this->withHeaders($headers)->postJson($url, ['title' => 'Internal review', 'occurred_on' => '2026-11-25', 'client_visible' => false])->assertCreated();
        $this->withHeaders($headers)->postJson($url, ['title' => '', 'occurred_on' => '20-11-2026'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'occurred_on', 'client_visible']);

        $this->withHeaders($headers)->getJson($url.'?kind=events')
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.title', 'Internal review');
    }
}
