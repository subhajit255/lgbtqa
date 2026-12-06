<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class GoogleIAPService
{
    private mixed $api = null;
    private string $package = '';

    public function __construct()
    {
        $package = config('services.google_play.package_name');
        $credentials = config('services.google_play.credentials');

        $this->package = (string) $package;

        if (empty($package)) {
            Log::warning('[GoogleIAPService] GOOGLE_PLAY_PACKAGE_NAME is not configured.');
        }

        if (!class_exists(\Google\Client::class)) {
            Log::warning('[GoogleIAPService] Google API client library is not installed.');
            return;
        }

        try {
            $client = new \Google\Client();

            if (is_string($credentials) && file_exists($credentials)) {
                $client->setAuthConfig($credentials);
            } elseif (is_array($credentials)) {
                $client->setAuthConfig($credentials);
            } elseif (is_string($credentials) && ($json = json_decode($credentials, true))) {
                $client->setAuthConfig($json);
            } else {
                Log::warning('[GoogleIAPService] Google Play credentials are missing or invalid.');
                return;
            }

            if (!class_exists(\Google\Service\AndroidPublisher::class)) {
                Log::warning('[GoogleIAPService] Android Publisher service class is unavailable.');
                return;
            }

            $client->addScope(\Google\Service\AndroidPublisher::ANDROIDPUBLISHER);

            $this->api = new \Google\Service\AndroidPublisher($client);
        } catch (\Throwable $e) {
            Log::error('[GoogleIAPService] Client initialization failed.', [
                'error' => $e->getMessage(),
            ]);

            $this->api = null;
        }
    }

    /**
     * Fetch authoritative subscription details from Google Play.
     */
    public function getSubscription(string $token): array
    {
        if (!$this->api) {
            throw new \RuntimeException(
                'Google Play API client is not configured or installed.'
            );
        }

        if (empty($this->package)) {
            throw new \RuntimeException(
                'Google Play package name is not configured.'
            );
        }

        if (empty($token)) {
            throw new \InvalidArgumentException('Purchase token is required.');
        }

        // Google Play Developer API: subscriptionsv2.get
        $sub = $this->api->purchases_subscriptionsv2->get(
            $this->package,
            $token
        );

        $items = $sub->getLineItems() ?? [];
        $item = $items[0] ?? null;

        if (!$item) {
            throw new \RuntimeException(
                'No line items found in Google Play subscription response.'
            );
        }

        $expiryTime = $item->getExpiryTime();
        $startTime = $sub->getStartTime();

        $autoRenewingPlan = $item->getAutoRenewingPlan();

        return [
            'product_id' => $item->getProductId(),

            'state' => $sub->getSubscriptionState(),

            'starts_at' => $startTime
                ? Carbon::parse($startTime)
                : null,

            'expires_at' => $expiryTime
                ? Carbon::parse($expiryTime)
                : null,

            'auto_renew' => (bool) (
                $autoRenewingPlan?->getAutoRenewEnabled() ?? false
            ),

            // Never use purchase token as a renewal transaction ID.
            'order_id' => $item->getLatestSuccessfulOrderId() ?: null,

            'acknowledged' =>
            $sub->getAcknowledgementState()
                === 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
        ];
    }

    /**
     * Acknowledge a subscription purchase.
     */
    public function acknowledgeSubscription(string $productId, string $token): void
    {
        if (!$this->api) {
            return;
        }

        if (class_exists(
            \Google\Service\AndroidPublisher\SubscriptionPurchasesAcknowledgeRequest::class
        )) {
            try {
                $request = new \Google\Service\AndroidPublisher\SubscriptionPurchasesAcknowledgeRequest();

                $this->api->purchases_subscriptions->acknowledge(
                    $this->package,
                    $productId,
                    $token,
                    $request
                );
            } catch (\Throwable $e) {
                Log::warning('[GoogleIAPService] Subscription acknowledgement failed.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Fetch one-time in-app product purchase.
     */
    public function getOneTimeProduct(string $productId, string $token): array
    {
        if (!$this->api) {
            throw new \RuntimeException(
                'Google Play API client is not configured or installed.'
            );
        }

        $purchase = $this->api->purchases_products->get(
            $this->package,
            $productId,
            $token
        );

        return [
            'product_id' => $productId,

            'purchase_state' => $purchase->getPurchaseState(),

            'consumption_state' => $purchase->getConsumptionState(),

            'order_id' => $purchase->getOrderId() ?: $token,

            'purchase_time' => $purchase->getPurchaseTimeMillis()
                ? Carbon::createFromTimestampMs(
                    $purchase->getPurchaseTimeMillis()
                )
                : now(),

            'acknowledged' => $purchase->getAcknowledgementState() == 1,
        ];
    }

    /**
     * Acknowledge a one-time product purchase.
     */
    public function acknowledgeProduct(string $productId, string $token): void
    {
        if (!$this->api) {
            return;
        }

        if (class_exists(
            \Google\Service\AndroidPublisher\ProductPurchasesAcknowledgeRequest::class
        )) {
            try {
                $request = new \Google\Service\AndroidPublisher\ProductPurchasesAcknowledgeRequest();

                $this->api->purchases_products->acknowledge(
                    $this->package,
                    $productId,
                    $token,
                    $request
                );
            } catch (\Throwable $e) {
                Log::warning('[GoogleIAPService] Product acknowledgement failed.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Map Google subscription state to application status enum.
     */
    public static function mapStatus(string $state): ?string
    {
        return match ($state) {
            'SUBSCRIPTION_STATE_ACTIVE' =>
            'ACTIVE',

            'SUBSCRIPTION_STATE_CANCELED' =>
            'CANCELLED',

            'SUBSCRIPTION_STATE_IN_GRACE_PERIOD' =>
            'GRACE_PERIOD',

            'SUBSCRIPTION_STATE_ON_HOLD',
            'SUBSCRIPTION_STATE_PAUSED' =>
            'PAUSED',

            'SUBSCRIPTION_STATE_EXPIRED' =>
            'EXPIRED',

            default => null,
        };
    }
}
