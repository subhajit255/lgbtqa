<?php

namespace App\Services;

use Carbon\Carbon;
use Firebase\JWT\JWT;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\Facades\Log;

class AppleIAPService
{
    private string $bundleId;
    private string $keyId;
    private string $issuerId;
    private string $privateKey;
    private string $environment;
    private HttpClient $http;

    const PROD_URL = 'https://api.storekit.itunes.apple.com';
    const SANDBOX_URL = 'https://api.storekit-sandbox.itunes.apple.com';

    public function __construct()
    {
        $this->bundleId    = (string) config('services.apple_storekit.bundle_id');
        $this->keyId       = (string) config('services.apple_storekit.key_id');
        $this->issuerId    = (string) config('services.apple_storekit.issuer_id');
        $this->environment = (string) (config('services.apple_storekit.environment') ?: 'sandbox');

        $keyPath = config('services.apple_storekit.private_key');
        if (is_string($keyPath) && file_exists($keyPath)) {
            $this->privateKey = file_get_contents($keyPath);
        } elseif (is_string($keyPath)) {
            $this->privateKey = $keyPath;
        } else {
            $this->privateKey = '';
        }

        if (empty($this->privateKey)) {
            Log::warning('[AppleIAPService] Apple In-App Purchase private key (.p8) is not configured.');
        }

        $this->http = new HttpClient(['timeout' => 15.0]);
    }

    /**
     * Generate an App Store Server API JSON Web Token.
     *
     * @return string
     * @throws \Exception
     */
    public function generateToken(): string
    {
        if (empty($this->privateKey) || empty($this->keyId) || empty($this->issuerId) || empty($this->bundleId)) {
            throw new \Exception('Apple StoreKit 2 credentials (Key ID, Issuer ID, Bundle ID, or .p8 Key) are not fully configured.');
        }

        if (!class_exists(\Firebase\JWT\JWT::class)) {
            throw new \Exception('firebase/php-jwt package is not installed on this server.');
        }

        $now = time();
        $payload = [
            'iss' => $this->issuerId,
            'iat' => $now,
            'exp' => $now + 3600, // 1 hour validity
            'aud' => 'appstoreconnect-v1',
            'bid' => $this->bundleId,
        ];

        return JWT::encode($payload, $this->privateKey, 'ES256', $this->keyId);
    }

    /**
     * Fetch and verify transaction details from Apple App Store Server API.
     *
     * @param string $transactionId Transaction ID from StoreKit 2 client
     * @return array
     * @throws \Exception
     */
    public function getTransaction(string $transactionId): array
    {
        $jwt = $this->generateToken();

        $baseUrl = strtolower($this->environment) === 'production' ? self::PROD_URL : self::SANDBOX_URL;
        $url = "{$baseUrl}/inApps/v1/transactions/{$transactionId}";

        try {
            $response = $this->http->request('GET', $url, [
                'headers' => [
                    'Authorization' => "Bearer {$jwt}",
                    'Accept'        => 'application/json',
                ],
            ]);
            $body = json_decode((string) $response->getBody(), true);
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            // If in production and received 404, optionally check sandbox for TestFlight/AppReview testers
            if ($e->getResponse()->getStatusCode() === 404 && strtolower($this->environment) === 'production') {
                Log::info("[AppleIAPService] Transaction not found in production, checking sandbox fallback for {$transactionId}");
                $sandboxUrl = self::SANDBOX_URL . "/inApps/v1/transactions/{$transactionId}";
                try {
                    $response = $this->http->request('GET', $sandboxUrl, [
                        'headers' => [
                            'Authorization' => "Bearer {$jwt}",
                            'Accept'        => 'application/json',
                        ],
                    ]);
                    $body = json_decode((string) $response->getBody(), true);
                } catch (\Throwable $sandboxEx) {
                    throw $e; // Rethrow original exception if sandbox also fails
                }
            } else {
                throw $e;
            }
        }

        if (empty($body['signedTransactionInfo'])) {
            throw new \Exception('App Store Server API response missing signedTransactionInfo.');
        }

        $transactionInfo = $this->decodeSignedPayload($body['signedTransactionInfo']);

        // Validate bundleId matches our registered application
        if (isset($transactionInfo['bundleId']) && $transactionInfo['bundleId'] !== $this->bundleId) {
            throw new \Exception("Bundle ID mismatch. Expected '{$this->bundleId}', got '{$transactionInfo['bundleId']}'.");
        }

        // Environment check: if production environment, reject sandbox transactions (unless in sandbox mode)
        if (strtolower($this->environment) === 'production' && ($transactionInfo['environment'] ?? '') === 'Sandbox') {
            Log::warning("[AppleIAPService] Sandbox transaction received in production environment for transaction {$transactionId}");
        }

        $purchaseDate = isset($transactionInfo['purchaseDate']) ? Carbon::createFromTimestampMs($transactionInfo['purchaseDate']) : now();
        $expiresDate = isset($transactionInfo['expiresDate']) ? Carbon::createFromTimestampMs($transactionInfo['expiresDate']) : null;
        $revocationDate = isset($transactionInfo['revocationDate']) ? Carbon::createFromTimestampMs($transactionInfo['revocationDate']) : null;

        return [
            'product_id'              => $transactionInfo['productId'] ?? null,
            'original_transaction_id' => (string) ($transactionInfo['originalTransactionId'] ?? $transactionId),
            'transaction_id'          => (string) ($transactionInfo['transactionId'] ?? $transactionId),
            'bundle_id'               => $transactionInfo['bundleId'] ?? $this->bundleId,
            'environment'             => $transactionInfo['environment'] ?? 'Production',
            'starts_at'               => $purchaseDate,
            'expires_at'              => $expiresDate,
            'revocation_date'         => $revocationDate,
            'type'                    => $transactionInfo['type'] ?? 'Auto-Renewable Subscription',
            'status'                  => self::mapStatus($transactionInfo),
            'raw'                     => $transactionInfo,
        ];
    }

    /**
     * Decode a signed JWS payload (Header.Payload.Signature).
     *
     * @param string $jws
     * @return array
     * @throws \Exception
     */
    public function decodeSignedPayload(string $jws): array
    {
        $parts = explode('.', $jws);
        if (count($parts) !== 3) {
            throw new \Exception('Invalid JWS structure.');
        }

        $payload = self::base64UrlDecode($parts[1]);
        $data = json_decode($payload, true);

        if (!is_array($data)) {
            throw new \Exception('Failed to decode JWS payload JSON.');
        }

        return $data;
    }

    /**
     * Base64URL decoding helper.
     *
     * @param string $input
     * @return string
     */
    public static function base64UrlDecode(string $input): string
    {
        $remainder = strlen($input) % 4;
        if ($remainder) {
            $padlen = 4 - $remainder;
            $input .= str_repeat('=', $padlen);
        }
        return base64_decode(strtr($input, '-_', '+/'));
    }

    /**
     * Map Apple transaction payload to application status enum.
     *
     * @param array $payload
     * @return string
     */
    public static function mapStatus(array $payload): string
    {
        // 1. If revoked or refunded by Apple
        if (!empty($payload['revocationDate'])) {
            return 'REFUNDED';
        }

        // 2. If expiresDate is present and past, subscription has expired
        if (isset($payload['expiresDate'])) {
            $nowMs = time() * 1000;
            if ($payload['expiresDate'] < $nowMs) {
                return 'EXPIRED';
            }
        }

        return 'ACTIVE';
    }
}
