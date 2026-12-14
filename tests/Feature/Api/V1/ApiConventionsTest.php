<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Cross-cutting API behaviour: versioning, error envelope, localization,
 * CORS and rate-limit headers.
 */
class ApiConventionsTest extends TestCase
{
    public function test_routes_are_versioned_and_named(): void
    {
        $this->assertTrue(Route::has('api.v1.health'));
        $this->assertTrue(Route::has('api.v1.config'));
        $this->assertSame(url('/api/v1/health'), route('api.v1.health'));
    }

    public function test_unsupported_version_returns_not_found_envelope(): void
    {
        $this->getJson('/api/v2/health')
            ->assertNotFound()
            ->assertExactJson([
                'success' => false,
                'message' => 'The requested resource was not found.',
                'code' => 'not_found',
            ]);
    }

    public function test_api_errors_are_json_even_without_accept_header(): void
    {
        $this->get('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('code', 'not_found');
    }

    public function test_wrong_method_returns_405_envelope(): void
    {
        $this->postJson('/api/v1/health')
            ->assertStatus(405)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'method_not_allowed');
    }

    public function test_accept_language_hindi_localizes_responses(): void
    {
        $this->getJson('/api/v1/does-not-exist', ['Accept-Language' => 'hi-IN,hi;q=0.9,en;q=0.8'])
            ->assertNotFound()
            ->assertHeader('Content-Language', 'hi')
            ->assertJsonPath('message', 'अनुरोधित संसाधन नहीं मिला।');
    }

    public function test_x_locale_header_takes_precedence_over_accept_language(): void
    {
        $this->getJson('/api/v1/health', ['Accept-Language' => 'hi', 'X-Locale' => 'en'])
            ->assertHeader('Content-Language', 'en');
    }

    public function test_unsupported_language_falls_back_to_default(): void
    {
        $this->getJson('/api/v1/health', ['Accept-Language' => 'fr-FR'])
            ->assertHeader('Content-Language', 'en');
    }

    public function test_cors_allows_configured_frontend_origin_with_credentials(): void
    {
        $origin = config('cors.allowed_origins')[0];

        $this->call('OPTIONS', '/api/v1/health', server: [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', $origin)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_cors_rejects_unknown_origin(): void
    {
        $response = $this->call('OPTIONS', '/api/v1/health', server: [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $this->assertNotSame('https://evil.example', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_api_is_rate_limited(): void
    {
        $this->getJson('/api/v1/config')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', (string) config('legalworkspace.api.rate_limit_per_minute'));
    }
}
