<?php

namespace Tests\Feature\Phase18;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\ContentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 18 stage 5: banners and promotions are announcements with a placement and an optional https link. */
class AnnouncementPlacementTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, ContentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_a_promotion_banner_with_a_link_reaches_users_in_their_language(): void
    {
        $client = $this->client();
        $base = ['type' => 'promotion', 'title_en' => 'Refer a colleague', 'body_en' => 'Both of you get an extra month.',
            'title_hi' => 'सहकर्मी को आमंत्रित करें', 'body_hi' => 'आप दोनों को एक अतिरिक्त महीना मिलेगा।', 'audience_roles' => ['advocate', 'client'],
            'placement' => 'banner'];
        $this->asAdmin($this->owner())->postJson('/api/v1/admin/announcements', [...$base, 'link_url' => 'http://example.test/invite', 'link_label_en' => 'Invite'])
            ->assertUnprocessable()->assertJsonValidationErrors('link_url');
        $this->asAdmin($this->owner())->postJson('/api/v1/admin/announcements', [...$base, 'link_url' => 'https://example.test/invite'])
            ->assertUnprocessable()->assertJsonValidationErrors('link_label_en');
        $uuid = $this->asAdmin($this->owner())->postJson('/api/v1/admin/announcements', [
            ...$base, 'link_url' => 'https://example.test/invite', 'link_label_en' => 'Invite now', 'link_label_hi' => 'अभी आमंत्रित करें',
        ])->assertCreated()->assertJsonPath('data.placement', 'banner')->assertJsonPath('data.link_url', 'https://example.test/invite')->json('data.uuid');
        $this->asAdmin($this->owner())->patchJson("/api/v1/admin/announcements/{$uuid}", ['placement' => 'sideways'])->assertUnprocessable();
        $this->asAdmin($this->owner())->postJson("/api/v1/admin/announcements/{$uuid}/publish")->assertOk();

        $this->as($client)->getJson('/api/v1/announcements', ['X-Locale' => 'hi'])->assertOk()
            ->assertJsonPath('data.items.0.placement', 'banner')->assertJsonPath('data.items.0.type_label', 'प्रचार')
            ->assertJsonPath('data.items.0.link', ['url' => 'https://example.test/invite', 'label' => 'अभी आमंत्रित करें']);
    }
}
