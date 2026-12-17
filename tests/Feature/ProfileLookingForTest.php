<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ProfileLookingForTest extends TestCase
{
    use RefreshDatabase;

    public function test_setup_profile_looking_for_does_not_get_overwritten_by_empty_aliases()
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        $this->postJson('/api/setup/profile', [
            'what_i_am_looking_for' => 3,
            'looking_for' => null,
            'lookingFor' => '',
        ])->assertStatus(200);

        $this->assertDatabaseHas('profiles', [
            'user_id' => $user->id,
            'what_i_am_looking_for' => 3,
        ]);

        $this->postJson('/api/get/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.what_i_am_looking_for', 3)
            ->assertJsonPath('data.looking_for', 3)
            ->assertJsonPath('data.lookingFor', 3);
    }
}
