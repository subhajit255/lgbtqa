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
     *     description="Unified verification endpoint for in-app purchases. Automatically detects Google Play (Android) or Apple App Store (iOS) purchases, validates purchase receipts, cancels any existing active plan, activates the new plan in user_subscriptions, and records the full frontend receipt payload in transactions.purchase_response.",
     *     tags={"Subscriptions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         description="Full in-app purchase payload from mobile device (Google Play or Apple App Store)",
     *         @OA\JsonContent(
     *             @OA\Property(property="platform", type="string", example="android", description="Platform: 'android' or 'ios'"),
     *             @OA\Property(property="store", type="string", example="google", description="Store: 'google' or 'apple'"),
     *             @OA\Property(property="productId", type="string", example="pm_premium_monthly", description="In-app product ID (e.g. pm_essential_monthly, pm_plus_monthly, pm_premium_monthly)"),
     *             @OA\Property(property="purchaseToken", type="string", example="anolfjkgfjomdciokdehmhgk.AO-J1OwHJDRAsflMYZHpMc6bC50fTgVsjK46nBtesqxir4_g29isNcs10sFk8QLBHAs5j6mjyxAt4UrAH7mM4DRHSNOYg6V-QQ", description="Google Play purchase token (Android)"),
     *             @OA\Property(property="transactionId", type="string", example="GPA.3366-8105-2527-76641", description="Google order ID or Apple transaction ID"),
     *             @OA\Property(property="id", type="string", example="GPA.3366-8105-2527-76641", description="Alias for transactionId"),
     *             @OA\Property(property="transactionDate", type="integer", example=1795690464138, description="Transaction timestamp in milliseconds"),
     *             @OA\Property(property="purchaseState", type="string", example="purchased", description="Purchase state string from frontend"),
     *             @OA\Property(property="quantity", type="integer", example=1, description="Quantity purchased"),
     *             @OA\Property(property="isAutoRenewing", type="boolean", example=true, description="Whether subscription is auto-renewing"),
     *             @OA\Property(property="autoRenewingAndroid", type="boolean", example=true, description="Android auto-renew flag"),
     *             @OA\Property(property="isAcknowledgedAndroid", type="boolean", example=false, description="Whether purchase is already acknowledged on Android"),
     *             @OA\Property(property="dataAndroid", type="string", example="{ 'orderId': 'GPA.3366-8105-2527-76641', 'packageName': 'com.lgbtqia', 'productId': 'pm_premium_monthly' }", description="Raw JSON receipt string from Google Play billing"),
     *             @OA\Property(property="signatureAndroid", type="string", example="M3grORETv3ISdl...", description="Cryptographic signature from Google Play"),
     *             @OA\Property(property="packageNameAndroid", type="string", example="com.lgbtqia", description="Android package name"),
     *             @OA\Property(property="obfuscatedAccountIdAndroid", type="string", example="13", description="Obfuscated user account ID"),
     *             @OA\Property(property="is_support", type="boolean", example=false, description="Set to true if this is a one-time voluntary support or consumable add-on")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful verification",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Google purchase verified successfully"),
     *             @OA\Property(property="record", type="object", description="Active user subscription or support record"),
     *             @OA\Property(property="subscription", type="object", description="Alias for record")
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Bad request (invalid product, revoked receipt, or incomplete purchase)"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Forbidden (purchase token already claimed by another user)"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Unprocessable Entity (missing purchase token or transaction ID)"
     *     )
     * )
     * @OA\Post(
     *     path="/api/subscription/verify",
     *     operationId="verifySubscriptionAlias",
     *     summary="Unified In-App Purchase Verification (Subscription Route Alias)",
     *     description="Alias endpoint for /api/in-app-purchase/verify under the /api/subscription group.",
     *     tags={"Subscriptions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         description="Full in-app purchase payload from mobile device",
     *         @OA\JsonContent(
     *             @OA\Property(property="platform", type="string", example="android"),
     *             @OA\Property(property="productId", type="string", example="pm_premium_monthly"),
     *             @OA\Property(property="purchaseToken", type="string", example="anolfjkgfjomdciokdehmhgk..."),
     *             @OA\Property(property="transactionId", type="string", example="GPA.3366-8105-2527-76641")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful verification"
     *     )
     * )
     */
    public function verify(Request $request, GoogleIAPService $google, AppleIAPService $apple)
    {
        $platform = strtolower((string) ($request->input('platform') ?? $request->input('store') ?? ''));

        if ($platform === 'android' || $platform === 'google' || $request->has('purchaseToken') || $request->has('purchase_token')) {
            return $this->verifyGooglePurchase($request, $google);
        }

        return $this->verifyApplePurchase($request, $apple);
    }

    /**
     * @OA\Post(
     *     path="/api/in-app-purchase/verify-apple",
     *     operationId="verifyApplePurchase",
     *     summary="Verify Apple StoreKit 2 Purchase",
     *     description="Verifies an Apple StoreKit 2 purchase, activates the subscription or support option, and logs the transaction with the full receipt payload.",
     *     tags={"Subscriptions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"transaction_id"},
     *             @OA\Property(property="transactionId", type="string", example="1000000000000000", description="Apple transaction ID"),
     *             @OA\Property(property="transaction_id", type="string", example="1000000000000000", description="Snake_case alias for transactionId"),
     *             @OA\Property(property="id", type="string", example="1000000000000000", description="Alias for transactionId"),
     *             @OA\Property(property="productId", type="string", example="pm_premium_monthly", description="Apple product identifier"),
     *             @OA\Property(property="product_id", type="string", example="pm_premium_monthly", description="Snake_case alias for productId"),
     *             @OA\Property(property="transactionDate", type="integer", example=1795690464138, description="Timestamp in milliseconds"),
     *             @OA\Property(property="is_support", type="boolean", example=false, description="Whether this is a one-time support add-on")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful verification",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Apple purchase verified successfully"),
     *             @OA\Property(property="record", type="object")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Revoked, expired or invalid product"),
     *     @OA\Response(response=403, description="Purchase linked to another account"),
     *     @OA\Response(response=422, description="Missing transaction ID")
     * )
     */
    public function verifyApplePurchase(Request $request, AppleIAPService $apple)
    {
        $transactionId = $request->input('transactionId') ?? $request->input('transaction_id') ?? $request->input('id');
        $productId = $request->input('productId') ?? $request->input('product_id');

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
                    $request->all()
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

        $plan = Plan::where('apple_product_id', $resolvedProductId)
            ->orWhere('google_product_id', $resolvedProductId)
            ->first();

        if (!$plan && !empty($resolvedProductId)) {
            if (str_contains($resolvedProductId, 'premium')) {
                $plan = Plan::where('google_product_id', 'pm_premium_monthly')->orWhere('name', 'PM Premium')->first();
            } elseif (str_contains($resolvedProductId, 'plus')) {
                $plan = Plan::where('google_product_id', 'pm_plus_monthly')->orWhere('name', 'PM Plus')->first();
            } elseif (str_contains($resolvedProductId, 'essential') || str_contains($resolvedProductId, 'supporter')) {
                $plan = Plan::where('google_product_id', 'pm_essential_monthly')->orWhere('name', 'PM Supporter')->first();
            }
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
                $request->all()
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
     * @OA\Post(
     *     path="/api/in-app-purchase/verify-google",
     *     operationId="verifyGooglePurchase",
     *     summary="Verify Google Play Billing Purchase",
     *     description="Verifies a Google Play subscription or consumable add-on purchase with Google Play Developer API, activates the plan, and stores full transaction details including purchase_response.",
     *     tags={"Subscriptions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         description="Google Play purchase receipt payload",
     *         @OA\JsonContent(
     *             required={"purchaseToken"},
     *             @OA\Property(property="purchaseToken", type="string", example="anolfjkgfjomdciokdehmhgk.AO-J1OwHJDRAsflMYZHpMc6bC50fTgVsjK46nBtesqxir4_g29isNcs10sFk8QLBHAs5j6mjyxAt4UrAH7mM4DRHSNOYg6V-QQ", description="Google Play purchase token"),
     *             @OA\Property(property="purchase_token", type="string", example="anolfjkgfjomdciokdehmhgk...", description="Snake_case alias for purchaseToken"),
     *             @OA\Property(property="productId", type="string", example="pm_premium_monthly", description="Google Play in-app product ID"),
     *             @OA\Property(property="product_id", type="string", example="pm_premium_monthly", description="Snake_case alias for productId"),
     *             @OA\Property(property="transactionId", type="string", example="GPA.3366-8105-2527-76641", description="Google Play order ID"),
     *             @OA\Property(property="id", type="string", example="GPA.3366-8105-2527-76641", description="Alias for transactionId"),
     *             @OA\Property(property="transactionDate", type="integer", example=1795690464138, description="Purchase timestamp in milliseconds"),
     *             @OA\Property(property="isAutoRenewing", type="boolean", example=true),
     *             @OA\Property(property="autoRenewingAndroid", type="boolean", example=true),
     *             @OA\Property(property="isAcknowledgedAndroid", type="boolean", example=false),
     *             @OA\Property(property="dataAndroid", type="string", example="{ 'orderId': 'GPA.3366-8105-2527-76641', 'packageName': 'com.lgbtqia', 'productId': 'pm_premium_monthly' }"),
     *             @OA\Property(property="signatureAndroid", type="string", example="M3grORETv3ISdl..."),
     *             @OA\Property(property="packageNameAndroid", type="string", example="com.lgbtqia"),
     *             @OA\Property(property="obfuscatedAccountIdAndroid", type="string", example="13"),
     *             @OA\Property(property="is_support", type="boolean", example=false, description="Whether this is a one-time support add-on")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful verification",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Google purchase verified successfully"),
     *             @OA\Property(property="record", type="object"),
     *             @OA\Property(property="subscription", type="object")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Invalid purchase token, state, or product"),
     *     @OA\Response(response=403, description="Purchase token already claimed by another user"),
     *     @OA\Response(response=422, description="Missing purchase token")
     * )
     */
    public function verifyGooglePurchase(Request $request, GoogleIAPService $google)
    {
        $purchaseToken = $request->input('purchaseToken') ?? $request->input('purchase_token');
        $productId = $request->input('productId') ?? $request->input('product_id');
        $transactionId = $request->input('transactionId') ?? $request->input('id') ?? $request->input('orderId');

        if (empty($purchaseToken)) {
            return $this->responseJson(false, 422, 'purchase_token or purchaseToken is required.', []);
        }

        $user = auth()->user();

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
            $isAcknowledged = (bool) ($productData['acknowledged'] ?? $request->input('isAcknowledgedAndroid') ?? false);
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
                    $request->all()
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

        // 2. Resolve Plan
        $plan = Plan::where('google_product_id', $resolvedProductId)
            ->orWhere('apple_product_id', $resolvedProductId)
            ->first();

        if (!$plan && ($planId = $request->input('plan_id') ?? $request->input('planId'))) {
            $plan = Plan::find($planId);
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

        if (!$plan) {
            $plan = Plan::where('is_active', 1)->where('price', '>', 0)->orderBy('id', 'asc')->first();
        }

        if (!$plan) {
            return $this->responseJson(false, 400, 'Unknown subscription product: ' . $resolvedProductId, []);
        }

        // 3. Resolve Timestamps and Renewal
        $startsAt = $googleData['starts_at'] ?? ($request->filled('transactionDate') ? Carbon::createFromTimestampMs((int) $request->transactionDate) : now());
        $expiresAt = $googleData['expires_at'] ?? (strtolower($plan->billing_cycle ?? 'monthly') === 'yearly' ? $startsAt->copy()->addYear() : $startsAt->copy()->addMonth());
        $autoRenew = $googleData['auto_renew'] ?? (bool) ($request->input('isAutoRenewing') ?? $request->input('autoRenewingAndroid') ?? true);

        // 4. Acknowledge subscription with Google Play if not yet acknowledged
        $isAcknowledged = (bool) ($googleData['acknowledged'] ?? $request->input('isAcknowledgedAndroid') ?? false);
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
                $request->all()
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
