<?php

namespace Tests\Feature\Database;

use App\Enums\MembershipRole;
use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FoundationSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_foundation_tables_exist(): void
    {
        foreach ([
            'users', 'password_reset_tokens', 'sessions', 'cache', 'jobs', 'failed_jobs',
            'personal_access_tokens', 'roles', 'permissions', 'model_has_roles',
            'organizations', 'organization_user',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table [{$table}]");
        }

        $this->assertTrue(Schema::hasColumns('users', [
            'uuid', 'email', 'phone', 'phone_verified_at', 'preferred_locale', 'status', 'last_login_at', 'deleted_at',
        ]));
    }

    public function test_roles_seeder_is_idempotent_and_grants_portal_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(count(PlatformRole::cases()), Role::count());
        $this->assertTrue(Role::findByName('advocate')->hasPermissionTo(Permission::AccessAdvocatePortal->value));
        $this->assertTrue(Role::findByName('client')->hasPermissionTo(Permission::AccessClientPortal->value));
        $this->assertTrue(Role::findByName('super_admin')->hasPermissionTo(Permission::AccessAdminPanel->value));
        $this->assertFalse(Role::findByName('client')->hasPermissionTo(Permission::AccessAdminPanel->value));
    }

    public function test_user_gets_public_uuid_and_defaults(): void
    {
        $user = User::factory()->create();

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $user->uuid);
        $this->assertSame(UserStatus::Active, $user->fresh()->status);
        $this->assertSame('en', $user->fresh()->preferred_locale);
        $this->assertArrayNotHasKey('id', $user->toArray());
        $this->assertArrayNotHasKey('password', $user->toArray());
    }

    public function test_mobile_only_user_without_email_or_password_is_allowed(): void
    {
        $user = User::factory()->phoneOnly()->create();

        $this->assertNull($user->email);
        $this->assertNull($user->password);
        $this->assertNotNull($user->phone);
    }

    public function test_advocate_can_own_and_join_an_organization(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $advocate = User::factory()->create();
        $advocate->assignRole(PlatformRole::Advocate->value);

        $organization = Organization::factory()->create(['owner_id' => $advocate->id]);
        $advocate->joinOrganization($organization, MembershipRole::Owner);

        $this->assertTrue($advocate->hasRole('advocate'));
        $this->assertTrue($advocate->can(Permission::AccessAdvocatePortal->value));
        $this->assertTrue($organization->owner->is($advocate));
        $this->assertSame('owner', $advocate->organizations()->first()->pivot->role);
        $this->assertSame(1, $organization->members()->count());
    }

    public function test_user_can_issue_a_sanctum_token_for_mobile(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('mobile');

        $this->assertNotEmpty($token->plainTextToken);
        $this->assertSame(1, $user->tokens()->count());
    }
}
