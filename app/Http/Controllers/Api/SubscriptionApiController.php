<?php

namespace App\Http\Controllers\Api;

use \App\Models\SupportOption;
use \App\Models\Transaction;
use \App\Models\VoluntarySupport;
use \Illuminate\Support\Facades\DB;
use \Illuminate\Support\Str;
use App\Http\Controllers\BaseController;
use App\Http\Resources\Api\SubscriptionCollection;
use App\Http\Resources\Api\User\ProfileResource;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Http\Request;

use App\Traits\PaymentCoreTrait;

class SubscriptionApiController extends BaseController
{
    use PaymentCoreTrait;

    /**
     * @OA\Get(
     *     path="/api/subscription/plans",
     *     operationId="getPlans",
     *     tags={"Subscriptions"},
     *     summary="Get all active subscription plans",
     *     description="Returns all active paid subscription plans formatted for the mobile frontend. The free plan is maintained internally and excluded from this response.",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="List of available subscription plans",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="status", type="boolean", example=true),
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="id", type="string", example="essential_monthly", description="Plan slug identifier"),
     *                     @OA\Property(property="plan_id", type="integer", example=2, description="Plan numeric ID to pass to verify API"),
     *                     @OA\Property(property="plan_uuid", type="string", example="d2318a4f-4fef-4c48-9827-063212a4eede", description="Plan UUID"),
     *                     @OA\Property(property="isFree", type="boolean", example=false),
     *                     @OA\Property(property="productId", type="string", example="pm_essential_monthly"),
     *                     @OA\Property(property="title", type="string", example="PM Essential"),
     *                     @OA\Property(property="subtitle", type="string", example="Billed monthly"),
     *                     @OA\Property(property="billingCycle", type="string", example="monthly"),
     *                     @OA\Property(property="badge", type="string", nullable=true, example="Most Popular"),
     *                     @OA\Property(
     *                         property="features",
     *                         type="array",
     *                         @OA\Items(type="string", example="Ad-free experience")
     *                     ),
     *                     @OA\Property(property="sortOrder", type="integer", example=2),
     *                     @OA\Property(property="price", type="number", format="float", example=4.90),
     *                     @OA\Property(property="currency", type="string", example="chf")
     *                 )
     *             )
     *         )
     *     )
     * )
     */
    public function getPlans()
    {
        // Free plan is maintained internally and should not show in the plan response
        $plans = Plan::where('is_active', 1)
            ->where('price', '>', 0)
            ->where('name', '!=', 'PM Free')
            ->orderBy('id', 'asc')
            ->get();

        $formattedPlans = $plans->map(function ($plan, $index) {
            $productId = $plan->google_product_id ?? $plan->apple_product_id;

            // Determine slug ID e.g. essential_monthly, plus_monthly, premium_monthly
            $id = $productId ? str_replace('pm_', '', $productId) : 'plan_' . $plan->id;

            // Determine title
            $title = match ($productId) {
                'pm_essential_monthly' => 'PM Essential',
                'pm_plus_monthly'      => 'PM Plus',
                'pm_premium_monthly'   => 'PM Premium',
                default                => $plan->name,
            };

            // Determine badge
            $badge = match ($productId) {
                'pm_plus_monthly'    => 'Most Popular',
                'pm_premium_monthly' => 'Best Value',
                default              => null,
            };

            // Determine sortOrder (2, 3, 4)
            $sortOrder = match ($productId) {
                'pm_essential_monthly' => 2,
                'pm_plus_monthly'      => 3,
                'pm_premium_monthly'   => 4,
                default                => $index + 2,
            };

            // Parse features ensuring it is always a clean array of strings
            $features = $plan->features;
            if (is_string($features)) {
                $decoded = json_decode($features, true);
                $features = is_array($decoded) ? $decoded : [$features];
            } elseif (!is_array($features)) {
                $features = [];
            }

            return [
                'id'           => $id,
                'plan_id'      => $plan->id,
                'plan_uuid'    => $plan->uuid,
                'isFree'       => false,
                'productId'    => $productId,
                'title'        => $title,
                'subtitle'     => 'Billed ' . strtolower($plan->billing_cycle ?? 'monthly'),
                'billingCycle' => strtolower($plan->billing_cycle ?? 'monthly'),
                'badge'        => $badge,
                'features'     => array_values($features),
                'sortOrder'    => $sortOrder,
                'price'        => (float) $plan->price,
                'currency'     => strtolower($plan->currency ?? 'chf'),
            ];
        })->sortBy('sortOrder')->values();

        return response()->json([
            'success' => true,
            'status'  => true,
            'data'    => $formattedPlans,
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/subscription/add-ons",
     *     operationId="getAddOns",
     *     tags={"Subscriptions"},
     *     summary="Get all one-time add-ons",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function getAddOns()
    {
        $addons = SupportOption::where('type', 'add_on')->get();
        return response()->json([
            'status' => true,
            'data' => $addons
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/subscription/status",
     *     operationId="getSubscriptionStatus",
     *     tags={"Subscriptions"},
     *     summary="Get current user subscription status",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function status(Request $request)
    {
        $user = auth()->user();
        $subscription = $user->activeSubscription()->with('plan')->first();

        return $this->responseJson(true, 200, 'Subscription status fetched successfully', [
            'has_active_subscription' => $subscription ? true : false,
            'subscription' => $subscription
        ]);
    }
    /**
     * @OA\Get(
     *     path="/api/subscription/my-current-subscription",
     *     operationId="myCurrentSubscription",
     *     tags={"Subscriptions"},
     *     summary="Get current active subscription details",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function myCurrentSubscription(Request $request)
    {
        try {
            $subscription = UserSubscription::where(['user_id' => auth()->user()->id, 'status' => 'ACTIVE'])->latest()->first();
            return $this->responseJson(true, 200, 'Subscription fetched successfully', $subscription ? new SubscriptionCollection($subscription) : null);
        } catch (\Exception $e) {
            logger($e->getMessage() . '--' . $e->getLine() . '--' . $e->getFile());
            return $this->responseJson(false, 500, 'Something went wrong', []);
        }
    }

    /**
     * @OA\Post(
     *     path="/api/subscription/checkout",
     *     operationId="processCheckout",
     *     tags={"Subscriptions"},
     *     summary="Process a subscription or one-time payment API-based checkout",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="plan_uuid", type="string", example="uuid-of-plan", description="Required if support_option_uuid is not provided"),
     *             @OA\Property(property="support_option_uuid", type="string", example="uuid-of-support-option", description="Required if plan_uuid is not provided (for one-time add-ons)"),
     *             @OA\Property(property="payment_method_id", type="string", example="pm_1234567890", description="Required for paid plans and add-ons"),
     *             @OA\Property(property="idempotency_key", type="string", example="optional-uuid-here", description="Optional key to strictly guarantee idempotency and prevent double-charging")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function checkout(Request $request)
    {
        $request->validate([
            'plan_uuid' => 'required_without:support_option_uuid|exists:plans,uuid',
            'support_option_uuid' => 'required_without:plan_uuid|exists:support_options,uuid',
            'payment_method_id' => 'nullable|string',
            'idempotency_key' => 'nullable|string'
        ]);

        $plan = null;
        $supportOption = null;
        $price = 0;
        $currency = 'usd';
        $name = '';
        $isOneTime = false;

        if ($request->plan_uuid) {
            $plan = Plan::where('uuid', $request->plan_uuid)->firstOrFail();
            $price = $plan->price;
            $currency = $plan->currency ?? 'usd';
            $name = $plan->name;
            $isOneTime = $plan->billing_cycle === 'ONE_TIME';
        } else {
            $supportOption = SupportOption::where('uuid', $request->support_option_uuid)->firstOrFail();
            $price = $supportOption->amount;
            $currency = $supportOption->currency ?? 'usd';
            $name = $supportOption->label ?? $supportOption->type;
            $isOneTime = true; // Add-ons are always one-time
        }

        $user = auth()->user();

        // Direct purchase for amount 0
        if ($price == 0) {
            if ($plan) {
                $subscription = $this->grantSubscription(
                    $user,
                    $plan,
                    'stripe', // Defaulting legacy free flows to stripe/internal
                    [],
                    'ACTIVE',
                    now(),
                    $isOneTime ? null : ($plan->billing_cycle === 'MONTHLY' ? now()->addMonth() : null)
                );

                $this->logTransaction(
                    $user,
                    $subscription->id,
                    'stripe',
                    'free',
                    0,
                    $currency,
                    'completed',
                    'Free plan activation: ' . $name
                );

                return $this->responseJson(true, 200, 'Plan activated successfully.', [
                    'subscription' => $subscription
                ]);
            } else {
                $support = $this->grantVoluntarySupport(
                    $user,
                    0,
                    $currency,
                    'stripe',
                    [],
                    'ACTIVE'
                );

                $this->logTransaction(
                    $user,
                    $support->id,
                    'stripe',
                    'free',
                    0,
                    $currency,
                    'completed',
                    'Free add-on activation: ' . $name
                );

                return $this->responseJson(true, 200, 'Add-on activated successfully.', [
                    'support' => $support
                ]);
            }
        }

        if (!$request->payment_method_id) {
            return $this->responseJson(false, 400, 'Payment method is required for paid purchases.', []);
        }

        return $this->responseJson(false, 400, 'Paid purchases must use Apple or Google In-App Purchase.', []);
    }

    /**
     * @OA\Post(
     *     path="/api/subscription/payment-complete",
     *     operationId="paymentComplete",
     *     tags={"Subscriptions"},
     *     summary="Verify and complete a pending payment",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"transaction_id", "status"},
     *             @OA\Property(property="transaction_id", type="string", example="pi_1234567890"),
     *             @OA\Property(property="status", type="integer", example=1, description="1 for success, 2/3 for failure")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function paymentComplete(Request $request)
    {
        $request->validate([
            'transaction_id' => 'required|string|exists:transactions,transaction_id',
            'status' => 'required|in:1,2,3',
        ]);

        DB::beginTransaction();

        try {
            $transaction = Transaction::where('transaction_id', $request->transaction_id)->first();
            if (!$transaction) {
                return $this->responseJson(false, 404, 'Transaction not found.', []);
            }

            DB::rollBack();
            return $this->responseJson(false, 400, 'External payment completion is no longer supported. Please use Apple or Google In-App Purchase.', []);
        } catch (\Exception $e) {
            DB::rollBack();
            logger('Payment completion error: ' . $e->getMessage() . ' -- Line: ' . $e->getLine() . ' -- File: ' . $e->getFile());

            return $this->responseJson(false, 500, 'Something went wrong while processing the payment.', []);
        }
    }

    /**
     * @OA\Post(
     *     path="/api/subscription/advanced-search",
     *     operationId="advancedSearch",
     *     tags={"Subscriptions"},
     *     summary="Advanced Discovery Search for Premium Users",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="preferred_communication",
     *         in="query",
     *         description="Filter by preferred communication style (comma-separated for multiple)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="sleep_rhythm",
     *         in="query",
     *         description="Filter by sleep rhythm (comma-separated for multiple)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="values",
     *         in="query",
     *         description="Filter by personal values/hobbies (comma-separated for multiple)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="kids_future",
     *         in="query",
     *         description="Filter by kids future preference (comma-separated for multiple)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="pets_future",
     *         in="query",
     *         description="Filter by pets future preference (comma-separated for multiple)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="relationship_status",
     *         in="query",
     *         description="Filter by relationship status (comma-separated for multiple)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="per_page",
     *         in="query",
     *         description="Number of results per page (default: 10)",
     *         required=false,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         description="The page number to retrieve",
     *         required=false,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Forbidden - Premium subscription required"
     *     )
     * )
     */
    public function advancedSearch(Request $request)
    {
        $user = auth()->user();

        if (!$user->isPremium()) {
            return $this->responseJson(false, 403, 'Premium subscription required to use advanced filters.', []);
        }

        $query = User::where('id', '!=', $user->id)
            ->where('user_type', 3)
            ->where('is_active', 1)
            ->where('is_blocked', 0);

        // Apply Premium Filters
        $this->applyPremiumFilter($query, $request->input('preferred_communication'), 'preferred_communication');
        $this->applyPremiumFilter($query, $request->input('sleep_rhythm'), 'sleep_rhythm');
        $this->applyHobbyFilter($query, $request->input('values'), 'Values');
        $this->applyPremiumFilter($query, $request->input('kids_future'), 'kids_future');
        $this->applyPremiumFilter($query, $request->input('pets_future'), 'pets_future');
        $this->applyPremiumFilter($query, $request->input('relationship_status'), 'relationship_status');

        $perPage = $request->input('per_page', 10);
        $usersPaginator = $query->with(['profile', 'kycVerification', 'hobbies'])->latest()->paginate($perPage);

        return $this->responseJson(true, 200, 'Advanced search results retrieved successfully', [
            'users' => ProfileResource::collection($usersPaginator->items()),
            'pagination' => [
                'total' => $usersPaginator->total(),
                'count' => $usersPaginator->count(),
                'per_page' => $usersPaginator->perPage(),
                'current_page' => $usersPaginator->currentPage(),
                'total_pages' => $usersPaginator->lastPage(),
            ]
        ]);
    }

    private function applyPremiumFilter($query, $input, $column)
    {
        if (!is_null($input) && $input !== '') {
            $list = is_string($input) ? array_map('trim', explode(',', $input)) : (is_array($input) ? $input : [$input]);
            $list = array_filter($list, fn($v) => $v !== '');
            if (!empty($list)) {
                $query->whereHas('profile', function ($q) use ($column, $list) {
                    $q->whereIn($column, $list);
                });
            }
        }
    }

    private function applyHobbyFilter($query, $input, $hobbyTitle)
    {
        if (!is_null($input) && $input !== '') {
            $list = is_string($input) ? array_map('trim', explode(',', $input)) : (is_array($input) ? $input : [$input]);
            $list = array_filter($list, fn($v) => $v !== '');
            if (!empty($list)) {
                $query->whereHas('hobbies', function ($q) use ($list, $hobbyTitle) {
                    $q->whereIn('name', $list)
                        ->whereHas('hobby', function ($hq) use ($hobbyTitle) {
                            $hq->where('title', $hobbyTitle);
                        });
                });
            }
        }
    }
}
