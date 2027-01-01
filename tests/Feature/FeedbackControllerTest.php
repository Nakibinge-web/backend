<?php

namespace Tests\Feature;

use App\Models\Feedback;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FeedbackControllerTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(string $name, ?int $tenantId = null): Role
    {
        return Role::firstOrCreate(
            ['name' => $name, 'tenant_id' => $tenantId],
            ['description' => ucfirst($name) . ' role', 'is_default' => $tenantId === null]
        );
    }

    private function createTenantWithUser(string $roleName, array $tenantOverrides = []): array
    {
        $tenant = Tenant::create(array_merge([
            'name'                    => 'Feedback Biz ' . uniqid(),
            'email'                   => 'fb_' . uniqid() . '@example.test',
            'phone'                   => '0770000111',
            'subscription_plan'       => 'business',
            'subscription_status'     => 'active',
            'subscription_expires_at' => now()->addDays(30),
        ], $tenantOverrides));

        $role = $this->createRole($roleName);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name'      => ucfirst($roleName) . ' User',
            'email'     => $roleName . '_' . uniqid() . '@example.test',
            'password'  => Hash::make('Password1!'),
            'is_active' => true,
        ]);
        $user->roles()->attach($role->id);

        return [$tenant, $user];
    }

    public function test_owner_can_submit_feedback_but_cannot_view_sent_reviews_in_tenant_api(): void
    {
        [$tenant, $owner] = $this->createTenantWithUser('owner');
        Sanctum::actingAs($owner);

        $createRes = $this->postJson('/api/settings/feedback', [
            'rating'   => 5,
            'category' => 'usability',
            'comment'  => 'Catalog Plus has made tracking our daily sales super fast.',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.submitted', true);

        $feedbackId = $createRes->json('data.id');
        $this->assertDatabaseHas('feedbacks', [
            'id'            => $feedbackId,
            'tenant_id'     => $tenant->id,
            'user_id'       => $owner->id,
            'rating'        => 5,
            'category'      => 'usability',
            'review_status' => 'new',
        ]);

        // Tenants must NOT be able to list, read, edit, or delete submitted reviews
        $this->getJson('/api/settings/feedback')->assertStatus(405);
        $this->getJson("/api/settings/feedback/{$feedbackId}")->assertStatus(404);
        $this->putJson("/api/settings/feedback/{$feedbackId}", [
            'rating'  => 4,
            'comment' => 'Updated comment',
        ])->assertStatus(404);
        $this->deleteJson("/api/settings/feedback/{$feedbackId}")->assertStatus(404);

        // Tenants also cannot access the Developer Portal reviews endpoints
        $this->getJson('/api/developer/feedback')->assertStatus(403);
        $this->getJson("/api/developer/feedback/{$feedbackId}")->assertStatus(403);
        $this->patchJson("/api/developer/feedback/{$feedbackId}/review", [
            'review_status' => 'reviewed',
        ])->assertStatus(403);
        $this->deleteJson("/api/developer/feedback/{$feedbackId}")->assertStatus(403);
    }

    public function test_feedback_validation_enforces_star_range_and_comment_requirements(): void
    {
        [, $owner] = $this->createTenantWithUser('owner');
        Sanctum::actingAs($owner);

        // Rating too low (0)
        $this->postJson('/api/settings/feedback', [
            'rating'  => 0,
            'comment' => 'Missing stars',
        ])->assertStatus(422)->assertJsonPath('success', false);

        // Rating too high (6)
        $this->postJson('/api/settings/feedback', [
            'rating'  => 6,
            'comment' => 'Too many stars',
        ])->assertStatus(422)->assertJsonPath('success', false);

        // Blank comment
        $this->postJson('/api/settings/feedback', [
            'rating'  => 5,
            'comment' => '   ',
        ])->assertStatus(422)->assertJsonPath('success', false);

        // Invalid category
        $this->postJson('/api/settings/feedback', [
            'rating'   => 4,
            'category' => 'invalid_category',
            'comment'  => 'Valid comment text',
        ])->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_non_owner_staff_cannot_submit_feedback(): void
    {
        [, $cashier] = $this->createTenantWithUser('cashier');
        Sanctum::actingAs($cashier);

        $this->postJson('/api/settings/feedback', [
            'rating'  => 5,
            'comment' => 'Cashier attempting to submit owner feedback',
        ])->assertStatus(403);
    }

    public function test_owner_with_expired_subscription_can_still_submit_feedback_in_settings(): void
    {
        [, $expiredOwner] = $this->createTenantWithUser('owner', [
            'subscription_plan'       => 'free',
            'subscription_status'     => 'expired',
            'subscription_expires_at' => now()->subDays(2),
        ]);

        Sanctum::actingAs($expiredOwner);

        $this->postJson('/api/settings/feedback', [
            'rating'  => 4,
            'comment' => 'Helpful platform, renewing our subscription soon.',
        ])->assertStatus(201)->assertJsonPath('success', true);
    }

    public function test_only_developers_can_view_filter_review_and_delete_all_tenants_feedback(): void
    {
        [$tenantA, $ownerA] = $this->createTenantWithUser('owner');
        [$tenantB, $ownerB] = $this->createTenantWithUser('owner');

        $fbA = Feedback::create([
            'tenant_id'     => $tenantA->id,
            'user_id'       => $ownerA->id,
            'rating'        => 5,
            'category'      => 'general',
            'comment'       => 'Tenant A loves Catalog Plus!',
            'review_status' => 'new',
        ]);
        $fbB = Feedback::create([
            'tenant_id'     => $tenantB->id,
            'user_id'       => $ownerB->id,
            'rating'        => 2,
            'category'      => 'performance',
            'comment'       => 'Tenant B wants faster CSV exports.',
            'review_status' => 'new',
        ]);

        // Normal owner cannot access developer feedback feed or review endpoint
        Sanctum::actingAs($ownerA);
        $this->getJson('/api/developer/feedback')->assertStatus(403);
        $this->patchJson("/api/developer/feedback/{$fbB->id}/review", [
            'review_status' => 'reviewed',
        ])->assertStatus(403);

        // Developer user with portal access permission can inspect, filter, review, and delete feedback
        $devPerm = Permission::firstOrCreate(
            ['name' => 'developer.portal.access'],
            ['description' => 'Developer portal access']
        );
        $devRole = $this->createRole('developer');
        $devRole->permissions()->syncWithoutDetaching([$devPerm->id]);
        $ownerA->roles()->syncWithoutDetaching([$devRole->id]);

        Sanctum::actingAs($ownerA->fresh('roles.permissions'));

        // List all + verify summary breakdown
        $this->getJson('/api/developer/feedback')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.average_rating', 3.5)
            ->assertJsonPath('summary.unreviewed', 2)
            ->assertJsonPath('summary.five_star', 1)
            ->assertJsonPath('summary.low_rating', 1)
            ->assertJsonPath('pagination.total', 2);

        // Filter by rating
        $this->getJson('/api/developer/feedback?rating=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fbB->id);

        // Show single item
        $this->getJson("/api/developer/feedback/{$fbB->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $fbB->id)
            ->assertJsonPath('data.tenant.id', $tenantB->id);

        // Invalid status rejected
        $this->patchJson("/api/developer/feedback/{$fbB->id}/review", [
            'review_status' => 'invalid_status',
        ])->assertStatus(422);

        // Mark feedback B as resolved with internal developer notes
        $this->patchJson("/api/developer/feedback/{$fbB->id}/review", [
            'review_status'   => 'resolved',
            'developer_notes' => 'Optimized CSV export query and deployed fix.',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.review_status', 'resolved')
            ->assertJsonPath('data.developer_notes', 'Optimized CSV export query and deployed fix.')
            ->assertJsonPath('data.reviewed_by', $ownerA->id)
            ->assertJsonPath('summary.unreviewed', 1)
            ->assertJsonPath('summary.resolved', 1);

        $this->assertDatabaseHas('feedbacks', [
            'id'              => $fbB->id,
            'review_status'   => 'resolved',
            'developer_notes' => 'Optimized CSV export query and deployed fix.',
            'reviewed_by'     => $ownerA->id,
        ]);

        // Filter by review_status=resolved returns only fbB
        $this->getJson('/api/developer/feedback?review_status=resolved')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fbB->id);

        // Developer dashboard stats includes feedback summary
        $this->getJson('/api/developer/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('data.feedback.total', 2)
            ->assertJsonPath('data.feedback.unreviewed', 1)
            ->assertJsonPath('data.feedback.resolved', 1);

        // Developer can delete a feedback entry
        $this->deleteJson("/api/developer/feedback/{$fbA->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary.total', 1);
        $this->assertDatabaseMissing('feedbacks', ['id' => $fbA->id]);
    }
}
