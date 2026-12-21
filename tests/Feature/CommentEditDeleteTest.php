<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\PostComment;
use App\Models\Status;
use App\Models\StatusComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class CommentEditDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_post_comment_edit_and_delete_permissions(): void
    {
        $postOwner = User::factory()->create();
        $commenter = User::factory()->create();
        $stranger = User::factory()->create();

        $post = Post::create([
            'user_id' => $postOwner->id,
            'title' => 'Test Post',
            'description' => 'Body',
            'visibility' => 'PUBLIC',
            'status' => 'active',
        ]);

        $comment = PostComment::create([
            'post_id' => $post->id,
            'user_id' => $commenter->id,
            'comment' => 'Original comment',
        ]);

        $reply = PostComment::create([
            'post_id' => $post->id,
            'user_id' => $postOwner->id,
            'parent_id' => $comment->id,
            'comment' => 'A reply',
        ]);

        // Stranger cannot edit or delete
        Passport::actingAs($stranger);
        $this->putJson("/api/posts/{$post->id}/comments/{$comment->id}", ['comment' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/posts/{$post->id}/comments/{$comment->id}")->assertStatus(403);

        // Post owner cannot edit another user's comment
        Passport::actingAs($postOwner);
        $this->putJson("/api/posts/{$post->id}/comments/{$comment->id}", ['comment' => 'Owner edit'])->assertStatus(403);

        // Commenter can edit
        Passport::actingAs($commenter);
        $this->putJson("/api/posts/{$post->id}/comments/{$comment->id}", ['comment' => 'Edited comment'])
            ->assertOk()
            ->assertJsonPath('data.comment', 'Edited comment');

        // Post owner can delete comment (and replies)
        Passport::actingAs($postOwner);
        $this->deleteJson("/api/posts/{$post->id}/comments/{$comment->id}")->assertOk();

        $this->assertDatabaseMissing('post_comments', ['id' => $comment->id]);
        $this->assertDatabaseMissing('post_comments', ['id' => $reply->id]);
    }

    public function test_status_comment_edit_and_delete_permissions(): void
    {
        $statusOwner = User::factory()->create();
        $commenter = User::factory()->create();
        $stranger = User::factory()->create();

        $status = Status::create([
            'user_id' => $statusOwner->id,
            'type' => 'text',
            'content' => 'My status',
            'expires_at' => now()->addHours(24),
        ]);

        $comment = StatusComment::create([
            'status_id' => $status->id,
            'user_id' => $commenter->id,
            'comment' => 'Original status comment',
        ]);

        $reply = StatusComment::create([
            'status_id' => $status->id,
            'user_id' => $statusOwner->id,
            'parent_id' => $comment->id,
            'comment' => 'Reply',
        ]);

        // Stranger cannot edit or delete
        Passport::actingAs($stranger);
        $this->putJson("/api/statuses/{$status->id}/comments/{$comment->id}", ['comment' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/statuses/{$status->id}/comments/{$comment->id}")->assertStatus(403);

        // Commenter can edit
        Passport::actingAs($commenter);
        $this->putJson("/api/statuses/{$status->id}/comments/{$comment->id}", ['comment' => 'Updated status comment'])
            ->assertOk()
            ->assertJsonPath('data.comment', 'Updated status comment');

        // Status owner can delete comment (and replies)
        Passport::actingAs($statusOwner);
        $this->deleteJson("/api/statuses/{$status->id}/comments/{$comment->id}")->assertOk();

        $this->assertDatabaseMissing('status_comments', ['id' => $comment->id]);
        $this->assertDatabaseMissing('status_comments', ['id' => $reply->id]);
    }
}
