<?php

namespace App\Traits;

use App\Models\PushNotificationQueue;
use App\Models\User;
use Google\Client as Google_Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

trait PushNotificationTrait
{
    public function addPushNotificationToAllUser($title, $body, $type = null)
    {
        $dataToStore = [];
        $allCustomers = User::where(['user_type' => 3, 'is_active' => 1])
            ->whereNotNull('fcm_token')
            ->where('fcm_token', '!=', '')
            ->get();

        foreach ($allCustomers as $customer) {
            if (!empty($customer->pause_notifications)) {
                continue;
            }
            $dataToStore[] = [
                'fcm_token' => $customer->fcm_token,
                'title' => $title,
                'body' => $body,
                'type' => $type,
            ];
        }

        if (!empty($dataToStore)) {
            PushNotificationQueue::insert($dataToStore);
        }

        return true;
    }

    protected function getFirebaseCredentialsPath(): ?string
    {
        $configured = config('services.firebase.credentials');
        if (is_string($configured) && file_exists($configured)) {
            return $configured;
        }

        $legacy = config_path('google-services.json');
        if (file_exists($legacy)) {
            return $legacy;
        }

        return null;
    }

    protected function getFirebaseProjectId(): ?string
    {
        $projectId = config('services.firebase.project_id');
        if (!empty($projectId)) {
            return (string) $projectId;
        }

        $path = $this->getFirebaseCredentialsPath();
        if ($path && ($json = json_decode((string) file_get_contents($path), true))) {
            return $json['project_id'] ?? null;
        }

        return null;
    }

    public function getAccessToken(): ?string
    {
        $credentialsFilePath = $this->getFirebaseCredentialsPath();
        if (!$credentialsFilePath) {
            Log::warning('[FCM] Firebase service account JSON not found.');
            return null;
        }

        if (!class_exists(Google_Client::class)) {
            Log::warning('[FCM] Google\\Client class is not installed.');
            return null;
        }

        try {
            return Cache::remember('fcm_oauth_access_token', 3000, function () use ($credentialsFilePath) {
                $client = new Google_Client();
                $client->setAuthConfig($credentialsFilePath);
                $client->addScope('https://www.googleapis.com/auth/firebase.messaging');
                $token = $client->fetchAccessTokenWithAssertion();

                return $token['access_token'] ?? null;
            });
        } catch (\Throwable $e) {
            Log::error('[FCM] Failed to fetch Firebase access token.', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function sendPushNotification($userId = null, $title = '', $body = '', $type = null, array $extraData = [])
    {
        $user = !empty($userId) ? User::find($userId) : auth()->user();
        if (!$user || !empty($user->pause_notifications) || empty($user->fcm_token)) {
            return false;
        }

        return $this->sendPushNotificationOnToken($user->fcm_token, $title, $body, $type, $extraData);
    }

    public function sendPushNotificationOnToken($deviceToken, $title, $body, $type = null, array $extraData = [])
    {
        if (empty($deviceToken)) {
            return false;
        }

        $accessToken = $this->getAccessToken();
        $projectId = $this->getFirebaseProjectId();

        if (empty($accessToken) || empty($projectId)) {
            Log::warning('[FCM] Missing Firebase access token or project_id.', [
                'has_token' => !empty($accessToken),
                'project_id' => $projectId,
            ]);
            return false;
        }

        $dataPayload = [];
        if ($type !== null) {
            $dataPayload['type'] = (string) $type;
        }
        foreach ($extraData as $k => $v) {
            $dataPayload[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v);
        }

        $message = [
            'token' => $deviceToken,
            'notification' => [
                'title' => (string) $title,
                'body' => (string) $body,
            ],
        ];

        if (!empty($dataPayload)) {
            $message['data'] = $dataPayload;
        }

        try {
            $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(15)
                ->post($url, ['message' => $message]);

            if (!$response->successful()) {
                Log::warning('[FCM] Push delivery failed.', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                return false;
            }

            return $response->body();
        } catch (\Throwable $e) {
            Log::error('[FCM] Push request exception.', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    public function sendPushNotificationQueue($queue)
    {
        if (!$queue || empty($queue->fcm_token)) {
            if ($queue) {
                $queue->delete();
            }
            return false;
        }

        $result = $this->sendPushNotificationOnToken(
            $queue->fcm_token,
            $queue->title,
            $queue->body,
            $queue->type ?? null
        );

        // Remove processed queue item so invalid/unregistered tokens don't block the queue
        $queue->delete();

        return $result;
    }
}
