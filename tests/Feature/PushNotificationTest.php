<?php

namespace Tests\Feature;

use App\Models\PushNotificationQueue;
use App\Models\User;
use App\Traits\PushNotificationTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase, PushNotificationTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('fcm_oauth_access_token');
        config()->set('services.firebase.project_id', 'joinpm-dev');
    }

    public function test_user_can_update_fcm_token(): void
    {
        $user = User::factory()->create(['fcm_token' => null]);
        Passport::actingAs($user);

        $response = $this->postJson('/api/update-fcm-token', [
            'fcm_token' => 'fcm_device_token_abc123',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', true);
        $this->assertEquals('fcm_device_token_abc123', $user->fresh()->fcm_token);
    }

    public function test_send_push_notification_posts_to_joinpm_dev_and_respects_pause(): void
    {
        Cache::put('fcm_oauth_access_token', 'mock_oauth_token', 3000);

        Http::fake([
            'https://fcm.googleapis.com/v1/projects/joinpm-dev/messages:send' => Http::response([
                'name' => 'projects/joinpm-dev/messages/12345',
            ], 200),
        ]);

        $activeUser = User::factory()->create([
            'fcm_token' => 'device_token_1',
            'pause_notifications' => false,
        ]);

        $pausedUser = User::factory()->create([
            'fcm_token' => 'device_token_2',
            'pause_notifications' => true,
        ]);

        // 1. Active user receives push
        $result = $this->sendPushNotification($activeUser->id, 'New Message', 'Hello!', 'chat', ['chat_id' => 42]);
        $this->assertNotFalse($result);

        // 2. Paused user is skipped
        $pausedResult = $this->sendPushNotification($pausedUser->id, 'New Message', 'Hello!', 'chat');
        $this->assertFalse($pausedResult);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://fcm.googleapis.com/v1/projects/joinpm-dev/messages:send'
                && $request->hasHeader('Authorization', 'Bearer mock_oauth_token')
                && $request['message']['token'] === 'device_token_1'
                && $request['message']['notification']['title'] === 'New Message'
                && $request['message']['data']['type'] === 'chat'
                && $request['message']['data']['chat_id'] === '42';
        });
    }

    public function test_send_push_notification_queue_deletes_processed_item(): void
    {
        Cache::put('fcm_oauth_access_token', 'mock_oauth_token', 3000);

        Http::fake([
            'https://fcm.googleapis.com/v1/projects/joinpm-dev/messages:send' => Http::response([
                'name' => 'projects/joinpm-dev/messages/999',
            ], 200),
        ]);

        $queue = PushNotificationQueue::create([
            'fcm_token' => 'queued_device_token',
            'title' => 'Broadcast Title',
            'body' => 'Broadcast Body',
            'type' => 'announcement',
        ]);

        $this->sendPushNotificationQueue($queue);

        $this->assertDatabaseCount('push_notification_queues', 0);
    }

    public function test_base_controller_send_push_helper_with_token_and_user_id(): void
    {
        Cache::put('fcm_oauth_access_token', 'mock_oauth_token', 3000);

        Http::fake([
            'https://fcm.googleapis.com/v1/projects/joinpm-dev/messages:send' => Http::response([
                'name' => 'projects/joinpm-dev/messages/777',
            ], 200),
        ]);

        $user = User::factory()->create([
            'fcm_token' => 'user_saved_token',
            'pause_notifications' => false,
        ]);

        $controller = new class extends \App\Http\Controllers\BaseController {
            public function trigger(string $title, string $body, ?int $userId = null, ?string $fcmToken = null, ?string $type = null, array $data = [], bool $saveNotification = false)
            {
                return $this->sendPush($title, $body, $userId, $fcmToken, $type, $data, $saveNotification);
            }
        };

        // Call with explicit fcm_token + user_id + saveNotification
        $res = $controller->trigger(
            'Match Alert',
            'Someone liked you!',
            $user->id,
            'explicit_fcm_token_xyz',
            'match',
            ['match_id' => 9],
            true
        );

        $this->assertNotFalse($res);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'title' => 'Match Alert',
            'description' => 'Someone liked you!',
            'type' => 'match',
        ]);

        Http::assertSent(function ($request) {
            return $request['message']['token'] === 'explicit_fcm_token_xyz'
                && $request['message']['notification']['title'] === 'Match Alert'
                && $request['message']['data']['match_id'] === '9';
        });
    }

    public function test_send_push_does_not_send_when_user_has_no_fcm_token(): void
    {
        Cache::put('fcm_oauth_access_token', 'mock_oauth_token', 3000);
        Http::fake();

        $userWithoutToken = User::factory()->create([
            'fcm_token' => null,
            'pause_notifications' => false,
        ]);

        $controller = new class extends \App\Http\Controllers\BaseController {
            public function trigger(string $title, string $body, ?int $userId = null, ?string $fcmToken = null)
            {
                return $this->sendPush($title, $body, $userId, $fcmToken);
            }
        };

        $res = $controller->trigger('Hello', 'No token user', $userWithoutToken->id, null);

        $this->assertFalse($res);
        Http::assertNothingSent();
    }

    public function test_chat_and_friend_and_post_apis_trigger_push_only_when_fcm_token_exists(): void
    {
        Cache::put('fcm_oauth_access_token', 'mock_oauth_token', 3000);

        Http::fake([
            'https://fcm.googleapis.com/v1/projects/joinpm-dev/messages:send' => Http::response([
                'name' => 'projects/joinpm-dev/messages/888',
            ], 200),
        ]);

        $sender = User::factory()->create(['name' => 'Alice', 'fcm_token' => 'sender_token']);
        $receiverWithFcm = User::factory()->create(['name' => 'Bob', 'fcm_token' => 'bob_fcm_token']);
        $receiverNoFcm = User::factory()->create(['name' => 'Charlie', 'fcm_token' => null]);

        Passport::actingAs($sender);

        // 1. Friend request to user with FCM -> sends push; to user without FCM -> skips push
        $this->postJson('/api/friends/request/' . $receiverWithFcm->id)->assertOk();
        $this->postJson('/api/friends/request/' . $receiverNoFcm->id)->assertOk();

        // 2. Chat message in 1-on-1 chat with Bob -> sends push
        $chat = \App\Models\Chat::create(['is_group' => false]);
        \App\Models\ChatParticipant::create(['chat_id' => $chat->id, 'user_id' => $sender->id]);
        \App\Models\ChatParticipant::create(['chat_id' => $chat->id, 'user_id' => $receiverWithFcm->id]);
        \App\Models\ChatParticipant::create(['chat_id' => $chat->id, 'user_id' => $receiverNoFcm->id]);

        // Fake broadcast to avoid pusher network call
        \Illuminate\Support\Facades\Event::fake([\App\Events\MessageSent::class]);

        $this->postJson("/api/chats/{$chat->id}/messages", [
            'type' => 'text',
            'message' => 'Hey Bob!',
        ])->assertStatus(201);

        // Exactly 2 pushes sent (1 friend request + 1 chat message, both only to Bob)
        Http::assertSentCount(2);
    }

    public function test_signup_and_login_save_optional_fcm_token_and_logout_clears_it(): void
    {
        // Ensure Passport personal access client exists in SQLite memory DB
        app(\Laravel\Passport\ClientRepository::class)->createPersonalAccessClient(
            null,
            'Test Personal Access Client',
            'http://localhost'
        );

        // 1. Signup without fcm_token (optional) -> succeeds
        $this->postJson('/api/signup', [
            'name' => 'No Token User',
            'email' => 'notoken@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertOk()->assertJsonPath('status', true);

        $this->assertDatabaseHas('users', [
            'email' => 'notoken@example.com',
            'fcm_token' => null,
        ]);

        // 2. Signup with fcm_token -> saves fcm_token
        $this->postJson('/api/signup', [
            'name' => 'Token User',
            'email' => 'withtoken@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'fcm_token' => 'signup_fcm_token_123',
        ])->assertOk()->assertJsonPath('status', true);

        $user = User::where('email', 'withtoken@example.com')->firstOrFail();
        $this->assertEquals('signup_fcm_token_123', $user->fcm_token);

        // Mark verified/approved/active so login succeeds
        $user->update([
            'is_verified_email' => 1,
            'is_active' => 1,
            'is_approve' => 1,
        ]);

        // 3. Login with new fcm_token -> updates fcm_token
        $loginRes = $this->postJson('/api/login', [
            'email' => 'withtoken@example.com',
            'password' => 'password123',
            'fcm_token' => 'login_fcm_token_456',
        ]);
        $loginRes->assertOk()->assertJsonPath('status', true);
        $this->assertEquals('login_fcm_token_456', $user->fresh()->fcm_token);

        // 4. Logout with real Bearer token -> clears fcm_token to null
        $bearerToken = $loginRes->json('data.token');
        $this->withToken($bearerToken)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('status', true);
        $this->assertNull($user->fresh()->fcm_token);
    }
}
