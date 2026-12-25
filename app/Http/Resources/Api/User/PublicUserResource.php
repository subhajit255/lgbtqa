<?php

namespace App\Http\Resources\Api\User;

use App\Http\Controllers\Api\UserGeoMapController;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Safe public user resource that excludes all credentials, tokens, OTPs,
 * payment IDs, IP addresses, emails, and phone numbers.
 */
class PublicUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = auth()->user();
        $isSelf = $viewer && (int) $viewer->id === (int) $this->id;
        $isGhostMode = (bool) $this->is_ghost_mode;

        $data = [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'unique_code' => $this->unique_code,
            'name' => $this->name,
            'username' => $this->username,
            'profile_image' => $this->image_path,
            'image_path' => $this->image_path,
            'bio' => $this->bio,
            'is_online' => (bool) $this->is_online,
            'last_seen_at' => $this->last_seen_at,
            'is_ghost_mode' => $isGhostMode,
            'is_verified_email' => $this->is_verified_email,
            'is_active' => $this->is_active,
            'is_approve' => $this->is_approve,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if (isset($this->distance)) {
            $data['distance'] = round((float) $this->distance, 2);
        }

        if ($this->relationLoaded('profile') && $this->profile) {
            $data['profile'] = [
                'id' => $this->profile->id,
                'display_name' => $this->profile->display_name,
                'about' => $this->profile->about,
                'dob' => $this->profile->dob ? Carbon::parse($this->profile->dob)->format('Y-m-d') : null,
                'age' => $this->profile->age,
                'gender' => $this->profile->gender,
                'orientation' => $this->profile->orientation,
                'relationship_status' => $this->profile->relationship_status,
                'living_in_country' => $this->profile->living_in_country,
                'living_in_city' => $this->profile->living_in_city,
            ];
        }

        if ($this->relationLoaded('userLocation') && $this->userLocation) {
            $loc = $this->userLocation;
            if ($isGhostMode && !$isSelf) {
                $approx = UserGeoMapController::getApproximateCoordinates(
                    $loc->lat,
                    $loc->lng,
                    $this->id,
                    (int) ($loc->approximate_region_radius_km ?? 10)
                );
                $data['user_location'] = [
                    'lat' => null,
                    'lng' => null,
                    'city' => $loc->city,
                    'ghost_mode' => true,
                    'approximate_latitude' => $approx['approximate_latitude'],
                    'approximate_longitude' => $approx['approximate_longitude'],
                    'approximate_radius_km' => $approx['approximate_radius_km'],
                ];
            } else {
                $data['user_location'] = [
                    'lat' => $loc->lat,
                    'lng' => $loc->lng,
                    'city' => $loc->city,
                    'ghost_mode' => (bool) ($loc->ghost_mode ?? false),
                ];
            }
        }

        if ($this->relationLoaded('galleries')) {
            $data['galleries'] = GalleryResource::collection($this->galleries)->resolve();
        }

        if (array_key_exists('linked_partner', $this->resource->getAttributes())) {
            $data['linked_partner'] = $this->resource->getAttribute('linked_partner');
        }

        if ($viewer && !$isSelf) {
            $relation = \App\Http\Controllers\Api\FriendController::resolveRelation((int) $viewer->id, (int) $this->id);
            $data['friend_request_id'] = $relation['friend_request_id'];
            $data['friend_request_status'] = $relation['friend_request_status'];
            $data['friend_request_sender_id'] = $relation['friend_request_sender_id'];
            $data['is_friend'] = $relation['is_friend'];
        }

        return $data;
    }
}

