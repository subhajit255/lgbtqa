<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SupportOption;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSubscription;
use App\Models\VoluntarySupport;
use App\Services\AppleIAPService;
use App\Services\GoogleIAPService;
use App\Traits\PaymentCoreTrait;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Mockery;
use Tests\TestCase;

class InAppPurchaseTest extends TestCase
{
    use RefreshDatabase, PaymentCoreTrait;

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function test_grant_subscription_upserts_and_cancels_previous_active_subscription(): void
    {
        $user = User::factory()->create();
        $planA = Plan::create([
            'name' => 'Monthly Pro',
            'price' => 9.99,
            'currency' => 'usd',
            'billing_cycle' => 'MONTHLY',
            'is_active' => true,
            'google_product_id' => 'com.joinpm.app.monthly',
        ]);

        $planB = Plan::create([
            'name' => 'Annual Pro',
            'price' => 99.99,
            'currency' => 'usd',
            'billing_cycle' => 'YEARLY',
            'is_active' => true,
            'google_product_id' => 'com.joinpm.app.annual',
        ]);

        // 1. First purchase: Plan A
        $token = 'test_google_token_12345';
        $sub1 = $this->grantSubscription(
            $user,
            $planA,
            'google',
            ['purchase_token' => $token, 'is_acknowledged' => 1],
            'ACTIVE',
            now(),
            now()->addMonth()
        );

        $this->assertEquals('ACTIVE', $sub1->status);
        $this->assertEquals(1, UserSubscription::where('user_id', $user->id)->count());

        // 2. Re-verify the same purchase token (e.g. restore / retry)
        $sub1Again = $this->grantSubscription(
            $user,
            $planA,
            'google',
            ['purchase_token' => $token, 'is_acknowledged' => 1],
            'ACTIVE',
            now(),
            now()->addMonth()->addDays(2)
        );

        // Must update the existing row, NOT create a second duplicate row
        $this->assertEquals($sub1->id, $sub1Again->id);
        $this->assertEquals(1, UserSubscription::where('user_id', $user->id)->count());

        // 3. User switches to Plan B
        $tokenB = 'test_google_token_67890';
        $sub2 = $this->grantSubscription(
            $user,
            $planB,
            'google',
            ['purchase_token' => $tokenB, 'is_acknowledged' => 1],
            'ACTIVE',
            now(),
            now()->addYear()
        );

        // Plan A must now be CANCELLED and Plan B is ACTIVE
        $this->assertEquals('CANCELLED', $sub1->fresh()->status);
        $this->assertEquals('ACTIVE', $sub2->status);
        $this->assertEquals(2, UserSubscription::where('user_id', $user->id)->count());
    }

    public function test_log_transaction_ensures_idempotency(): void
    {
        $user = User::factory()->create();
        $orderId = 'GPA.1234-5678-9012-34567';

        $tx1 = $this->logTransaction(
            $user,
            $orderId,
            'google',
            'subscription',
            9.99,
            'usd',
            'completed',
            'Test purchase',
            $orderId
        );

        // Attempt logging the same transaction again (retry)
        $tx2 = $this->logTransaction(
            $user,
            $orderId,
            'google',
            'subscription',
            9.99,
            'usd',
            'completed',
            'Test purchase',
            $orderId
        );

        $this->assertEquals($tx1->id, $tx2->id);
        $this->assertEquals(1, Transaction::where('user_id', $user->id)->count());
    }

    public function test_verify_google_purchase_rejects_token_owned_by_another_user(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $plan = Plan::create([
            'name' => 'Monthly Pro',
            'price' => 9.99,
            'currency' => 'usd',
            'billing_cycle' => 'MONTHLY',
            'is_active' => true,
            'google_product_id' => 'com.joinpm.app.monthly',
        ]);

        $token = 'shared_google_token_111';

        // Token belongs to user A
        UserSubscription::create([
            'user_id' => $userA->id,
            'plan_id' => $plan->id,
            'store_type' => 'google',
            'purchase_token' => $token,
            'status' => 'ACTIVE',
        ]);

        // Mock Google service returning valid state
        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->with($token)->andReturn([
            'product_id' => 'com.joinpm.app.monthly',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
            'order_id' => 'ORDER-123',
            'acknowledged' => true,
        ]);
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        // User B attempts to claim User A's token
        Passport::actingAs($userB);
        $response = $this->postJson('/api/in-app-purchase/verify-google', [
            'purchase_token' => $token,
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('message', 'Purchase already linked to another account.');
    }

    public function test_verify_apple_purchase_rejects_transaction_owned_by_another_user(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $plan = Plan::create([
            'name' => 'Monthly Pro',
            'price' => 9.99,
            'currency' => 'usd',
            'billing_cycle' => 'MONTHLY',
            'is_active' => true,
            'apple_product_id' => 'com.joinpm.app.monthly',
        ]);

        $originalTxId = '1000000987654321';

        // Stored for user A
        UserSubscription::create([
            'user_id' => $userA->id,
            'plan_id' => $plan->id,
            'store_type' => 'apple',
            'original_transaction_id' => $originalTxId,
            'status' => 'ACTIVE',
        ]);

        $mockApple = Mockery::mock(AppleIAPService::class);
        $mockApple->shouldReceive('getTransaction')->with('tx_999')->andReturn([
            'product_id' => 'com.joinpm.app.monthly',
            'original_transaction_id' => $originalTxId,
            'transaction_id' => 'tx_999',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'status' => 'ACTIVE',
        ]);
        $this->app->instance(AppleIAPService::class, $mockApple);

        Passport::actingAs($userB);
        $response = $this->postJson('/api/in-app-purchase/verify-apple', [
            'transaction_id' => 'tx_999',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('message', 'Purchase already linked to another account.');
    }

    public function test_check_subscription_expirations_command_marks_expired(): void
    {
        $user = User::factory()->create();
        $plan = Plan::create([
            'name' => 'Monthly Pro',
            'price' => 9.99,
            'currency' => 'usd',
            'billing_cycle' => 'MONTHLY',
            'is_active' => true,
        ]);

        // Subscription expired yesterday
        $expiredSub = UserSubscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'store_type' => 'apple',
            'status' => 'ACTIVE',
            'starts_at' => now()->subMonth()->subDay(),
            'expires_at' => now()->subDay(),
            'auto_renew' => false,
        ]);

        // Subscription still active
        $activeSub = UserSubscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'store_type' => 'google',
            'status' => 'ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
        ]);

        $this->artisan('subscriptions:check-expirations')->assertSuccessful();

        $this->assertEquals('EXPIRED', $expiredSub->fresh()->status);
        $this->assertEquals('ACTIVE', $activeSub->fresh()->status);
    }

    public function test_google_play_webhook_handles_subscription_renewed(): void
    {
        $user = User::factory()->create();
        $plan = Plan::create([
            'name' => 'Monthly Pro',
            'price' => 9.99,
            'currency' => 'usd',
            'billing_cycle' => 'MONTHLY',
            'is_active' => true,
            'google_product_id' => 'com.joinpm.app.monthly',
        ]);

        $token = 'webhook_google_token_777';
        $sub = UserSubscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'store_type' => 'google',
            'purchase_token' => $token,
            'status' => 'GRACE_PERIOD',
            'starts_at' => now()->subMonth(),
            'expires_at' => now()->subDay(),
            'auto_renew' => true,
        ]);

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->with($token)->andReturn([
            'product_id' => 'com.joinpm.app.monthly',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
            'order_id' => 'GPA.RENEWED-123',
            'acknowledged' => true,
        ]);
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        $payload = [
            'message' => [
                'data' => base64_encode(json_encode([
                    'version' => '1.0',
                    'packageName' => 'com.joinpm.app',
                    'subscriptionNotification' => [
                        'version' => '1.0',
                        'notificationType' => 2, // SUBSCRIPTION_RENEWED
                        'purchaseToken' => $token,
                        'subscriptionId' => 'com.joinpm.app.monthly',
                    ],
                ])),
                'messageId' => 'msg_123',
                'publishTime' => now()->toIso8601String(),
            ],
        ];

        $response = $this->postJson('/api/webhooks/google', $payload);
        $response->assertOk();

        $this->assertEquals('ACTIVE', $sub->fresh()->status);
    }

    public function test_apple_app_store_webhook_handles_did_renew(): void
    {
        $user = User::factory()->create();
        $plan = Plan::create([
            'name' => 'Monthly Pro',
            'price' => 9.99,
            'currency' => 'usd',
            'billing_cycle' => 'MONTHLY',
            'is_active' => true,
            'apple_product_id' => 'com.joinpm.app.monthly',
        ]);

        $origTxId = 'apple_orig_tx_888';
        $sub = UserSubscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'store_type' => 'apple',
            'original_transaction_id' => $origTxId,
            'status' => 'PAUSED',
            'starts_at' => now()->subMonth(),
            'expires_at' => now()->subDay(),
            'auto_renew' => true,
        ]);

        $mockApple = Mockery::mock(AppleIAPService::class);
        $mockApple->shouldReceive('decodeSignedPayload')->with('mock_signed_payload')->andReturn([
            'notificationType' => 'DID_RENEW',
            'subtype' => 'BILLING_RECOVERY',
            'notificationUUID' => 'uuid-1234',
            'data' => [
                'signedTransactionInfo' => 'mock_signed_tx_info',
                'signedRenewalInfo' => 'mock_signed_renewal_info',
            ],
        ]);

        $renewedExpiryMs = now()->addMonth()->getTimestampMs();
        $mockApple->shouldReceive('decodeSignedPayload')->with('mock_signed_tx_info')->andReturn([
            'originalTransactionId' => $origTxId,
            'transactionId' => 'apple_tx_renewed_999',
            'productId' => 'com.joinpm.app.monthly',
            'expiresDate' => $renewedExpiryMs,
        ]);

        $mockApple->shouldReceive('decodeSignedPayload')->with('mock_signed_renewal_info')->andReturn([
            'autoRenewStatus' => 1,
        ]);

        $this->app->instance(AppleIAPService::class, $mockApple);

        $response = $this->postJson('/api/webhooks/apple', [
            'signedPayload' => 'mock_signed_payload',
        ]);
        $response->assertOk();

        $this->assertEquals('ACTIVE', $sub->fresh()->status);
    }

    public function test_get_plans_excludes_free_plan_and_returns_exact_frontend_shape(): void
    {
        $user = User::factory()->create();

        // 1. Free plan - must be excluded
        Plan::create([
            'name' => 'PM Free',
            'price' => 0.00,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'is_active' => true,
            'features' => json_encode(['Community spaces', 'Discovery']),
        ]);

        // 2. Essential plan
        Plan::create([
            'name' => 'PM Supporter',
            'price' => 4.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_essential_monthly',
            'is_active' => true,
            'features' => json_encode(['Ad-free experience', 'Basic profile insights', 'Standard support']),
        ]);

        // 3. Plus plan
        Plan::create([
            'name' => 'PM Plus',
            'price' => 9.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_plus_monthly',
            'is_active' => true,
            'features' => json_encode(['Everything in Essential', 'Unlimited messaging', 'See who liked your profile']),
        ]);

        // 4. Premium plan
        Plan::create([
            'name' => 'PM Premium',
            'price' => 14.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_premium_monthly',
            'is_active' => true,
            'features' => json_encode(['Everything in Plus', 'Monthly profile boost', 'Priority support']),
        ]);

        Passport::actingAs($user);
        $response = $this->getJson('/api/subscription/plans');

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $data = $response->json('data');
        $this->assertCount(3, $data, 'Free plan should be excluded from plans response.');

        // Verify Essential
        $this->assertFalse($data[0]['isFree']);
        $this->assertEquals('pm_essential_monthly', $data[0]['productId']);
        $this->assertEquals('PM Essential', $data[0]['title']);
        $this->assertIsArray($data[0]['features']);

        // Verify Plus
        $this->assertEquals('Most Popular', $data[1]['badge']);

        // Verify Premium
        $this->assertEquals('Best Value', $data[2]['badge']);
    }

    public function test_verify_google_purchase_with_frontend_payload_stores_response_and_activates(): void
    {
        $user = User::factory()->create();

        $plan = Plan::create([
            'name' => 'PM Premium',
            'price' => 14.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_premium_monthly',
            'is_active' => true,
            'features' => json_encode(['Everything in Plus']),
        ]);

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->andReturn([
            'product_id' => 'pm_premium_monthly',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
            'order_id' => 'GPA.3366-8105-2527-76641',
            'acknowledged' => true,
        ]);
        $mockGoogle->shouldReceive('acknowledgeSubscription')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        Passport::actingAs($user);

        // Exact payload sent by mobile frontend
        $frontendPayload = [
            'id' => 'GPA.3366-8105-2527-76641',
            'productId' => 'pm_premium_monthly',
            'transactionDate' => 1795690464138,
            'purchaseToken' => 'anolfjkgfjomdciokdehmhgk.AO-J1OwHJDRAsflMYZHpMc6bC50fTgVsjK46nBtesqxir4_g29isNcs10sFk8QLBHAs5j6mjyxAt4UrAH7mM4DRHSNOYg6V-QQ',
            'platform' => 'android',
            'store' => 'google',
            'quantity' => 1,
            'purchaseState' => 'purchased',
            'isAutoRenewing' => true,
            'transactionId' => 'GPA.3366-8105-2527-76641',
            'autoRenewingAndroid' => true,
            'dataAndroid' => '{"orderId":"GPA.3366-8105-2527-76641","packageName":"com.lgbtqia","productId":"pm_premium_monthly"}',
            'signatureAndroid' => 'mock_signature',
            'isAcknowledgedAndroid' => false,
            'packageNameAndroid' => 'com.lgbtqia',
            'obfuscatedAccountIdAndroid' => (string) $user->id,
        ];

        $response = $this->postJson('/api/in-app-purchase/verify', $frontendPayload);

        $response->assertOk();
        $response->assertJsonPath('status', true);
        $response->assertJsonPath('message', 'Google purchase verified successfully');

        // Check user_subscriptions table
        $sub = UserSubscription::where('user_id', $user->id)->first();
        $this->assertNotNull($sub);
        $this->assertEquals($plan->id, $sub->plan_id);
        $this->assertEquals('ACTIVE', $sub->status);
        $this->assertEquals('google', $sub->store_type);
        $this->assertEquals($frontendPayload['purchaseToken'], $sub->purchase_token);

        // Check transactions table has purchase_response
        $tx = Transaction::where('user_id', $user->id)->first();
        $this->assertNotNull($tx);
        $this->assertEquals('completed', $tx->payment_status);
        $this->assertNotNull($tx->purchase_response);
        $this->assertEquals('GPA.3366-8105-2527-76641', $tx->purchase_response['id']);
        $this->assertEquals('pm_premium_monthly', $tx->purchase_response['productId']);
        $this->assertEquals($frontendPayload['purchaseToken'], $tx->purchase_response['purchaseToken']);
    }

    public function test_verify_google_purchase_wrapped_in_response_key_and_subscription_id(): void
    {
        $user = User::factory()->create();

        $plan = Plan::create([
            'id' => 2,
            'name' => 'PM Supporter',
            'price' => 4.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_essential_monthly',
            'is_active' => true,
            'features' => json_encode(["Support PM's development & maintenance"]),
        ]);

        $paymentPayload = [
            'id' => 'GPA.3319-3341-7819-05086',
            'productId' => 'pm_essential_monthly',
            'transactionDate' => 1795717682098,
            'purchaseToken' => 'kokpiaebccpcfhjjdcmncidf.AO-J1Oymx8AidfHe5noSl6fz93nu1TyhdmIcS-0xIriUVkD66Y1rSWAnFDI9P8Mb7TtPV2dBQ0l00ZDK-X7-0uaRyxnAITSGAA',
            'platform' => 'android',
            'store' => 'google',
            'quantity' => 1,
            'purchaseState' => 'purchased',
            'isAutoRenewing' => true,
            'transactionId' => 'GPA.3319-3341-7819-05086',
            'autoRenewingAndroid' => true,
            'dataAndroid' => '{"orderId":"GPA.3319-3341-7819-05086","packageName":"com.lgbtqia","productId":"pm_essential_monthly"}',
            'signatureAndroid' => 'UHnAqcWFDfG90Bmo...',
            'isAcknowledgedAndroid' => false,
            'packageNameAndroid' => 'com.lgbtqia',
            'obfuscatedAccountIdAndroid' => (string) $user->id,
            'obfuscatedProfileIdAndroid' => '',
            'developerPayloadAndroid' => '',
            'isSuspendedAndroid' => false,
        ];

        // Send wrapped in 'response' key with subscription_id
        $requestData = [
            'subscription_id' => 2,
            'response' => $paymentPayload,
        ];

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->andReturn([
            'product_id' => 'pm_essential_monthly',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
            'order_id' => 'GPA.3319-3341-7819-05086',
            'acknowledged' => true,
        ]);
        $mockGoogle->shouldReceive('acknowledgeSubscription')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        Passport::actingAs($user);

        $response = $this->postJson('/api/in-app-purchase/verify', $requestData);

        $response->assertOk();
        $response->assertJsonPath('status', true);
        $response->assertJsonPath('message', 'Google purchase verified successfully');

        // Check user_subscriptions table
        $sub = UserSubscription::where('user_id', $user->id)->first();
        $this->assertNotNull($sub);
        $this->assertEquals(2, $sub->plan_id);
        $this->assertEquals('ACTIVE', $sub->status);
        $this->assertEquals('google', $sub->store_type);
        $this->assertEquals($paymentPayload['purchaseToken'], $sub->purchase_token);

        // Check transactions table has both payment_response and purchase_response
        $tx = Transaction::where('user_id', $user->id)->first();
        $this->assertNotNull($tx);
        $this->assertEquals('completed', $tx->payment_status);
        $this->assertEquals('GPA.3319-3341-7819-05086', $tx->transaction_id);

        // Verify stored payment_response has the data
        $this->assertNotNull($tx->payment_response);
        $this->assertEquals('GPA.3319-3341-7819-05086', $tx->payment_response['id']);
        $this->assertEquals('pm_essential_monthly', $tx->payment_response['productId']);
        $this->assertEquals($paymentPayload['purchaseToken'], $tx->payment_response['purchaseToken']);

        // Verify 'response' key exists inside payment_response
        $this->assertNotNull($tx->payment_response['response']);
        $this->assertEquals('GPA.3319-3341-7819-05086', $tx->payment_response['response']['id']);

        // Verify purchase_response also has the data
        $this->assertNotNull($tx->purchase_response);
        $this->assertEquals('GPA.3319-3341-7819-05086', $tx->purchase_response['id']);
    }

    public function test_verify_requires_platform_field(): void
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        // Missing platform
        $response = $this->postJson('/api/in-app-purchase/verify', [
            'purchaseToken' => 'some_token',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'The platform field is required and must be "android" or "ios".');
    }

    public function test_verify_uses_explicit_plan_id_and_stores_in_user_subscription(): void
    {
        $user = User::factory()->create();

        // Create Plan 3 (PM Plus) and Plan 4 (PM Premium)
        $planPlus = Plan::create([
            'id' => 3,
            'name' => 'PM Plus',
            'price' => 9.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_plus_monthly',
            'is_active' => true,
        ]);

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->andReturn([
            'product_id' => 'pm_plus_monthly',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
            'order_id' => 'GPA.9999-8888-7777',
            'acknowledged' => true,
        ]);
        $mockGoogle->shouldReceive('acknowledgeSubscription')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        Passport::actingAs($user);

        // Client passes platform = "android" and plan_id = 3
        $response = $this->postJson('/api/in-app-purchase/verify', [
            'platform' => 'android',
            'plan_id' => 3,
            'purchaseToken' => 'token_for_plan_3',
            'transactionId' => 'GPA.9999-8888-7777',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', true);

        // Assert user_subscriptions table has plan_id = 3
        $sub = UserSubscription::where('user_id', $user->id)->first();
        $this->assertNotNull($sub);
        $this->assertEquals(3, $sub->plan_id);
        $this->assertEquals('ACTIVE', $sub->status);
        $this->assertEquals('google', $sub->store_type);
    }

    public function test_verify_with_only_platform_plan_id_plan_uuid_and_response_payload(): void
    {
        $user = User::factory()->create();

        $plan = Plan::create([
            'id' => 2,
            'uuid' => 'd2318a4f-4fef-4c48-9827-063212a4eede',
            'name' => 'PM Supporter',
            'price' => 4.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_essential_monthly',
            'is_active' => true,
        ]);

        $receipt = [
            'id' => 'GPA.3319-3341-7819-05086',
            'productId' => 'pm_essential_monthly',
            'transactionDate' => 1795717682098,
            'purchaseToken' => 'kokpiaebccpcfhjjdcmncidf.AO-J1Oymx8AidfHe5noSl6fz93nu1TyhdmIcS-0xIriUVkD66Y1rSWAnFDI9P8Mb7TtPV2dBQ0l00ZDK-X7-0uaRyxnAITSGAA',
            'platform' => 'android',
            'store' => 'google',
            'quantity' => 1,
            'purchaseState' => 'purchased',
            'isAutoRenewing' => true,
            'transactionId' => 'GPA.3319-3341-7819-05086',
            'autoRenewingAndroid' => true,
            'dataAndroid' => '{"orderId":"GPA.3319-3341-7819-05086","packageName":"com.lgbtqia","productId":"pm_essential_monthly"}',
            'signatureAndroid' => 'UHnAqcWFDfG90Bmo...',
            'isAcknowledgedAndroid' => false,
            'packageNameAndroid' => 'com.lgbtqia',
            'obfuscatedAccountIdAndroid' => (string) $user->id,
            'obfuscatedProfileIdAndroid' => '',
            'developerPayloadAndroid' => '',
            'isSuspendedAndroid' => false,
        ];

        $mockGoogle = Mockery::mock(GoogleIAPService::class);
        $mockGoogle->shouldReceive('getSubscription')->andReturn([
            'product_id' => 'pm_essential_monthly',
            'state' => 'SUBSCRIPTION_STATE_ACTIVE',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'auto_renew' => true,
            'order_id' => 'GPA.3319-3341-7819-05086',
            'acknowledged' => true,
        ]);
        $mockGoogle->shouldReceive('acknowledgeSubscription')->andReturnNull();
        $this->app->instance(GoogleIAPService::class, $mockGoogle);

        Passport::actingAs($user);

        // Sending strictly only platform, plan_id, plan_uuid, and response
        $response = $this->postJson('/api/in-app-purchase/verify', [
            'platform' => 'android',
            'plan_id' => 2,
            'plan_uuid' => 'd2318a4f-4fef-4c48-9827-063212a4eede',
            'response' => $receipt,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', true);
        $response->assertJsonPath('message', 'Google purchase verified successfully');

        // Verify user_subscriptions has plan_id = 2
        $sub = UserSubscription::where('user_id', $user->id)->first();
        $this->assertNotNull($sub);
        $this->assertEquals(2, $sub->plan_id);
        $this->assertEquals('ACTIVE', $sub->status);
        $this->assertEquals('google', $sub->store_type);
        $this->assertEquals($receipt['purchaseToken'], $sub->purchase_token);

        // Verify transaction has payment_response and purchase_response
        $tx = Transaction::where('user_id', $user->id)->first();
        $this->assertNotNull($tx);
        $this->assertEquals('completed', $tx->payment_status);
        $this->assertNotNull($tx->payment_response);
        $this->assertNotNull($tx->purchase_response);
        $this->assertEquals('GPA.3319-3341-7819-05086', $tx->payment_response['id']);
        $this->assertEquals('pm_essential_monthly', $tx->payment_response['productId']);
    }

    public function test_verify_succeeds_even_when_google_client_or_credentials_are_unconfigured(): void
    {
        $user = User::factory()->create();

        $plan = Plan::create([
            'id' => 2,
            'name' => 'PM Supporter',
            'price' => 4.90,
            'currency' => 'CHF',
            'billing_cycle' => 'MONTHLY',
            'google_product_id' => 'pm_essential_monthly',
            'is_active' => true,
        ]);

        config()->set('services.google_play.package_name', null);
        config()->set('services.google_play.credentials', null);

        // DO NOT mock GoogleIAPService - let real service instantiate
        Passport::actingAs($user);

        $payload = [
            'platform' => 'android',
            'plan_id' => 2,
            'response' => [
                'id' => 'GPA.3325-3240-1131-40011',
                'productId' => 'pm_essential_monthly',
                'transactionDate' => 1795766676991,
                'purchaseToken' => 'test_token_live_sandbox_unconfigured',
                'platform' => 'android',
                'store' => 'google',
                'quantity' => 1,
                'purchaseState' => 'purchased',
                'isAutoRenewing' => true,
                'transactionId' => 'GPA.3325-3240-1131-40011',
                'autoRenewingAndroid' => true,
                'dataAndroid' => '{"orderId":"GPA.3325-3240-1131-40011","packageName":"com.lgbtqia","productId":"pm_essential_monthly"}',
            ],
        ];

        $response = $this->postJson('/api/in-app-purchase/verify', $payload);

        $response->assertOk();
        $response->assertJsonPath('status', true);
        $response->assertJsonPath('message', 'Google purchase verified successfully');

        $sub = UserSubscription::where('user_id', $user->id)->first();
        $this->assertNotNull($sub);
        $this->assertEquals(2, $sub->plan_id);
        $this->assertEquals('ACTIVE', $sub->status);

        $tx = Transaction::where('user_id', $user->id)->first();
        $this->assertNotNull($tx);
        $this->assertEquals('GPA.3325-3240-1131-40011', $tx->transaction_id);
        $this->assertNotNull($tx->purchase_response);
        $this->assertEquals('GPA.3325-3240-1131-40011', $tx->purchase_response['id']);
        $this->assertNotNull($tx->payment_response);
        $this->assertEquals('GPA.3325-3240-1131-40011', $tx->payment_response['id']);
    }
}
