<?php

namespace Tests\Feature\Api\V1;

use Tests\TestCase;

class SystemEndpointsTest extends TestCase
{
    public function test_health_reports_real_checks_in_the_standard_envelope(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.version', 'v1')
            ->assertJsonPath('data.checks.database.status', 'ok')
            ->assertJsonPath('data.checks.cache.status', 'ok')
            // phpunit.xml uses array cache / sync queue / array session, so Redis is unused.
            ->assertJsonPath('data.checks.redis.status', 'not_configured')
            ->assertJsonStructure(['success', 'data' => ['status', 'version', 'checks', 'timestamp']]);
    }

    public function test_health_is_degraded_with_503_when_the_database_is_unreachable(): void
    {
        // Point the default connection at a closed local port.
        config()->set('database.connections.unreachable', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'unreachable',
            'username' => 'unreachable',
            'password' => '',
        ]);
        config()->set('database.default', 'unreachable');

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.checks.database.status', 'error');
    }

    public function test_public_config_exposes_branding_locales_and_flags(): void
    {
        config()->set('legalworkspace.branding.app_name', 'Acme Legal');
        config()->set('legalworkspace.branding.company_name', 'Acme Corp');

        $this->getJson('/api/v1/config')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.branding.app_name', 'Acme Legal')
            ->assertJsonPath('data.branding.company_name', 'Acme Corp')
            ->assertJsonPath('data.localization.supported_locales.0.code', 'en')
            ->assertJsonPath('data.localization.supported_locales.1.code', 'hi')
            ->assertJsonPath('data.auth.advocate_self_registration', true)
            ->assertJsonPath('data.auth.advocate_verification_required', false)
            ->assertJsonPath('data.api.version', 'v1')
            ->assertJsonStructure(['data' => ['features' => ['case_management', 'ai_assistant', 'subscriptions']]]);
    }

    public function test_public_config_never_leaks_secrets(): void
    {
        config()->set('legalworkspace.ai.providers.claude.api_key', 'secret-test-value');
        config()->set('legalworkspace.ai.providers.openai.api_key', 'secret-test-value');

        $body = $this->getJson('/api/v1/config')->assertOk()->getContent();

        $this->assertStringNotContainsString('secret-test-value', $body);
        $this->assertStringNotContainsString('api_key', $body);
        $this->assertStringNotContainsString('notifications', $body);
    }

    public function test_service_root_points_to_the_versioned_api(): void
    {
        $this->getJson('/')
            ->assertOk()
            ->assertJsonPath('service', 'api')
            ->assertJsonPath('api', url('/api/v1'));
    }
}
