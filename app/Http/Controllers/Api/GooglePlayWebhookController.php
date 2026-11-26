<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserSubscription;
use App\Services\GoogleIAPService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GooglePlayWebhookController extends Controller
{
    /**
     * Handle Google Play Real-Time Developer Notifications (RTDN via Google Cloud Pub/Sub).
     *
     * @param Request $request
     * @param GoogleIAPService $google
     * @return \Illuminate\Http\Response
     */
    public function handle(Request $request, GoogleIAPService $google)
    {
        $content = $request->getContent();
        $payload = json_decode($content, true);

        if (!$payload || !isset($payload['message']['data'])) {
            Log::warning('[GOOGLE_WEBHOOK] Received invalid or empty Pub/Sub message.');
            return response('Bad Request: Invalid Pub/Sub payload', 400);
        }

        $decodedData = base64_decode($payload['message']['data']);
        $rtdn = json_decode($decodedData, true);

        if (!$rtdn) {
            Log::warning('[GOOGLE_WEBHOOK] Failed to decode base64 RTDN payload.');
            return response('Bad Request: Invalid data', 400);
        }

        Log::info('[GOOGLE_WEBHOOK] Notification received', [
            'package'     => $rtdn['packageName'] ?? null,
            'has_sub'     => isset($rtdn['subscriptionNotification']),
            'has_test'    => isset($rtdn['testNotification']),
        ]);

        // 1. Handle Test Notification from Google Play Console
        if (isset($rtdn['testNotification'])) {
            Log::info('[GOOGLE_WEBHOOK] Handled Test Notification successfully.');
            return response('Test Notification Handled', 200);
        }

        // 2. Handle Subscription Notifications
        if (isset($rtdn['subscriptionNotification'])) {
            $subNotification = $rtdn['subscriptionNotification'];
            $notificationType = (int) ($subNotification['notificationType'] ?? 0);
            $purchaseToken    = $subNotification['purchaseToken'] ?? null;
            $subscriptionId   = $subNotification['subscriptionId'] ?? null;

            if (!$purchaseToken) {
                return response('Missing purchase token', 200);
            }

            $userSub = UserSubscription::where('purchase_token', $purchaseToken)->first();

            // Fetch authoritative current state from Google subscriptionsv2 API
            try {
                $remoteData = $google->getSubscription($purchaseToken);
                $remoteStatus = GoogleIAPService::mapStatus($remoteData['state']);
            } catch (\Throwable $e) {
                Log::error('[GOOGLE_WEBHOOK] Failed to query Google for subscription state: ' . $e->getMessage());
                $remoteData = null;
                $remoteStatus = null;
            }

            if ($userSub) {
                $updatePayload = [];

                if ($remoteData) {
                    $updatePayload['auto_renew'] = $remoteData['auto_renew'];
                    if ($remoteData['expires_at']) {
                        $updatePayload['expires_at'] = $remoteData['expires_at'];
                    }
                    if ($remoteStatus) {
                        $updatePayload['status'] = $remoteStatus;
                    }
                }

                switch ($notificationType) {
                    case 1: // SUBSCRIPTION_RECOVERED
                    case 2: // SUBSCRIPTION_RENEWED
                    case 7: // SUBSCRIPTION_RESTARTED
                        $updatePayload['status'] = 'ACTIVE';
                        break;

                    case 3: // SUBSCRIPTION_CANCELED (user cancelled auto-renew, remains active until expires_at)
                        $updatePayload['auto_renew'] = false;
                        break;

                    case 5:  // SUBSCRIPTION_ON_HOLD
                    case 10: // SUBSCRIPTION_PAUSED
                        $updatePayload['status'] = 'PAUSED';
                        break;

                    case 6: // SUBSCRIPTION_IN_GRACE_PERIOD
                        $updatePayload['status'] = 'GRACE_PERIOD';
                        break;

                    case 12: // SUBSCRIPTION_REVOKED
                        $updatePayload['status'] = 'CANCELLED';
                        $updatePayload['expires_at'] = now();
                        break;

                    case 13: // SUBSCRIPTION_EXPIRED
                        $updatePayload['status'] = 'EXPIRED';
                        break;
                }

                $userSub->update($updatePayload);

                Log::info('[GOOGLE_WEBHOOK] Subscription updated', [
                    'id'               => $userSub->id,
                    'user_id'          => $userSub->user_id,
                    'notificationType' => $notificationType,
                    'status'           => $userSub->status,
                    'expires_at'       => $userSub->expires_at,
                ]);
            } else {
                Log::warning('[GOOGLE_WEBHOOK] No local subscription found for purchaseToken', [
                    'purchaseToken' => $purchaseToken,
                ]);
            }
        }

        // Return 200 HTTP code so Google Cloud Pub/Sub acknowledges the message
        return response('Webhook Handled', 200);
    }
}
