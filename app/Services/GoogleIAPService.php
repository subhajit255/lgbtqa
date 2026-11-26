<?php

namespace App\Services;

use Carbon\Carbon;
use Google\Client;
use Google\Service\AndroidPublisher;
use Google\Service\AndroidPublisher\SubscriptionPurchasesAcknowledgeRequest;
use Google\Service\AndroidPublisher\ProductPurchasesAcknowledgeRequest;
use Illuminate\Support\Facades\Log;

class GoogleIAPService
{
    private AndroidPublisher $api;
    private string $package;

    public function __construct()
    {
        $package = config('services.google_play.package_name');
        $credentials = config('services.google_play.credentials');

        if (empty($package)) {
            Log::warning('[GoogleIAPService] GOOGLE_PLAY_PACKAGE_NAME is not configured.');
        }

        $client = new Client();

        if (is_string($credentials) && file_exists($credentials)) {
            $client->setAuthConfig($credentials);
        } elseif (is_array($credentials)) {
            $client->setAuthConfig($credentials);
        } elseif (is_string($credentials) && ($json = json_decode($credentials, true))) {
            $client->setAuthConfig($json);
        } else {
            Log::warning('[GoogleIAPService] Google Play credentials file not found at: ' . (is_string($credentials) ? $credentials : 'unknown'));
        }

        $client->addScope(AndroidPublisher::ANDROIDPUBLISHER);

        $this->api = new AndroidPublisher($client);
        $this->package = (string) $package;
    }

    /**
     * Fetch subscription details from Google Play subscriptionsv2 API.
     *
     * @param string $token Purchase token from Google Play Billing
     * @return array
     * @throws \Exception
     */
    public function getSubscription(string $token): array
    {
        $sub = $this->api->purchases_subscriptionsv2->get($this->package, $token);
        $items = $sub->getLineItems();
        $item = $items[0] ?? null;

        if (!$item) {
            throw new \Exception('No line items in Google subscriptionsv2 response');
        }

        $expiryTime = $item->getExpiryTime();
        $startTime = $sub->getStartTime();

        return [
            'product_id'   => $item->getProductId(),
            'state'        => $sub->getSubscriptionState(),
            'starts_at'    => $startTime ? Carbon::parse($startTime) : now(),
            'expires_at'   => $expiryTime ? Carbon::parse($expiryTime) : null,
            'auto_renew'   => (bool) ($item->getAutoRenewingPlan()?->getAutoRenewEnabled() ?? false),
            'order_id'     => $sub->getLatestOrderId() ?: $token,
            'acknowledged' => $sub->getAcknowledgementState() === 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
        ];
    }

    /**
     * Acknowledge a subscription purchase.
     *
     * @param string $productId
     * @param string $token
     * @return void
     */
    public function acknowledgeSubscription(string $productId, string $token): void
    {
        $request = new SubscriptionPurchasesAcknowledgeRequest();
        $this->api->purchases_subscriptions->acknowledge(
            $this->package,
            $productId,
            $token,
            $request
        );
    }

    /**
     * Fetch one-time in-app product purchase (e.g., support or consumable add-on).
     *
     * @param string $productId
     * @param string $token
     * @return array
     */
    public function getOneTimeProduct(string $productId, string $token): array
    {
        $purchase = $this->api->purchases_products->get($this->package, $productId, $token);

        return [
            'product_id'           => $productId,
            'purchase_state'       => $purchase->getPurchaseState(), // 0 = Purchased, 1 = Canceled, 2 = Pending
            'consumption_state'    => $purchase->getConsumptionState(), // 0 = Yet to be consumed, 1 = Consumed
            'order_id'             => $purchase->getOrderId() ?: $token,
            'purchase_time'        => $purchase->getPurchaseTimeMillis() ? Carbon::createFromTimestampMs($purchase->getPurchaseTimeMillis()) : now(),
            'acknowledged'         => $purchase->getAcknowledgementState() == 1,
        ];
    }

    /**
     * Acknowledge a one-time product purchase.
     *
     * @param string $productId
     * @param string $token
     * @return void
     */
    public function acknowledgeProduct(string $productId, string $token): void
    {
        $request = new ProductPurchasesAcknowledgeRequest();
        $this->api->purchases_products->acknowledge(
            $this->package,
            $productId,
            $token,
            $request
        );
    }

    /**
     * Map Google subscription state to application status enum.
     * null indicates purchase is not in an active/paid state.
     *
     * @param string $state
     * @return string|null
     */
    public static function mapStatus(string $state): ?string
    {
        return match ($state) {
            'SUBSCRIPTION_STATE_ACTIVE'          => 'ACTIVE',
            'SUBSCRIPTION_STATE_CANCELED'        => 'CANCELLED', // Still valid until expires_at
            'SUBSCRIPTION_STATE_IN_GRACE_PERIOD' => 'GRACE_PERIOD',
            'SUBSCRIPTION_STATE_ON_HOLD',
            'SUBSCRIPTION_STATE_PAUSED'          => 'PAUSED',
            'SUBSCRIPTION_STATE_EXPIRED'         => 'EXPIRED',
            default                              => null, // SUBSCRIPTION_STATE_PENDING, SUBSCRIPTION_STATE_UNSPECIFIED
        };
    }
}
