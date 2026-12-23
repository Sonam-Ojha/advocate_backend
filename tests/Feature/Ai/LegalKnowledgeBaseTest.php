<?php

namespace Tests\Feature\Ai;

use App\Enums\PlatformRole;
use App\Models\AiRequest;
use App\Models\LegalImportRun;
use App\Models\LegalSource;
use App\Models\LegalSourceChunk;
use App\Services\Ai\Legal\Import\JudgmentText;
use App\Services\Ai\Legal\Import\LegalImports;
use App\Services\Ai\Legal\LegalLibraryImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\LegalAiTestHelpers;
use Tests\Support\LegalImportTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Indian legal knowledge base (Phase 10 extension): reusable import with
 * in-place updates, act status and amendments, the official act catalogue
 * (links only), judgment imports from the open datasets, and retrieval.
 */
class LegalKnowledgeBaseTest extends TestCase
{
    use AiTestHelpers, AuthTestHelpers, LegalAiTestHelpers, LegalImportTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private const JUDGMENT_LINES = [
        '[2024] 10 S.C.R. 108 : 2024 INSC 735',
        'Asha Devi v. State of Bihar',
        '(Criminal Appeal No. 1031 of 2015)',
        '25 September 2024',
        'The appellate court may reverse an acquittal only when the view of the trial court is perverse.',
        'An order of acquittal strengthens the presumption of innocence in favour of the accused person.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
        config(['legalworkspace.ai.library.open_data.min_text_characters' => 60]);
    }

    public function test_an_import_updates_an_entry_in_place_and_keeps_its_history_fields(): void
    {
        $importer = app(LegalLibraryImporter::class);
        $act = [
            ...$this->bnsAct(),
            'act_number' => '45',
            'enacted_on' => '2023-12-25',
            'commenced_on' => '2024-07-01',
            'status' => 'in_force',
            'amendments' => [[
                'title' => 'Example (Amendment) Act, 2025', 'act_number' => '7', 'year' => 2025, 'effective_on' => '2025-04-01',
                'sections' => ['318'], 'note' => 'Substituted sub-section (4).', 'source_url' => 'https://example.gov.in/amendment',
            ]],
        ];
        $act['sections'][1] = [...$act['sections'][1], 'status' => 'omitted', 'effective_from' => '2025-04-01', 'note' => 'Omitted by Act 7 of 2025.'];

        $first = $importer->import($act);
        $this->assertSame([1, 0, 0], [$first['created'], $first['updated'], $first['unchanged']]);
        $entry = $first['imported'][0];
        $this->assertSame([1, 'imported', 'manual', 'in_force'], [$entry->version, $entry->text_status, $entry->origin, $entry->status]);
        $this->assertNotNull($entry->verified_at);

        // The same content again changes nothing.
        $again = $importer->import($act);
        $this->assertSame([0, 0, 1], [$again['created'], $again['updated'], $again['unchanged']]);
        $this->assertSame(1, $entry->refresh()->version);

        // New content: same entry (uuid), next version, sections replaced.
        $act['sections'][0]['text'] = 'Whoever commits murder shall be punished with death or imprisonment for life.';
        $updated = $importer->import($act);
        $this->assertSame([0, 1, 1], [$updated['created'], $updated['updated'], $updated['replaced']]);
        $this->assertSame([$entry->uuid, 2], [$updated['imported'][0]->uuid, $updated['imported'][0]->version]);
        $this->assertSame(1, LegalSource::query()->count());
        $this->assertSame(2, $entry->sections()->count());

        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $this->withHeaders($this->bearer($admin))->getJson("/api/v1/admin/ai/library/{$entry->uuid}")->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.act_number', '45')
            ->assertJsonPath('data.commenced_on', '2024-07-01')
            ->assertJsonPath('data.sections.1.status', 'omitted')
            ->assertJsonPath('data.sections.1.effective_from', '2025-04-01')
            ->assertJsonPath('data.amendments.0.title', 'Example (Amendment) Act, 2025')
            ->assertJsonPath('data.amendments.0.sections', ['318']);
    }

    public function test_import_rules_name_fields_readably_and_refuse_text_in_a_link_only_entry(): void
    {
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $headers = $this->bearer($admin);

        $response = $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library', [...$this->bnsAct(), 'source_url' => null])->assertUnprocessable();
        $message = $response->json('errors')['sources.0.source_url'][0];
        $this->assertStringContainsString('source address', $message);
        $this->assertStringNotContainsString('sources.0', $message);

        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library', [...$this->bnsAct(), 'text_status' => 'link_only'])
            ->assertUnprocessable()->assertJsonValidationErrors(['sources.0.text_status'], 'errors');
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library', ['kind' => 'judgment', 'title' => 'A v. B', 'source_url' => 'https://example.gov.in/a'])
            ->assertUnprocessable()->assertJsonValidationErrors(['sources.0.citations'], 'errors');
        // A judgment without a reporter citation is accepted with its case number.
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library', ['kind' => 'judgment', 'title' => 'A v. B', 'case_number' => 'W.P.(C) 1/2024', 'source_url' => 'https://example.gov.in/a'])
            ->assertCreated()->assertJsonPath('data.created', 1)->assertJsonPath('data.run.type', 'file');
        $this->assertSame(0, LegalSource::query()->where('kind', 'act')->count());
    }

    public function test_the_act_catalogue_adds_official_links_without_text_and_never_verifies_a_citation(): void
    {
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/admin/ai/library/catalogue')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/ai/library/catalogue')->assertCreated()
            ->assertJsonPath('data.created', 14)->assertJsonPath('data.run.type', 'catalogue');

        $this->assertSame(14, LegalSource::query()->where('text_status', 'link_only')->where('origin', 'catalogue')->count());
        $this->assertSame(0, LegalSource::query()->has('sections')->count());
        $this->assertSame(0, LegalSource::query()->whereNotNull('verified_at')->count(), 'a link is not verified text');
        $this->assertSame(0, LegalSourceChunk::query()->count(), 'nothing to index');

        $ipc = LegalSource::query()->where('external_id', 'ipc-1860')->firstOrFail();
        $this->assertSame(['repealed', '2024-07-01', 'The Bharatiya Nyaya Sanhita, 2023', '45'], [$ipc->status, $ipc->repealed_on->toDateString(), $ipc->repealed_by, $ipc->act_number]);
        $bns = LegalSource::query()->where('external_id', 'bns-2023')->firstOrFail();
        $this->assertSame(['in_force', '2024-07-01', '2023-12-25'], [$bns->status, $bns->commenced_on->toDateString(), $bns->enacted_on->toDateString()]);
        foreach (LegalSource::query()->get() as $entry) {
            $this->assertMatchesRegularExpression('#^https://(indiacode\.gov\.in/act/[0-9a-f-]{36}|legislative\.gov\.in/constitution-of-india/)$#', $entry->source_url);
        }

        // Adding it again changes nothing.
        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/ai/library/catalogue')->assertCreated()
            ->assertJsonPath('data.created', 0)->assertJsonPath('data.unchanged', 14);

        // The library reports no act text, and the overview says what is only a link.
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/ai/library/overview')->assertOk()
            ->assertJsonPath('data.acts', ['with_text' => 0, 'link_only' => 14, 'repealed' => 3])
            ->assertJsonPath('data.catalogue.in_library', 14);
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/ai/library?status=repealed')->assertOk()->assertJsonCount(3, 'data.items');

        // An answer citing a catalogue act is not verified; it carries the act's status and official link
        // (section numbers from a model are shown only in the `judgments` mode; by default they are removed).
        config(['legalworkspace.ai.library.strict_references' => 'judgments']);
        $ai = $this->recordingAi('Murder was punishable under Section 302 of the Indian Penal Code. See Section 103 of the BNS.');
        $this->app['auth']->forgetGuards();
        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'What was the punishment for murder under the IPC?'])->assertCreated();
        $response->assertJsonPath('data.messages.1.verification', ['verified' => 0, 'not_verified' => 2]);
        $citations = collect($response->json('data.messages.1.citations'))->keyBy('section');
        $this->assertSame(['not_verified', 'repealed', 'link_only', 'The Bharatiya Nyaya Sanhita, 2023'], [
            $citations['302']['status'], $citations['302']['law']['status'], $citations['302']['law']['text_status'], $citations['302']['law']['repealed_by'],
        ]);
        $this->assertSame($ipc->source_url, $citations['302']['law']['url']);
        $this->assertArrayNotHasKey('source', $citations['302']);
        $this->assertSame('in_force', $citations['103']['law']['status']);
        // The model is told the act is repealed and that the library has no text of it.
        $this->assertStringContainsString('The Indian Penal Code, 1860 has been repealed with effect from 2024-07-01 by The Bharatiya Nyaya Sanhita, 2023', $ai->lastPrompt());
        $this->assertStringContainsString('has no text of The Indian Penal Code, 1860', $ai->lastPrompt());
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertJsonPath('data.library', ['acts' => 0, 'judgments' => 0]);
    }

    public function test_importing_an_acts_text_upgrades_its_catalogue_entry_and_a_link_never_replaces_text(): void
    {
        $imports = app(LegalImports::class);
        $imports->importCatalogue(null);
        $link = LegalSource::query()->where('external_id', 'bns-2023')->firstOrFail();

        // Text imported later (with permission): the same entry gains its sections and keeps the catalogue facts.
        $result = app(LegalLibraryImporter::class)->import($this->bnsAct());
        $this->assertSame(1, $result['updated']);
        $entry = $link->refresh();
        $this->assertSame(['imported', 'manual', 2, 'in_force', '45', '2024-07-01'], [
            $entry->text_status, $entry->origin, $entry->version, $entry->status, $entry->act_number, $entry->commenced_on->toDateString(),
        ]);
        $this->assertSame(2, $entry->sections()->count());
        $this->assertSame(14, LegalSource::query()->count());

        // Adding the catalogue again must not turn the text back into a link.
        $again = $imports->importCatalogue(null)['result'];
        $this->assertSame(14, $again['unchanged']);
        $this->assertSame(['imported', 2], [$entry->refresh()->text_status, $entry->sections()->count()]);

        $this->recordingAi('Section 103 of the BNS punishes murder.');
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Murder under BNS?'])->assertCreated()
            ->assertJsonPath('data.messages.1.citations.0.status', 'verified')
            ->assertJsonPath('data.messages.1.citations.0.law.text_status', 'imported');
    }

    public function test_supreme_court_judgments_are_imported_from_the_open_dataset_only_when_their_text_checks_out(): void
    {
        $pdf = 'data/pdf/year=2024/english/';
        $meta = 'metadata/json/year=2024/';
        $this->fakeBucket(self::SC_BUCKET, [
            $pdf => $this->bucketListing([
                ['key' => $pdf.'2024_10_108_125_EN.pdf', 'etag' => 'v1'],
                ['key' => $pdf.'2024_10_126_149_EN.pdf'],
                ['key' => $pdf.'2024_10_150_153_EN.pdf'],
                ['key' => $pdf.'2024_10_154_160_EN.pdf'],
                ['key' => $pdf.'english.index.json'],
            ]),
        ], [
            $meta.'2024_10_108_125.json' => [$this->supremeCourtRecord('Asha Devi versus State of Bihar', '2024 INSC 735', '[2024] 10 S.C.R. 108', '25-09-2024', 'CRIMINAL APPEAL No. 1031/2015')],
            $pdf.'2024_10_108_125_EN.pdf' => [$this->pdfWithText(self::JUDGMENT_LINES), 'v1'],
            // The PDF is another judgment: refused.
            $meta.'2024_10_126_149.json' => [$this->supremeCourtRecord('Ravi Kumar versus Union of India', '2024 INSC 748', '[2024] 10 S.C.R. 126', '30-09-2024', 'CIVIL APPEAL No. 8617/2013')],
            $pdf.'2024_10_126_149_EN.pdf' => [$this->pdfWithText(self::JUDGMENT_LINES)],
            // A scanned PDF without a text layer: refused.
            $meta.'2024_10_150_153.json' => [$this->supremeCourtRecord('Mohan Lal versus State of Punjab', '2024 INSC 749', '[2024] 10 S.C.R. 150', '30-09-2024', 'CIVIL APPEAL No. 1/2024')],
            $pdf.'2024_10_150_153_EN.pdf' => [$this->pdfWithText(['x'])],
            // No metadata record: refused.
            $pdf.'2024_10_154_160_EN.pdf' => [$this->pdfWithText(self::JUDGMENT_LINES)],
        ]);
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $headers = $this->bearer($admin);

        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/imports', ['type' => 'sc_open_data', 'year' => 1900, 'limit' => 5])->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/imports', ['type' => 'elsewhere', 'year' => 2024, 'limit' => 5])->assertUnprocessable();

        $run = $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/imports', ['type' => 'sc_open_data', 'year' => 2024, 'limit' => 10])
            ->assertStatus(202)->json('data.uuid');
        $this->withHeaders($headers)->getJson("/api/v1/admin/ai/library/imports/{$run}")->assertOk()
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.requested', 4)
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.failed', 3)
            ->assertJsonPath('data.errors', [
                ['item' => '2024/2024_10_126_149', 'code' => 'text_mismatch'],
                ['item' => '2024/2024_10_150_153', 'code' => 'text_too_short'],
                ['item' => '2024/2024_10_154_160', 'code' => 'metadata_invalid'],
            ]);

        // Only the judgment whose text matched its record exists.
        $this->assertSame(1, LegalSource::query()->count());
        $entry = LegalSource::query()->firstOrFail();
        $this->assertSame([
            'Asha Devi v. State of Bihar', ['2024 INSC 735', '[2024] 10 S.C.R. 108'], 'Supreme Court of India', '2024-09-25', 'CRIMINAL APPEAL No. 1031/2015',
            'A. JUDGE, B. JUDGE', 'sc_open_data', '2024/2024_10_108_125', 'v1', 'CC-BY-4.0', 'imported',
        ], [
            $entry->title, $entry->citations, $entry->court, $entry->decided_on->toDateString(), $entry->case_number,
            $entry->bench, $entry->origin, $entry->external_id, $entry->remote_version, $entry->license, $entry->text_status,
        ]);
        $this->assertSame(self::SC_BUCKET.'/data/pdf/year=2024/english/2024_10_108_125_EN.pdf', $entry->source_url);
        $this->assertStringContainsString('reverse an acquittal', $entry->body);
        $this->assertStringContainsString('Issue for Consideration', $entry->summary);
        $this->assertNotNull($entry->verified_at);
        $this->assertGreaterThan(0, $entry->chunks()->count(), 'split into passages for retrieval');

        // Its neutral citation now verifies an answer, with the link to where the text came from.
        config(['legalworkspace.ai.library.strict_references' => 'all']);
        $this->recordingAi('The rule is restated in 2024 INSC 735. Compare 2024 INSC 748.');
        $advocate = $this->practiceOwner();
        $this->app['auth']->forgetGuards();
        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Reversal of acquittal?'])->assertCreated();
        $citations = collect($response->json('data.messages.1.citations'))->keyBy('text');
        $this->assertSame(['verified', $entry->uuid, $entry->source_url], [$citations['2024 INSC 735']['status'], $citations['2024 INSC 735']['source']['uuid'], $citations['2024 INSC 735']['source']['url']]);
        // The citation the library does not hold is not shown at all (ReferenceGuard).
        $this->assertArrayNotHasKey('2024 INSC 748', $citations->all());
        $this->assertStringStartsWith('The rule is restated in 2024 INSC 735.', $response->json('data.messages.1.content'));
        $this->assertStringNotContainsString('748', $response->json('data.messages.1.content'));
        $this->assertStringContainsString('1 line(s) of the AI answer were removed', $response->json('data.messages.1.content'));

        // Update check: nothing changed at the source. (Phase 16: the admin signs in again — a web session, not a token.)
        $headers = $this->bearer($admin);
        $check = $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/check-updates')->assertStatus(202)->json('data.uuid');
        $this->withHeaders($headers)->getJson("/api/v1/admin/ai/library/imports/{$check}")
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.unchanged', 1)->assertJsonPath('data.updated', 0);

        // The file changed at the source: the entry is re-imported in place.
        $lines = self::JUDGMENT_LINES;
        $lines[] = 'Corrected under the order dated 01 October 2024.';
        $this->fakeBucket(self::SC_BUCKET, [], [
            $meta.'2024_10_108_125.json' => [$this->supremeCourtRecord('Asha Devi versus State of Bihar', '2024 INSC 735', '[2024] 10 S.C.R. 108', '25-09-2024', 'CRIMINAL APPEAL No. 1031/2015')],
            $pdf.'2024_10_108_125_EN.pdf' => [$this->pdfWithText($lines), 'v2'],
        ]);
        $check = $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/check-updates')->assertStatus(202)->json('data.uuid');
        $this->withHeaders($headers)->getJson("/api/v1/admin/ai/library/imports/{$check}")->assertJsonPath('data.updated', 1)->assertJsonPath('data.unchanged', 0);
        $fresh = $entry->fresh();
        $this->assertSame([$entry->uuid, 2, 'v2'], [$fresh->uuid, $fresh->version, $fresh->remote_version]);
        $this->assertStringContainsString('Corrected under the order', $fresh->body);

        $this->withHeaders($headers)->getJson('/api/v1/admin/ai/library/imports')->assertOk()->assertJsonCount(3, 'data.items');
    }

    public function test_high_court_judgments_take_their_date_from_the_order_itself(): void
    {
        $folder = 'year=2024/court=7_26/bench=dhcdb';
        $this->fakeBucket(self::HC_BUCKET, [
            "data/pdf/{$folder}/" => $this->bucketListing([
                ['key' => "data/pdf/{$folder}/DLHC010000612024_1_2024-02-08.pdf", 'size' => 180000],
                ['key' => "data/pdf/{$folder}/DLHC010000992024_1_2024-03-01.pdf", 'size' => 20000],
            ]),
            'data/pdf/year=2024/court=7_26/' => $this->bucketListing([], ["data/pdf/{$folder}/"]),
        ], [
            "metadata/json/{$folder}/DLHC010000612024_1_2024-02-08.json" => [$this->highCourtRecord('W.P.(CRL)/28/2024 of SURJEET SINGH Vs STATE (NCT OF DELHI)', 'A. JUDGE', 'DLHC010000612024', '05-01-2024')],
            "data/pdf/{$folder}/DLHC010000612024_1_2024-02-08.pdf" => [$this->pdfWithText([
                'IN THE HIGH COURT OF DELHI AT NEW DELHI', 'W.P.(CRL) 28/2024', 'SURJEET SINGH versus STATE (NCT OF DELHI)',
                'The petition is listed again; the earlier order dated 05.01.2024 is recalled.', 'FEBRUARY 8, 2024',
            ])],
        ]);
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $headers = $this->bearer($admin);

        $this->withHeaders($headers)->getJson('/api/v1/admin/ai/library/import-options')->assertOk()
            ->assertJsonPath('data.sources', ['sc_open_data', 'hc_open_data'])->assertJsonCount(25, 'data.high_courts');
        $this->withHeaders($headers)->getJson('/api/v1/admin/ai/library/import-options/benches?year=2024&court=7_26')->assertOk()->assertJsonPath('data.benches', ['dhcdb']);
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/imports', ['type' => 'hc_open_data', 'year' => 2024, 'court' => '99_99', 'bench' => 'x', 'limit' => 5])->assertUnprocessable();

        // Small files (short orders) are skipped when a minimum size is asked for.
        $run = $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/imports', [
            'type' => 'hc_open_data', 'year' => 2024, 'court' => '7_26', 'bench' => 'dhcdb', 'limit' => 5, 'min_size_kb' => 100,
        ])->assertStatus(202)->json('data.uuid');
        $this->withHeaders($headers)->getJson("/api/v1/admin/ai/library/imports/{$run}")
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.requested', 1)->assertJsonPath('data.created', 1);

        $entry = LegalSource::query()->firstOrFail();
        $this->assertSame(['SURJEET SINGH v. STATE (NCT OF DELHI)', 'W.P.(CRL)/28/2024', 'High Court of Delhi', 'A. JUDGE', null], [
            $entry->title, $entry->case_number, $entry->court, $entry->bench, $entry->citations,
        ]);
        // The portal's "Decision Date" (5 January) is another order's; the file's own date is stated in its text.
        $this->assertSame('2024-02-08', $entry->decided_on->toDateString());

        $this->assertTrue(JudgmentText::mentionsDate('Pronounced on: 9th April, 2024', '2024-04-09'));
        $this->assertTrue(JudgmentText::mentionsDate('dated 09/04/2024', '2024-04-09'));
        $this->assertFalse(JudgmentText::mentionsDate('dated 19.04.2024', '2024-04-09'));
    }

    public function test_only_one_import_runs_at_a_time_and_an_unreachable_source_fails_the_run(): void
    {
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $headers = $this->bearer($admin);

        Queue::fake();
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/imports', ['type' => 'sc_open_data', 'year' => 2024, 'limit' => 2])
            ->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/library/check-updates')->assertStatus(409)->assertJsonPath('code', 'library_import_busy');
        $this->withHeaders($headers)->getJson('/api/v1/admin/ai/library/overview')->assertJsonPath('data.active_run.status', 'queued');

        Http::fake([self::SC_BUCKET.'/*' => Http::response('down', 503)]);
        $run = app(LegalImports::class)->run(LegalImportRun::query()->firstOrFail());
        $this->assertSame([LegalImportRun::STATUS_FAILED, [['item' => null, 'code' => 'source_unreachable']]], [$run->status, $run->errors]);
        $this->assertSame(0, LegalSource::query()->count());

        $advocate = $this->practiceOwner();
        $this->app['auth']->forgetGuards();
        foreach (['overview', 'imports', 'import-options'] as $path) {
            $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/admin/ai/library/{$path}")->assertForbidden();
        }
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/admin/ai/library/reindex')->assertForbidden();
    }

    public function test_general_questions_are_answered_from_the_best_matching_library_passages_in_english_and_hindi(): void
    {
        $this->aiProvider('ollama', ['model' => 'llama3.2', 'base_url' => 'http://localhost:11434', 'enabled' => true]);
        $this->fakeEmbeddings(['acquittal', 'cheque', 'tenant']);
        $ai = $this->recordingAi('An acquittal is reversed only when the trial court view is perverse (2024 INSC 735).');
        $imports = app(LegalImports::class);
        $imports->importPayload(['sources' => [
            [
                'kind' => 'judgment', 'title' => 'Asha Devi v. State of Bihar', 'citations' => ['2024 INSC 735'], 'court' => 'Supreme Court of India',
                'decided_on' => '2024-09-25', 'source_url' => 'https://example.gov.in/asha.pdf',
                'body' => 'The appellate court may reverse an acquittal only when the view of the trial court is perverse.',
            ],
            [
                'kind' => 'judgment', 'title' => 'Landlord v. Occupier', 'citations' => ['2024 INSC 900'], 'court' => 'Supreme Court of India',
                'source_url' => 'https://example.gov.in/rent.pdf', 'body' => 'A tenant holding over after the lease ends is liable to pay mesne profits.',
            ],
        ]], null);
        $this->assertSame(2, LegalSource::query()->whereNotNull('indexed_at')->count());
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $response = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'When can an acquittal be reversed on appeal?'])->assertCreated();
        $prompt = $ai->lastPrompt();
        $this->assertStringContainsString('[Library 1] Asha Devi v. State of Bihar (2024 INSC 735; Supreme Court of India; decided 2024-09-25)', $prompt);
        $this->assertStringContainsString('Source: https://example.gov.in/asha.pdf', $prompt);
        $this->assertStringNotContainsString('mesne profits', $prompt, 'an unrelated judgment is not given to the model');
        $response->assertJsonPath('data.messages.1.sources.0.type', 'library')
            ->assertJsonPath('data.messages.1.sources.0.label', '2024 INSC 735')
            ->assertJsonPath('data.messages.1.sources.0.url', 'https://example.gov.in/asha.pdf')
            ->assertJsonPath('data.messages.1.citations.0.status', 'verified');

        // Nothing in the library is close to the question: no passage is forced on the model.
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'How is a company wound up voluntarily?'])->assertCreated()
            ->assertJsonPath('data.messages.1.sources', []);
        $this->assertStringNotContainsString('LEGAL REFERENCE LIBRARY', $ai->lastPrompt());

        // A Hindi question is first turned into English search terms by the local model, then searched.
        $ai->answer = 'When can an appellate court reverse an acquittal?';
        $before = count($ai->requests);
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'अपील में दोषमुक्ति कब पलटी जा सकती है?', 'language' => 'hi'])->assertCreated()
            ->assertJsonPath('data.messages.1.sources.0.label', '2024 INSC 735');
        $this->assertSame(2, count($ai->requests) - $before, 'one call for the search terms, one for the answer');
        $this->assertStringContainsString('translate questions about Indian law', $ai->requests[$before]->system);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/embed') && $r['input'] === ['search_query: When can an appellate court reverse an acquittal?']);
        $this->assertSame(1, AiRequest::query()->where('purpose', AiRequest::PURPOSE_SEARCH_QUERY)->count());
        // The search step is not a turn: it does not count against the advocate's limits.
        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertJsonPath('data.usage.daily.requests', 3);
    }

    public function test_without_embeddings_the_library_is_searched_by_keywords(): void
    {
        $ai = $this->recordingAi();
        app(LegalImports::class)->importPayload([
            'kind' => 'judgment', 'title' => 'Landlord v. Occupier', 'citations' => ['2024 INSC 900'], 'source_url' => 'https://example.gov.in/rent.pdf',
            'body' => 'A tenant holding over after the lease ends is liable to pay mesne profits to the landlord.',
        ], null);
        $this->assertSame(1, LegalSourceChunk::query()->whereNull('embedding')->count());
        $this->assertNull(LegalSource::query()->firstOrFail()->indexed_at, 'not marked indexed without embeddings');
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Is a tenant liable for mesne profits after the lease?'])->assertCreated()
            ->assertJsonPath('data.messages.1.sources.0.title', 'Landlord v. Occupier');
        $this->assertStringContainsString('mesne profits', $ai->lastPrompt());
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'What is the procedure for adoption?'])->assertCreated()
            ->assertJsonPath('data.messages.1.sources', []);
        Http::assertNothingSent();

        // Re-index reports honestly that embeddings were not available.
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $this->app['auth']->forgetGuards();
        $run = $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/ai/library/reindex')->assertStatus(202)->json('data.uuid');
        $this->withHeaders($this->bearer($admin))->getJson("/api/v1/admin/ai/library/imports/{$run}")
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.errors.0.code', 'embeddings_unavailable');
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/ai/library/overview')
            ->assertJsonPath('data.index.sources', 1)->assertJsonPath('data.index.indexed', 0)->assertJsonPath('data.index.embeddings_available', false);
    }

    public function test_a_provision_the_library_has_no_text_of_is_answered_by_the_server_not_by_a_model(): void
    {
        // The strict rule is off by default (AI_LIBRARY_STRICT_STATUTES); this test covers it switched on.
        config(['legalworkspace.ai.library.strict_statutes' => true]);
        $ai = $this->recordingAi('Section 210 says something a model made up.');
        app(LegalImports::class)->importCatalogue(null);
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);
        $ask = fn (array $body) => $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', $body)->assertCreated();

        // No act named, Hindi typed in Roman script.
        $bare = $ask(['content' => 'dhara 210 kya hai', 'language' => 'hi'])
            ->assertJsonPath('data.messages.1.status', 'completed')
            ->assertJsonPath('data.messages.1.provider', 'library')
            ->assertJsonPath('data.messages.1.sources', []);
        $this->assertStringContainsString('धारा 210 — किस अधिनियम की?', $bare->json('data.messages.1.content'));
        $this->assertStringNotContainsString('made up', $bare->json('data.messages.1.content'));

        // An act the library only links to, and which is repealed: the link and the repeal, never the wording.
        $ipc = $ask(['content' => 'What was the punishment for murder under section 302 of the Indian Penal Code?'])
            ->assertJsonPath('data.messages.1.provider', 'library')
            ->assertJsonPath('data.messages.1.provider_label', 'the reference library (not written by AI)')
            ->assertJsonPath('data.messages.1.citations.0.status', 'not_verified')
            ->assertJsonPath('data.messages.1.citations.0.law.text_status', 'link_only')
            ->assertJsonPath('data.messages.1.citations.0.law.status', 'repealed');
        $text = $ipc->json('data.messages.1.content');
        $this->assertStringContainsString('I cannot state what Section 302 of The Indian Penal Code, 1860 says', $text);
        $this->assertStringContainsString('https://indiacode.gov.in/act/', $text);
        $this->assertStringContainsString('repealed with effect from 1 July 2024 by The Bharatiya Nyaya Sanhita, 2023', $text);

        // The act named without capitals; an act the library does not know; the prepared task.
        $this->assertStringContainsString('Section 138 of The Negotiable Instruments Act, 1881', $ask(['content' => 'what does section 138 of the negotiable instruments act say'])->json('data.messages.1.content'));
        $this->assertStringContainsString('no entry for "Limitation Act"', $ask(['content' => 'Explain Section 5 of the Limitation Act'])->json('data.messages.1.content'));
        $ask(['action' => 'explain_law', 'params' => ['act' => 'BNS', 'section' => '103']])->assertJsonPath('data.messages.1.provider', 'library');
        $this->assertStringContainsString('अनुच्छेद 21', $ask(['content' => 'अनुच्छेद 21 क्या है?', 'language' => 'hi'])->json('data.messages.1.content'));

        // None of this reached a model or counted against the advocate's limits.
        $this->assertCount(0, $ai->requests);
        $this->assertSame(0, AiRequest::query()->count());

        // Streamed: the same answer, as one piece.
        $stream = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'dhara 210 kya hai'], ['Accept' => 'text/event-stream'])->assertOk();
        $this->assertStringContainsString('Section 210', $stream->streamedContent());
        $this->assertStringContainsString('event: done', $stream->streamedContent());
        $this->assertCount(0, $ai->requests);

        // A wider question goes to the model, which is told not to describe the provision.
        $ask(['content' => 'My client is charged under section 302 IPC. Which grounds for bail can I argue before the Sessions Court?'])
            ->assertJsonPath('data.messages.1.provider', 'mock');
        $this->assertCount(1, $ai->requests);
        $this->assertStringContainsString('The reference library holds no text of Section 302 of The Indian Penal Code, 1860: do not state, quote or paraphrase what it says', $ai->lastPrompt());
        $this->assertStringContainsString('has been repealed with effect from 2024-07-01', $ai->lastPrompt());

        // The rule can be switched off (AI_LIBRARY_STRICT_STATUTES=false).
        config(['legalworkspace.ai.library.strict_statutes' => false]);
        $ask(['content' => 'dhara 210 kya hai'])->assertJsonPath('data.messages.1.provider', 'mock');
    }

    public function test_by_default_any_legal_question_is_answered_by_the_model_from_its_knowledge(): void
    {
        $ai = $this->recordingAi('Section 376 of the Indian Penal Code punishes rape; it is now section 64 of the Bharatiya Nyaya Sanhita, 2023. See Gurbaksh Singh Sibbia v. State of Punjab.');
        app(LegalImports::class)->importCatalogue(null);
        $advocate = $this->practiceOwner();

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'dhara 376 kya hai'])
            ->assertCreated()
            ->assertJsonPath('data.messages.1.status', 'completed')
            ->assertJsonPath('data.messages.1.provider', 'mock');
        $this->assertCount(1, $ai->requests);
        $this->assertStringContainsString('answer fully from your own knowledge', $ai->requests[0]->system);
        $this->assertStringNotContainsString('do not reproduce or paraphrase it from memory', $ai->requests[0]->system);
        $this->assertStringNotContainsString('do not state, quote or paraphrase what it says', $ai->lastPrompt());
        // Nothing is removed from the answer; what the library cannot check is only marked "not verified".
        $this->assertStringContainsString('Gurbaksh Singh Sibbia', $response->json('data.messages.1.content'));
    }

    public function test_library_labels_become_exact_references_and_party_names_match_whole_words_only(): void
    {
        $this->aiProvider('ollama', ['model' => 'llama3.2', 'base_url' => 'http://localhost:11434', 'enabled' => true]);
        $this->fakeEmbeddings(['acquittal', 'tenant', 'theft']);
        $ai = $this->recordingAi('Yes. An acquittal is reversed only when the view is perverse [Library 1]. The threshold is high [Library 1]. See also [Library 7] Ram v. State; compare State v. Kumar.');
        app(LegalImports::class)->importPayload(['sources' => [
            [
                'kind' => 'judgment', 'title' => 'Vijay Singh @ Vijay Kr. Sharma v. The State of Bihar', 'citations' => ['2024 INSC 735'], 'court' => 'Supreme Court of India',
                'source_url' => 'https://example.gov.in/vijay.pdf', 'body' => 'The appellate court may reverse an acquittal only when the view of the trial court is perverse.',
            ],
            [
                'kind' => 'judgment', 'title' => 'Sitaram v. State of Uttar Pradesh', 'citations' => ['2024 INSC 800'], 'court' => 'Supreme Court of India',
                'source_url' => 'https://example.gov.in/sitaram.pdf', 'body' => 'A tenant holding over after the lease ends is liable to pay mesne profits.',
            ],
            [
                'kind' => 'judgment', 'title' => 'State v. Kumar Singh', 'citations' => ['2024 INSC 801'], 'court' => 'Supreme Court of India',
                'source_url' => 'https://example.gov.in/kumar-singh.pdf', 'body' => 'A conviction for theft needs proof of dishonest intention.',
            ],
            [
                'kind' => 'judgment', 'title' => 'State v. Kumar Das', 'citations' => ['2024 INSC 802'], 'court' => 'Supreme Court of India',
                'source_url' => 'https://example.gov.in/kumar-das.pdf', 'body' => 'A conviction for theft needs proof that the property was moved.',
            ],
        ]], null);
        $advocate = $this->practiceOwner();
        // Matching on its own: by default the two names the library cannot confirm would be removed (ReferenceGuardTest).
        config(['legalworkspace.ai.library.strict_references' => 'off']);

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'When can an acquittal be reversed on appeal?'])->assertCreated();
        $this->assertStringContainsString('write the label of the text it comes from in square brackets', $ai->lastPrompt());

        // The model wrote labels; the server wrote the title and citation (in full once, then the citation); an unknown label is dropped.
        $this->assertSame(
            'Yes. An acquittal is reversed only when the view is perverse (Vijay Singh @ Vijay Kr. Sharma v. The State of Bihar, 2024 INSC 735). '
            .'The threshold is high (2024 INSC 735). See also Ram v. State; compare State v. Kumar.',
            $response->json('data.messages.1.content'),
        );
        $citations = collect($response->json('data.messages.1.citations'))->keyBy('text');
        $this->assertSame('verified', $citations['Vijay Singh @ Vijay Kr. Sharma v. The State of Bihar']['status']);
        $this->assertSame('verified', $citations['2024 INSC 735']['status']);
        // "Ram v. State" is not "Sitaram v. State of Uttar Pradesh"; "State v. Kumar" fits two entries, so it verifies neither.
        $this->assertSame('not_verified', $citations['Ram v. State']['status']);
        $this->assertSame('not_verified', $citations['State v. Kumar']['status']);
    }
}
