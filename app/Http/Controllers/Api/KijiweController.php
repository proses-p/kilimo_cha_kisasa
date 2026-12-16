<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class KijiweController extends Controller
{
    private const CHANNELS = [
        'bei_na_masoko',
        'maswali_ya_kilimo',
        'kona_ya_bwana_shamba',
    ];

    public function index(Request $request)
    {
        $validated = $request->validate([
            'channel' => ['nullable', Rule::in(self::CHANNELS)],
        ]);
        $feature = $this->featureState();
        $query = DB::table('forum_posts')->orderByDesc('created_at')->limit(40);

        if (!empty($validated['channel'])) {
            if ($validated['channel'] === 'kona_ya_bwana_shamba' && $feature['is_enabled']) {
                return response()->json([
                    'message' => 'Kona ya Bwana Shamba inahitaji usajili wa premium.',
                    'feature' => $feature,
                ], 403);
            }
            $query->where('channel', $validated['channel']);
        } elseif ($feature['is_enabled']) {
            $query->where('channel', '!=', 'kona_ya_bwana_shamba');
        }

        return $this->postListResponse($query->get(), $feature, $request->user());
    }

    public function premiumIndex(Request $request)
    {
        if ($this->featureState()['is_enabled'] && !$this->isPremium($request->user())) {
            return $this->lockedResponse();
        }

        return $this->postListResponse(
            DB::table('forum_posts')
                ->where('channel', 'kona_ya_bwana_shamba')
                ->orderByDesc('created_at')
                ->limit(40)
                ->get(),
            $this->featureState(),
            $request->user()
        );
    }

    public function storePost(Request $request)
    {
        if ($this->isLockedFor($request->user())) {
            return $this->lockedResponse();
        }

        $validated = $request->validate([
            'channel' => ['required', Rule::in(self::CHANNELS)],
            'region' => 'nullable|string|max:120',
            'title' => 'required|string|max:180',
            'content' => 'required|string|max:5000',
            'image_url' => 'nullable|url|max:2048',
        ]);

        $user = $request->user();
        $author = $this->authorAttributes($user);
        $postId = DB::table('forum_posts')->insertGetId([
            'user_id' => $user->id,
            'author_name' => $user->name,
            'author_role' => $author['role'],
            'is_verified_agronomist' => $author['verified'],
            'channel' => $validated['channel'],
            'region' => $validated['region'] ?? $user->getAttribute('region') ?? 'Tanzania',
            'title' => $validated['title'],
            'content' => $validated['content'],
            'image_url' => $validated['image_url'] ?? null,
            'created_at' => now(),
        ]);

        $post = DB::table('forum_posts')->where('id', $postId)->first();
        $post->replies = [];

        return response()->json(['data' => $post], 201);
    }

    public function storeReply(Request $request, int $postId)
    {
        $post = DB::table('forum_posts')->where('id', $postId)->first();
        abort_if(!$post, 404);
        if ($post->channel === 'kona_ya_bwana_shamba' && $this->isLockedFor($request->user())) {
            return $this->lockedResponse();
        }

        $validated = $request->validate([
            'content' => 'required|string|max:3000',
        ]);
        $user = $request->user();
        $author = $this->authorAttributes($user);

        $reply = DB::transaction(function () use ($postId, $user, $author, $validated) {
            $replyId = DB::table('forum_replies')->insertGetId([
                'post_id' => $postId,
                'user_id' => $user->id,
                'author_name' => $user->name,
                'author_role' => $author['role'],
                'is_verified_agronomist' => $author['verified'],
                'content' => $validated['content'],
                'created_at' => now(),
            ]);
            DB::table('forum_posts')->where('id', $postId)->increment('replies_count');

            return DB::table('forum_replies')->where('id', $replyId)->first();
        });

        return response()->json(['data' => $reply], 201);
    }

    public function toggleLike(Request $request, int $postId)
    {
        $userId = $request->user()->id;
        $result = DB::transaction(function () use ($postId, $userId, $request) {
            $post = DB::table('forum_posts')->where('id', $postId)->lockForUpdate()->first();
            abort_if(!$post, 404);
            abort_if(
                $post->channel === 'kona_ya_bwana_shamba' && $this->isLockedFor($request->user()),
                403,
                'Kona ya Bwana Shamba inahitaji usajili wa premium.'
            );
            $like = DB::table('forum_post_likes')->where('post_id', $postId)->where('user_id', $userId);

            if ($like->exists()) {
                $like->delete();
                DB::table('forum_posts')->where('id', $postId)->where('likes_count', '>', 0)->decrement('likes_count');
                $liked = false;
            } else {
                DB::table('forum_post_likes')->insert([
                    'post_id' => $postId,
                    'user_id' => $userId,
                    'created_at' => now(),
                ]);
                DB::table('forum_posts')->where('id', $postId)->increment('likes_count');
                $liked = true;
            }

            return ['liked' => $liked, 'likes_count' => DB::table('forum_posts')->where('id', $postId)->value('likes_count')];
        });

        return response()->json(['data' => $result]);
    }

    public function bookConsultation(Request $request)
    {
        if ($this->isLockedFor($request->user())) {
            return $this->lockedResponse();
        }

        $validated = $request->validate([
            'farmer_phone' => 'nullable|string|max:30',
            'topic' => 'required|string|max:500',
            'preferred_date' => 'required|date|after_or_equal:today',
        ]);
        $user = $request->user();
        $phone = $user->phone ?: ($validated['farmer_phone'] ?? null);
        if (!$phone) {
            throw ValidationException::withMessages([
                'farmer_phone' => ['Weka namba ya simu ili Bwana Shamba aweze kukupigia.'],
            ]);
        }

        $consultationId = DB::table('agronomist_consultations')->insertGetId([
            'farmer_id' => $user->id,
            'farmer_name' => $user->name,
            'farmer_phone' => $phone,
            'agronomist_name' => 'Bwana Shamba',
            'topic' => $validated['topic'],
            'preferred_date' => $validated['preferred_date'],
            'status' => 'pending',
            'created_at' => now(),
        ]);

        return response()->json([
            'data' => DB::table('agronomist_consultations')->where('id', $consultationId)->first(),
            'message' => 'Ombi lako la miadi limepokelewa.',
        ], 201);
    }

    private function postListResponse($posts, array $feature, ?User $user = null)
    {
        if ($posts->isEmpty()) {
            return response()->json(['data' => [], 'feature' => $feature]);
        }

        $rankedReplies = DB::table('forum_replies')
            ->select('forum_replies.*')
            ->selectRaw('row_number() over (partition by post_id order by created_at desc) as reply_rank')
            ->whereIn('post_id', $posts->pluck('id'));
        $replies = DB::query()
            ->fromSub($rankedReplies, 'ranked_replies')
            ->where('reply_rank', '<=', 3)
            ->orderBy('created_at')
            ->get()
            ->groupBy('post_id');

        $posts->each(function ($post) use ($replies) {
            $post->replies = $replies->get($post->id, collect())->values();
        });
        if ($user) {
            $likedPostIds = DB::table('forum_post_likes')
                ->where('user_id', $user->id)
                ->whereIn('post_id', $posts->pluck('id'))
                ->pluck('post_id')
                ->map(fn ($id) => (string) $id)
                ->all();
            $posts->each(function ($post) use ($likedPostIds) {
                $post->liked_by_user = in_array((string) $post->id, $likedPostIds, true);
            });
        }

        return response()->json(['data' => $posts, 'feature' => $feature]);
    }

    private function featureState(): array
    {
        $flag = DB::table('app_feature_flags')
            ->where('feature_key', 'kijiwe_premium_lock')
            ->first();

        return [
            'is_enabled' => (bool) ($flag->is_enabled ?? false),
            'monthly_price_tzs' => (int) ($flag->monthly_price_tzs ?? 2000),
        ];
    }

    private function isLockedFor(?User $user): bool
    {
        return $this->featureState()['is_enabled'] && !$this->isPremium($user);
    }

    private function isPremium(?User $user): bool
    {
        return (bool) ($user?->getAttribute('is_premium') ?? false);
    }

    private function authorAttributes(User $user): array
    {
        $role = strtolower((string) $user->role);
        $authorRole = match ($role) {
            'buyer' => 'buyer',
            'bwana_shamba', 'agronomist', 'extension_officer' => 'bwana_shamba',
            default => 'farmer',
        };

        return [
            'role' => $authorRole,
            'verified' => $authorRole === 'bwana_shamba'
                && (bool) ($user->getAttribute('is_verified_agronomist') ?? false),
        ];
    }

    private function lockedResponse()
    {
        return response()->json([
            'message' => 'Huduma hii inahitaji usajili wa premium.',
            'feature' => $this->featureState(),
        ], 403);
    }
}
