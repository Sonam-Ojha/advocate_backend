<?php

namespace Tests\Feature\Ai;

use App\Enums\DocumentAccessLevel;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiRequest;
use App\Models\CaseAct;
use App\Models\CaseNote;
use App\Models\Hearing;
use App\Models\LegalSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\LegalAiTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 10: case and document assistant — grounding, case-level permissions,
 * local-only rule for practice data, citation verification and prepared tasks.
 */
class LegalAiTest extends TestCase
{
    use AiTestHelpers, AuthTestHelpers, ChamberTestHelpers, LegalAiTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
    }

    public function test_status_reports_case_ai_search_mode_library_and_actions(): void
    {
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertOk()
            ->assertJsonPath('data.case_ai_available', false)
            ->assertJsonPath('data.document_search', 'unavailable');

        $this->useMockAi();
        $this->importLibrary($this->bnsAct());
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertOk()
            ->assertJsonPath('data.local_available', true)
            ->assertJsonPath('data.case_ai_available', true)
            ->assertJsonPath('data.document_search', 'keyword')
            ->assertJsonPath('data.library', ['acts' => 1, 'judgments' => 0])
            ->assertJsonPath('data.actions.case', ['case_summary', 'court_questions', 'case_preparation'])
            ->assertJsonPath('data.actions.document', ['document_summary', 'document_analysis'])
            ->assertJsonPath('data.actions.general', ['explain_law'])
            ->assertJsonPath('data.streaming', true);
    }

    public function test_case_assistant_reads_the_case_record_and_relevant_passages(): void
    {
        $ai = $this->recordingAi();
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['title' => 'State v. Arjun Mehta', 'case_number' => 'SC 12/2026', 'petitioner' => 'State', 'respondent' => 'Arjun Mehta']);
        (new CaseAct)->forceFill(['case_id' => $case->id, 'act' => 'Bharatiya Nyaya Sanhita, 2023', 'sections' => '318', 'position' => 0])->save();
        $this->importLibrary($this->bnsAct());
        $this->documentWithText($case, $advocate, 'FIR copy', "The complainant states that the accused took the money for a plot.\n\nThe accused promised a registered sale deed that was never executed.");
        $this->documentWithText($case, $advocate, 'Bail order', 'Bail was granted on furnishing surety of fifty thousand rupees.');
        $other = $this->caseOf($advocate, [], ['title' => 'Unrelated matter']);
        $this->documentWithText($other, $advocate, 'Secret other document', 'The sale deed of the other matter is SECRET-XYZ.');

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', [
            'kind' => 'case', 'case' => $case->uuid, 'content' => 'What do the documents say about the sale deed?', 'language' => 'en',
        ])->assertCreated()
            ->assertJsonPath('data.conversation.kind', 'case')
            ->assertJsonPath('data.conversation.context.case.uuid', $case->uuid)
            ->assertJsonPath('data.conversation.context.case.case_number', 'SC 12/2026')
            ->assertJsonPath('data.messages.1.status', 'completed')
            ->assertJsonPath('data.messages.1.sources.0.type', 'case');

        $prompt = $ai->lastPrompt();
        $this->assertStringContainsString('State v. Arjun Mehta', $prompt);
        $this->assertStringContainsString('registered sale deed', $prompt);
        $this->assertStringContainsString('sections 318', $prompt);
        $this->assertStringContainsString('Whoever, by deceiving any person', $prompt, 'library text of the case section');
        $this->assertStringNotContainsString('SECRET-XYZ', $prompt, 'other cases are never read');
        $this->assertStringContainsString('Base statements about the case only on that material', $ai->requests[0]->system);

        $types = array_column($response->json('data.messages.1.sources'), 'type');
        $this->assertContains('document', $types);
        $this->assertContains('library', $types);
        $this->assertSame('FIR copy', collect($response->json('data.messages.1.sources'))->firstWhere('type', 'document')['title']);

        $record = AiRequest::query()->where('purpose', 'case')->sole();
        $this->assertSame([$case->id, 'mock'], [$record->case_id, $record->provider]);
    }

    public function test_case_and_document_data_never_go_to_external_providers(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $this->aiProvider('claude', ['model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-test-key']);
        $this->aiSettings('claude');
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/consent', ['accepted' => true])->assertOk();

        // Only Claude configured: case AI is refused, nothing stored.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertJsonPath('data.case_ai_available', false);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'action' => 'case_summary'])
            ->assertStatus(503)->assertJsonPath('code', 'ai_local_unavailable');
        $this->assertSame(0, AiConversation::query()->count());

        // Claude first, a local provider as fallback: the case turn skips Claude entirely.
        $this->recordingAi();
        $this->aiProvider('claude', ['model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-test-key']);
        $this->aiSettings('claude', ['mock']);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'action' => 'case_summary'])
            ->assertCreated()->assertJsonPath('data.messages.1.provider', 'mock')
            ->assertJsonPath('data.messages.0.action', 'case_summary')
            ->assertJsonPath('data.messages.0.content', null)
            ->assertJsonPath('data.conversation.title', 'Case summary');
        $this->assertSame(0, AiRequest::query()->where('provider', 'claude')->count());
        Http::assertNothingSent();
    }

    public function test_case_level_permissions_for_case_and_document_conversations(): void
    {
        $this->recordingAi();
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber);
        $memberCase = $this->chamberCase($chamber, $member, [], ['title' => 'Member matter']);
        $ownerCase = $this->chamberCase($chamber, $owner, [], ['title' => 'Owner matter']);
        $restricted = $this->documentWithText($memberCase, $owner, 'Owner-only memo', 'Strategy memo.', ['access_level' => DocumentAccessLevel::Restricted]);
        $open = $this->documentWithText($memberCase, $member, 'Plaint', 'The plaint text.');
        $stranger = $this->practiceOwner();

        $headers = fn () => $this->inPractice($member, $chamber);
        // A case the member is not on, a restricted document of someone else, a stranger: 404.
        $this->withHeaders($headers())->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $ownerCase->uuid, 'content' => 'Hi'])->assertNotFound();
        $this->withHeaders($headers())->postJson('/api/v1/ai/conversations', ['kind' => 'document', 'document' => $restricted->uuid, 'content' => 'Hi'])->assertNotFound();
        $this->withHeaders($this->bearer($stranger))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $memberCase->uuid, 'content' => 'Hi'])->assertNotFound();
        $this->withHeaders($headers())->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'content' => 'Hi'])->assertUnprocessable();

        $caseChat = $this->withHeaders($headers())->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $memberCase->uuid, 'content' => 'Summary please'])
            ->assertCreated()->json('data.conversation.uuid');
        $docChat = $this->withHeaders($headers())->postJson('/api/v1/ai/conversations', ['kind' => 'document', 'document' => $open->uuid, 'action' => 'document_summary'])
            ->assertCreated()->assertJsonPath('data.conversation.context.document.uuid', $open->uuid)
            ->assertJsonPath('data.conversation.context.case.uuid', $memberCase->uuid)->json('data.conversation.uuid');
        $this->withHeaders($headers())->postJson("/api/v1/ai/conversations/{$caseChat}/messages", ['action' => 'document_summary'])
            ->assertUnprocessable()->assertJsonPath('code', 'ai_action_invalid');

        $this->withHeaders($headers())->getJson('/api/v1/ai/conversations')->assertJsonCount(2, 'data.items');
        $this->withHeaders($headers())->getJson('/api/v1/ai/conversations?kind=document')->assertJsonCount(1, 'data.items');
        $this->withHeaders($headers())->getJson('/api/v1/ai/conversations?case='.$memberCase->uuid)->assertJsonCount(2, 'data.items');
        // In the member's own practice the chamber conversations are not listed or opened.
        $this->withHeaders($this->bearer($member))->getJson('/api/v1/ai/conversations')->assertJsonCount(0, 'data.items');
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/ai/conversations/{$caseChat}")->assertNotFound();
        // Other users never see them.
        $this->withHeaders($this->inPractice($owner, $chamber))->getJson("/api/v1/ai/conversations/{$caseChat}")->assertNotFound();

        // The case is reassigned: the member loses access to its conversations.
        $memberCase->forceFill(['advocate_id' => $owner->id])->save();
        $this->withHeaders($headers())->getJson("/api/v1/ai/conversations/{$caseChat}")->assertNotFound();
        $this->withHeaders($headers())->postJson("/api/v1/ai/conversations/{$docChat}/messages", ['content' => 'More?'])->assertNotFound();
        $this->withHeaders($headers())->getJson('/api/v1/ai/conversations')->assertJsonCount(0, 'data.items');
    }

    public function test_document_assistant_summary_question_and_missing_text(): void
    {
        $ai = $this->recordingAi();
        config(['legalworkspace.ai.context_characters' => 2000]);
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $long = str_repeat('Preliminary recital about the parties and their background. ', 30)
            ."\n\nClause 14: the arbitration seat shall be Jaipur and the arbitrator shall be appointed jointly.\n\n"
            .str_repeat('General boilerplate clause text without significance. ', 40);
        $document = $this->documentWithText($case, $advocate, 'Agreement', $long);
        $empty = $this->documentWithText($case, $advocate, 'Scanned page', null);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['kind' => 'document', 'document' => $empty->uuid, 'action' => 'document_summary'])
            ->assertUnprocessable()->assertJsonPath('code', 'ai_document_no_text');
        $this->assertSame(0, AiConversation::query()->count());

        $summary = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['kind' => 'document', 'document' => $document->uuid, 'action' => 'document_summary'])
            ->assertCreated()->assertJsonPath('data.messages.1.partial', true)
            ->assertJsonPath('data.messages.1.sources.0.label', 'Beginning');
        $this->assertStringContainsString('DOCUMENT TEXT (beginning only', $ai->lastPrompt());
        $this->assertStringContainsString('Summarise this document', $ai->lastPrompt());

        $uuid = $summary->json('data.conversation.uuid');
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Where is the arbitration seat?'])
            ->assertCreated()->assertJsonPath('data.messages.1.sources.0.label', 'Passage 1');
        $this->assertStringContainsString('arbitration seat shall be Jaipur', $ai->lastPrompt());
        $this->assertStringContainsString('Passage 1', $ai->lastPrompt());
        // History replays the earlier task as its instruction.
        $this->assertStringContainsString('Summarise this document', $ai->requests[1]->messages[0]['content']);
        $this->assertSame(2, AiRequest::query()->where('purpose', 'document')->where('document_id', $document->id)->count());
    }

    public function test_citations_are_verified_against_the_library_and_case_documents_only(): void
    {
        // The verifier on its own: with the removal rule (ReferenceGuardTest) the unverified references below would not be shown at all.
        config(['legalworkspace.ai.library.strict_references' => 'off']);
        $answer = "Under Section 103 of the Bharatiya Nyaya Sanhita, 2023 murder is punishable. Section 999 of the BNS does not help.\n"
            .'See (2017) 10 SCC 1 and Ram v. Shyam. Article 21 also applies. Kesavananda Bharati v. State of Kerala is cited (not verified).';
        $this->recordingAi($answer);
        $this->importLibrary($this->bnsAct());
        $this->importLibrary(['kind' => 'judgment', 'title' => 'Justice K.S. Puttaswamy v. Union of India', 'citations' => ['(2017) 10 SCC 1'],
            'court' => 'Supreme Court of India', 'decided_on' => '2017-08-24', 'source_url' => 'https://main.sci.gov.in/judgments']);
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $this->documentWithText($case, $advocate, 'Written statement', 'The defence relies on Ram vs. Shyam decided by the High Court.');

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'content' => 'Which authorities apply?'])
            ->assertCreated();
        $citations = collect($response->json('data.messages.1.citations'))->keyBy('text');

        $this->assertSame('verified', $citations['Section 103 of the Bharatiya Nyaya Sanhita, 2023']['status']);
        $this->assertSame(['library', 'Bharatiya Nyaya Sanhita, 2023', '103'], [
            $citations['Section 103 of the Bharatiya Nyaya Sanhita, 2023']['source']['type'],
            $citations['Section 103 of the Bharatiya Nyaya Sanhita, 2023']['source']['title'],
            $citations['Section 103 of the Bharatiya Nyaya Sanhita, 2023']['source']['section'],
        ]);
        $this->assertSame('not_verified', $citations['Section 999 of the BNS']['status']);
        $this->assertSame('verified', $citations['(2017) 10 SCC 1']['status']);
        $this->assertSame('Justice K.S. Puttaswamy v. Union of India', $citations['(2017) 10 SCC 1']['source']['title']);
        $this->assertSame(['verified', 'document', 'Written statement'], [$citations['Ram v. Shyam']['status'], $citations['Ram v. Shyam']['source']['type'], $citations['Ram v. Shyam']['source']['title']]);
        $this->assertSame('not_verified', $citations['Article 21']['status']);
        $this->assertSame('not_verified', $citations['Kesavananda Bharati v. State of Kerala']['status']);
        $response->assertJsonPath('data.messages.1.verification', ['verified' => 3, 'not_verified' => 3]);

        // Stored with the message.
        $uuid = $response->json('data.conversation.uuid');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/ai/conversations/{$uuid}")
            ->assertJsonPath('data.messages.1.verification.verified', 3);

        // A library entry deleted later no longer verifies the stored answer (no dead link).
        LegalSource::query()->where('kind', LegalSource::KIND_JUDGMENT)->delete();
        $stored = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/ai/conversations/{$uuid}")
            ->assertJsonPath('data.messages.1.verification', ['verified' => 2, 'not_verified' => 4]);
        $after = collect($stored->json('data.messages.1.citations'))->keyBy('text');
        $this->assertSame(['not_verified', null], [$after['(2017) 10 SCC 1']['status'], $after['(2017) 10 SCC 1']['source']]);
        $this->assertSame('verified', $after['Section 103 of the Bharatiya Nyaya Sanhita, 2023']['status']);
    }

    public function test_explain_law_uses_the_library_text_or_says_it_was_not_found(): void
    {
        // A section the library has no text of is answered by the server only with the strict rule on.
        config(['legalworkspace.ai.library.strict_statutes' => true]);
        $ai = $this->recordingAi();
        $this->importLibrary($this->bnsAct());
        $advocate = $this->practiceOwner(['preferred_locale' => 'hi']);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['action' => 'explain_law', 'params' => ['act' => 'BNS', 'section' => '103'], 'language' => 'hi'])
            ->assertCreated()
            ->assertJsonPath('data.conversation.kind', 'general')
            ->assertJsonPath('data.conversation.title', 'BNS की धारा 103 की व्याख्या')
            ->assertJsonPath('data.messages.0.params', ['act' => 'BNS', 'section' => '103'])
            ->assertJsonPath('data.messages.1.sources.0.type', 'library')
            ->assertJsonPath('data.messages.1.sources.0.label', 'Section 103');
        $this->assertStringContainsString('Whoever commits murder', $ai->lastPrompt());
        $this->assertStringContainsString('Hindi', $ai->requests[0]->system);
        $this->assertStringContainsString('देवनागरी लिपि में दें', $ai->lastPrompt(), 'the language is repeated after the material');

        // A section the library has no text of is answered by the server itself: no model is asked to describe it.
        $calls = count($ai->requests);
        $missing = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['action' => 'explain_law', 'params' => ['act' => 'IPC', 'section' => '420']])
            ->assertCreated()->assertJsonPath('data.messages.1.sources', [])
            ->assertJsonPath('data.messages.1.status', 'completed')
            ->assertJsonPath('data.messages.1.provider', 'library');
        $this->assertSame($calls, count($ai->requests));
        $this->assertStringContainsString('"IPC" की कोई प्रविष्टि नहीं है', $missing->json('data.messages.1.content'));

        // Free questions that name a library section get its text too.
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'धारा 318 भारतीय न्याय संहिता क्या है?'])->assertCreated();
        $this->assertStringContainsString('fraudulently or dishonestly', $ai->lastPrompt());

        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['action' => 'explain_law', 'params' => ['act' => 'BNS']])->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['action' => 'case_summary'])->assertUnprocessable()->assertJsonPath('code', 'ai_action_invalid');
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', [])->assertUnprocessable();
    }

    public function test_case_turns_count_against_the_user_limits(): void
    {
        $this->recordingAi();
        $this->aiSettings('mock', [], ['daily_request_limit' => 1]);
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'action' => 'court_questions'])->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'General question'])
            ->assertStatus(429)->assertJsonPath('code', 'ai_limit_reached');
        $this->assertSame(1, AiConversation::query()->count());
    }

    public function test_hearings_and_notes_are_part_of_the_case_material(): void
    {
        $ai = $this->recordingAi();
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        Hearing::factory()->create(['organization_id' => $case->organization_id, 'case_id' => $case->id, 'hearing_date' => '2026-11-02', 'purpose' => 'Framing of charges', 'notes' => 'Private prep note']);
        (new CaseNote)->forceFill(['case_id' => $case->id, 'author_id' => $advocate->id, 'visibility' => 'private', 'body' => 'Witness Ravi is unwell.'])->save();

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'action' => 'case_preparation'])->assertCreated();
        $this->assertStringContainsString('Framing of charges', $ai->lastPrompt());
        $this->assertStringContainsString('Witness Ravi is unwell.', $ai->lastPrompt());
        $this->assertStringContainsString('hearing preparation checklist', $ai->lastPrompt());
        $this->assertSame(1, AiMessage::query()->where('action', 'case_preparation')->where('role', 'assistant')->count());
    }
}
