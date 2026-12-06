<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserSubscription;
use App\Models\VoluntarySupport;
use App\Services\GoogleIAPService;
use App\Traits\PaymentCoreTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GooglePlayWebhookController extends Controller
{
    use PaymentCoreTrait;

    /**
     * Handle Google Play RTDN notifications through Pub/Sub.
     */
    public function handle_v1(Request $request, GoogleIAPService $google)
    {
        // 1. Validate Pub/Sub envelope.
        $payload = json_decode($request->getContent(), true);

        if (
            !is_array($payload) ||
            empty($payload['message']['data'])
        ) {
            Log::warning('[GOOGLE_WEBHOOK] Invalid Pub/Sub payload.');

            return response('Invalid Pub/Sub payload', 400);
        }

        // 2. Decode RTDN message.
        $decodedData = base64_decode(
            $payload['message']['data'],
            true
        );

        if ($decodedData === false) {
            Log::warning('[GOOGLE_WEBHOOK] Invalid base64 message.');

            return response('Invalid message data', 400);
        }

        $rtdn = json_decode($decodedData, true);

        if (!is_array($rtdn)) {
            Log::warning('[GOOGLE_WEBHOOK] Invalid RTDN JSON.');

            return response('Invalid RTDN JSON', 400);
        }

        // 3. Validate package name.
        $expectedPackage = config('services.google_play.package_name');
        $receivedPackage = $rtdn['packageName'] ?? null;

        if (
            empty($expectedPackage) ||
            empty($receivedPackage) ||
            $expectedPackage !== $receivedPackage
        ) {
            Log::warning('[GOOGLE_WEBHOOK] Package name mismatch.', [
                'received_package' => $receivedPackage,
            ]);

            return response('Package name mismatch', 400);
        }

        Log::info('[GOOGLE_WEBHOOK] Notification received.', [
            'package' => $receivedPackage,
            'has_subscription' => isset($rtdn['subscriptionNotification']),
            'has_test' => isset($rtdn['testNotification']),
        ]);

        // 4. Handle Google Play test notification.
        if (isset($rtdn['testNotification'])) {
            Log::info('[GOOGLE_WEBHOOK] Test notification received.');

            return response('Test notification handled', 200);
        }

        // 5. Ignore notification types not handled by this subscription flow.
        if (!isset($rtdn['subscriptionNotification'])) {
            Log::info('[GOOGLE_WEBHOOK] No subscription notification to process.');

            return response('Notification acknowledged', 200);
        }

        $notification = $rtdn['subscriptionNotification'];

        $notificationType = (int) (
            $notification['notificationType'] ?? 0
        );

        $purchaseToken = $notification['purchaseToken'] ?? null;

        if (empty($purchaseToken)) {
            Log::warning('[GOOGLE_WEBHOOK] Missing purchase token.');

            return response('Missing purchase token', 400);
        }

        // 6. Find the existing purchase.
        $userSub = UserSubscription::where(
            'purchase_token',
            $purchaseToken
        )->first();

        $volSupport = null;

        if (!$userSub) {
            $volSupport = VoluntarySupport::where(
                'purchase_token',
                $purchaseToken
            )->first();
        }

        if (!$userSub && !$volSupport) {
            // Acknowledge unknown tokens to avoid endless Pub/Sub retries.
            Log::warning('[GOOGLE_WEBHOOK] No matching local purchase found.');

            return response('Purchase not found', 200);
        }

        // 7. Fetch authoritative subscription details from Google.
        try {
            $remoteData = $google->getSubscription($purchaseToken);
        } catch (\Throwable $e) {
            Log::error('[GOOGLE_WEBHOOK] Google subscription lookup failed.', [
                'notification_type' => $notificationType,
                'error' => $e->getMessage(),
            ]);

            // Non-2xx response tells Pub/Sub to retry.
            return response('Google subscription lookup failed', 500);
        }

        $remoteStatus = GoogleIAPService::mapStatus(
            $remoteData['state'] ?? ''
        );

        /*
         * 8. Process normal user subscriptions.
         */
        if ($userSub) {
            $updatePayload = [];

            if (array_key_exists('auto_renew', $remoteData)) {
                $updatePayload['auto_renew'] = $remoteData['auto_renew'];
            }

            if (!empty($remoteData['expires_at'])) {
                $updatePayload['expires_at'] = $remoteData['expires_at'];
            }

            // Do not directly apply CANCELLED here.
            // Google reports CANCELED when auto-renew is disabled,
            // even though the user may still have paid access.
            if (
                $remoteStatus &&
                $remoteStatus !== 'CANCELLED'
            ) {
                $updatePayload['status'] = $remoteStatus;
            }

            switch ($notificationType) {
                case 1: // SUBSCRIPTION_RECOVERED
                case 2: // SUBSCRIPTION_RENEWED
                case 7: // SUBSCRIPTION_RESTARTED

                    $updatePayload['status'] = 'ACTIVE';
                    break;

                case 3: // SUBSCRIPTION_CANCELED

                    $updatePayload['auto_renew'] = false;

                    // Preserve paid access until the actual expiry date.
                    if (
                        !empty($remoteData['expires_at']) &&
                        $remoteData['expires_at']->isPast()
                    ) {
                        $updatePayload['status'] = 'EXPIRED';
                    }

                    break;

                case 5: // SUBSCRIPTION_ON_HOLD
                    $updatePayload['status'] = 'PAUSED';
                    $updatePayload['auto_renew'] = false;
                    break;
                case 10: // SUBSCRIPTION_PAUSED

                    $updatePayload['status'] = 'PAUSED';
                    break;

                case 6: // SUBSCRIPTION_IN_GRACE_PERIOD

                    $updatePayload['status'] = 'GRACE_PERIOD';
                    break;

                case 12: // SUBSCRIPTION_REVOKED

                    $updatePayload['status'] = 'CANCELLED';
                    $updatePayload['auto_renew'] = false;
                    $updatePayload['expires_at'] = now();
                    break;

                case 13: // SUBSCRIPTION_EXPIRED

                    $updatePayload['status'] = 'EXPIRED';
                    $updatePayload['auto_renew'] = false;
                    break;
            }

            $userSub->update($updatePayload);
            $userSub->refresh();

            // 9. Record renewal transaction only with a real Google order ID.
            if ($notificationType === 2) {
                $orderId = $remoteData['order_id'] ?? null;

                if (empty($orderId)) {
                    Log::warning(
                        '[GOOGLE_WEBHOOK] Renewal received without Google order ID.',
                        [
                            'subscription_id' => $userSub->id,
                        ]
                    );
                } else {
                    $user = User::find($userSub->user_id);

                    if ($user) {
                        $plan = $userSub->plan;

                        $this->logTransaction(
                            $user,
                            $orderId,
                            'google',
                            'subscription',
                            $plan?->price ?? 0,
                            strtolower((string) ($plan?->currency ?? 'chf')),
                            'completed',
                            ($plan?->name ?? 'Subscription') . ' Google Renewal',
                            $orderId,
                            null,
                            $rtdn
                        );
                    }
                }
            }

            Log::info('[GOOGLE_WEBHOOK] User subscription processed.', [
                'subscription_id' => $userSub->id,
                'user_id' => $userSub->user_id,
                'notification_type' => $notificationType,
                'status' => $userSub->status,
                'expires_at' => $userSub->expires_at,
            ]);

            return response('Webhook handled', 200);
        }

        /*
         * 10. Process monthly voluntary support subscriptions.
         *
         * Important: voluntary_supports.status does not support
         * PAUSED or GRACE_PERIOD, so those values are never written.
         */
        if ($volSupport) {
            $supportUpdate = [];

            if (array_key_exists('auto_renew', $remoteData)) {
                $supportUpdate['auto_renew'] = $remoteData['auto_renew'];
            }

            if (!empty($remoteData['expires_at'])) {
                $supportUpdate['expires_at'] = $remoteData['expires_at'];
            }

            // Apply only statuses supported by voluntary_supports.
            if (
                in_array(
                    $remoteStatus,
                    ['ACTIVE', 'CANCELLED', 'EXPIRED', 'REFUNDED'],
                    true
                )
            ) {
                $supportUpdate['status'] = $remoteStatus;
            }

            switch ($notificationType) {
                case 1: // SUBSCRIPTION_RECOVERED
                case 2: // SUBSCRIPTION_RENEWED
                case 7: // SUBSCRIPTION_RESTARTED

                    $supportUpdate['status'] = 'ACTIVE';
                    // $supportUpdate['auto_renew'] = true;
                    break;

                case 3: // SUBSCRIPTION_CANCELED

                    $supportUpdate['auto_renew'] = false;

                    // Do not remove the current paid support period.
                    if (
                        !empty($remoteData['expires_at']) &&
                        $remoteData['expires_at']->isPast()
                    ) {
                        $supportUpdate['status'] = 'EXPIRED';
                    }

                    break;

                case 5: // SUBSCRIPTION_ON_HOLD
                case 6: // SUBSCRIPTION_IN_GRACE_PERIOD
                case 10: // SUBSCRIPTION_PAUSED

                    // This table has no PAUSED or GRACE_PERIOD enum.
                    // Preserve the existing status instead of writing
                    // an invalid database enum value.
                    Log::info(
                        '[GOOGLE_WEBHOOK] Support subscription lifecycle event received.',
                        [
                            'support_id' => $volSupport->id,
                            'notification_type' => $notificationType,
                        ]
                    );

                    break;

                case 12: // SUBSCRIPTION_REVOKED

                    $supportUpdate['status'] = 'REFUNDED';
                    $supportUpdate['auto_renew'] = false;
                    $supportUpdate['expires_at'] = now();
                    break;

                case 13: // SUBSCRIPTION_EXPIRED

                    $supportUpdate['status'] = 'EXPIRED';
                    $supportUpdate['auto_renew'] = false;
                    break;
            }

            $volSupport->update($supportUpdate);
            $volSupport->refresh();

            // 11. Record renewal using Google's actual order ID.
            if ($notificationType === 2) {
                $orderId = $remoteData['order_id'] ?? null;

                if (empty($orderId)) {
                    Log::warning(
                        '[GOOGLE_WEBHOOK] Support renewal received without Google order ID.',
                        [
                            'support_id' => $volSupport->id,
                        ]
                    );
                } else {
                    $user = User::find($volSupport->user_id);

                    if ($user) {
                        $this->logTransaction(
                            $user,
                            $orderId,
                            'google',
                            'support_monthly',
                            $volSupport->amount,
                            strtolower((string) $volSupport->currency),
                            'completed',
                            ($volSupport->plan_name ?: 'Monthly Voluntary Support') . ' Renewal',
                            $orderId,
                            null,
                            $rtdn
                        );
                    }
                }
            }

            Log::info('[GOOGLE_WEBHOOK] Voluntary support processed.', [
                'support_id' => $volSupport->id,
                'user_id' => $volSupport->user_id,
                'notification_type' => $notificationType,
                'status' => $volSupport->status,
                'expires_at' => $volSupport->expires_at,
            ]);
        }

        return response('Webhook handled', 200);
    }

    public function handle(Request $request)
    {
        // 1. Read Pub/Sub OIDC configuration.
        $audience = config('services.google_play.pubsub_audience');

        $serviceAccountEmail = config(
            'services.google_play.pubsub_service_account_email'
        );

        if (empty($audience) || empty($serviceAccountEmail)) {
            Log::error('[GOOGLE_WEBHOOK] OIDC configuration is missing.');

            return response('Webhook authentication not configured', 500);
        }
        Log::info('[GOOGLE_WEBHOOK] Authorization header diagnostic.', [
            'authorization_header_present' => $request->headers->has('Authorization'),
            'bearer_token_present' => !empty($request->bearerToken()),
            'user_agent' => $request->userAgent(),
        ]);
        // 2. Authenticate Google Pub/Sub push request.
        if (!$this->isValidPubSubToken(
            $request->bearerToken(),
            $audience,
            $serviceAccountEmail
        )) {
            Log::warning('[GOOGLE_WEBHOOK] Unauthorized Pub/Sub request.');

            return response('Unauthorized', 401);
        }

        Log::info('[GOOGLE_WEBHOOK] Pub/Sub authentication successful.');

        // 3. Initialize Google Play service only after authentication.
        $google = app(GoogleIAPService::class);

        // 4. Process the RTDN notification using existing logic.
        return $this->handle_v1($request, $google);
    }

    /**
     * Verify the Google-signed OIDC token from Pub/Sub.
     */

    private function isValidPubSubToken(
        ?string $idToken,
        string $expectedAudience,
        string $expectedEmail
    ): bool {
        if (empty($idToken)) {
            Log::warning('[GOOGLE_WEBHOOK] Missing bearer token.');
            return false;
        }

        try {
            $client = new \Google\Client();

            $claims = $client->verifyIdToken($idToken);

            if (!is_array($claims)) {
                Log::warning('[GOOGLE_WEBHOOK] Google token verification returned no claims.');
                return false;
            }

            // Check audience.
            $tokenAudience = $claims['aud'] ?? null;

            $audienceValid = is_string($tokenAudience)
                ? hash_equals($expectedAudience, $tokenAudience)
                : (
                    is_array($tokenAudience) &&
                    in_array($expectedAudience, $tokenAudience, true)
                );

            if (!$audienceValid) {
                Log::warning('[GOOGLE_WEBHOOK] OIDC audience mismatch.', [
                    'expected_audience' => $expectedAudience,
                    'received_audience' => $tokenAudience,
                ]);

                return false;
            }

            // Check service account email.
            $tokenEmail = $claims['email'] ?? '';
            $emailVerified = $claims['email_verified'] ?? false;

            if (
                !is_string($tokenEmail) ||
                !hash_equals($expectedEmail, $tokenEmail) ||
                !in_array($emailVerified, [true, 'true'], true)
            ) {
                Log::warning('[GOOGLE_WEBHOOK] OIDC service account mismatch.', [
                    'email_matches' => is_string($tokenEmail)
                        && hash_equals($expectedEmail, $tokenEmail),
                    'email_verified' => $emailVerified,
                ]);

                return false;
            }

            // Check issuer.
            $issuer = $claims['iss'] ?? '';

            if ($issuer !== 'https://accounts.google.com') {
                Log::warning('[GOOGLE_WEBHOOK] OIDC issuer mismatch.', [
                    'issuer' => $issuer,
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('[GOOGLE_WEBHOOK] OIDC token verification failed.', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
