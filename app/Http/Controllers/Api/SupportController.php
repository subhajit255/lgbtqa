<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportOption;
use App\Models\Transaction;
use App\Models\UserSupportRecognition;
use App\Models\VoluntarySupport;
use App\Services\AppleIAPService;
use App\Services\GoogleIAPService;
use App\Traits\PaymentCoreTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SupportController extends Controller
{
    use PaymentCoreTrait;

    /**
     * @OA\Get(
     *     path="/api/support/options",
     *     operationId="getSupportOptions",
     *     tags={"Voluntary Support"},
     *     summary="Get preset support options",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Support options retrieved successfully."
     *     )
     * )
     */
    public function getOptions()
    {
        $oneTimeOptions = SupportOption::where('type', 'one_time')->get()->map(function ($item) {
            return [
                'id' => $item->id,
                'uuid' => $item->uuid,
                'key' => 'support_one_time_' . (int) $item->amount,
                'amount' => (float) $item->amount,
                'currency' => $item->currency,
                'label' => $item->label,
                'apple_product_id' => $item->apple_product_id,
                'google_product_id' => $item->google_product_id,
            ];
        });

        $monthlyOptions = SupportOption::where('type', 'monthly')->get()->map(function ($item) {
            return [
                'id' => $item->id,
                'uuid' => $item->uuid,
                'key' => 'support_monthly_' . (int) $item->amount,
                'amount' => (float) $item->amount,
                'currency' => $item->currency,
                'label' => $item->label,
                'apple_product_id' => $item->apple_product_id,
                'google_product_id' => $item->google_product_id,
            ];
        });

        $options = [
            'one_time' => $oneTimeOptions,
            'monthly' => $monthlyOptions,
        ];

        return response()->json([
            'status' => true,
            'data' => $options,
            'message' => 'Support options retrieved successfully.',
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/support/verify-receipt",
     *     operationId="verifySupportReceipt",
     *     tags={"Voluntary Support"},
     *     summary="Verify voluntary support in-app purchase receipt",
     *     description="Verifies a Google Play or Apple StoreKit voluntary support purchase (ONE_TIME or MONTHLY), records it in voluntary_supports, and stores payment_response into transactions.purchase_response.",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"payment_response", "type"},
     *             @OA\Property(property="plan_name", type="string", example="Supporter Monthly CHF 5", description="Display name of the selected support plan"),
     *             @OA\Property(property="type", type="string", enum={"ONE_TIME", "MONTHLY"}, example="MONTHLY", description="ONE_TIME for single payment, MONTHLY for recurring subscription"),
     *             @OA\Property(
     *                 property="payment_response",
     *                 type="object",
     *                 description="Full payment receipt object returned by Google Play Billing or Apple StoreKit",
     *                 example={
     *                     "id": "GPA.3388-6173-8858-34398",
     *                     "productId": "pm_support_monthly_5",
     *                     "transactionDate": 1796066114477,
     *                     "purchaseToken": "ejfpdlagfddpfbhfelijcohf.AO-J1OxLFNhItVlsnhks41Gldj0RcqE08BEOFaHwvxhJvfx3xPjiqyef_BPxWkLhPmXN324PllOtRBmwDCzVNUAj_UyAv-qNpw",
     *                     "platform": "android",
     *                     "store": "google",
     *                     "quantity": 1,
     *                     "purchaseState": "purchased",
     *                     "isAutoRenewing": true,
     *                     "transactionId": "GPA.3388-6173-8858-34398",
     *                     "autoRenewingAndroid": true,
     *                     "dataAndroid": "{ 'orderId': 'GPA.3388-6173-8858-34398', 'packageName': 'com.lgbtqia', 'productId': 'pm_support_monthly_5' }",
     *                     "signatureAndroid": "td2NpgRvVBqYdpy3...",
     *                     "isAcknowledgedAndroid": false,
     *                     "packageNameAndroid": "com.lgbtqia",
     *                     "obfuscatedAccountIdAndroid": "13"
     *                 }
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Support confirmed successfully."),
     *     @OA\Response(response=403, description="Purchase already linked to another account."),
     *     @OA\Response(response=422, description="Validation failed.")
     * )
     */
    public function verifyReceipt(Request $request)
    {
        $rawResponse = $request->input('payment_response') ?? $request->input('response');
        if (is_string($rawResponse)) {
            $decoded = json_decode($rawResponse, true);
            $rawResponse = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($rawResponse) || empty($rawResponse)) {
            return response()->json([
                'status' => false,
                'message' => 'The payment_response object is required.',
            ], 422);
        }

        $request->validate([
            'type' => 'required|in:ONE_TIME,MONTHLY',
            'plan_name' => 'nullable|string|max:255',
        ]);

        $type = strtoupper((string) $request->input('type'));
        $platformRaw = strtolower((string) (
            $rawResponse['platform']
            ?? $rawResponse['store']
            ?? $request->input('platform')
            ?? ''
        ));

        if (in_array($platformRaw, ['android', 'google'], true)) {
            $storeType = 'google';
        } elseif (in_array($platformRaw, ['ios', 'apple'], true)) {
            $storeType = 'apple';
        } elseif (!empty($rawResponse['purchaseToken']) || !empty($rawResponse['purchase_token'])) {
            $storeType = 'google';
        } else {
            return response()->json([
                'status' => false,
                'message' => 'Unable to determine platform (android/ios) from payment_response.',
            ], 422);
        }

        $productId = $rawResponse['productId']
            ?? $rawResponse['product_id']
            ?? $request->input('productId')
            ?? $request->input('product_id');

        $transactionId = $rawResponse['transactionId']
            ?? $rawResponse['transaction_id']
            ?? $rawResponse['id']
            ?? $rawResponse['orderId']
            ?? ('SUP-' . uniqid());

        $user = auth()->user();

        if ($storeType === 'google') {
            $purchaseToken = $rawResponse['purchaseToken'] ?? $rawResponse['purchase_token'] ?? null;
            if (empty($purchaseToken)) {
                return response()->json([
                    'status' => false,
                    'message' => 'purchaseToken is required in payment_response for Android.',
                ], 422);
            }

            $existing = VoluntarySupport::where('purchase_token', $purchaseToken)->first();
            if ($existing && $existing->user_id !== $user->id) {
                return response()->json([
                    'status' => false,
                    'message' => 'Purchase already linked to another account.',
                ], 403);
            }

            $google = app(GoogleIAPService::class);
            $googleData = null;
            try {
                if ($type === 'MONTHLY') {
                    $googleData = $google->getSubscription($purchaseToken);
                } elseif (!empty($productId)) {
                    $googleData = $google->getOneTimeProduct($productId, $purchaseToken);
                }
            } catch (\Throwable $e) {
                Log::warning('[SUPPORT_IAP] Google verification notice: ' . $e->getMessage());
            }

            $resolvedProductId = $googleData['product_id'] ?? $productId;
            $orderId = $googleData['order_id'] ?? $transactionId;
            $isAcknowledged = (bool) (
                $googleData['acknowledged']
                ?? $rawResponse['isAcknowledgedAndroid']
                ?? false
            );

            if (!$isAcknowledged && !empty($resolvedProductId)) {
                if ($type === 'MONTHLY') {
                    $google->acknowledgeSubscription($resolvedProductId, $purchaseToken);
                } else {
                    $google->acknowledgeProduct($resolvedProductId, $purchaseToken);
                }
            }

            $startsAt = $googleData['starts_at']
                ?? $googleData['purchase_time']
                ?? (!empty($rawResponse['transactionDate'])
                    ? Carbon::createFromTimestampMs((int) $rawResponse['transactionDate'])
                    : now());

            $expiresAt = $type === 'MONTHLY'
                ? ($googleData['expires_at'] ?? $startsAt->copy()->addMonth())
                : null;

            $autoRenew = $type === 'MONTHLY'
                ? (bool) ($googleData['auto_renew'] ?? $rawResponse['isAutoRenewing'] ?? $rawResponse['autoRenewingAndroid'] ?? true)
                : false;

            $storeData = [
                'purchase_token' => $purchaseToken,
                'is_acknowledged' => $isAcknowledged ? 1 : 0,
            ];
        } else {
            $originalTxId = $rawResponse['originalTransactionIdentifierIOS']
                ?? $rawResponse['originalTransactionId']
                ?? $rawResponse['original_transaction_id']
                ?? $transactionId;

            if (empty($originalTxId)) {
                return response()->json([
                    'status' => false,
                    'message' => 'transactionId is required in payment_response for iOS.',
                ], 422);
            }

            $existing = VoluntarySupport::where('original_transaction_id', $originalTxId)->first();
            if ($existing && $existing->user_id !== $user->id) {
                return response()->json([
                    'status' => false,
                    'message' => 'Purchase already linked to another account.',
                ], 403);
            }

            $appleData = null;
            try {
                $appleData = app(AppleIAPService::class)->getTransaction($transactionId);
            } catch (\Throwable $e) {
                Log::warning('[SUPPORT_IAP] Apple verification notice: ' . $e->getMessage());
            }

            $resolvedProductId = $appleData['product_id'] ?? $productId;
            $originalTxId = $appleData['original_transaction_id'] ?? $originalTxId;
            $orderId = $transactionId;

            $startsAt = $appleData['purchase_date']
                ?? (!empty($rawResponse['transactionDate'])
                    ? Carbon::createFromTimestampMs((int) $rawResponse['transactionDate'])
                    : now());

            $expiresAt = $type === 'MONTHLY'
                ? ($appleData['expires_date'] ?? $startsAt->copy()->addMonth())
                : null;

            $autoRenew = $type === 'MONTHLY'
                ? (bool) ($rawResponse['isAutoRenewing'] ?? true)
                : false;

            $storeData = [
                'original_transaction_id' => $originalTxId,
            ];
        }

        // Resolve support option / amount / currency
        $supportOption = null;
        if (!empty($resolvedProductId)) {
            $supportOption = SupportOption::where('google_product_id', $resolvedProductId)
                ->orWhere('apple_product_id', $resolvedProductId)
                ->first();
        }

        $amount = $supportOption?->amount ?? $request->input('amount');
        if ($amount === null && !empty($resolvedProductId) && preg_match('/(\d+(?:\.\d+)?)$/', (string) $resolvedProductId, $matches)) {
            $amount = (float) $matches[1];
        }
        $amount = (float) ($amount ?? 0);

        $currency = strtoupper((string) ($supportOption?->currency ?? $request->input('currency', 'CHF')));
        $planName = trim((string) ($request->input('plan_name') ?: ($supportOption?->label ?: ($resolvedProductId ?: 'Voluntary Support'))));

        DB::beginTransaction();
        try {
            $support = $this->grantVoluntarySupport(
                $user,
                $amount,
                $currency,
                $storeType,
                array_merge($storeData, [
                    'type' => $type,
                    'plan_name' => $planName,
                    'product_id' => $resolvedProductId,
                    'auto_renew' => $autoRenew,
                    'starts_at' => $startsAt,
                    'expires_at' => $expiresAt,
                ]),
                'ACTIVE'
            );

            $this->logTransaction(
                $user,
                $orderId,
                $storeType,
                $type === 'MONTHLY' ? 'support_monthly' : 'support_one_time',
                $amount,
                strtolower($currency),
                'completed',
                $planName,
                $orderId,
                null,
                $rawResponse
            );

            DB::commit();

            return response()->json([
                'status' => true,
                'data' => $support,
                'message' => 'Support confirmed successfully.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[SUPPORT_IAP] Failed to save voluntary support: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Failed to save voluntary support: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/api/support/payment-history",
     *     operationId="getSupportPaymentHistory",
     *     tags={"Voluntary Support"},
     *     summary="Get authenticated user's payment history",
     *     description="Returns all completed/recorded voluntary support (ONE_TIME and MONTHLY) and subscription payments for the authenticated user.",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="per_page",
     *         in="query",
     *         description="Items per page (default 20)",
     *         required=false,
     *         @OA\Schema(type="integer", default=20)
     *     ),
     *     @OA\Parameter(
     *         name="type",
     *         in="query",
     *         description="Optional filter: ONE_TIME, MONTHLY, or ALL",
     *         required=false,
     *         @OA\Schema(type="string", enum={"ALL", "ONE_TIME", "MONTHLY"})
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Payment history retrieved successfully."
     *     )
     * )
     */
    public function paymentHistory(Request $request)
    {
        $user = auth()->user();
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $typeFilter = strtoupper((string) $request->input('type', 'ALL'));

        $query = Transaction::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($typeFilter === 'ONE_TIME') {
            $query->whereIn('payment_type', ['one_time', 'support_one_time']);
        } elseif ($typeFilter === 'MONTHLY') {
            $query->whereIn('payment_type', ['subscription', 'support_monthly']);
        }

        $paginator = $query->paginate($perPage);

        $supportsByToken = VoluntarySupport::where('user_id', $user->id)
            ->get()
            ->keyBy('purchase_token');

        $paginator->through(function (Transaction $tx) use ($supportsByToken) {
            $purchaseResponse = is_array($tx->purchase_response) ? $tx->purchase_response : [];
            $token = $purchaseResponse['purchaseToken'] ?? $purchaseResponse['purchase_token'] ?? null;
            $support = $token ? $supportsByToken->get($token) : null;

            $isMonthly = in_array($tx->payment_type, ['subscription', 'support_monthly'], true)
                || ($support && $support->type === 'MONTHLY');

            return [
                'id' => $tx->id,
                'transaction_id' => $tx->transaction_id,
                'plan_name' => $support?->plan_name ?? $tx->description,
                'product_id' => $support?->product_id ?? ($purchaseResponse['productId'] ?? null),
                'type' => $isMonthly ? 'MONTHLY' : 'ONE_TIME',
                'payment_type' => $tx->payment_type,
                'store_type' => $tx->store_type,
                'amount' => (float) $tx->amount,
                'currency' => strtoupper((string) $tx->currency),
                'payment_status' => $tx->payment_status,
                'auto_renew' => $support ? (bool) $support->auto_renew : false,
                'expires_at' => $support?->expires_at?->toIso8601String(),
                'paid_at' => $tx->created_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'status' => true,
            'message' => 'Payment history retrieved successfully.',
            'data' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/support/recognition",
     *     operationId="getSupportRecognition",
     *     tags={"Voluntary Support"},
     *     summary="Get voluntary support recognition preferences",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Recognition preferences retrieved successfully."
     *     )
     * )
     */
    public function getRecognition()
    {
        $user = auth()->user();
        $recognition = UserSupportRecognition::firstOrCreate(
            ['user_id' => $user->id],
            ['visibility_mode' => 'PRIVATE', 'show_amount' => false, 'show_badge' => false]
        );

        return response()->json([
            'status' => true,
            'data' => $recognition,
            'message' => 'Recognition preferences retrieved successfully.',
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/support/recognition",
     *     operationId="updateSupportRecognition",
     *     tags={"Voluntary Support"},
     *     summary="Update voluntary support recognition preferences",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="visibility_mode", type="string", example="PRIVATE", enum={"PRIVATE", "SHOW_MY_PROFILE", "SHOW_ANONYMOUSLY"}),
     *             @OA\Property(property="show_amount", type="boolean", example=false),
     *             @OA\Property(property="show_badge", type="boolean", example=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Recognition preferences updated successfully."
     *     )
     * )
     */
    public function updateRecognition(Request $request)
    {
        $request->validate([
            'visibility_mode' => 'required|in:PRIVATE,SHOW_MY_PROFILE,SHOW_ANONYMOUSLY',
            'show_amount' => 'required|boolean',
            'show_badge' => 'required|boolean',
        ]);

        $user = auth()->user();
        $recognition = UserSupportRecognition::updateOrCreate(
            ['user_id' => $user->id],
            [
                'visibility_mode' => $request->visibility_mode,
                'show_amount' => $request->show_amount,
                'show_badge' => $request->show_badge,
            ]
        );

        return response()->json([
            'status' => true,
            'data' => $recognition,
            'message' => 'Recognition preferences updated successfully.',
        ]);
    }
}
