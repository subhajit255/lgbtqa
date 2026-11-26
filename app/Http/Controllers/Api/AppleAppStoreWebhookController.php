<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserSubscription;
use App\Services\AppleIAPService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AppleAppStoreWebhookController extends Controller
{
    /**
     * Handle Apple App Store Server Notifications v2.
     *
     * @param Request $request
     * @param AppleIAPService $apple
     * @return \Illuminate\Http\Response
     */
    public function handle(Request $request, AppleIAPService $apple)
    {
        $payload = json_decode($request->getContent(), true);

        if (!$payload || empty($payload['signedPayload'])) {
            Log::warning('[APPLE_WEBHOOK] Received invalid or missing signedPayload.');
            return response('Bad Request: Missing signedPayload', 400);
        }

        try {
            $notification = $apple->decodeSignedPayload($payload['signedPayload']);
        } catch (\Throwable $e) {
            Log::error('[APPLE_WEBHOOK] Failed to decode signedPayload: ' . $e->getMessage());
            return response('Bad Request: Invalid signedPayload', 400);
        }

        $notificationType = $notification['notificationType'] ?? null;
        $subtype          = $notification['subtype'] ?? null;
        $data             = $notification['data'] ?? [];

        Log::info('[APPLE_WEBHOOK] Notification received', [
            'type'            => $notificationType,
            'subtype'         => $subtype,
            'notificationUUID'=> $notification['notificationUUID'] ?? null,
        ]);

        if ($notificationType === 'TEST') {
            Log::info('[APPLE_WEBHOOK] Handled TEST notification.');
            return response('Test notification received', 200);
        }

        // Decode signedTransactionInfo
        $transactionInfo = [];
        if (!empty($data['signedTransactionInfo'])) {
            try {
                $transactionInfo = $apple->decodeSignedPayload($data['signedTransactionInfo']);
            } catch (\Throwable $e) {
                Log::error('[APPLE_WEBHOOK] Failed to decode signedTransactionInfo: ' . $e->getMessage());
            }
        }

        // Decode signedRenewalInfo
        $renewalInfo = [];
        if (!empty($data['signedRenewalInfo'])) {
            try {
                $renewalInfo = $apple->decodeSignedPayload($data['signedRenewalInfo']);
            } catch (\Throwable $e) {
                Log::warning('[APPLE_WEBHOOK] Failed to decode signedRenewalInfo: ' . $e->getMessage());
            }
        }

        $originalTransactionId = (string) ($transactionInfo['originalTransactionId'] ?? '');

        if (!$originalTransactionId) {
            Log::warning('[APPLE_WEBHOOK] No originalTransactionId present in transaction info.');
            return response('Webhook Processed: No transaction ID', 200);
        }

        $userSub = UserSubscription::where('original_transaction_id', $originalTransactionId)->first();

        if ($userSub) {
            $updatePayload = [];

            if (isset($transactionInfo['expiresDate'])) {
                $updatePayload['expires_at'] = Carbon::createFromTimestampMs($transactionInfo['expiresDate']);
            }

            if (isset($renewalInfo['autoRenewStatus'])) {
                $updatePayload['auto_renew'] = ((int) $renewalInfo['autoRenewStatus'] === 1);
            }

            switch ($notificationType) {
                case 'SUBSCRIBED':
                case 'DID_RENEW':
                    $updatePayload['status'] = 'ACTIVE';
                    break;

                case 'DID_CHANGE_RENEWAL_STATUS':
                    // User enabled or disabled auto-renew in Apple ID settings
                    if (isset($renewalInfo['autoRenewStatus'])) {
                        $updatePayload['auto_renew'] = ((int) $renewalInfo['autoRenewStatus'] === 1);
                    }
                    break;

                case 'DID_FAIL_TO_RENEW':
                    if ($subtype === 'GRACE_PERIOD') {
                        $updatePayload['status'] = 'GRACE_PERIOD';
                    } else {
                        $updatePayload['status'] = 'PAUSED';
                    }
                    break;

                case 'EXPIRED':
                case 'GRACE_PERIOD_EXPIRED':
                    $updatePayload['status'] = 'EXPIRED';
                    break;

                case 'REFUND':
                case 'REVOKE':
                    $updatePayload['status'] = 'CANCELLED';
                    $updatePayload['expires_at'] = now();
                    break;
            }

            if (!empty($updatePayload)) {
                $userSub->update($updatePayload);
                Log::info('[APPLE_WEBHOOK] Subscription updated successfully', [
                    'id'                     => $userSub->id,
                    'user_id'                => $userSub->user_id,
                    'originalTransactionId'  => $originalTransactionId,
                    'status'                 => $userSub->status,
                    'expires_at'             => $userSub->expires_at,
                    'auto_renew'             => $userSub->auto_renew,
                ]);
            }
        } else {
            Log::warning('[APPLE_WEBHOOK] No local subscription found for originalTransactionId', [
                'originalTransactionId' => $originalTransactionId,
            ]);
        }

        return response('Webhook Handled', 200);
    }
}
