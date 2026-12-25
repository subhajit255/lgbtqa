<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use App\Models\FriendRequest;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserSwipe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class MatchingController extends BaseController
{
    /**
     * @OA\Get(
     *     path="/api/matching/feed",
     *     summary="Get the feed of users to swipe on",
     *     tags={"Matching"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="tab",
     *         in="query",
     *         description="Tab to view: 'for_you' or 'nearby'",
     *         required=false,
     *         @OA\Schema(type="string", enum={"for_you", "nearby"}, default="for_you")
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         description="Page number for pagination",
     *         required=false,
     *         @OA\Schema(type="integer", default=1)
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     )
     * )
     */
    public function feed(Request $request)
    {
        $user = Auth::user();
        $tab = $request->query('tab', 'for_you'); // 'for_you' or 'nearby'

        // Get IDs of users the current user has already swiped on
        $swipedUserIds = UserSwipe::where('user_id', $user->id)->pluck('target_user_id')->toArray();

        // Get blocked user IDs
        $blockedUserIds = $user->blockedUsers()->pluck('users.id')->toArray();

        $excludedIds = array_merge([$user->id], $swipedUserIds, $blockedUserIds);

        $query = User::with(['profile', 'userLocation', 'galleries'])
            ->whereNotIn('users.id', $excludedIds);

        if ($tab === 'nearby') {
            $currentUserLocation = $user->userLocation;

            if ($currentUserLocation && $currentUserLocation->lat && $currentUserLocation->lng) {
                $lat = (float) $currentUserLocation->lat;
                $lng = (float) $currentUserLocation->lng;

                // Haversine formula to order by distance (clamped to avoid acos domain errors)
                $cosExpr = "cos(radians(?)) * cos(radians(user_locations.lat)) * cos(radians(user_locations.lng) - radians(?)) + sin(radians(?)) * sin(radians(user_locations.lat))";
                $clampExpr = DB::getDriverName() === 'sqlite'
                    ? "min(1, max(-1, {$cosExpr}))"
                    : "least(1, greatest(-1, {$cosExpr}))";

                $query->join('user_locations', 'users.id', '=', 'user_locations.user_id')
                    ->selectRaw("users.*, (6371 * acos({$clampExpr})) AS distance", [$lat, $lng, $lat])
                    ->orderBy('distance');
            } else {
                // Fallback if current user has no location, just show users with locations
                $query->has('userLocation')->inRandomOrder();
            }
        } else {
            // 'for_you' tab
            // Here you can add algorithmic logic (e.g. matching hobbies, preferences)
            // For now, we will just randomize
            $query->inRandomOrder();
        }

        $users = $query->paginate(10);

        // Keep only up to 3 images per user and serialize only safe public fields
        $users->getCollection()->transform(function ($feedUser) use ($request) {
            if ($feedUser->relationLoaded('galleries')) {
                $feedUser->setRelation('galleries', $feedUser->galleries->take(3)->values());
            }
            return (new \App\Http\Resources\Api\User\PublicUserResource($feedUser))->resolve($request);
        });

        return response()->json([
            'status' => 'success',
            'data' => $users
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/matching/swipe",
     *     summary="Handle a swipe action (like, pass, super_like)",
     *     tags={"Matching"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"target_user_id", "action"},
     *             @OA\Property(property="target_user_id", type="integer", example=2),
     *             @OA\Property(property="action", type="string", enum={"like", "pass", "super_like"}, example="like")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Swipe recorded",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="is_match", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Swipe recorded.")
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Already swiped"
     *     )
     * )
     */
    public function swipe(Request $request)
    {
        $request->validate([
            'target_user_id' => 'required|exists:users,id',
            'action' => 'required|in:like,pass,super_like'
        ]);

        $user = Auth::user();
        $targetUserId = $request->target_user_id;
        $action = $request->action;

        // Ensure user hasn't already swiped this target
        $existingSwipe = UserSwipe::where('user_id', $user->id)
            ->where('target_user_id', $targetUserId)
            ->first();

        if ($existingSwipe) {
            return response()->json(['status' => 'error', 'message' => 'Already swiped on this user.'], 400);
        }

        $isMatch = false;

        // If the action is a 'like' or 'super_like', check for a mutual like
        if (in_array($action, ['like', 'super_like'])) {
            $mutualLike = UserSwipe::where('user_id', $targetUserId)
                ->where('target_user_id', $user->id)
                ->whereIn('action', ['like', 'super_like'])
                ->first();

            if ($mutualLike) {
                $isMatch = true;
                // Update their swipe to reflect the match
                $mutualLike->update(['is_match' => true]);

                // TODO: Possibly create a Chat record here if they should auto-chat
            }
        }

        // Record the swipe
        $swipe = UserSwipe::create([
            'user_id' => $user->id,
            'target_user_id' => $targetUserId,
            'action' => $action,
            'is_match' => $isMatch
        ]);

        if ($isMatch) {
            $matcherName = $user->name ?: ($user->username ?: 'Someone');
            $this->sendPush(
                "It's a Match!",
                "You and {$matcherName} liked each other!",
                (int) $targetUserId,
                null,
                'match',
                ['user_id' => $user->id]
            );
        }

        return response()->json([
            'status' => 'success',
            'is_match' => $isMatch,
            'message' => $isMatch ? 'It\'s a match!' : 'Swipe recorded.'
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/matching/icebreaker",
     *     summary="Send an icebreaker (Nudge, Post-It, or Message) to a user immediately after liking them.",
     *     tags={"Matching"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"receiver_id", "type"},
     *             @OA\Property(property="receiver_id", type="integer", example=3),
     *             @OA\Property(property="type", type="string", enum={"message", "post_it", "nudge"}, example="nudge"),
     *             @OA\Property(property="content", type="string", nullable=true, example="Hey there!")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Icebreaker sent successfully"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Must like user first"
     *     )
     * )
     */
    public function sendIcebreaker(Request $request)
    {
        $request->validate([
            'receiver_id' => 'required|exists:users,id',
            'type' => 'required|in:message,post_it,nudge',
            'content' => 'nullable|string|max:500'
        ]);

        $user = Auth::user();

        // Check if the user has liked the receiver (can't send icebreaker without liking)
        $swipe = UserSwipe::where('user_id', $user->id)
            ->where('target_user_id', $request->receiver_id)
            ->whereIn('action', ['like', 'super_like'])
            ->first();

        if (!$swipe) {
            return response()->json(['status' => 'error', 'message' => 'You must like the user before sending an icebreaker.'], 403);
        }

        $receiverId = (int) $request->receiver_id;
        $content = $request->input('content');

        $existingRelation = FriendRequest::query()
            ->where(function ($query) use ($user, $receiverId) {
                $query->where('user_id', $user->id)
                    ->where('friend_id', $receiverId)
                    ->whereIn('status', ['pending', 'accepted']);
            })
            ->orWhere(function ($query) use ($user, $receiverId) {
                $query->where('user_id', $receiverId)
                    ->where('friend_id', $user->id)
                    ->whereIn('status', ['pending', 'accepted']);
            })
            ->first();

        $isFriends = $existingRelation && $existingRelation->status === 'accepted';
        $friendRequestId = $existingRelation?->id;

        if (!$isFriends) {
            if (!$existingRelation) {
                $friendRequest = FriendRequest::create([
                    'user_id' => $user->id,
                    'friend_id' => $receiverId,
                    'status' => 'pending',
                    'icebreaker_type' => $request->type,
                    'icebreaker_message' => $content,
                ]);
                $friendRequestId = $friendRequest->id;

                $senderName = $user->name ?: ($user->username ?: 'Someone');
                Notification::create([
                    'user_id' => $receiverId,
                    'referenced_user_id' => $user->id,
                    'title' => 'Friend Request',
                    'description' => $content
                        ? "{$senderName} sent you an icebreaker: " . \Illuminate\Support\Str::limit($content, 80)
                        : 'You have received a friend request from "' . $senderName . '"',
                    'type' => 'friend_request',
                    'for' => 2,
                    'is_read' => 0,
                    'is_active' => 1,
                    'redirection_id' => $friendRequest->id,
                    'is_friend_request' => 1,
                ]);
            } elseif ((int) $existingRelation->user_id === $user->id) {
                $existingRelation->update([
                    'icebreaker_type' => $request->type,
                    'icebreaker_message' => $content,
                ]);
            }
        }

        $senderName = $user->name ?: ($user->username ?: 'Someone');
        $icebreakerBody = $content
            ? "{$senderName}: " . \Illuminate\Support\Str::limit($content, 80)
            : "{$senderName} sent you a {$request->type}!";
        $this->sendPush(
            'New Icebreaker',
            $icebreakerBody,
            $receiverId,
            null,
            'icebreaker',
            ['sender_id' => $user->id, 'friend_request_id' => $friendRequestId]
        );

        $payload = [
            'sender_id' => $user->id,
            'receiver_id' => $receiverId,
            'is_friends' => $isFriends,
            'message' => $content ?? '',
        ];

        return response()->json(array_merge([
            'status' => 'success',
            'data' => $payload,
        ], $payload));
    }

    /**
     * @OA\Get(
     *     path="/api/matching/matches",
     *     summary="Get user's matches",
     *     tags={"Matching"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     )
     * )
     */
    public function matches(Request $request)
    {
        $user = Auth::user();

        $matches = User::whereHas('swipes', function ($q) use ($user) {
            $q->where('target_user_id', $user->id)->where('is_match', true);
        })->get();

        return response()->json([
            'status' => 'success',
            'data' => \App\Http\Resources\Api\User\PublicUserResource::collection($matches)->resolve($request)
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/matching/user-details/{id}",
     *     summary="Get user details by user ID",
     *     tags={"Matching"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         description="User ID",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string", example="success"),
     *             @OA\Property(property="data", type="object")
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="User not found"
     *     )
     * )
     */
    public function userDetails($id)
    {
        $viewer = Auth::user();
        $viewer?->loadMissing('profile');

        $user = User::with(['profile', 'userLocation', 'galleries'])->find($id);

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'User not found'
            ], 404);
        }

        $user->setAttribute(
            'linked_partner',
            \App\Models\PartnerLink::summaryForProfile($user, $viewer)
        );

        return response()->json([
            'status' => 'success',
            'data' => (new \App\Http\Resources\Api\User\PublicUserResource($user))->resolve(request())
        ]);
    }
}
