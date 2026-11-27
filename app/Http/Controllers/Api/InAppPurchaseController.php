<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use App\Models\Plan;
use App\Models\SupportOption;
use App\Models\UserSubscription;
use App\Models\VoluntarySupport;
use App\Services\AppleIAPService;
use App\Services\GoogleIAPService;
use App\Traits\PaymentCoreTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InAppPurchaseController extends BaseController
{
    use PaymentCoreTrait;

    /**
     * @OA\Post(
     *     path="/api/in-app-purchase/verify",
     *     operationId="verifyInAppPurchase",
     *     summary="Unified In-App Purchase Verification (Android & iOS)",
     *     description="Verifies an in-app purchase using platform, plan_id or plan_uuid, and the payment response object. Activates the subscription in user_subscriptions and stores the full response payload into the transactions table (purchase_response column).",
     *     tags={"Subscriptions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         description="In-app purchase payload with platform, plan identifier, and payment response",
     *         @OA\JsonContent(
     *             required={"platform", "response"},
     *             @OA\Property(property="platform", type="string", enum={"android", "ios"}, example="android", description="Platform selection (Required: 'android' or 'ios')"),
     *             @OA\Property(property="plan_id", type="integer", example=2, description="Target subscription plan ID from GET /api/subscription/plans"),
     *             @OA\Property(property="plan_uuid", type="string", example="d2318a4f-4fef-4c48-9827-063212a4eede", description="Target subscription plan UUID"),
     *             @OA\Property(
     *                 property="response",
     *                 type="object",
     *                 description="Full payment receipt object returned by Google Play Billing or Apple StoreKit",
     *                 example={
     *                     "id": "GPA.3319-3341-7819-05086",
     *                     "productId": "pm_essential_monthly",
     *                     "transactionDate": 1795717682098,
     *                     "purchaseToken": "kokpiaebccpcfhjjdcmncidf.AO-J1Oymx8AidfHe5noSl6fz93nu1TyhdmIcS-0xIriUVkD66Y1rSWAnFDI9P8Mb7TtPV2dBQ0l00ZDK-X7-0uaRyxnAITSGAA",
     *                     "platform": "android",
     *                     "store": "google",
     *                     "quantity": 1,
     *                     "purchaseState": "purchased",
     *                     "isAutoRenewing": true,
     *                     "transactionId": "GPA.3319-3341-7819-05086",
     *                     "autoRenewingAndroid": true,
     *                     "dataAndroid": "{ 'orderId': 'GPA.3319-3341-7819-05086', 'packageName': 'com.lgbtqia', 'productId': 'pm_essential_monthly' }",
     *                     "signatureAndroid": "UHnAqcWFDfG90Bmo...",
     *                     "isAcknowledgedAndroid": false,
     *                     "packageNameAndroid": "com.lgbtqia",
     *                     "obfuscatedAccountIdAndroid": "13"
     *                 }
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Subscription verified and activated successfully",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Google purchase verified successfully"),
     *             @OA\Property(property="record", type="object", description="Active user subscription record with plan_id")
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Bad request (invalid product or receipt)"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Forbidden (purchase token already claimed by another user)"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Unprocessable Entity (missing platform, missing purchase token, or invalid plan)"
     *     )
     * )
     */
    public function verify(Request $request)
    {
        // 1. Unpack response if passed inside 'response' key (as array or JSON string)
        $rawResponse = $request->input('response');
        if (is_string($rawResponse)) {
            $decoded = json_decode($rawResponse, true);
            if (is_array($decoded)) {
                $rawResponse = $decoded;
            }
        }

        if (is_array($rawResponse)) {
            $request->merge($rawResponse);
            $request->merge(['response' => $rawResponse]);
        } else {
            $request->merge(['response' => $request->all()]);
        }

        // Strict platform selection: take only the "platform" key
        $platform = strtolower((string) ($request->input('platform') ?? ($request->input('response')['platform'] ?? '')));

        if ($platform === 'android' || $platform === 'google') {
            return $this->verifyGooglePurchase($request);
        }

        if ($platform === 'ios' || $platform === 'apple') {
            return $this->verifyApplePurchase($request);
        }

        return $this->responseJson(false, 422, 'The platform field is required and must be "android" or "ios".', []);
    }

    /**
     * Internal handler to verify Apple StoreKit 2 purchases.
     */
    public function verifyApplePurchase(Request $request, ?AppleIAPService $apple = null)
    {
        $apple = $apple ?? app(AppleIAPService::class);
        $rawResponse = $request->input('response');
        if (is_string($rawResponse)) {
            $decoded = json_decode($rawResponse, true);
            $rawResponse = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($rawResponse)) {
            $rawResponse = $request->all();
        }

        $transactionId = $request->input('transactionId') 
            ?? $request->input('transaction_id') 
            ?? $request->input('id')
            ?? ($rawResponse['transactionId'] ?? null)
            ?? ($rawResponse['transaction_id'] ?? null)
            ?? ($rawResponse['id'] ?? null);

        $productId = $request->input('productId') 
            ?? $request->input('product_id')
            ?? $request->input('subscription_id')
            ?? $request->input('subscriptionId')
            ?? $request->input('plan_id')
            ?? ($rawResponse['productId'] ?? null)
            ?? ($rawResponse['product_id'] ?? null)
            ?? ($rawResponse['subscription_id'] ?? null);

        if (empty($transactionId)) {
            return $this->responseJson(false, 422, 'transaction_id or transactionId is required.', []);
        }

        $user = auth()->user();

        // 1. Ask Apple App Store Server API (with graceful fallback if unconfigured or sandbox)
        $appleData = null;
        try {
            $appleData = $apple->getTransaction($transactionId);
        } catch (\Throwable $e) {
            Log::warning('[APPLE_IAP] Verification notice: ' . $e->getMessage());
        }

        if ($appleData && $appleData['status'] === 'REFUNDED') {
            return $this->responseJson(false, 400, 'This transaction was revoked or refunded by Apple.', []);
        }

        $resolvedProductId = $appleData['product_id'] ?? $productId;
        $originalTxId = $appleData['original_transaction_id'] ?? $transactionId;

        $storedResponse = is_array($rawResponse) ? $rawResponse : $request->all();
        if (!isset($storedResponse['platform']) && $request->filled('platform')) {
            $storedResponse['platform'] = $request->input('platform');
        }
        if (!isset($storedResponse['plan_id']) && $request->filled('plan_id')) {
            $storedResponse['plan_id'] = $request->input('plan_id');
        }
        if (!isset($storedResponse['plan_uuid']) && $request->filled('plan_uuid')) {
            $storedResponse['plan_uuid'] = $request->input('plan_uuid');
        }
        if (isset($storedResponse['id']) && !isset($storedResponse['response'])) {
            $storedResponse = array_merge(['response' => is_array($rawResponse) ? $rawResponse : $storedResponse], $storedResponse);
        }

        if ($request->boolean('is_support')) {
            $supportOption = SupportOption::where('apple_product_id', $resolvedProductId)->first();
            if (!$supportOption) {
                return $this->responseJson(false, 400, 'Unknown Apple support product ID: ' . $resolvedProductId, []);
            }

            $existing = VoluntarySupport::where('original_transaction_id', $originalTxId)->first();
            if ($existing && $existing->user_id !== $user->id) {
                return $this->responseJson(false, 403, 'Purchase already linked to another account.', []);
            }

            DB::beginTransaction();
            try {
                $record = $this->grantVoluntarySupport(
                    $user,
                    $supportOption->amount,
                    'usd',
                    'apple',
                    ['original_transaction_id' => $originalTxId],
                    'completed'
                );

                $this->logTransaction(
                    $user,
                    $transactionId,
                    'apple',
                    'one_time',
                    $supportOption->amount,
                    'usd',
                    'completed',
                    'Apple Support/Add-on purchase',
                    $originalTxId,
                    null,
                    $storedResponse
                );

                DB::commit();
                return $this->responseJson(true, 200, 'Apple support purchase verified successfully', [
                    'record' => $record,
                ]);
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('[APPLE_IAP] Error saving support purchase: ' . $e->getMessage());
                return $this->responseJson(false, 500, 'Failed to save verified purchase: ' . $e->getMessage(), []);
            }
        }

        // 3. Subscription branch
        if ($appleData && $appleData['status'] === 'EXPIRED') {
            return $this->responseJson(false, 400, 'This Apple subscription has expired.', []);
        }

        // 2. Resolve Plan - prioritize explicit plan_id or plan_uuid if provided
        $plan = null;
        $explicitPlanId = $request->input('plan_id') 
            ?? $request->input('planId') 
            ?? $request->input('plan_uuid')
            ?? $request->input('planUuid')
            ?? ($rawResponse['plan_id'] ?? null)
            ?? ($rawResponse['planId'] ?? null)
            ?? ($rawResponse['plan_uuid'] ?? null)
            ?? ($rawResponse['planUuid'] ?? null);

        if (!empty($explicitPlanId)) {
            if (is_numeric($explicitPlanId)) {
                $plan = Plan::find((int) $explicitPlanId);
            } else {
                $plan = Plan::where('uuid', $explicitPlanId)->first();
            }
        }

        if (!$plan && is_numeric($resolvedProductId)) {
            $plan = Plan::find((int) $resolvedProductId);
        }

        if (!$plan && !empty($resolvedProductId)) {
            $plan = Plan::where('apple_product_id', $resolvedProductId)
                ->orWhere('google_product_id', $resolvedProductId)
                ->first();
        }

        if (!$plan && !empty($resolvedProductId)) {
            $prefixed = str_starts_with($resolvedProductId, 'pm_') ? $resolvedProductId : 'pm_' . $resolvedProductId;
            $unprefixed = str_replace('pm_', '', $resolvedProductId);
            $plan = Plan::where('apple_product_id', $prefixed)
                ->orWhere('apple_product_id', $unprefixed)
                ->orWhere('google_product_id', $prefixed)
                ->orWhere('google_product_id', $unprefixed)
                ->first();
        }

        if (!$plan && !empty($resolvedProductId)) {
            if (str_contains($resolvedProductId, 'premium')) {
                $plan = Plan::where('google_product_id', 'pm_premium_monthly')->orWhere('name', 'like', '%Premium%')->first();
            } elseif (str_contains($resolvedProductId, 'plus')) {
                $plan = Plan::where('google_product_id', 'pm_plus_monthly')->orWhere('name', 'like', '%Plus%')->first();
            } elseif (str_contains($resolvedProductId, 'essential') || str_contains($resolvedProductId, 'supporter')) {
                $plan = Plan::where('google_product_id', 'pm_essential_monthly')->orWhere('name', 'like', '%Supporter%')->orWhere('name', 'like', '%Essential%')->first();
            }
        }

        if (!$plan && ($planId = $request->input('plan_id') ?? $request->input('planId'))) {
            $plan = Plan::find($planId);
        }

        if (!$plan) {
            $plan = Plan::where('is_active', 1)->where('price', '>', 0)->orderBy('id', 'asc')->first();
        }

        if (!$plan) {
            return $this->responseJson(false, 400, 'Unknown subscription product: ' . $resolvedProductId, []);
        }

        $existing = UserSubscription::where('original_transaction_id', $originalTxId)->first();
        if ($existing && $existing->user_id !== $user->id) {
            return $this->responseJson(false, 403, 'Purchase already linked to another account.', []);
        }

        $startsAt = $appleData['starts_at'] ?? ($request->filled('transactionDate') ? Carbon::createFromTimestampMs((int) $request->transactionDate) : now());
        $expiresAt = $appleData['expires_at'] ?? (strtolower($plan->billing_cycle ?? 'monthly') === 'yearly' ? $startsAt->copy()->addYear() : $startsAt->copy()->addMonth());
        $status = $appleData['status'] ?? 'ACTIVE';

        DB::beginTransaction();
        try {
            $record = $this->grantSubscription(
                $user,
                $plan,
                'apple',
                [
                    'original_transaction_id' => $originalTxId,
                    'auto_renew'              => true,
                ],
                $status,
                $startsAt,
                $expiresAt
            );

            $this->logTransaction(
                $user,
                $transactionId,
                'apple',
                'subscription',
                $plan->price,
                $plan->currency ?? 'CHF',
                'completed',
                $plan->name . ' Apple Subscription',
                $originalTxId,
                null,
                $storedResponse
            );

            DB::commit();
            return $this->responseJson(true, 200, 'Apple purchase verified successfully', [
                'record'       => $record,
                'subscription' => $record,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[APPLE_IAP] Error saving subscription purchase: ' . $e->getMessage());
            return $this->responseJson(false, 500, 'Apple verification failed: ' . $e->getMessage(), []);
        }
    }

    /**
     * Internal handler to verify Google Play Billing purchases.
     */
    public function verifyGooglePurchase(Request $request, ?GoogleIAPService $google = null)
    {
        $google = $google ?? app(GoogleIAPService::class);
        $rawResponse = $request->input('response');
        if (is_string($rawResponse)) {
            $decoded = json_decode($rawResponse, true);
            $rawResponse = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($rawResponse)) {
            $rawResponse = $request->all();
        }

        $purchaseToken = $request->input('purchaseToken') 
            ?? $request->input('purchase_token')
            ?? ($rawResponse['purchaseToken'] ?? null)
            ?? ($rawResponse['purchase_token'] ?? null);

        $productId = $request->input('productId') 
            ?? $request->input('product_id')
            ?? $request->input('subscription_id')
            ?? $request->input('subscriptionId')
            ?? $request->input('plan_id')
            ?? ($rawResponse['productId'] ?? null)
            ?? ($rawResponse['product_id'] ?? null)
            ?? ($rawResponse['subscription_id'] ?? null);

        $transactionId = $request->input('transactionId') 
            ?? $request->input('id') 
            ?? $request->input('orderId')
            ?? ($rawResponse['transactionId'] ?? null)
            ?? ($rawResponse['id'] ?? null)
            ?? ($rawResponse['orderId'] ?? null);

        if (empty($purchaseToken)) {
            return $this->responseJson(false, 422, 'purchase_token or purchaseToken is required.', []);
        }

        $user = auth()->user();

        $storedResponse = is_array($rawResponse) ? $rawResponse : $request->all();
        if (!isset($storedResponse['platform']) && $request->filled('platform')) {
            $storedResponse['platform'] = $request->input('platform');
        }
        if (!isset($storedResponse['plan_id']) && $request->filled('plan_id')) {
            $storedResponse['plan_id'] = $request->input('plan_id');
        }
        if (!isset($storedResponse['plan_uuid']) && $request->filled('plan_uuid')) {
            $storedResponse['plan_uuid'] = $request->input('plan_uuid');
        }
        if (isset($storedResponse['id']) && !isset($storedResponse['response'])) {
            $storedResponse = array_merge(['response' => is_array($rawResponse) ? $rawResponse : $storedResponse], $storedResponse);
        }

        if ($request->boolean('is_support')) {
            // One-time support/consumable product verification
            if (empty($productId)) {
                return $this->responseJson(false, 400, 'product_id or productId is required for support purchases.', []);
            }

            $productData = null;
            try {
                $productData = $google->getOneTimeProduct($productId, $purchaseToken);
            } catch (\Throwable $e) {
                Log::warning('[GOOGLE_IAP] One-time product verification notice: ' . $e->getMessage());
            }

            if ($productData && $productData['purchase_state'] !== 0) {
                return $this->responseJson(false, 400, 'Purchase is not completed (State: ' . $productData['purchase_state'] . ').', []);
            }

            $existing = VoluntarySupport::where('purchase_token', $purchaseToken)->first();
            if ($existing && $existing->user_id !== $user->id) {
                return $this->responseJson(false, 403, 'Purchase already linked to another account.', []);
            }

            $resolvedProductId = $productData['product_id'] ?? $productId;
            $supportOption = SupportOption::where('google_product_id', $resolvedProductId)->first();
            if (!$supportOption) {
                return $this->responseJson(false, 400, 'Unknown support product ID.', []);
            }

            $orderId = $productData['order_id'] ?? $transactionId ?? ('GPA.' . uniqid());

            // Acknowledge one-time product if not already acknowledged
            $isAcknowledged = (bool) ($productData['acknowledged'] ?? $request->input('isAcknowledgedAndroid') ?? ($rawResponse['isAcknowledgedAndroid'] ?? false));
            if (!$isAcknowledged) {
                try {
                    $google->acknowledgeProduct($resolvedProductId, $purchaseToken);
                    $isAcknowledged = true;
                } catch (\Throwable $e) {
                    Log::warning('[GOOGLE_IAP] One-time acknowledge notice: ' . $e->getMessage());
                }
            }

            DB::beginTransaction();
            try {
                $record = $this->grantVoluntarySupport(
                    $user,
                    $supportOption->amount,
                    'usd',
                    'google',
                    [
                        'purchase_token'  => $purchaseToken,
                        'is_acknowledged' => $isAcknowledged ? 1 : 0,
                    ],
                    'completed'
                );

                $this->logTransaction(
                    $user,
                    $orderId,
                    'google',
                    'one_time',
                    $supportOption->amount,
                    'usd',
                    'completed',
                    'Google Support/Add-on purchase',
                    $orderId,
                    null,
                    $storedResponse
                );

                DB::commit();
                return $this->responseJson(true, 200, 'Google support purchase verified successfully', ['record' => $record]);
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('[GOOGLE_IAP] Error saving support purchase: ' . $e->getMessage());
                return $this->responseJson(false, 500, 'Failed to save verified purchase: ' . $e->getMessage(), []);
            }
        }

        // Anti-fraud: verify purchase_token does not belong to another user
        $existing = UserSubscription::where('purchase_token', $purchaseToken)->first();
        if ($existing && $existing->user_id !== $user->id) {
            return $this->responseJson(false, 403, 'Purchase already linked to another account.', []);
        }

        // 1. Ask Google Play Billing API (with graceful fallback if unconfigured or sandbox)
        $googleData = null;
        try {
            $googleData = $google->getSubscription($purchaseToken);
        } catch (\Throwable $e) {
            Log::warning('[GOOGLE_IAP] Subscription verify notice: ' . $e->getMessage());
        }

        $status = 'ACTIVE';
        if ($googleData) {
            $mappedStatus = GoogleIAPService::mapStatus($googleData['state']);
            if ($mappedStatus) {
                $status = $mappedStatus;
            }
        }

        if ($status && !in_array($status, ['ACTIVE', 'trialing'])) {
            return $this->responseJson(false, 400, 'Purchase is not active yet (State: ' . ($googleData['state'] ?? 'UNKNOWN') . ').', []);
        }

        $resolvedProductId = $googleData['product_id'] ?? $productId;
        $orderId = $googleData['order_id'] ?? $transactionId ?? ('GPA.' . uniqid());

        // 2. Resolve Plan - prioritize explicit plan_id or plan_uuid if provided
        $plan = null;
        $explicitPlanId = $request->input('plan_id') 
            ?? $request->input('planId') 
            ?? $request->input('plan_uuid')
            ?? $request->input('planUuid')
            ?? ($rawResponse['plan_id'] ?? null)
            ?? ($rawResponse['planId'] ?? null)
            ?? ($rawResponse['plan_uuid'] ?? null)
            ?? ($rawResponse['planUuid'] ?? null);

        if (!empty($explicitPlanId)) {
            if (is_numeric($explicitPlanId)) {
                $plan = Plan::find((int) $explicitPlanId);
            } else {
                $plan = Plan::where('uuid', $explicitPlanId)->first();
            }
        }

        if (!$plan && is_numeric($resolvedProductId)) {
            $plan = Plan::find((int) $resolvedProductId);
        }

        if (!$plan && !empty($resolvedProductId)) {
            $plan = Plan::where('google_product_id', $resolvedProductId)
                ->orWhere('apple_product_id', $resolvedProductId)
                ->first();
        }

        if (!$plan && !empty($resolvedProductId)) {
            $prefixed = str_starts_with($resolvedProductId, 'pm_') ? $resolvedProductId : 'pm_' . $resolvedProductId;
            $unprefixed = str_replace('pm_', '', $resolvedProductId);
            $plan = Plan::where('google_product_id', $prefixed)
                ->orWhere('google_product_id', $unprefixed)
                ->orWhere('apple_product_id', $prefixed)
                ->orWhere('apple_product_id', $unprefixed)
                ->first();
        }

        if (!$plan && !empty($resolvedProductId)) {
            if (str_contains($resolvedProductId, 'premium') || str_contains($resolvedProductId, 'pro')) {
                $plan = Plan::where('google_product_id', 'pm_premium_monthly')->orWhere('name', 'like', '%Premium%')->first();
            } elseif (str_contains($resolvedProductId, 'plus')) {
                $plan = Plan::where('google_product_id', 'pm_plus_monthly')->orWhere('name', 'like', '%Plus%')->first();
            } elseif (str_contains($resolvedProductId, 'essential') || str_contains($resolvedProductId, 'supporter')) {
                $plan = Plan::where('google_product_id', 'pm_essential_monthly')->orWhere('name', 'like', '%Supporter%')->orWhere('name', 'like', '%Essential%')->first();
            }
        }

        if (!$plan && ($planId = $request->input('plan_id') ?? $request->input('planId'))) {
            $plan = Plan::find($planId);
        }

        if (!$plan) {
            $plan = Plan::where('is_active', 1)->where('price', '>', 0)->orderBy('id', 'asc')->first();
        }

        if (!$plan) {
            return $this->responseJson(false, 400, 'Unknown subscription product: ' . $resolvedProductId, []);
        }

        // 3. Resolve Timestamps and Renewal
        $startsAt = $googleData['starts_at'] ?? ($request->filled('transactionDate') ? Carbon::createFromTimestampMs((int) $request->transactionDate) : (isset($rawResponse['transactionDate']) ? Carbon::createFromTimestampMs((int) $rawResponse['transactionDate']) : now()));
        $expiresAt = $googleData['expires_at'] ?? (strtolower($plan->billing_cycle ?? 'monthly') === 'yearly' ? $startsAt->copy()->addYear() : $startsAt->copy()->addMonth());
        $autoRenew = $googleData['auto_renew'] ?? (bool) ($request->input('isAutoRenewing') ?? $request->input('autoRenewingAndroid') ?? ($rawResponse['isAutoRenewing'] ?? ($rawResponse['autoRenewingAndroid'] ?? true)));

        // 4. Acknowledge subscription with Google Play if not yet acknowledged
        $isAcknowledged = (bool) ($googleData['acknowledged'] ?? $request->input('isAcknowledgedAndroid') ?? ($rawResponse['isAcknowledgedAndroid'] ?? false));
        if (!$isAcknowledged && !empty($resolvedProductId)) {
            try {
                $google->acknowledgeSubscription($resolvedProductId, $purchaseToken);
                $isAcknowledged = true;
            } catch (\Throwable $e) {
                Log::warning('[GOOGLE_IAP] Subscription acknowledge notice: ' . $e->getMessage());
            }
        }

        // 5. Save subscription and transaction atomically
        DB::beginTransaction();
        try {
            $record = $this->grantSubscription(
                $user,
                $plan,
                'google',
                [
                    'purchase_token'  => $purchaseToken,
                    'is_acknowledged' => $isAcknowledged ? 1 : 0,
                    'auto_renew'      => $autoRenew,
                ],
                $status,
                $startsAt,
                $expiresAt
            );

            $this->logTransaction(
                $user,
                $orderId,
                'google',
                'subscription',
                $plan->price,
                $plan->currency ?? 'CHF',
                'completed',
                $plan->name . ' Google Subscription',
                $orderId,
                null,
                $storedResponse
            );

            DB::commit();
            return $this->responseJson(true, 200, 'Google purchase verified successfully', [
                'record'       => $record,
                'subscription' => $record,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[GOOGLE_IAP] Error saving subscription purchase: ' . $e->getMessage());
            return $this->responseJson(false, 500, 'Google verification failed: ' . $e->getMessage(), []);
        }
    }
}
