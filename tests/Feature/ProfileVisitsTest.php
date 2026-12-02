<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VisitorHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;

class ProfileVisitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_visit_profile_and_log_visit()
    {
        $visitor = User::factory()->create();
        $visited = User::factory()->create();

        $response = $this->actingAs($visitor, 'api')->postJson('/api/profile/visit', [
            'visited_id' => $visited->id
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'status' => true,
            'message' => 'Visit logged successfully'
        ]);

        $this->assertDatabaseHas('visitor_histories', [
            'visitor_id' => $visitor->id,
            'visited_id' => $visited->id
        ]);
    }

    public function test_user_can_toggle_hide_my_visits()
    {
        $user = User::factory()->create(['hide_my_visits' => false]);

        $response = $this->actingAs($user, 'api')->postJson('/api/toggle-hide-visits', [
            'status' => 1
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'status' => true,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'hide_my_visits' => true
        ]);

        // Set back to 0 (show visits)
        $this->actingAs($user, 'api')->postJson('/api/toggle-hide-visits', [
            'status' => 0
        ])->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'hide_my_visits' => false
        ]);
    }



    public function test_user_can_get_visitors()
    {
        $visited = User::factory()->create(['hide_my_visits' => 0]);
        $visitor1 = User::factory()->create(['hide_my_visits' => 0]);
        $visitor2 = User::factory()->create(['hide_my_visits' => 0]);
        $hiddenVisitor = User::factory()->create(['hide_my_visits' => 1]);

        VisitorHistory::create([
            'visitor_id' => $visitor1->id,
            'visited_id' => $visited->id
        ]);

        VisitorHistory::create([
            'visitor_id' => $visitor2->id,
            'visited_id' => $visited->id
        ]);

        VisitorHistory::create([
            'visitor_id' => $hiddenVisitor->id,
            'visited_id' => $visited->id
        ]);

        $response = $this->actingAs($visited, 'api')->getJson('/api/profile/visitors');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'data'
            ]
        ]);
        $this->assertCount(2, $response->json('data.data'));

        // When visited user turns hide_my_visits = 1 (hide), visitors list is blocked
        $visited->update(['hide_my_visits' => 1]);
        $this->actingAs($visited, 'api')->getJson('/api/profile/visitors')
            ->assertStatus(400);
    }
}
