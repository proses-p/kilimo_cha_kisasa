<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cooperative;
use App\Models\CooperativeMembership;
use App\Models\KcpCropPrice;
use App\Models\MarketPrice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminControlCenterController extends Controller
{
    public function overview()
    {
        $contributions = DB::table('harvest_contributions')
            ->join('cooperatives', 'cooperatives.id', '=', 'harvest_contributions.cooperative_id')
            ->whereNull('harvest_contributions.deleted_at')
            ->whereIn('harvest_contributions.status', ['submitted', 'pending_verification', 'verified', 'corrected'])
            ->selectRaw("
                COALESCE(SUM(CASE harvest_contributions.unit
                    WHEN 'bag' THEN COALESCE(harvest_contributions.verified_quantity, harvest_contributions.quantity)
                    WHEN 'kg' THEN COALESCE(harvest_contributions.verified_quantity, harvest_contributions.quantity)
                        / NULLIF(COALESCE(harvest_contributions.bag_weight_kg, cooperatives.default_bag_weight_kg, 100), 0)
                    WHEN 'tonne' THEN (COALESCE(harvest_contributions.verified_quantity, harvest_contributions.quantity) * 1000)
                        / NULLIF(COALESCE(harvest_contributions.bag_weight_kg, cooperatives.default_bag_weight_kg, 100), 0)
                    ELSE 0
                END), 0) as total_bags,
                COALESCE(SUM(harvest_contributions.estimated_total_payout), 0) as estimated_value
            ")
            ->first();

        $recentMemberships = DB::table('cooperative_memberships')
            ->join('users', 'users.id', '=', 'cooperative_memberships.user_id')
            ->join('cooperatives', 'cooperatives.id', '=', 'cooperative_memberships.cooperative_id')
            ->where('cooperative_memberships.status', 'active')
            ->selectRaw("
                'ushirika' as activity_type,
                users.name as title,
                cooperatives.name as detail,
                cooperative_memberships.created_at as occurred_at
            ")
            ->latest('cooperative_memberships.created_at')
            ->limit(5)
            ->get();

        $recentHarvests = DB::table('harvest_contributions')
            ->join('users', 'users.id', '=', 'harvest_contributions.farmer_id')
            ->join('cooperatives', 'cooperatives.id', '=', 'harvest_contributions.cooperative_id')
            ->whereNull('harvest_contributions.deleted_at')
            ->selectRaw("
                'mavuno' as activity_type,
                users.name as title,
                CONCAT(harvest_contributions.product, ' · ', cooperatives.name) as detail,
                harvest_contributions.created_at as occurred_at
            ")
            ->latest('harvest_contributions.created_at')
            ->limit(5)
            ->get();

        $recentDiscussions = DB::table('forum_posts')
            ->selectRaw("
                'kijiwe' as activity_type,
                author_name as title,
                forum_posts.title as detail,
                created_at as occurred_at
            ")
            ->latest('created_at')
            ->limit(5)
            ->get();

        $activities = $recentMemberships
            ->concat($recentHarvests)
            ->concat($recentDiscussions)
            ->sortByDesc('occurred_at')
            ->take(12)
            ->values();

        return response()->json([
            'data' => [
                'farmers_count' => User::whereIn('role', ['farmer', 'user'])->count(),
                'collectors_count' => User::where('role', 'collector')->count(),
                'verified_cooperatives_count' => Cooperative::where('verification_status', 'verified')->count(),
                'total_bags' => round((float) ($contributions->total_bags ?? 0), 2),
                'estimated_value_tzs' => round((float) ($contributions->estimated_value ?? 0), 2),
                'latest_kcp_recorded_at' => KcpCropPrice::max('recorded_at'),
                'recent_activities' => $activities,
            ],
        ]);
    }

    public function users(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:120',
            'role' => ['nullable', Rule::in(['admin', 'farmer', 'collector', 'bwana_shamba'])],
            'region' => 'nullable|string|max:120',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $userQuery = User::query()
            ->with(['cooperativeMemberships' => function ($query) {
                $query->whereIn('status', ['pending', 'active'])
                    ->with('cooperative:id,name,region')
                    ->latest('decided_at');
            }])
            ->when($validated['q'] ?? null, function ($query, $term) {
                $query->where(function ($builder) use ($term) {
                    $builder->where('name', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%")
                        ->orWhere('phone', 'like', "%{$term}%");
                });
            })
            ->when($validated['role'] ?? null, function ($query, $role) {
                if ($role === 'farmer') {
                    $query->whereIn('role', ['farmer', 'user']);
                } else {
                    $query->where('role', $role);
                }
            });

        if ($validated['region'] ?? null) {
            if (! Schema::hasColumn('users', 'region')) {
                throw ValidationException::withMessages([
                    'region' => ['Kichujio cha mkoa hakipatikani hadi safu ya mkoa iongezwe kwenye hifadhidata.'],
                ]);
            }
            $userQuery->where('region', $validated['region']);
        }

        $users = $userQuery
            ->latest()
            ->paginate($validated['per_page'] ?? 25);

        $users->getCollection()->transform(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'region' => $user->region,
            'role' => $user->role,
            'is_active' => (bool) $user->is_active,
            'created_at' => $user->created_at,
            'cooperatives' => $user->cooperativeMemberships
                ->filter(fn (CooperativeMembership $membership) => $membership->cooperative !== null)
                ->unique(fn (CooperativeMembership $membership) => $membership->cooperative?->id)
                ->values()
                ->map(fn (CooperativeMembership $membership) => [
                    'id' => $membership->cooperative?->id,
                    'name' => $membership->cooperative?->name ?? 'Hajajiunga na kikundi',
                    'region' => $membership->cooperative?->region,
                    'status' => $membership->status,
                ]),
        ]);

        return response()->json(['data' => $users]);
    }

    public function verifiedCooperatives()
    {
        return response()->json([
            'data' => Cooperative::query()
                ->where('verification_status', 'verified')
                ->orderBy('name')
                ->get(['id', 'name', 'region']),
        ]);
    }

    public function assignRole(Request $request, User $user)
    {
        $validated = $request->validate([
            'role' => ['required', Rule::in(['farmer', 'collector'])],
            'cooperative_id' => [
                Rule::requiredIf(fn () => $request->input('role') === 'collector'),
                'nullable',
                'integer',
                'exists:cooperatives,id',
            ],
        ]);

        abort_if($user->role === 'admin', 403, 'Jukumu la msimamizi haliwezi kubadilishwa hapa.');

        $updated = DB::transaction(function () use ($request, $user, $validated) {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($lockedUser->role === 'admin') {
                throw ValidationException::withMessages([
                    'role' => ['Akaunti za wasimamizi haziwezi kubadilishwa kupitia jukumu hili.'],
                ]);
            }

            if ($validated['role'] === 'collector') {
                $cooperative = Cooperative::query()
                    ->whereKey($validated['cooperative_id'])
                    ->where('verification_status', 'verified')
                    ->lockForUpdate()
                    ->first();
                if (! $cooperative) {
                    throw ValidationException::withMessages([
                        'cooperative_id' => ['Chagua ushirika uliothibitishwa.'],
                    ]);
                }

                CooperativeMembership::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('role', 'collector')
                    ->where('cooperative_id', '!=', $cooperative->id)
                    ->whereIn('status', ['pending', 'active'])
                    ->update(['role' => 'member', 'updated_at' => now()]);

                $membership = CooperativeMembership::query()
                    ->where('cooperative_id', $cooperative->id)
                    ->where('user_id', $lockedUser->id)
                    ->whereIn('status', ['pending', 'active'])
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if (! $membership) {
                    $membership = CooperativeMembership::query()
                        ->where('cooperative_id', $cooperative->id)
                        ->where('user_id', $lockedUser->id)
                        ->latest('id')
                        ->lockForUpdate()
                        ->first();
                }

                if ($membership) {
                    $hasAcceptedRules = $membership->acceptances()->exists();
                    $membershipStatus = $membership->status === 'active' && $hasAcceptedRules
                        ? 'active'
                        : 'pending';
                    $membership->update([
                        'status' => $membershipStatus,
                        'role' => 'collector',
                        'decided_by' => $membershipStatus === 'active' ? $membership->decided_by : null,
                        'decided_at' => $membershipStatus === 'active' ? $membership->decided_at : null,
                        'requested_at' => $membershipStatus === 'active' ? $membership->requested_at : now(),
                        'left_at' => null,
                    ]);
                } else {
                    CooperativeMembership::create([
                        'cooperative_id' => $cooperative->id,
                        'user_id' => $lockedUser->id,
                        'status' => 'pending',
                        'role' => 'collector',
                        'requested_at' => now(),
                    ]);
                }
            } else {
                CooperativeMembership::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('role', 'collector')
                    ->whereIn('status', ['pending', 'active'])
                    ->update(['role' => 'member', 'updated_at' => now()]);
            }

            $lockedUser->role = $validated['role'];
            $lockedUser->save();

            return $lockedUser;
        });

        return response()->json([
            'data' => [
                'id' => $updated->id,
                'role' => $updated->role,
            ],
        ]);
    }

    public function setUserStatus(Request $request, User $user)
    {
        $validated = $request->validate(['is_active' => 'required|boolean']);
        abort_if($user->id === $request->user()->id, 403, 'Huwezi kusimamisha akaunti yako mwenyewe.');
        abort_if($user->role === 'admin', 403, 'Hali ya akaunti za wasimamizi haiwezi kubadilishwa hapa.');

        DB::transaction(function () use ($user, $validated) {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedUser->role === 'admin', 403, 'Hali ya akaunti za wasimamizi haiwezi kubadilishwa hapa.');

            $lockedUser->is_active = (bool) $validated['is_active'];
            $lockedUser->save();
            if (! $lockedUser->is_active) {
                $lockedUser->tokens()->delete();
            }
        });

        return response()->json(['data' => ['id' => $user->id, 'is_active' => (bool) $validated['is_active']]]);
    }

    public function communities()
    {
        $members = DB::table('kijiwe_community_memberships')
            ->select('community_id')
            ->selectRaw('count(*) as member_count')
            ->groupBy('community_id');
        $posts = DB::table('forum_posts')
            ->whereNotNull('community_id')
            ->select('community_id')
            ->selectRaw('count(*) as discussion_count')
            ->groupBy('community_id');

        $communities = DB::table('kijiwe_communities')
            ->leftJoinSub($members, 'member_totals', 'member_totals.community_id', '=', 'kijiwe_communities.id')
            ->leftJoinSub($posts, 'post_totals', 'post_totals.community_id', '=', 'kijiwe_communities.id')
            ->select('kijiwe_communities.*')
            ->selectRaw('coalesce(member_totals.member_count, 0) as member_count')
            ->selectRaw('coalesce(post_totals.discussion_count, 0) as discussion_count')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $communities]);
    }

    public function storeCommunity(Request $request)
    {
        $validated = $this->validateCommunity($request);
        $id = DB::transaction(function () use ($validated) {
            $data = $this->communityData($validated);

            return DB::table('kijiwe_communities')->insertGetId($data + [
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json([
            'data' => DB::table('kijiwe_communities')->where('id', $id)->first(),
        ], 201);
    }

    public function updateCommunity(Request $request, int $communityId)
    {
        $validated = $this->validateCommunity($request, $communityId);
        DB::transaction(function () use ($validated, $communityId) {
            $community = DB::table('kijiwe_communities')
                ->where('id', $communityId)
                ->lockForUpdate()
                ->firstOrFail();
            DB::table('kijiwe_communities')
                ->where('id', $communityId)
                ->update($this->communityData($validated, $community) + ['updated_at' => now()]);
        });

        return response()->json([
            'data' => DB::table('kijiwe_communities')->where('id', $communityId)->first(),
        ]);
    }

    public function deleteCommunity(int $communityId)
    {
        $community = DB::table('kijiwe_communities')->where('id', $communityId)->firstOrFail();
        DB::transaction(function () use ($community) {
            DB::table('kijiwe_communities')->where('id', $community->id)->lockForUpdate()->firstOrFail();
            DB::table('kijiwe_communities')->where('id', $community->id)->delete();
        });

        return response()->json(['message' => 'Jamii imeondolewa.']);
    }

    public function deleteDiscussion(int $postId)
    {
        $post = DB::table('forum_posts')->where('id', $postId)->firstOrFail();
        DB::transaction(function () use ($post) {
            DB::table('forum_posts')->where('id', $post->id)->lockForUpdate()->first();
            DB::table('forum_posts')->where('id', $post->id)->delete();
        });

        return response()->json(['message' => 'Mjadala umeondolewa.']);
    }

    public function deleteComment(int $replyId)
    {
        DB::transaction(function () use ($replyId) {
            $reply = DB::table('forum_replies')->where('id', $replyId)->lockForUpdate()->firstOrFail();
            DB::table('forum_posts')->where('id', $reply->post_id)->lockForUpdate()->firstOrFail();
            DB::table('forum_replies')->where('id', $replyId)->delete();
            DB::table('forum_posts')
                ->where('id', $reply->post_id)
                ->where('replies_count', '>', 0)
                ->decrement('replies_count');
        });

        return response()->json(['message' => 'Maoni yameondolewa.']);
    }

    public function moderation()
    {
        $discussions = DB::table('forum_posts')
            ->leftJoin('kijiwe_communities', 'kijiwe_communities.id', '=', 'forum_posts.community_id')
            ->select(
                'forum_posts.id',
                'forum_posts.title',
                'forum_posts.content',
                'forum_posts.author_name',
                'forum_posts.replies_count',
                'forum_posts.likes_count',
                'forum_posts.created_at',
                'kijiwe_communities.name as community_name'
            )
            ->orderByDesc('forum_posts.created_at')
            ->limit(100)
            ->get();
        $comments = DB::table('forum_replies')
            ->join('forum_posts', 'forum_posts.id', '=', 'forum_replies.post_id')
            ->select(
                'forum_replies.id',
                'forum_replies.post_id',
                'forum_replies.content',
                'forum_replies.author_name',
                'forum_replies.created_at',
                'forum_posts.title as discussion_title'
            )
            ->orderByDesc('forum_replies.created_at')
            ->limit(150)
            ->get();

        return response()->json(['discussions' => $discussions, 'comments' => $comments]);
    }

    public function experts(Request $request)
    {
        $query = DB::table('users')
            ->leftJoin('kijiwe_expert_profiles', 'kijiwe_expert_profiles.user_id', '=', 'users.id')
            ->whereNotNull('kijiwe_expert_profiles.user_id')
            ->select(
                'users.id',
                'users.name',
                'users.email',
                'users.phone',
                'users.is_verified_agronomist',
                'kijiwe_expert_profiles.specialty',
                'kijiwe_expert_profiles.availability_status'
            );
        if (Schema::hasColumn('users', 'region')) {
            $query->addSelect('users.region');
        } else {
            $query->selectRaw('null as region');
        }

        $experts = $query->orderBy('users.name')->get()
            ->map(function ($expert) {
                $expert->is_verified_agronomist = (bool) $expert->is_verified_agronomist;

                return $expert;
            });
        $candidateQuery = User::query()
            ->whereIn('role', ['farmer', 'user'])
            ->whereNotIn('id', DB::table('kijiwe_expert_profiles')->select('user_id'))
            ->when($request->query('q'), function ($query, $term) {
                $query->where(function ($builder) use ($term) {
                    $builder->where('name', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%");
                });
            })
            ->select('id', 'name', 'email', 'phone');
        if (Schema::hasColumn('users', 'region')) {
            $candidateQuery->addSelect('region');
        } else {
            $candidateQuery->selectRaw('null as region');
        }
        $candidates = $candidateQuery
            ->orderBy('name')
            ->limit(50)
            ->get();

        return response()->json(['data' => $experts, 'candidates' => $candidates]);
    }

    public function saveExpert(Request $request, ?int $userId = null)
    {
        $validated = $request->validate([
            'user_id' => [Rule::requiredIf($userId === null), 'nullable', 'integer', 'exists:users,id'],
            'name' => 'required|string|max:100',
            'phone' => 'nullable|string|max:30',
            'region' => 'nullable|string|max:120',
            'specialty' => 'required|string|max:120',
            'availability_status' => ['nullable', Rule::in(['available', 'busy', 'offline'])],
            'is_verified_agronomist' => 'required|boolean',
        ]);
        $targetId = $userId ?? (int) $validated['user_id'];

        $expert = DB::transaction(function () use ($request, $validated, $targetId, $userId) {
            $user = User::query()->whereKey($targetId)->lockForUpdate()->firstOrFail();
            if ($userId === null && ! in_array($user->role, ['farmer', 'user'], true)) {
                throw ValidationException::withMessages([
                    'user_id' => ['Chagua akaunti ya mkulima ambayo bado haijaongezwa kama mtaalamu.'],
                ]);
            }
            if ($userId !== null && ! in_array($user->role, ['bwana_shamba', 'agronomist', 'extension_officer'], true)) {
                throw ValidationException::withMessages([
                    'user_id' => ['Akaunti hii haijasajiliwa kama mtaalamu.'],
                ]);
            }

            $user->name = $validated['name'];
            $user->phone = $validated['phone'] ?? null;
            if (Schema::hasColumn('users', 'region')) {
                $user->region = $validated['region'] ?? null;
            } elseif (! empty($validated['region'])) {
                throw ValidationException::withMessages([
                    'region' => ['Mkoa hauwezi kuhifadhiwa hadi safu ya mkoa iongezwe kwenye hifadhidata.'],
                ]);
            }
            $user->role = 'bwana_shamba';
            $user->is_verified_agronomist = (bool) $validated['is_verified_agronomist'];
            $user->save();

            $profile = DB::table('kijiwe_expert_profiles')->where('user_id', $user->id)->first();
            $profileData = [
                'specialty' => $validated['specialty'],
                'availability_status' => $validated['availability_status'] ?? null,
                'updated_at' => now(),
            ];
            if ($profile) {
                DB::table('kijiwe_expert_profiles')->where('user_id', $user->id)->update($profileData);
            } else {
                DB::table('kijiwe_expert_profiles')->insert($profileData + [
                    'user_id' => $user->id,
                    'created_at' => now(),
                ]);
            }

            return $user;
        });

        return response()->json(['data' => ['id' => $expert->id, 'name' => $expert->name]], $userId === null ? 201 : 200);
    }

    public function removeExpert(User $user)
    {
        abort_if($user->role === 'admin', 403, 'Akaunti za wasimamizi haziwezi kuondolewa kama wataalamu.');

        DB::transaction(function () use ($user) {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedUser->role === 'admin', 403, 'Akaunti za wasimamizi haziwezi kuondolewa kama wataalamu.');
            $lockedUser->is_verified_agronomist = false;
            if ($lockedUser->role === 'bwana_shamba') {
                $lockedUser->role = 'farmer';
            }
            $lockedUser->save();
            DB::table('kijiwe_expert_profiles')->where('user_id', $user->id)->delete();
        });

        return response()->json(['message' => 'Mtaalamu ameondolewa kwenye orodha.']);
    }

    public function prices(Request $request)
    {
        $term = $request->query('q');
        $kcpRows = KcpCropPrice::query()
            ->when($term, fn ($query, $value) => $query->where('crop_name', 'like', "%{$value}%")->orWhere('region', 'like', "%{$value}%"))
            ->orderByDesc('recorded_at')
            ->limit(100)
            ->get()
            ->map(fn (KcpCropPrice $row) => [
                'id' => 'kcp-'.$row->id,
                'crop' => $row->crop_name,
                'region' => $row->region,
                'market' => $row->region,
                'price_type' => $row->price_type,
                'price_per_kg' => match ($row->price_type) {
                    'farm_gate' => $row->farm_gate_price,
                    'retail' => $row->retail_price,
                    default => $row->wholesale_price,
                },
                'recorded_at' => $row->recorded_at?->toDateString(),
                'source_name' => $row->source_name,
                'record_source' => 'kcp',
                'editable' => false,
            ]);

        $marketRows = MarketPrice::query()
            ->when($term, fn ($query, $value) => $query->where('crop', 'like', "%{$value}%")->orWhere('region', 'like', "%{$value}%"))
            ->orderByRaw('COALESCE(recorded_at, price_date, updated_at, created_at) DESC')
            ->limit(100)
            ->get()
            ->map(fn (MarketPrice $row) => [
                'id' => $row->id,
                'crop' => $row->crop,
                'region' => $row->region,
                'market' => $row->market,
                'price_type' => $row->price_type ?: 'wholesale',
                'price_per_kg' => $row->price_per_kg,
                'recorded_at' => $row->recorded_at?->toDateString() ?: $row->price_date?->toDateString(),
                'source_name' => $row->source_name ?: $row->source,
                'record_source' => 'market',
                'editable' => $row->source === 'admin',
            ]);

        $records = $kcpRows->concat($marketRows)
            ->sortByDesc('recorded_at')
            ->take(150)
            ->values();

        return response()->json(['data' => $records]);
    }

    public function saveManualPrice(Request $request, ?MarketPrice $marketPrice = null)
    {
        $validated = $request->validate([
            'crop' => 'required|string|max:60',
            'region' => 'required|string|max:120',
            'market' => 'required|string|max:180',
            'district' => 'nullable|string|max:120',
            'price_type' => ['required', Rule::in(['farm_gate', 'retail'])],
            'price_per_kg' => 'required|numeric|min:0.01|max:10000000',
            'recorded_at' => 'required|date|before_or_equal:today',
        ]);

        $price = DB::transaction(function () use ($validated, $marketPrice) {
            $tier = $validated['price_type'];
            $marketKey = 'admin:'.substr(hash(
                'sha256',
                Str::lower($validated['region'].'|'.$validated['market'].'|'.$tier)
            ), 0, 60);
            $attributes = [
                'market_key' => $marketKey,
                'region' => $validated['region'],
                'market' => $validated['market'],
                'district' => $validated['district'] ?? null,
                'crop' => $validated['crop'],
                'price_per_kg' => $validated['price_per_kg'],
                'farm_gate_price' => $tier === 'farm_gate' ? $validated['price_per_kg'] : null,
                'retail_price' => $tier === 'retail' ? $validated['price_per_kg'] : null,
                'price_type' => $tier,
                'price_date' => $validated['recorded_at'],
                'recorded_at' => $validated['recorded_at'],
                'source' => 'admin',
                'source_name' => 'Usimamizi wa Jukwaa',
                'currency' => 'TZS',
            ];
            $duplicate = DB::table('market_prices')
                ->where('market_key', $marketKey)
                ->where('crop', $validated['crop'])
                ->where('price_date', $validated['recorded_at'])
                ->when($marketPrice, fn ($query) => $query->where('id', '!=', $marketPrice->id))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'recorded_at' => ['Tayari kuna bei ya aina hii kwa zao hili, soko hili na tarehe hii.'],
                ]);
            }

            if ($marketPrice) {
                $lockedPrice = MarketPrice::query()->whereKey($marketPrice->id)->lockForUpdate()->firstOrFail();
                if ($lockedPrice->source !== 'admin') {
                    abort(403, 'Bei zilizosawazishwa haziwezi kubadilishwa hapa.');
                }
                $lockedPrice->fill($attributes);
                $lockedPrice->save();

                return $lockedPrice;
            }

            return MarketPrice::updateOrCreate([
                'market_key' => $marketKey,
                'crop' => $validated['crop'],
                'price_date' => $validated['recorded_at'],
            ], $attributes);
        });

        return response()->json(['data' => $price], $marketPrice ? 200 : 201);
    }

    public function transportRates()
    {
        return response()->json([
            'data' => DB::table('transport_rates')
                ->orderByDesc('effective_at')
                ->orderBy('origin_region')
                ->orderBy('destination_region')
                ->get(),
        ]);
    }

    public function storeTransportRate(Request $request)
    {
        $validated = $this->validateTransportRate($request);
        $effectiveAt = now();
        $values = $this->transportRateData($validated, $effectiveAt);
        $id = DB::transaction(fn () => DB::table('transport_rates')->insertGetId($values + [
                'created_at' => now(),
                'updated_at' => now(),
            ]));

        return response()->json(['data' => DB::table('transport_rates')->where('id', $id)->first()], 201);
    }

    public function updateTransportRate(Request $request, int $rateId)
    {
        $validated = $this->validateTransportRate($request);
        DB::transaction(function () use ($validated, $rateId) {
            $rate = DB::table('transport_rates')->where('id', $rateId)->lockForUpdate()->firstOrFail();
            DB::table('transport_rates')->where('id', $rateId)->update(
                $this->transportRateData($validated, $rate->effective_at) + ['updated_at' => now()]
            );
        });

        return response()->json(['data' => DB::table('transport_rates')->where('id', $rateId)->first()]);
    }

    public function deleteTransportRate(int $rateId)
    {
        DB::transaction(function () use ($rateId) {
            DB::table('transport_rates')->where('id', $rateId)->lockForUpdate()->firstOrFail();
            DB::table('transport_rates')->where('id', $rateId)->delete();
        });

        return response()->json(['message' => 'Kiwango cha usafiri kimeondolewa.']);
    }

    public function syncKcpPrices()
    {
        try {
            $exitCode = Artisan::call('prices:sync-kcp');
            $output = trim(Artisan::output());
            if ($exitCode !== 0) {
                return response()->json([
                    'message' => $output ?: 'Usasishaji wa bei za KCP umeshindwa.',
                ], 503);
            }

            return response()->json([
                'message' => $output ?: 'Bei za KCP zimesasishwa.',
                'recorded_at' => KcpCropPrice::max('recorded_at'),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Usasishaji wa bei za KCP umeshindwa.'], 503);
        }
    }

    public function syncTfcCooperatives()
    {
        try {
            $exitCode = Artisan::call('cooperatives:sync-tfc');
            $output = trim(Artisan::output());
            if ($exitCode !== 0) {
                return response()->json([
                    'message' => $output ?: 'Usawazishaji wa orodha ya TFC umeshindwa.',
                ], 503);
            }

            return response()->json([
                'message' => $output ?: 'Orodha ya TFC imesawazishwa.',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Usawazishaji wa orodha ya TFC umeshindwa.'], 503);
        }
    }

    private function validateCommunity(Request $request, ?int $communityId = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:180',
            'short_name' => 'nullable|string|max:80',
            'slug' => 'nullable|string|max:120',
            'category' => 'required|string|max:80',
            'description' => 'required|string|max:3000',
            'image_url' => 'nullable|url|max:2048',
            'is_private' => 'required|boolean',
            'entry_fee_tzs' => 'nullable|integer|min:0|max:1000000000',
            'sort_order' => 'nullable|integer|min:0|max:65535',
        ]);
    }

    private function communityData(array $validated, ?object $existing = null): array
    {
        $slug = Str::slug($validated['slug'] ?? $validated['name']);
        $duplicate = DB::table('kijiwe_communities')
            ->where('slug', $slug)
            ->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'name' => ['Jina hili tayari linatumika kwa jamii nyingine.'],
            ]);
        }

        $isPrivate = (bool) $validated['is_private'];

        return [
            'name' => $validated['name'],
            'short_name' => $validated['short_name'] ?: Str::limit($validated['name'], 80, ''),
            'slug' => $slug,
            'category' => $validated['category'],
            'description' => $validated['description'],
            'image_url' => $validated['image_url'] ?? null,
            'is_private' => $isPrivate,
            'entry_fee_tzs' => $isPrivate ? ($validated['entry_fee_tzs'] ?? 0) : 0,
            'sort_order' => $validated['sort_order'] ?? ($existing->sort_order ?? 0),
        ];
    }

    private function validateTransportRate(Request $request): array
    {
        return $request->validate([
            'origin_region' => 'required|string|max:120',
            'destination_region' => 'required|string|max:120|different:origin_region',
            'cost_per_bag' => 'required|numeric|min:0|max:100000000',
            'transit_days' => 'required|integer|min:0|max:365',
            'settlement_days' => 'required|integer|min:0|max:365',
            'source' => 'nullable|string|max:150',
        ]);
    }

    private function transportRateData(array $validated, $effectiveAt): array
    {
        $bagCost = round((float) $validated['cost_per_bag'], 2);

        return [
            'origin_region' => $validated['origin_region'],
            'destination_region' => $validated['destination_region'],
            'cost_per_bag' => $bagCost,
            'cost_per_kg' => round($bagCost / 100, 4),
            'transit_days' => $validated['transit_days'],
            'settlement_days' => $validated['settlement_days'],
            'source' => $validated['source'] ?? 'Usimamizi wa Jukwaa',
            'effective_at' => $effectiveAt,
        ];
    }
}
