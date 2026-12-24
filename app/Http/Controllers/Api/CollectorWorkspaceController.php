<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CollectionBatch;
use App\Models\Cooperative;
use App\Models\CooperativeMembership;
use App\Models\HarvestContribution;
use App\Services\CollectorInventoryService;
use App\Services\PlatformNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CollectorWorkspaceController extends Controller
{
    public function workspace(Request $request)
    {
        [$membership, $cooperative] = $this->assignedCooperative($request);

        $contributions = HarvestContribution::query()
            ->where('cooperative_id', $cooperative->id)
            ->whereIn('status', ['submitted', 'pending_verification', 'verified', 'corrected'])
            ->with(['farmer:id,name', 'collectionBatch:id,destination_market,payout_date,status'])
            ->latest('harvest_date')
            ->latest()
            ->get();

        $mappedContributions = $contributions->map(
            fn (HarvestContribution $contribution) => $this->contributionData($contribution, $cooperative)
        );
        $pendingBags = $mappedContributions
            ->where('is_verified_at_center', false)
            ->sum('bags');
        $verifiedBags = $mappedContributions
            ->where('is_verified_at_center', true)
            ->where('settlement_status', 'estimated')
            ->whereNull('collection_batch_id')
            ->sum('bags');
        $soldRows = $mappedContributions->whereIn('settlement_status', ['confirmed_actual', 'paid']);

        $settlementCrops = $mappedContributions
            ->filter(fn ($row) => $row['is_verified_at_center']
                && $row['settlement_status'] === 'estimated'
                && $row['collection_batch_id'] === null)
            ->groupBy('crop')
            ->map(fn ($rows, $crop) => [
                'crop_type' => $crop,
                'total_bags' => round((float) $rows->sum('bags'), 3),
                'total_weight_kg' => round((float) $rows->sum('verified_weight_kg'), 2),
                'contribution_count' => $rows->count(),
            ])
            ->values();

        $members = CooperativeMembership::query()
            ->where('cooperative_id', $cooperative->id)
            ->where('status', 'active')
            ->where('role', 'member')
            ->whereNull('left_at')
            ->with('user:id,name,is_active')
            ->get()
            ->filter(fn (CooperativeMembership $row) => $row->user?->is_active)
            ->map(fn (CooperativeMembership $row) => [
                'id' => $row->user_id,
                'name' => $row->user->name,
            ])
            ->values();

        $batches = CollectionBatch::query()
            ->where('cooperative_id', $cooperative->id)
            ->withCount('contributions')
            ->latest()
            ->limit(30)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'cooperative' => [
                    'id' => $cooperative->id,
                    'name' => $cooperative->name,
                    'region' => $cooperative->region,
                    'district' => $cooperative->district,
                    'verification_status' => $cooperative->verification_status,
                    'membership_status' => $membership->status,
                ],
                'summary' => [
                    'pending_intake_bags' => round((float) $pendingBags, 3),
                    'verified_stock_bags' => round((float) $verifiedBags, 3),
                    'dispatched_or_sold_bags' => round((float) $soldRows->sum('bags'), 3),
                    'confirmed_net_payouts' => round((float) $soldRows->sum('actual_net_profit'), 2),
                ],
                'contributions' => $mappedContributions->values(),
                'settlement_crops' => $settlementCrops,
                'members' => $members,
                'batches' => $batches,
            ],
        ]);
    }

    public function verifyIntake(Request $request, HarvestContribution $contribution)
    {
        [, $cooperative] = $this->assignedCooperative($request);
        abort_unless((int) $contribution->cooperative_id === (int) $cooperative->id, 404);

        $validated = $request->validate([
            'verified_weight_kg' => 'required|numeric|min:0.01|max:99999999.99',
        ]);

        $updated = DB::transaction(function () use ($request, $cooperative, $contribution, $validated) {
            $locked = HarvestContribution::query()
                ->where('cooperative_id', $cooperative->id)
                ->whereKey($contribution->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->is_verified_at_center || $locked->collection_batch_id !== null
                || in_array($locked->settlement_status, ['confirmed_actual', 'paid'], true)) {
                throw ValidationException::withMessages([
                    'verified_weight_kg' => ['Mchango huu umeshahakikiwa au umefungwa kwenye hesabu ya mauzo.'],
                ]);
            }
            if ($locked->status === 'rejected') {
                throw ValidationException::withMessages([
                    'verified_weight_kg' => ['Mchango uliokataliwa hauwezi kuhakikiwa.'],
                ]);
            }

            $wasPreviouslyVerified = in_array($locked->status, ['verified', 'corrected'], true)
                && $locked->verified_quantity !== null;
            $previousWeightKg = $wasPreviouslyVerified
                ? $this->quantityToKg(
                    (float) $locked->verified_quantity,
                    $locked->unit,
                    $locked->bag_weight_kg,
                )
                : 0.0;
            $verifiedQuantity = (float) ($locked->verified_quantity ?? $locked->quantity);
            $fromStatus = $locked->status;

            $locked->update([
                'status' => 'verified',
                'verified_quantity' => $verifiedQuantity,
                'is_verified_at_center' => true,
                'verified_weight_kg' => $validated['verified_weight_kg'],
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
                'verification_notes' => 'Uzito wa mizani ya kituo umethibitishwa.',
            ]);

            app(CollectorInventoryService::class)->recordCenterVerification(
                $locked,
                $previousWeightKg,
                (float) $validated['verified_weight_kg'],
                $wasPreviouslyVerified,
                (int) $request->user()->id,
            );

            DB::table('harvest_contribution_audits')->insert([
                'contribution_id' => $locked->id,
                'actor_id' => $request->user()->id,
                'from_status' => $fromStatus,
                'to_status' => 'verified',
                'quantity_before' => $locked->quantity,
                'quantity_after' => $locked->quantity,
                'verified_quantity_before' => $wasPreviouslyVerified ? $verifiedQuantity : null,
                'verified_quantity_after' => $verifiedQuantity,
                'notes' => 'Uzito wa kituo: '.$validated['verified_weight_kg'].' kg.',
                'created_at' => now(),
            ]);

            return $locked->fresh(['farmer:id,name']);
        });

        PlatformNotificationService::notifyUser(
            (int) $updated->farmer_id,
            'Mzigo Wako Umehakikiwa Ghalani',
            "Uzito wa {$updated->product} umethibitishwa kuwa ".number_format((float) $updated->verified_weight_kg, 2).' kg katika '.$cooperative->name.'.',
            'harvest_verified',
            '/dashboard/soko-ushirika?cooperative_id='.$cooperative->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Mizigo imehakikiwa na uzito umehifadhiwa.',
            'data' => $this->contributionData($updated, $cooperative),
        ]);
    }

    public function storeDirectIntake(Request $request)
    {
        [, $cooperative] = $this->assignedCooperative($request);
        $validated = $request->validate([
            'farmer_id' => 'nullable|integer|exists:users,id',
            'product' => 'required|string|max:120',
            'bags' => 'required|integer|min:1|max:100000',
            'verified_weight_kg' => 'required|numeric|min:0.01|max:99999999.99',
        ]);

        $contribution = DB::transaction(function () use ($request, $cooperative, $validated) {
            $farmerId = (int) ($validated['farmer_id'] ?? $request->user()->id);
            if ($farmerId !== (int) $request->user()->id) {
                $isActiveMember = CooperativeMembership::query()
                    ->where('cooperative_id', $cooperative->id)
                    ->where('user_id', $farmerId)
                    ->where('role', 'member')
                    ->where('status', 'active')
                    ->whereNull('left_at')
                    ->whereHas('user', fn ($query) => $query->where('is_active', true))
                    ->exists();
                if (! $isActiveMember) {
                    throw ValidationException::withMessages([
                        'farmer_id' => ['Chagua mwanachama hai wa kituo hiki.'],
                    ]);
                }
            }

            $bagWeight = (float) $validated['verified_weight_kg'] / (int) $validated['bags'];
            if ($bagWeight < 0.001) {
                throw ValidationException::withMessages([
                    'verified_weight_kg' => ['Uzito halisi kwa kila gunia lazima uwe angalau gramu 1.'],
                ]);
            }
            $contribution = HarvestContribution::create([
                'cooperative_id' => $cooperative->id,
                'farmer_id' => $farmerId,
                'product' => $validated['product'],
                'quantity' => $validated['bags'],
                'unit' => 'bag',
                'bag_weight_kg' => $bagWeight,
                'verified_quantity' => $validated['bags'],
                'harvest_date' => now()->toDateString(),
                'status' => 'verified',
                'is_verified_at_center' => true,
                'verified_weight_kg' => $validated['verified_weight_kg'],
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
                'verification_notes' => 'Mchango wa moja kwa moja kituoni.',
            ]);

            app(CollectorInventoryService::class)->recordCenterVerification(
                $contribution,
                0,
                (float) $validated['verified_weight_kg'],
                false,
                (int) $request->user()->id,
            );

            DB::table('harvest_contribution_audits')->insert([
                'contribution_id' => $contribution->id,
                'actor_id' => $request->user()->id,
                'from_status' => null,
                'to_status' => 'verified',
                'quantity_before' => null,
                'quantity_after' => $validated['bags'],
                'verified_quantity_before' => null,
                'verified_quantity_after' => $validated['bags'],
                'notes' => 'Mchango umeingizwa na kuthibitishwa moja kwa moja kituoni.',
                'created_at' => now(),
            ]);

            return $contribution->fresh(['farmer:id,name']);
        });

        app(\App\Services\CooperativeProfitEngine::class)->analyze($cooperative, $contribution->product);
        $contribution->refresh()->load('farmer:id,name');
        if ((int) $contribution->farmer_id !== (int) $request->user()->id) {
            PlatformNotificationService::notifyUser(
                (int) $contribution->farmer_id,
                'Mzigo Wako Umehakikiwa Ghalani',
                "Mizani ya kituo imethibitisha magunia {$contribution->quantity} ya {$contribution->product} kwa uzito wa ".number_format((float) $contribution->verified_weight_kg, 2).' kg.',
                'harvest_verified',
                '/dashboard/soko-ushirika?cooperative_id='.$cooperative->id,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Mchango wa kituoni umehifadhiwa.',
            'data' => $this->contributionData($contribution, $cooperative),
        ], 201);
    }

    public function settle(Request $request)
    {
        [, $cooperative] = $this->assignedCooperative($request);
        $validated = $request->validate([
            'crop_type' => 'required|string|max:120',
            'destination_market' => 'required|string|max:180',
            'actual_selling_price' => 'required|numeric|min:0.01|max:9999999999.99',
            'price_unit' => ['required', Rule::in(['kg', 'bag'])],
            'actual_transport_cost_total' => 'required|numeric|min:0|max:9999999999.99',
            'membership_and_other_deductions_total' => 'required|numeric|min:0|max:9999999999.99',
            'payout_date' => 'required|date',
        ]);

        $batch = DB::transaction(function () use ($request, $cooperative, $validated) {
            $contributions = HarvestContribution::query()
                ->where('cooperative_id', $cooperative->id)
                ->where('product', $validated['crop_type'])
                ->whereIn('status', ['verified', 'corrected'])
                ->where('is_verified_at_center', true)
                ->where('settlement_status', 'estimated')
                ->whereNull('collection_batch_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($contributions->isEmpty()) {
                throw ValidationException::withMessages([
                    'crop_type' => ['Hakuna mzigo uliohakikiwa na ulio tayari kufungwa kwa zao hili.'],
                ]);
            }

            $totalWeight = round((float) $contributions->sum(
                fn (HarvestContribution $row) => (float) $row->verified_weight_kg
            ), 2);
            $totalBags = (float) $contributions->sum(
                fn (HarvestContribution $row) => $this->bagsFor($row, $cooperative)
            );
            if ($totalWeight <= 0 || ($validated['price_unit'] === 'bag' && $totalBags <= 0)) {
                throw ValidationException::withMessages([
                    'crop_type' => ['Mzigo hauna uzito au idadi ya magunia inayoweza kuhesabiwa.'],
                ]);
            }

            $grossRevenue = round(
                (float) $validated['actual_selling_price']
                    * ($validated['price_unit'] === 'bag' ? $totalBags : $totalWeight),
                2,
            );
            if ($grossRevenue > 99999999999999.99) {
                throw ValidationException::withMessages([
                    'actual_selling_price' => ['Jumla ya mauzo imezidi kiwango kinachoweza kuhifadhiwa.'],
                ]);
            }

            $transport = round((float) $validated['actual_transport_cost_total'], 2);
            $deductions = round((float) $validated['membership_and_other_deductions_total'], 2);
            $netProfit = round($grossRevenue - $transport - $deductions, 2);
            if ($netProfit < 0) {
                throw ValidationException::withMessages([
                    'membership_and_other_deductions_total' => ['Usafiri na makato hayawezi kuzidi jumla ya mauzo.'],
                ]);
            }
            if ($netProfit > 9999999999.99) {
                throw ValidationException::withMessages([
                    'actual_selling_price' => ['Faida halisi imezidi kiwango kinachoweza kuhifadhiwa kwa kila mchango.'],
                ]);
            }

            $pricePerKg = round($grossRevenue / $totalWeight, 2);
            if ($pricePerKg > 9999999999.99) {
                throw ValidationException::withMessages([
                    'actual_selling_price' => ['Bei inayokokotolewa kwa kilo imezidi kiwango kinachoweza kuhifadhiwa.'],
                ]);
            }
            $batch = CollectionBatch::create([
                'cooperative_id' => $cooperative->id,
                'collector_id' => $request->user()->id,
                'crop_type' => $validated['crop_type'],
                'total_bags' => round($totalBags, 3),
                'total_weight_kg' => $totalWeight,
                'destination_market' => $validated['destination_market'],
                'actual_selling_price_per_kg' => $pricePerKg,
                'actual_transport_cost_total' => $transport,
                'membership_and_other_deductions_total' => $deductions,
                'gross_revenue' => $grossRevenue,
                'net_profit_total' => $netProfit,
                'payout_date' => $validated['payout_date'],
                'status' => 'sold_settled',
            ]);

            $allocatedNet = 0.0;
            $allocatedTransport = 0.0;
            $allocatedDeductions = 0.0;
            $lastIndex = $contributions->count() - 1;
            foreach ($contributions->values() as $index => $contribution) {
                $weight = (float) $contribution->verified_weight_kg;
                $share = $weight / $totalWeight;
                $isLast = $index === $lastIndex;
                $farmerNet = $isLast
                    ? round($netProfit - $allocatedNet, 2)
                    : round($netProfit * $share, 2);
                $farmerTransport = $isLast
                    ? round($transport - $allocatedTransport, 2)
                    : round($transport * $share, 2);
                $farmerDeductions = $isLast
                    ? round($deductions - $allocatedDeductions, 2)
                    : round($deductions * $share, 2);
                $allocatedNet += $farmerNet;
                $allocatedTransport += $farmerTransport;
                $allocatedDeductions += $farmerDeductions;

                $contribution->update([
                    'collection_batch_id' => $batch->id,
                    'actual_selling_price_per_kg' => $pricePerKg,
                    'actual_transport_cost' => $farmerTransport,
                    'actual_deductions' => $farmerDeductions,
                    'actual_net_profit' => $farmerNet,
                    'settlement_status' => 'confirmed_actual',
                ]);
            }

            return $batch->loadCount('contributions');
        });

        PlatformNotificationService::notifyAdmins(
            'Hesabu ya Mauzo Imefungwa Kituoni',
            "Mkusanyaji amefunga hesabu ya {$batch->crop_type} ya {$cooperative->name} kwa TSh ".number_format((float) $batch->net_profit_total, 2).'.',
            'settlement_published',
            '/admin/dashboard',
        );
        HarvestContribution::query()
            ->where('collection_batch_id', $batch->id)
            ->get(['farmer_id', 'actual_net_profit'])
            ->groupBy('farmer_id')
            ->each(function ($contributions, $farmerId) use ($batch, $cooperative): void {
                $farmerProfit = (float) $contributions->sum('actual_net_profit');
                PlatformNotificationService::notifyUser(
                    (int) $farmerId,
                    'Faida Kamili Imethibitishwa — Angalia Malipo Yako',
                    "Mauzo ya {$batch->crop_type} yamefungwa katika {$batch->destination_market}. Faida yako iliyothibitishwa ni TSh ".number_format($farmerProfit, 2)."; tarehe ya malipo ni {$batch->payout_date}.",
                    'settlement_published',
                    '/dashboard/soko-ushirika?cooperative_id='.$cooperative->id,
                );
            });

        return response()->json([
            'success' => true,
            'message' => 'Hesabu halisi imefungwa na faida imesasishwa kwenye leja za wanachama.',
            'data' => $batch,
        ], 201);
    }

    public function markDisbursed(Request $request, CollectionBatch $batch)
    {
        [, $cooperative] = $this->assignedCooperative($request);
        abort_unless(
            (int) $batch->cooperative_id === (int) $cooperative->id
                && (int) $batch->collector_id === (int) $request->user()->id,
            404,
        );

        $batch = DB::transaction(function () use ($batch, $cooperative) {
            $lockedBatch = CollectionBatch::query()
                ->where('cooperative_id', $cooperative->id)
                ->whereKey($batch->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($lockedBatch->status !== 'sold_settled') {
                throw ValidationException::withMessages([
                    'status' => ['Ni hesabu iliyofungwa pekee inayoweza kuthibitishwa kuwa imelipwa.'],
                ]);
            }

            $lockedBatch->update(['status' => 'disbursed']);
            HarvestContribution::query()
                ->where('collection_batch_id', $lockedBatch->id)
                ->where('settlement_status', 'confirmed_actual')
                ->update(['settlement_status' => 'paid', 'updated_at' => now()]);

            return $lockedBatch->loadCount('contributions');
        });

        return response()->json([
            'success' => true,
            'message' => 'Malipo ya wakulima yamethibitishwa.',
            'data' => $batch,
        ]);
    }

    private function assignedCooperative(Request $request): array
    {
        $membership = CooperativeMembership::query()
            ->where('user_id', $request->user()->id)
            ->where('role', 'collector')
            ->whereIn('status', ['pending', 'active'])
            ->whereNull('left_at')
            ->with('cooperative')
            ->latest('id')
            ->first();

        if (! $membership?->cooperative
            || $membership->cooperative->verification_status !== 'verified') {
            abort(403, 'Hujapangiwa kituo cha ushirika kilichoidhinishwa.');
        }

        return [$membership, $membership->cooperative];
    }

    private function contributionData(HarvestContribution $contribution, Cooperative $cooperative): array
    {
        $bagWeight = (float) ($contribution->bag_weight_kg ?: $cooperative->default_bag_weight_kg ?: 100);
        $bags = $this->bagsFor($contribution, $cooperative);

        return [
            'id' => $contribution->id,
            'farmer_id' => $contribution->farmer_id,
            'farmer_name' => $contribution->farmer?->name,
            'crop' => $contribution->product,
            'bags' => round($bags, 3),
            'unit' => $contribution->unit,
            'declared_weight_kg' => round($this->quantityToKg(
                (float) $contribution->quantity,
                $contribution->unit,
                $bagWeight,
            ), 2),
            'verified_weight_kg' => $contribution->verified_weight_kg !== null
                ? (float) $contribution->verified_weight_kg
                : null,
            'is_verified_at_center' => (bool) $contribution->is_verified_at_center,
            'status' => $contribution->status,
            'settlement_status' => $contribution->settlement_status,
            'actual_net_profit' => $contribution->actual_net_profit !== null
                ? (float) $contribution->actual_net_profit
                : null,
            'actual_market' => $contribution->collectionBatch?->destination_market,
            'payout_date' => $contribution->collectionBatch?->payout_date?->toDateString(),
            'collection_batch_id' => $contribution->collection_batch_id,
        ];
    }

    private function bagsFor(HarvestContribution $contribution, Cooperative $cooperative): float
    {
        $quantity = (float) ($contribution->verified_quantity ?? $contribution->quantity);
        $bagWeight = (float) ($contribution->bag_weight_kg ?: $cooperative->default_bag_weight_kg ?: 100);

        return match ($contribution->unit) {
            'bag' => $quantity,
            'kg' => $bagWeight > 0 ? $quantity / $bagWeight : 0,
            'tonne' => $bagWeight > 0 ? ($quantity * 1000) / $bagWeight : 0,
            default => 0,
        };
    }

    private function quantityToKg(float $quantity, string $unit, float $bagWeightKg): float
    {
        return match ($unit) {
            'tonne' => $quantity * 1000,
            'bag' => $quantity * $bagWeightKg,
            default => $quantity,
        };
    }
}
