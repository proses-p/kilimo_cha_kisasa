<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cooperative;
use App\Models\CooperativeMembership;
use App\Models\CooperativeOfficial;
use App\Models\CooperativeRuleAcceptance;
use App\Models\CooperativeRuleVersion;
use App\Services\PlatformNotificationService;
use App\Models\CooperativeVerificationAudit;
use App\Models\CooperativeVerificationDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CooperativeController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:180',
            'region' => 'nullable|string|max:120',
            'district' => 'nullable|string|max:120',
            'village' => 'nullable|string|max:160',
            'crop' => 'nullable|string|max:100',
            'latitude' => 'nullable|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
            'radius_km' => 'nullable|required_with:latitude,longitude|numeric|min:1|max:500',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $query = Cooperative::query()
            ->withCount(['memberships' => fn ($q) => $q->where('status', 'active')])
            ->with('currentRule')
            ->where('verification_status', 'verified');

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(fn ($q) => $q
                ->where('name', 'ilike', "%{$search}%")
                ->orWhere('registration_number', 'ilike', "%{$search}%"));
        }
        foreach (['region', 'district', 'village'] as $field) {
            if (!empty($validated[$field])) {
                $query->where($field, 'ilike', "%{$validated[$field]}%");
            }
        }
        if (!empty($validated['crop'])) {
            $crop = $validated['crop'];
            $query->whereRaw('EXISTS (SELECT 1 FROM jsonb_array_elements_text(primary_crops::jsonb) AS crop(value) WHERE lower(crop.value) LIKE ?)', ['%'.strtolower($crop).'%']);
        }
        if (!empty($validated['latitude']) && !empty($validated['longitude'])) {
            $latitude = (float) $validated['latitude'];
            $longitude = (float) $validated['longitude'];
            $radius = (float) ($validated['radius_km'] ?? 100);
            $query->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->whereRaw(
                    '(6371 * acos(LEAST(1.0, cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude))))) <= ?',
                    [$latitude, $longitude, $latitude, $radius]
                )
                ->select('*')
                ->selectRaw(
                    '(6371 * acos(LEAST(1.0, cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude))))) AS distance_km',
                    [$latitude, $longitude, $latitude]
                )
                ->orderBy('distance_km');
        } else {
            $query->latest();
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate(
                (int) ($validated['per_page'] ?? 25),
                ['*'],
                'page',
                (int) ($validated['page'] ?? 1)
            ),
        ]);
    }

    public function show(Cooperative $cooperative)
    {
        if ($cooperative->verification_status !== 'verified') {
            abort(404);
        }

        $cooperative->load([
            'currentRule',
            'officials' => fn ($q) => $q->where('status', 'active')->select('id', 'cooperative_id', 'user_id', 'role', 'status', 'appointed_at'),
        ]);
        $cooperative->loadCount(['memberships' => fn ($q) => $q->where('status', 'active')]);

        return response()->json(['success' => true, 'data' => $cooperative]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $validated = $request->validate([
            'name' => 'required|string|max:180',
            'description' => 'nullable|string|max:5000',
            'registration_number' => 'nullable|string|max:100',
            'region' => 'required|string|max:120',
            'district' => 'required|string|max:120',
            'village' => 'required|string|max:160',
            'address' => 'nullable|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'primary_crops' => 'nullable|array|max:50',
            'primary_crops.*' => 'string|max:100',
            'chairperson_name' => 'required|string|max:150',
            'chairperson_title' => 'required|string|max:100',
            'chairperson_phone' => 'nullable|string|max:30',
            'contact_email' => 'nullable|email|max:150',
            'contact_phone' => 'nullable|string|max:30',
            'proposed_membership_rules' => 'required|string|min:20|max:10000',
            'rule_title' => 'nullable|string|max:180',
            'development_fund_percent' => 'required|numeric|min:0|max:100',
            'default_bag_weight_kg' => 'nullable|numeric|min:0.001|max:1000',
            'chairperson_signature' => 'required|file|mimes:jpeg,png,webp|max:5120',
        ]);

        $cooperative = DB::transaction(function () use ($request, $validated) {
            $signaturePath = $request->file('chairperson_signature')
                ->store('cooperatives/signatures', 'public');

            $cooperative = Cooperative::create([
                ...$validated,
                'description' => $validated['description'] ?? 'Ushirika wa kilimo unaofanya kazi pamoja.',
                'source' => 'Admin registration',
                'chairperson_signature_path' => Storage::disk('public')->url($signaturePath),
                'verification_status' => 'pending_verification',
                'submitted_by' => $request->user()->id,
                'verified_by' => null,
                'verified_at' => null,
            ]);

            $rule = CooperativeRuleVersion::create([
                'cooperative_id' => $cooperative->id,
                'created_by' => $request->user()->id,
                'version' => 1,
                'title' => $validated['rule_title'] ?? 'Sheria za mwanachama',
                'rules' => $validated['proposed_membership_rules'],
                'effective_at' => now(),
            ]);

            $this->audit($request, 'cooperative.submitted', $cooperative->id, [
                'name' => $cooperative->name,
                'rule_version' => $rule->version,
                'created_by' => 'admin',
                'initial_status' => 'pending_verification',
            ]);

            return $cooperative;
        });

        return response()->json([
            'success' => true,
            'message' => 'Ushirika umesajiliwa na unasubiri ukaguzi.',
            'data' => $cooperative->load('currentRule'),
        ], 201);
    }

    public function mine(Request $request)
    {
        $validated = $request->validate([
            'cooperative_id' => 'nullable|integer',
        ]);

        $memberships = CooperativeMembership::query()
            ->where('user_id', $request->user()->id)
            ->with(['cooperative' => fn ($q) => $q->with('currentRule')])
            ->latest('requested_at')
            ->paginate(25);

        $allCooperatives = Cooperative::query()
            ->where('verification_status', 'verified')
            ->with('currentRule')
            ->orderBy('name')
            ->get()
            ->map(fn (Cooperative $cooperative) => [
                'id' => $cooperative->id,
                'name' => $cooperative->name,
                'description' => $cooperative->description,
                'region' => $cooperative->region,
                'district' => $cooperative->district,
                'village' => $cooperative->village,
                'primary_crops' => $cooperative->primary_crops ?? [],
                'rules' => $cooperative->currentRule?->rules
                    ?? $cooperative->proposed_membership_rules,
                'current_rule' => $cooperative->currentRule,
                'chairperson_name' => $cooperative->chairperson_name,
                'chairperson_title' => $cooperative->chairperson_title,
                'chairperson_signature_path' => $cooperative->chairperson_signature_path,
                'signature_url' => $cooperative->chairperson_signature_path,
                'cover_image_path' => $cooperative->cover_image_path,
                'default_bag_weight_kg' => $cooperative->default_bag_weight_kg,
                'verification_status' => $cooperative->verification_status,
            ])
            ->values();

        $joinedCooperativeIds = CooperativeMembership::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->whereNull('left_at')
            ->whereHas('cooperative', fn ($query) => $query->where('verification_status', 'verified'))
            ->distinct()
            ->orderBy('cooperative_id')
            ->pluck('cooperative_id')
            ->map(fn ($id) => (int) $id)
            ->values();

        $requestedCooperativeId = isset($validated['cooperative_id'])
            ? (int) $validated['cooperative_id']
            : null;
        if ($requestedCooperativeId !== null && ! $joinedCooperativeIds->contains($requestedCooperativeId)) {
            abort(403, 'Hujajiunga na ushirika uliochaguliwa.');
        }

        $activeCooperativeId = $requestedCooperativeId
            ?? $joinedCooperativeIds->first();
        $activeCooperative = $allCooperatives->firstWhere('id', $activeCooperativeId);

        $submitted = Cooperative::query()
            ->where('submitted_by', $request->user()->id)
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'memberships' => $memberships,
                'submitted' => $submitted,
                'all_cooperatives' => $allCooperatives,
                'joined_cooperative_ids' => $joinedCooperativeIds,
                'active_cooperative' => $activeCooperative,
            ],
        ]);
    }

    public function requestMembership(Request $request, Cooperative $cooperative)
    {
        abort_unless(
            in_array($request->user()->role, ['farmer', 'user'], true),
            403,
            'Wakulima pekee wanaweza kujiunga na ushirika.',
        );

        $validated = $request->validate([
            'rule_version_id' => 'required|integer',
        ]);

        if ($cooperative->verification_status !== 'verified') {
            throw ValidationException::withMessages([
                'cooperative' => ['Ushirika huu bado haujahakikiwa.'],
            ]);
        }

        $membership = DB::transaction(function () use ($request, $cooperative, $validated) {
            $cooperative = Cooperative::query()->whereKey($cooperative->id)->lockForUpdate()->firstOrFail();
            $rule = CooperativeRuleVersion::query()
                ->where('cooperative_id', $cooperative->id)
                ->whereKey($validated['rule_version_id'])
                ->first();

            if (!$rule) {
                throw ValidationException::withMessages([
                    'rule_version_id' => ['Toleo la sheria halipo.'],
                ]);
            }

            $current = $cooperative->ruleVersions()->latest('version')->first();
            if (!$current || (int) $current->id !== (int) $rule->id) {
                throw ValidationException::withMessages([
                    'rule_version_id' => ['Lazima ukubali toleo la hivi karibuni la sheria.'],
                ]);
            }

            $existing = CooperativeMembership::query()
                ->where('cooperative_id', $cooperative->id)
                ->where('user_id', $request->user()->id)
                ->whereIn('status', ['pending', 'active'])
                ->first();

            if ($existing?->status === 'active') {
                throw ValidationException::withMessages([
                    'membership' => ['Tayari una uanachama hai katika ushirika huu.'],
                ]);
            }

            if ($existing) {
                $membership = $existing;
                $membership->update([
                    'status' => 'active',
                    'decided_by' => $request->user()->id,
                    'decided_at' => now(),
                    'decision_notes' => 'Uanachama umeanza baada ya kukubali sheria.',
                ]);
            } else {
                $membership = CooperativeMembership::create([
                    'cooperative_id' => $cooperative->id,
                    'user_id' => $request->user()->id,
                    'status' => 'active',
                    'role' => 'member',
                    'requested_at' => now(),
                    'decided_by' => $request->user()->id,
                    'decided_at' => now(),
                    'decision_notes' => 'Uanachama umeanza baada ya kukubali sheria.',
                ]);
            }

            CooperativeRuleAcceptance::create([
                'membership_id' => $membership->id,
                'cooperative_rule_version_id' => $rule->id,
                'user_id' => $request->user()->id,
                'accepted_at' => now(),
                'accepted_ip_hash' => $this->ipHash($request),
            ]);

            $this->audit($request, 'membership.requested', $membership->id, [
                'cooperative_id' => $cooperative->id,
                'rule_version_id' => $rule->id,
            ]);

            return $membership;
        });

        $memberName = $request->user()->name;
        PlatformNotificationService::notifyAdmins(
            'Mwanachama Mpya Amejiunga na Ushirika',
            "{$memberName} amejiunga na {$cooperative->name}.",
            'cooperative_member_joined',
            '/admin/cooperatives',
        );
        PlatformNotificationService::notifyCooperativeCollectors(
            (int) $cooperative->id,
            'Mwanachama Mpya Amejiunga Kituoni Kwako',
            "{$memberName} amejiunga na ushirika wa {$cooperative->name}.",
            'cooperative_member_joined',
            '/collector',
        );

        return response()->json([
            'success' => true,
            'message' => 'Ombi la uanachama limewasilishwa.',
            'data' => $membership,
        ], 201);
    }

    public function membershipDecision(Request $request, Cooperative $cooperative, CooperativeMembership $membership)
    {
        $this->authorizeCooperative($request, 'manageOfficials', $cooperative);

        abort_unless((int) $membership->cooperative_id === (int) $cooperative->id, 404);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'rejected', 'suspended'])],
            'decision_notes' => 'nullable|string|max:2000',
            'role' => 'nullable|in:member,chairperson,secretary,treasurer,official',
        ]);

        $membership = DB::transaction(function () use ($request, $membership, $validated) {
            $locked = CooperativeMembership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, ['pending', 'active', 'suspended'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Hali hii ya uanachama haiwezi kubadilishwa.'],
                ]);
            }

            if ($validated['status'] === 'active') {
                $currentRuleId = CooperativeRuleVersion::query()
                    ->where('cooperative_id', $locked->cooperative_id)
                    ->orderByDesc('version')
                    ->value('id');
                $hasCurrentAcceptance = $locked->acceptances()
                    ->where('cooperative_rule_version_id', $currentRuleId)
                    ->exists();
                if (!$hasCurrentAcceptance) {
                    throw ValidationException::withMessages([
                        'status' => ['Mwanachama lazima akubali toleo la sasa la sheria kabla ya kuanza uanachama.'],
                    ]);
                }
            }

            $locked->update([
                'status' => $validated['status'],
                'role' => $validated['role'] ?? $locked->role,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
                'decision_notes' => $validated['decision_notes'] ?? null,
            ]);

            if (in_array($validated['status'], ['rejected', 'suspended', 'left'], true)) {
                CooperativeOfficial::where('membership_id', $locked->id)
                    ->where('status', 'active')
                    ->update(['status' => 'ended', 'ended_at' => now()]);
            }

            $this->audit($request, 'membership.status_changed', $locked->id, [
                'status' => $locked->status,
                'role' => $locked->role,
            ]);

            return $locked;
        });

        return response()->json(['success' => true, 'data' => $membership]);
    }

    public function leaveMembership(Request $request, CooperativeMembership $membership)
    {
        abort_unless((int) $membership->user_id === (int) $request->user()->id, 403);

        $membership = DB::transaction(function () use ($request, $membership) {
            $locked = CooperativeMembership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, ['pending', 'active', 'suspended'], true)) {
                throw ValidationException::withMessages([
                    'membership' => ['Uanachama huu tayari umeondolewa au hauwezi kuondolewa.'],
                ]);
            }
            $locked->update([
                'status' => 'left',
                'left_at' => now(),
            ]);
            CooperativeOfficial::where('membership_id', $locked->id)
                ->where('status', 'active')
                ->update(['status' => 'ended', 'ended_at' => now()]);
            $this->audit($request, 'membership.left', $locked->id, []);
            return $locked;
        });

        return response()->json(['success' => true, 'message' => 'Umeondoka katika ushirika.', 'data' => $membership]);
    }

    public function members(Request $request, Cooperative $cooperative)
    {
        $this->authorizeCooperative($request, 'manageOfficials', $cooperative);

        return response()->json([
            'success' => true,
            'data' => $cooperative->memberships()
                ->with(['user:id,name,email,phone', 'acceptances'])
                ->latest('requested_at')
                ->paginate(25),
        ]);
    }

    public function appointOfficial(Request $request, Cooperative $cooperative)
    {
        $this->authorizeCooperative($request, 'manageOfficials', $cooperative);

        $validated = $request->validate([
            'membership_id' => 'required|integer',
            'role' => 'required|in:chairperson,secretary,treasurer,official',
        ]);

        $official = DB::transaction(function () use ($request, $cooperative, $validated) {
            $membership = CooperativeMembership::query()
                ->whereKey($validated['membership_id'])
                ->where('cooperative_id', $cooperative->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (!$membership) {
                throw ValidationException::withMessages([
                    'membership_id' => ['Mwanachama anayeteuliwa lazima awe na uanachama hai.'],
                ]);
            }

            $official = CooperativeOfficial::firstOrCreate([
                'cooperative_id' => $cooperative->id,
                'membership_id' => $membership->id,
                'user_id' => $membership->user_id,
                'role' => $validated['role'],
            ], [
                'status' => 'active',
                'appointed_by' => $request->user()->id,
                'appointed_at' => now(),
            ]);

            $membership->update([
                'role' => $validated['role'],
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ]);

            $this->audit($request, 'cooperative.official_appointed', $official->id, [
                'cooperative_id' => $cooperative->id,
                'user_id' => $membership->user_id,
                'role' => $validated['role'],
            ]);

            return $official;
        });

        return response()->json(['success' => true, 'data' => $official], 201);
    }

    public function storeDocument(Request $request, Cooperative $cooperative)
    {
        $this->authorizeCooperative($request, 'registerDocument', $cooperative);

        $validated = $request->validate([
            'document_type' => 'required|in:registration_certificate,constitution,leadership_proof,identity_document,bank_record,other',
            'title' => 'required|string|max:180',
            'document' => 'required|file|mimes:pdf,jpeg,png,webp|max:10240',
        ]);

        $document = DB::transaction(function () use ($request, $cooperative, $validated) {
            $file = $request->file('document');
            $path = $file->store("cooperatives/{$cooperative->id}", 'local');
            if (!$path) {
                throw ValidationException::withMessages(['document' => ['Imeshindikana kuhifadhi hati.']]);
            }

            $document = CooperativeVerificationDocument::create([
                'cooperative_id' => $cooperative->id,
                'uploaded_by' => $request->user()->id,
                'document_type' => $validated['document_type'],
                'title' => $validated['title'],
                'file_path' => $path,
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'file_size' => $file->getSize() ?: 0,
            ]);

            $this->audit($request, 'cooperative.document_uploaded', $document->id, [
                'cooperative_id' => $cooperative->id,
                'document_type' => $document->document_type,
            ]);
            return $document;
        });

        return response()->json(['success' => true, 'data' => $document], 201);
    }

    public function downloadDocument(Request $request, CooperativeVerificationDocument $document)
    {
        $cooperative = $document->cooperative;
        $this->authorizeCooperative($request, 'registerDocument', $cooperative);

        if (!Storage::disk('local')->exists($document->file_path)) {
            abort(404, 'Hati haipatikani.');
        }

        return Storage::disk('local')->download(
            $document->file_path,
            basename($document->file_path),
            ['Content-Type' => $document->mime_type]
        );
    }

    public function storeRule(Request $request, Cooperative $cooperative)
    {
        $this->authorizeCooperative($request, 'manageRules', $cooperative);

        $validated = $request->validate([
            'title' => 'required|string|max:180',
            'rules' => 'required|string|min:20|max:10000',
        ]);

        $rule = DB::transaction(function () use ($request, $cooperative, $validated) {
            $cooperative = Cooperative::query()->whereKey($cooperative->id)->lockForUpdate()->firstOrFail();
            $next = (int) ($cooperative->ruleVersions()->max('version') ?? 0) + 1;
            $rule = CooperativeRuleVersion::create([
                'cooperative_id' => $cooperative->id,
                'created_by' => $request->user()->id,
                'version' => $next,
                'title' => $validated['title'],
                'rules' => $validated['rules'],
                'effective_at' => now(),
            ]);
            $this->audit($request, 'cooperative.rule_version_created', $rule->id, [
                'cooperative_id' => $cooperative->id,
                'version' => $next,
            ]);
            return $rule;
        });

        return response()->json(['success' => true, 'data' => $rule], 201);
    }

    public function adminIndex(Request $request)
    {
        $validated = $request->validate([
            'status' => 'nullable|in:pending_verification,under_review,verified,rejected,suspended',
            'q' => 'nullable|string|max:120',
            'region' => 'nullable|string|max:120',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = Cooperative::query()->withCount('memberships');
        $query
            ->when($validated['status'] ?? null, fn ($builder, $status) => $builder->where('verification_status', $status))
            ->when($validated['region'] ?? null, fn ($builder, $region) => $builder->where('region', 'like', "%{$region}%"))
            ->when($validated['q'] ?? null, function ($builder, $term) {
                $builder->where(function ($search) use ($term) {
                    $search->where('name', 'like', "%{$term}%")
                        ->orWhere('registration_number', 'like', "%{$term}%")
                        ->orWhere('district', 'like', "%{$term}%");
                });
            });

        return response()->json([
            'success' => true,
            'data' => $query->latest()->paginate($validated['per_page'] ?? 25),
        ]);
    }

    public function update(Request $request, Cooperative $cooperative)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:180',
            'description' => 'nullable|string|max:5000',
            'registration_number' => 'nullable|string|max:100',
            'region' => 'sometimes|required|string|max:120',
            'district' => 'sometimes|required|string|max:120',
            'village' => 'sometimes|required|string|max:160',
            'address' => 'nullable|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'primary_crops' => 'nullable|array|max:50',
            'primary_crops.*' => 'string|max:100',
            'chairperson_name' => 'sometimes|required|string|max:150',
            'chairperson_title' => 'sometimes|required|string|max:100',
            'chairperson_phone' => 'nullable|string|max:30',
            'contact_email' => 'nullable|email|max:150',
            'contact_phone' => 'nullable|string|max:30',
            'proposed_membership_rules' => 'sometimes|required|string|min:20|max:10000',
            'development_fund_percent' => 'sometimes|required|numeric|min:0|max:100',
            'default_bag_weight_kg' => 'nullable|numeric|min:0.001|max:1000',
            'chairperson_signature' => 'nullable|file|mimes:jpeg,png,webp|max:5120',
        ]);

        $cooperative = DB::transaction(function () use ($request, $cooperative, $validated) {
            $locked = Cooperative::query()->whereKey($cooperative->id)->lockForUpdate()->firstOrFail();

            if ($request->hasFile('chairperson_signature')) {
                $signaturePath = $request->file('chairperson_signature')
                    ->store('cooperatives/signatures', 'public');
                $locked->chairperson_signature_path = Storage::disk('public')->url($signaturePath);
            }

            $fillable = collect($validated)->except([
                'chairperson_signature',
                'proposed_membership_rules',
            ])->all();
            $locked->fill($fillable);
            $locked->save();

            if (!empty($validated['proposed_membership_rules'])) {
                $nextVersion = (int) ($locked->ruleVersions()->max('version') ?? 0) + 1;
                CooperativeRuleVersion::create([
                    'cooperative_id' => $locked->id,
                    'created_by' => $request->user()->id,
                    'version' => $nextVersion,
                    'title' => 'Sheria za mwanachama',
                    'rules' => $validated['proposed_membership_rules'],
                    'effective_at' => now(),
                ]);
            }

            $this->audit($request, 'cooperative.updated', $locked->id, [
                'updated_fields' => array_keys($fillable),
            ]);

            return $locked;
        });

        return response()->json(['success' => true, 'data' => $cooperative->load('currentRule')]);
    }

    public function destroy(Request $request, Cooperative $cooperative)
    {
        abort_unless($request->user()->isAdmin(), 403);

        DB::transaction(function () use ($request, $cooperative) {
            $locked = Cooperative::query()->whereKey($cooperative->id)->lockForUpdate()->firstOrFail();
            $this->audit($request, 'cooperative.removed', $locked->id, [
                'name' => $locked->name,
            ]);
            $locked->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Ushirika umeondolewa.',
        ]);
    }

    public function verificationDecision(Request $request, Cooperative $cooperative)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['under_review', 'verified', 'rejected', 'suspended'])],
            'notes' => 'nullable|string|max:3000',
        ]);

        $cooperative = DB::transaction(function () use ($request, $cooperative, $validated) {
            $locked = Cooperative::query()->whereKey($cooperative->id)->lockForUpdate()->firstOrFail();
            $from = $locked->verification_status;

            $updates = [
                'verification_status' => $validated['status'],
                'verification_notes' => $validated['notes'] ?? null,
            ];
            if ($validated['status'] === 'verified') {
                $updates['verified_by'] = $request->user()->id;
                $updates['verified_at'] = now();
                $updates['suspended_at'] = null;
            }
            if ($validated['status'] === 'suspended') {
                $updates['suspended_at'] = now();
            }
            $locked->update($updates);

            if ($validated['status'] === 'verified' && $locked->submitted_by) {
                $founderMembership = CooperativeMembership::query()
                    ->where('cooperative_id', $locked->id)
                    ->where('user_id', $locked->submitted_by)
                    ->where('role', 'chairperson')
                    ->first();

                if ($founderMembership) {
                    $founderMembership->update([
                        'status' => 'active',
                        'decided_by' => $request->user()->id,
                        'decided_at' => now(),
                    ]);

                    CooperativeOfficial::firstOrCreate([
                        'cooperative_id' => $locked->id,
                        'membership_id' => $founderMembership->id,
                        'user_id' => $locked->submitted_by,
                        'role' => 'chairperson',
                    ], [
                        'status' => 'active',
                        'appointed_by' => $request->user()->id,
                        'appointed_at' => now(),
                    ]);
                }
            }

            CooperativeVerificationAudit::create([
                'cooperative_id' => $locked->id,
                'actor_id' => $request->user()->id,
                'from_status' => $from,
                'to_status' => $validated['status'],
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
            ]);

            $this->audit($request, 'cooperative.verification_changed', $locked->id, [
                'from_status' => $from,
                'to_status' => $validated['status'],
            ]);

            return $locked;
        });

        return response()->json(['success' => true, 'data' => $cooperative]);
    }

    private function authorizeCooperative(Request $request, string $ability, Cooperative $cooperative): void
    {
        if (!Gate::forUser($request->user())->allows($ability, $cooperative)) {
            abort(403, 'Huna ruhusa ya kufanya operesheni hii.');
        }
    }

    private function ipHash(Request $request): string
    {
        return hash('sha256', (string) $request->ip());
    }

    private function audit(Request $request, string $action, int $entityId, array $metadata): void
    {
        DB::table('cooperative_audit_logs')->insert([
            'actor_id' => $request->user()?->id,
            'action' => $action,
            'entity_type' => str_starts_with($action, 'membership.') ? 'cooperative_membership' : 'cooperative',
            'entity_id' => $entityId,
            'metadata' => json_encode($metadata),
            'ip_hash' => $this->ipHash($request),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
