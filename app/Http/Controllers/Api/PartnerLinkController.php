<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use App\Models\Notification;
use App\Models\PartnerLink;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PartnerLinkController extends BaseController
{
    /**
     * @OA\Get(
     *     path="/api/relationship/partner/search",
     *     summary="Search eligible users to link as romantic partner",
     *     tags={"Relationship Partner Link"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="search", in="query", required=true, @OA\Schema(type="string")),
     *     @OA\Parameter(name="limit", in="query", required=false, @OA\Schema(type="integer", default=15)),
     *     @OA\Response(response=200, description="Eligible users retrieved successfully")
     * )
     */
    public function search(Request $request)
    {
        $user = Auth::user();
        $user->loadMissing('profile');

        $search = trim((string) $request->query('search', ''));
        if ($search === '') {
            return $this->responseJson(true, 200, 'Users retrieved successfully', []);
        }

        $limit = min(max((int) $request->query('limit', 15), 1), 30);

        $blockedIds = UserBlock::where('user_id', $user->id)->pluck('blocked_user_id')
            ->merge(UserBlock::where('blocked_user_id', $user->id)->pluck('user_id'))
            ->unique()
            ->values()
            ->all();

        $query = User::with('profile')
            ->where('id', '!=', $user->id)
            ->where('is_active', 1)
            ->where('is_blocked', 0)
            ->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhereHas('profile', function ($pq) use ($search) {
                        $pq->where('display_name', 'like', "%{$search}%");
                    });
            });

        if (!empty($blockedIds)) {
            $query->whereNotIn('id', $blockedIds);
        }

        $results = $query->take($limit * 2)->get()
            ->filter(fn (User $candidate) => PartnerLink::areAgeCohortsCompatible($user, $candidate))
            ->take($limit)
            ->map(function (User $candidate) {
                return [
                    'id' => $candidate->id,
                    'uuid' => $candidate->uuid,
                    'name' => $candidate->profile?->display_name ?: $candidate->name,
                    'username' => $candidate->username,
                    'profile_image' => $candidate->image_path,
                ];
            })
            ->values();

        return $this->responseJson(true, 200, 'Users retrieved successfully', $results);
    }

    /**
     * @OA\Post(
     *     path="/api/relationship/partner/request",
     *     summary="Send a mutual romantic partner link request",
     *     tags={"Relationship Partner Link"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"partner_user_id"},
     *             @OA\Property(property="partner_user_id", type="integer", example=12),
     *             @OA\Property(property="relationship_status", type="integer", nullable=true, example=3),
     *             @OA\Property(property="show_on_profile", type="boolean", nullable=true, example=true)
     *         )
     *     ),
     *     @OA\Response(response=200, description="Partner link request sent"),
     *     @OA\Response(response=400, description="Invalid request"),
     *     @OA\Response(response=403, description="Not allowed due to privacy or age cohort"),
     *     @OA\Response(response=404, description="User not found")
     * )
     */
    public function sendRequest(Request $request)
    {
        $request->validate([
            'partner_user_id' => 'required|integer|exists:users,id',
            'relationship_status' => 'nullable|integer',
            'show_on_profile' => 'nullable|boolean',
        ]);

        $user = Auth::user();
        $user->loadMissing('profile');

        $partnerId = (int) $request->input('partner_user_id');
        if ($user->id === $partnerId) {
            return $this->responseJson(false, 400, 'You cannot link yourself as a partner.', []);
        }

        $partner = User::with('profile')->find($partnerId);
        if (!$partner || !$partner->is_active || $partner->is_blocked) {
            return $this->responseJson(false, 404, 'User not found or unavailable.', []);
        }

        if (PartnerLink::isBlockedBetween($user->id, $partner->id)) {
            return $this->responseJson(false, 403, 'You cannot send a partner link request to this user.', []);
        }

        if (!PartnerLink::areAgeCohortsCompatible($user, $partner)) {
            return $this->responseJson(false, 403, 'Partner linking is not allowed between these age cohorts.', []);
        }

        // Enforce 1 active linked partner (like Facebook)
        if (PartnerLink::activeForUser($user->id)) {
            return $this->responseJson(false, 400, 'You already have a linked partner. Unlink first to send a new request.', []);
        }
        if (PartnerLink::activeForUser($partner->id)) {
            return $this->responseJson(false, 400, 'This user already has a linked partner.', []);
        }

        // Check existing pending request between these two users
        $existingPending = PartnerLink::where('status', 'pending')
            ->where(function ($q) use ($user, $partner) {
                $q->where(function ($sub) use ($user, $partner) {
                    $sub->where('requester_id', $user->id)->where('partner_id', $partner->id);
                })->orWhere(function ($sub) use ($user, $partner) {
                    $sub->where('requester_id', $partner->id)->where('partner_id', $user->id);
                });
            })
            ->first();

        if ($existingPending) {
            return $this->responseJson(false, 400, 'A partner link request is already pending between you and this user.', [
                'link_id' => $existingPending->id,
                'status' => $existingPending->status,
            ]);
        }

        $statusId = $request->input('relationship_status') ?? $user->profile?->relationship_status;
        $showOnProfile = $request->has('show_on_profile') ? (bool) $request->input('show_on_profile') : true;

        $link = PartnerLink::create([
            'requester_id' => $user->id,
            'partner_id' => $partner->id,
            'relationship_status' => $statusId,
            'status' => 'pending',
            'show_requester_on_profile' => $showOnProfile,
            'show_partner_on_profile' => true,
        ]);

        // Normal in-app notification (push notification not enabled yet)
        $senderName = $user->profile?->display_name ?: $user->name;
        $statusMap = function_exists('getRelationshipStatus') ? getRelationshipStatus() : [];
        $statusLabel = $statusId ? ($statusMap[$statusId] ?? 'in a relationship') : 'in a relationship';

        Notification::create([
            'user_id' => $partner->id,
            'referenced_user_id' => $user->id,
            'title' => 'Partner Link Request',
            'description' => "{$senderName} wants to list you as their partner ({$statusLabel}).",
            'type' => 'partner_link_request',
            'for' => 2,
            'is_read' => 0,
            'is_active' => 1,
        ]);

        return $this->responseJson(true, 200, 'Partner link request sent successfully.', [
            'link_id' => $link->id,
            'requester_id' => $link->requester_id,
            'partner_id' => $link->partner_id,
            'relationship_status' => $link->relationship_status,
            'status' => $link->status,
            'show_on_profile' => (bool) $link->show_requester_on_profile,
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/relationship/partner/requests",
     *     summary="List incoming and outgoing pending partner link requests",
     *     tags={"Relationship Partner Link"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="Requests retrieved successfully")
     * )
     */
    public function requests()
    {
        $user = Auth::user();
        $statusMap = function_exists('getRelationshipStatus') ? getRelationshipStatus() : [];

        $incoming = PartnerLink::with('requester.profile')
            ->where('partner_id', $user->id)
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->map(fn (PartnerLink $link) => [
                'link_id' => $link->id,
                'relationship_status' => $link->relationship_status,
                'relationship_status_label' => $link->relationship_status ? ($statusMap[$link->relationship_status] ?? null) : null,
                'status' => $link->status,
                'created_at' => $link->created_at?->toIso8601String(),
                'user' => [
                    'id' => $link->requester?->id,
                    'uuid' => $link->requester?->uuid,
                    'name' => $link->requester?->profile?->display_name ?: $link->requester?->name,
                    'username' => $link->requester?->username,
                    'profile_image' => $link->requester?->image_path,
                ],
            ])->values();

        $outgoing = PartnerLink::with('partner.profile')
            ->where('requester_id', $user->id)
            ->where('status', 'pending')
            ->latest()
            ->get()
            ->map(fn (PartnerLink $link) => [
                'link_id' => $link->id,
                'relationship_status' => $link->relationship_status,
                'relationship_status_label' => $link->relationship_status ? ($statusMap[$link->relationship_status] ?? null) : null,
                'status' => $link->status,
                'created_at' => $link->created_at?->toIso8601String(),
                'user' => [
                    'id' => $link->partner?->id,
                    'uuid' => $link->partner?->uuid,
                    'name' => $link->partner?->profile?->display_name ?: $link->partner?->name,
                    'username' => $link->partner?->username,
                    'profile_image' => $link->partner?->image_path,
                ],
            ])->values();

        return $this->responseJson(true, 200, 'Partner link requests retrieved successfully.', [
            'incoming' => $incoming,
            'outgoing' => $outgoing,
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/relationship/partner/{id}/accept",
     *     summary="Accept an incoming partner link request",
     *     tags={"Relationship Partner Link"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Partner link accepted"),
     *     @OA\Response(response=400, description="Already linked"),
     *     @OA\Response(response=403, description="Forbidden"),
     *     @OA\Response(response=404, description="Request not found")
     * )
     */
    public function accept($id)
    {
        $user = Auth::user();
        $user->loadMissing('profile');

        $link = PartnerLink::with(['requester.profile', 'partner.profile'])->find($id);
        if (!$link || $link->status !== 'pending') {
            return $this->responseJson(false, 404, 'Pending partner link request not found.', []);
        }

        if ($link->partner_id !== $user->id) {
            return $this->responseJson(false, 403, 'Only the recipient can accept this partner link request.', []);
        }

        if (PartnerLink::isBlockedBetween($link->requester_id, $link->partner_id)) {
            return $this->responseJson(false, 403, 'Cannot accept request between blocked users.', []);
        }

        if (!PartnerLink::areAgeCohortsCompatible($link->requester, $user)) {
            return $this->responseJson(false, 403, 'Partner linking is not allowed between these age cohorts.', []);
        }

        if (PartnerLink::activeForUser($user->id) || PartnerLink::activeForUser($link->requester_id)) {
            return $this->responseJson(false, 400, 'One of the users already has an active linked partner.', []);
        }

        $link->update([
            'status' => 'accepted',
            'responded_at' => now(),
        ]);

        // Cancel any other pending requests involving either user
        PartnerLink::where('id', '!=', $link->id)
            ->where('status', 'pending')
            ->where(function ($q) use ($link) {
                $q->whereIn('requester_id', [$link->requester_id, $link->partner_id])
                    ->orWhereIn('partner_id', [$link->requester_id, $link->partner_id]);
            })
            ->update([
                'status' => 'declined',
                'responded_at' => now(),
            ]);

        // Sync relationship_status on partner profiles if provided on the link (create profile row if missing)
        if ($link->relationship_status) {
            if ($link->requester) {
                $link->requester->profile()->updateOrCreate(
                    ['user_id' => $link->requester->id],
                    ['relationship_status' => $link->relationship_status]
                );
            }
            $user->profile()->updateOrCreate(
                ['user_id' => $user->id],
                ['relationship_status' => $link->relationship_status]
            );
        }

        $acceptorName = $user->profile?->display_name ?: $user->name;
        Notification::create([
            'user_id' => $link->requester_id,
            'referenced_user_id' => $user->id,
            'title' => 'Partner Link Accepted',
            'description' => "{$acceptorName} confirmed your partner link request.",
            'type' => 'partner_link_accepted',
            'for' => 2,
            'is_read' => 0,
            'is_active' => 1,
        ]);

        return $this->responseJson(
            true,
            200,
            'Partner link confirmed successfully.',
            PartnerLink::summaryForProfile($user->fresh('profile'), $user)
        );
    }

    /**
     * @OA\Post(
     *     path="/api/relationship/partner/{id}/decline",
     *     summary="Decline an incoming partner link request (or cancel outgoing)",
     *     tags={"Relationship Partner Link"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Request declined"),
     *     @OA\Response(response=403, description="Forbidden"),
     *     @OA\Response(response=404, description="Request not found")
     * )
     */
    public function decline($id)
    {
        $user = Auth::user();
        $link = PartnerLink::find($id);

        if (!$link || $link->status !== 'pending') {
            return $this->responseJson(false, 404, 'Pending partner link request not found.', []);
        }

        if ($link->partner_id !== $user->id && $link->requester_id !== $user->id) {
            return $this->responseJson(false, 403, 'You are not authorized to decline this request.', []);
        }

        $link->update([
            'status' => 'declined',
            'responded_at' => now(),
        ]);

        return $this->responseJson(true, 200, 'Partner link request declined.', []);
    }

    /**
     * @OA\Post(
     *     path="/api/relationship/partner/visibility",
     *     summary="Toggle Show on profile visibility for current user's linked partner",
     *     tags={"Relationship Partner Link"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"show_on_profile"},
     *             @OA\Property(property="show_on_profile", type="boolean", example=true)
     *         )
     *     ),
     *     @OA\Response(response=200, description="Visibility updated"),
     *     @OA\Response(response=404, description="No active linked partner")
     * )
     */
    public function toggleVisibility(Request $request)
    {
        $request->validate([
            'show_on_profile' => 'required|boolean',
        ]);

        $user = Auth::user();
        $link = PartnerLink::activeForUser($user->id);

        if (!$link) {
            return $this->responseJson(false, 404, 'No active linked partner found.', []);
        }

        $show = (bool) $request->input('show_on_profile');
        if ($link->requester_id === $user->id) {
            $link->update(['show_requester_on_profile' => $show]);
        } else {
            $link->update(['show_partner_on_profile' => $show]);
        }

        return $this->responseJson(true, 200, 'Partner link visibility updated.', [
            'link_id' => $link->id,
            'show_on_profile' => $show,
        ]);
    }

    /**
     * @OA\Delete(
     *     path="/api/relationship/partner/{id}",
     *     summary="Unlink an active partner link (removes from both profiles)",
     *     tags={"Relationship Partner Link"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Partner unlinked"),
     *     @OA\Response(response=403, description="Forbidden"),
     *     @OA\Response(response=404, description="Link not found")
     * )
     */
    public function unlink($id)
    {
        $user = Auth::user();
        $user->loadMissing('profile');

        $link = PartnerLink::find($id);
        if (!$link || !in_array($link->status, ['accepted', 'pending'], true)) {
            return $this->responseJson(false, 404, 'Active partner link not found.', []);
        }

        if ($link->requester_id !== $user->id && $link->partner_id !== $user->id) {
            return $this->responseJson(false, 403, 'You are not authorized to unlink this partner.', []);
        }

        $wasAccepted = $link->status === 'accepted';
        $otherUserId = $link->requester_id === $user->id ? $link->partner_id : $link->requester_id;

        $link->update([
            'status' => 'unlinked',
            'responded_at' => now(),
        ]);

        if ($wasAccepted) {
            $actorName = $user->profile?->display_name ?: $user->name;
            Notification::create([
                'user_id' => $otherUserId,
                'referenced_user_id' => $user->id,
                'title' => 'Partner Unlinked',
                'description' => "{$actorName} removed the linked partner status.",
                'type' => 'partner_link_unlinked',
                'for' => 2,
                'is_read' => 0,
                'is_active' => 1,
            ]);
        }

        return $this->responseJson(true, 200, 'Partner unlinked successfully.', []);
    }
}
