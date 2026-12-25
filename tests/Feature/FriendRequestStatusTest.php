<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Models\UserLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class FriendRequestStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_friend_request_status_persists_across_resources_using_existing_enum(): void
    {
        $alice = User::factory()->create(['name' => 'Alice', 'is_active' => 1, 'is_blocked' => 0]);
        $bob = User::factory()->create(['name' => 'Bob', 'is_active' => 1, 'is_blocked' => 0]);
        $carol = User::factory()->create(['name' => 'Carol', 'is_active' => 1, 'is_blocked' => 0]);

        foreach ([$alice, $bob, $carol] as $u) {
            Profile::create(['user_id' => $u->id, 'guest_mode' => 0, 'no_one_at_all' => 0]);
            UserLocation::create(['user_id' => $u->id, 'lat' => 9.0121, 'lng' => 38.7757]);
        }

        // 1. Before any request: status is null, is_friend false
        Passport::actingAs($alice);
        $this->getJson("/api/matching/user-details/{$bob->id}")
            ->assertOk()
            ->assertJsonPath('data.friend_request_status', null)
            ->assertJsonPath('data.friend_request_id', null)
            ->assertJsonPath('data.is_friend', false);

        // 2. Send request -> returns request_id, status='pending', sender_id
        $sendRes = $this->postJson("/api/friends/request/{$bob->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.sender_id', $alice->id)
            ->assertJsonPath('data.is_friend', false);

        $requestId = $sendRes->json('data.request_id');
        $this->assertNotNull($requestId);

        // Duplicate request blocked
        $this->postJson("/api/friends/request/{$bob->id}")->assertStatus(400);

        // 3. Profile details & map/users show status='pending'
        $this->getJson("/api/matching/user-details/{$bob->id}")
            ->assertOk()
            ->assertJsonPath('data.friend_request_id', $requestId)
            ->assertJsonPath('data.friend_request_status', 'pending')
            ->assertJsonPath('data.friend_request_sender_id', $alice->id)
            ->assertJsonPath('data.is_friend', false);

        $bobOnMap = collect($this->getJson('/api/map/users')->assertOk()->json('data'))->firstWhere('id', $bob->id);
        $this->assertSame('pending', $bobOnMap['friend_request_status']);
        $this->assertSame($requestId, $bobOnMap['friend_request_id']);
        $this->assertFalse($bobOnMap['is_friend']);

        // 4. Bob sees pending count = 1, friends count = 0
        Passport::actingAs($bob);
        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.pending_friend_requests_count', 1)
            ->assertJsonPath('data.friends_count', 0);

        // 5. Bob accepts -> accepted & counts updated
        $this->postJson("/api/friends/accept/{$requestId}")->assertOk();

        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.pending_friend_requests_count', 0)
            ->assertJsonPath('data.friends_count', 1);

        $this->getJson("/api/matching/user-details/{$alice->id}")
            ->assertOk()
            ->assertJsonPath('data.friend_request_status', 'accepted')
            ->assertJsonPath('data.is_friend', true);

        // 6. Reject flow -> status='rejected', is_friend=false
        Passport::actingAs($alice);
        $carolReqId = $this->postJson("/api/friends/request/{$carol->id}")->assertOk()->json('data.request_id');
        Passport::actingAs($carol);
        $this->postJson("/api/friends/reject/{$carolReqId}")->assertOk();

        Passport::actingAs($alice);
        $this->getJson("/api/matching/user-details/{$carol->id}")
            ->assertOk()
            ->assertJsonPath('data.friend_request_status', 'rejected')
            ->assertJsonPath('data.is_friend', false);
    }
}
