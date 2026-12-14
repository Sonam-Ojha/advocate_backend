<?php

namespace Tests\Feature\Admin;

use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\AdvocateVerificationDocument;
use App\Models\AdvocateVerificationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\PeopleTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group A: manual advocate verification (advocate side, admin queue, documents, decisions, re-verification). */
class VerificationTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, DocumentTestHelpers, PeopleTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Storage::fake('verification');
    }

    /** @param list<array{0: UploadedFile, 1: string}> $files */
    private function submit(User $advocate, array $files = [], array $overrides = []): TestResponse
    {
        $files = $files ?: [[$this->pdfFile('enrollment.pdf'), 'enrollment_certificate'], [$this->pngFile('bar-id.png'), 'bar_id_card']];

        return $this->withHeaders($this->bearer($advocate))->post('/api/v1/account/verification', [
            'bar_council' => 'Bar Council of Delhi',
            'enrollment_number' => 'D/1234/2018',
            'enrollment_date' => '2018-07-01',
            'name_on_roll' => 'Asha Verma',
            'note' => 'Enrolled in 2018.',
            'documents' => array_map(fn ($f) => ['file' => $f[0], 'kind' => $f[1]], $files),
            ...$overrides,
        ], ['Accept' => 'application/json']);
    }

    private function requestOf(User $advocate): AdvocateVerificationRequest
    {
        return AdvocateVerificationRequest::query()->where('user_id', $advocate->id)->latest('id')->firstOrFail();
    }

    public function test_an_advocate_submits_a_request_with_documents_and_sees_it_pending(): void
    {
        $advocate = $this->advocateWithPractice();
        $response = $this->submit($advocate)->assertCreated()
            ->assertJsonPath('data.method', 'manual')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.current.status', 'submitted')
            ->assertJsonPath('data.can_submit', false)
            ->assertJsonCount(2, 'data.current.documents');
        $this->assertStringNotContainsString('"path"', $response->getContent());
        $this->assertStringNotContainsString('"disk"', $response->getContent());
        $this->assertSame('pending', $advocate->advocateProfile()->first()->verification_status->value);
        foreach (AdvocateVerificationDocument::query()->get() as $document) {
            Storage::disk('verification')->assertExists($document->path);
            $this->assertStringNotContainsString('enrollment', $document->path);
        }

        $this->submit($advocate)->assertStatus(409)->assertJsonPath('code', 'verification_open');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/verification')->assertOk()
            ->assertJsonPath('data.current.enrollment_number', 'D/1234/2018')->assertJsonPath('data.limits.max_documents', 5);
    }

    public function test_files_are_validated_and_limited(): void
    {
        $advocate = $this->advocateWithPractice();
        $text = UploadedFile::fake()->createWithContent('notes.txt', 'plain text');
        $this->submit($advocate, [[$text, 'other']])->assertUnprocessable()->assertJsonValidationErrors('documents.0.file');

        $fakePdf = UploadedFile::fake()->createWithContent('fake.pdf', 'not really a pdf');
        $this->submit($advocate, [[$fakePdf, 'other']])->assertUnprocessable()->assertJsonValidationErrors('documents.0.file');

        $six = array_map(fn ($i) => [$this->pngFile("p{$i}.png"), 'other'], range(1, 6));
        $this->submit($advocate, $six)->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->submit($advocate, [[$this->pdfFile(), 'passport']])->assertUnprocessable()->assertJsonValidationErrors('documents.0.kind');
        $this->submit($advocate, [], ['documents' => []])->assertUnprocessable();
        $this->assertSame(0, AdvocateVerificationRequest::query()->count());

        $client = $this->clientAccount();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/account/verification')->assertForbidden();
    }

    public function test_documents_are_reachable_only_by_their_advocate_and_admins_with_verification_view(): void
    {
        $advocate = $this->advocateWithPractice();
        $this->submit($advocate)->assertCreated();
        $request = $this->requestOf($advocate);
        $document = $request->documents()->first();

        $own = $this->withHeaders($this->bearer($advocate))->get("/api/v1/account/verification/documents/{$document->uuid}")->assertOk();
        $this->assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $own->headers->get('X-Content-Type-Options'));

        $other = $this->advocateWithPractice();
        $this->withHeaders($this->bearer($other))->getJson("/api/v1/account/verification/documents/{$document->uuid}")->assertNotFound();

        $noView = $this->adminWith(['advocates.view']);
        $this->asAdmin($noView)->getJson("/api/v1/admin/verification/{$request->uuid}/documents/{$document->uuid}")
            ->assertForbidden()->assertJsonPath('meta.permission', 'verification.view');
        $this->getJson("/api/v1/admin/verification/{$request->uuid}")->assertForbidden();

        $viewer = $this->adminWith(['verification.view']);
        $admin = $this->asAdmin($viewer)->get("/api/v1/admin/verification/{$request->uuid}/documents/{$document->uuid}")->assertOk();
        $this->assertSame('nosniff', $admin->headers->get('X-Content-Type-Options'));
        $this->assertSame(1, $this->auditCount('verification.document_viewed', $request->uuid));

        // A document of another request is not reachable through this request's uuid.
        $this->submit($other)->assertCreated();
        $foreign = $this->requestOf($other)->documents()->first();
        $this->asAdmin($viewer)->getJson("/api/v1/admin/verification/{$request->uuid}/documents/{$foreign->uuid}")->assertNotFound();

        // Viewing is not deciding; and the console refuses tokens.
        $this->postJson("/api/v1/admin/verification/{$request->uuid}/approve")->assertForbidden()->assertJsonPath('meta.permission', 'verification.approve');
        $advocateAdmin = $this->adminWith('verification_admin', $this->makeUser(PlatformRole::Advocate));
        $this->withHeaders($this->bearer($advocateAdmin))->getJson('/api/v1/admin/verification')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
    }

    public function test_the_queue_lists_requests_with_counts_and_no_practice_data(): void
    {
        $admin = $this->adminWith('verification_admin');
        $a = $this->advocateWithPractice(['name' => 'Asha Verma']);
        $b = $this->advocateWithPractice(['name' => 'Bimal Sen']);
        $this->submit($a)->assertCreated();
        $this->submit($b, [], ['enrollment_number' => 'MH/77/2010'])->assertCreated();

        $queue = $this->asAdmin($admin)->getJson('/api/v1/admin/verification?status=open')->assertOk()
            ->assertJsonPath('data.pagination.total', 2)->assertJsonPath('data.counts.submitted', 2)->assertJsonPath('data.method', 'manual')
            ->assertJsonPath('data.items.0.documents_count', 2)->assertJsonPath('data.items.0.method', 'manual');
        $this->assertStringNotContainsString(self::CLIENT_RECORD_NAME, $queue->getContent());
        $this->assertStringNotContainsString(self::CASE_TITLE, $queue->getContent());
        $this->getJson('/api/v1/admin/verification?search=MH/77')->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.advocate.uuid', $b->uuid);
        $this->getJson('/api/v1/admin/verification?status=approved')->assertJsonPath('data.pagination.total', 0);
        $this->getJson('/api/v1/admin/verification/'.fake()->uuid())->assertNotFound();
    }

    public function test_more_documents_then_approval_marks_the_advocate_verified(): void
    {
        $admin = $this->adminWith('verification_admin');
        $advocate = $this->advocateWithPractice();
        $this->submit($advocate)->assertCreated();
        $request = $this->requestOf($advocate);

        // Documents can be added only once the reviewer asks for them.
        $this->withHeaders($this->bearer($advocate))->post('/api/v1/account/verification/documents', [
            'documents' => [['file' => $this->pdfFile('extra.pdf'), 'kind' => 'practice_certificate']],
        ], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('code', 'not_awaiting_info');

        $this->asAdmin($admin)->postJson("/api/v1/admin/verification/{$request->uuid}/request-info", [])->assertUnprocessable();
        $this->postJson("/api/v1/admin/verification/{$request->uuid}/request-info", ['message' => 'Please add your practice certificate.'])
            ->assertOk()->assertJsonPath('data.status', 'needs_info');
        $this->assertTrue($this->notified($advocate, 'verification.info_requested'));

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/verification')
            ->assertJsonPath('data.current.info_request', 'Please add your practice certificate.')->assertJsonPath('data.status', 'pending');
        $four = array_map(fn ($i) => ['file' => $this->pngFile("x{$i}.png"), 'kind' => 'other'], range(1, 4));
        $this->post('/api/v1/account/verification/documents', ['documents' => $four], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('code', 'too_many_documents');
        $this->post('/api/v1/account/verification/documents', [
            'documents' => [['file' => $this->pdfFile('practice.pdf'), 'kind' => 'practice_certificate']], 'note' => 'Added.',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.current.status', 'submitted')
            ->assertJsonCount(3, 'data.current.documents');

        $this->asAdmin($admin)->postJson("/api/v1/admin/verification/{$request->uuid}/approve", ['enrollment_number' => 'D/1234/2018-A', 'note' => 'Checked the roll.'])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.advocate.verification_status', 'verified')
            ->assertJsonPath('data.method', 'manual');
        $profile = $advocate->advocateProfile()->first();
        $this->assertSame('verified', $profile->verification_status->value);
        $this->assertSame('D/1234/2018-A', $profile->enrollment_number);
        $this->assertSame('Bar Council of Delhi', $profile->bar_council);
        $this->assertTrue($this->notified($advocate, 'verification.approved'));
        $entry = AdminAuditLog::query()->where('action', 'verification.approve')->firstOrFail();
        $this->assertSame('verified', $entry->changes['after']['verification_status']);

        $this->postJson("/api/v1/admin/verification/{$request->uuid}/reject", ['reason' => 'Late'])->assertStatus(409);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.advocate_profile.verification_status', 'verified');
        $this->submit($advocate)->assertStatus(409)->assertJsonPath('code', 'already_verified');
    }

    public function test_rejection_reason_is_shown_and_the_advocate_can_apply_again_or_cancel(): void
    {
        $admin = $this->adminWith('verification_admin');
        $advocate = $this->advocateWithPractice();
        $this->submit($advocate)->assertCreated();
        $request = $this->requestOf($advocate);

        $this->asAdmin($admin)->postJson("/api/v1/admin/verification/{$request->uuid}/reject", ['reason' => 'The certificate is not readable.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertTrue($this->notified($advocate, 'verification.rejected'));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/account/verification')->assertOk()
            ->assertJsonPath('data.status', 'unverified')->assertJsonPath('data.current.decision_reason', 'The certificate is not readable.')
            ->assertJsonPath('data.can_submit', true);

        $this->submit($advocate)->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/account/verification/cancel')->assertOk()
            ->assertJsonPath('data.status', 'unverified')->assertJsonPath('data.current.status', 'cancelled')->assertJsonCount(2, 'data.history');
        $this->postJson('/api/v1/account/verification/cancel')->assertNotFound()->assertJsonPath('code', 'no_open_request');
    }

    public function test_re_verification_withdraws_the_badge_and_nobody_reviews_their_own_request(): void
    {
        $admin = $this->adminWith('verification_admin');
        $verified = $this->advocateWithPractice([], ['verification_status' => 'verified']);
        $unverified = $this->advocateWithPractice();

        $this->asAdmin($admin)->postJson("/api/v1/admin/advocates/{$unverified->uuid}/require-reverification", ['reason' => 'Roll changed'])
            ->assertStatus(409)->assertJsonPath('code', 'not_verified');
        $this->postJson("/api/v1/admin/advocates/{$verified->uuid}/require-reverification", ['reason' => 'x'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/advocates/{$verified->uuid}/require-reverification", ['reason' => 'The roll lists a different name.'])
            ->assertOk()->assertJsonPath('data.verification_status', 'unverified');
        $this->assertSame('unverified', $verified->advocateProfile()->first()->verification_status->value);
        $this->assertTrue($this->notified($verified, 'verification.reverification_required'));
        $this->assertSame(1, $this->auditCount('verification.require_reverification', $verified->uuid));

        // An advocate who is also a verification admin cannot decide their own request.
        $self = $this->adminWith('verification_admin', $this->advocateWithPractice());
        $this->submit($self)->assertCreated();
        $this->asAdmin($self)->postJson('/api/v1/admin/verification/'.$this->requestOf($self)->uuid.'/approve')
            ->assertForbidden()->assertJsonPath('code', 'not_yourself');
    }
}
