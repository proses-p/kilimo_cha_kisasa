<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BuyerProfile;
use App\Models\BuyerPurchaseRequest;
use App\Models\Cooperative;
use App\Models\CooperativeInventory;
use App\Models\CooperativeMarketplaceListing;
use App\Models\CooperativeMembership;
use App\Models\HarvestContribution;
use App\Models\KcpCropPrice;
use App\Models\MarketplaceTransaction;
use App\Services\GeminiService;
use App\Services\CooperativeProfitEngine;
use App\Services\PlatformNotificationService;
use App\Models\MarketPrice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CooperativeMarketplaceController extends Controller
{
    public function buyerProfile(Request $request)
    {
        $profile = BuyerProfile::where('user_id', $request->user()->id)->first();
        return response()->json(['success' => true, 'data' => $profile]);
    }

    public function registerBuyer(Request $request)
    {
        $validated = $request->validate([
            'business_name' => 'required|string|max:180',
            'registration_number' => 'nullable|string|max:100',
            'contact_person' => 'required|string|max:150',
            'business_category' => 'required|string|max:100',
            'region' => 'required|string|max:120',
            'district' => 'required|string|max:120',
            'address' => 'nullable|string|max:255',
            'phone' => 'required|string|max:30',
            'email' => 'nullable|email|max:150',
            'commodities' => 'nullable|array|max:50',
            'commodities.*' => 'string|max:100',
        ]);

        $profile = DB::transaction(function () use ($request, $validated) {
            $profile = BuyerProfile::updateOrCreate(
                ['user_id' => $request->user()->id],
                [
                    ...$validated,
                    'commodities' => isset($validated['commodities']) ? implode(', ', $validated['commodities']) : null,
                    'verification_status' => 'pending_verification',
                ]
            );
            return $profile;
        });

        return response()->json([
            'success' => true,
            'message' => 'Maelezo ya mnunuzi yamesajiliwa kwa ukaguzi.',
            'data' => $profile,
        ], 201);
    }

    public function verifyBuyer(Request $request, BuyerProfile $profile)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['under_review', 'verified', 'rejected', 'suspended'])],
            'notes' => 'nullable|string|max:3000',
        ]);
        $profile->update([
            'verification_status' => $validated['status'],
            'verification_notes' => $validated['notes'] ?? null,
            'verified_by' => $validated['status'] === 'verified' ? $request->user()->id : null,
            'verified_at' => $validated['status'] === 'verified' ? now() : null,
        ]);
        return response()->json(['success' => true, 'data' => $profile]);
    }

    public function adminBuyers(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $query = BuyerProfile::query()->with('user:id,name,email,phone');
        if ($request->filled('status')) {
            $query->where('verification_status', $request->string('status'));
        }
        return response()->json(['success' => true, 'data' => $query->latest()->paginate(25)]);
    }

    public function buyerDocument(Request $request)
    {
        $profile = BuyerProfile::where('user_id', $request->user()->id)->firstOrFail();
        $validated = $request->validate([
            'document_type' => 'required|string|max:80',
            'title' => 'required|string|max:180',
            'document' => 'required|file|mimes:pdf,jpeg,png,webp|max:10240',
        ]);
        $file = $request->file('document');
        $path = $file->store("buyers/{$profile->id}", 'local');
        $document = DB::table('buyer_verification_documents')->insertGetId([
            'buyer_profile_id' => $profile->id,
            'uploaded_by' => $request->user()->id,
            'document_type' => $validated['document_type'],
            'title' => $validated['title'],
            'file_path' => $path,
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'file_size' => $file->getSize() ?: 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json(['success' => true, 'data' => ['id' => $document]]);
    }

    public function contribute(Request $request, Cooperative $cooperative)
    {
        $this->requireActiveMember($request, $cooperative);
        $validated = $request->validate([
            'product' => 'required|string|max:120',
            'variety' => 'nullable|string|max:120',
            'quantity' => 'required|numeric|min:0.001',
            'unit' => 'required|in:kg,tonne,bag,crate,piece',
            'bag_weight_kg' => 'nullable|required_if:unit,bag|numeric|min:0.001',
            'quality' => 'nullable|string|max:60',
            'harvest_date' => 'required|date',
            'harvest_location' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:3000',
            'photo' => 'nullable|image|mimes:jpeg,png,webp|max:5120',
        ]);

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store("harvests/{$cooperative->id}", 'local');
        }

        $contribution = HarvestContribution::create([
            ...$validated,
            'cooperative_id' => $cooperative->id,
            'farmer_id' => $request->user()->id,
            'status' => 'submitted',
            'photo_path' => $photoPath,
        ]);
        DB::table('harvest_contribution_audits')->insert([
            'contribution_id' => $contribution->id,
            'actor_id' => $request->user()->id,
            'from_status' => null,
            'to_status' => 'submitted',
            'quantity_before' => null,
            'quantity_after' => $validated['quantity'],
            'verified_quantity_before' => null,
            'verified_quantity_after' => null,
            'notes' => 'Mavuno yaliwasilishwa.',
            'created_at' => now(),
        ]);

        app(CooperativeProfitEngine::class)->analyze($cooperative, $contribution->product);
        $contribution->refresh();
        $unitLabel = match ($contribution->unit) {
            'kg' => 'kg',
            'tonne' => 'tani',
            'bag' => 'magunia',
            'crate' => 'kreti',
            'piece' => 'vipande',
            default => $contribution->unit,
        };
        PlatformNotificationService::notifyCooperativeCollectors(
            (int) $cooperative->id,
            'Mzigo Mpya Unasubiri Uhakiki Ghalani',
            "{$request->user()->name} amewasilisha ".number_format((float) $contribution->quantity, 2)." {$unitLabel} za {$contribution->product}.",
            'harvest_submitted',
            '/collector',
        );

        return response()->json(['success' => true, 'data' => $contribution], 201);
    }

    public function contributions(Request $request, Cooperative $cooperative)
    {
        $this->requireActiveMember($request, $cooperative);
        $query = HarvestContribution::where('cooperative_id', $cooperative->id);
        if (!$this->isOfficial($request, $cooperative) && !$request->user()->isAdmin()) {
            $query->where('farmer_id', $request->user()->id);
        }
        return response()->json([
            'success' => true,
            'data' => $query->with('farmer:id,name')->latest()->paginate(25),
        ]);
    }

    public function verifyContribution(Request $request, HarvestContribution $contribution)
    {
        $cooperative = $contribution->cooperative;
        $this->requireOfficial($request, $cooperative);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected', 'corrected'])],
            'verified_quantity' => 'required_if:status,verified,corrected|nullable|numeric|min:0',
            'quality' => 'nullable|string|max:60',
            'notes' => 'nullable|string|max:3000',
        ]);

        $contribution = DB::transaction(function () use ($request, $contribution, $validated) {
            $locked = HarvestContribution::whereKey($contribution->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $verifiedBefore = $locked->verified_quantity;
            $verifiedQuantity = $validated['status'] === 'rejected'
                ? null
                : (float) ($validated['verified_quantity'] ?? $locked->quantity);

            $locked->update([
                'status' => $validated['status'],
                'verified_quantity' => $verifiedQuantity,
                'quality' => $validated['quality'] ?? $locked->quality,
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
                'verification_notes' => $validated['notes'] ?? null,
            ]);

            if ($validated['status'] === 'verified' || $validated['status'] === 'corrected') {
                $this->addVerifiedInventory($locked, $verifiedBefore, $verifiedQuantity, $request);
            }

            DB::table('harvest_contribution_audits')->insert([
                'contribution_id' => $locked->id,
                'actor_id' => $request->user()->id,
                'from_status' => $from,
                'to_status' => $locked->status,
                'quantity_before' => $locked->quantity,
                'quantity_after' => $locked->quantity,
                'verified_quantity_before' => $verifiedBefore,
                'verified_quantity_after' => $verifiedQuantity,
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
            ]);
            return $locked;
        });

        return response()->json(['success' => true, 'data' => $contribution]);
    }

    public function inventory(Request $request, Cooperative $cooperative)
    {
        $this->requireActiveMember($request, $cooperative);
        $inventories = CooperativeInventory::where('cooperative_id', $cooperative->id)
            ->orderBy('product')
            ->get();
        return response()->json(['success' => true, 'data' => $inventories]);
    }

    public function createListing(Request $request, Cooperative $cooperative)
    {
        $this->requireOfficial($request, $cooperative);
        $validated = $request->validate([
            'inventory_id' => 'required|integer',
            'title' => 'required|string|max:180',
            'quantity' => 'required|numeric|min:0.001',
            'asking_price' => 'required|numeric|min:0.01',
            'currency' => 'nullable|in:TZS',
            'price_unit' => 'required|in:kg,bag,tonne,crate,piece',
            'harvest_period_start' => 'nullable|date',
            'harvest_period_end' => 'nullable|date|after_or_equal:harvest_period_start',
            'region' => 'required|string|max:120',
            'district' => 'required|string|max:120',
            'delivery_options' => 'nullable|string|max:3000',
            'description' => 'nullable|string|max:3000',
        ]);

        $listing = DB::transaction(function () use ($request, $cooperative, $validated) {
            $inventory = CooperativeInventory::whereKey($validated['inventory_id'])
                ->where('cooperative_id', $cooperative->id)
                ->lockForUpdate()
                ->firstOrFail();

            $requestedKg = $this->quantityToKg((float) $validated['quantity'], $inventory->unit);
            $availableKg = (float) $inventory->available_quantity;
            if ($requestedKg > $availableKg + 0.0005) {
                throw ValidationException::withMessages([
                    'quantity' => ['Kiasi kinazidi hesabu iliyothibitishwa na inayopatikana.'],
                ]);
            }

            return CooperativeMarketplaceListing::create([
                'cooperative_id' => $cooperative->id,
                'inventory_id' => $inventory->id,
                'created_by' => $request->user()->id,
                'title' => $validated['title'],
                'product' => $inventory->product,
                'variety' => $inventory->variety,
                'quantity' => $validated['quantity'],
                'unit' => $inventory->unit,
                'quality' => $inventory->quality,
                'harvest_period_start' => $validated['harvest_period_start'] ?? null,
                'harvest_period_end' => $validated['harvest_period_end'] ?? null,
                'asking_price' => $validated['asking_price'],
                'currency' => $validated['currency'] ?? 'TZS',
                'price_unit' => $validated['price_unit'],
                'region' => $validated['region'],
                'district' => $validated['district'],
                'delivery_options' => $validated['delivery_options'] ?? null,
                'description' => $validated['description'] ?? null,
                'status' => 'published',
            ]);
        });

        return response()->json(['success' => true, 'data' => $listing], 201);
    }

    public function listings(Request $request)
    {
        $validated = $request->validate([
            'product' => 'nullable|string|max:120',
            'region' => 'nullable|string|max:120',
            'district' => 'nullable|string|max:120',
            'quality' => 'nullable|string|max:60',
            'min_quantity' => 'nullable|numeric|min:0',
            'max_price' => 'nullable|numeric|min:0',
        ]);
        $query = CooperativeMarketplaceListing::where('status', 'published')
            ->whereHas('cooperative', fn ($q) => $q->where('verification_status', 'verified'))
            ->with('cooperative:id,name,region,district,verification_status');
        foreach (['product', 'region', 'district', 'quality'] as $field) {
            if (!empty($validated[$field])) {
                $query->where($field, 'ilike', "%{$validated[$field]}%");
            }
        }
        if (!empty($validated['min_quantity'])) {
            $query->where('quantity', '>=', $validated['min_quantity']);
        }
        if (!empty($validated['max_price'])) {
            $query->where('asking_price', '<=', $validated['max_price']);
        }
        return response()->json(['success' => true, 'data' => $query->latest()->paginate(25)]);
    }

    public function createPurchaseRequest(Request $request)
    {
        $profile = BuyerProfile::where('user_id', $request->user()->id)->first();
        if (!$profile || $profile->verification_status !== 'verified') {
            throw ValidationException::withMessages([
                'buyer_profile' => ['Lazima usajiliwe na uhakikishwe kama mnunuzi kwanza.'],
            ]);
        }
        $validated = $request->validate([
            'listing_id' => 'required|integer|exists:cooperative_marketplace_listings,id',
            'requested_quantity' => 'required|numeric|min:0.001',
            'proposed_price' => 'required|numeric|min:0.01',
            'delivery_location' => 'required|string|max:255',
            'preferred_delivery_date' => 'nullable|date',
            'requirements' => 'nullable|string|max:3000',
        ]);

        $purchase = DB::transaction(function () use ($request, $profile, $validated) {
            $listing = CooperativeMarketplaceListing::whereKey($validated['listing_id'])
                ->where('status', 'published')
                ->lockForUpdate()
                ->firstOrFail();
            $cooperative = Cooperative::whereKey($listing->cooperative_id)
                ->where('verification_status', 'verified')
                ->lockForUpdate()
                ->firstOrFail();
            $inventory = CooperativeInventory::whereKey($listing->inventory_id)->lockForUpdate()->firstOrFail();
            $available = (float) $inventory->available_quantity;
            $requestedKg = $this->quantityToKg((float) $validated['requested_quantity'], $listing->unit);
            if ($requestedKg > $available + 0.0005) {
                throw ValidationException::withMessages([
                    'requested_quantity' => ['Kiasi kinachohitajika kinazidi hesabu inayopatikana.'],
                ]);
            }

            $purchase = BuyerPurchaseRequest::create([
                'buyer_profile_id' => $profile->id,
                'listing_id' => $listing->id,
                'cooperative_id' => $cooperative->id,
                'product' => $listing->product,
                'requested_quantity' => $validated['requested_quantity'],
                'unit' => $listing->unit,
                'quality' => $listing->quality,
                'proposed_price' => $validated['proposed_price'],
                'currency' => $listing->currency,
                'delivery_location' => $validated['delivery_location'],
                'preferred_delivery_date' => $validated['preferred_delivery_date'] ?? null,
                'requirements' => $validated['requirements'] ?? null,
                'status' => 'request_submitted',
            ]);
            DB::table('purchase_request_events')->insert([
                'purchase_request_id' => $purchase->id,
                'actor_id' => $request->user()->id,
                'from_status' => null,
                'to_status' => 'request_submitted',
                'quantity' => $validated['requested_quantity'],
                'price' => $validated['proposed_price'],
                'notes' => 'Ombi la kununua limewasilishwa.',
                'created_at' => now(),
            ]);
            return $purchase;
        });

        return response()->json(['success' => true, 'data' => $purchase], 201);
    }

    public function purchaseRequests(Request $request)
    {
        $query = BuyerPurchaseRequest::with(['listing.cooperative']);
        $profile = BuyerProfile::where('user_id', $request->user()->id)->first();
        if ($profile) {
            $query->where('buyer_profile_id', $profile->id);
        } else {
            $query->whereRaw('1 = 0');
        }
        return response()->json(['success' => true, 'data' => $query->latest()->paginate(25)]);
    }

    public function cooperativeRequests(Request $request, Cooperative $cooperative)
    {
        $this->requireOfficial($request, $cooperative);
        $requests = BuyerPurchaseRequest::where('cooperative_id', $cooperative->id)
            ->with('buyerProfile')
            ->latest()
            ->paginate(25);
        return response()->json(['success' => true, 'data' => $requests]);
    }

    public function negotiatePurchase(Request $request, BuyerPurchaseRequest $purchase)
    {
        $validated = $request->validate([
            'action' => 'required|in:review,counter,accept,reject',
            'counter_quantity' => 'nullable|numeric|min:0.001',
            'counter_price' => 'nullable|numeric|min:0.01',
            'notes' => 'nullable|string|max:3000',
        ]);
        $cooperative = Cooperative::whereKey($purchase->cooperative_id)->firstOrFail();
        $this->requireOfficial($request, $cooperative);

        $purchase = DB::transaction(function () use ($request, $purchase, $validated) {
            $locked = BuyerPurchaseRequest::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $validActions = match ($validated['action']) {
                'review' => ['request_submitted'],
                'counter' => ['request_submitted', 'under_review', 'negotiation'],
                'accept' => ['request_submitted', 'under_review', 'negotiation'],
                'reject' => ['request_submitted', 'under_review', 'negotiation'],
            };
            if (!in_array($locked->status, $validActions, true)) {
                throw ValidationException::withMessages(['action' => ['Ombi haliko katika hali inayoweza kubadilishwa.']]);
            }
            $from = $locked->status;
            $to = match ($validated['action']) {
                'review' => 'under_review',
                'counter' => 'negotiation',
                'accept' => 'accepted',
                'reject' => 'cancelled',
            };
            $locked->update([
                'status' => $to,
                'status_notes' => $validated['notes'] ?? null,
                'counter_quantity' => $validated['counter_quantity'] ?? $locked->counter_quantity,
                'counter_price' => $validated['counter_price'] ?? $locked->counter_price,
            ]);
            DB::table('purchase_request_events')->insert([
                'purchase_request_id' => $locked->id,
                'actor_id' => $request->user()->id,
                'from_status' => $from,
                'to_status' => $to,
                'quantity' => $validated['counter_quantity'] ?? null,
                'price' => $validated['counter_price'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
            ]);
            return $locked;
        });

        return response()->json(['success' => true, 'data' => $purchase]);
    }

    public function confirmPurchase(Request $request, BuyerPurchaseRequest $purchase)
    {
        $cooperative = Cooperative::whereKey($purchase->cooperative_id)->firstOrFail();
        $this->requireOfficial($request, $cooperative);

        $transaction = DB::transaction(function () use ($request, $purchase) {
            $locked = BuyerPurchaseRequest::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, ['accepted', 'negotiation'], true)) {
                throw ValidationException::withMessages(['purchase' => ['Ombi halijakubaliwa kwa miamala.']]);
            }
            $listing = CooperativeMarketplaceListing::whereKey($locked->listing_id)->lockForUpdate()->firstOrFail();
            $inventory = CooperativeInventory::whereKey($listing->inventory_id)->lockForUpdate()->firstOrFail();
            $quantity = (float) ($locked->counter_quantity ?: $locked->requested_quantity);
            $price = (float) ($locked->counter_price ?: $locked->proposed_price);
            $quantityKg = $this->quantityToKg($quantity, $listing->unit);
            $availableKg = (float) $inventory->available_quantity;
            if ($quantityKg > $availableKg + 0.0005) {
                throw ValidationException::withMessages(['quantity' => ['Hisa imepungua kwa muda; ombi haliwezi kuthibitishwa.']]);
            }

            $locked->update(['status' => 'confirmed']);
            $inventory->update([
                'available_quantity' => $availableKg - $quantityKg,
                'reserved_quantity' => (float) $inventory->reserved_quantity + $quantityKg,
            ]);
            DB::table('inventory_ledgers')->insert([
                'inventory_id' => $inventory->id,
                'actor_id' => $request->user()->id,
                'contribution_id' => null,
                'entry_type' => 'buyer_reservation',
                'quantity_change' => -$quantityKg,
                'available_before' => $availableKg,
                'available_after' => $availableKg - $quantityKg,
                'notes' => "Uhifadhi wa ombi la ununuzi {$locked->id}",
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $grossUnitQuantity = match ($listing->price_unit) {
                'tonne' => $quantity * 1000,
                'bag' => $quantity * 100,
                'crate', 'piece' => $quantity,
                default => $quantityKg,
            };
            $gross = round($grossUnitQuantity * $price, 2);
            $transaction = MarketplaceTransaction::create([
                'purchase_request_id' => $locked->id,
                'listing_id' => $listing->id,
                'cooperative_id' => $listing->cooperative_id,
                'buyer_profile_id' => $locked->buyer_profile_id,
                'agreed_quantity' => $quantity,
                'unit' => $listing->unit,
                'agreed_price' => $price,
                'currency' => $locked->currency,
                'gross_amount' => $gross,
                'transport_cost' => 0,
                'other_expenses' => 0,
                'cooperative_deduction' => 0,
                'distributable_amount' => $gross,
                'status' => 'confirmed',
                'confirmed_at' => now(),
            ]);
            DB::table('transaction_events')->insert([
                'transaction_id' => $transaction->id,
                'actor_id' => $request->user()->id,
                'from_status' => null,
                'to_status' => 'confirmed',
                'notes' => 'Ununuzi ulithibitishwa na orodha ya hesabu ilihifadhiwa.',
                'created_at' => now(),
            ]);
            return $transaction;
        });

        return response()->json(['success' => true, 'data' => $transaction], 201);
    }

    public function transactionStatus(Request $request, MarketplaceTransaction $transaction)
    {
        $cooperative = Cooperative::whereKey($transaction->cooperative_id)->firstOrFail();
        $profile = BuyerProfile::whereKey($transaction->buyer_profile_id)->first();
        $isBuyer = $profile && (int) $profile->user_id === (int) $request->user()->id;
        if (!$isBuyer) {
            $this->requireOfficial($request, $cooperative);
        }
        $validated = $request->validate([
            'status' => ['required', Rule::in([
                'awaiting_payment', 'paid', 'preparing_delivery', 'dispatched',
                'delivered', 'completed', 'cancelled', 'disputed',
            ])],
            'notes' => 'nullable|string|max:3000',
        ]);
        $allowed = [
            'confirmed' => ['awaiting_payment', 'paid', 'cancelled', 'disputed'],
            'awaiting_payment' => ['paid', 'cancelled', 'disputed'],
            'paid' => ['preparing_delivery', 'disputed'],
            'preparing_delivery' => ['dispatched', 'cancelled', 'disputed'],
            'dispatched' => ['delivered', 'disputed'],
            'delivered' => ['completed', 'disputed'],
        ];
        if (!in_array($validated['status'], $allowed[$transaction->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => ['Mpito wa hali hii hauruhusiwi.']]);
        }
        $from = $transaction->status;
        $transaction->update(['status' => $validated['status']]);
        DB::table('transaction_events')->insert([
            'transaction_id' => $transaction->id,
            'actor_id' => $request->user()->id,
            'from_status' => $from,
            'to_status' => $validated['status'],
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
        ]);
        return response()->json(['success' => true, 'data' => $transaction]);
    }

    public function createLogistics(Request $request, MarketplaceTransaction $transaction)
    {
        $cooperative = Cooperative::whereKey($transaction->cooperative_id)->firstOrFail();
        $this->requireOfficial($request, $cooperative);
        $validated = $request->validate([
            'provider_name' => 'nullable|string|max:180',
            'vehicle_details' => 'nullable|string|max:255',
            'pickup_location' => 'required|string|max:255',
            'delivery_location' => 'required|string|max:255',
            'estimated_cost' => 'nullable|numeric|min:0',
            'expected_delivery_date' => 'nullable|date',
            'notes' => 'nullable|string|max:3000',
        ]);
        $assignment = DB::table('logistics_assignments')->insertGetId([
            ...$validated,
            'transaction_id' => $transaction->id,
            'status' => 'awaiting_collection',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json(['success' => true, 'data' => ['id' => $assignment]]);
    }

    public function confirmDelivery(Request $request, int $assignmentId)
    {
        $assignment = DB::table('logistics_assignments')->where('id', $assignmentId)->first();
        abort_if(!$assignment, 404);
        $transaction = MarketplaceTransaction::findOrFail($assignment->transaction_id);
        $profile = BuyerProfile::whereKey($transaction->buyer_profile_id)->first();
        $cooperative = Cooperative::whereKey($transaction->cooperative_id)->firstOrFail();
        $isBuyer = $profile && (int) $profile->user_id === (int) $request->user()->id;
        if (!$isBuyer) {
            $this->requireOfficial($request, $cooperative);
        }

        $validated = $request->validate([
            'delivered_quantity' => 'required|numeric|min:0',
            'accepted_quantity' => 'required|numeric|min:0',
            'rejected_quantity' => 'nullable|numeric|min:0',
            'proof' => 'nullable|file|mimes:pdf,jpeg,png,webp|max:10240',
            'notes' => 'nullable|string|max:3000',
        ]);
        $proofPath = $request->hasFile('proof')
            ? $request->file('proof')->store("deliveries/{$assignmentId}", 'local')
            : null;

        DB::transaction(function () use ($request, $assignment, $transaction, $validated, $proofPath) {
            DB::table('delivery_confirmations')->insert([
                'assignment_id' => $assignment->id,
                'confirmed_by' => $request->user()->id,
                'delivered_quantity' => $validated['delivered_quantity'],
                'accepted_quantity' => $validated['accepted_quantity'],
                'rejected_quantity' => $validated['rejected_quantity'] ?? 0,
                'proof_path' => $proofPath,
                'notes' => $validated['notes'] ?? null,
                'confirmed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('logistics_assignments')->where('id', $assignment->id)->update([
                'status' => 'delivered',
                'updated_at' => now(),
            ]);
            $transaction->update(['status' => 'delivered']);
        });

        return response()->json(['success' => true, 'message' => 'Usafirishaji umehakikiwa.']);
    }

    public function recordPayment(Request $request, MarketplaceTransaction $transaction)
    {
        $cooperative = Cooperative::whereKey($transaction->cooperative_id)->firstOrFail();
        $profile = BuyerProfile::whereKey($transaction->buyer_profile_id)->first();
        $isBuyer = $profile && (int) $profile->user_id === (int) $request->user()->id;
        if (!$isBuyer) {
            $this->requireOfficial($request, $cooperative);
        }
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'method' => 'required|string|max:60',
            'reference' => 'nullable|string|max:180',
            'status' => 'required|in:pending,partially_paid,paid,failed,disputed,refunded',
            'paid_at' => 'nullable|required_if:status,paid|date',
            'notes' => 'nullable|string|max:3000',
        ]);
        $id = DB::table('payment_records')->insertGetId([
            'transaction_id' => $transaction->id,
            'amount' => $validated['amount'],
            'currency' => $transaction->currency,
            'method' => $validated['method'],
            'reference' => $validated['reference'] ?? null,
            'status' => $validated['status'],
            'paid_at' => $validated['paid_at'] ?? null,
            'recorded_by' => $request->user()->id,
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($validated['status'] === 'paid') {
            $transaction->update(['status' => 'paid']);
        }
        return response()->json(['success' => true, 'data' => ['id' => $id]]);
    }

    public function calculatePayouts(Request $request, MarketplaceTransaction $transaction)
    {
        $cooperative = Cooperative::whereKey($transaction->cooperative_id)->firstOrFail();
        $this->requireOfficial($request, $cooperative);
        $validated = $request->validate([
            'transport_cost' => 'nullable|numeric|min:0',
            'other_expenses' => 'nullable|numeric|min:0',
            'cooperative_deduction' => 'nullable|numeric|min:0',
        ]);

        $payouts = DB::transaction(function () use ($request, $transaction, $validated) {
            $transaction = MarketplaceTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            $cost = (float) ($validated['transport_cost'] ?? 0);
            $expenses = (float) ($validated['other_expenses'] ?? 0);
            $deduction = (float) ($validated['cooperative_deduction'] ?? 0);
            $distributable = round((float) $transaction->gross_amount - $cost - $expenses - $deduction, 2);
            if ($distributable < 0) {
                throw ValidationException::withMessages([
                    'cooperative_deduction' => ['Gharama na makato yanazidi jumla ya mauzo.'],
                ]);
            }
            $transaction->update([
                'transport_cost' => $cost,
                'other_expenses' => $expenses,
                'cooperative_deduction' => $deduction,
                'distributable_amount' => $distributable,
            ]);

            $contributions = DB::table('harvest_contributions')
                ->where('cooperative_id', $transaction->cooperative_id)
                ->where('status', 'verified')
                ->whereNotNull('verified_quantity')
                ->when(
                    $listing = CooperativeMarketplaceListing::find($transaction->listing_id),
                    fn ($query) => $query->where('product', $listing->product)
                )
                ->select('farmer_id', DB::raw('SUM(verified_quantity) as verified_quantity'))
                ->groupBy('farmer_id')
                ->get();
            $total = (float) $contributions->sum('verified_quantity');
            if ($total <= 0) {
                throw ValidationException::withMessages([
                    'contributions' => ['Hakuna mchango uliohakikiwa wa kugawa fedha.'],
                ]);
            }
            DB::table('farmer_payouts')->where('transaction_id', $transaction->id)->delete();
            $payoutRows = [];
            foreach ($contributions as $contribution) {
                $verified = (float) $contribution->verified_quantity;
                $percentage = $verified / $total;
                $payoutRows[] = [
                    'transaction_id' => $transaction->id,
                    'farmer_id' => $contribution->farmer_id,
                    'verified_contribution' => $verified,
                    'contribution_percentage' => round($percentage, 5),
                    'allocated_amount' => round($distributable * $percentage, 2),
                    'status' => 'calculated',
                    'payment_reference' => null,
                    'paid_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            DB::table('farmer_payouts')->insert($payoutRows);
            return $payoutRows;
        });

        return response()->json(['success' => true, 'data' => $payouts]);
    }

    public function publicStats()
    {
        $topCrops = CooperativeInventory::query()
            ->where('available_quantity', '>', 0)
            ->select('product')
            ->selectRaw('SUM(available_quantity) as available_quantity')
            ->groupBy('product')
            ->orderByDesc('available_quantity')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'crop' => $row->product,
                'available_quantity' => (float) $row->available_quantity,
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'verified_cooperatives' => Cooperative::where('verification_status', 'verified')->count(),
                'verified_buyers' => BuyerProfile::where('verification_status', 'verified')->count(),
                'active_members' => \App\Models\CooperativeMembership::where('status', 'active')->count(),
                'verified_inventory' => CooperativeInventory::sum('verified_quantity'),
                'published_listings' => CooperativeMarketplaceListing::where('status', 'published')->count(),
                'completed_transactions' => MarketplaceTransaction::where('status', 'completed')->count(),
                'top_crops' => $topCrops,
            ],
        ]);
    }

    public function workspace(Request $request, Cooperative $cooperative)
    {
        $this->requireActiveMember($request, $cooperative);

        $contributions = HarvestContribution::query()
            ->where('cooperative_id', $cooperative->id)
            ->whereIn('status', ['submitted', 'pending_verification', 'verified', 'corrected'])
            ->with([
                'farmer:id,name',
                'collectionBatch:id,destination_market,payout_date,status',
            ])
            ->latest('harvest_date')
            ->latest()
            ->get();

        $bagTotals = [];
        $weightTotals = [];
        foreach ($contributions as $contribution) {
            $bagWeight = (float) ($contribution->bag_weight_kg
                ?: $cooperative->default_bag_weight_kg
                ?: 100);
            $quantity = (float) ($contribution->verified_quantity ?? $contribution->quantity);
            $bags = match ($contribution->unit) {
                'bag' => $quantity,
                'kg' => $bagWeight > 0 ? $quantity / $bagWeight : 0,
                'tonne' => $bagWeight > 0 ? ($quantity * 1000) / $bagWeight : 0,
                default => 0,
            };
            $bagTotals[$contribution->product] = ($bagTotals[$contribution->product] ?? 0) + $bags;
            $weightTotals[$contribution->product] =
                ($weightTotals[$contribution->product] ?? 0)
                + (float) ($contribution->verified_weight_kg ?? ($bags * $bagWeight));
        }

        $validated = $request->validate([
            'crop' => 'nullable|string|max:120',
        ]);
        $profitEngine = app(CooperativeProfitEngine::class);
        $opportunities = [];
        $configuredCrops = is_array($cooperative->primary_crops)
            ? $cooperative->primary_crops
            : [];
        $availableCrops = MarketPrice::query()
            ->where('price_per_kg', '>', 0)
            ->distinct()
            ->orderBy('crop')
            ->pluck('crop')
            ->merge(
                KcpCropPrice::query()
                    ->where('price_type', 'wholesale')
                    ->whereNotNull('wholesale_price')
                    ->distinct()
                    ->orderBy('crop_name')
                    ->pluck('crop_name')
            )
            ->unique()
            ->values()
            ->all();
        $selectedCrop = trim((string) ($validated['crop'] ?? ''));
        if ($selectedCrop === '') {
            $selectedCrop = trim((string) ($configuredCrops[0] ?? 'Mahindi')) ?: 'Mahindi';
        }
        $analysisCrops = [];
        foreach (array_merge(
            [$selectedCrop],
            array_keys($bagTotals)
        ) as $product) {
            $product = trim((string) $product);
            if ($product === '') {
                continue;
            }
            $cropKey = $profitEngine->cropKey($product);
            $analysisCrops[$cropKey] ??= $product;
        }

        foreach ($analysisCrops as $product) {
            $analysis = $profitEngine->analyze($cooperative, $product);
            foreach ($analysis['markets'] as $market) {
                $opportunities[] = [
                    ...$market,
                    'crop' => $product,
                    'bag_weight_kg' => $market['price_per_bag'] / max((float) $market['price_per_kg'], 0.0001),
                    'development_fund_amount' => $market['group_deductions'],
                    'net_profit_per_bag' => $market['profit_per_bag'],
                    'classification' => $market['transport_rate_available']
                        ? 'actual_market_price_with_documented_transport_rate'
                        : 'actual_market_price_transport_rate_unavailable',
                ];
            }
        }
        usort($opportunities, function ($left, $right) {
            if ($left['profit_per_bag'] !== null && $right['profit_per_bag'] !== null) {
                $profitComparison = $right['profit_per_bag'] <=> $left['profit_per_bag'];
                if ($profitComparison !== 0) {
                    return $profitComparison;
                }
            } elseif ($left['profit_per_bag'] !== null) {
                return -1;
            } elseif ($right['profit_per_bag'] !== null) {
                return 1;
            }

            return $right['price_per_kg'] <=> $left['price_per_kg'];
        });

        $memberLedger = $contributions->map(function ($contribution) use ($cooperative, $request) {
            $bagWeight = (float) ($contribution->bag_weight_kg
                ?: $cooperative->default_bag_weight_kg
                ?: 100);
            $quantity = (float) ($contribution->verified_quantity ?? $contribution->quantity);
            $bags = match ($contribution->unit) {
                'bag' => $quantity,
                'kg' => $bagWeight > 0 ? $quantity / $bagWeight : 0,
                'tonne' => $bagWeight > 0 ? ($quantity * 1000) / $bagWeight : 0,
                default => 0,
            };

            return [
                'id' => $contribution->id,
                'farmer_name' => $contribution->farmer?->name,
                'is_current_user' => (int) $contribution->farmer_id === (int) $request->user()->id,
                'crop' => $contribution->product,
                'bags' => round($bags, 3),
                'bag_weight_kg' => $bagWeight,
                'weight_kg' => round(
                    (float) ($contribution->verified_weight_kg ?? ($bags * $bagWeight)),
                    3,
                ),
                'status' => $contribution->status,
                'recommended_market' => $contribution->recommended_market,
                'estimated_profit_per_bag' => $contribution->estimated_profit_per_bag !== null
                    ? (float) $contribution->estimated_profit_per_bag
                    : null,
                'estimated_total_payout' => $contribution->estimated_total_payout !== null
                    ? (float) $contribution->estimated_total_payout
                    : null,
                'settlement_status' => $contribution->settlement_status,
                'actual_net_profit' => $contribution->actual_net_profit !== null
                    ? (float) $contribution->actual_net_profit
                    : null,
                'actual_net_profit_per_bag' => $contribution->actual_net_profit !== null && $bags > 0
                    ? round((float) $contribution->actual_net_profit / $bags, 2)
                    : null,
                'actual_selling_price_per_kg' => $contribution->actual_selling_price_per_kg !== null
                    ? (float) $contribution->actual_selling_price_per_kg
                    : null,
                'actual_market' => $contribution->collectionBatch?->destination_market,
                'payout_date' => $contribution->collectionBatch?->payout_date?->toDateString(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'cooperative' => [
                    'id' => $cooperative->id,
                    'name' => $cooperative->name,
                    'registration_number' => $cooperative->registration_number,
                    'region' => $cooperative->region,
                    'district' => $cooperative->district,
                    'village' => $cooperative->village,
                    'verification_status' => $cooperative->verification_status,
                    'chairperson_name' => $cooperative->chairperson_name,
                    'chairperson_title' => $cooperative->chairperson_title,
                    'chairperson_signature_path' => $cooperative->chairperson_signature_path,
                    'cover_image_path' => $cooperative->cover_image_path,
                    'default_bag_weight_kg' => $cooperative->default_bag_weight_kg,
                    'primary_crops' => $cooperative->primary_crops,
                ],
                'ledger' => $memberLedger,
                'bag_totals' => array_map(
                    fn ($crop, $bags) => ['crop' => $crop, 'bags' => round((float) $bags, 3)],
                    array_keys($bagTotals),
                    array_values($bagTotals)
                ),
                'weight_totals' => array_map(
                    fn ($crop, $weight) => ['crop' => $crop, 'weight_kg' => round((float) $weight, 3)],
                    array_keys($weightTotals),
                    array_values($weightTotals)
                ),
                'total_bags' => round(array_sum($bagTotals), 3),
                'total_weight_kg' => round(array_sum($weightTotals), 3),
                'available_crops' => $availableCrops,
                'opportunities' => $opportunities,
                'progress' => [
                    'harvest_collection' => 'in_progress',
                    'transport' => 'pending',
                    'market_sale' => 'pending',
                    'farmer_payment' => 'pending',
                ],
            ],
        ]);
    }

    public function submitBagContribution(Request $request, Cooperative $cooperative)
    {
        $this->requireActiveMember($request, $cooperative);
        $validated = $request->validate([
            'product' => 'required|string|max:120',
            'bags' => 'required|integer|min:1|max:100000',
            'bag_weight_kg' => 'required|numeric|min:0.001|max:1000',
        ]);

        $contribution = DB::transaction(function () use ($request, $cooperative, $validated) {
            $contribution = HarvestContribution::create([
                'cooperative_id' => $cooperative->id,
                'farmer_id' => $request->user()->id,
                'product' => $validated['product'],
                'quantity' => $validated['bags'],
                'unit' => 'bag',
                'bag_weight_kg' => $validated['bag_weight_kg'],
                'harvest_date' => now()->toDateString(),
                'status' => 'submitted',
            ]);
            DB::table('harvest_contribution_audits')->insert([
                'contribution_id' => $contribution->id,
                'actor_id' => $request->user()->id,
                'from_status' => null,
                'to_status' => 'submitted',
                'quantity_before' => null,
                'quantity_after' => $validated['bags'],
                'verified_quantity_before' => null,
                'verified_quantity_after' => null,
                'notes' => 'Mchango wa magunia umewasilishwa.',
                'created_at' => now(),
            ]);
            return $contribution;
        });

        $analysis = app(CooperativeProfitEngine::class)->analyze($cooperative, $contribution->product);
        $contribution->refresh();
        PlatformNotificationService::notifyCooperativeCollectors(
            (int) $cooperative->id,
            'Mzigo Mpya Unasubiri Uhakiki Ghalani',
            "{$request->user()->name} ameweka magunia {$validated['bags']} ya {$validated['product']}.",
            'harvest_submitted',
            '/collector',
        );

        $ledger = HarvestContribution::query()
            ->where('cooperative_id', $cooperative->id)
            ->whereIn('status', ['submitted', 'pending_verification', 'verified', 'corrected'])
            ->with([
                'farmer:id,name',
                'collectionBatch:id,destination_market,payout_date,status',
            ])
            ->latest('harvest_date')
            ->latest()
            ->get()
            ->map(function ($row) use ($cooperative, $request) {
                $bagWeight = (float) ($row->bag_weight_kg
                    ?: $cooperative->default_bag_weight_kg
                    ?: 100);
                $quantity = (float) ($row->verified_quantity ?? $row->quantity);
                $bags = match ($row->unit) {
                    'bag' => $quantity,
                    'kg' => $bagWeight > 0 ? $quantity / $bagWeight : 0,
                    'tonne' => $bagWeight > 0 ? ($quantity * 1000) / $bagWeight : 0,
                    default => 0,
                };

                return [
                    'id' => $row->id,
                    'farmer_name' => $row->farmer?->name,
                    'is_current_user' => (int) $row->farmer_id === (int) $request->user()->id,
                    'crop' => $row->product,
                    'bags' => $bags,
                    'bag_weight_kg' => $bagWeight,
                    'weight_kg' => round(
                        (float) ($row->verified_weight_kg ?? ($bags * $bagWeight)),
                        3,
                    ),
                    'status' => $row->status,
                    'recommended_market' => $row->recommended_market,
                    'estimated_profit_per_bag' => $row->estimated_profit_per_bag !== null
                        ? (float) $row->estimated_profit_per_bag
                        : null,
                    'estimated_total_payout' => $row->estimated_total_payout !== null
                        ? (float) $row->estimated_total_payout
                        : null,
                    'settlement_status' => $row->settlement_status,
                    'actual_net_profit' => $row->actual_net_profit !== null
                        ? (float) $row->actual_net_profit
                        : null,
                    'actual_net_profit_per_bag' => $row->actual_net_profit !== null && $bags > 0
                        ? round((float) $row->actual_net_profit / $bags, 2)
                        : null,
                    'actual_selling_price_per_kg' => $row->actual_selling_price_per_kg !== null
                        ? (float) $row->actual_selling_price_per_kg
                        : null,
                    'actual_market' => $row->collectionBatch?->destination_market,
                    'payout_date' => $row->collectionBatch?->payout_date?->toDateString(),
                ];
            });

        return response()->json([
            'success' => true,
            'data' => [
                'contribution' => $contribution,
                'ledger' => $ledger,
                'market_analysis' => $analysis,
            ],
        ], 201);
    }

    public function buyerTransactions(Request $request)
    {
        $profile = BuyerProfile::where('user_id', $request->user()->id)->first();
        if (!$profile) {
            return response()->json(['success' => true, 'data' => []]);
        }
        $transactions = MarketplaceTransaction::where('buyer_profile_id', $profile->id)
            ->latest()
            ->get();
        return response()->json(['success' => true, 'data' => $transactions]);
    }

    public function cooperativeTransactions(Request $request, Cooperative $cooperative)
    {
        $this->requireOfficial($request, $cooperative);
        $transactions = MarketplaceTransaction::where('cooperative_id', $cooperative->id)
            ->latest()
            ->get();
        return response()->json(['success' => true, 'data' => $transactions]);
    }

    public function transactionDetails(Request $request, MarketplaceTransaction $transaction)
    {
        $profile = BuyerProfile::whereKey($transaction->buyer_profile_id)->first();
        $cooperative = Cooperative::whereKey($transaction->cooperative_id)->firstOrFail();
        $isBuyer = $profile && (int) $profile->user_id === (int) $request->user()->id;
        if (!$isBuyer) {
            $this->requireOfficial($request, $cooperative);
        }
        $payments = DB::table('payment_records')
            ->where('transaction_id', $transaction->id)
            ->latest('created_at')
            ->get();
        $payouts = DB::table('farmer_payouts')
            ->where('transaction_id', $transaction->id)
            ->get();
        $logistics = DB::table('logistics_assignments')
            ->where('transaction_id', $transaction->id)
            ->latest('created_at')
            ->get();
        return response()->json([
            'success' => true,
            'data' => [
                'transaction' => $transaction,
                'payments' => $payments,
                'payouts' => $payouts,
                'logistics' => $logistics,
            ],
        ]);
    }

    public function marketAssistant(Request $request, GeminiService $gemini)
    {
        $validated = $request->validate([
            'question' => 'required|string|max:2000',
            'product' => 'nullable|string|max:120',
        ]);
        $product = trim((string) ($validated['product'] ?? ''));
        $productTerms = match (mb_strtolower($product)) {
            'mahindi', 'maize', 'corn' => ['mahindi', 'maize', 'corn', 'maize-white'],
            'mpunga', 'mchele', 'rice', 'paddy' => ['mpunga', 'mchele', 'rice', 'paddy'],
            'maharage', 'beans', 'bean' => ['maharage', 'beans', 'bean', 'beans-dry', 'beans-green', 'beans-spotted'],
            'mtama', 'sorghum' => ['mtama', 'sorghum'],
            'uwele', 'millet-bulrush' => ['uwele', 'millet-bulrush', 'bulrush millet'],
            'wimbi', 'millet-finger' => ['wimbi', 'millet-finger', 'finger millet'],
            'viazi mviringo', 'potatoes-irish' => ['viazi mviringo', 'potatoes-irish', 'irish potatoes'],
            default => [$product],
        };
        $inventoryQuery = CooperativeInventory::query()
            ->where('available_quantity', '>', 0);
        $priceQuery = MarketPrice::query();
        $priceQuery->selectSub(function ($query) {
            $query->from('market_prices as previous_prices')
                ->select('wholesale_price')
                ->whereColumn('previous_prices.market_key', 'market_prices.market_key')
                ->whereColumn('previous_prices.crop', 'market_prices.crop')
                ->whereColumn('previous_prices.recorded_at', '<', 'market_prices.recorded_at')
                ->where('previous_prices.price_type', 'wholesale')
                ->whereNotNull('previous_prices.wholesale_price')
                ->orderByDesc('previous_prices.recorded_at')
                ->limit(1);
        }, 'previous_wholesale_price');
        if ($product !== '') {
            $inventoryQuery->where('product', 'ilike', "%{$product}%");
            $priceQuery->where(function ($query) use ($productTerms) {
                foreach ($productTerms as $term) {
                    $query->orWhere('crop', 'ilike', "%{$term}%");
                }
            });
        }
        $inventories = $inventoryQuery->limit(20)->get([
            'cooperative_id', 'product', 'variety', 'unit', 'quality',
            'verified_quantity', 'available_quantity',
        ]);
        $prices = $priceQuery
            ->where('price_type', 'wholesale')
            ->whereNotNull('wholesale_price')
            ->where('wholesale_price', '>', 0)
            ->orderByDesc('recorded_at')
            ->limit(30)
            ->get([
                'region', 'market', 'district', 'crop', 'wholesale_price',
                'currency', 'recorded_at', 'source', 'source_name',
                'weekly_change_percent', 'previous_wholesale_price',
            ])
            ->map(fn ($row) => [
                'region' => $row->region,
                'market' => $row->market,
                'district' => $row->district,
                'crop' => $row->crop,
                'price_type' => 'wholesale',
                'price_per_kg' => (float) $row->wholesale_price,
                'currency' => $row->currency,
                'recorded_at' => optional($row->recorded_at)->toDateString(),
                'previous_price_per_kg' => $row->previous_wholesale_price !== null
                    ? (float) $row->previous_wholesale_price
                    : null,
                'weekly_change_percent' => $row->previous_wholesale_price !== null
                    && (float) $row->previous_wholesale_price > 0
                    ? round((((float) $row->wholesale_price - (float) $row->previous_wholesale_price) / (float) $row->previous_wholesale_price) * 100, 2)
                    : ($row->weekly_change_percent !== null ? (float) $row->weekly_change_percent : null),
                'source' => $row->source_name ?: $row->source,
                'classification' => 'wholesale_market_observation',
            ]);
        $latestKcpPrices = DB::table('kcp_crop_prices')
            ->select('crop_name', 'region')
            ->selectRaw('MAX(recorded_at) as latest_recorded_at')
            ->where('price_type', 'wholesale')
            ->whereNotNull('wholesale_price')
            ->where('wholesale_price', '>', 0)
            ->groupBy('crop_name', 'region');
        $kcpPriceQuery = KcpCropPrice::query()
            ->joinSub($latestKcpPrices, 'latest_kcp_prices', function ($join) {
                $join->on('latest_kcp_prices.crop_name', '=', 'kcp_crop_prices.crop_name')
                    ->on('latest_kcp_prices.region', '=', 'kcp_crop_prices.region')
                    ->on('latest_kcp_prices.latest_recorded_at', '=', 'kcp_crop_prices.recorded_at');
            })
            ->select('kcp_crop_prices.*')
            ->selectSub(function ($query) {
                $query->from('kcp_crop_prices as previous_prices')
                    ->select('wholesale_price')
                    ->whereColumn('previous_prices.crop_name', 'kcp_crop_prices.crop_name')
                    ->whereColumn('previous_prices.region', 'kcp_crop_prices.region')
                    ->whereColumn('previous_prices.recorded_at', '<', 'kcp_crop_prices.recorded_at')
                    ->where('previous_prices.price_type', 'wholesale')
                    ->orderByDesc('previous_prices.recorded_at')
                    ->limit(1);
            }, 'previous_wholesale_price')
            ->where('kcp_crop_prices.price_type', 'wholesale')
            ->whereNotNull('kcp_crop_prices.wholesale_price')
            ->where('kcp_crop_prices.wholesale_price', '>', 0);
        if ($product !== '') {
            $kcpPriceQuery->where(function ($query) use ($productTerms) {
                foreach ($productTerms as $term) {
                    $query->orWhere('crop_name', 'ilike', "%{$term}%");
                }
            });
        }
        $kcpPrices = $kcpPriceQuery
            ->orderByDesc('kcp_crop_prices.recorded_at')
            ->get([
                'kcp_crop_prices.region',
                'kcp_crop_prices.crop_name',
                'kcp_crop_prices.wholesale_price',
                'kcp_crop_prices.recorded_at',
                'kcp_crop_prices.weekly_change_percent',
                'kcp_crop_prices.source_name',
                'previous_wholesale_price',
            ])
            ->map(fn ($row) => [
                'region' => $row->region,
                'market' => $row->region,
                'district' => null,
                'crop' => $row->crop_name,
                'price_type' => 'wholesale',
                'price_per_kg' => (float) $row->wholesale_price,
                'currency' => 'TZS',
                'recorded_at' => optional($row->recorded_at)->toDateString(),
                'previous_price_per_kg' => $row->previous_wholesale_price !== null
                    ? (float) $row->previous_wholesale_price
                    : null,
                'weekly_change_percent' => $row->previous_wholesale_price !== null
                    && (float) $row->previous_wholesale_price > 0
                    ? round((((float) $row->wholesale_price - (float) $row->previous_wholesale_price) / (float) $row->previous_wholesale_price) * 100, 2)
                    : ($row->weekly_change_percent !== null ? (float) $row->weekly_change_percent : null),
                'source' => $row->source_name,
                'classification' => 'official_kcp_wholesale_observation',
            ]);
        $marketPrices = $prices
            ->concat($kcpPrices)
            ->sortByDesc('recorded_at')
            ->take(40)
            ->values();

        $payload = [
            'question' => $validated['question'],
            'verified_facts' => [
                'inventories' => $inventories->map(fn ($row) => [
                    'cooperative_id' => $row->cooperative_id,
                    'product' => $row->product,
                    'variety' => $row->variety,
                    'unit' => $row->unit,
                    'quality' => $row->quality,
                    'verified_quantity' => (float) $row->verified_quantity,
                    'available_quantity' => (float) $row->available_quantity,
                    'classification' => 'verified_platform_inventory',
                ])->all(),
                'market_prices' => $marketPrices->all(),
            ],
        ];
        $prompt = implode("\n", [
            'Jibu kwa Kiswahili fasaha.',
            'Tumia data iliyothibitishwa hapa chini pekee.',
            'Tumia bei za jumla (wholesale) pekee; zingatia tarehe ya rekodi na mabadiliko ya wiki yaliyohesabiwa kutoka rekodi za nyuma.',
            'Usihesabu fedha, usivumbue bei au usidai muamala umehakikiwa.',
            'Tofautisha wazi: ukweli uliohakikiwa, taarifa ya kihistoria, makadirio, na mapendekezo.',
            'Ikiwa data haitoshi, sema hivyo badala ya kubuni jibu.',
            json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
        try {
            $reply = $gemini->generate($prompt);
            return response()->json(['success' => true, 'reply' => $reply, 'data_used' => $payload['verified_facts']]);
        } catch (\Throwable $error) {
            return response()->json([
                'success' => false,
                'message' => $error->getMessage(),
                'data_used' => $payload['verified_facts'],
            ], 503);
        }
    }

    private function addVerifiedInventory(HarvestContribution $contribution, ?float $before, ?float $after, Request $request): void
    {
        $quantityKg = $this->quantityToKg((float) $after, $contribution->unit, $contribution->bag_weight_kg);
        $beforeKg = $before === null
            ? 0
            : $this->quantityToKg((float) $before, $contribution->unit, $contribution->bag_weight_kg);
        $difference = $quantityKg - $beforeKg;
        $inventory = CooperativeInventory::firstOrNew([
            'cooperative_id' => $contribution->cooperative_id,
            'product' => $contribution->product,
            'variety' => $contribution->variety,
            'unit' => 'kg',
            'quality' => $contribution->quality ?: 'unclassified',
        ]);
        if ($before === null) {
            $inventory->contributed_quantity = (float) $inventory->contributed_quantity
                + $this->quantityToKg((float) $contribution->quantity, $contribution->unit, $contribution->bag_weight_kg);
        }
        $inventory->verified_quantity = (float) $inventory->verified_quantity + $difference;
        $inventory->available_quantity = (float) $inventory->available_quantity + $difference;
        $inventory->save();

        DB::table('inventory_ledgers')->insert([
            'inventory_id' => $inventory->id,
            'actor_id' => $request->user()->id,
            'contribution_id' => $contribution->id,
            'entry_type' => 'contribution_verification',
            'quantity_change' => $difference,
            'available_before' => (float) $inventory->available_quantity - $difference,
            'available_after' => (float) $inventory->available_quantity,
            'notes' => 'Mavuno yalithibitishwa.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function quantityToKg(float $quantity, string $unit, ?float $bagWeightKg = null): float
    {
        return match ($unit) {
            'tonne' => $quantity * 1000,
            'bag' => $quantity * (float) ($bagWeightKg ?: 100),
            'crate', 'piece', 'kg' => $quantity,
            default => $quantity,
        };
    }

    private function requireActiveMember(Request $request, Cooperative $cooperative): void
    {
        if ($request->user()->isAdmin()) return;
        $active = CooperativeMembership::where('cooperative_id', $cooperative->id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->exists();
        if (!$active) abort(403, 'Lazima uwe mwanachama hai wa ushirika.');
    }

    private function requireOfficial(Request $request, Cooperative $cooperative): void
    {
        if ($request->user()->isAdmin()) return;
        $official = $cooperative->officials()
            ->where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->exists();
        if (!$official && (int) $cooperative->submitted_by !== (int) $request->user()->id) {
            abort(403, 'Lazima uwe afisa aliyekubaliwa wa ushirika.');
        }
    }

    private function isOfficial(Request $request, Cooperative $cooperative): bool
    {
        return $request->user()->isAdmin()
            || (int) $cooperative->submitted_by === (int) $request->user()->id
            || $cooperative->officials()
                ->where('user_id', $request->user()->id)
                ->where('status', 'active')
                ->exists();
    }
}
