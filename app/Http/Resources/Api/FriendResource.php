<?php

namespace App\Http\Resources\Api;

use App\Http\Resources\Api\User\PublicUserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FriendResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'friend_id' => $this->friend_id,
            'status' => $this->status,
            'icebreaker_type' => $this->icebreaker_type,
            'icebreaker_message' => $this->icebreaker_message,
            'met_in_real_life' => (bool) $this->met_in_real_life,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'sender' => $this->whenLoaded('sender', fn () => $this->sender
                ? (new PublicUserResource($this->sender))->resolve($request)
                : null),
            'receiver' => $this->whenLoaded('receiver', fn () => $this->receiver
                ? (new PublicUserResource($this->receiver))->resolve($request)
                : null),
        ];
    }
}
