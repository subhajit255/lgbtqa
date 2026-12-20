<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PartnerLink extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'relationship_status' => 'integer',
        'show_requester_on_profile' => 'boolean',
        'show_partner_on_profile' => 'boolean',
        'responded_at' => 'datetime',
    ];

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function partner()
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    /**
     * Determine a user's age cohort for 16-17 vs 18+ isolation.
     */
    public static function ageCohort(?User $user): ?string
    {
        if (!$user) {
            return null;
        }

        $age = $user->profile?->age;
        if ($age === null && $user->profile?->dob) {
            try {
                $age = Carbon::parse($user->profile->dob)->age;
            } catch (\Throwable $e) {
                $age = null;
            }
        }

        if ($age === null) {
            return null;
        }

        $age = (int) $age;
        if ($age >= 16 && $age <= 17) {
            return 'minor_16_17';
        }
        if ($age >= 18) {
            return 'adult_18_plus';
        }

        return 'under_16';
    }

    /**
     * Check whether two users belong to compatible age cohorts (strict 16-17 isolation).
     */
    public static function areAgeCohortsCompatible(User $a, User $b): bool
    {
        $cohortA = self::ageCohort($a);
        $cohortB = self::ageCohort($b);

        if ($cohortA === 'minor_16_17' || $cohortB === 'minor_16_17') {
            return $cohortA === $cohortB;
        }

        return true;
    }

    /**
     * Check whether two users have blocked each other in either direction.
     */
    public static function isBlockedBetween(int $userAId, int $userBId): bool
    {
        return UserBlock::where(function ($q) use ($userAId, $userBId) {
            $q->where('user_id', $userAId)->where('blocked_user_id', $userBId);
        })->orWhere(function ($q) use ($userAId, $userBId) {
            $q->where('user_id', $userBId)->where('blocked_user_id', $userAId);
        })->exists();
    }

    /**
     * Return the active accepted PartnerLink for a given user (1 active partner like Facebook).
     */
    public static function activeForUser(int $userId): ?self
    {
        return self::with(['requester.profile', 'partner.profile'])
            ->where('status', 'accepted')
            ->where(function ($q) use ($userId) {
                $q->where('requester_id', $userId)
                    ->orWhere('partner_id', $userId);
            })
            ->latest('responded_at')
            ->first();
    }

    /**
     * Return whether this link should be shown on $ownerUserId's profile.
     */
    public function isVisibleOnProfileFor(int $ownerUserId): bool
    {
        return $this->requester_id === $ownerUserId
            ? (bool) $this->show_requester_on_profile
            : (bool) $this->show_partner_on_profile;
    }

    /**
     * Return the other user relative to $userId.
     */
    public function getOtherUser(int $userId): ?User
    {
        return $this->requester_id === $userId ? $this->partner : $this->requester;
    }

    /**
     * Format the linked partner summary for a profile owner as seen by $viewer.
     */
    public static function summaryForProfile(User $owner, ?User $viewer = null): ?array
    {
        $isOwner = $viewer && $viewer->id === $owner->id;
        $link = self::activeForUser($owner->id);

        if (!$link) {
            return null;
        }

        $other = $link->getOtherUser($owner->id);
        if (!$other) {
            return null;
        }

        $showOnProfile = $link->isVisibleOnProfileFor($owner->id);

        // Non-owners cannot see hidden links, blocked pairs, or cross-cohort minors
        if (!$isOwner) {
            if (!$showOnProfile) {
                return null;
            }
            if (self::isBlockedBetween($owner->id, $other->id)) {
                return null;
            }
            if ($viewer && (self::isBlockedBetween($viewer->id, $other->id) || !self::areAgeCohortsCompatible($viewer, $other))) {
                return null;
            }
        }

        $statusMap = function_exists('getRelationshipStatus') ? getRelationshipStatus() : [];
        $statusId = $link->relationship_status ?? $owner->profile?->relationship_status;

        return [
            'link_id' => $link->id,
            'status' => $link->status,
            'relationship_status' => $statusId,
            'relationship_status_label' => $statusId ? ($statusMap[$statusId] ?? null) : null,
            'show_on_profile' => $showOnProfile,
            'linked_at' => $link->responded_at?->toIso8601String(),
            'partner' => [
                'id' => $other->id,
                'uuid' => $other->uuid,
                'name' => $other->profile?->display_name ?: $other->name,
                'username' => $other->username,
                'profile_image' => $other->image_path,
            ],
        ];
    }

    /**
     * Unlink any active or pending partner links between two users (e.g., on block or delete).
     */
    public static function unlinkBetween(int $userAId, int $userBId): int
    {
        return self::whereIn('status', ['pending', 'accepted'])
            ->where(function ($q) use ($userAId, $userBId) {
                $q->where(function ($sub) use ($userAId, $userBId) {
                    $sub->where('requester_id', $userAId)->where('partner_id', $userBId);
                })->orWhere(function ($sub) use ($userAId, $userBId) {
                    $sub->where('requester_id', $userBId)->where('partner_id', $userAId);
                });
            })
            ->update([
                'status' => 'unlinked',
                'responded_at' => now(),
            ]);
    }
}
