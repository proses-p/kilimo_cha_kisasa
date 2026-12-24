<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PlatformNotificationService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class KijiweController extends Controller
{
    private const CHANNELS = [
        'bei_na_masoko',
        'maswali_ya_kilimo',
        'kona_ya_bwana_shamba',
    ];

    public function communities(Request $request)
    {
        $members = DB::table('kijiwe_community_memberships')
            ->select('community_id')
            ->selectRaw('count(*) as member_count')
            ->groupBy('community_id');
        $discussions = DB::table('forum_posts')
            ->whereNotNull('community_id')
            ->select('community_id')
            ->selectRaw('count(*) as discussion_count, coalesce(sum(replies_count), 0) as comment_count')
            ->groupBy('community_id');

        $communities = DB::table('kijiwe_communities')
            ->leftJoinSub($members, 'member_totals', 'member_totals.community_id', '=', 'kijiwe_communities.id')
            ->leftJoinSub($discussions, 'discussion_totals', 'discussion_totals.community_id', '=', 'kijiwe_communities.id')
            ->select('kijiwe_communities.*')
            ->selectRaw('coalesce(member_totals.member_count, 0) as member_count')
            ->selectRaw('coalesce(discussion_totals.discussion_count, 0) as discussion_count')
            ->selectRaw('coalesce(discussion_totals.comment_count, 0) as comment_count')
            ->orderBy('kijiwe_communities.sort_order')
            ->orderBy('kijiwe_communities.name')
            ->get();

        $joinedCommunityIds = $request->user()
            ? DB::table('kijiwe_community_memberships')
                ->where('user_id', $request->user()->id)
                ->whereIn('community_id', $communities->pluck('id'))
                ->pluck('community_id')
                ->map(fn ($id) => (string) $id)
                ->all()
            : [];

        $communities->each(function ($community) use ($joinedCommunityIds) {
            $community->is_private = (bool) $community->is_private;
            $community->is_member = in_array((string) $community->id, $joinedCommunityIds, true);
        });

        return response()->json(['data' => $communities]);
    }

    public function communityPosts(Request $request, int $communityId)
    {
        $community = DB::table('kijiwe_communities')->where('id', $communityId)->first();
        abort_if(!$community, 404);
        abort_if(
            (bool) $community->is_private && !$this->isCommunityMember($communityId, $request->user()),
            403,
            'Jamii hii imefungwa kwa wanachama wake.'
        );

        return $this->postListResponse(
            DB::table('forum_posts')
                ->where('community_id', $communityId)
                ->orderByDesc('created_at')
                ->limit(40)
                ->get(),
            $this->featureState(),
            $request->user()
        );
    }

    public function joinCommunity(Request $request, int $communityId)
    {
        $user = $request->user();
        $community = DB::table('kijiwe_communities')->where('id', $communityId)->first();
        abort_if(!$community, 404);

        if ((bool) $community->is_private && !$this->isCommunityMember($communityId, $user)) {
            return response()->json([
                'message' => 'Jamii hii imefungwa na inahitaji mwaliko wa mwanachama.',
            ], 403);
        }

        DB::table('kijiwe_community_memberships')->insertOrIgnore([
            'community_id' => $communityId,
            'user_id' => $user->id,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'data' => [
                'is_member' => true,
                'member_count' => DB::table('kijiwe_community_memberships')
                    ->where('community_id', $communityId)
                    ->count(),
            ],
        ]);
    }

    public function experts()
    {
        $query = DB::table('users')
            ->leftJoin('kijiwe_expert_profiles', 'kijiwe_expert_profiles.user_id', '=', 'users.id')
            ->where('users.is_verified_agronomist', true)
            ->whereIn('users.role', ['bwana_shamba', 'agronomist', 'extension_officer'])
            ->select(
                'users.id',
                'users.name',
                'users.phone',
                'kijiwe_expert_profiles.specialty',
                'kijiwe_expert_profiles.availability_status'
            );

        return response()->json(['data' => $query->orderBy('users.name')->get()]);
    }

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
        $validated = $request->validate([
            'channel' => ['nullable', Rule::in(self::CHANNELS)],
            'community_id' => ['nullable', 'integer', 'exists:kijiwe_communities,id'],
            'region' => 'nullable|string|max:120',
            'title' => 'required|string|max:180',
            'content' => 'required|string|max:5000',
            'image_url' => 'nullable|url|max:2048',
        ]);

        $user = $request->user();
        $community = !empty($validated['community_id'])
            ? DB::table('kijiwe_communities')->where('id', $validated['community_id'])->first()
            : null;

        if (!$community && empty($validated['channel'])) {
            throw ValidationException::withMessages([
                'community_id' => ['Chagua jamii au kituo cha mjadala.'],
            ]);
        }

        if ($community) {
            abort_if(
                (bool) $community->is_private && !$this->isCommunityMember((int) $community->id, $user),
                403,
                'Jiunge na jamii hii kabla ya kuchapisha.'
            );
        } elseif ($this->isLockedFor($user)) {
            return $this->lockedResponse();
        }

        $author = $this->authorAttributes($user);
        $postId = DB::table('forum_posts')->insertGetId([
            'user_id' => $user->id,
            'author_name' => $user->name,
            'author_role' => $author['role'],
            'is_verified_agronomist' => $author['verified'],
            'channel' => $community ? 'bei_na_masoko' : $validated['channel'],
            'community_id' => $community?->id,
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
        abort_if(
            $post->community_id && !$this->isCommunityMember((int) $post->community_id, $request->user()),
            403,
            'Jiunge na jamii hii kabla ya kujibu.'
        );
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

        if ((int) $post->user_id !== (int) $user->id) {
            $isExpertResponse = $author['verified'];
            PlatformNotificationService::notifyUser(
                (int) $post->user_id,
                $isExpertResponse
                    ? 'Bwana Shamba Amejibu Swali Lako'
                    : 'Maoni Mapya Kwenye Mjadala Wako',
                $isExpertResponse
                    ? "{$user->name} amejibu mjadala wako: {$post->title}."
                    : "{$user->name} ameandika maoni mapya kwenye mjadala wako: {$post->title}.",
                $isExpertResponse ? 'expert_response' : 'kijiwe_reply',
                '/kijiwe?post='.$postId,
            );
        }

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
            abort_if(
                $post->community_id && !$this->isCommunityMember((int) $post->community_id, $request->user()),
                403,
                'Jiunge na jamii hii kabla ya kupenda chapisho.'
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
        if (!$request->filled('expert_id') && $this->isLockedFor($request->user())) {
            return $this->lockedResponse();
        }

        $validated = $request->validate([
            'expert_id' => 'nullable|integer',
            'farmer_phone' => 'nullable|string|max:30',
            'topic' => 'required|string|max:500',
            'preferred_date' => 'required|date|after_or_equal:today',
        ]);
        $expert = null;
        if (!empty($validated['expert_id'])) {
            $expert = DB::table('users')
                ->where('id', $validated['expert_id'])
                ->where('is_verified_agronomist', true)
                ->whereIn('role', ['bwana_shamba', 'agronomist', 'extension_officer'])
                ->first();
            if (!$expert) {
                throw ValidationException::withMessages([
                    'expert_id' => ['Chagua Bwana Shamba aliyethibitishwa.'],
                ]);
            }
        }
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
            'agronomist_id' => $expert?->id,
            'agronomist_name' => $expert?->name ?? 'Bwana Shamba',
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

        if ($user) {
            $viewedAt = now();
            $views = $posts->map(fn ($post) => [
                'post_id' => $post->id,
                'user_id' => $user->id,
                'created_at' => $viewedAt,
            ])->all();
            DB::table('forum_post_views')->insertOrIgnore($views);
        }

        $viewCounts = DB::table('forum_post_views')
            ->whereIn('post_id', $posts->pluck('id'))
            ->select('post_id')
            ->selectRaw('count(*) as views_count')
            ->groupBy('post_id')
            ->pluck('views_count', 'post_id');
        $posts->each(function ($post) use ($viewCounts) {
            $post->views_count = (int) ($viewCounts->get($post->id) ?? 0);
        });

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

    private function isCommunityMember(int $communityId, ?User $user): bool
    {
        return $user !== null && DB::table('kijiwe_community_memberships')
            ->where('community_id', $communityId)
            ->where('user_id', $user->id)
            ->exists();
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
