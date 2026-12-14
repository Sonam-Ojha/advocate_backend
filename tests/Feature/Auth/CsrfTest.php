<?php

namespace Tests\Feature\Auth;

use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CsrfTest extends TestCase
{
    public function test_csrf_mismatch_is_reported_as_419_in_the_envelope(): void
    {
        Route::post('/api/v1/__csrf-probe', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->postJson('/api/v1/__csrf-probe')
            ->assertStatus(419)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'csrf_mismatch');
    }

    public function test_sanctum_csrf_cookie_endpoint_is_available_to_the_spa(): void
    {
        $this->withHeader('Origin', 'http://localhost:5173')
            ->get('/sanctum/csrf-cookie')
            ->assertNoContent()
            ->assertCookie('XSRF-TOKEN');
    }
}
