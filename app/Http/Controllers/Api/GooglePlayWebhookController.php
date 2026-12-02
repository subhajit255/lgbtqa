<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserSubscription;
use App\Models\VoluntarySupport;
use App\Services\GoogleIAPService;
use App\Traits\PaymentCoreTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GooglePlayWebhookController extends Controller
{
    use PaymentCoreTrait;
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
            $volSupport = !$userSub
                ? VoluntarySupport::where('purchase_token', $purchaseToken)->first()
                : null;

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
                        if (empty($updatePayload['expires_at'])) {
                            $base = $userSub->expires_at && $userSub->expires_at->isFuture() ? $userSub->expires_at : now();
                            $updatePayload['expires_at'] = $base->copy()->addMonth();
                        }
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

                if ($notificationType === 2 && ($user = User::find($userSub->user_id))) {
                    $plan = $userSub->plan;
                    $orderId = $remoteData['order_id'] ?? ('GPA-RENEW-' . $userSub->id . '-' . now()->timestamp);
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

                Log::info('[GOOGLE_WEBHOOK] Subscription updated', [
                    'id'               => $userSub->id,
                    'user_id'          => $userSub->user_id,
                    'notificationType' => $notificationType,
                    'status'           => $userSub->status,
                    'expires_at'       => $userSub->expires_at,
                ]);
            } elseif ($volSupport) {
                $supportUpdate = [];

                if ($remoteData) {
                    $supportUpdate['auto_renew'] = $remoteData['auto_renew'];
                    if (!empty($remoteData['expires_at'])) {
                        $supportUpdate['expires_at'] = $remoteData['expires_at'];
                    }
                    if ($remoteStatus && in_array($remoteStatus, ['ACTIVE', 'CANCELLED', 'EXPIRED'], true)) {
                        $supportUpdate['status'] = $remoteStatus;
                    }
                }

                switch ($notificationType) {
                    case 1: // SUBSCRIPTION_RECOVERED
                    case 2: // SUBSCRIPTION_RENEWED
                    case 7: // SUBSCRIPTION_RESTARTED
                        $supportUpdate['status'] = 'ACTIVE';
                        $supportUpdate['auto_renew'] = true;
                        if (empty($supportUpdate['expires_at'])) {
                            $base = $volSupport->expires_at && $volSupport->expires_at->isFuture()
                                ? $volSupport->expires_at
                                : now();
                            $supportUpdate['expires_at'] = $base->copy()->addMonth();
                        }
                        break;

                    case 3: // SUBSCRIPTION_CANCELED
                        $supportUpdate['auto_renew'] = false;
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

                if ($notificationType === 2 && ($user = User::find($volSupport->user_id))) {
                    $orderId = $remoteData['order_id'] ?? ('SUP-RENEW-' . $volSupport->id . '-' . now()->timestamp);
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

                Log::info('[GOOGLE_WEBHOOK] VoluntarySupport updated', [
                    'id'               => $volSupport->id,
                    'user_id'          => $volSupport->user_id,
                    'notificationType' => $notificationType,
                    'status'           => $volSupport->status,
                    'expires_at'       => $volSupport->expires_at,
                ]);
            } else {
                Log::warning('[GOOGLE_WEBHOOK] No local subscription or voluntary support found for purchaseToken', [
                    'purchaseToken' => $purchaseToken,
                ]);
            }
        }

        // Return 200 HTTP code so Google Cloud Pub/Sub acknowledges the message
        return response('Webhook Handled', 200);
    }
}
