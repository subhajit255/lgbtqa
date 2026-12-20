<?php

namespace Tests\Feature;

use App\Models\BadgeColor;
use App\Models\BadgeStyle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Passport\Passport;
use Tests\TestCase;

class KycHideBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_kyc_verify_saves_hide_badge_and_returns_it_in_profile(): void
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        $style = BadgeStyle::create(['name' => 'Verified Checkmark', 'status' => 1]);
        $color = BadgeColor::create(['name' => 'Blue', 'color_code' => '#1D9BF0', 'status' => 1]);

        // Before KYC submission, hide_badge defaults to false
        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.kyc_verification.hide_badge', false);

        // Submit KYC with hide_badge = true
        $this->post('/api/kyc/verify', [
            'govt_id_image' => UploadedFile::fake()->image('govt.jpg'),
            'identity_image' => UploadedFile::fake()->image('selfie.jpg'),
            'badge_style_id' => $style->id,
            'badge_color_id' => $color->id,
            'hide_badge' => 'true',
        ])->assertOk()
          ->assertJsonPath('data.hide_badge', true);

        $this->assertDatabaseHas('kyc_verifications', [
            'user_id' => $user->id,
            'hide_badge' => 1,
        ]);

        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.kyc_verification.hide_badge', true);

        // Update KYC with hide_badge = false
        $this->post('/api/kyc/verify', [
            'badge_style_id' => $style->id,
            'badge_color_id' => $color->id,
            'hide_badge' => false,
        ])->assertOk()
          ->assertJsonPath('data.hide_badge', false);

        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.kyc_verification.hide_badge', false);
    }
}
