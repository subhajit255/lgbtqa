<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BaseController;
use App\Models\Post;
use App\Models\PostLove;
use App\Models\PostComment;
use App\Models\PostStar;
use App\Models\PostEmoji;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PostEngagementController extends BaseController
{
    /**
     * @OA\Get(
     *     path="/api/utilities/emojis",
     *     summary="Get predefined emojis",
     *     tags={"Post Engagements"},
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function getEmojis()
    {
        $emojis = [
            ['code' => 'LIKE', 'symbol' => '👍'],
            ['code' => 'LOVE', 'symbol' => '❤️'],
            ['code' => 'HAHA', 'symbol' => '😂'],
            ['code' => 'WOW', 'symbol' => '😮'],
            ['code' => 'SAD', 'symbol' => '😢'],
            ['code' => 'ANGRY', 'symbol' => '😡'],
        ];

        return response(['status' => true, 'data' => $emojis]);
    }

    /**
     * @OA\Post(
     *     path="/api/posts/{post_id}/love",
     *     summary="Toggle love on a post",
     *     tags={"Post Engagements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="post_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function toggleLove(Request $request, $postId)
    {
        $post = Post::find($postId);
        if (!$post) return response(['status' => false, 'message' => 'Post not found'], 404);

        $user = auth()->user();
        $love = PostLove::where('post_id', $postId)->where('user_id', $user->id)->first();
        
        if ($love) {
            $love->delete();
            $action = 'removed';
        } else {
            PostLove::create(['post_id' => $postId, 'user_id' => $user->id]);
            $action = 'added';

            if ($post->user_id && $post->user_id !== $user->id) {
                $actorName = $user->name ?: ($user->username ?: 'Someone');
                $this->sendPush(
                    'New Love on Your Post',
                    "{$actorName} loved your post.",
                    (int) $post->user_id,
                    null,
                    'post_love',
                    ['post_id' => $post->id]
                );
            }
        }

        Cache::forget("post_{$postId}_engagements");

        return response(['status' => true, 'message' => "Love $action successfully."]);
    }

    /**
     * @OA\Post(
     *     path="/api/posts/{post_id}/comment",
     *     summary="Add a comment to a post",
     *     tags={"Post Engagements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="post_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="comment", type="string", example="Great post!"),
     *             @OA\Property(property="parent_id", type="integer", example=1, description="Optional parent comment ID for replies")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function addComment(Request $request, $postId)
    {
        $request->validate([
            'comment' => 'required|string',
            'parent_id' => 'nullable|exists:post_comments,id'
        ]);

        $post = Post::find($postId);
        if (!$post) return response(['status' => false, 'message' => 'Post not found'], 404);

        $comment = PostComment::create([
            'post_id' => $postId,
            'user_id' => auth()->id(),
            'parent_id' => $request->parent_id ?? null,
            'comment' => $request->comment
        ]);

        if ($post->user_id && $post->user_id !== auth()->id()) {
            $actor = auth()->user();
            $actorName = $actor->name ?: ($actor->username ?: 'Someone');
            $this->sendPush(
                'New Comment',
                "{$actorName}: " . \Illuminate\Support\Str::limit($request->comment, 80),
                (int) $post->user_id,
                null,
                'post_comment',
                ['post_id' => $post->id, 'comment_id' => $comment->id]
            );
        }

        Cache::forget("post_{$postId}_engagements");

        return response(['status' => true, 'message' => "Comment added successfully.", 'data' => $comment]);
    }

    /**
     * @OA\Put(
     *     path="/api/posts/{post_id}/comments/{comment_id}",
     *     summary="Edit a post comment",
     *     tags={"Post Engagements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="post_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="comment_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"comment"},
     *             @OA\Property(property="comment", type="string", example="Updated comment text")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Comment updated successfully"),
     *     @OA\Response(response=403, description="Forbidden - Only comment owner can edit"),
     *     @OA\Response(response=404, description="Comment not found"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function updateComment(Request $request, $postId, $commentId)
    {
        $request->validate([
            'comment' => 'required|string',
        ]);

        $comment = PostComment::where('id', $commentId)->where('post_id', $postId)->first();
        if (!$comment) {
            return response(['status' => false, 'message' => 'Comment not found'], 404);
        }

        if ((int) $comment->user_id !== (int) auth()->id()) {
            return response(['status' => false, 'message' => 'You are not authorized to edit this comment.'], 403);
        }

        $comment->update(['comment' => $request->comment]);
        Cache::forget("post_{$postId}_engagements");

        return response(['status' => true, 'message' => 'Comment updated successfully.', 'data' => $comment]);
    }

    /**
     * @OA\Delete(
     *     path="/api/posts/{post_id}/comments/{comment_id}",
     *     summary="Delete a post comment",
     *     tags={"Post Engagements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="post_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="comment_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(response=200, description="Comment deleted successfully"),
     *     @OA\Response(response=403, description="Forbidden - Only comment owner or post owner can delete"),
     *     @OA\Response(response=404, description="Comment not found")
     * )
     */
    public function deleteComment($postId, $commentId)
    {
        $comment = PostComment::where('id', $commentId)->where('post_id', $postId)->first();
        if (!$comment) {
            return response(['status' => false, 'message' => 'Comment not found'], 404);
        }

        $post = Post::find($postId);
        $userId = (int) auth()->id();
        if ((int) $comment->user_id !== $userId && (!$post || (int) $post->user_id !== $userId)) {
            return response(['status' => false, 'message' => 'You are not authorized to delete this comment.'], 403);
        }

        PostComment::where('parent_id', $comment->id)->delete();
        $comment->delete();

        Cache::forget("post_{$postId}_engagements");

        return response(['status' => true, 'message' => 'Comment deleted successfully.']);
    }

    /**
     * @OA\Post(
     *     path="/api/posts/{post_id}/star",
     *     summary="Toggle a star rating on a post",
     *     tags={"Post Engagements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="post_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=false,
     *         @OA\JsonContent(
     *             @OA\Property(property="star_count", type="integer", example=1, description="Optional. Defaults to 1.")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function addStar(Request $request, $postId)
    {
        $request->validate(['star_count' => 'nullable|integer|min:1|max:5']);
        $post = Post::find($postId);
        if (!$post) return response(['status' => false, 'message' => 'Post not found'], 404);

        $user = auth()->user();
        $star = PostStar::where('post_id', $postId)->where('user_id', $user->id)->first();

        if ($star) {
            $star->delete();
            $action = 'removed';
            $data = null;
        } else {
            $data = PostStar::create([
                'post_id' => $postId, 
                'user_id' => $user->id,
                'star_count' => $request->star_count ?? 1
            ]);
            $action = 'added';

            if ($post->user_id && $post->user_id !== $user->id) {
                $actorName = $user->name ?: ($user->username ?: 'Someone');
                $this->sendPush(
                    'New Star on Your Post',
                    "{$actorName} starred your post.",
                    (int) $post->user_id,
                    null,
                    'post_star',
                    ['post_id' => $post->id]
                );
            }
        }

        Cache::forget("post_{$postId}_engagements");

        return response(['status' => true, 'message' => "Star $action successfully.", 'data' => $data]);
    }

    /**
     * @OA\Post(
     *     path="/api/posts/{post_id}/emoji",
     *     summary="React to a post with an emoji",
     *     tags={"Post Engagements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="post_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="emoji", type="string", example="HAHA")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function addEmoji(Request $request, $postId)
    {
        $request->validate(['emoji' => 'required|string|max:50']);
        $post = Post::find($postId);
        if (!$post) return response(['status' => false, 'message' => 'Post not found'], 404);

        $emoji = PostEmoji::firstOrCreate(
            ['post_id' => $postId, 'user_id' => auth()->id(), 'emoji' => $request->emoji]
        );

        if ($emoji->wasRecentlyCreated && $post->user_id && $post->user_id !== auth()->id()) {
            $actor = auth()->user();
            $actorName = $actor->name ?: ($actor->username ?: 'Someone');
            $this->sendPush(
                'New Reaction on Your Post',
                "{$actorName} reacted {$request->emoji} to your post.",
                (int) $post->user_id,
                null,
                'post_emoji',
                ['post_id' => $post->id]
            );
        }

        Cache::forget("post_{$postId}_engagements");

        return response(['status' => true, 'message' => "Emoji reacted successfully.", 'data' => $emoji]);
    }

    /**
     * @OA\Get(
     *     path="/api/posts/{post_id}/engagements",
     *     summary="Get post engagements (loves, comments, stars, emojis)",
     *     tags={"Post Engagements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="post_id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation"
     *     )
     * )
     */
    public function getEngagements($postId)
    {
        $post = Post::find($postId);
        if (!$post) return response(['status' => false, 'message' => 'Post not found'], 404);

        $cacheKey = "post_{$postId}_engagements";
        $engagements = Cache::remember($cacheKey, 3600, function () use ($postId) {
            $loves = PostLove::where('post_id', $postId)->count();
            $starsAvg = PostStar::where('post_id', $postId)->avg('star_count') ?? 0;
            $starsCount = PostStar::where('post_id', $postId)->count();

            $emojis = PostEmoji::where('post_id', $postId)
                ->select('emoji', \Illuminate\Support\Facades\DB::raw('count(*) as count'))
                ->groupBy('emoji')
                ->get();

            // Fetch top level comments with one level of replies for performance
            $comments = PostComment::with([
                'user' => function ($query) { $query->select('id', 'name', 'profile_image'); },
                'replies.user' => function ($query) { $query->select('id', 'name', 'profile_image'); }
            ])
            ->where('post_id', $postId)
            ->whereNull('parent_id')
            ->orderBy('created_at', 'desc')
            ->get();

            return [
                'loves' => $loves,
                'stars' => [
                    'average' => round($starsAvg, 1),
                    'total_ratings' => $starsCount
                ],
                'emojis' => $emojis,
                'comments' => $comments,
            ];
        });

        return response(['status' => true, 'data' => $engagements]);
    }
}
