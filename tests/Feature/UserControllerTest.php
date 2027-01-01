<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserControllerTest extends TestCase
{
    use RefreshDatabase;

    // ── HELPERS ─────────────────────────────────────────────────────

    /**
     * Create a tenant, an owner role (or reuse an existing one),
     * and an owner user linked to that tenant.
     *
     * @return array{0: User, 1: Tenant}
     */
    private function createOwner(): array
    {
        $tenant = Tenant::create([
            'name'  => 'Test Business ' . uniqid(),
            'email' => 'biz_' . uniqid() . '@example.com',
        ]);

        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['description' => 'Owner', 'is_default' => true]
        );

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Owner User',
            'email'     => 'owner_' . uniqid() . '@example.com',
            'username'  => 'owner_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);

        $owner->roles()->attach($ownerRole->id);

        return [$owner, $tenant];
    }

    /**
     * Create a staff (non-owner) user in the given tenant.
     */
    private function createStaff(Tenant $tenant): User
    {
        $staffRole = Role::firstOrCreate(
            ['name' => 'staff', 'tenant_id' => null],
            ['description' => 'Staff', 'is_default' => true]
        );

        $staff = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Staff User',
            'email'     => 'staff_' . uniqid() . '@example.com',
            'username'  => 'staff_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);

        $staff->roles()->attach($staffRole->id);

        return $staff;
    }

    /**
     * Return a Bearer-token auth header for the given user.
     */
    private function tokenFor(User $user): array
    {
        $token = $user->createToken('test-token')->plainTextToken;
        return ['Authorization' => 'Bearer ' . $token];
    }

    // ── TESTS ────────────────────────────────────────────────────────

    /** 1. Owner can disable an active staff member */
    public function test_owner_can_disable_active_user(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $staff = $this->createStaff($tenant);

        $response = $this->postJson(
            "/api/users/{$staff->id}/disable",
            [],
            $this->tokenFor($owner)
        );

        $response->assertStatus(200)
                 ->assertJsonPath('success', true);

        $this->assertDatabaseHas('users', [
            'id'        => $staff->id,
            'is_active' => false,
        ]);
    }

    /** 2. Owner can re-enable a disabled staff member */
    public function test_owner_can_enable_disabled_user(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $staff = $this->createStaff($tenant);

        // Pre-disable
        $staff->is_active = false;
        $staff->save();

        $response = $this->postJson(
            "/api/users/{$staff->id}/enable",
            [],
            $this->tokenFor($owner)
        );

        $response->assertStatus(200)
                 ->assertJsonPath('success', true);

        $this->assertDatabaseHas('users', [
            'id'        => $staff->id,
            'is_active' => true,
        ]);
    }

    /** 3. Disabled user cannot log in with email */
    public function test_disabled_user_cannot_login_with_email(): void
    {
        $this->createOwner(); // ensures the 'owner' role exists so registration works

        $tenant = Tenant::create([
            'name'  => 'Disabled Biz',
            'email' => 'disabled_biz@example.com',
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Inactive User',
            'email'     => 'inactive@example.com',
            'username'  => 'inactiveuser',
            'password'  => Hash::make('Password1!'),
        ]);
        $user->is_active = false;
        $user->save();

        $this->postJson('/api/login', [
            'login'    => 'inactive@example.com',
            'password' => 'Password1!',
        ])->assertStatus(403)
          ->assertJsonPath('success', false);
    }

    /** 4. Disabled user cannot log in with username */
    public function test_disabled_user_cannot_login_with_username(): void
    {
        $tenant = Tenant::create([
            'name'  => 'Disabled Biz 2',
            'email' => 'disabled_biz2@example.com',
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Inactive User 2',
            'email'     => 'inactive2@example.com',
            'username'  => 'inactiveuser2',
            'password'  => Hash::make('Password1!'),
        ]);
        $user->is_active = false;
        $user->save();

        $this->postJson('/api/login', [
            'login'    => 'inactiveuser2',
            'password' => 'Password1!',
        ])->assertStatus(403)
          ->assertJsonPath('success', false);
    }

    /** 5. Disabled user's existing token is rejected on authenticated requests */
    public function test_disabled_user_existing_token_is_rejected(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $staff = $this->createStaff($tenant);

        // Mint a token before disabling
        $headers = $this->tokenFor($staff);

        // Disable the user
        $staff->is_active = false;
        $staff->save();

        // Pre-existing token should now be blocked by EnsureTenantMiddleware
        $this->getJson('/api/users', $headers)
             ->assertStatus(403);
    }

    /** 6. Disabling a user revokes all their existing Sanctum tokens */
    public function test_disabling_user_revokes_tokens(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $staff = $this->createStaff($tenant);

        // Create two tokens for the staff member
        $staff->createToken('token-a');
        $staff->createToken('token-b');

        $this->assertEquals(2, $staff->tokens()->count());

        $this->postJson(
            "/api/users/{$staff->id}/disable",
            [],
            $this->tokenFor($owner)
        )->assertStatus(200);

        // All tokens for the staff user should now be gone
        $this->assertEquals(0, $staff->fresh()->tokens()->count());
    }

    /** 7. Non-owner (staff) cannot disable another user */
    public function test_non_owner_cannot_disable_user(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $staff1 = $this->createStaff($tenant);
        $staff2 = $this->createStaff($tenant);

        $this->postJson(
            "/api/users/{$staff2->id}/disable",
            [],
            $this->tokenFor($staff1)
        )->assertStatus(403);
    }

    /** 8. Non-owner (staff) cannot enable a disabled user */
    public function test_non_owner_cannot_enable_user(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $staff1 = $this->createStaff($tenant);
        $staff2 = $this->createStaff($tenant);

        $staff2->is_active = false;
        $staff2->save();

        $this->postJson(
            "/api/users/{$staff2->id}/enable",
            [],
            $this->tokenFor($staff1)
        )->assertStatus(403);
    }

    /** 9. Owner cannot disable themselves */
    public function test_owner_cannot_disable_themselves(): void
    {
        [$owner, $tenant] = $this->createOwner();

        $this->postJson(
            "/api/users/{$owner->id}/disable",
            [],
            $this->tokenFor($owner)
        )->assertStatus(422)
         ->assertJsonPath('success', false);
    }

    /** 10. Owner cannot disable another owner in the same tenant */
    public function test_owner_cannot_disable_another_owner(): void
    {
        [$owner, $tenant] = $this->createOwner();

        // Create a second owner in the same tenant
        $ownerRole = Role::where('name', 'owner')->first();
        $owner2 = User::create([
            'tenant_id' => $tenant->id,
            'name'      => 'Second Owner',
            'email'     => 'owner2_' . uniqid() . '@example.com',
            'username'  => 'owner2_' . uniqid(),
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);
        $owner2->roles()->attach($ownerRole->id);

        $this->postJson(
            "/api/users/{$owner2->id}/disable",
            [],
            $this->tokenFor($owner)
        )->assertStatus(422)
         ->assertJsonPath('success', false);
    }

    /** 11. Targeting a user from a different tenant returns 404 */
    public function test_cross_tenant_user_returns_404(): void
    {
        [$owner, $tenant]         = $this->createOwner();
        [$otherOwner, $otherTenant] = $this->createOwner();
        $otherStaff = $this->createStaff($otherTenant);

        $this->postJson(
            "/api/users/{$otherStaff->id}/disable",
            [],
            $this->tokenFor($owner)
        )->assertStatus(404);
    }

    /** 12. Non-existent user ID returns 404 */
    public function test_invalid_user_id_returns_404(): void
    {
        [$owner, $tenant] = $this->createOwner();

        $this->postJson(
            '/api/users/999999/disable',
            [],
            $this->tokenFor($owner)
        )->assertStatus(404);
    }

    // ── OWNER PASSWORD CHANGE IN USER CONTROL TESTS ──────────────────

    /** 13. Owner can change their own password via PUT /api/users/me/password */
    public function test_owner_can_change_own_password_in_user_control(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $oldDeviceToken = $owner->createToken('old-device');
        $activeHeaders = $this->tokenFor($owner);

        $response = $this->putJson(
            '/api/users/me/password',
            [
                'current_password'      => 'Password1!',
                'password'              => 'NewOwnerPass2027',
                'password_confirmation' => 'NewOwnerPass2027',
            ],
            $activeHeaders
        );

        $response->assertStatus(200)
                 ->assertJsonPath('success', true);

        // Old password no longer works
        $this->postJson('/api/login', [
            'login'    => $owner->email,
            'password' => 'Password1!',
        ])->assertStatus(401);

        // New Good password works immediately
        $this->postJson('/api/login', [
            'login'    => $owner->email,
            'password' => 'NewOwnerPass2027',
        ])->assertStatus(200)
          ->assertJsonPath('success', true);

        // Old device token was revoked while active session remained usable
        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $oldDeviceToken->accessToken->id,
        ]);
    }

    /** 14. Owner password change rejects wrong current password, same password, and weak/fair passwords */
    public function test_owner_password_change_validates_current_and_new_password(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $headers = $this->tokenFor($owner);

        // Wrong current password -> 422
        $this->putJson('/api/users/me/password', [
            'current_password'      => 'WrongPass1!',
            'password'              => 'NewGoodPass1',
            'password_confirmation' => 'NewGoodPass1',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // Weak/Fair new password -> 422
        $this->putJson('/api/users/me/password', [
            'current_password'      => 'Password1!',
            'password'              => 'Abcdefgh',
            'password_confirmation' => 'Abcdefgh',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Same as current password -> 422
        $this->putJson('/api/users/me/password', [
            'current_password'      => 'Password1!',
            'password'              => 'Password1!',
            'password_confirmation' => 'Password1!',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Original password remains intact
        $this->assertTrue(Hash::check('Password1!', $owner->fresh()->password));
    }

    /** 15. Non-owner staff cannot use owner changeOwnPassword endpoint or edit owner account */
    public function test_staff_cannot_change_owner_password_or_use_owner_password_endpoint(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $staff = $this->createStaff($tenant);

        $this->putJson('/api/users/me/password', [
            'current_password'      => 'Password1!',
            'password'              => 'StaffNewPass1',
            'password_confirmation' => 'StaffNewPass1',
        ], $this->tokenFor($staff))
            ->assertStatus(403);

        // Even an admin cannot edit an owner's password via PUT /api/users/{owner}
        $adminRole = Role::firstOrCreate(
            ['name' => 'admin', 'tenant_id' => null],
            ['description' => 'Admin', 'is_default' => true]
        );
        $staff->roles()->attach($adminRole->id);

        $this->putJson("/api/users/{$owner->id}", [
            'password' => 'HijackedPass1!',
        ], $this->tokenFor($staff))
            ->assertStatus(403);
    }

    /** 16. Owner with hidden developer role can edit self & change password without losing roles or username */
    public function test_owner_with_developer_role_can_update_own_password_and_preserve_username_and_roles(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $devRole = Role::firstOrCreate(
            ['name' => 'developer', 'tenant_id' => null],
            ['description' => 'Developer', 'is_default' => true]
        );
        $owner->roles()->attach($devRole->id);
        $ownerRole = Role::where('name', 'owner')->firstOrFail();

        $headers = $this->tokenFor($owner);

        // GET /api/users/{owner} returns username and is_active
        $this->getJson("/api/users/{$owner->id}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.username', $owner->username)
            ->assertJsonPath('data.is_active', true);

        // PUT /api/users/{owner} with new password + role_ids including developer role succeeds and keeps developer role
        $this->putJson("/api/users/{$owner->id}", [
            'name'     => 'Updated Owner',
            'username' => $owner->username,
            'email'    => $owner->email,
            'password' => 'OwnerUpdated1',
            'role_ids' => [$ownerRole->id, $devRole->id],
        ], $headers)->assertStatus(200);

        $fresh = $owner->fresh();
        $this->assertTrue(Hash::check('OwnerUpdated1', $fresh->password));
        $this->assertTrue($fresh->hasRole('owner'));
        $this->assertTrue($fresh->hasRole('developer'));
        $this->assertEquals($owner->username, $fresh->username);
    }

    // ── USER CONTROL USERNAME FLEXIBILITY & PERMANENT NON-REUSE TESTS ──

    /** 17. User Control accepts plain-letter, numeric, and special-character usernames and never allows reuse */
    public function test_user_control_accepts_flexible_usernames_and_permanently_blocks_reuse(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $cashierRole = Role::firstOrCreate(
            ['name' => 'cashier', 'tenant_id' => null],
            ['description' => 'Cashier', 'is_default' => true]
        );
        $headers = $this->tokenFor($owner);

        // Create users with: plain letters only, numbers only, and special characters
        $usernames = ['nakibinge', '0781327479', 'cashier#1@pos'];
        $createdIds = [];

        foreach ($usernames as $uname) {
            $res = $this->postJson('/api/users', [
                'name'     => 'Staff ' . $uname,
                'username' => $uname,
                'password' => 'GoodPass1',
                'role_ids' => [$cashierRole->id],
            ], $headers);

            $res->assertStatus(201)
                ->assertJsonPath('data.username', strtolower($uname));

            $createdIds[$uname] = $res->json('data.id');
        }

        // Duplicate while active (different case) -> 422
        $this->postJson('/api/users', [
            'name'     => 'Duplicate Staff',
            'username' => 'NAKIBINGE',
            'password' => 'GoodPass1',
            'role_ids' => [$cashierRole->id],
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['username']);

        // Delete the special-character staff user
        $this->deleteJson("/api/users/{$createdIds['cashier#1@pos']}", [], $headers)
            ->assertStatus(200);

        // Trying to reuse the deleted user's username -> still 422!
        $this->postJson('/api/users', [
            'name'     => 'Reuse Attempt',
            'username' => 'cashier#1@pos',
            'password' => 'GoodPass1',
            'role_ids' => [$cashierRole->id],
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['username']);

        // Change 'nakibinge' to 'nakibinge.new'
        $this->putJson("/api/users/{$createdIds['nakibinge']}", [
            'username' => 'nakibinge.new',
        ], $headers)->assertStatus(200);

        // Trying to reuse the vacated 'nakibinge' username -> still 422!
        $this->postJson('/api/users', [
            'name'     => 'Old Username Reuse',
            'username' => 'nakibinge',
            'password' => 'GoodPass1',
            'role_ids' => [$cashierRole->id],
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['username']);
    }
}
