<?php

namespace App\Services;

use App\Models\Cooperative;
use App\Models\HarvestContribution;
use App\Models\MarketPrice;
use Illuminate\Support\Facades\DB;

class CooperativeProfitEngine
{
    private const CROP_CANONICAL_KEYS = [
        'mahindi' => 'maize',
        'maize-white' => 'maize',
        'corn' => 'maize',
        'mpunga' => 'rice',
        'mchele' => 'rice',
        'paddy' => 'rice',
        'maharage' => 'beans',
        'bean' => 'beans',
        'beans-dry' => 'beans',
        'beans-green' => 'beans',
        'beans-spotted' => 'beans',
        'alizeti' => 'sunflower',
        'mtama' => 'sorghum',
        'ulezi' => 'millet',
        'millet-bulrush' => 'millet',
        'millet-finger' => 'millet',
        'karanga' => 'groundnut',
        'groundnuts' => 'groundnut',
        'peanut' => 'groundnut',
        'kabichi' => 'cabbage',
        'karoti' => 'carrots',
        'letusi' => 'lettuce',
        'vitunguu' => 'onions',
        'onion' => 'onions',
        'viazi mviringo' => 'potatoes-irish',
        'irish potatoes' => 'potatoes-irish',
        'viazi vitamu' => 'sweet-potatoes',
        'sweet potatoes' => 'sweet-potatoes',
        'soya' => 'soybeans',
        'soybean' => 'soybeans',
        'nyanya' => 'tomatoes',
        'tomato' => 'tomatoes',
        'tomatoes-bitter' => 'tomatoes',
        'kahawa' => 'coffee',
        'ngano' => 'wheat',
    ];

    private const CROP_ALIASES = [
        'mahindi' => ['mahindi', 'maize', 'corn'],
        'maize' => ['maize', 'maize-white', 'mahindi', 'corn'],
        'maize-white' => ['maize', 'maize-white', 'mahindi', 'corn'],
        'corn' => ['maize', 'maize-white', 'mahindi', 'corn'],
        'mpunga' => ['mpunga', 'rice', 'paddy'],
        'rice' => ['mpunga', 'rice', 'paddy'],
        'mchele' => ['mpunga', 'rice', 'paddy'],
        'maharage' => ['beans', 'beans-dry', 'beans-green', 'beans-spotted', 'maharage', 'bean'],
        'beans' => ['beans', 'beans-dry', 'beans-green', 'beans-spotted', 'maharage', 'bean'],
        'bean' => ['beans', 'beans-dry', 'beans-green', 'beans-spotted', 'maharage', 'bean'],
        'beans-dry' => ['beans', 'beans-dry', 'beans-green', 'beans-spotted', 'maharage', 'bean'],
        'beans-green' => ['beans', 'beans-dry', 'beans-green', 'beans-spotted', 'maharage', 'bean'],
        'beans-spotted' => ['beans', 'beans-dry', 'beans-green', 'beans-spotted', 'maharage', 'bean'],
        'alizeti' => ['alizeti', 'sunflower'],
        'sunflower' => ['alizeti', 'sunflower'],
        'mtama' => ['sorghum', 'mtama'],
        'sorghum' => ['sorghum', 'mtama'],
        'ulezi' => ['millet', 'millet-bulrush', 'millet-finger', 'ulezi'],
        'millet' => ['millet', 'millet-bulrush', 'millet-finger', 'ulezi'],
        'millet-bulrush' => ['millet', 'millet-bulrush', 'millet-finger', 'ulezi'],
        'millet-finger' => ['millet', 'millet-bulrush', 'millet-finger', 'ulezi'],
        'karanga' => ['groundnut', 'groundnuts', 'peanut', 'karanga'],
        'groundnut' => ['groundnut', 'groundnuts', 'peanut', 'karanga'],
        'groundnuts' => ['groundnut', 'groundnuts', 'peanut', 'karanga'],
        'peanut' => ['groundnut', 'groundnuts', 'peanut', 'karanga'],
        'kabichi' => ['cabbage', 'kabichi'],
        'karoti' => ['carrots', 'carrot', 'karoti'],
        'lettuce' => ['lettuce', 'letusi'],
        'letusi' => ['lettuce', 'letusi'],
        'vitunguu' => ['onions', 'onion', 'vitunguu'],
        'onions' => ['onions', 'onion', 'vitunguu'],
        'viazi mviringo' => ['potatoes-irish', 'irish potatoes', 'viazi mviringo'],
        'potatoes-irish' => ['potatoes-irish', 'irish potatoes', 'viazi mviringo'],
        'viazi vitamu' => ['sweet-potatoes', 'sweet potatoes', 'viazi vitamu'],
        'sweet-potatoes' => ['sweet-potatoes', 'sweet potatoes', 'viazi vitamu'],
        'soya' => ['soybeans', 'soybean', 'soya'],
        'soybeans' => ['soybeans', 'soybean', 'soya'],
        'nyanya' => ['tomatoes', 'tomato', 'nyanya'],
        'tomatoes' => ['tomatoes', 'tomatoes-bitter', 'tomato', 'nyanya'],
        'tomatoes-bitter' => ['tomatoes', 'tomatoes-bitter', 'tomato', 'nyanya'],
        'kahawa' => ['kahawa', 'coffee'],
        'coffee' => ['kahawa', 'coffee'],
        'ngano' => ['wheat', 'ngano'],
        'wheat' => ['wheat', 'ngano'],
    ];

    public function analyze(Cooperative $cooperative, string $crop): array
    {
        $terms = $this->cropSearchTerms($crop);
        $contributions = HarvestContribution::query()
            ->where('cooperative_id', $cooperative->id)
            ->where(function ($query) use ($terms) {
                foreach ($terms as $term) {
                    $query->orWhereRaw('lower(product) = ?', [mb_strtolower($term)]);
                }
            })
            ->whereIn('status', ['submitted', 'pending_verification', 'verified', 'corrected'])
            ->get();

        $totalBags = 0.0;
        foreach ($contributions as $contribution) {
            $totalBags += $this->bagsForContribution($cooperative, $contribution);
        }

        $cropKey = $this->cropKey($crop);
        $marketQuery = MarketPrice::query()
            ->where(function ($query) use ($terms) {
                foreach ($terms as $term) {
                    $query->orWhereRaw('lower(crop) LIKE ?', ['%'.mb_strtolower($term).'%']);
                }
            })
            ->where('price_per_kg', '>', 0);
        if (in_array($cropKey, ['maize', 'wheat'], true)) {
            $marketQuery->whereRaw('lower(crop) NOT LIKE ?', ['%flour%']);
        }
        if ($cropKey === 'beans') {
            $marketQuery->whereRaw('lower(crop) NOT LIKE ?', ['%soybean%']);
        }
        $marketRows = $marketQuery
            ->orderByDesc('price_date')
            ->orderByDesc('price_per_kg')
            ->get();

        $latestByRegion = [];
        foreach ($marketRows as $row) {
            $region = trim((string) $row->region);
            if ($region === '' || isset($latestByRegion[mb_strtolower($region)])) {
                continue;
            }
            $latestByRegion[mb_strtolower($region)] = [$region, $row];
        }

        $bagWeight = $this->weightedBagWeight($cooperative, $contributions);
        $fundPercent = (float) ($cooperative->development_fund_percent ?: 0);
        $analysisBags = $totalBags > 0 ? $totalBags : 1.0;
        $rates = DB::table('transport_rates')
            ->whereRaw('lower(origin_region) = ?', [mb_strtolower(trim((string) $cooperative->region))])
            ->orderByDesc('effective_at')
            ->get();
        $latestRateByDestination = [];
        foreach ($rates as $rate) {
            $destination = mb_strtolower(trim((string) $rate->destination_region));
            if ($destination !== '' && ! isset($latestRateByDestination[$destination])) {
                $latestRateByDestination[$destination] = $rate;
            }
        }

        $markets = [];
        foreach ($latestByRegion as [$region, $row]) {
            $rate = $latestRateByDestination[mb_strtolower($region)] ?? null;
            $pricePerKg = (float) $row->price_per_kg;
            $pricePerBag = round($bagWeight * $pricePerKg, 2);
            $gross = round($analysisBags * $pricePerBag, 2);
            $transport = $rate
                ? round($analysisBags * (float) $rate->cost_per_bag, 2)
                : null;
            $deductions = round($gross * $fundPercent / 100, 2);
            $net = $transport !== null
                ? round($gross - $transport - $deductions, 2)
                : null;
            $profitPerBag = $net !== null
                ? round($net / $analysisBags, 2)
                : null;
            $settlementDays = $rate
                ? (int) $rate->transit_days + (int) $rate->settlement_days
                : null;

            $markets[] = [
                'region' => $region,
                'market' => $row->market,
                'price_per_bag' => $pricePerBag,
                'price_per_kg' => $pricePerKg,
                'gross_revenue' => $gross,
                'transport_cost' => $transport,
                'transport_rate_available' => (bool) $rate,
                'transport_source' => $rate?->source,
                'development_fund_percent' => $fundPercent,
                'group_deductions' => $deductions,
                'net_profit' => $net,
                'profit_per_bag' => $profitPerBag,
                'total_bags' => round($totalBags, 3),
                'analysis_bags' => round($analysisBags, 3),
                'analysis_basis' => $totalBags > 0 ? 'group_volume' : 'one_bag_scenario',
                'price_date' => optional($row->price_date)->toDateString(),
                'estimated_payout_date' => $settlementDays !== null
                    ? now()->addDays($settlementDays)->toDateString()
                    : null,
                'source' => $row->source,
            ];
        }

        usort($markets, function (array $left, array $right) {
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

            $priceComparison = $right['price_per_kg'] <=> $left['price_per_kg'];

            return $priceComparison !== 0
                ? $priceComparison
                : strcmp($left['region'], $right['region']);
        });

        $topMarkets = array_slice($markets, 0, 5);
        $recommended = collect($topMarkets)->first(
            fn (array $market) => $market['profit_per_bag'] !== null
        );
        $profitPerBag = $recommended ? (float) $recommended['profit_per_bag'] : null;
        $recommendedMarket = $recommended ? (string) $recommended['region'] : null;

        foreach ($contributions as $contribution) {
            $memberBags = $this->bagsForContribution($cooperative, $contribution);
            $contribution->fill([
                'recommended_market' => $recommendedMarket,
                'estimated_profit_per_bag' => $profitPerBag,
                'estimated_total_payout' => $profitPerBag === null
                    ? null
                    : round($memberBags * $profitPerBag, 2),
            ]);
            if ($contribution->isDirty([
                'recommended_market',
                'estimated_profit_per_bag',
                'estimated_total_payout',
            ])) {
                $contribution->save();
            }
        }

        return [
            'crop' => $crop,
            'total_bags' => round($totalBags, 3),
            'recommended_market' => $recommendedMarket,
            'estimated_profit_per_bag' => $profitPerBag,
            'markets' => $topMarkets,
            'transport_rates_available' => $rates->isNotEmpty(),
        ];
    }

    public function cropKey(string $crop): string
    {
        $normalized = mb_strtolower(trim($crop));

        return self::CROP_CANONICAL_KEYS[$normalized] ?? $normalized;
    }

    private function cropSearchTerms(string $crop): array
    {
        $normalized = mb_strtolower(trim($crop));

        return self::CROP_ALIASES[$normalized] ?? [$normalized];
    }

    private function bagsForContribution(Cooperative $cooperative, HarvestContribution $contribution): float
    {
        $quantity = (float) ($contribution->verified_quantity ?? $contribution->quantity);
        $bagWeight = (float) (
            $contribution->bag_weight_kg
            ?: $cooperative->default_bag_weight_kg
            ?: 100
        );

        return match ($contribution->unit) {
            'bag' => $quantity,
            'kg' => $bagWeight > 0 ? $quantity / $bagWeight : 0,
            'tonne' => $bagWeight > 0 ? ($quantity * 1000) / $bagWeight : 0,
            default => 0,
        };
    }

    private function weightedBagWeight(Cooperative $cooperative, $contributions): float
    {
        $weights = $contributions
            ->whereNotNull('bag_weight_kg')
            ->pluck('bag_weight_kg')
            ->map(fn ($value) => (float) $value)
            ->filter(fn ($value) => $value > 0);

        if ($weights->isNotEmpty()) {
            return round($weights->average(), 3);
        }

        return (float) ($cooperative->default_bag_weight_kg ?: 100);
    }
}
