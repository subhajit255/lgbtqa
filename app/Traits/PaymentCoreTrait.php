<?php

namespace App\Traits;

use App\Models\Plan;
use App\Models\SupportOption;
use App\Models\Transaction;
use App\Models\UserSubscription;
use App\Models\VoluntarySupport;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait PaymentCoreTrait
{
    /**
     * Grant a subscription to a user.
     * 
     * @param \App\Models\User $user
     * @param \App\Models\Plan $plan
     * @param string $storeType 'stripe', 'apple', or 'google'
     * @param array $storeData Additional data (e.g., stripe_subscription_id, original_transaction_id)
     * @param string $status
     * @param Carbon|null $startsAt
     * @param Carbon|null $expiresAt
     * @return \App\Models\UserSubscription
     */
    public function grantSubscription($user, $plan, $storeType, $storeData, $status, $startsAt, $expiresAt)
    {
        $subscriptionData = array_merge([
            'user_id'    => $user->id,
            'plan_id'    => $plan->id,
            'store_type' => $storeType,
            'status'     => $status,
            'starts_at'  => $startsAt,
            'expires_at' => $expiresAt,
            'auto_renew' => true,
        ], $storeData);

        $key = null;
        if (!empty($storeData['purchase_token'])) {
            $key = ['purchase_token' => $storeData['purchase_token']];
        } elseif (!empty($storeData['original_transaction_id'])) {
            $key = ['original_transaction_id' => $storeData['original_transaction_id']];
        } elseif (!empty($storeData['stripe_subscription_id'])) {
            $key = ['stripe_subscription_id' => $storeData['stripe_subscription_id']];
        }

        $subscription = $key
            ? UserSubscription::updateOrCreate($key, $subscriptionData)
            : UserSubscription::create($subscriptionData);

        // One paid membership per account: Cancel any other active subscriptions for this user
        if (in_array($status, ['ACTIVE', 'trialing'])) {
            UserSubscription::where('user_id', $user->id)
                ->where('status', 'ACTIVE')
                ->where('id', '!=', $subscription->id)
                ->update(['status' => 'CANCELLED']);
        }

        return $subscription;
    }

    /**
     * Grant a voluntary support or consumable add-on to a user.
     *
     * @param \App\Models\User $user
     * @param float $amount
     * @param string $currency
     * @param string $storeType
     * @param array $storeData
     * @param string $status
     * @return \App\Models\VoluntarySupport
     */
    public function grantVoluntarySupport($user, $amount, $currency, $storeType, $storeData, $status)
    {
        $supportData = array_merge([
            'user_id'    => $user->id,
            'type'       => 'ONE_TIME',
            'amount'     => $amount,
            'currency'   => strtolower($currency),
            'store_type' => $storeType,
            'status'     => $status,
        ], $storeData);

        $key = null;
        if (!empty($storeData['purchase_token'])) {
            $key = ['purchase_token' => $storeData['purchase_token']];
        } elseif (!empty($storeData['original_transaction_id'])) {
            $key = ['original_transaction_id' => $storeData['original_transaction_id']];
        } elseif (!empty($storeData['stripe_payment_intent_id'])) {
            $key = ['stripe_payment_intent_id' => $storeData['stripe_payment_intent_id']];
        }

        return $key
            ? VoluntarySupport::updateOrCreate($key, $supportData)
            : VoluntarySupport::create($supportData);
    }

    /**
     * Log a transaction for a purchase.
     *
     * @param \App\Models\User $user
     * @param string|int $transactionId The reference ID (subscription ID, payment intent, etc.)
     * @param string $storeType
     * @param string $paymentType 'subscription', 'one_time', 'free'
     * @param float $amount
     * @param string $currency
     * @param string $paymentStatus 'completed', 'pending', 'failed'
     * @param string $description
     * @param string|null $idempotencyKey
     * @param string|null $paymentMethodId
     * @return \App\Models\Transaction
     */
    public function logTransaction($user, $transactionId, $storeType, $paymentType, $amount, $currency, $paymentStatus, $description, $idempotencyKey = null, $paymentMethodId = null, $purchaseResponse = null)
    {
        $key = $idempotencyKey ?? (string) $transactionId;

        $payload = [
            'user_id'           => $user->id,
            'transaction_id'    => $transactionId,
            'store_type'        => $storeType,
            'payment_type'      => $paymentType,
            'payment_method_id' => $paymentMethodId,
            'amount'            => $amount,
            'currency'          => strtolower($currency),
            'payment_status'    => $paymentStatus,
            'description'       => $description,
        ];

        if ($purchaseResponse !== null) {
            $payload['purchase_response'] = $purchaseResponse;
            $payload['payment_response']  = $purchaseResponse;
            if (empty($payload['payment_details'])) {
                $payload['payment_details'] = is_array($purchaseResponse) ? json_encode($purchaseResponse) : $purchaseResponse;
            }
        }

        $tx = Transaction::firstOrCreate(
            ['idempotency_key' => $key],
            $payload
        );

        if ($purchaseResponse !== null) {
            $updates = [];
            if (empty($tx->purchase_response)) {
                $updates['purchase_response'] = $purchaseResponse;
            }
            if (empty($tx->payment_response)) {
                $updates['payment_response'] = $purchaseResponse;
            }
            if (!empty($updates)) {
                try {
                    $tx->update($updates);
                } catch (\Throwable $e) {}
            }
        }

        return $tx;
    }
}
