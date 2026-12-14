<?php

namespace Tests\Feature\Network;

use App\Enums\CaseActivityType;
use App\Enums\MembershipRole;
use App\Enums\NotificationChannel;
use App\Enums\ReferralStatus;
use App\Models\CaseActivity;
use App\Models\CaseReferral;
use App\Models\CaseReferralEvent;
use App\Models\CaseReferralFile;
use App\Models\Document;
use App\Models\LegalCase;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\NetworkFinanceTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 13: case referrals — consent, who may be referred to, documents
 * (copied, never shared before acceptance), the workflow, duplicates,
 * notifications and the audit trail.
 */
class ReferralTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, DocumentTestHelpers, HearingTestHelpers, NetworkFinanceTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->freezeNow('2026-12-10 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_referral_needs_explicit_consent(): void
    {
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->listProfile($ravi);

        $this->refer($asha, $ravi, ['consent_confirmed' => '0'])->assertStatus(422)->assertJsonValidationErrors('consent_confirmed');
        $this->refer($asha, $ravi, ['consent_confirmed' => null])->assertStatus(422)->assertJsonValidationErrors('consent_confirmed');
        $this->assertSame(0, CaseReferral::query()->count());

        $this->refer($asha, $ravi, ['consent_note' => 'Client agreed by phone on 9 December'])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.consent.confirmed', true)
            ->assertJsonPath('data.consent.note', 'Client agreed by phone on 9 December');
        $referral = CaseReferral::query()->sole();
        $this->assertTrue($referral->consent_confirmed);
        $this->assertNotNull($referral->consent_confirmed_at);
        $this->assertMatchesRegularExpression('/^REF-2026-\d{6}$/', $referral->reference);
    }

    public function test_a_referral_goes_only_to_a_connection_or_a_listed_advocate(): void
    {
        $asha = $this->practiceOwner();
        $hidden = $this->practiceOwner();
        $listed = $this->practiceOwner();
        $friend = $this->practiceOwner();
        $this->listProfile($listed);
        $this->listProfile($friend);
        $this->connect($asha, $friend);
        // The friend leaves the directory: the connection still allows a referral.
        $this->withHeaders($this->bearer($friend))->patchJson('/api/v1/network/profile', ['is_listed' => false])->assertOk();

        $this->refer($asha, $hidden)->assertNotFound();
        $this->refer($asha, $asha)->assertStatus(422)->assertJsonPath('code', 'referral_self');
        $this->refer($asha, $listed)->assertCreated();
        $this->refer($asha, $friend)->assertCreated();
    }

    public function test_the_full_workflow_with_notifications_history_and_audit(): void
    {
        $asha = $this->practiceOwner(['name' => 'Asha Verma']);
        $ravi = $this->practiceOwner(['name' => 'Ravi Menon']);
        $outsider = $this->practiceOwner();
        $this->listProfile($ravi);

        $uuid = $this->refer($asha, $ravi)->assertCreated()->json('data.uuid');
        $inApp = fn ($user, string $kind) => NotificationDelivery::query()->where('user_id', $user->id)
            ->where('channel', NotificationChannel::InApp->value)->where('kind', $kind)->count();
        $this->assertSame(1, $inApp($ravi, 'network.referral_received'));

        // Only the two parties can see it.
        $this->withHeaders($this->bearer($outsider))->getJson("/api/v1/referrals/{$uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($outsider))->postJson("/api/v1/referrals/{$uuid}/accept")->assertNotFound();
        $this->withHeaders($this->bearer($asha))->postJson("/api/v1/referrals/{$uuid}/accept")->assertNotFound();

        $this->withHeaders($this->bearer($ravi))->getJson('/api/v1/referrals?box=received')->assertOk()
            ->assertJsonPath('data.items.0.from.name', 'Asha Verma')
            ->assertJsonPath('data.dashboard.received_pending', 1);
        $this->withHeaders($this->bearer($ravi))->getJson("/api/v1/referrals/{$uuid}")->assertOk()
            ->assertJsonPath('data.can.respond', true)->assertJsonPath('data.can.withdraw', false);

        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/accept", ['note' => 'Happy to take this up.'])->assertOk()
            ->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.response_note', 'Happy to take this up.');
        $this->assertSame(1, $inApp($asha, 'network.referral_accepted'));
        // Answered once: a second answer, either way, is refused.
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/reject")->assertStatus(409)->assertJsonPath('code', 'referral_not_pending');
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/accept")->assertStatus(409);

        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/complete")->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame(1, $inApp($asha, 'network.referral_completed'));
        $this->withHeaders($this->bearer($asha))->postJson("/api/v1/referrals/{$uuid}/withdraw")->assertStatus(409)->assertJsonPath('code', 'referral_not_open');

        $this->withHeaders($this->bearer($asha))->getJson('/api/v1/referrals?box=sent&status=completed')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.dashboard.completed', 1);

        $types = CaseReferralEvent::query()->orderBy('id')->pluck('type')->map(fn ($type) => $type->value)->all();
        $this->assertSame(['created', 'viewed', 'accepted', 'completed'], $types);
        $events = $this->withHeaders($this->bearer($asha))->getJson("/api/v1/referrals/{$uuid}")->assertOk()->json('data.events');
        $this->assertSame(['Asha Verma', 'Ravi Menon', 'Ravi Menon', 'Ravi Menon'], array_column($events, 'actor'));
    }

    public function test_reject_and_withdraw(): void
    {
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->listProfile($ravi);

        $first = $this->refer($asha, $ravi)->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$first}/reject", ['note' => 'No capacity this month.'])->assertOk()
            ->assertJsonPath('data.status', 'rejected');
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $asha->id)->where('kind', 'network.referral_rejected')
            ->where('channel', NotificationChannel::InApp->value)->count());
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$first}/complete")->assertStatus(409);

        $second = $this->refer($asha, $ravi, ['title' => 'Cheque bounce complaint'])->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$second}/withdraw")->assertNotFound();
        $this->withHeaders($this->bearer($asha))->postJson("/api/v1/referrals/{$second}/withdraw")->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$second}/accept")->assertStatus(409)->assertJsonPath('code', 'referral_not_pending');
        $this->assertSame(ReferralStatus::Withdrawn, CaseReferral::query()->where('uuid', $second)->sole()->status);
    }

    public function test_the_same_matter_is_not_referred_twice_while_it_is_open(): void
    {
        config(['legalworkspace.network.daily_referrals' => 3]);
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $meera = $this->practiceOwner();
        $this->listProfile($ravi);
        $this->listProfile($meera);

        $uuid = $this->refer($asha, $ravi)->assertCreated()->json('data.uuid');
        $this->refer($asha, $ravi)->assertStatus(409)->assertJsonPath('code', 'referral_duplicate');
        $this->refer($asha, $ravi, ['title' => '  PROPERTY dispute in Kanpur '])->assertStatus(409);
        $this->assertSame(1, CaseReferral::query()->count());

        // Another advocate, or the same advocate once the first one is closed, is fine.
        $this->refer($asha, $meera)->assertCreated();
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/reject")->assertOk();
        $this->refer($asha, $ravi)->assertCreated();

        $this->refer($asha, $meera, ['title' => 'A different matter'])->assertStatus(429)->assertJsonPath('code', 'referral_limit');
    }

    public function test_uploaded_documents_are_validated_and_opened_only_after_acceptance(): void
    {
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->listProfile($ravi);

        $this->refer($asha, $ravi, ['files' => [$this->rawFile('run.exe', 'MZ binary')]])->assertStatus(422);
        $this->refer($asha, $ravi, ['files' => [$this->rawFile('fake.pdf', '<?php echo 1;')]])->assertStatus(422);
        $this->assertSame(0, CaseReferral::query()->count());

        $uuid = $this->refer($asha, $ravi, ['files' => [$this->pdfFile('sale-deed.pdf')]])->assertCreated()
            ->assertJsonPath('data.files_count', 1)->assertJsonPath('data.files.0.title', 'sale-deed')->json('data.uuid');
        $file = CaseReferralFile::query()->sole();
        $this->assertStringStartsWith('referrals/', $file->path);
        $this->assertStringNotContainsString('sale-deed', $file->path);
        Storage::disk('documents')->assertExists($file->path);

        // Before accepting, the recipient sees that a document is attached, not its name, and cannot open it.
        $body = $this->withHeaders($this->bearer($ravi))->getJson("/api/v1/referrals/{$uuid}")->assertOk()
            ->assertJsonPath('data.files_count', 1)->assertJsonPath('data.files', null)->assertJsonPath('data.can.open_files', false)->getContent();
        $this->assertStringNotContainsString('sale-deed', $body);
        $this->assertStringNotContainsString($file->path, $body);
        $this->withHeaders($this->bearer($ravi))->get("/api/v1/referrals/{$uuid}/files/{$file->uuid}")->assertNotFound();
        // The sender always can.
        $this->withHeaders($this->bearer($asha))->get("/api/v1/referrals/{$uuid}/files/{$file->uuid}")->assertOk();

        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/accept")->assertOk()
            ->assertJsonPath('data.files.0.title', 'sale-deed');
        $response = $this->withHeaders($this->bearer($ravi))->get("/api/v1/referrals/{$uuid}/files/{$file->uuid}")->assertOk();
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->withHeaders($this->bearer($this->practiceOwner()))->get("/api/v1/referrals/{$uuid}/files/{$file->uuid}")->assertNotFound();

        $this->assertSame(1, CaseReferralEvent::query()->where('type', 'file_downloaded')->where('actor_id', $ravi->id)->count());
    }

    public function test_case_documents_are_copied_only_with_permission_and_never_restricted_ones(): void
    {
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->listProfile($ravi);
        $case = $this->caseOf($asha, [$this->clientOf($asha)], ['title' => 'Verma v. Kanpur Development Authority']);
        $headers = $this->bearer($asha);
        $open = $this->uploadOne($headers, $case);
        $restricted = $this->uploadOne($headers, $case, ['access_level' => 'restricted'], $this->pdfFile('privileged-advice.pdf'));
        $otherCase = $this->caseOf($asha);
        $elsewhere = $this->uploadOne($this->bearer($asha), $otherCase);

        // Documents can only come with the case they belong to.
        $this->refer($asha, $ravi, ['documents' => [$open]])->assertStatus(422)->assertJsonValidationErrors('documents');
        $this->refer($asha, $ravi, ['case' => $case->uuid, 'documents' => [$elsewhere]])->assertStatus(422)->assertJsonValidationErrors('documents');
        $this->refer($asha, $ravi, ['case' => $case->uuid, 'documents' => [$restricted]])->assertStatus(422)->assertJsonValidationErrors('documents');
        $this->assertSame(0, CaseReferral::query()->count());

        $uuid = $this->refer($asha, $ravi, ['case' => $case->uuid, 'documents' => [$open]])->assertCreated()
            ->assertJsonPath('data.linked_case.uuid', $case->uuid)->assertJsonPath('data.files.0.from_case', true)->json('data.uuid');

        // A copy: the referral never points at the practice's own stored file.
        $file = CaseReferralFile::query()->sole();
        $source = Document::query()->where('uuid', $open)->sole()->currentVersion;
        $this->assertNotSame($source->path, $file->path);
        Storage::disk('documents')->assertExists($file->path);
        Storage::disk('documents')->assertExists($source->path);

        // The sender's case timeline records it (not for the client); the recipient learns nothing about the case record.
        $activity = CaseActivity::query()->where('case_id', $case->id)->where('type', CaseActivityType::Referred->value)->sole();
        $this->assertFalse((bool) $activity->client_visible);
        $body = $this->withHeaders($this->bearer($ravi))->getJson("/api/v1/referrals/{$uuid}")->assertOk()
            ->assertJsonPath('data.linked_case', null)->getContent();
        $this->assertStringNotContainsString($case->uuid, $body);
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/accept")->assertOk();
        // Accepting gives the documents of the referral, not access to the case or its other documents.
        $this->withHeaders($this->bearer($ravi))->getJson("/api/v1/cases/{$case->uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->get("/api/v1/documents/{$restricted}/download")->assertNotFound();
        $this->assertSame(0, LegalCase::query()->where('organization_id', $this->practiceOf($ravi)->id)->count());
    }

    public function test_a_member_needs_case_and_sharing_permissions_to_refer_a_case(): void
    {
        $owner = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->listProfile($ravi);
        $junior = $this->practiceMember($owner, MembershipRole::JuniorAdvocate);
        $case = $this->caseOf($owner, [], ['advocate_id' => null]);
        $case->forceFill(['advocate_id' => $junior->id])->save();
        $document = $this->uploadOne($this->bearer($owner), $case);

        // A junior advocate (no cases.manage, no documents.share by default) cannot send the practice's case out.
        $this->refer($junior, $ravi, ['case' => $case->uuid])->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->refer($junior, $ravi, ['case' => $case->uuid, 'documents' => [$document]])->assertForbidden();
        $this->assertSame(0, CaseReferral::query()->count());

        // A case of another practice does not exist for the sender.
        $foreign = $this->caseOf($ravi);
        $this->refer($owner, $ravi, ['case' => $foreign->uuid])->assertNotFound();
    }

    public function test_the_sender_manages_documents_while_the_referral_is_open(): void
    {
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->listProfile($ravi);
        config(['legalworkspace.network.referral_max_files' => 2]);
        $uuid = $this->refer($asha, $ravi)->assertCreated()->json('data.uuid');

        $add = fn ($user, $file) => $this->withHeaders($this->bearer($user))->post("/api/v1/referrals/{$uuid}/files", ['file' => $file], ['Accept' => 'application/json']);
        $add($ravi, $this->pdfFile())->assertNotFound();
        $first = $add($asha, $this->pdfFile('notice.pdf'))->assertCreated()->json('data.uuid');
        $add($asha, $this->pngFile('site-photo.png'))->assertCreated();
        $add($asha, $this->pdfFile('third.pdf'))->assertStatus(422)->assertJsonValidationErrors('file');

        $this->withHeaders($this->bearer($ravi))->deleteJson("/api/v1/referrals/{$uuid}/files/{$first}")->assertNotFound();
        $path = CaseReferralFile::query()->where('uuid', $first)->sole()->path;
        $this->withHeaders($this->bearer($asha))->deleteJson("/api/v1/referrals/{$uuid}/files/{$first}")->assertOk();
        Storage::disk('documents')->assertMissing($path);
        $this->withHeaders($this->bearer($asha))->getJson("/api/v1/referrals/{$uuid}")->assertOk()->assertJsonPath('data.files_count', 1);

        $this->withHeaders($this->bearer($asha))->postJson("/api/v1/referrals/{$uuid}/withdraw")->assertOk();
        $add($asha, $this->pdfFile())->assertStatus(409)->assertJsonPath('code', 'referral_not_open');
        $this->assertSame(['created', 'file_added', 'file_added', 'file_removed', 'withdrawn'],
            CaseReferralEvent::query()->orderBy('id')->pluck('type')->map(fn ($type) => $type->value)->all());
    }

    public function test_subscription_rules_apply_to_referrals(): void
    {
        $this->enforceSubscriptions();
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $this->subscribe($asha);
        $this->subscribe($ravi, $this->billingPlan(['features' => []]));
        $this->listProfile($ravi);

        $uuid = $this->refer($asha, $ravi)->assertCreated()->json('data.uuid');
        // The recipient's plan has no networking: they can read and decline, not accept.
        $this->withHeaders($this->bearer($ravi))->getJson("/api/v1/referrals/{$uuid}")->assertOk();
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/accept")
            ->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan');
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/referrals/{$uuid}/reject")->assertOk();

        // The sender's subscription ends: no new referral, but an open one can still be withdrawn.
        $second = $this->refer($asha, $ravi, ['title' => 'Another matter for Kochi'])->assertCreated()->json('data.uuid');
        $this->travel(60)->days();
        $this->refer($asha, $ravi, ['title' => 'Third matter'])->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
        $this->withHeaders($this->bearer($asha))->getJson('/api/v1/referrals?box=sent')->assertOk()->assertJsonCount(2, 'data.items');
        $this->withHeaders($this->bearer($asha))->postJson("/api/v1/referrals/{$second}/withdraw")->assertOk();
    }
}
