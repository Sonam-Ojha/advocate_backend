<?php

namespace Tests\Feature\Admin;

use App\Enums\PlatformRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16: the console search returns only what the admin's role may view, with masked contact details. */
class AdminSearchTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_it_finds_advocates_and_clients_with_masked_contacts(): void
    {
        $this->makeUser(PlatformRole::Advocate, ['name' => 'Meera Kapoor', 'email' => 'meera.kapoor@example.test']);
        $this->makeUser(PlatformRole::Client, ['name' => 'Meera Singh', 'email' => null, 'phone' => '+919800012345']);
        $this->makeUser(PlatformRole::Advocate, ['name' => 'Someone Else']);
        $owner = $this->ownerAdmin();
        // A random factory name or email can contain "meera" and the admin is then found too (flaky); fix them.
        $owner->forceFill(['name' => 'Console Owner', 'email' => 'console.owner@example.test'])->save();

        $items = collect($this->asAdmin($owner)->getJson('/api/v1/admin/search?q=meera')->assertOk()->json('data.items'));

        $this->assertSame(['advocate', 'client'], $items->pluck('type')->all());
        $this->assertSame('m••••••@example.test', $items[0]['subtitle']);
        $this->assertStringEndsWith('2345', $items[1]['subtitle']);
        $this->assertStringNotContainsString('98000', $items[1]['subtitle']);
        $this->assertArrayNotHasKey('email', $items[0]);
    }

    public function test_results_follow_the_role_and_wildcards_are_literal(): void
    {
        $this->makeUser(PlatformRole::Advocate, ['name' => 'Meera Kapoor']);
        $support = $this->adminWith(['dashboard.view', 'support.view']);

        $this->asAdmin($support)->getJson('/api/v1/admin/search?q=meera')->assertOk()->assertJsonPath('data.items', []);

        $owner = $this->ownerAdmin();
        $this->asAdmin($owner)->getJson('/api/v1/admin/search?q=%25%25')->assertOk()->assertJsonPath('data.items', []);
        $this->asAdmin($owner)->getJson('/api/v1/admin/search?q=m')->assertUnprocessable();
    }

    public function test_advocate_tokens_cannot_search(): void
    {
        $advocate = $this->makeUser(PlatformRole::Advocate);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/search?q=meera')->assertForbidden();
    }
}
