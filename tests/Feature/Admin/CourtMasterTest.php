<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\Court;
use App\Models\User;
use App\Services\Courts\CourtDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\CourtTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 court master data (D9): hierarchy, admin-typed fields, activation, deletion of unused courts, CSV import with preview. */
class CourtMasterTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, CourtTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests(); // no court website or court API is ever called
        $this->owner = $this->ownerAdmin();
    }

    private function admin(User $user, bool $reauth = true): static
    {
        $this->bearer($user);

        return $this->asAdmin($user, reauth: $reauth);
    }

    /** @param array<string, mixed> $data */
    private function create(array $data = []): string
    {
        return $this->admin($this->owner)->postJson('/api/v1/admin/courts/master', $data + [
            'name' => 'District Court Saket', 'type' => 'district_court', 'state' => 'Delhi', 'district' => 'South',
            'city' => 'New Delhi', 'complex_name' => 'Saket Court Complex', 'establishment_code' => 'dlst01',
            'address' => 'Press Enclave Marg, Saket', 'pincode' => '110017',
        ])->assertCreated()->json('data.uuid');
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('courts.csv', $content);
    }

    public function test_courts_are_created_with_master_fields_and_listed_by_hierarchy(): void
    {
        $saket = $this->create();
        $this->create(['name' => 'District Court Tis Hazari', 'district' => 'Central', 'complex_name' => 'Tis Hazari Courts', 'establishment_code' => 'DLCT01', 'pincode' => '110054']);
        $this->create(['name' => 'District Court Pune', 'state' => 'Maharashtra', 'district' => 'Pune', 'city' => 'Pune', 'complex_name' => 'Shivajinagar', 'establishment_code' => 'MHPU01', 'pincode' => '411005']);
        $this->court('Bombay High Court', 'Mumbai'); // added before Phase 16: no district, no source

        $this->admin($this->owner)->getJson("/api/v1/admin/courts/master/{$saket}")->assertOk()
            ->assertJsonPath('data.establishment_code', 'DLST01')->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.can_delete', true)->assertJsonPath('data.usage.courtrooms', 0)->assertJsonMissingPath('data.id');
        $this->admin($this->owner)->postJson('/api/v1/admin/courts/master', ['name' => 'District Court Saket', 'type' => 'district_court', 'city' => 'New Delhi'])
            ->assertStatus(409)->assertJsonPath('code', 'court_exists');
        $this->admin($this->owner)->postJson('/api/v1/admin/courts/master', ['name' => '=HYPERLINK("x")', 'type' => 'other', 'pincode' => '12'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'pincode'], 'errors');

        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master/hierarchy')->assertOk()
            ->assertJsonPath('data.level', 'state')
            ->assertJsonPath('data.items', [
                ['value' => 'Delhi', 'courts' => 3, 'active' => 3],
                ['value' => 'Maharashtra', 'courts' => 1, 'active' => 1],
            ]);
        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master/hierarchy?state=Delhi')->assertOk()
            ->assertJsonPath('data.level', 'district')
            ->assertJsonPath('data.items', [
                ['value' => null, 'courts' => 1, 'active' => 1],
                ['value' => 'Central', 'courts' => 1, 'active' => 1],
                ['value' => 'South', 'courts' => 1, 'active' => 1],
            ]);
        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master/hierarchy?state=delhi&district=South')->assertOk()
            ->assertJsonPath('data.level', 'complex')->assertJsonPath('data.items.0.value', 'Saket Court Complex');

        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master?state=Delhi&district=South')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.complex_name', 'Saket Court Complex')
            ->assertJsonPath('data.counts', ['total' => 1, 'active' => 1, 'inactive' => 0]);
        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master?q=dlct')->assertOk()->assertJsonPath('data.items.0.name', 'District Court Tis Hazari');
        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master?source=none')->assertOk()->assertJsonPath('data.items.0.name', 'Bombay High Court');
        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master?q=100%25')->assertOk()->assertJsonPath('data.items', []);

        $this->admin($this->owner)->patchJson("/api/v1/admin/courts/master/{$saket}", ['address' => 'Saket, New Delhi', 'pincode' => '110017'])
            ->assertOk()->assertJsonPath('data.address', 'Saket, New Delhi')->assertJsonPath('data.name', 'District Court Saket');
        $this->assertSame(3, AdminAuditLog::query()->where('action', 'courts.master.created')->count());
        $updated = AdminAuditLog::query()->where('action', 'courts.master.updated')->sole();
        $this->assertSame('Press Enclave Marg, Saket', $updated->changes['before']['address']);

        // Courts added by advocates are marked as community entries.
        [$court] = app(CourtDirectory::class)->addCourt(['name' => 'Family Court Dwarka', 'type' => 'other', 'city' => 'New Delhi'], $this->practiceOwner());
        $this->assertSame('community', $court->source);
    }

    public function test_a_court_in_use_is_only_deactivated_and_an_unused_one_can_be_deleted(): void
    {
        $saket = $this->create();
        $court = Court::query()->where('uuid', $saket)->sole();
        $this->courtroom($court);

        $this->admin($this->owner)->deleteJson("/api/v1/admin/courts/master/{$saket}")
            ->assertUnprocessable()->assertJsonPath('code', 'court_in_use')->assertJsonPath('meta.usage.courtrooms', 1);
        $this->admin($this->owner)->postJson("/api/v1/admin/courts/master/{$saket}/status", ['active' => false, 'reason' => 'Moved to a new complex'])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->admin($this->owner)->getJson('/api/v1/admin/courts/master?active=0')->assertOk()->assertJsonPath('data.items.0.uuid', $saket);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'courts.master.deactivated')->where('reason', 'Moved to a new complex')->count());

        // A case naming the court (text) also counts; only counts are returned, never the case.
        $named = $this->create(['name' => 'Civil Court Rohini', 'complex_name' => 'Rohini', 'establishment_code' => 'DLRH01']);
        $advocate = $this->practiceOwner();
        $this->caseOf($advocate, [], ['court_name' => 'civil court rohini']);
        $this->admin($this->owner)->getJson("/api/v1/admin/courts/master/{$named}")->assertOk()
            ->assertJsonPath('data.usage.cases', 1)->assertJsonPath('data.can_delete', false)->assertJsonMissingPath('data.cases');
        $this->admin($this->owner)->deleteJson("/api/v1/admin/courts/master/{$named}")->assertUnprocessable()->assertJsonPath('code', 'court_in_use');

        // Deleting needs re-authentication; an unused court goes.
        $unused = $this->create(['name' => 'Consumer Forum Janakpuri', 'type' => 'consumer_forum', 'establishment_code' => null]);
        $this->admin($this->owner, reauth: false)->deleteJson("/api/v1/admin/courts/master/{$unused}")->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->admin($this->owner)->deleteJson("/api/v1/admin/courts/master/{$unused}", ['reason' => 'Created by mistake'])->assertOk();
        $this->assertNull(Court::query()->where('uuid', $unused)->first());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'courts.master.deleted')->where('target_uuid', $unused)->count());
    }

    public function test_a_csv_import_is_previewed_then_committed(): void
    {
        $this->create();
        $csv = "\xEF\xBB\xBFname,type,state,district,city,complex_name,establishment_code,pincode\n"
            ."District Court Karkardooma,district_court,Delhi,East,New Delhi,Karkardooma Courts,DLET01,110032\n"
            ."district court karkardooma,district_court,Delhi,East,New Delhi,,,\n"
            ."District Court Saket,district_court,Delhi,South,New Delhi,,,\n"
            ."=cmd|' /C calc'!A0,other,Delhi,,,,,\n"
            ."Labour Court,tribunalish,Delhi,,,,,\n"
            ."Labour Court Dwarka,tribunal,Delhi,South West,New Delhi,,,11007\n"
            ."\n";

        // Header and permission checks first.
        $this->admin($this->owner)->post('/api/v1/admin/courts/master/import-previews', ['file' => $this->csv("court,kind\nA,B\n")], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('code', 'csv_header_invalid');
        $this->admin($this->adminWith(['courts.view']))->post('/api/v1/admin/courts/master/import-previews', ['file' => $this->csv($csv)], ['Accept' => 'application/json'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'courts.create');

        $preview = $this->admin($this->owner)->post('/api/v1/admin/courts/master/import-previews', ['file' => $this->csv($csv)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.counts', ['total' => 6, 'new' => 1, 'duplicate' => 2, 'invalid' => 3])
            ->assertJsonPath('data.rows.0.outcome', 'new')->assertJsonPath('data.rows.0.line', 2)
            ->assertJsonPath('data.rows.1.reason_codes', ['repeated_in_file'])
            ->assertJsonPath('data.rows.2.reason_codes', ['already_listed'])
            ->assertJsonPath('data.rows.3.outcome', 'invalid')->assertJsonPath('data.rows.3.fields', ['name'])
            ->assertJsonPath('data.rows.4.fields', ['type'])
            ->assertJsonPath('data.rows.5.fields', ['pincode'])
            ->json('data.uuid');
        $this->assertSame(1, Court::query()->count(), 'nothing is written by a preview');

        $other = $this->adminWith('technical_admin');
        $this->admin($other)->postJson("/api/v1/admin/courts/master/import-previews/{$preview}/commit")->assertNotFound();
        $this->admin($this->owner, reauth: false)->postJson("/api/v1/admin/courts/master/import-previews/{$preview}/commit")
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->admin($this->owner)->postJson("/api/v1/admin/courts/master/import-previews/{$preview}/commit")->assertCreated()
            ->assertJsonPath('data.created', 1)->assertJsonPath('data.skipped', 0);
        $this->admin($this->owner)->postJson("/api/v1/admin/courts/master/import-previews/{$preview}/commit")->assertStatus(409);

        $imported = Court::query()->where('name', 'District Court Karkardooma')->sole();
        $this->assertSame(['East', 'Karkardooma Courts', 'DLET01', '110032', 'manual'],
            [$imported->district, $imported->complex_name, $imported->establishment_code, $imported->pincode, $imported->source]);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'courts.import.committed')->count());
    }

    public function test_permissions_and_web_only(): void
    {
        $saket = $this->create();
        $viewer = $this->adminWith(['courts.view']);
        $this->admin($viewer)->getJson('/api/v1/admin/courts/master')->assertOk();
        $this->admin($viewer)->patchJson("/api/v1/admin/courts/master/{$saket}", ['address' => 'x'])->assertForbidden()->assertJsonPath('meta.permission', 'courts.edit');
        $this->admin($viewer)->postJson('/api/v1/admin/courts/master', ['name' => 'Any Court', 'type' => 'other'])->assertForbidden()->assertJsonPath('meta.permission', 'courts.create');
        $this->admin($this->adminWith('support_admin'))->getJson('/api/v1/admin/courts/master')->assertForbidden();
        $this->admin($viewer)->getJson('/api/v1/admin/courts/master/'.fake()->uuid())->assertNotFound();

        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/courts/master')->assertForbidden();
        $this->adminWith(['courts.view'], $advocate);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/courts/master')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
        Http::assertNothingSent();
    }
}
