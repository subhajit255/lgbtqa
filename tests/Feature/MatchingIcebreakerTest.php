<?php

namespace Tests\Feature;

use App\Models\FriendRequest;
use App\Models\User;
use App\Models\UserSwipe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class MatchingIcebreakerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('fcm_oauth_access_token', 'mock_oauth_token', 3000);
        config()->set('services.firebase.project_id', 'joinpm-dev');
    }

    public function test_icebreaker_creates_friend_request_when_not_friends_and_skips_user_icebreakers_table(): void
    {
        Http::fake([
            'https://fcm.googleapis.com/v1/projects/joinpm-dev/messages:send' => Http::response([
                'name' => 'projects/joinpm-dev/messages/100',
            ], 200),
        ]);

        $sender = User::factory()->create(['name' => 'Alice']);
        $receiver = User::factory()->create(['name' => 'Bob', 'fcm_token' => 'bob_fcm_token']);

        UserSwipe::create([
            'user_id' => $sender->id,
            'target_user_id' => $receiver->id,
            'action' => 'like',
            'is_match' => false,
        ]);

        Passport::actingAs($sender);

        $response = $this->postJson('/api/matching/icebreaker', [
            'receiver_id' => $receiver->id,
            'type' => 'message',
            'content' => 'Hey Bob! Loved your profile.',
        ]);

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'is_friends' => false,
            'message' => 'Hey Bob! Loved your profile.',
        ]);

        // Must NOT insert into user_icebreakers
        $this->assertDatabaseCount('user_icebreakers', 0);

        // Must insert into friend_requests as pending with icebreaker details
        $this->assertDatabaseHas('friend_requests', [
            'user_id' => $sender->id,
            'friend_id' => $receiver->id,
            'status' => 'pending',
            'icebreaker_type' => 'message',
            'icebreaker_message' => 'Hey Bob! Loved your profile.',
        ]);

        Http::assertSentCount(1);
    }

    public function test_icebreaker_returns_is_friends_true_without_creating_duplicate_friend_request(): void
    {
        Http::fake([
            'https://fcm.googleapis.com/v1/projects/joinpm-dev/messages:send' => Http::response([
                'name' => 'projects/joinpm-dev/messages/101',
            ], 200),
        ]);

        $sender = User::factory()->create(['name' => 'Alice']);
        $receiver = User::factory()->create(['name' => 'Bob', 'fcm_token' => 'bob_fcm_token']);

        UserSwipe::create([
            'user_id' => $sender->id,
            'target_user_id' => $receiver->id,
            'action' => 'like',
            'is_match' => true,
        ]);

        // Already friends (accepted)
        FriendRequest::create([
            'user_id' => $receiver->id,
            'friend_id' => $sender->id,
            'status' => 'accepted',
        ]);

        Passport::actingAs($sender);

        $response = $this->postJson('/api/matching/icebreaker', [
            'receiver_id' => $receiver->id,
            'type' => 'nudge',
            'content' => 'Wave!',
        ]);

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'is_friends' => true,
            'message' => 'Wave!',
        ]);

        $this->assertDatabaseCount('user_icebreakers', 0);
        $this->assertDatabaseCount('friend_requests', 1);
        Http::assertSentCount(1);
    }

    public function test_chat_user_list_shows_friends_and_icebreaker_users_without_impacting_friends_list(): void
    {
        $me = User::factory()->create(['name' => 'Me', 'is_active' => 1, 'is_blocked' => 0]);
        $friend = User::factory()->create(['name' => 'Accepted Friend', 'is_active' => 1, 'is_blocked' => 0]);
        $icebreakerUser = User::factory()->create(['name' => 'Icebreaker User', 'is_active' => 1, 'is_blocked' => 0]);
        $normalPending = User::factory()->create(['name' => 'Normal Pending', 'is_active' => 1, 'is_blocked' => 0]);
        $stranger = User::factory()->create(['name' => 'Stranger', 'is_active' => 1, 'is_blocked' => 0]);

        // Accepted friend
        FriendRequest::create([
            'user_id' => $me->id,
            'friend_id' => $friend->id,
            'status' => 'accepted',
        ]);

        // Pending icebreaker (sent by me or received by me)
        FriendRequest::create([
            'user_id' => $me->id,
            'friend_id' => $icebreakerUser->id,
            'status' => 'pending',
            'icebreaker_type' => 'nudge',
            'icebreaker_message' => 'Hey!',
        ]);

        // Normal pending friend request (no icebreaker) -> must NOT show in chatUserList
        FriendRequest::create([
            'user_id' => $me->id,
            'friend_id' => $normalPending->id,
            'status' => 'pending',
        ]);

        Passport::actingAs($me);

        $chatUsersRes = $this->getJson('/api/chats/users');
        $chatUsersRes->assertOk();

        $ids = collect($chatUsersRes->json('data.data'))->pluck('id')->all();
        $this->assertContains($friend->id, $ids);
        $this->assertContains($icebreakerUser->id, $ids);
        $this->assertNotContains($normalPending->id, $ids);
        $this->assertNotContains($stranger->id, $ids);

        // User::friends() must remain unaffected (only accepted friend)
        $this->assertEquals([$friend->id], $me->friends()->pluck('id')->all());
    }

    public function test_chat_message_index_and_store_return_is_friends_and_icebreaker_fields(): void
    {
        $me = User::factory()->create(['name' => 'Me']);
        $icebreakerUser = User::factory()->create(['name' => 'Icebreaker User']);

        FriendRequest::create([
            'user_id' => $me->id,
            'friend_id' => $icebreakerUser->id,
            'status' => 'pending',
            'icebreaker_type' => 'message',
            'icebreaker_message' => 'Hey!',
        ]);

        $chat = \App\Models\Chat::create(['is_group' => false]);
        \App\Models\ChatParticipant::create(['chat_id' => $chat->id, 'user_id' => $me->id]);
        \App\Models\ChatParticipant::create(['chat_id' => $chat->id, 'user_id' => $icebreakerUser->id]);

        \Illuminate\Support\Facades\Event::fake([\App\Events\MessageSent::class]);
        Passport::actingAs($me);

        // 1. Message store returns is_friends = false + icebreaker details
        $storeRes = $this->postJson("/api/chats/{$chat->id}/messages", [
            'type' => 'text',
            'message' => 'Following up!',
        ]);
        $storeRes->assertStatus(201);
        $storeRes->assertJsonPath('is_friends', false);
        $storeRes->assertJsonPath('icebreaker_type', 'message');
        $storeRes->assertJsonPath('icebreaker_message', 'Hey!');

        // 2. Message index returns is_friends = false + sender_id + receiver_id + icebreaker details
        $indexRes = $this->getJson("/api/chats/{$chat->id}/messages");
        $indexRes->assertOk();
        $indexRes->assertJsonPath('is_friends', false);
        $indexRes->assertJsonPath('sender_id', $me->id);
        $indexRes->assertJsonPath('receiver_id', $icebreakerUser->id);
        $indexRes->assertJsonPath('icebreaker_type', 'message');
        $indexRes->assertJsonPath('icebreaker_message', 'Hey!');
    }

    public function test_chat_user_list_orders_by_latest_message_descending(): void
    {
        $me = User::factory()->create(['name' => 'Me', 'is_active' => 1, 'is_blocked' => 0]);
        $olderUser = User::factory()->create(['name' => 'Older Chat User', 'is_active' => 1, 'is_blocked' => 0]);
        $newerUser = User::factory()->create(['name' => 'Newer Chat User', 'is_active' => 1, 'is_blocked' => 0]);

        FriendRequest::create(['user_id' => $me->id, 'friend_id' => $olderUser->id, 'status' => 'accepted']);
        FriendRequest::create(['user_id' => $me->id, 'friend_id' => $newerUser->id, 'status' => 'accepted']);

        $olderChat = \App\Models\Chat::create(['is_group' => false]);
        \App\Models\ChatParticipant::create(['chat_id' => $olderChat->id, 'user_id' => $me->id]);
        \App\Models\ChatParticipant::create(['chat_id' => $olderChat->id, 'user_id' => $olderUser->id]);
        $m1 = \App\Models\Message::create([
            'chat_id' => $olderChat->id,
            'sender_id' => $olderUser->id,
            'type' => 'text',
            'message' => 'Old message',
        ]);
        \App\Models\Message::where('id', $m1->id)->update(['created_at' => now()->subHours(2)]);

        $newerChat = \App\Models\Chat::create(['is_group' => false]);
        \App\Models\ChatParticipant::create(['chat_id' => $newerChat->id, 'user_id' => $me->id]);
        \App\Models\ChatParticipant::create(['chat_id' => $newerChat->id, 'user_id' => $newerUser->id]);
        $m2 = \App\Models\Message::create([
            'chat_id' => $newerChat->id,
            'sender_id' => $newerUser->id,
            'type' => 'text',
            'message' => 'Newest message',
        ]);
        \App\Models\Message::where('id', $m2->id)->update(['created_at' => now()->subMinute()]);

        Passport::actingAs($me);

        $res = $this->getJson('/api/chats/users');
        $res->assertOk();

        $ids = collect($res->json('data.data'))->pluck('id')->all();
        $this->assertEquals([$newerUser->id, $olderUser->id], $ids);
    }
}
