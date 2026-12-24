<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Models\UserLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class NearbyUsersPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithLocation(string $name, float $lat, float $lng, ?int $gender = 1, bool $guestMode = false): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'is_active' => 1,
            'is_blocked' => 0,
        ]);

        Profile::create([
            'user_id' => $user->id,
            'display_name' => $name,
            'gender' => $gender,
            'guest_mode' => $guestMode ? 1 : 0,
            'no_one_at_all' => 0,
        ]);

        UserLocation::create([
            'user_id' => $user->id,
            'lat' => $lat,
            'lng' => $lng,
        ]);

        return $user;
    }

    public function test_returns_422_when_no_coordinates_available(): void
    {
        $viewer = User::factory()->create();
        Passport::actingAs($viewer);

        $this->getJson('/api/map/nearby-users')
            ->assertStatus(422)
            ->assertJsonPath('status', false);
    }

    public function test_returns_at_most_5_users_within_20km_with_only_image_name_gender(): void
    {
        // Center point: Zurich (47.3769, 8.5417)
        $viewer = $this->createUserWithLocation('Viewer', 47.3769, 8.5417, 1);
        Passport::actingAs($viewer);

        // 6 users well within 20km
        for ($i = 1; $i <= 6; $i++) {
            $this->createUserWithLocation("Nearby {$i}", 47.3769 + ($i * 0.01), 8.5417, $i % 3 + 1);
        }

        // 1 user outside 20km (~50km away)
        $this->createUserWithLocation('Far User', 47.8269, 8.5417, 2);

        // 1 private/guest user nearby (should be excluded)
        $this->createUserWithLocation('Hidden User', 47.3770, 8.5418, 3, true);

        $response = $this->getJson('/api/map/nearby-users')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('response_code', 200);

        $data = $response->json('data');
        $this->assertCount(5, $data);

        // Closest first, exact keys returned
        $this->assertSame('Nearby 1', $data[0]['name']);
        $this->assertSame(['profile_image', 'name', 'gender', 'gender_name', 'distance_in_km'], array_keys($data[0]));
        $this->assertNotNull($data[0]['gender_name']);
        $this->assertIsNumeric($data[0]['distance_in_km']);

        // Verify query params override works too
        $this->getJson('/api/map/nearby-users?latitude=47.8269&longitude=8.5417')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Far User');
    }
}
