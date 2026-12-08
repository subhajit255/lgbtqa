<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\User;
use App\Traits\PushNotificationTrait;

class BaseController extends Controller
{
    use PushNotificationTrait;

    protected $data = null;

    protected function setPageTitle($title, $subTitle = '')
    {
        view()->share(['pageTitle' => $title, 'subTitle' => $subTitle]);
    }

    /**
     * @param int $errorCode
     * @param null $message
     * @return \Illuminate\Http\Response
     */
    protected function showErrorPage($errorCode = 404, $message = null)
    {
        $data['message'] = $message;
        return response()->view('errors.' . $errorCode, $data, $errorCode);
    }

    /**
     * @param bool $status
     * @param int $responseCode
     * @param string|array $message
     * @param null|array $data
     * @return \Illuminate\Http\JsonResponse
     */
    protected function responseJson($status = true, $responseCode = 200, $message = "", $data = [])
    {
        return response()->json([
            'status'        =>  $status,
            'response_code' =>  $responseCode,
            'message'       =>  $message,
            'data'          =>  $data
        ], $responseCode);
    }

    protected function createUserName($string)
    {
        $pattern = " ";
        $firstPart = strstr(strtolower($string), $pattern, true);
        $secondPart = substr(strstr(strtolower($string), $pattern, false), 0, 3);
        $nrRand = rand(0, 100);

        $username = trim($firstPart) . trim($secondPart) . trim($nrRand);
        return $username;
    }

    /**
     * Reusable helper to send a push notification to a user by FCM token and/or user ID.
     *
     * @param string      $title
     * @param string      $body
     * @param int|null    $userId
     * @param string|null $fcmToken
     * @param string|null $type
     * @param array       $data
     * @param bool        $saveNotification
     * @return string|false
     */
    protected function sendPush(
        string $title,
        string $body,
        ?int $userId = null,
        ?string $fcmToken = null,
        ?string $type = null,
        array $data = [],
        bool $saveNotification = false
    ) {
        $user = $userId ? User::find($userId) : null;

        // if ($user && !empty($user->pause_notifications)) {
        //     return false;
        // }

        if ($saveNotification && $user) {
            Notification::create([
                'user_id' => $user->id,
                'title' => $title,
                'description' => $body,
                'type' => $type ?? 'general',
                'for' => 2,
                'is_read' => 0,
                'is_active' => 1,
            ]);
        }

        $token = $fcmToken ?: ($user?->fcm_token ?? null);
        if (empty($token)) {
            return false;
        }

        return $this->sendPushNotificationOnToken($token, $title, $body, $type, $data);
    }
}
