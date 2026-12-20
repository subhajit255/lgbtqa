<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\PostComment;
use App\Models\PostLove;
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

    public function test_feed_supports_sorting_and_filters()
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        $old = Post::create([
            'user_id' => $user->id,
            'title' => 'Old Popular Post',
            'description' => 'First post',
            'visibility' => 'PUBLIC',
            'status' => 'active',
        ]);
        $old->forceFill(['created_at' => now()->subDays(5)])->save();

        $mid = Post::create([
            'user_id' => $user->id,
            'title' => 'Middle Loved Post',
            'description' => 'Second post',
            'visibility' => 'FRIENDS',
            'status' => 'active',
        ]);
        $mid->forceFill(['created_at' => now()->subDays(2)])->save();

        $new = Post::create([
            'user_id' => $user->id,
            'title' => 'Newest Post',
            'description' => 'Third post',
            'visibility' => 'PUBLIC',
            'status' => 'active',
        ]);
        $new->forceFill(['created_at' => now()])->save();

        // Engagement: $old gets 3 comments + 1 love = 4; $mid gets 2 loves = 2; $new gets 0
        PostLove::create(['post_id' => $old->id, 'user_id' => $user->id]);
        for ($i = 0; $i < 3; $i++) {
            PostComment::create(['post_id' => $old->id, 'user_id' => $user->id, 'comment' => "C{$i}"]);
        }
        $other = User::factory()->create();
        PostLove::create(['post_id' => $mid->id, 'user_id' => $user->id]);
        PostLove::create(['post_id' => $mid->id, 'user_id' => $other->id]);

        // Default / newest
        $newest = collect($this->getJson('/api/posts/feed?sort=newest')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Newest Post', 'Middle Loved Post', 'Old Popular Post'], $newest);

        // Oldest
        $oldest = collect($this->getJson('/api/posts/feed?sort=oldest')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Old Popular Post', 'Middle Loved Post', 'Newest Post'], $oldest);

        // Popular (total engagement)
        $popular = collect($this->getJson('/api/posts/feed?sort=popular')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Old Popular Post', 'Middle Loved Post', 'Newest Post'], $popular);

        // Most loved
        $mostLoved = collect($this->getJson('/api/posts/feed?sort=most_loved')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Middle Loved Post', 'Old Popular Post', 'Newest Post'], $mostLoved);

        // Most commented
        $mostCommented = collect($this->getJson('/api/posts/feed?sort=most_commented')->assertOk()->json('data'))->pluck('title')->first();
        $this->assertSame('Old Popular Post', $mostCommented);

        // Filters: visibility & search
        $friendsOnly = collect($this->getJson('/api/posts/feed?visibility=FRIENDS')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Middle Loved Post'], $friendsOnly);

        $searched = collect($this->getJson('/api/posts/feed?search=Newest')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Newest Post'], $searched);
    }
}
