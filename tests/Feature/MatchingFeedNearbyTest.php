<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class MatchingFeedNearbyTest extends TestCase
{
    use RefreshDatabase;

    public function test_nearby_feed_returns_200_ordered_by_distance_without_ambiguous_id(): void
    {
        $viewer = User::factory()->create(['name' => 'Viewer']);
        UserLocation::create([
            'user_id' => $viewer->id,
            'lat' => 47.3769,
            'lng' => 8.5417,
        ]);

        // Same coordinates as viewer (checks acos clamping)
        $sameLoc = User::factory()->create(['name' => 'Same Place']);
        UserLocation::create([
            'user_id' => $sameLoc->id,
            'lat' => 47.3769,
            'lng' => 8.5417,
        ]);

        $farUser = User::factory()->create(['name' => 'Far Away']);
        UserLocation::create([
            'user_id' => $farUser->id,
            'lat' => 47.8269,
            'lng' => 8.5417,
        ]);

        Passport::actingAs($viewer);

        $response = $this->getJson('/api/matching/feed?tab=nearby&page=1')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $names = collect($response->json('data.data'))->pluck('name')->all();
        $this->assertSame(['Same Place', 'Far Away'], $names);
    }
}
