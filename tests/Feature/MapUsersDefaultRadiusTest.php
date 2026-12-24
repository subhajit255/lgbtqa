<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Models\UserLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class MapUsersDefaultRadiusTest extends TestCase
{
    use RefreshDatabase;

    private function createUserAt(string $name, float $lat, float $lng): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => 1, 'is_blocked' => 0]);
        Profile::create([
            'user_id' => $user->id,
            'display_name' => $name,
            'guest_mode' => 0,
            'no_one_at_all' => 0,
        ]);
        UserLocation::create([
            'user_id' => $user->id,
            'lat' => $lat,
            'lng' => $lng,
            'city' => 'Addis Ababa',
        ]);

        return $user;
    }

    public function test_map_users_defaults_to_20km_radius_and_excludes_far_users(): void
    {
        // Viewer in Addis Ababa
        $viewer = $this->createUserAt('You', 9.0121, 38.7757);
        Passport::actingAs($viewer);

        // Nearby user (~5 km away)
        $this->createUserAt('Nearby Mi', 9.0571, 38.7757);

        // Far user (~14,484 km away)
        $this->createUserAt('Candy Orange', -34.6037, -58.3816);

        $response = $this->getJson('/api/map/users')
            ->assertOk()
            ->assertJsonPath('status', true);

        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertSame(['Nearby Mi'], $names, json_encode($response->json('data')));
    }
}
