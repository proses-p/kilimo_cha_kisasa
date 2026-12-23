<?php

namespace App\Services;

use App\Models\CooperativeInventory;
use App\Models\HarvestContribution;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CollectorInventoryService
{
    public function recordCenterVerification(
        HarvestContribution $contribution,
        float $previousWeightKg,
        float $verifiedWeightKg,
        bool $wasPreviouslyVerified,
        int $actorId,
    ): void {
        $query = CooperativeInventory::query()
            ->where('cooperative_id', $contribution->cooperative_id)
            ->where('product', $contribution->product)
            ->where('unit', 'kg')
            ->where('quality', $contribution->quality ?: 'unclassified');

        if ($contribution->variety === null) {
            $query->whereNull('variety');
        } else {
            $query->where('variety', $contribution->variety);
        }

        $inventory = $query->lockForUpdate()->first();
        if (! $inventory) {
            $inventory = CooperativeInventory::create([
                'cooperative_id' => $contribution->cooperative_id,
                'product' => $contribution->product,
                'variety' => $contribution->variety,
                'unit' => 'kg',
                'quality' => $contribution->quality ?: 'unclassified',
            ]);
        }

        $difference = round($verifiedWeightKg - $previousWeightKg, 3);
        $availableBefore = (float) $inventory->available_quantity;
        if ($availableBefore + $difference < 0) {
            throw ValidationException::withMessages([
                'verified_weight_kg' => ['Uzito mpya hauwezi kupunguza mzigo ambao tayari umehifadhiwa au kuuzwa.'],
            ]);
        }

        if (! $wasPreviouslyVerified) {
            $inventory->contributed_quantity = (float) $inventory->contributed_quantity
                + $this->quantityToKg(
                    (float) $contribution->quantity,
                    $contribution->unit,
                    $contribution->bag_weight_kg,
                );
        }
        $inventory->verified_quantity = (float) $inventory->verified_quantity + $difference;
        $inventory->available_quantity = $availableBefore + $difference;
        $inventory->save();

        DB::table('inventory_ledgers')->insert([
            'inventory_id' => $inventory->id,
            'actor_id' => $actorId,
            'contribution_id' => $contribution->id,
            'entry_type' => 'center_intake_verification',
            'quantity_change' => $difference,
            'available_before' => $availableBefore,
            'available_after' => (float) $inventory->available_quantity,
            'notes' => 'Uzito halisi wa kituo umethibitishwa.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function quantityToKg(float $quantity, string $unit, ?float $bagWeightKg): float
    {
        return match ($unit) {
            'tonne' => $quantity * 1000,
            'bag' => $quantity * (float) ($bagWeightKg ?: 100),
            default => $quantity,
        };
    }
}
