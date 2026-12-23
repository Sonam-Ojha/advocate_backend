<?php

namespace Tests\Feature\Ai;

use App\Models\AiRequest;
use App\Services\Ai\Legal\ReferenceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\LegalAiTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * No reference from a model's memory (docs/LEGAL_KNOWLEDGE_BASE.md "Never fabricated"):
 * a sentence citing a section or a judgment that is neither verified, nor in the
 * material given, nor in the question is removed by the server.
 */
class ReferenceGuardTest extends TestCase
{
    use AiTestHelpers, AuthTestHelpers, LegalAiTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->useMockAi();
        // These tests cover the removal rule itself, which is off by default (AI_LIBRARY_STRICT_REFERENCES).
        config(['legalworkspace.ai.library.strict_references' => 'all']);
    }

    /** @return list<string> the text of every delta of a streamed answer, in order */
    private function deltas(TestResponse $response): array
    {
        preg_match_all('/^event: delta\ndata: (.+)$/m', $response->streamedContent(), $m);

        return array_map(fn (string $json) => json_decode($json, true)['text'], $m[1]);
    }

    public function test_judgments_and_sections_from_a_models_memory_are_removed_from_the_answer(): void
    {
        $this->recordingAi(implode("\n", [
            'Anticipatory bail protects a person who fears arrest. It is granted by the Sessions Court or the High Court.',
            'The leading case is Gurbaksh Singh Sibbia v. State of Punjab, (1980) 2 SCC 565. It held that no rigid limits apply.',
            'Under Section 438 of the Code of Criminal Procedure the court may impose conditions.',
            'Section 302 IPC is a serious charge, so the court looks at the role of the accused.',
            'The court also weighs the risk of the accused fleeing.',
        ]));
        $advocate = $this->practiceOwner();

        $response = $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/ai/conversations', ['content' => 'My client fears arrest under section 302 IPC. How does anticipatory bail work?'])->assertCreated();
        $content = $response->json('data.messages.1.content');

        // What cited from memory is gone, with the rest of its line; the rest of the answer stays.
        $this->assertStringContainsString('Anticipatory bail protects a person who fears arrest.', $content);
        $this->assertStringContainsString('The court also weighs the risk of the accused fleeing.', $content);
        $this->assertStringNotContainsString('Sibbia', $content);
        $this->assertStringNotContainsString('no rigid limits', $content);
        $this->assertStringNotContainsString('438', $content);
        $this->assertStringContainsString('2 line(s) of the AI answer were removed', $content);
        // A section the advocate named stays, marked not verified.
        $this->assertStringContainsString('Section 302 IPC is a serious charge', $content);
        $citations = collect($response->json('data.messages.1.citations'))->keyBy('text');
        $this->assertSame(['Section 302 IPC'], $citations->keys()->all());
        $this->assertSame('not_verified', $citations['Section 302 IPC']['status']);
        $response->assertJsonPath('data.messages.1.verification', ['verified' => 0, 'not_verified' => 1]);

        // The provider call is still recorded; the stored answer is the filtered one.
        $this->assertSame(1, AiRequest::query()->where('status', 'succeeded')->count());
        $uuid = $response->json('data.conversation.uuid');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/ai/conversations/{$uuid}")->assertOk()->assertJsonPath('data.messages.1.content', $content);
    }

    public function test_an_answer_made_of_invented_judgments_is_not_shown(): void
    {
        // What the local model really wrote for this question during the live check: three judgments that do not exist.
        $this->recordingAi(implode("\n", [
            'अग्रिम जमानत पर सर्वोच्च न्यायालय के तीन प्रमुख निर्णय निम्नलिखित हैं:',
            '1. **राजे राम मंदिर मिशन ट्रस्ट वी. एस. एस. सी और अन्य व. यू. (2019) 12 स.C.T. 769**: इस मामले में, सर्वोच्च न्यायालय ने अग्रिम जमानत की अनुमति दी और कहा कि कानून की व्याख्या करने का दायित्व कोर्ट में है।',
            '2. **जगदीश सिंह vs. भारत (2012) 8 स.C.T. 438**: इस मामले में, सर्वोच्च न्यायालय ने कहा कि अदालत को यह सुनिश्चित करना चाहिए कि जमानत की मांग वास्तविक है।',
            '3. **अरुणा केसरी बनाम दिल्ली जिला अदालत**: इस मामले में, सर्वोच्च न्यायालय ने कहा कि अदालत को सावधानी बरतनी चाहिए।',
            'ये निर्णय अग्रिम जमानत की प्रक्रिया को समझाने में मदद करते हैं।',
        ]));
        $advocate = $this->practiceOwner();

        $response = $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/ai/conversations', ['language' => 'hi', 'content' => 'अग्रिम जमानत पर सर्वोच्च न्यायालय के तीन प्रमुख निर्णय बताइए।'])->assertCreated();
        $content = $response->json('data.messages.1.content');

        $this->assertStringStartsWith('AI का उत्तर नहीं दिखाया गया है।', $content);
        foreach (['राजे राम', 'जगदीश', 'अरुणा', '769', 'स.C.T.'] as $invented) {
            $this->assertStringNotContainsString($invented, $content);
        }
        $response->assertJsonPath('data.messages.1.citations', [])->assertJsonPath('data.messages.1.status', 'completed');
    }

    public function test_a_judgment_in_the_library_or_in_the_question_stays(): void
    {
        $this->importLibrary(['kind' => 'judgment', 'title' => 'Justice K.S. Puttaswamy v. Union of India', 'citations' => ['(2017) 10 SCC 1'],
            'court' => 'Supreme Court of India', 'decided_on' => '2017-08-24', 'source_url' => 'https://main.sci.gov.in/judgments']);
        $this->recordingAi("Privacy is a fundamental right, see (2017) 10 SCC 1. Maneka Gandhi v. Union of India is the case you asked about.\n"
            .'Compare Kharak Singh v. State of U.P., AIR 1963 SC 1295.');
        $advocate = $this->practiceOwner();

        $response = $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/ai/conversations', ['content' => 'Is privacy a fundamental right? How does Maneka Gandhi v. Union of India matter?'])->assertCreated();
        $content = $response->json('data.messages.1.content');

        $this->assertStringContainsString('see (2017) 10 SCC 1. Maneka Gandhi v. Union of India is the case you asked about.', $content);
        $this->assertStringNotContainsString('Kharak Singh', $content);
        $citations = collect($response->json('data.messages.1.citations'))->keyBy('text');
        $this->assertSame('verified', $citations['(2017) 10 SCC 1']['status']);
        $this->assertSame('not_verified', $citations['Maneka Gandhi v. Union of India']['status']);
        $this->assertCount(2, $citations);
    }

    public function test_a_streamed_answer_never_shows_a_reference_from_memory(): void
    {
        $this->recordingAi(implode("\n", [
            'Anticipatory bail protects a person who fears arrest and it is granted by the Sessions Court or by the High Court after hearing the public prosecutor.',
            'The leading case is Gurbaksh Singh Sibbia v. State of Punjab. It held that no rigid limits apply.',
            'The court also weighs the risk of the accused fleeing.',
        ]));
        $advocate = $this->practiceOwner();

        $response = $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/ai/conversations', ['content' => 'How does anticipatory bail work?'], ['Accept' => 'text/event-stream'])->assertOk();
        $deltas = $this->deltas($response);
        $shown = implode('', $deltas);

        // Plain text still arrives in pieces while the model writes.
        $this->assertGreaterThan(3, count($deltas));
        $this->assertStringContainsString('after hearing the public prosecutor.', $shown);
        $this->assertStringContainsString('The court also weighs the risk of the accused fleeing.', $shown);
        // Nothing of the invented case was ever sent, not even its first words.
        foreach (['Gurbaksh', 'Sibbia', 'Punjab', 'no rigid limits'] as $invented) {
            $this->assertStringNotContainsString($invented, $shown);
        }
        $this->assertSame(1, preg_match('/event: done\ndata: (.+)/', $response->streamedContent(), $m));
        $done = json_decode($m[1], true)['message']['content'];
        $this->assertStringNotContainsString('Sibbia', $done);
        $this->assertStringContainsString('1 line(s) of the AI answer were removed', $done);
    }

    public function test_the_rule_can_be_limited_to_judgments_or_switched_off(): void
    {
        $answer = "Under Section 438 of the Code of Criminal Procedure the court may impose conditions.\nSee Gurbaksh Singh Sibbia v. State of Punjab.\nThe court weighs the risk of flight.";
        $advocate = $this->practiceOwner();
        $ask = function () use ($advocate, $answer) {
            $this->recordingAi($answer);
            $this->app['auth']->forgetGuards();

            return $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'How does anticipatory bail work?'])->assertCreated()->json('data.messages.1');
        };

        config(['legalworkspace.ai.library.strict_references' => 'judgments']);
        $message = $ask();
        $this->assertStringContainsString('Section 438 of the Code of Criminal Procedure', $message['content']);
        $this->assertStringNotContainsString('Sibbia', $message['content']);
        $this->assertSame(['not_verified'], array_column($message['citations'], 'status'));

        config(['legalworkspace.ai.library.strict_references' => 'off']);
        $message = $ask();
        $this->assertSame($answer, $message['content']);
        $this->assertSame(['not_verified', 'not_verified'], array_column($message['citations'], 'status'));
    }

    public function test_sentences_keep_party_names_in_one_piece(): void
    {
        $this->assertSame(
            ['M/s. Alpha Corp. v. Beta & Ors. was decided in 2019. ', 'The rule is strict.'],
            ReferenceGuard::sentences('M/s. Alpha Corp. v. Beta & Ors. was decided in 2019. The rule is strict.'),
        );
        $this->assertSame(['पहला वाक्य है। ', 'दूसरा वाक्य है।'], ReferenceGuard::sentences('पहला वाक्य है। दूसरा वाक्य है।'));
        $this->assertSame(["1. First point.\n", '2. Second point.'], ReferenceGuard::sentences("1. First point.\n2. Second point."));
    }
}
