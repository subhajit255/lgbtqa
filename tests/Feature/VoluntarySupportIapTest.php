<?php

namespace Tests\Feature;

use App\Models\SupportOption;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VoluntarySupport;
use App\Services\GoogleIAPService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Mockery;
use Tests\TestCase;

class VoluntarySupportIapTest extends TestCase
{
    use RefreshDatabase;

    public function test_verify_monthly_voluntary_support_iap_stores_recurring_and_transaction(): void
    {
        $user = User::factory()->create();

        SupportOption::create([
            'type' => 'monthly',
            'amount' => 5.00,
            'currency' => 'CHF',
            'label' => 'Supporter Monthly CHF 5',
            'google_product_id' => 'pm_support_monthly_5',
        ]);

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->andReturn([
            'product_id' => 'pm_support_monthly_5',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
            'order_id' => 'GPA.3388-6173-8858-34398',
            'acknowledged' => true,
        ]);
        $mockGoogle->shouldReceive('acknowledgeSubscription')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        Passport::actingAs($user);

        $payload = [
            'plan_name' => 'Supporter Monthly CHF 5',
            'type' => 'MONTHLY',
            'payment_response' => [
                'id' => 'GPA.3388-6173-8858-34398',
                'productId' => 'pm_support_monthly_5',
                'transactionDate' => 1796066114477,
                'purchaseToken' => 'ejfpdlagfddpfbhfelijcohf.AO-J1OxLFNhItVlsnhks41Gldj0RcqE08BEOFaHwvxhJvfx3xPjiqyef_BPxWkLhPmXN324PllOtRBmwDCzVNUAj_UyAv-qNpw',
                'platform' => 'android',
                'store' => 'google',
                'quantity' => 1,
                'purchaseState' => 'purchased',
                'isAutoRenewing' => true,
                'transactionId' => 'GPA.3388-6173-8858-34398',
                'autoRenewingAndroid' => true,
                'dataAndroid' => '{"orderId":"GPA.3388-6173-8858-34398","packageName":"com.lgbtqia","productId":"pm_support_monthly_5"}',
                'signatureAndroid' => 'td2NpgRvVBqYdpy3...',
                'isAcknowledgedAndroid' => false,
                'packageNameAndroid' => 'com.lgbtqia',
                'obfuscatedAccountIdAndroid' => (string) $user->id,
            ],
        ];

        $response = $this->postJson('/api/support/verify-receipt', $payload);

        $response->assertOk();
        $response->assertJsonPath('status', true);
        $response->assertJsonPath('message', 'Support confirmed successfully.');

        $support = VoluntarySupport::where('user_id', $user->id)->first();
        $this->assertNotNull($support);
        $this->assertEquals('MONTHLY', $support->type);
        $this->assertEquals('Supporter Monthly CHF 5', $support->plan_name);
        $this->assertEquals('pm_support_monthly_5', $support->product_id);
        $this->assertEquals('google', $support->store_type);
        $this->assertEquals(5.00, (float) $support->amount);
        $this->assertTrue($support->auto_renew);
        $this->assertNotNull($support->expires_at);
        $this->assertEquals('ACTIVE', $support->status);

        $tx = Transaction::where('user_id', $user->id)->first();
        $this->assertNotNull($tx);
        $this->assertEquals('GPA.3388-6173-8858-34398', $tx->transaction_id);
        $this->assertEquals('support_monthly', $tx->payment_type);
        $this->assertEquals('completed', $tx->payment_status);
        $this->assertEquals('pm_support_monthly_5', $tx->purchase_response['productId']);
    }

    public function test_verify_one_time_voluntary_support_has_no_recurring_expiry(): void
    {
        $user = User::factory()->create();

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getOneTimeProduct')->andThrow(new \Exception('Sandbox fallback'));
        $mockGoogle->shouldReceive('acknowledgeProduct')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        Passport::actingAs($user);

        $response = $this->postJson('/api/support/verify-receipt', [
            'plan_name' => 'One-Time Coffee Support',
            'type' => 'ONE_TIME',
            'payment_response' => [
                'id' => 'GPA.1111-2222-3333-44444',
                'productId' => 'pm_support_one_time_10',
                'transactionDate' => 1796066114477,
                'purchaseToken' => 'one_time_token_123',
                'platform' => 'android',
                'store' => 'google',
                'isAutoRenewing' => false,
                'transactionId' => 'GPA.1111-2222-3333-44444',
            ],
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', true);

        $support = VoluntarySupport::where('user_id', $user->id)->first();
        $this->assertNotNull($support);
        $this->assertEquals('ONE_TIME', $support->type);
        $this->assertEquals('One-Time Coffee Support', $support->plan_name);
        $this->assertEquals(10.00, (float) $support->amount);
        $this->assertFalse($support->auto_renew);
        $this->assertNull($support->expires_at);

        $tx = Transaction::where('user_id', $user->id)->first();
        $this->assertNotNull($tx);
        $this->assertEquals('support_one_time', $tx->payment_type);
    }

    public function test_verify_support_rejects_token_claimed_by_another_user(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();

        VoluntarySupport::create([
            'user_id' => $owner->id,
            'type' => 'MONTHLY',
            'amount' => 5.00,
            'currency' => 'CHF',
            'store_type' => 'google',
            'purchase_token' => 'shared_support_token_999',
            'status' => 'ACTIVE',
        ]);

        Passport::actingAs($attacker);

        $response = $this->postJson('/api/support/verify-receipt', [
            'plan_name' => 'Hijack Attempt',
            'type' => 'MONTHLY',
            'payment_response' => [
                'id' => 'GPA.9999-0000-1111',
                'productId' => 'pm_support_monthly_5',
                'purchaseToken' => 'shared_support_token_999',
                'platform' => 'android',
            ],
        ]);

        $response->assertStatus(403);
    }

    public function test_user_can_view_own_payment_history_with_filters(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->andThrow(new \Exception('Unconfigured'));
        $mockGoogle->shouldReceive('getOneTimeProduct')->andThrow(new \Exception('Unconfigured'));
        $mockGoogle->shouldReceive('acknowledgeSubscription')->andReturnNull();
        $mockGoogle->shouldReceive('acknowledgeProduct')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        Passport::actingAs($user);

        // Create 1 MONTHLY and 1 ONE_TIME support payment for $user
        $this->postJson('/api/support/verify-receipt', [
            'plan_name' => 'Supporter Monthly 5',
            'type' => 'MONTHLY',
            'payment_response' => [
                'id' => 'GPA.M-1',
                'productId' => 'pm_support_monthly_5',
                'purchaseToken' => 'token_m_1',
                'platform' => 'android',
            ],
        ])->assertOk();

        $this->postJson('/api/support/verify-receipt', [
            'plan_name' => 'One Time Gift 15',
            'type' => 'ONE_TIME',
            'payment_response' => [
                'id' => 'GPA.O-1',
                'productId' => 'pm_support_one_time_15',
                'purchaseToken' => 'token_o_1',
                'platform' => 'android',
            ],
        ])->assertOk();

        // Create a transaction for another user (must NOT appear)
        Transaction::create([
            'user_id' => $otherUser->id,
            'transaction_id' => 'GPA.OTHER',
            'store_type' => 'google',
            'payment_type' => 'support_one_time',
            'amount' => 99,
            'currency' => 'chf',
            'payment_status' => 'completed',
            'description' => 'Other User Payment',
        ]);

        $allResponse = $this->getJson('/api/support/payment-history');
        $allResponse->assertOk();
        $allResponse->assertJsonPath('status', true);
        $this->assertCount(2, $allResponse->json('data'));
        $allResponse->assertJsonMissing(['transaction_id' => 'GPA.OTHER']);

        $monthlyResponse = $this->getJson('/api/support/payment-history?type=MONTHLY');
        $monthlyResponse->assertOk();
        $this->assertCount(1, $monthlyResponse->json('data'));
        $monthlyResponse->assertJsonPath('data.0.plan_name', 'Supporter Monthly 5');
        $monthlyResponse->assertJsonPath('data.0.type', 'MONTHLY');
        $monthlyResponse->assertJsonPath('data.0.auto_renew', true);

        $oneTimeResponse = $this->getJson('/api/support/payment-history?type=ONE_TIME');
        $oneTimeResponse->assertOk();
        $this->assertCount(1, $oneTimeResponse->json('data'));
        $oneTimeResponse->assertJsonPath('data.0.plan_name', 'One Time Gift 15');
        $oneTimeResponse->assertJsonPath('data.0.type', 'ONE_TIME');
        $oneTimeResponse->assertJsonPath('data.0.auto_renew', false);
    }

    public function test_google_play_webhook_renews_monthly_voluntary_support_and_logs_transaction(): void
    {
        $user = User::factory()->create();

        $support = VoluntarySupport::create([
            'user_id' => $user->id,
            'plan_name' => 'Supporter Monthly CHF 5',
            'product_id' => 'pm_support_monthly_5',
            'type' => 'MONTHLY',
            'amount' => 5.00,
            'currency' => 'CHF',
            'store_type' => 'google',
            'purchase_token' => 'support_webhook_token_123',
            'auto_renew' => true,
            'status' => 'ACTIVE',
            'expires_at' => now()->addDay(),
        ]);

        $newExpiry = now()->addMonth()->addDay();
        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->andReturn([
            'product_id' => 'pm_support_monthly_5',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => $newExpiry,
            'auto_renew' => true,
            'order_id' => 'GPA.RENEWAL-001',
            'acknowledged' => true,
        ]);
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        $rtdn = [
            'version' => '1.0',
            'packageName' => 'com.lgbtqia',
            'eventTimeMillis' => (string) now()->getTimestampMs(),
            'subscriptionNotification' => [
                'version' => '1.0',
                'notificationType' => 2, // SUBSCRIPTION_RENEWED
                'purchaseToken' => 'support_webhook_token_123',
                'subscriptionId' => 'pm_support_monthly_5',
            ],
        ];

        $response = $this->postJson('/api/webhooks/google-play', [
            'message' => [
                'data' => base64_encode(json_encode($rtdn)),
            ],
        ]);

        $response->assertOk();

        $support->refresh();
        $this->assertEquals('ACTIVE', $support->status);
        $this->assertTrue($support->auto_renew);
        $this->assertEquals($newExpiry->format('Y-m-d'), $support->expires_at->format('Y-m-d'));

        $tx = Transaction::where('user_id', $user->id)->where('transaction_id', 'GPA.RENEWAL-001')->first();
        $this->assertNotNull($tx);
        $this->assertEquals('support_monthly', $tx->payment_type);
        $this->assertEquals(5.00, (float) $tx->amount);
    }

    public function test_profile_response_includes_is_supporter_true_after_support_purchase(): void
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        // 1. Before purchase: is_supporter = false
        $before = $this->postJson('/api/get/profile');
        $before->assertOk();
        $before->assertJsonPath('data.is_supporter', false);

        // 2. Buy voluntary support
        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getOneTimeProduct')->andThrow(new \Exception('Sandbox'));
        $mockGoogle->shouldReceive('acknowledgeProduct')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        $this->postJson('/api/support/verify-receipt', [
            'plan_name' => 'Support One-Time 10',
            'type' => 'ONE_TIME',
            'payment_response' => [
                'id' => 'GPA.PROFILE-CHECK-1',
                'productId' => 'pm_support_one_time_10',
                'purchaseToken' => 'profile_check_token_1',
                'platform' => 'android',
            ],
        ])->assertOk();

        // 3. After purchase: is_supporter = true
        $after = $this->postJson('/api/get/profile');
        $after->assertOk();
        $after->assertJsonPath('data.is_supporter', true);

        // 4. If support is expired, is_supporter returns false
        VoluntarySupport::where('user_id', $user->id)->update([
            'status' => 'EXPIRED',
            'expires_at' => now()->subDay(),
        ]);

        $expired = $this->postJson('/api/get/profile');
        $expired->assertOk();
        $expired->assertJsonPath('data.is_supporter', false);
    }
}
