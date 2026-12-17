<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PostApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_post_without_media_succeeds()
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        // 1. Omitting media completely
        $this->postJson('/api/posts/create', [
            'title' => 'Text Only Post',
            'description' => 'Hello community without image!',
        ])
            ->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.title', 'Text Only Post');

        // 2. Sending empty string or empty array for media (common in form-data / Swagger)
        $this->postJson('/api/posts/create', [
            'description' => 'Another text only post',
            'media' => '',
        ])
            ->assertStatus(200)
            ->assertJsonPath('status', true);

        $this->postJson('/api/posts/create', [
            'description' => 'Third text only post',
            'media' => [''],
        ])
            ->assertStatus(200)
            ->assertJsonPath('status', true);
    }

    public function test_create_post_without_description_and_without_media_fails()
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        $this->postJson('/api/posts/create', [
            'title' => 'Empty Post',
            'media' => [''],
        ])->assertStatus(422);
    }

    public function test_update_post_without_media_succeeds()
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        $post = Post::create([
            'user_id' => $user->id,
            'title' => 'Original Title',
            'description' => 'Original description',
            'visibility' => 'PUBLIC',
            'status' => 'active',
        ]);

        // Update without new_media or remove_media
        $this->postJson("/api/posts/update/{$post->id}", [
            'title' => 'Updated Title',
            'description' => 'Updated description without media',
            'new_media' => [''],
            'remove_media' => '',
        ])
            ->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.title', 'Updated Title')
            ->assertJsonPath('data.description', 'Updated description without media');
    }
}
