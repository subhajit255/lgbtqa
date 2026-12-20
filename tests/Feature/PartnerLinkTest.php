<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\PartnerLink;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PartnerLinkTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $name, int $age = 25, ?int $relStatus = 3): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'username' => strtolower(str_replace(' ', '_', $name)),
            'is_active' => 1,
            'is_blocked' => 0,
        ]);

        Profile::create([
            'user_id' => $user->id,
            'display_name' => $name,
            'age' => $age,
            'relationship_status' => $relStatus,
        ]);

        return $user;
    }

    public function test_full_mutual_partner_link_flow_with_notifications_and_visibility(): void
    {
        $alex = $this->makeUser('Alex Rivera', 25, 3);
        $maria = $this->makeUser('Maria River', 24, 1);
        $viewer = $this->makeUser('Viewer User', 26, 1);

        Passport::actingAs($alex);

        // Search finds Maria
        $this->getJson('/api/relationship/partner/search?search=Maria')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $maria->id);

        // Send partner link request
        $reqRes = $this->postJson('/api/relationship/partner/request', [
            'partner_user_id' => $maria->id,
            'relationship_status' => 3,
            'show_on_profile' => true,
        ])->assertOk()
          ->assertJsonPath('data.status', 'pending');

        $linkId = $reqRes->json('data.link_id');

        // Normal in-app notification created for Maria
        $this->assertDatabaseHas('notifications', [
            'user_id' => $maria->id,
            'referenced_user_id' => $alex->id,
            'type' => 'partner_link_request',
        ]);

        // While pending, linked_partner must be null on both profiles
        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.linked_partner', null);

        // Maria sees incoming request and accepts it
        Passport::actingAs($maria);
        $this->getJson('/api/relationship/partner/requests')
            ->assertOk()
            ->assertJsonCount(1, 'data.incoming')
            ->assertJsonPath('data.incoming.0.user.id', $alex->id);

        $this->postJson("/api/relationship/partner/{$linkId}/accept")
            ->assertOk()
            ->assertJsonPath('data.partner.id', $alex->id);

        // Alex gets accepted notification and relationship_status synced on Maria
        $this->assertDatabaseHas('notifications', [
            'user_id' => $alex->id,
            'referenced_user_id' => $maria->id,
            'type' => 'partner_link_accepted',
        ]);
        $this->assertSame(3, $maria->fresh('profile')->profile->relationship_status);

        // Both profiles now show linked_partner
        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.linked_partner.partner.id', $maria->id === $alex->id ? $maria->id : $alex->id);

        Passport::actingAs($viewer);
        $this->getJson("/api/matching/user-details/{$alex->id}")
            ->assertOk()
            ->assertJsonPath('data.linked_partner.partner.id', $maria->id);

        // Alex toggles show_on_profile off -> hidden from viewer, still visible to Alex
        Passport::actingAs($alex);
        $this->postJson('/api/relationship/partner/visibility', [
            'show_on_profile' => false,
        ])->assertOk()
          ->assertJsonPath('data.show_on_profile', false);

        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.linked_partner.show_on_profile', false)
            ->assertJsonPath('data.linked_partner.partner.id', $maria->id);

        Passport::actingAs($viewer);
        $this->getJson("/api/matching/user-details/{$alex->id}")
            ->assertOk()
            ->assertJsonPath('data.linked_partner', null);

        // Maria unlinks -> removed from both profiles and Alex notified
        Passport::actingAs($maria);
        $this->deleteJson("/api/relationship/partner/{$linkId}")->assertOk();

        $this->assertDatabaseHas('partner_links', [
            'id' => $linkId,
            'status' => 'unlinked',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $alex->id,
            'referenced_user_id' => $maria->id,
            'type' => 'partner_link_unlinked',
        ]);
        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.linked_partner', null);
    }

    public function test_age_cohort_isolation_and_auto_unlink_on_block(): void
    {
        $minor = $this->makeUser('Teen User', 17, 3);
        $adult = $this->makeUser('Adult User', 22, 3);
        $adult2 = $this->makeUser('Adult Two', 23, 3);

        Passport::actingAs($minor);
        $this->getJson('/api/relationship/partner/search?search=Adult')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->postJson('/api/relationship/partner/request', [
            'partner_user_id' => $adult->id,
        ])->assertStatus(403);

        // Link two adults, then block -> auto-unlinked
        Passport::actingAs($adult);
        $linkId = $this->postJson('/api/relationship/partner/request', [
            'partner_user_id' => $adult2->id,
        ])->assertOk()->json('data.link_id');

        Passport::actingAs($adult2);
        $this->postJson("/api/relationship/partner/{$linkId}/accept")->assertOk();

        $this->postJson("/api/users/block/{$adult->id}")->assertOk();
        $this->assertDatabaseHas('partner_links', [
            'id' => $linkId,
            'status' => 'unlinked',
        ]);
    }
}
