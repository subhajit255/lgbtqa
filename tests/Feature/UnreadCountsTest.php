<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\ChatParticipant;
use App\Models\Message;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

class UnreadCountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_chats_and_profile_return_accurate_unread_counts(): void
    {
        $me = User::factory()->create();
        $friend = User::factory()->create();

        // 2 unread + 1 read notification
        Notification::create(['user_id' => $me->id, 'title' => 'N1', 'is_read' => 0, 'is_active' => 1, 'for' => 2]);
        Notification::create(['user_id' => $me->id, 'title' => 'N2', 'is_read' => 0, 'is_active' => 1, 'for' => 2]);
        Notification::create(['user_id' => $me->id, 'title' => 'N3', 'is_read' => 1, 'is_active' => 1, 'for' => 2]);

        // Chat with 3 messages from friend (first 1 read) + 1 message from me
        $chat = Chat::create(['is_group' => false]);
        $m1 = Message::create(['chat_id' => $chat->id, 'sender_id' => $friend->id, 'type' => 'text', 'message' => 'Old']);
        Message::create(['chat_id' => $chat->id, 'sender_id' => $friend->id, 'type' => 'text', 'message' => 'New 1']);
        Message::create(['chat_id' => $chat->id, 'sender_id' => $friend->id, 'type' => 'text', 'message' => 'New 2']);
        Message::create(['chat_id' => $chat->id, 'sender_id' => $me->id, 'type' => 'text', 'message' => 'Mine']);

        ChatParticipant::create(['chat_id' => $chat->id, 'user_id' => $me->id, 'last_read_message_id' => $m1->id]);
        ChatParticipant::create(['chat_id' => $chat->id, 'user_id' => $friend->id]);

        Passport::actingAs($me);

        // Notifications API: all returns 3 rows, unread_notifications_count is 2
        $notifAll = $this->getJson('/api/notifications?status=all')->assertOk();
        $this->assertSame(2, $notifAll->json('unread_notifications_count'));
        $this->assertCount(3, $notifAll->json('data'));

        // Notifications API: read returns 1 row, unread_notifications_count is still 2
        $notifRead = $this->getJson('/api/notifications?status=read')->assertOk();
        $this->assertSame(2, $notifRead->json('unread_notifications_count'));
        $this->assertCount(1, $notifRead->json('data'));

        // Chats API: per-chat unread_count is 2, total unread_messages_count is 2
        $chatsRes = $this->getJson('/api/chats')->assertOk();
        $this->assertSame(2, $chatsRes->json('unread_messages_count'));
        $this->assertSame(2, $chatsRes->json('data.0.unread_count'));

        // Profile API: includes both unread counts
        $this->postJson('/api/get/profile')
            ->assertOk()
            ->assertJsonPath('data.unread_notifications_count', 2)
            ->assertJsonPath('data.unread_messages_count', 2);
    }
}
